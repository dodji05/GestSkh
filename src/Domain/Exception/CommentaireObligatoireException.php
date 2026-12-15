<?php

declare(strict_types=1);

namespace App\Domain\Exception;

/** RG-STK-11 : toute compensation exige un commentaire. */
final class CommentaireObligatoireException extends \DomainException
{
    public static function pourCompensation(): self
    {
        return new self('Un commentaire est obligatoire pour une compensation.');
    }

    /**
     * RG-INV-07 (M6) : toute ligne d'inventaire en écart (`QtéComptée` !=
     * `QtéThéorique`) exige un commentaire pour être validée — contrôle
     * ligne à ligne à la validation. Message exact de la matrice des règles
     * (docs/Lot2/07_Matrice_Regles_Metier.md) — CLAUDE.md règle 8, avec
     * interpolation de la référence produit et de l'écart signé (`$ecart`
     * porté en chaîne pour laisser l'appelant choisir le formatage du signe,
     * ex. `+3`/`-2`, la matrice ne précisant pas le format).
     */
    public static function pourEcartInventaire(string $reference, string $ecart): self
    {
        return new self(sprintf(
            'Ligne %s : un commentaire est obligatoire pour justifier l\'écart de %s.',
            $reference,
            $ecart,
        ));
    }

    /**
     * Même principe que `pourCompensation()` : une régularisation de stock
     * (demande du porteur de projet, 2026-12-15) est une correction
     * manuelle de `Stock.QtéEnStock` — le motif en est le « pourquoi »,
     * indispensable à la piste d'audit (04_Specification §3.1).
     */
    public static function pourRegularisationStock(): self
    {
        return new self('Un motif est obligatoire pour une régularisation de stock.');
    }
}
