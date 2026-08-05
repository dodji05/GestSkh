<?php

declare(strict_types=1);

namespace App\Infrastructure\Repository;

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
}
