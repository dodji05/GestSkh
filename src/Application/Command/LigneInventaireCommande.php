<?php

declare(strict_types=1);

namespace App\Application\Command;

/**
 * DTO d'une ligne du formulaire UC-M6-01 (création d'inventaire, mode
 * « sélection de produits précis » — RG-INV-01). Même patron minimal que
 * `LigneEntreeStockCommande` (M3) : un seul champ, `idProduit`, aucune
 * quantité ici — `QtéThéorique` n'est PAS une saisie utilisateur, c'est une
 * lecture calculée de `Stock.QtéEnStock` faite par le use case
 * (`CreerInventaireUseCase`), jamais portée par ce DTO.
 */
final class LigneInventaireCommande
{
    public function __construct(
        public readonly string $idProduit,
    ) {
    }
}
