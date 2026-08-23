<?php

declare(strict_types=1);

namespace App\Infrastructure\Repository;

use App\Domain\Entity\BonLivraison;
use App\Domain\Entity\Commande;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

class BonLivraisonRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, BonLivraison::class);
    }

    /**
     * RG-VTE-22 : unicité du numéro de bon de livraison — patron identique à
     * `EntreeStockRepository::rechercherParRefLivraison()` (M3). L'appelant
     * (Tâche 3) décide si le résultat trouvé est un doublon
     * (`NumeroBonLivraisonExistantException::dejaUtilise()`).
     */
    public function rechercherParNumero(string $numBonLivraison): ?BonLivraison
    {
        return $this->createQueryBuilder('b')
            ->andWhere('b.numBonLivraison = :numBonLivraison')
            ->setParameter('numBonLivraison', $numBonLivraison)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Fix I-2 (revue finale whole-branch, sous-lot ④) — RG-VTE-27 dit que
     * `Commande.RefBonLivraison` porte le numéro du DERNIER BL ÉMIS. Après
     * une annulation pure (T14, `ModifierAnnulerBonLivraisonUseCase`), il
     * faut retrouver le BL restant le plus récent de la commande pour
     * reporter ce numéro (ou `null` s'il n'en reste aucun) — voir le
     * docblock du use case pour la décision (a)/(b)/(c).
     *
     * `IDBonLivraison` (BIGINT AUTO_INCREMENT) donne l'ordre d'INSERTION
     * réel, contrairement à `SaisiLe` (nullable, et deux BL peuvent partager
     * la même date sans ordre garanti) : tri par identifiant DESC, même
     * raisonnement que `GestionnaireStockConcurrenceTest` sur `IDMouvement`.
     */
    public function trouverLePlusRecentPourCommande(Commande $commande): ?BonLivraison
    {
        return $this->createQueryBuilder('b')
            ->andWhere('b.commande = :commande')
            ->setParameter('commande', $commande)
            ->orderBy('b.idBonLivraison', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * RG-VTE-12 : nombre de bons de livraison rattachés à ce BC — un ALC
     * peut être livré plusieurs fois (Σ livré ≤ Σ commandé par produit,
     * CLAUDE.md), le décompte doit donc rester un NOMBRE, pas un booléen
     * d'existence, pour produire le message exact de la matrice.
     */
    public function compterPourCommande(Commande $commande): int
    {
        return (int) $this->createQueryBuilder('b')
            ->select('COUNT(b.idBonLivraison)')
            ->andWhere('b.commande = :commande')
            ->setParameter('commande', $commande)
            ->getQuery()
            ->getSingleScalarResult();
    }
}
