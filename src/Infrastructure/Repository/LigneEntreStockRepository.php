<?php

declare(strict_types=1);

namespace App\Infrastructure\Repository;

use App\Domain\Entity\EntreeStock;
use App\Domain\Entity\LigneEntreStock;
use App\Domain\Entity\Magasin;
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

    /**
     * Magasin réel d'une entrée de stock, dérivé du produit de sa première
     * ligne — `EntreeStock.IDMagasin` est une FK logique legacy (dictionnaire
     * A.5) jamais alimentée côté WinDev (100% des entrées legacy portent 0,
     * constaté en base) : même principe que `MouvementStock.IDMagasin`
     * (CLAUDE.md, § Invariants du stock), le magasin vient TOUJOURS du
     * produit, jamais de l'en-tête du document. Une entrée n'a jamais de
     * lignes multi-magasins (RG-APP-05 à la saisie ; vérifié aussi
     * empiriquement sur les données legacy — aucun contre-exemple).
     *
     * @param list<LigneEntreStock> $lignes lignes déjà chargées de CETTE
     *                                      entrée (`trouverParEntree()`),
     *                                      pour éviter une requête de plus
     */
    public function resoudreMagasin(array $lignes): ?Magasin
    {
        return ($lignes[0] ?? null)?->getProduit()?->getMagasin();
    }

    /**
     * Variante en lot ET PAGINÉE de `trouverParEntree()` — l'écran
     * d'historique (UC-M3-03) affiche une ligne de tableau par PRODUIT
     * approvisionné (référence de livraison + date répétées depuis
     * l'en-tête, libellé + quantité depuis la ligne), jamais une ligne par
     * entrée : `$entrees` (déjà filtrées/cloisonnées par
     * `EntreeStockRepository::rechercherHistorique()`) borne le résultat
     * aux bonnes entrées, mais la pagination (`$limite`/`$offset`) s'applique
     * ICI, au niveau LIGNE — indispensable puisqu'une seule entrée peut
     * porter des centaines de lignes (constaté en base : jusqu'à 820 sur une
     * entrée), une pagination par entrée ne bornerait donc pas la taille
     * réelle d'une page.
     *
     * Retour à PLAT (`list<LigneEntreStock>`, pas groupé par entrée) : c'est
     * directement la forme attendue par le gabarit, une ligne d'affichage
     * par élément du tableau.
     *
     * Même patron « N+1 lignes » que les autres listes paginées du projet
     * (ex. `ProduitRepository::listerVisiblesPar()`) : pas de `COUNT()`,
     * l'appelant demande `$limite + 1` et détecte la page suivante lui-même.
     *
     * @param list<EntreeStock> $entrees
     *
     * @return list<LigneEntreStock>
     */
    public function trouverParEntreesPagine(array $entrees, ?int $limite = null, ?int $offset = null): array
    {
        if ([] === $entrees) {
            return [];
        }

        $qb = $this->createQueryBuilder('l')
            ->join('l.entreeStock', 'e')
            ->addSelect('e')
            ->andWhere('l.entreeStock IN (:entrees)')
            ->setParameter('entrees', $entrees)
            // `e.idEntreeStock` en clé de tri secondaire : deux entrées
            // partageant la même `dateAppro` doivent rester dans un ordre
            // stable d'une page à l'autre (pagination par LIMIT/OFFSET,
            // sensible à toute ambiguïté de tri).
            ->orderBy('e.dateAppro', 'DESC')
            ->addOrderBy('e.idEntreeStock', 'DESC')
            ->addOrderBy('l.idLigneEntreStock', 'ASC');

        if (null !== $limite) {
            $qb->setMaxResults($limite);
        }

        if (null !== $offset) {
            $qb->setFirstResult($offset);
        }

        return $qb->getQuery()->getResult();
    }
}
