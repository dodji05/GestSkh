<?php

declare(strict_types=1);

namespace App\Domain\Exception;

/**
 * RG-VTE-10 : alerte NON bloquante (⚠️, pas ⛔) déclenchée quand le numéro de
 * bon de commande saisi lors d'une régularisation existe déjà pour le même
 * client. Message exact de la matrice des règles
 * (docs/Lot2/07_Matrice_Regles_Metier.md) — CLAUDE.md règle 8. Patron
 * structurel EXACT de `SimilariteDetecteeException` (RG-REF-07, M2) :
 * n'empêche jamais définitivement l'enregistrement, le contrôleur réaffiche
 * le formulaire avec cette alerte et une case « confirmer malgré le doublon »
 * (`RegulariserCommandeCommande::$confirmerMalgreDoublon`) ; une seconde
 * soumission avec cette case cochée contourne ce contrôle et enregistre
 * normalement. Une exception plutôt qu'un simple champ du résultat : comme
 * `SimilariteDetecteeException`, elle interrompt la transaction AVANT toute
 * écriture — aucune régularisation partielle tant que l'utilisateur n'a pas
 * confirmé.
 */
final class NumeroBonCommandeDoublonException extends \DomainException
{
    public static function pour(): self
    {
        return new self('Ce numéro existe déjà pour ce client. Continuer ?');
    }
}
