<?php

declare(strict_types=1);

namespace App\Application\Result;

use App\Domain\Entity\BonLivraison;
use App\Domain\Entity\Commande;

/**
 * Résultat de `ValiderLivraisonSansBonCommandeUseCase::execute()`
 * (UC-M4-02/03, Cas 2 `SBC`). Même structure que `ValiderVenteDirecteResultat`
 * (sous-lot ②, Cas 3 `VD`) : la livraison sans bon de commande crée aussi
 * DEUX documents dans le même geste transactionnel — le `BonLivraison` saisi
 * par l'utilisateur ET la `Commande` auto-générée (numéro PROVISOIRE
 * `GenerateurNumeroBonCommandeAuto`, `EstRegularise=0` — à la différence du
 * Cas 3 où elle est auto-régularisée immédiatement). Le contrôleur (Tâche 2)
 * a besoin des deux : le `BonLivraison` pour la redirection/l'affichage
 * standard, la `Commande` pour présenter à l'utilisateur le numéro
 * provisoire de BC auto-généré, en attente de régularisation ultérieure
 * (Tâche 3 de ce sous-lot).
 */
final class ValiderLivraisonSansBonCommandeResultat
{
    public function __construct(
        public readonly BonLivraison $bonLivraison,
        public readonly Commande $commande,
    ) {
    }
}
