<?php

declare(strict_types=1);

namespace App\Infrastructure\Repository;

use App\Domain\Entity\Magasin;
use App\Domain\Entity\MouvementStock;
use App\Domain\Entity\Produit;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

class MouvementStockRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MouvementStock::class);
    }

    /** @return list<\App\Domain\Entity\MouvementStock> */
    public function historiqueParProduit(Produit $produit): array
    {
        return $this->createQueryBuilder('m')
            ->andWhere('m.produit = :produit')
            ->setParameter('produit', $produit)
            ->orderBy('m.idMouvement', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * RG-REF-06 (UC-M2-02) : nombre de mouvements de stock référençant ce
     * produit — l'un des cinq comptages sommés avant toute suppression.
     */
    public function compterParProduit(Produit $produit): int
    {
        return (int) $this->createQueryBuilder('m')
            ->select('COUNT(m.idMouvement)')
            ->andWhere('m.produit = :produit')
            ->setParameter('produit', $produit)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * UC-M3-03 (Tâche 4) : mouvements de stock générés par un document
     * source donné — utilisé pour afficher les mouvements `ENTREE_STOCK`
     * rattachés à une entrée de stock (`SaisirEntreeStockUseCase` les crée
     * avec `typeDocumentSource: 'ENTREE_STOCK'` et
     * `idDocumentSource: $entreeStock->getIdEntreeStock()`).
     *
     * @return list<MouvementStock>
     */
    public function trouverParDocumentSource(string $typeDocumentSource, string $idDocumentSource): array
    {
        return $this->createQueryBuilder('m')
            ->andWhere('m.typeDocumentSource = :typeDocumentSource')
            ->andWhere('m.idDocumentSource = :idDocumentSource')
            ->setParameter('typeDocumentSource', $typeDocumentSource)
            ->setParameter('idDocumentSource', $idDocumentSource)
            ->orderBy('m.idMouvement', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Fix C-1 (revue finale whole-branch, sous-lot ⑤) — pendant de
     * `trouverParDocumentSource()` ci-dessus, mais par `NumDocumentSource`
     * (le NUMÉRO métier, ex. `NumBonLivraison`) plutôt que par
     * `IDDocumentSource` (l'identifiant technique). Nécessaire car
     * `ModifierAnnulerBonLivraisonUseCase` (sous-lot ④) supprime
     * PHYSIQUEMENT l'ancien `BonLivraison` et en recrée un nouveau avec un
     * NOUVEL `IDBonLivraison` (même `NumBonLivraison`, RG-VTE-30) — chercher
     * uniquement par `IDDocumentSource` actuel ne remonte donc que les
     * mouvements de la DERNIÈRE incarnation du document, jamais ceux des
     * incarnations précédentes (`ANNULATION_LIVRAISON` du restockage,
     * `LIVRAISON` de l'ancienne saisie). `NumDocumentSource` est conservé
     * sur `MouvementStock` MÊME après suppression physique du document
     * source (CLAUDE.md, « Les mouvements conservent NumDocumentSource :
     * l'histoire survit à la suppression du document ») — c'est donc le
     * seul axe de recherche qui remonte l'historique complet d'un numéro de
     * document, `docs/Lot3/11_Matrice_Tracabilite.md` §3-4.
     *
     * `NumDocumentSource` nullable (colonne `nullable: true`, tous les
     * mouvements n'en portent pas forcément un — ex. mouvements issus d'une
     * régularisation d'inventaire) : appelant explicite obligatoire d'un
     * numéro non-vide, aucune protection supplémentaire nécessaire ici.
     *
     * @return list<MouvementStock>
     */
    public function trouverParNumDocumentSource(string $typeDocumentSource, string $numDocumentSource): array
    {
        return $this->createQueryBuilder('m')
            ->andWhere('m.typeDocumentSource = :typeDocumentSource')
            ->andWhere('m.numDocumentSource = :numDocumentSource')
            ->setParameter('typeDocumentSource', $typeDocumentSource)
            ->setParameter('numDocumentSource', $numDocumentSource)
            ->orderBy('m.idMouvement', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * UC-M8-02 (export) / UC-M8-03 (état de stock) : recherche de mouvements
     * par période, filtrée par périmètre magasin et, optionnellement, par
     * produit. Lecture seule stricte (CLAUDE.md règle 4), aucun verrou.
     *
     * `IDMagasin` est une colonne dénormalisée directe sur `MouvementStock`
     * (toujours celle du produit, jamais de l'en-tête document — cf.
     * CLAUDE.md « Invariants du stock ») : le filtre compare la valeur
     * scalaire `Magasin::getIdMagasin()`, pas de jointure. Même patron de
     * filtre périmètre que `StockRepository::trouverEtatStockPourMagasins()`
     * et `EntreeStockRepository::rechercherHistorique()` (liste vide de
     * magasins visibles → retour `[]` immédiat).
     *
     * Ronde de correction urgente (revue Tâche 5, défaut réel Tâche 1/3) :
     * chaque entité `MouvementStock` retournée est marquée `readOnly`
     * auprès de l'`UnitOfWork` avant le retour. Root cause : sous Doctrine
     * ORM 3.6, pour une colonne `bigint` mappée en PHP `string` (ex.
     * `MouvementStock::$idMagasin`), l'`originalEntityData` snapshotée à
     * l'hydratation porte parfois un PHP `int` alors que le champ typé de
     * l'entité porte un `string` — `UnitOfWork::computeChangeSets()` compare
     * par référence stricte (`2 !== '2'`) et planifie un `UPDATE` no-op au
     * prochain `flush()`, même sans modification réelle.
     * `ExportController::exporterMouvements()` (Tâche 3) charge cette liste
     * PUIS appelle `AuditWriter::enregistrer()` → `flush()` dans la MÊME
     * requête : sans ce correctif, ce `flush()` tentait un `UPDATE` no-op
     * sur chaque `MouvementStock` retourné — `MouvementStock` n'ayant QUE
     * des grants MySQL SELECT/INSERT (immuabilité, CLAUDE.md règle 6), ce
     * `flush()` ÉCHOUAIT avec une exception DBAL dès qu'au moins une ligne
     * était chargée, cassant l'export de mouvements pour l'usage le plus
     * naturel (export sans filtre magasin restrictif). `markReadOnly()`
     * exclut l'entité du calcul de changeset sans la détacher : elle reste
     * utilisable normalement en lecture par les appelants.
     *
     * @param list<Magasin> $magasinsVisibles
     * @return list<MouvementStock>
     */
    public function rechercherParPeriode(
        ?\DateTimeImmutable $dateDebut,
        ?\DateTimeImmutable $dateFin,
        array $magasinsVisibles,
        ?Produit $produit = null,
        ?string $typeMouvement = null,
    ): array {
        if ([] === $magasinsVisibles) {
            return [];
        }

        $idsMagasinsVisibles = array_map(
            static fn (Magasin $magasin): ?string => $magasin->getIdMagasin(),
            $magasinsVisibles,
        );

        $qb = $this->createQueryBuilder('m')
            ->andWhere('m.idMagasin IN (:idsMagasinsVisibles)')
            ->setParameter('idsMagasinsVisibles', $idsMagasinsVisibles)
            ->orderBy('m.idMouvement', 'DESC');

        if (null !== $dateDebut) {
            $qb->andWhere('m.saisiLe >= :dateDebut')
                ->setParameter('dateDebut', $dateDebut);
        }

        if (null !== $dateFin) {
            $qb->andWhere('m.saisiLe <= :dateFin')
                ->setParameter('dateFin', $dateFin);
        }

        if (null !== $produit) {
            $qb->andWhere('m.produit = :produit')
                ->setParameter('produit', $produit);
        }

        // Écran de régularisation de stock (demande du porteur de projet,
        // 2026-12-15) : seul moyen de ne remonter QUE les mouvements de
        // régularisation (`TypeMouvement='REGULARISATION_STOCK'`), pas
        // l'ensemble des mouvements de la période.
        if (null !== $typeMouvement) {
            $qb->andWhere('m.typeMouvement = :typeMouvement')
                ->setParameter('typeMouvement', $typeMouvement);
        }

        $resultats = $qb->getQuery()->getResult();

        $unitOfWork = $this->getEntityManager()->getUnitOfWork();
        foreach ($resultats as $resultat) {
            $unitOfWork->markReadOnly($resultat);
        }

        return $resultats;
    }
}
