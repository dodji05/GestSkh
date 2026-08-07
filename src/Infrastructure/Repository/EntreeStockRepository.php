<?php

declare(strict_types=1);

namespace App\Infrastructure\Repository;

use App\Domain\Entity\EntreeStock;
use App\Domain\Entity\Fournisseur;
use App\Domain\Entity\Magasin;
use App\Domain\Service\PerimetreMagasin;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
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
     * `EntreeStock.IDMagasin` est une FK logique (bigint, sans relation
     * Doctrine réelle — Dictionnaire A.5) : le filtre compare directement la
     * valeur scalaire de `Magasin::getIdMagasin()`, pas une jointure
     * d'entité.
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

        if (null !== $perimetre && !$perimetre->estAdministrateur) {
            $qb->andWhere('e.idMagasin IN (:idsMagasinsVisibles)')
                ->setParameter('idsMagasinsVisibles', $perimetre->idsMagasinsVisibles);
        }

        if (null !== $fournisseur) {
            $qb->andWhere('e.fournisseur = :fournisseur')
                ->setParameter('fournisseur', $fournisseur);
        }

        if (null !== $magasin) {
            $qb->andWhere('e.idMagasin = :idMagasin')
                ->setParameter('idMagasin', $magasin->getIdMagasin());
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
