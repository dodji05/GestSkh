<?php

declare(strict_types=1);

namespace App\Infrastructure\Repository;

use App\Domain\Entity\LigneCde;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

class LigneCdeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, LigneCde::class);
    }
}
