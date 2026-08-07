<?php

declare(strict_types=1);

namespace App\Application\Result;

use App\Domain\Entity\EntreeStock;

/**
 * Résultat de `SaisirEntreeStockUseCase::execute()`.
 *
 * Ne porte que l'entrée créée : contrairement à
 * `CreerModifierProduitResultat` (signal RG-REF-02 non bloquant à
 * transformer en flash), UC-M3-01 n'a aucun signal non bloquant équivalent à
 * remonter au contrôleur — les lignes créées et les mouvements de stock
 * restent accessibles via `EntreeStock` (relation inverse côté
 * `LigneEntreStock`) si un futur écran en a besoin, YAGNI ici.
 *
 * Répertoire séparé de `Application/Command` (entrée) et `Application/UseCase`
 * (services, scannés par `ArchitectureRulesTest::testAr06…`) — même
 * justification que `CreerModifierProduitResultat`.
 */
final class SaisirEntreeStockResultat
{
    public function __construct(
        public readonly EntreeStock $entreeStock,
    ) {
    }
}
