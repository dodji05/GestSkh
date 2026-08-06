<?php

declare(strict_types=1);

namespace App\Infrastructure\Repository;

use App\Domain\Entity\Fournisseur;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

class FournisseurRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Fournisseur::class);
    }

    /**
     * RG-REF-07 : liste des noms de fournisseurs déjà existants, comparée
     * par `DetecteurSimilarite` au nom proposé avant création. Même patron
     * que `ClientRepository::listerNoms()`.
     *
     * @return list<string>
     */
    public function listerNoms(): array
    {
        return array_map(
            static fn (array $ligne): string => (string) $ligne['nom'],
            $this->createQueryBuilder('f')
                ->select('f.nomFournisseur AS nom')
                ->where('f.nomFournisseur IS NOT NULL')
                ->getQuery()
                ->getResult(),
        );
    }
}
