<?php

declare(strict_types=1);

namespace App\Domain\Exception;

/**
 * Garde-fou de `ModifierCommandeUseCase` (docs/superpowers/specs/2026-08-22-confirmation-bl-et-modification-bc-design.md,
 * §3) : couvre désormais DEUX garde-fous distincts, tous deux levés par le
 * use case AVANT toute écriture, jamais une contrainte `Assert` côté DTO.
 *
 * 1. État — un bon de commande n'est modifiable que tant qu'AUCUN bon de
 *    livraison n'y est associé (`EtatCommandeCalculateur::etatLivraison() ===
 *    'ENREGISTREE'`). Une commande seule ne touche jamais le stock
 *    (CLAUDE.md, invariants du stock) — dès qu'un BL existe, même partiel, la
 *    modifier romprait la cohérence entre les lignes de commande et les
 *    mouvements déjà générés.
 * 2. Type — seul un bon de commande du Cas 1 (`ALC`) peut être modifié par ce
 *    use case (I-2, revue finale sous-lot ①) : un BC de Cas 2 (`SBC`) ou
 *    Cas 3 (`VD`) contournerait sinon `REGULARISER_COMMANDE`, réservée à la
 *    secrétaire/admin.
 *
 * Même patron structurel que `AnnulationEntreeImpossibleException` (M3).
 */
final class CommandeDejaLivreeException extends \DomainException
{
    public static function pourModification(): self
    {
        return new self('Cette commande a déjà été livrée, elle ne peut plus être modifiée.');
    }

    public static function pourTypeNonModifiable(): self
    {
        return new self('Seul un bon de commande du Cas 1 (ALC) peut être modifié.');
    }
}
