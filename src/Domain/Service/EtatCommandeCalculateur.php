<?php

declare(strict_types=1);

namespace App\Domain\Service;

use App\Domain\Entity\Commande;
use App\Infrastructure\Repository\CommandeRepository;

/**
 * UC-M4-01, étape 4 (docs/Lot2/05_SFD) — service de domaine PUR encapsulant
 * la notion d'« état » d'une commande (soldée ou non). Volontairement TRÈS
 * mince pour l'instant (Décision #7 du plan, YAGNI) : ce sous-lot n'a besoin
 * QUE du listing des commandes non soldées visibles par un périmètre magasin
 * — pas d'une modélisation riche des deux axes d'état de
 * `docs/Lot1/03_Etats_Documents.md` (`Esttraite`/`EstCompleted` d'un côté,
 * solde livré/commandé de l'autre). Un futur sous-lot qui aurait besoin de
 * plus (ex: état combiné pour un tableau de bord) enrichira CE service
 * plutôt que d'en écrire un second — pas de méthode spéculative ajoutée par
 * anticipation.
 *
 * PAS un repository : `CommandeRepository::listerNonSolderesVisiblesPar()`
 * (Tâche 1) fait déjà tout le travail de requête + agrégation (délégation
 * pure à `LigneCdeRepository`/`LigneBLRepository`, RG-VTE-20). Ce service
 * existe comme point d'entrée DOMAIN pour le contrôleur — même séparation
 * de responsabilité que `GestionnaireStock` (Domain\Service) qui délègue
 * lui-même ses lectures à des repositories Infrastructure.
 */
final class EtatCommandeCalculateur
{
    public function __construct(
        private readonly CommandeRepository $commandeRepository,
    ) {
    }

    /**
     * Commandes non soldées (au moins un produit avec Σ livré < Σ commandé)
     * visibles par l'utilisateur — cloisonnement déjà appliqué par le
     * repository (retour `[]` si non-admin sans magasin visible, filtre
     * `IN (IDMagasin)` sinon).
     *
     * @return list<Commande>
     */
    public function commandesNonSoldeesVisiblesPar(PerimetreMagasin $perimetre): array
    {
        return $this->commandeRepository->listerNonSolderesVisiblesPar($perimetre);
    }
}
