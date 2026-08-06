<?php

declare(strict_types=1);

namespace App\Domain\Exception;

/**
 * RG-REF-07 : alerte non bloquante (⚠️, pas ⛔) proposée avant la CRÉATION
 * d'un client ou d'un fournisseur dont le nom est jugé similaire (`DetecteurSimilarite`,
 * Tâche 1) à un tiers déjà existant. Message exact de la matrice des règles
 * (docs/Lot2/07_Matrice_Regles_Metier.md) — CLAUDE.md règle 8.
 *
 * N'empêche jamais définitivement l'enregistrement : le contrôleur réaffiche
 * le formulaire avec cette alerte et une case « confirmer malgré la
 * similarité » ; une seconde soumission avec cette case cochée
 * (`CreerModifierTiersCommande::$confirmerMalgreSimilarite`) contourne ce
 * contrôle et enregistre normalement. Une exception plutôt qu'un simple
 * champ du résultat : comme `ReferenceInvalideException`, elle interrompt la
 * transaction AVANT toute écriture — cohérent avec le fait qu'aucune
 * création partielle ne doit avoir lieu tant que l'utilisateur n'a pas
 * confirmé.
 */
final class SimilariteDetecteeException extends \DomainException
{
    public static function pour(string $nomSimilaire): self
    {
        return new self(sprintf(
            'Un tiers au nom similaire existe déjà : %s. Créer quand même ?',
            $nomSimilaire,
        ));
    }
}
