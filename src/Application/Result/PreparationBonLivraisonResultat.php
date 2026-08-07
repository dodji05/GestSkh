<?php

declare(strict_types=1);

namespace App\Application\Result;

use App\Domain\Entity\Commande;

/**
 * Résultat de `PreparerBonLivraisonUseCase::execute()` (UC-M4-01, étape 4,
 * T10 — LECTURE SEULE). Porte la commande d'origine et les lignes proposées
 * pour le préremplissage du BL — forme pensée pour être directement
 * réutilisable par la Tâche 4 (validation) : `lignes` porte déjà tout ce
 * qu'il faut pour construire les champs cachés/prérempli d'un formulaire
 * (produit, référence, libellé, quantité commandée, déjà livrée et restant
 * à livrer) sans que la Tâche 4 ait besoin de recalculer quoi que ce soit
 * ni de retourner consulter `LigneCdeRepository`/`LigneBLRepository` —
 * seulement de faire confiance à `restantALivrer` comme valeur MAXIMALE
 * proposée par ligne (RG-VTE-24 reste vérifiée par le use case de
 * validation de la Tâche 4 au moment de l'écriture, ce DTO ne fait
 * qu'informer l'affichage).
 *
 * `estVide()` : commodité pour le contrôleur/gabarit — une commande sans
 * aucune ligne restante à livrer ne devrait normalement pas apparaître dans
 * `EtatCommandeCalculateur::commandesNonSoldeesVisiblesPar()` (contradiction
 * si elle survient : signalée, pas masquée, cf. rapport de tâche), mais
 * l'accès direct par ID (route `preparer-bl`) reste possible pour une
 * commande soldée entre-temps (concurrence) — le gabarit doit pouvoir
 * l'afficher proprement plutôt que planter sur une liste vide.
 */
final class PreparationBonLivraisonResultat
{
    /**
     * @param list<LignePreparationBonLivraison> $lignes
     */
    public function __construct(
        public readonly Commande $commande,
        public readonly array $lignes,
    ) {
    }

    public function estVide(): bool
    {
        return [] === $this->lignes;
    }
}
