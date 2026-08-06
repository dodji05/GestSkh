<?php

declare(strict_types=1);

namespace App\Application\Command;

/**
 * DTO d'une ligne du formulaire UC-M3-01 (saisie d'une entrée de stock).
 * `quantite` en string libre — pas de `Assert\Positive` redondant côté DTO :
 * RG-APP-04 (« La quantité reçue doit être supérieure à zéro. ») est une
 * règle métier avec son propre message, validée par `GestionnaireStock`
 * comme partout ailleurs (cf. `DemandeMouvement::$quantite`, même patron).
 */
final class LigneEntreeStockCommande
{
    public function __construct(
        public readonly string $idProduit,
        public readonly string $quantite,
    ) {
    }
}
