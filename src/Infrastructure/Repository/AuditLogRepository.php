<?php

declare(strict_types=1);

namespace App\Infrastructure\Repository;

use App\Domain\Entity\AuditLog;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

class AuditLogRepository extends ServiceEntityRepository
{
    /**
     * RG-REF-10 (UC-M2-05) : motif fixe posé par
     * `TransfererProduitsUseCase`, texte exact du plan et de
     * docs/00_REVISION_v2.1_Transfert_CodesBarres.md §2.
     */
    private const MOTIF_TRANSFERT_PRODUIT = 'Transfert de produit';

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AuditLog::class);
    }

    /**
     * UC-M2-05 : écran « historique des transferts », construit directement
     * sur les entrées d'audit (aucune table dédiée — RG-REF-09, un transfert
     * ne génère aucun mouvement de stock à tracer autrement). Le plus
     * récent d'abord.
     *
     * @return list<AuditLog>
     */
    public function rechercherTransfertsProduits(): array
    {
        return $this->createQueryBuilder('a')
            ->andWhere('a.entite = :entite')
            ->andWhere('a.motif = :motif')
            ->setParameter('entite', 'Produit')
            ->setParameter('motif', self::MOTIF_TRANSFERT_PRODUIT)
            ->orderBy('a.dateAction', 'DESC')
            ->getQuery()
            ->getResult();
    }
}
