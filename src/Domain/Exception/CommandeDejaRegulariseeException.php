<?php

declare(strict_types=1);

namespace App\Domain\Exception;

/**
 * RG-VTE-09 : un bon de commande déjà régularisé (`EstRegularise=1`) ne peut
 * pas être régularisé à nouveau — contrôle bloquant (⛔), action
 * indisponible. Message exact de la matrice des règles
 * (docs/Lot2/07_Matrice_Regles_Metier.md) — CLAUDE.md règle 8, avec
 * interpolation de la date RÉELLE de régularisation
 * (`Commande.DateDeRegularisation`), formatée en `d/m/Y` — cohérence avec le
 * seul autre format de date déjà utilisé pour ce même champ dans le projet
 * (`GenerateurNumeroBonCommandeAuto::genererDepuisBL()`, docblock : « Format
 * de date : `d/m/Y` (ex. `14/01/2025`), et non `Y-m-d` ou `Ymd` »).
 */
final class CommandeDejaRegulariseeException extends \DomainException
{
    public static function dejaRegularisee(\DateTimeImmutable $date): self
    {
        return new self(sprintf(
            'Ce bon de commande a déjà été régularisé le %s.',
            $date->format('d/m/Y'),
        ));
    }
}
