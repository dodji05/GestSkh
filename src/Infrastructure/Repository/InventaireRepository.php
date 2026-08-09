<?php

declare(strict_types=1);

namespace App\Infrastructure\Repository;

use App\Domain\Entity\Inventaire;
use App\Domain\Entity\Magasin;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

class InventaireRepository extends ServiceEntityRepository
{
    /**
     * RG-REF-11 (UC-M2-05, `LigneInventaireRepository`) : chaîne exacte à
     * comparer, telle que documentée dans docs/Lot1/03_Etats_Documents.md
     * §4.1 — même constante que `LigneInventaireRepository::STATUT_EN_COURS`,
     * dupliquée ici (pas de classe utilitaire commune existante dans le
     * projet pour partager cette constante entre deux repositories).
     */
    private const STATUT_EN_COURS = 'EN_COURS';

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Inventaire::class);
    }

    /**
     * RG-INV-02 : un seul inventaire `EN_COURS` par magasin — vérifié avant
     * toute création (`InventaireEnCoursException::pour()` si `true`).
     */
    public function existeEnCoursPour(Magasin $magasin): bool
    {
        $resultat = $this->createQueryBuilder('i')
            ->select('i.idInventaire')
            ->andWhere('i.magasin = :magasin')
            ->andWhere('i.statut = :statut')
            ->setParameter('magasin', $magasin)
            ->setParameter('statut', self::STATUT_EN_COURS)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return null !== $resultat;
    }

    /**
     * Nombre d'inventaires déjà créés pour ce magasin sur cette année civile,
     * TOUS statuts confondus (`EN_COURS`, `VALIDE`, `ANNULE`) — utilisé par
     * `GenerateurNumeroInventaire` pour calculer la prochaine séquence. Le
     * compteur ne redescend jamais (même un inventaire `ANNULE` a consommé
     * un numéro, il ne doit pas être réattribué).
     *
     * DÉCISION : filtre sur `SaisiLe` (horodatage de création), pas
     * `DateInventaire` (date métier du comptage, saisissable/modifiable par
     * l'utilisateur). Le numéro de séquence est attribué au moment de la
     * CRÉATION de l'inventaire — c'est donc l'horodatage de création qui doit
     * déterminer dans quel « compartiment annuel » le numéro est puisé, pas
     * une date métier qui pourrait en théorie diverger. Extension au-delà de
     * ce que documente la matrice (RG-INV-02, -03… ne précisent pas ce
     * point) — signalé, pas tranché en silence.
     */
    public function compterPourMagasinEtAnnee(Magasin $magasin, int $annee): int
    {
        return (int) $this->createQueryBuilder('i')
            ->select('COUNT(i.idInventaire)')
            ->andWhere('i.magasin = :magasin')
            ->andWhere('i.saisiLe >= :debut')
            ->andWhere('i.saisiLe < :fin')
            ->setParameter('magasin', $magasin)
            ->setParameter('debut', new \DateTimeImmutable(sprintf('%d-01-01 00:00:00', $annee)))
            ->setParameter('fin', new \DateTimeImmutable(sprintf('%d-01-01 00:00:00', $annee + 1)))
            ->getQuery()
            ->getSingleScalarResult();
    }
}
