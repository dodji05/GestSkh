<?php

declare(strict_types=1);

namespace App\Application\Command;

/**
 * DTO d'une ligne du formulaire UC-M4-01 (Cas 1, saisie d'un bon de
 * livraison rattaché à un bon de commande existant). `quantite` en string
 * libre, même patron que `LigneCommandeCommande`/`LigneEntreeStockCommande` :
 * RG-VTE-20 (Σ livré ≤ Σ commandé) est une règle métier levée par le use
 * case, pas une contrainte DTO.
 */
final class LigneBonLivraisonCommande
{
    public function __construct(
        public readonly string $idProduit,
        public readonly string $quantite,
    ) {
    }
}
