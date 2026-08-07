<?php

declare(strict_types=1);

namespace App\Infrastructure\Repository;

use App\Domain\Entity\Commande;
use App\Domain\Entity\LigneBL;
use App\Domain\Entity\Produit;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

class LigneBLRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, LigneBL::class);
    }

    /**
     * RG-REF-06 (UC-M2-02) : nombre de lignes de bon de livraison référençant
     * ce produit — l'un des cinq comptages sommés avant toute suppression.
     */
    public function compterParProduit(Produit $produit): int
    {
        return (int) $this->createQueryBuilder('l')
            ->select('COUNT(l.idLigneBonLivraison)')
            ->andWhere('l.produit = :produit')
            ->setParameter('produit', $produit)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * RG-VTE-20 : quantité totale déjà livrée pour ce couple (commande,
     * produit), tous BL confondus. Dictionnaire A.4 : `LigneBL` n'a aucun
     * lien direct vers `LigneCde`/`Commande` — jointure obligatoire via
     * `LigneBL.bonLivraison.commande` (`BonLivraison` porte bien un
     * `ManyToOne` vers `Commande`, vérifié dans l'entité). `0` si aucune
     * ligne, jamais `null`, même patron que
     * `LigneCdeRepository::quantiteCommandeeParProduit()`.
     */
    public function quantiteLivreeParProduit(Commande $commande, Produit $produit): int
    {
        $total = $this->createQueryBuilder('l')
            ->select('SUM(l.quantite)')
            ->join('l.bonLivraison', 'b')
            ->andWhere('b.commande = :commande')
            ->andWhere('l.produit = :produit')
            ->setParameter('commande', $commande)
            ->setParameter('produit', $produit)
            ->getQuery()
            ->getSingleScalarResult();

        return null === $total ? 0 : (int) $total;
    }
}
