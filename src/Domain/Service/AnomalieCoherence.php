<?php

declare(strict_types=1);

namespace App\Domain\Service;

use App\Domain\Entity\Produit;

final class AnomalieCoherence
{
    public function __construct(
        public readonly Produit $produit,
        public readonly string $type,
        public readonly string $detail,
    ) {
    }
}
