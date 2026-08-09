<?php

declare(strict_types=1);

namespace App\Domain\Service;

use App\Domain\Entity\Commande;
use App\Infrastructure\Repository\BonLivraisonRepository;
use App\Infrastructure\Repository\CommandeRepository;
use App\Infrastructure\Repository\LigneBLRepository;
use App\Infrastructure\Repository\LigneCdeRepository;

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
        private readonly LigneCdeRepository $ligneCdeRepository,
        private readonly LigneBLRepository $ligneBLRepository,
        private readonly BonLivraisonRepository $bonLivraisonRepository,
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

    /**
     * Fix I-1 (revue finale whole-branch, sous-lot ⑤) — axe LIVRAISON
     * (`docs/Lot1/03_Etats_Documents.md` §1.1) : `ENREGISTREE` /
     * `PARTIELLEMENT_LIVREE` / `TOTALEMENT_LIVREE`.
     *
     * Déplacé depuis `RechercheVenteController::axeLivraison()` (CLAUDE.md
     * règle 3, aucune logique métier dans les contrôleurs) — c'est
     * exactement l'enrichissement anticipé par le docblock de cette classe
     * ci-dessus (« un futur sous-lot qui aurait besoin de plus enrichira CE
     * service »). Même agrégation par produit distinct que
     * `CommandeRepository::estNonSoldee()` (privée, RG-VTE-20 :
     * `LigneCdeRepository::quantiteCommandeeParProduit()` vs
     * `LigneBLRepository::quantiteLivreeParProduit()`), mais `estNonSoldee()`
     * ne distingue pas ENREGISTREE de PARTIELLEMENT_LIVREE (elle ne répond
     * qu'à « au moins un produit non soldé ? », pas « existe-t-il seulement
     * un BL ? ») — ce calcul à 3 valeurs reste donc distinct, ici plutôt que
     * dans le contrôleur.
     */
    public function etatLivraison(Commande $commande): string
    {
        $bonsLivraison = $this->bonLivraisonRepository->findBy(['commande' => $commande]);

        if ([] === $bonsLivraison) {
            return 'ENREGISTREE';
        }

        $lignes = $this->ligneCdeRepository->findBy(['commande' => $commande]);

        $produitsDejaVus = [];
        $touteslesLignesSoldees = true;

        foreach ($lignes as $ligne) {
            $produit = $ligne->getProduit();

            if (null === $produit) {
                continue;
            }

            $idProduit = $produit->getIdProduit();

            if (isset($produitsDejaVus[$idProduit])) {
                continue;
            }

            $produitsDejaVus[$idProduit] = true;

            $commandee = $this->ligneCdeRepository->quantiteCommandeeParProduit($commande, $produit);
            $livree = $this->ligneBLRepository->quantiteLivreeParProduit($commande, $produit);

            if ($livree < $commandee) {
                $touteslesLignesSoldees = false;
            }
        }

        return $touteslesLignesSoldees ? 'TOTALEMENT_LIVREE' : 'PARTIELLEMENT_LIVREE';
    }
}
