<?php

declare(strict_types=1);

namespace App\Domain\Exception;

/**
 * RG-REF-11 : transfert refusé si le magasin de destination est le magasin
 * actuel, ou si le produit figure dans un inventaire en cours.
 */
final class TransfertProduitRefuseException extends \DomainException
{
    /**
     * Aucun texte exact fourni par la matrice des règles pour ce cas précis
     * (seul le cas « inventaire en cours » en a un) — formulation alignée sur
     * le style des autres messages RG-REF de la même règle.
     */
    public static function versLeMemeMagasin(): self
    {
        return new self('Le produit est déjà rattaché à ce magasin.');
    }

    public static function produitEnInventaireEnCours(string $numeroInventaire): self
    {
        return new self(sprintf(
            'Le produit figure dans l\'inventaire %s en cours.',
            $numeroInventaire,
        ));
    }
}
