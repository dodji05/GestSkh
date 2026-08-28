<?php

declare(strict_types=1);

namespace App\Infrastructure\Repository;

use App\Domain\Entity\EntreeStock;
use App\Domain\Entity\LigneEntreStock;
use App\Domain\Entity\Produit;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

class LigneEntreStockRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, LigneEntreStock::class);
    }

    /**
     * RG-REF-06 (UC-M2-02) : nombre de lignes d'entrée de stock référençant
     * ce produit — l'un des cinq comptages sommés avant toute suppression.
     */
    public function compterParProduit(Produit $produit): int
    {
        return (int) $this->createQueryBuilder('l')
            ->select('COUNT(l.idLigneEntreStock)')
            ->andWhere('l.produit = :produit')
            ->setParameter('produit', $produit)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Lignes d'une entrée de stock donnée — nécessaire à la Tâche 3 pour
     * supprimer les lignes avant l'en-tête (contrainte FK réelle `NO ACTION`
     * sur `LigneEntreStock.IDEntréeStock`, aucun `ON DELETE CASCADE` à
     * disposition ici contrairement à LigneCde/LigneBL).
     *
     * @return list<LigneEntreStock>
     */
    public function trouverParEntree(EntreeStock $entreeStock): array
    {
        return $this->createQueryBuilder('l')
            ->andWhere('l.entreeStock = :entreeStock')
            ->setParameter('entreeStock', $entreeStock)
            ->getQuery()
            ->getResult();
    }

    /**
     * Onglet "Entrées" de la fiche produit (demande du porteur de projet,
     * 2026-08-28) — remplace `MouvementStock` comme source : contrairement à
     * `MouvementStock` (trou d'historique avant le début du traçage, cf.
     * dette D3 ; garde aussi les versions révolues d'une entrée modifiée),
     * `LigneEntreStock` ne contient QUE l'état actuellement en vigueur —
     * une entrée modifiée est physiquement supprimée puis recréée
     * (CLAUDE.md, mécanisme de modification d'un document validé), donc
     * aucune version fantôme n'y apparaît jamais, pour aucun rôle.
     *
     * `leftJoin`+`addSelect` (N+1, `EntreeStock` accédée pour Date/Référence
     * sur chaque ligne côté contrôleur) — `leftJoin` et non `join` : la FK
     * `IDEntréeStock` est nullable en base (dette legacy), ne jamais
     * exclure une ligne orpheline par erreur.
     *
     * @return list<LigneEntreStock>
     */
    public function trouverParProduit(Produit $produit): array
    {
        return $this->createQueryBuilder('l')
            ->leftJoin('l.entreeStock', 'e')
            ->addSelect('e')
            ->andWhere('l.produit = :produit')
            ->setParameter('produit', $produit)
            ->orderBy('e.dateAppro', 'ASC')
            ->addOrderBy('l.idLigneEntreStock', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
