<?php

declare(strict_types=1);

namespace App\Domain\Exception;

use App\Domain\Entity\Inventaire;

/**
 * RG-INV-10 : un inventaire validé est immuable — aucune transition
 * sortante, toute tentative de modification (ajout/modification de ligne,
 * re-validation) est refusée. Message exact de la matrice des règles
 * (docs/Lot2/07_Matrice_Regles_Metier.md) — CLAUDE.md règle 8.
 *
 * DÉCISION (au-delà de ce que documente la matrice — RG-INV-10 ne couvre
 * littéralement que le statut `VALIDE`, la matrice est muette sur `ANNULE`) :
 * ce même message est réutilisé pour une tentative de modification sur un
 * inventaire `ANNULE`, plutôt que d'inventer un second message. Justification :
 * - Le nom de la factory (`pour(Inventaire $inventaire)`) et le message sont
 *   volontairement formulés autour de « n'est pas modifiable » plutôt que
 *   spécifiquement « validé » dans la logique d'appel — mais le TEXTE exact
 *   de la matrice, lui, mentionne littéralement « validé ». Renvoyer ce texte
 *   pour un inventaire `ANNULE` est donc une approximation, pas une
 *   correspondance exacte au sens strict de CLAUDE.md règle 8.
 * - RG-INV-11 confirme qu'un inventaire `ANNULE` n'a, comme `VALIDE`, aucune
 *   transition sortante (« Lignes conservées pour trace ») : le régime
 *   applicatif des deux statuts terminaux est identique (immuable, appelant
 *   doit ouvrir un nouvel inventaire pour corriger).
 * - Un message dédié pour `ANNULE` (« Un inventaire annulé ne peut pas être
 *   modifié. ») n'est écrit NULLE PART dans la matrice — l'inventer serait
 *   une violation plus grave de la règle 8 (texte non vérifié contre la
 *   matrice) que de réutiliser un message existant proche sémantiquement.
 * SIGNALÉ, PAS TRANCHÉ UNILATÉRALEMENT (CLAUDE.md « Méthode de travail ») :
 * si le porteur de projet souhaite un message distinct pour `ANNULE`, une
 * factory `pourAnnule()` dédiée devra être ajoutée avec le texte qu'il
 * validera — ne pas l'inventer ici.
 */
final class InventaireNonEnCoursException extends \DomainException
{
    public static function pour(Inventaire $inventaire): self
    {
        return new self('Un inventaire validé ne peut pas être modifié.');
    }
}
