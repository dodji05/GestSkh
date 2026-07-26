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
    /** Champs jamais journalisés, quelle que soit l'entité (RG-AUD-07). */
    private const CHAMPS_SENSIBLES = ['password', 'motDePasse', 'MotDePasse'];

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

        foreach (self::CHAMPS_SENSIBLES as $champ) {
            unset($valeurs[$champ]);
        }

        return $valeurs;
    }
}