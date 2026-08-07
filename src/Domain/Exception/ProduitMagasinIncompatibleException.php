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

    /**
     * RG-VTE-04 : un produit d'un magasin ne peut pas figurer sur un document
     * de vente d'un autre magasin, sauf document marqué « commun » (CLAUDE.md
     * § Cloisonnement par magasin) — message distinct de `pour()` (M3,
     * RG-APP-05) qui invite explicitement à cocher la case « document
     * commun », option qui n'existe pas côté entrée de stock.
     */
    public static function pourVente(Magasin $magasin): self
    {
        return new self(sprintf(
            'Ce produit appartient au magasin %s. Cochez "document commun" pour mélanger les magasins.',
            $magasin->getNomMagasin() ?? '?',
        ));
    }
}
