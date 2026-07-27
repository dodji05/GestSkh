<?php

declare(strict_types=1);

namespace App\Infrastructure\Audit;

use App\Domain\Entity\AuditLog;

/**
 * Point d'entrée unique de construction des entrées d'audit (RG-AUD-02).
 * Ne persiste ni ne flush : l'appelant décide (étage 1 : persist+flush hors
 * flush en cours ; étage 2 : injection dans l'UnitOfWork d'un flush déjà en
 * cours, voir AuditableEntityListener — jamais de flush() imbriqué).
 */
final class AuditTrail
{
    /**
     * Fragments de nom de champ jamais journalisés (RG-AUD-07).
     *
     * On compare par SOUS-CHAÎNE et sans tenir compte de la casse, plutôt que
     * par égalité stricte sur une liste fermée. La liste fermée
     * (`password`, `motDePasse`, `MotDePasse`) laissait passer tout ce qu'un
     * appelant peut raisonnablement écrire un jour : `plainPassword`,
     * `passwordHash`, `newPassword`, `PASSWORD`, `ancienMotDePasse`…
     *
     * Un filtre de sécurité doit échouer du côté sûr : mieux vaut retirer un
     * champ anodin dont le nom contient « password » que d'en journaliser un
     * qui contient un secret.
     */
    private const FRAGMENTS_SENSIBLES = ['password', 'motdepasse'];

    public function construire(
        Action $action,
        string $utilisateur,
        string $application,
        ?string $sessionId = null,
        ?string $entite = null,
        ?string $idEntite = null,
        ?string $numDocument = null,
        ?string $idMagasin = null,
        ?string $motif = null,
        ?array $anciennesValeurs = null,
        ?array $nouvellesValeurs = null,
    ): AuditLog {
        return new AuditLog(
            dateAction: new \DateTimeImmutable(),
            utilisateur: $utilisateur,
            action: $action->value,
            application: $application,
            sessionId: $sessionId,
            entite: $entite,
            idEntite: $idEntite,
            numDocument: $numDocument,
            idMagasin: $idMagasin,
            motif: $motif,
            anciennesValeurs: $this->rédigerValeursSensibles($anciennesValeurs),
            nouvellesValeurs: $this->rédigerValeursSensibles($nouvellesValeurs),
        );
    }

    /**
     * @param array<string, mixed>|null $valeurs
     * @return array<string, mixed>|null
     */
    private function rédigerValeursSensibles(?array $valeurs): ?array
    {
        if ($valeurs === null) {
            return null;
        }

        return $this->rédigerRécursivement($valeurs);
    }

    /**
     * Retire, à TOUS les niveaux d'imbrication, les clés dont le nom trahit un
     * mot de passe.
     *
     * La récursion n'est pas théorique : un appelant qui passe
     * `['identifiants' => ['password' => '…']]` — forme naturelle dès qu'une
     * entité est sérialisée en profondeur — aurait vu le secret journalisé par
     * l'ancien filtre, qui ne regardait que le premier niveau.
     *
     * Les clés entières sont laissées telles quelles : seule une clé chaîne
     * peut nommer un champ. L'ordre et les clés survivantes sont préservés.
     *
     * @param array<array-key, mixed> $valeurs
     * @return array<array-key, mixed>
     */
    private function rédigerRécursivement(array $valeurs): array
    {
        $rédigées = [];

        foreach ($valeurs as $clé => $valeur) {
            if (\is_string($clé) && $this->cléEstSensible($clé)) {
                continue;
            }

            $rédigées[$clé] = \is_array($valeur)
                ? $this->rédigerRécursivement($valeur)
                : $valeur;
        }

        return $rédigées;
    }

    private function cléEstSensible(string $clé): bool
    {
        foreach (self::FRAGMENTS_SENSIBLES as $fragment) {
            if (stripos($clé, $fragment) !== false) {
                return true;
            }
        }

        return false;
    }
}
