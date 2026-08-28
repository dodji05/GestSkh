<?php

declare(strict_types=1);

namespace App\Infrastructure\Repository;

use App\Domain\Entity\Commande;
use App\Domain\Entity\LigneCde;
use App\Domain\Entity\Produit;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

class LigneCdeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, LigneCde::class);
    }

    /**
     * RG-REF-06 (UC-M2-02) : nombre de lignes de commande référençant ce
     * produit — l'un des cinq comptages sommés avant toute suppression.
     */
    public function compterParProduit(Produit $produit): int
    {
        return (int) $this->createQueryBuilder('l')
            ->select('COUNT(l.idLigneCommande)')
            ->andWhere('l.produit = :produit')
            ->setParameter('produit', $produit)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * RG-VTE-20 : quantité totale commandée pour ce couple (commande, produit)
     * — Σ des lignes de commande portant sur ce produit (une commande peut, en
     * théorie, comporter plusieurs lignes du même produit, même patron
     * d'agrégation que M3 § « décision #3 »). `0` si aucune ligne, jamais
     * `null` (contrairement à `SUM()` brut de Doctrine/SQL) : l'appelant
     * (Tâche 3, validation du BL, et `PreparerBonLivraisonUseCase`) fait de
     * l'arithmétique directe sur le résultat sans vérification de nullité.
     */
    public function quantiteCommandeeParProduit(Commande $commande, Produit $produit): int
    {
        $total = $this->createQueryBuilder('l')
            ->select('SUM(l.quantite)')
            ->andWhere('l.commande = :commande')
            ->andWhere('l.produit = :produit')
            ->setParameter('commande', $commande)
            ->setParameter('produit', $produit)
            ->getQuery()
            ->getSingleScalarResult();

        return null === $total ? 0 : (int) $total;
    }

    /**
     * Fix N+1 (`EtatCommandeCalculateur::etatLivraison()` appelée en boucle
     * par `CommandeController::liste()`/`listeParEtat()`) : quantités
     * commandées agrégées par (commande, produit) pour TOUTES les commandes
     * de `$commandes` en UNE requête (`GROUP BY`), au lieu d'un
     * `quantiteCommandeeParProduit()` par couple (commande, produit
     * distinct) rencontré. Même agrégation RG-VTE-20 que cette dernière.
     *
     * @param list<Commande> $commandes
     *
     * @return array<string, array<string, int>> [idCommande => [idProduit => quantiteCommandee]]
     */
    public function quantitesCommandeesParCommandes(array $commandes): array
    {
        if ([] === $commandes) {
            return [];
        }

        $lignes = $this->createQueryBuilder('l')
            ->select('IDENTITY(l.commande) AS idCommande', 'IDENTITY(l.produit) AS idProduit', 'SUM(l.quantite) AS quantite')
            ->andWhere('l.commande IN (:commandes)')
            ->setParameter('commandes', $commandes)
            ->groupBy('l.commande', 'l.produit')
            ->getQuery()
            ->getArrayResult();

        $quantites = [];
        foreach ($lignes as $ligne) {
            $quantites[(string) $ligne['idCommande']][(string) $ligne['idProduit']] = (int) $ligne['quantite'];
        }

        return $quantites;
    }

    /**
     * Toutes les lignes d'une commande donnée — nécessaire à la
     * resynchronisation des `LigneCde` d'un BC auto-généré (Cas 2 non
     * régularisé/Cas 3, `ModifierAnnulerBonLivraisonUseCase`/
     * `ModifierAnnulerLignesBonLivraisonCommunesUseCase`), même patron que
     * `LigneBLRepository::trouverParBonLivraison()`.
     *
     * @return list<LigneCde>
     */
    public function trouverParCommande(Commande $commande): array
    {
        return $this->createQueryBuilder('l')
            ->andWhere('l.commande = :commande')
            ->setParameter('commande', $commande)
            ->getQuery()
            ->getResult();
    }
}
