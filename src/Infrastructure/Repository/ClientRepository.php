<?php

declare(strict_types=1);

namespace App\Infrastructure\Repository;

use App\Domain\Entity\Client;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

class ClientRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Client::class);
    }

    /**
     * RG-REF-07 : liste des noms de clients déjà existants, comparée par
     * `DetecteurSimilarite` au nom proposé avant création. Une seule colonne
     * projetée (pas d'hydratation d'entités) — un simple appel de service
     * pur, pas une règle métier en soi.
     *
     * @return list<string>
     */
    public function listerNoms(): array
    {
        return array_map(
            static fn (array $ligne): string => (string) $ligne['nom'],
            $this->createQueryBuilder('c')
                ->select('c.nom AS nom')
                ->where('c.nom IS NOT NULL')
                ->getQuery()
                ->getResult(),
        );
    }
}
