<?php

declare(strict_types=1);

namespace App\Domain\Exception;

use App\Domain\Entity\Produit;

/**
 * RG-APP-07 : annulation d'une entrée de stock bloquée si le stock actuel du
 * produit est déjà descendu sous la quantité à retirer (mouvements
 * intermédiaires depuis l'entrée) — la compensation est le seul recours,
 * même logique que RG-STK-05 (le stock ne peut jamais devenir négatif).
 * Utilisée par la Tâche 3 (annulation d'entrée de stock), créée ici.
 */
final class AnnulationEntreeImpossibleException extends \DomainException
{
    public static function pour(Produit $produit, string $stockRestant, string $quantiteARetirer): self
    {
        return new self(sprintf(
            "Impossible d'annuler : %s n'a plus que %s en stock sur %s à retirer. Utilisez une compensation.",
            $produit->getReference() ?? '?',
            $stockRestant,
            $quantiteARetirer,
        ));
    }
}
