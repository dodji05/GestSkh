<?php

declare(strict_types=1);

namespace App\Domain\Exception;

use App\Domain\Entity\Produit;

/**
 * RG-INV-03 : un produit ne figure qu'une fois dans un inventaire — contrôle
 * d'unicité à l'ajout de ligne. Message exact de la matrice des règles
 * (docs/Lot2/07_Matrice_Regles_Metier.md) — CLAUDE.md règle 8. Le message ne
 * nomme pas le produit (la matrice ne l'interpole pas) : `$produit` n'est
 * donc utilisé que pour la signature/le typage de la factory, pas dans le
 * message — cohérent avec le texte figé de la matrice, pas une omission.
 */
final class ProduitDejaDansInventaireException extends \DomainException
{
    public static function pour(Produit $produit): self
    {
        return new self('Ce produit figure déjà dans l\'inventaire.');
    }
}
