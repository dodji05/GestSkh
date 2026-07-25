<?php

declare(strict_types=1);

namespace App\Infrastructure\Repository;

use App\Domain\Entity\LigneEntreStock;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

class LigneEntreStockRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, LigneEntreStock::class);
    }
}
