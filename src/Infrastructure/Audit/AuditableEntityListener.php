<?php

declare(strict_types=1);

namespace App\Infrastructure\Audit;

use App\Domain\Entity\Audited;
use App\Domain\Entity\AuditLog;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\UnitOfWork;

/**
 * Étage 2 de l'audit — le FILET DE SÉCURITÉ (architecture métier §5).
 *
 * L'étage 1 (Domain Events) reste la voie principale : c'est lui qui porte le
 * sens métier (motif, numéro de document, magasin). Ce listener n'existe que
 * pour qu'une MODIFICATION ou une SUPPRESSION passée « sous le radar » — un
 * `flush()` sans événement métier, une commande console, un correctif à chaud —
 * laisse malgré tout une trace.
 *
 * Trois règles non négociables :
 *
 *  1. Les INSERTIONS ne sont PAS traitées. La création relève exclusivement de
 *     l'étage 1 : la journaliser ici en plus produirait un doublon systématique
 *     sur chaque création métier. C'est un choix, pas un oubli.
 *  2. Aucun `flush()` n'est appelé ici. On est DANS un flush : l'entrée d'audit
 *     est injectée dans l'UnitOfWork en cours via `persist()` +
 *     `computeChangeSet()`. Un `flush()` imbriqué provoquerait une récursion ou
 *     une erreur Doctrine.
 *  3. Les entrées passent toutes par AuditTrail::construire() (RG-AUD-02), qui
 *     est le point d'entrée unique — jamais un `new AuditLog(...)` direct.
 *
 * Seules les entités marquées App\Domain\Entity\Audited sont couvertes : liste
 * blanche explicite, aucune découverte automatique.
 */
final class AuditableEntityListener
{
    /**
     * Aucune authentification n'existe encore (M1 non développé). Convention du
     * dictionnaire B.4 : « system » pour les actions automatiques.
     */
    private const UTILISATEUR = 'system';

    /** CLAUDE.md règle 7 : toute écriture Symfony est signée SYMFONY. */
    private const APPLICATION = 'SYMFONY';

    public function __construct(
        private readonly AuditTrail $auditTrail,
    ) {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        $entityManager = $args->getObjectManager();
        $unitOfWork = $entityManager->getUnitOfWork();

        // getScheduledEntity*() renvoient des COPIES des tableaux internes de
        // l'UnitOfWork : injecter de nouvelles entités pendant l'itération ne
        // perturbe donc pas la boucle en cours.
        foreach ($unitOfWork->getScheduledEntityUpdates() as $entite) {
            if (!$entite instanceof Audited) {
                continue;
            }

            $anciennes = [];
            $nouvelles = [];

            // getEntityChangeSet() ne renvoie QUE les champs réellement modifiés,
            // sous la forme ['champ' => [avant, après]] — jamais l'entité entière.
            foreach ($unitOfWork->getEntityChangeSet($entite) as $champ => $valeurs) {
                $anciennes[$champ] = $this->normaliser($entityManager, $valeurs[0] ?? null);
                $nouvelles[$champ] = $this->normaliser($entityManager, $valeurs[1] ?? null);
            }

            if ($anciennes === []) {
                // Changement purement relationnel (collection seule) : rien à journaliser.
                continue;
            }

            $this->injecter($entityManager, $unitOfWork, $this->auditTrail->construire(
                action: Action::MODIFICATION,
                utilisateur: self::UTILISATEUR,
                application: self::APPLICATION,
                entite: $this->nomCourt($entite),
                idEntite: $this->identifiant($entityManager, $entite),
                anciennesValeurs: $anciennes,
                nouvellesValeurs: $nouvelles,
            ));
        }

        foreach ($unitOfWork->getScheduledEntityDeletions() as $entite) {
            if (!$entite instanceof Audited) {
                continue;
            }

            // Suppression : la ligne disparaît de la base, on garde donc le
            // snapshot INTÉGRAL de l'état d'origine, pas un diff.
            $anciennes = [];
            foreach ($unitOfWork->getOriginalEntityData($entite) as $champ => $valeur) {
                $anciennes[$champ] = $this->normaliser($entityManager, $valeur);
            }

            $this->injecter($entityManager, $unitOfWork, $this->auditTrail->construire(
                action: Action::SUPPRESSION,
                utilisateur: self::UTILISATEUR,
                application: self::APPLICATION,
                entite: $this->nomCourt($entite),
                idEntite: $this->identifiant($entityManager, $entite),
                anciennesValeurs: $anciennes,
                nouvellesValeurs: null,
            ));
        }

        // Volontairement AUCUNE boucle sur getScheduledEntityInsertions() : voir
        // la règle 1 de l'en-tête de classe.
    }

    /**
     * Injecte l'entrée dans le flush DÉJÀ EN COURS. `persist()` l'enregistre
     * comme nouvelle, `computeChangeSet()` la fait entrer dans les requêtes SQL
     * que Doctrine est en train de préparer. Surtout pas `flush()`.
     */
    private function injecter(
        EntityManagerInterface $entityManager,
        UnitOfWork $unitOfWork,
        AuditLog $auditLog,
    ): void {
        $entityManager->persist($auditLog);

        // ClassMetadata de Doctrine\ORM\Mapping, et non celui de
        // Doctrine\Persistence\Mapping : c'est le type exigé par
        // UnitOfWork::computeChangeSet() et rendu par getClassMetadata().
        // Le second est son parent — le code tournait, mais l'annotation
        // désignait un type trop large pour une analyse statique.
        /** @var ClassMetadata<AuditLog> $metadonnees */
        $metadonnees = $entityManager->getClassMetadata(AuditLog::class);
        $unitOfWork->computeChangeSet($metadonnees, $auditLog);
    }

    private function nomCourt(object $entite): string
    {
        return (new \ReflectionClass($entite))->getShortName();
    }

    /**
     * Identifiant générique — aucune entité n'a le même nom de getter d'ID
     * (getIdMagasinier(), getIdProduit()…), on passe donc par les métadonnées.
     * Les 18 entités ont une clé primaire mono-colonne ; le cas composite est
     * traité par prudence, jamais rencontré ici.
     */
    private function identifiant(EntityManagerInterface $entityManager, object $entite): ?string
    {
        $valeurs = $entityManager->getClassMetadata($entite::class)->getIdentifierValues($entite);

        if ($valeurs === []) {
            return null;
        }

        if (\count($valeurs) > 1) {
            return implode('-', array_map(static fn (mixed $v): string => (string) $v, $valeurs));
        }

        $valeur = reset($valeurs);

        return $valeur === null ? null : (string) $valeur;
    }

    /**
     * Rend une valeur sûre pour `json_encode` (AuditLog encode les tableaux en
     * JSON) et lisible par un humain qui relit la piste d'audit :
     *  - date          → chaîne ISO 8601 (milliseconde conservée)
     *  - entité liée   → son seul identifiant, jamais l'objet sérialisé
     *  - enum          → sa valeur
     *  - scalaire/null → tel quel
     */
    private function normaliser(EntityManagerInterface $entityManager, mixed $valeur): mixed
    {
        if ($valeur === null || \is_scalar($valeur)) {
            return $valeur;
        }

        if ($valeur instanceof \DateTimeInterface) {
            return $valeur->format('Y-m-d\TH:i:s.vP');
        }

        if ($valeur instanceof \BackedEnum) {
            return $valeur->value;
        }

        if ($valeur instanceof \UnitEnum) {
            return $valeur->name;
        }

        if (\is_array($valeur)) {
            return array_map(fn (mixed $v): mixed => $this->normaliser($entityManager, $v), $valeur);
        }

        if (\is_object($valeur)) {
            // Association ManyToOne : on ne garde que l'identifiant. Un proxy
            // non initialisé porte déjà le sien — aucune requête déclenchée.
            if (!$entityManager->getMetadataFactory()->isTransient($valeur::class)) {
                return $this->identifiant($entityManager, $valeur);
            }

            if ($valeur instanceof \Stringable) {
                return (string) $valeur;
            }

            // Objet non mappé et non affichable : on trace au moins son type,
            // plutôt que de faire échouer json_encode() en plein flush.
            return $valeur::class;
        }

        // Ressource ou closure : rien d'exploitable dans une piste d'audit.
        return null;
    }
}
