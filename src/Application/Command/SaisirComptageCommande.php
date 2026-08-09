<?php

declare(strict_types=1);

namespace App\Application\Command;

/**
 * DTO de saisie du formulaire UC-M6-02 (comptage d'un inventaire `EN_COURS`).
 * Aucun `idInventaire` ici : l'inventaire ciblé est résolu par le contrôleur
 * (route/permission/cloisonnement) et passé déjà résolu à
 * `SaisirComptageUseCase::execute(Inventaire $inventaire, ...)` — même
 * patron que `ValiderBonLivraisonUseCase::execute(Commande $commande, ...)`
 * (M4), qui évite deux chemins de résolution divergents (IDOR potentiel).
 *
 * @param list<LigneComptageCommande> $lignes
 */
final class SaisirComptageCommande
{
    public function __construct(
        public readonly array $lignes,
    ) {
    }
}
