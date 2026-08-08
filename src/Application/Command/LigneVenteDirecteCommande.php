<?php

declare(strict_types=1);

namespace App\Application\Command;

/**
 * DTO d'une ligne du formulaire UC-M4-02 (Cas 3 `VD` : vente directe, BC
 * auto-généré et auto-régularisé immédiatement — CLAUDE.md « Les trois
 * workflows de vente »). `quantite` en string libre, même patron que
 * `LigneBonLivraisonCommande`/`LigneCommandeCommande`/`DemandeMouvement::$quantite` :
 * la ligne saisie ici est une ligne de LIVRAISON (le BC auto-généré n'a pas
 * de saisie de ligne propre, ses lignes sont dérivées de celles du BL —
 * SFD UC-M4-02/03, « Client, date, lignes livrées »).
 */
final class LigneVenteDirecteCommande
{
    public function __construct(
        public readonly string $idProduit,
        public readonly string $quantite,
    ) {
    }
}
