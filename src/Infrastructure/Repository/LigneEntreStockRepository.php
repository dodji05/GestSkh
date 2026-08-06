<?php

declare(strict_types=1);

namespace App\Infrastructure\Repository;

use App\Domain\Entity\EntreeStock;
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

    /**
     * Lignes d'une entrée de stock donnée — nécessaire à la Tâche 3 pour
     * supprimer les lignes avant l'en-tête (contrainte FK réelle `NO ACTION`
     * sur `LigneEntreStock.IDEntréeStock`, aucun `ON DELETE CASCADE` à
     * disposition ici contrairement à LigneCde/LigneBL).
     *
     * @return list<LigneEntreStock>
     */
    public function trouverParEntree(EntreeStock $entreeStock): array
    {
        return $this->createQueryBuilder('l')
            ->andWhere('l.entreeStock = :entreeStock')
            ->setParameter('entreeStock', $entreeStock)
            ->getQuery()
            ->getResult();
    }
}
