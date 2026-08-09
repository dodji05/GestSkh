<?php

declare(strict_types=1);

namespace App\Application\Command;

/**
 * DTO d'une ligne du formulaire UC-M4-02/03 (Cas 2 `SBC` : livraison sans
 * bon de commande — le BL est saisi directement, le BC est auto-généré avec
 * un numéro PROVISOIRE, `EstRegularise=0`, présenté ultérieurement à la
 * régularisation — CLAUDE.md « Les trois workflows de vente »). Patron
 * identique à `LigneVenteDirecteCommande` (sous-lot ②, Cas 3 `VD`) :
 * `quantite` en string libre, même raisonnement — la ligne saisie ici est
 * une ligne de LIVRAISON (le BC auto-généré n'a pas de saisie de ligne
 * propre, ses lignes sont dérivées de celles du BL).
 */
final class LigneLivraisonSansBonCommandeCommande
{
    public function __construct(
        public readonly string $idProduit,
        public readonly string $quantite,
    ) {
    }
}
