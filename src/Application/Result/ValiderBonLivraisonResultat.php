<?php

declare(strict_types=1);

namespace App\Application\Result;

use App\Domain\Entity\BonLivraison;

/**
 * Résultat de `ValiderBonLivraisonUseCase::execute()` (UC-M4-01, étapes 5-7).
 *
 * Ne porte que le `BonLivraison` créé — même décision que
 * `CreerCommandeResultat`/`SaisirEntreeStockResultat` : aucun signal non
 * bloquant à remonter pour ce sous-lot, les lignes créées restent
 * accessibles via `LigneBL` (relation inverse) si un futur écran en a
 * besoin (YAGNI).
 *
 * Répertoire séparé de `Application/Command` (entrée) et `Application/UseCase`
 * (services, scannés par `ArchitectureRulesTest::testAr06…`) — même
 * justification que les autres DTO de ce répertoire.
 */
final class ValiderBonLivraisonResultat
{
    public function __construct(
        public readonly BonLivraison $bonLivraison,
    ) {
    }
}
