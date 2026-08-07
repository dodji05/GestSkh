<?php

declare(strict_types=1);

namespace App\Domain\Exception;

use App\Domain\Entity\Produit;

/**
 * RG-VTE-20 : la quantité livrée cumulée pour un produit ne peut jamais
 * dépasser la quantité commandée (Σ livré ≤ Σ commandé par couple
 * IDCommande/IDProduit, CLAUDE.md « Cas 1 »). Levée par le use case de
 * validation du BL (Tâche 3), à partir des agrégations
 * `LigneCdeRepository::quantiteCommandeeParProduit()` et
 * `LigneBLRepository::quantiteLivreeParProduit()`.
 */
final class QuantiteLivreeExcedentaireException extends \DomainException
{
    public static function pour(Produit $produit, int $dejaLivre, int $commande, int $reste): self
    {
        return new self(sprintf(
            '%s : %d déjà livré(s) sur %d commandé(s). Vous ne pouvez pas livrer plus de %d.',
            $produit->getReference() ?? '?',
            $dejaLivre,
            $commande,
            $reste,
        ));
    }
}
