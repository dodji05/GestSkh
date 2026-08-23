<?php

declare(strict_types=1);

namespace App\Infrastructure\Repository;

use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Entity\Stock;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\Persistence\ManagerRegistry;

class StockRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Stock::class);
    }

    public function trouverParProduit(Produit $produit): ?Stock
    {
        return $this->createQueryBuilder('s')
            ->andWhere('s.produit = :produit')
            ->setParameter('produit', $produit)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Verrouille la ligne Stock du produit (SELECT ... FOR UPDATE) — la crée à 0
     * d'abord si elle n'existe pas encore (RG-STK-14). Doit être appelé à
     * l'intérieur d'une transaction déjà ouverte par l'appelant.
     */
    public function trouverOuCreerEtVerrouillerPourProduit(Produit $produit): Stock
    {
        $stock = $this->createQueryBuilder('s')
            ->andWhere('s.produit = :produit')
            ->setParameter('produit', $produit)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getOneOrNullResult();

        if ($stock !== null) {
            return $stock;
        }

        // Une ligne insérée par CETTE transaction est déjà implicitement
        // verrouillée (invisible aux autres transactions avant COMMIT) : pas
        // besoin d'un second aller-retour verrouillé après la création.
        $stock = new Stock();
        $stock->setProduit($produit);
        $stock->setReference($produit->getReference());
        $stock->setQuantiteEnStock('0');

        $this->getEntityManager()->persist($stock);
        $this->getEntityManager()->flush();

        return $stock;
    }

    /**
     * UC-M8-02 (export) / UC-M8-03 (état de stock) : consultation NON
     * verrouillée de l'état de stock, filtrée par périmètre magasin — même
     * patron de filtrage que `EntreeStockRepository::rechercherHistorique()`
     * (liste vide de magasins visibles pour un non-admin sans rattachement
     * → retour `[]` immédiat, pas de `IN ()` invalide en base). Lecture
     * seule stricte (CLAUDE.md règle 4) : le verrou pessimiste reste
     * exclusif à `trouverOuCreerEtVerrouillerPourProduit()` ci-dessus.
     *
     * Ronde de correction urgente (revue Tâche 5, défaut réel Tâche 1/3) :
     * chaque entité `Stock` retournée est marquée `readOnly` auprès de
     * l'`UnitOfWork` avant le retour. Root cause : sous Doctrine ORM 3.6,
     * pour une colonne `bigint` mappée en PHP `string` (ex.
     * `Stock::$idMagasin` via `Produit`), l'`originalEntityData` snapshotée
     * à l'hydratation porte parfois un PHP `int` alors que le champ typé de
     * l'entité porte un `string` — `UnitOfWork::computeChangeSets()` compare
     * par référence stricte (`2 !== '2'`) et planifie un `UPDATE` no-op au
     * prochain `flush()`, même sans modification réelle. `ExportController::exporterStock()`
     * (Tâche 3) charge cette liste PUIS appelle `AuditWriter::enregistrer()`
     * → `flush()` dans la MÊME requête : sans ce correctif, ce `flush()`
     * déclenchait un `UPDATE` no-op sur CHAQUE ligne `Stock` retournée —
     * `Stock` ayant des grants MySQL complets, ces écritures réussissaient
     * SILENCIEUSEMENT, en violation active de CLAUDE.md règle 4
     * (« `GestionnaireStock` est le SEUL composant autorisé à écrire dans
     * `Stock` »). `markReadOnly()` exclut l'entité du calcul de changeset
     * sans la détacher : elle reste utilisable normalement en lecture par
     * les appelants.
     *
     * @param list<Magasin> $magasinsVisibles vide = aucun magasin (périmètre non-admin sans rattachement)
     * @return list<Stock> triés par référence produit
     */
    public function trouverEtatStockPourMagasins(array $magasinsVisibles): array
    {
        if ([] === $magasinsVisibles) {
            return [];
        }

        $resultats = $this->createQueryBuilder('s')
            ->innerJoin('s.produit', 'p')
            ->andWhere('p.magasin IN (:magasins)')
            ->setParameter('magasins', $magasinsVisibles)
            ->orderBy('p.reference', 'ASC')
            ->getQuery()
            ->getResult();

        $unitOfWork = $this->getEntityManager()->getUnitOfWork();
        foreach ($resultats as $resultat) {
            $unitOfWork->markReadOnly($resultat);
        }

        return $resultats;
    }

    /**
     * Lecture seule en lot (jamais de verrou — pas une écriture) des
     * quantités en stock d'un ensemble de produits, pour l'affichage
     * informatif dans la recherche dynamique de vente (jamais utilisé pour
     * une décision de stock, CLAUDE.md règle 4). Absence de ligne `Stock`
     * pour un produit = `'0'`, jamais une clé absente.
     *
     * @param list<Produit> $produits
     *
     * @return array<string, string> idProduit => quantiteEnStock
     */
    public function trouverQuantitesParProduits(array $produits): array
    {
        $quantites = [];
        foreach ($produits as $produit) {
            $quantites[(string) $produit->getIdProduit()] = '0';
        }

        if ([] === $produits) {
            return $quantites;
        }

        $lignes = $this->createQueryBuilder('s')
            ->select('IDENTITY(s.produit) AS idProduit', 's.quantiteEnStock AS quantiteEnStock')
            ->andWhere('s.produit IN (:produits)')
            ->setParameter('produits', $produits)
            ->getQuery()
            ->getArrayResult();

        foreach ($lignes as $ligne) {
            $quantites[(string) $ligne['idProduit']] = (string) $ligne['quantiteEnStock'];
        }

        return $quantites;
    }
}
