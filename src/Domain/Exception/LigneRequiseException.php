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

    /**
     * RG-VTE-01 (colonne "Portée" de la matrice, lignes) : un bon de commande
     * doit comporter au moins une ligne — message dédié fourni par la
     * matrice pour ce cas (brief Tâche 1 M4), contrairement à
     * `pourEntreeStock()` qui avait dû en dériver un.
     */
    public static function pourCommande(): self
    {
        return new self('Le bon de commande doit comporter au moins une ligne.');
    }

    /**
     * Cas non couvert par un message dédié de la matrice : toutes les lignes
     * d'un bon de livraison filtrées à zéro (ex. quantités toutes nulles ou
     * négatives retirées avant validation). Aucune règle RG-VTE ne porte ce
     * texte précis — message dérivé, cohérent avec `pourEntreeStock()` (même
     * décision de documentation que celle-ci, CLAUDE.md règle 8 : signalé
     * plutôt qu'inventé silencieusement).
     */
    public static function pourBonLivraison(): self
    {
        return new self('Un bon de livraison doit comporter au moins une ligne.');
    }
}
