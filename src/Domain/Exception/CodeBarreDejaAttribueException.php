<?php

declare(strict_types=1);

namespace App\Domain\Exception;

use App\Domain\Entity\Produit;

/**
 * RG-REF-13 : unicité du code-barre garantie applicativement avant
 * attribution (aucune contrainte UNIQUE en base, cohabitation WinDev).
 */
final class CodeBarreDejaAttribueException extends \DomainException
{
    public static function pour(Produit $produit): self
    {
        return new self(sprintf(
            'Ce code-barre est déjà attribué au produit %s.',
            $produit->getReference() ?? '?',
        ));
    }
}
