<?php

declare(strict_types=1);

namespace App\Application\Result;

use App\Domain\Entity\Produit;

/**
 * Résultat de `GenererCodesBarresManquantsUseCase::execute()` — les produits
 * dont le code-barre a RÉELLEMENT été régénéré. Les identifiants soumis qui
 * ne correspondaient plus à un candidat éligible au moment de l'exécution
 * (introuvable, ou plus dans la liste — cf. docblock de `execute()`) sont
 * silencieusement absents de cette liste, pas signalés comme une erreur.
 */
final class GenerationCodesBarresResultat
{
    /**
     * @param list<Produit> $produitsRegeneres
     */
    public function __construct(
        public readonly array $produitsRegeneres,
    ) {
    }
}
