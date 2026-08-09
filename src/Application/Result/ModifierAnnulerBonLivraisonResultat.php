<?php

declare(strict_types=1);

namespace App\Application\Result;

use App\Domain\Entity\BonLivraison;

/**
 * Résultat de `ModifierAnnulerBonLivraisonUseCase::execute()` (UC-M4-06/07).
 *
 * Même patron que `ModifierAnnulerEntreeStockResultat` (M3) :
 * `nouveauBonLivraison` est `null` pour une annulation pure (T14) — le BL
 * d'origine a été supprimé et rien ne le remplace. Il porte le nouveau
 * `BonLivraison` recréé pour une modification (T13) — le BL d'origine, lui,
 * n'existe plus en base à la fin de la transaction (CLAUDE.md, mécanisme de
 * modification d'un document validé : suppression physique puis recréation,
 * jamais un UPDATE en place).
 */
final class ModifierAnnulerBonLivraisonResultat
{
    public function __construct(
        public readonly ?BonLivraison $nouveauBonLivraison,
    ) {
    }
}
