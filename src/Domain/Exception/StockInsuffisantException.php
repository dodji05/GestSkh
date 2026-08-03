<?php

declare(strict_types=1);

namespace App\Domain\Exception;

use App\Domain\Entity\Produit;

/** RG-STK-05 : le stock ne peut jamais devenir négatif. */
final class StockInsuffisantException extends \DomainException
{
    public static function pour(Produit $produit, string $disponible, string $demande): self
    {
        return new self(sprintf(
            'Stock insuffisant pour %s : disponible %s, demandé %s.',
            $produit->getReference() ?? '?',
            $disponible,
            $demande,
        ));
    }
}
