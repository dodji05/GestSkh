<?php

declare(strict_types=1);

namespace App\Infrastructure\Repository;

use App\Domain\Entity\BonLivraison;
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

    /**
     * Fix N+1 (`EtatCommandeCalculateur::etatLivraison()` appelée en boucle
     * par `CommandeController::liste()`/`listeParEtat()`) : quantités
     * livrées agrégées par (commande, produit) pour TOUTES les commandes de
     * `$commandes` en UNE requête (`GROUP BY`), au lieu d'un
     * `quantiteLivreeParProduit()` par couple (commande, produit distinct)
     * rencontré. Même jointure obligatoire `bonLivraison.commande` et même
     * agrégation RG-VTE-20 que cette dernière.
     *
     * @param list<Commande> $commandes
     *
     * @return array<string, array<string, int>> [idCommande => [idProduit => quantiteLivree]]
     */
    public function quantitesLivreesParCommandes(array $commandes): array
    {
        if ([] === $commandes) {
            return [];
        }

        $lignes = $this->createQueryBuilder('l')
            ->select('IDENTITY(b.commande) AS idCommande', 'IDENTITY(l.produit) AS idProduit', 'SUM(l.quantite) AS quantite')
            ->join('l.bonLivraison', 'b')
            ->andWhere('b.commande IN (:commandes)')
            ->setParameter('commandes', $commandes)
            ->groupBy('b.commande', 'l.produit')
            ->getQuery()
            ->getArrayResult();

        $quantites = [];
        foreach ($lignes as $ligne) {
            $quantites[(string) $ligne['idCommande']][(string) $ligne['idProduit']] = (int) $ligne['quantite'];
        }

        return $quantites;
    }

    /**
     * Lignes d'un bon de livraison donné — nécessaire aux Tâches 2/3 de ce
     * sous-lot pour le mécanisme de modification/suppression d'un BL validé.
     *
     * Contrainte FK vérifiée (Dictionnaire A.4, confirmée dans le dump SQL
     * legacy `LigneBL_ibfk_1`) : `LigneBL.IDBonLivraison` référence
     * `BonLivraison` avec **`ON DELETE CASCADE`**, contrairement à
     * `LigneEntreStock.IDEntréeStock` qui est en `NO ACTION`. La suppression
     * de l'en-tête `BonLivraison` entraînerait donc, si elle passait par le
     * SGBD, la suppression automatique des lignes — mais Dictionnaire D1
     * signale que ce même mécanisme CASCADE (partagé avec LigneCde→Produit)
     * est justement ce qui a causé la perte d'historique en production :
     * une suppression physique déclenchée par une simple FK n'est pas
     * traçable et contredit la règle d'immuabilité de l'audit (CLAUDE.md
     * §« Modification d'un BL validé »). L'ordre de suppression applicatif
     * reste donc **identique** à celui de LigneEntreStock (lignes supprimées
     * explicitement avant l'en-tête, dans la même transaction, avec
     * snapshot `AuditLog` et mouvements `ANNULATION_LIVRAISON` précédant
     * toute suppression) : on ne doit jamais compter sur le CASCADE pour
     * effectuer cette suppression à la place du code applicatif.
     *
     * @return list<LigneBL>
     */
    public function trouverParBonLivraison(BonLivraison $bonLivraison): array
    {
        return $this->createQueryBuilder('l')
            ->andWhere('l.bonLivraison = :bonLivraison')
            ->setParameter('bonLivraison', $bonLivraison)
            ->getQuery()
            ->getResult();
    }

    /**
     * Onglet "Sorties" de la fiche produit (demande du porteur de projet,
     * 2026-08-28) — remplace `MouvementStock` comme source, même
     * raisonnement que `LigneEntreStockRepository::trouverParProduit()` :
     * un BL modifié est supprimé puis recréé, `LigneBL` ne garde donc que
     * la version actuellement en vigueur, pour tous les rôles.
     *
     * `leftJoin`+`addSelect` (N+1, `BonLivraison` accédée pour
     * Date/NumBonLivraison sur chaque ligne côté contrôleur) — `join` (pas
     * `leftJoin`) suffirait ici (`LigneBL.IDBonLivraison` non nullable en
     * base, contrairement à `LigneEntreStock.IDEntréeStock`), mais
     * `leftJoin` reste le choix sûr par défaut et sans coût.
     *
     * @return list<LigneBL>
     */
    public function trouverParProduit(Produit $produit): array
    {
        return $this->createQueryBuilder('l')
            ->leftJoin('l.bonLivraison', 'b')
            ->addSelect('b')
            ->andWhere('l.produit = :produit')
            ->setParameter('produit', $produit)
            ->orderBy('b.dateLivraison', 'ASC')
            ->addOrderBy('l.idLigneBonLivraison', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
