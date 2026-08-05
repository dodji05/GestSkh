<?php

declare(strict_types=1);

namespace App\Domain\Exception;

/** RG-REF-03 : tout produit appartient obligatoirement à un magasin. */
final class MagasinObligatoireException extends \DomainException
{
    public static function pourProduit(): self
    {
        return new self('Veuillez sélectionner le magasin du produit.');
    }
}
