<?php

declare(strict_types=1);

namespace App\Infrastructure\Repository;

use App\Domain\Entity\Produit;
use App\Domain\Entity\Stock;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\Persistence\ManagerRegistry;

class StockRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Stock::class);
    }

    public function trouverParProduit(Produit $produit): ?Stock
    {
        return $this->createQueryBuilder('s')
            ->andWhere('s.produit = :produit')
            ->setParameter('produit', $produit)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Verrouille la ligne Stock du produit (SELECT ... FOR UPDATE) — la crée à 0
     * d'abord si elle n'existe pas encore (RG-STK-14). Doit être appelé à
     * l'intérieur d'une transaction déjà ouverte par l'appelant.
     */
    public function trouverOuCreerEtVerrouillerPourProduit(Produit $produit): Stock
    {
        $stock = $this->createQueryBuilder('s')
            ->andWhere('s.produit = :produit')
            ->setParameter('produit', $produit)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getOneOrNullResult();

        if ($stock !== null) {
            return $stock;
        }

        // Une ligne insérée par CETTE transaction est déjà implicitement
        // verrouillée (invisible aux autres transactions avant COMMIT) : pas
        // besoin d'un second aller-retour verrouillé après la création.
        $stock = new Stock();
        $stock->setProduit($produit);
        $stock->setReference($produit->getReference());
        $stock->setQuantiteEnStock('0');

        $this->getEntityManager()->persist($stock);
        $this->getEntityManager()->flush();

        return $stock;
    }
}
