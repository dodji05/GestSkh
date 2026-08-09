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
     * Fix C-1 (revue finale whole-branch, sous-lot ⑤) — pendant de
     * `trouverParEntiteEtId()` ci-dessus, mais par `NumDocument` (le NUMÉRO
     * métier, ex. `NumBonLivraison`) plutôt que par `IDEntite`
     * (l'identifiant technique). Même raison que
     * `MouvementStockRepository::trouverParNumDocumentSource()` : le
     * mécanisme de modification/annulation d'un BL validé
     * (`ModifierAnnulerBonLivraisonUseCase`, sous-lot ④) supprime
     * PHYSIQUEMENT l'ancien `BonLivraison` (nouvel `IDBonLivraison` à la
     * recréation) — seule la recherche par `NumDocument` remonte le
     * snapshot `SUPPRESSION` de l'ancien document (qui contient tout son
     * historique juste avant suppression) en plus de l'audit `CREATION`
     * d'origine, `docs/Lot3/11_Matrice_Tracabilite.md` §3-4.
     *
     * `AuditTrail::construire()` pose systématiquement `NumDocument` pour
     * les entités `Commande`/`BonLivraison` (voir tous les appelants :
     * `ValiderBonLivraisonUseCase`, `ModifierAnnulerBonLivraisonUseCase`,
     * `ValiderVenteDirecteUseCase`…) — colonne déjà indexée
     * (`idx_auditlog_numdocument`, cf. `AuditLog`), pas de nouvel index
     * nécessaire.
     *
     * @return list<AuditLog>
     */
    public function trouverParEntiteEtNumDocument(string $entite, string $numDocument): array
    {
        return $this->createQueryBuilder('a')
            ->andWhere('a.entite = :entite')
            ->andWhere('a.numDocument = :numDocument')
            ->setParameter('entite', $entite)
            ->setParameter('numDocument', $numDocument)
            ->orderBy('a.dateAction', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Fix C-1 (revue finale whole-branch, sous-lot ⑤) — secours pour le cas
     * T14 « BL entièrement annulé, aucun survivant » de
     * `RechercheVenteController::detail()` : `Commande.RefBonLivraison`
     * (RG-VTE-27, suggestion initiale du brief de revue) s'est avéré
     * INSUFFISANT une fois vérifié contre le comportement RÉEL du fix I-4
     * (sous-lot ④) — quand le DERNIER `BonLivraison` d'une commande est
     * annulé purement, `RefBonLivraison` est remis à `null` (pas conservé),
     * précisément le cas où ce champ serait le plus utile. Une commande
     * ayant eu PLUSIEURS BL successifs tous annulés au fil du temps n'aurait
     * de toute façon jamais retrouvé qu'UN SEUL numéro via ce champ (celui
     * du dernier), pas tout l'historique.
     *
     * Solution retenue à la place : `AuditTrail::construire()` journalise
     * systématiquement `idCommande` ET `numBonLivraison` dans
     * `AnciennesValeurs` à chaque suppression physique de `BonLivraison`
     * (`ModifierAnnulerBonLivraisonUseCase::journaliserSuppression()`) — une
     * requête SQL native sur cette colonne JSON (même patron que
     * `trouverIdsAuditParMagasinConcerne()` ci-dessous, déjà établi dans ce
     * repository) retrouve TOUS les numéros de BL jamais supprimés pour une
     * commande donnée, sans dépendre d'un champ recalculé qui n'en conserve
     * qu'un seul. Aucun changement de schéma (CLAUDE.md règle 1) : la
     * colonne `AnciennesValeurs` existe déjà, seule la requête est nouvelle.
     *
     * LIMITE RESTANTE, documentée et acceptée (le brief de revue autorise
     * explicitement à documenter une limite plutôt que de changer le schéma
     * pour la couvrir) : cette méthode ne retrouve que les numéros de BL
     * dont la suppression est passée par `AuditTrail::construire()` — un
     * scénario de cohabitation WinDev qui supprimerait un `BonLivraison`
     * sans écrire ce même format d'`AnciennesValeurs` (hors du contrat
     * `docs/Lot3/14_Contrat_Interoperabilite_WinDev.md`, non vérifié ici)
     * resterait invisible depuis cet écran Symfony.
     *
     * @return list<string>
     */
    public function trouverNumerosBonLivraisonSupprimesPourCommande(string $idCommande): array
    {
        $lignes = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            "SELECT DISTINCT JSON_UNQUOTE(JSON_EXTRACT(AnciennesValeurs, '$.numBonLivraison')) AS NumBonLivraison
             FROM AuditLog
             WHERE Entite = 'BonLivraison' AND Action = 'SUPPRESSION'
               AND JSON_UNQUOTE(JSON_EXTRACT(AnciennesValeurs, '$.idCommande')) = :idCommande",
            ['idCommande' => $idCommande],
        );

        return array_values(array_filter(array_map(
            static fn (array $ligne): ?string => $ligne['NumBonLivraison'],
            $lignes,
        )));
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
