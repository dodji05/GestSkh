<?php

declare(strict_types=1);

namespace App\Infrastructure\Repository;

use App\Domain\Entity\EntreeStock;
use App\Domain\Entity\Fournisseur;
use App\Domain\Entity\LigneEntreStock;
use App\Domain\Entity\Magasin;
use App\Domain\Service\PerimetreMagasin;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\Persistence\ManagerRegistry;

class EntreeStockRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, EntreeStock::class);
    }

    /**
     * RG-APP-03 : unicité de la référence de livraison — patron identique à
     * `ProduitRepository::rechercherParReference()`. L'appelant (Tâche 2)
     * décide si le résultat trouvé est l'entrée qu'il modifie déjà ou une
     * autre (RG-APP-03 déclenchée dans ce second cas).
     */
    public function rechercherParRefLivraison(string $refLivraison): ?EntreeStock
    {
        return $this->createQueryBuilder('e')
            ->andWhere('e.refLivraison = :refLivraison')
            ->setParameter('refLivraison', $refLivraison)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * UC-M3-03 (Tâche 4) : historique des entrées de stock, filtres tous
     * optionnels.
     *
     * Cloisonnement (décision #8) : `$perimetre`, quand fourni et non
     * administrateur, restreint le résultat aux `idsMagasinsVisibles` —
     * même patron que `ProduitRepository::listerVisiblesPar()` (retour
     * anticipé `[]` si l'utilisateur n'a aucun magasin visible, `IN` sinon).
     * `$magasin` (filtre explicite choisi par l'utilisateur, potentiellement
     * `null`) reste une condition `AND` séparée : si un magasinier tentait
     * malgré tout de filtrer sur un magasin hors de son périmètre (bypass de
     * la liste déroulante restreinte côté contrôleur), les deux conditions
     * se contrediraient et ne renverraient aucune ligne — pas de fuite.
     *
     * `EntreeStock.IDMagasin` (FK logique, Dictionnaire A.5) N'EST PAS
     * UTILISÉE ICI : constaté en base, 100% des entrées existantes (données
     * legacy WinDev) portent `0`, jamais alimentée par cette application
     * legacy — un filtre dessus renverrait TOUJOURS un résultat vide pour
     * tout non-administrateur. Même principe que `MouvementStock.IDMagasin`
     * (CLAUDE.md, § Invariants du stock) : le magasin réel vient du produit
     * de chaque ligne (`LigneEntreStock.produit.magasin`), d'où la jointure
     * ci-dessous dès qu'un filtre par magasin (cloisonnement ou explicite)
     * est nécessaire. `distinct()` : une entrée a plusieurs lignes, la
     * jointure multiplierait sinon les résultats.
     *
     * @return list<EntreeStock>
     */
    public function rechercherHistorique(
        ?Fournisseur $fournisseur,
        ?Magasin $magasin,
        ?\DateTimeImmutable $dateDebut,
        ?\DateTimeImmutable $dateFin,
        ?string $refLivraison,
        ?PerimetreMagasin $perimetre = null,
    ): array {
        if (null !== $perimetre && !$perimetre->estAdministrateur && [] === $perimetre->idsMagasinsVisibles) {
            return [];
        }

        $qb = $this->createQueryBuilder('e')
            ->orderBy('e.dateAppro', 'DESC');

        $filtreParMagasinNecessaire = (null !== $perimetre && !$perimetre->estAdministrateur) || null !== $magasin;

        if ($filtreParMagasinNecessaire) {
            $qb->distinct()
                ->join(LigneEntreStock::class, 'l', Join::WITH, 'l.entreeStock = e')
                ->join('l.produit', 'p');

            if (null !== $perimetre && !$perimetre->estAdministrateur) {
                $qb->andWhere('IDENTITY(p.magasin) IN (:idsMagasinsVisibles)')
                    ->setParameter('idsMagasinsVisibles', $perimetre->idsMagasinsVisibles);
            }

            if (null !== $magasin) {
                $qb->andWhere('p.magasin = :magasinFiltre')
                    ->setParameter('magasinFiltre', $magasin);
            }
        }

        if (null !== $fournisseur) {
            $qb->andWhere('e.fournisseur = :fournisseur')
                ->setParameter('fournisseur', $fournisseur);
        }

        if (null !== $dateDebut) {
            $qb->andWhere('e.dateAppro >= :dateDebut')
                ->setParameter('dateDebut', $dateDebut);
        }

        if (null !== $dateFin) {
            $qb->andWhere('e.dateAppro <= :dateFin')
                ->setParameter('dateFin', $dateFin);
        }

        if (null !== $refLivraison) {
            $qb->andWhere('e.refLivraison = :refLivraison')
                ->setParameter('refLivraison', $refLivraison);
        }

        return $qb->getQuery()->getResult();
    }
}
