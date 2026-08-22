<?php

declare(strict_types=1);

namespace App\Domain\Exception;

/**
 * Garde-fou de `ModifierCommandeUseCase` (docs/superpowers/specs/2026-08-22-confirmation-bl-et-modification-bc-design.md,
 * §3) : un bon de commande n'est modifiable que tant qu'AUCUN bon de
 * livraison n'y est associé (`EtatCommandeCalculateur::etatLivraison() ===
 * 'ENREGISTREE'`). Une commande seule ne touche jamais le stock (CLAUDE.md,
 * invariants du stock) — dès qu'un BL existe, même partiel, la modifier
 * romprait la cohérence entre les lignes de commande et les mouvements déjà
 * générés. Même patron structurel que `AnnulationEntreeImpossibleException`
 * (M3) : levée par le use case AVANT toute écriture, jamais une contrainte
 * `Assert` côté DTO.
 */
final class CommandeDejaLivreeException extends \DomainException
{
    public static function pourModification(): self
    {
        return new self('Cette commande a déjà été livrée, elle ne peut plus être modifiée.');
    }
}
