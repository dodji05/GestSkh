<?php

declare(strict_types=1);

namespace App\Infrastructure\Repository;

use App\Domain\Entity\LigneEntreStock;
use App\Domain\Entity\Produit;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

class LigneEntreStockRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, LigneEntreStock::class);
    }

    /**
     * RG-REF-06 (UC-M2-02) : nombre de lignes d'entrée de stock référençant
     * ce produit — l'un des cinq comptages sommés avant toute suppression.
     */
    public function compterParProduit(Produit $produit): int
    {
        return (int) $this->createQueryBuilder('l')
            ->select('COUNT(l.idLigneEntreStock)')
            ->andWhere('l.produit = :produit')
            ->setParameter('produit', $produit)
            ->getQuery()
            ->getSingleScalarResult();
    }
}
