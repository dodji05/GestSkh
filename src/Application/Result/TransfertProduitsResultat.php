<?php

declare(strict_types=1);

namespace App\Application\Result;

use App\Domain\Entity\Produit;

/**
 * Résultat de `TransfererProduitsUseCase::execute()` — le lot de produits
 * effectivement transférés (tout ou rien : soit tous, soit une exception a
 * été levée avant tout enregistrement, cf. `wrapInTransaction()`).
 */
final class TransfertProduitsResultat
{
    /**
     * @param list<Produit> $produitsTransferes
     */
    public function __construct(
        public readonly array $produitsTransferes,
    ) {
    }
}
