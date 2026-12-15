<?php

declare(strict_types=1);

namespace App\Domain\Exception;

/**
 * Défense en profondeur contre un formulaire trafiqué (identifiant de
 * produit inconnu), même patron que `FournisseurIntrouvableException` —
 * le sélecteur réel (écran de régularisation de stock) ne propose jamais un
 * produit inexistant.
 */
final class ProduitIntrouvableException extends \DomainException
{
    public static function pourIdentifiant(string $idProduit): self
    {
        return new self(sprintf('Produit introuvable (identifiant %s).', $idProduit));
    }
}
