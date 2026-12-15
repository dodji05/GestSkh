<?php

declare(strict_types=1);

namespace App\Domain\Exception;

use App\Domain\Entity\Produit;

/**
 * Une régularisation de stock (demande du porteur de projet, 2026-12-15)
 * exige une NOUVELLE quantité différente de l'actuelle — saisir la même
 * valeur ne corrige rien et ne doit pas générer de mouvement de stock vide
 * (RG-STK-06 impose de toute façon une `Quantité` strictement positive).
 */
final class RegularisationSansEcartException extends \DomainException
{
    public static function pour(Produit $produit): self
    {
        return new self(sprintf(
            'La nouvelle quantité est identique au stock actuel de %s : rien à régulariser.',
            $produit->getReference() ?? '?',
        ));
    }
}
