<?php

declare(strict_types=1);

namespace App\Application\Command;

/**
 * DTO d'une ligne du formulaire UC-M4-01 (Cas 1, saisie d'un bon de
 * commande). Patron identique à `LigneEntreeStockCommande` (M3) :
 * `quantite` en string libre — RG-VTE-02 (« La quantité commandée doit être
 * supérieure à zéro. ») est une règle métier avec son propre message, levée
 * par le use case, pas par une contrainte `Assert` côté DTO.
 */
final class LigneCommandeCommande
{
    public function __construct(
        public readonly string $idProduit,
        public readonly string $quantite,
    ) {
    }
}
