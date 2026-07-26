<?php

declare(strict_types=1);

namespace App\Domain\Entity;

/**
 * Marqueur : une entité qui l'implémente entre dans le filet de sécurité de
 * l'audit (AuditableEntityListener::onFlush, étage 2). Liste blanche explicite,
 * volontaire — jamais de découverte implicite par convention de nom.
 *
 * Interface vide à dessein : elle ne demande aucun comportement à l'entité,
 * elle exprime seulement une décision (« cette entité est surveillée »).
 *
 * MouvementStock et AuditLog ne doivent JAMAIS l'implémenter : auditer l'audit
 * lui-même n'a pas de sens et casserait l'immuabilité (CLAUDE.md règle 6).
 */
interface Audited
{
}
