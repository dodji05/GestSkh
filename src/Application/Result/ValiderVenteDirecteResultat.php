<?php

declare(strict_types=1);

namespace App\Application\Result;

use App\Domain\Entity\BonLivraison;
use App\Domain\Entity\Commande;

/**
 * Résultat de `ValiderVenteDirecteUseCase::execute()` (UC-M4-02/03, Cas 3
 * `VD`). Contrairement à `ValiderBonLivraisonResultat` (sous-lot ①, Cas 1 —
 * un seul document, le BC préexiste déjà et n'est pas recréé), la vente
 * directe crée DEUX documents dans le même geste transactionnel : le
 * `BonLivraison` saisi par l'utilisateur ET la `Commande` auto-générée
 * (numéro provisoire `GenerateurNumeroBonCommandeAuto`, auto-régularisée
 * immédiatement — CLAUDE.md « Les trois workflows de vente »). Le
 * contrôleur (Tâche 2) a besoin des deux : le `BonLivraison` pour la
 * redirection/l'affichage standard, la `Commande` pour présenter à
 * l'utilisateur le numéro de BC auto-généré (écran de confirmation —
 * cohérent avec le fait qu'aucune saisie utilisateur ne produit ce numéro,
 * à la différence du Cas 1 où le n° de BC est fourni par le client).
 */
final class ValiderVenteDirecteResultat
{
    public function __construct(
        public readonly BonLivraison $bonLivraison,
        public readonly Commande $commande,
    ) {
    }
}
