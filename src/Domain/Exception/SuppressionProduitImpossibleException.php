<?php

declare(strict_types=1);

namespace App\Domain\Exception;

/**
 * RG-REF-06 : un produit référencé par un document ou un mouvement ne peut
 * pas être supprimé — protège du ON DELETE CASCADE de LigneCde/LigneBL vers
 * Produit (CLAUDE.md, points d'attention du schéma legacy).
 */
final class SuppressionProduitImpossibleException extends \DomainException
{
    public static function pour(int $nombreDocuments): self
    {
        return new self(sprintf(
            'Ce produit est utilisé dans %d document(s) : suppression impossible.',
            $nombreDocuments,
        ));
    }
}
