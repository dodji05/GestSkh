<?php

declare(strict_types=1);

namespace App\Application\Result;

use App\Domain\Entity\Commande;

/**
 * Résultat de `CreerCommandeUseCase::execute()` (UC-M4-01, étapes 1-3).
 *
 * Ne porte que la commande créée — même décision que
 * `SaisirEntreeStockResultat` (M3) : aucun signal non bloquant à remonter
 * pour ce sous-lot, les lignes créées restent accessibles via `LigneCde`
 * (relation inverse) si un futur écran en a besoin (YAGNI).
 *
 * Répertoire séparé de `Application/Command` (entrée) et `Application/UseCase`
 * (services, scannés par `ArchitectureRulesTest::testAr06…`) — même
 * justification que `SaisirEntreeStockResultat`.
 */
final class CreerCommandeResultat
{
    public function __construct(
        public readonly Commande $commande,
    ) {
    }
}
