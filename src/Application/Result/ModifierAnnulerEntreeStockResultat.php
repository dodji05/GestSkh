<?php

declare(strict_types=1);

namespace App\Application\Result;

use App\Domain\Entity\EntreeStock;

/**
 * Résultat de `ModifierAnnulerEntreeStockUseCase::execute()` (UC-M3-02).
 *
 * `nouvelleEntreeStock` est `null` pour une annulation pure (T22) : l'entrée
 * d'origine a été supprimée et rien ne la remplace. Elle porte la nouvelle
 * `EntreeStock` recréée pour une modification (T21) — l'entrée d'origine,
 * elle, n'existe plus en base à la fin de la transaction (CLAUDE.md,
 * mécanisme de modification d'un document validé : suppression physique
 * puis recréation, jamais un UPDATE en place).
 */
final class ModifierAnnulerEntreeStockResultat
{
    public function __construct(
        public readonly ?EntreeStock $nouvelleEntreeStock,
    ) {
    }
}
