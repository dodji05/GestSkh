<?php

declare(strict_types=1);

namespace App\Domain\Exception;

use App\Domain\Entity\Magasin;

/**
 * RG-APP-05 : une ligne d'entrée de stock ne peut porter que sur un produit du
 * magasin de l'entrée — évite qu'un mouvement `LIVRAISON`/`APPROVISIONNEMENT`
 * (`MouvementStock.IDMagasin` vient toujours du produit, CLAUDE.md) ne parte
 * dans le mauvais magasin.
 */
final class ProduitMagasinIncompatibleException extends \DomainException
{
    public static function pour(Magasin $magasin): self
    {
        return new self(sprintf(
            'Ce produit appartient au magasin %s.',
            $magasin->getNomMagasin() ?? '?',
        ));
    }
}
