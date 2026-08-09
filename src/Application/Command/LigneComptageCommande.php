<?php

declare(strict_types=1);

namespace App\Application\Command;

/**
 * DTO d'une ligne du formulaire UC-M6-02 (saisie de comptage). `quantiteComptee`
 * en `string` libre — même patron que `LigneEntreeStockCommande::$quantite`
 * (M3) : pas de `Assert\PositiveOrZero` redondant côté DTO, RG-INV-05 (« la
 * quantité comptée ne peut pas être négative », zéro autorisé) est une règle
 * métier avec son propre message dédié
 * (`QuantiteInvalideException::pourComptageInventaire()`), validée par le
 * use case, pas par le validateur Symfony.
 */
final class LigneComptageCommande
{
    public function __construct(
        public readonly string $idLigneInventaire,
        public readonly string $quantiteComptee,
        public readonly ?string $commentaire,
    ) {
    }
}
