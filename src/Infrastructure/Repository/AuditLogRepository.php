<?php

declare(strict_types=1);

namespace App\Infrastructure\Repository;

use App\Domain\Entity\AuditLog;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

class AuditLogRepository extends ServiceEntityRepository
{
    /**
     * RG-REF-10 (UC-M2-05) : motif fixe posé par
     * `TransfererProduitsUseCase`, texte exact du plan et de
     * docs/00_REVISION_v2.1_Transfert_CodesBarres.md §2.
     */
    private const MOTIF_TRANSFERT_PRODUIT = 'Transfert de produit';

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AuditLog::class);
    }

    /**
     * UC-M2-05 : écran « historique des transferts », construit directement
     * sur les entrées d'audit (aucune table dédiée — RG-REF-09, un transfert
     * ne génère aucun mouvement de stock à tracer autrement). Le plus
     * récent d'abord.
     *
     * Revue de la Tâche 4 : docs/00_REVISION_v2.1_Transfert_CodesBarres.md
     * §2 (« modalités retenues au périmètre ») exige un historique
     * « filtrable par période et par magasin » — les deux filtres sont
     * appliqués ICI, dans la requête (pas un filtrage en mémoire après coup,
     * qui obligerait à charger toutes les lignes pour n'en garder que
     * quelques-unes).
     *
     * @return list<AuditLog>
     */
    public function rechercherTransfertsProduits(
        ?\DateTimeImmutable $dateDebut = null,
        ?\DateTimeImmutable $dateFin = null,
        ?string $idMagasin = null,
    ): array {
        $qb = $this->createQueryBuilder('a')
            ->andWhere('a.entite = :entite')
            ->andWhere('a.motif = :motif')
            ->setParameter('entite', 'Produit')
            ->setParameter('motif', self::MOTIF_TRANSFERT_PRODUIT)
            ->orderBy('a.dateAction', 'DESC');

        if (null !== $dateDebut) {
            $qb->andWhere('a.dateAction >= :dateDebut')->setParameter('dateDebut', $dateDebut);
        }

        if (null !== $dateFin) {
            $qb->andWhere('a.dateAction <= :dateFin')->setParameter('dateFin', $dateFin);
        }

        if (null !== $idMagasin) {
            // Le magasin de DESTINATION est porté par la colonne racine
            // IDMagasin (convention retenue par TransfererProduitsUseCase),
            // mais le magasin D'ORIGINE n'existe que dans le JSON
            // AnciennesValeurs — une colonne TEXT (dette D.. cohabitation
            // WinDev, cf. AuditLog), pas interrogeable via DQL avec
            // JSON_EXTRACT. Un magasinier veut voir les transferts qui
            // concernent son magasin dans LES DEUX sens (produits reçus ET
            // produits partis) : on résout donc d'abord, en une requête SQL
            // native, les IDAudit dont l'un OU l'autre magasin correspond,
            // puis on filtre la requête DQL principale sur cette liste — au
            // total 2 requêtes, jamais un filtrage ligne à ligne en PHP.
            $idsConcernes = $this->trouverIdsAuditParMagasinConcerne($idMagasin);

            // IN (...) avec un tableau vide est une erreur DQL : une valeur
            // sentinelle qui ne correspond à aucun IDAudit réel (bigint
            // unsigned, jamais 0) fait retourner un résultat vide proprement.
            $qb->andWhere('a.idAudit IN (:idsConcernes)')
                ->setParameter('idsConcernes', [] === $idsConcernes ? ['0'] : $idsConcernes);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * UC-M4-08 : traçabilité d'un document de vente (BC/BL), patron exact de
     * `docs/Lot3/11_Matrice_Tracabilite.md` §3 (« DOCUMENTS ↔ MOUVEMENTS ↔
     * AUDIT ») — toutes les entrées `AuditLog` où `Entite` correspond au type
     * de document (`'Commande'` ou `'BonLivraison'`) et `IDEntite` à l'ID du
     * document consulté, triées chronologiquement (le plus ANCIEN d'abord —
     * `ASC`, à l'inverse de `rechercherTransfertsProduits()` ci-dessus qui
     * liste le plus récent en premier : ici l'usage est de reconstituer
     * l'historique d'un document dans l'ordre des événements, pas un listing
     * de type « derniers transferts »).
     *
     * Champ de date : `DateAction` (`AuditLog::dateAction`, colonne
     * `DateAction`) — même colonne que `rechercherTransfertsProduits()`
     * ci-dessus, PAS `SaisiLe` (qui n'existe pas sur cette entité).
     *
     * @return list<AuditLog>
     */
    public function trouverParEntiteEtId(string $entite, string $idEntite): array
    {
        return $this->createQueryBuilder('a')
            ->andWhere('a.entite = :entite')
            ->andWhere('a.idEntite = :idEntite')
            ->setParameter('entite', $entite)
            ->setParameter('idEntite', $idEntite)
            ->orderBy('a.dateAction', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * @return list<string>
     */
    private function trouverIdsAuditParMagasinConcerne(string $idMagasin): array
    {
        return array_map(
            static fn (array $ligne): string => (string) $ligne['IDAudit'],
            $this->getEntityManager()->getConnection()->fetchAllAssociative(
                "SELECT IDAudit FROM AuditLog
                 WHERE Entite = 'Produit' AND Motif = :motif
                   AND (
                        IDMagasin = :idMagasin
                        OR JSON_UNQUOTE(JSON_EXTRACT(AnciennesValeurs, '$.idMagasin')) = :idMagasin
                        OR JSON_UNQUOTE(JSON_EXTRACT(NouvellesValeurs, '$.idMagasin')) = :idMagasin
                   )",
                ['motif' => self::MOTIF_TRANSFERT_PRODUIT, 'idMagasin' => $idMagasin],
            ),
        );
    }
}
