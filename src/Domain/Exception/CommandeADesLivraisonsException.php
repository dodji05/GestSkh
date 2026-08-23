<?php

declare(strict_types=1);

namespace App\Domain\Exception;

/**
 * RG-VTE-12 (docs/Lot2/07_Matrice_Regles_Metier.md:47) : un bon de commande
 * ayant au moins un bon de livraison rattaché ne peut pas être supprimé —
 * refus BLOQUANT, avant toute écriture. Message exact de la matrice
 * (CLAUDE.md règle 8).
 */
final class CommandeADesLivraisonsException extends \DomainException
{
    public static function pour(int $nombreLivraisons): self
    {
        return new self(sprintf(
            'Ce bon de commande a %d livraison(s). Annulez-les d\'abord.',
            $nombreLivraisons,
        ));
    }
}
