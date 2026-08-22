<?php

declare(strict_types=1);

namespace App\Application\Result;

use App\Domain\Entity\Commande;

/**
 * Résultat de `ModifierCommandeUseCase::execute()` — même patron que
 * `CreerCommandeResultat` : la commande MISE À JOUR (même IDCommande, pas
 * une nouvelle entité — contrairement à `ModifierAnnulerEntreeStockResultat`
 * qui recrée une nouvelle entrée, une commande sans BL ne touche jamais le
 * stock donc une simple mise à jour en place suffit).
 */
final class ModifierCommandeResultat
{
    public function __construct(
        public readonly Commande $commande,
    ) {
    }
}
