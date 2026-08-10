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
     * @param list<Magasin> $magasinsVisibles
     * @return list<MouvementStock>
     */
    public function rechercherParPeriode(
        ?\DateTimeImmutable $dateDebut,
        ?\DateTimeImmutable $dateFin,
        array $magasinsVisibles,
        ?Produit $produit = null,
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

        return $qb->getQuery()->getResult();
    }
}
