<?php

declare(strict_types=1);

namespace App\Domain\Exception;

/**
 * RG-APP-01 : « Fournisseur, magasin et date sont obligatoires » — le texte
 * complet de la règle (colonne "Portée" de la matrice, `docs/Lot2/07_Matrice_Regles_Metier.md`)
 * ajoute « et au moins une ligne », jamais implémenté avant ce correctif
 * (revue finale de branche M3, finding I-3). La matrice ne fournit pas de
 * message dédié pour ce cas précis (son unique message affiché couvre
 * fournisseur/magasin/date) : message dérivé, cohérent avec le style du
 * projet (`MagasinObligatoireException::pourEntreeStock()`), documenté ici
 * plutôt qu'inventé silencieusement (CLAUDE.md règle 8).
 */
final class LigneRequiseException extends \DomainException
{
    public static function pourEntreeStock(): self
    {
        return new self('Une entrée doit comporter au moins une ligne.');
    }
}
