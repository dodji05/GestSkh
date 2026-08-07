<?php

declare(strict_types=1);

namespace App\Infrastructure\Repository;

use App\Domain\Entity\BonLivraison;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

class BonLivraisonRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, BonLivraison::class);
    }

    /**
     * RG-VTE-22 : unicité du numéro de bon de livraison — patron identique à
     * `EntreeStockRepository::rechercherParRefLivraison()` (M3). L'appelant
     * (Tâche 3) décide si le résultat trouvé est un doublon
     * (`NumeroBonLivraisonExistantException::dejaUtilise()`).
     */
    public function rechercherParNumero(string $numBonLivraison): ?BonLivraison
    {
        return $this->createQueryBuilder('b')
            ->andWhere('b.numBonLivraison = :numBonLivraison')
            ->setParameter('numBonLivraison', $numBonLivraison)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
