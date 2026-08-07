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

    /**
     * UC-M3-03 (Tâche 4) : mouvements de stock générés par un document
     * source donné — utilisé pour afficher les mouvements `ENTREE_STOCK`
     * rattachés à une entrée de stock (`SaisirEntreeStockUseCase` les crée
     * avec `typeDocumentSource: 'ENTREE_STOCK'` et
     * `idDocumentSource: $entreeStock->getIdEntreeStock()`).
     *
     * @return list<MouvementStock>
     */
    public function trouverParDocumentSource(string $typeDocumentSource, string $idDocumentSource): array
    {
        return $this->createQueryBuilder('m')
            ->andWhere('m.typeDocumentSource = :typeDocumentSource')
            ->andWhere('m.idDocumentSource = :idDocumentSource')
            ->setParameter('typeDocumentSource', $typeDocumentSource)
            ->setParameter('idDocumentSource', $idDocumentSource)
            ->orderBy('m.idMouvement', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
