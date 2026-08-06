<?php

declare(strict_types=1);

namespace App\Infrastructure\Repository;

use App\Domain\Entity\EntreeStock;
use App\Domain\Entity\Fournisseur;
use App\Domain\Entity\Magasin;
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
     * UC-M3-03 (Tâche 4, pas celle-ci) : historique des entrées de stock,
     * filtres tous optionnels. Pas de cloisonnement par magasin câblé ici —
     * la Tâche 4 s'en charge en filtrant en amont ou en passant les magasins
     * visibles via `$magasin`.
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
    ): array {
        $qb = $this->createQueryBuilder('e')
            ->orderBy('e.dateAppro', 'DESC');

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
