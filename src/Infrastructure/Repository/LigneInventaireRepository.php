<?php

declare(strict_types=1);

namespace App\Infrastructure\Repository;

use App\Domain\Entity\Inventaire;
use App\Domain\Entity\LigneInventaire;
use App\Domain\Entity\Produit;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

class LigneInventaireRepository extends ServiceEntityRepository
{
    /**
     * RG-REF-11 (UC-M2-05) : chaîne exacte à comparer, telle que documentée
     * dans docs/Lot1/03_Etats_Documents.md §4.1 — pas une constante à
     * inventer d'un autre nom.
     */
    private const STATUT_EN_COURS = 'EN_COURS';

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, LigneInventaire::class);
    }

    /**
     * RG-REF-06 (UC-M2-02) : nombre de lignes d'inventaire référençant ce
     * produit — l'un des cinq comptages sommés avant toute suppression.
     */
    public function compterParProduit(Produit $produit): int
    {
        return (int) $this->createQueryBuilder('l')
            ->select('COUNT(l.idLigneInventaire)')
            ->andWhere('l.produit = :produit')
            ->setParameter('produit', $produit)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * RG-REF-11 (UC-M2-05) : l'inventaire `EN_COURS` (chaîne exacte) qui
     * contient une ligne pour ce produit, s'il en existe un — le transfert
     * est refusé tant qu'il n'a pas été validé ou annulé.
     */
    public function trouverInventaireEnCoursPourProduit(Produit $produit): ?Inventaire
    {
        // `l` (LigneInventaire) reste l'alias racine de la requête —
        // `Inventaire` n'a pas de collection inverse vers LigneInventaire
        // (relation ManyToOne unidirectionnelle) et ne peut donc pas être
        // interrogé comme racine ici. `addSelect('i')` charge l'inventaire
        // en une seule requête (pas de N+1 sur ->getInventaire() ensuite).
        $ligne = $this->createQueryBuilder('l')
            ->addSelect('i')
            ->innerJoin('l.inventaire', 'i')
            ->andWhere('l.produit = :produit')
            ->andWhere('i.statut = :statut')
            ->setParameter('produit', $produit)
            ->setParameter('statut', self::STATUT_EN_COURS)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $ligne?->getInventaire();
    }

    /**
     * Lignes d'un inventaire donné — patron exact de
     * `LigneBLRepository::trouverParBonLivraison()` (M4).
     *
     * @return list<LigneInventaire>
     */
    public function trouverParInventaire(Inventaire $inventaire): array
    {
        return $this->createQueryBuilder('l')
            ->andWhere('l.inventaire = :inventaire')
            ->setParameter('inventaire', $inventaire)
            ->getQuery()
            ->getResult();
    }
}
