<?php

declare(strict_types=1);

namespace App\Domain\Exception;

/**
 * RG-APP-01 : « Fournisseur, magasin et date sont obligatoires. » —
 * `SaisirEntreeStockCommande::$idFournisseur` n'est vérifié par le
 * validateur Symfony que pour la présence d'une valeur non vide
 * (`Assert\NotBlank`), jamais pour son existence réelle en base : un
 * identifiant de fournisseur inexistant (formulaire trafiqué, fournisseur
 * supprimé entre le chargement du formulaire et la soumission) traversait
 * silencieusement `FournisseurRepository::find()` (retourne `null`) pour
 * créer une entrée SANS fournisseur (M-1, revue finale de branche M3).
 * Même message que `MagasinObligatoireException::pourEntreeStock()`
 * partage avec RG-APP-02 pour un idMagasin absent : la matrice ne prévoit
 * qu'un seul message pour l'ensemble fournisseur/magasin/date de RG-APP-01.
 */
final class FournisseurIntrouvableException extends \DomainException
{
    public static function pourEntreeStock(): self
    {
        return new self('Fournisseur, magasin et date sont obligatoires.');
    }
}
