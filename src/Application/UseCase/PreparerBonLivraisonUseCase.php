<?php

declare(strict_types=1);

namespace App\Application\UseCase;

use App\Application\Result\LignePreparationBonLivraison;
use App\Application\Result\PreparationBonLivraisonResultat;
use App\Domain\Entity\Commande;
use App\Domain\Entity\Produit;
use App\Infrastructure\Repository\LigneBLRepository;
use App\Infrastructure\Repository\LigneCdeRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * UC-M4-01, étape 4 (docs/Lot2/05_SFD) — T10 : préparation du bon de
 * livraison prérempli à partir d'une commande, en LECTURE SEULE STRICTE
 * (docs/Lot1/03_Etats_Documents.md §2.2, « aucune écriture en base » à cette
 * étape). Le BL n'est écrit qu'à la validation (étapes 5-7, Tâche 4 — pas ce
 * use case).
 *
 * **Aucun `persist()`, aucun `flush()`, aucune transaction manuelle,
 * aucun appel à `GestionnaireStock`** — CLAUDE.md règle 4/invariants du
 * stock : une commande (et sa préparation de BL) ne mouvemente jamais le
 * stock, et cette étape ne crée même pas encore le document.
 *
 * `wrapInTransaction()` malgré l'absence d'écriture : CONSERVÉ ici pour la
 * même raison que `ListerMagasinsUseCase` (M0/M2) — `ArchitectureRulesTest::
 * testAr06EachUseCaseWrapsItsExecuteInATransaction()` exige la présence
 * littérale de `wrapInTransaction(` dans CHAQUE fichier de
 * `src/Application/UseCase`, sans exception pour les cas d'usage en lecture
 * seule (« une règle sans exception se fait respecter plus sûrement qu'une
 * règle à exceptions », docblock de `ListerMagasinsUseCase`). Envelopper un
 * bloc qui ne fait QUE lire dans `wrapInTransaction()` ne produit aucune
 * écriture : rien n'est persisté, donc rien n'est flush, la transaction
 * ouverte par Doctrine se termine par un COMMIT vide.
 *
 * RG-VTE-24 : pour chaque produit distinct des lignes de la commande,
 * `restantALivrer = quantiteCommandeeParProduit() - quantiteLivreeParProduit()`
 * (les deux méthodes déjà écrites en Tâche 1, réutilisées telles quelles —
 * pas de nouvelle requête SQL). Un couple déjà totalement soldé
 * (`restantALivrer <= 0`) est EXCLU du résultat, jamais renvoyé avec une
 * valeur négative ou nulle.
 *
 * Agrégation par produit : une commande peut, en théorie, comporter
 * plusieurs `LigneCde` du même produit (CLAUDE.md ne l'interdit pas
 * explicitement, et `LigneCdeRepository::quantiteCommandeeParProduit()`
 * documente déjà cette possibilité, « même patron d'agrégation que M3 »).
 * Ce use case suit exactement le même choix que
 * `CommandeRepository::estNonSoldee()` (Tâche 1) : dédoublonne les produits
 * rencontrés et calcule UNE SEULE fois par produit (pas une ligne du
 * résultat par `LigneCde`), puisque `quantiteCommandeeParProduit()` agrège
 * déjà TOUTES les lignes du couple (commande, produit) — construire une
 * ligne de résultat par `LigneCde` brute produirait un doublon affichant
 * deux fois le même `restantALivrer` agrégé.
 */
final class PreparerBonLivraisonUseCase
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly LigneCdeRepository $ligneCdeRepository,
        private readonly LigneBLRepository $ligneBLRepository,
    ) {
    }

    public function execute(Commande $commande): PreparationBonLivraisonResultat
    {
        return $this->entityManager->wrapInTransaction(
            fn (): PreparationBonLivraisonResultat => $this->executeCoeur($commande),
        );
    }

    private function executeCoeur(Commande $commande): PreparationBonLivraisonResultat
    {
        $lignesCommande = $this->ligneCdeRepository->findBy(['commande' => $commande]);

        $lignesResultat = [];
        /** @var array<string, true> $produitsDejaVus */
        $produitsDejaVus = [];

        foreach ($lignesCommande as $ligneCde) {
            $produit = $ligneCde->getProduit();

            if (!$produit instanceof Produit) {
                continue;
            }

            $idProduit = (string) $produit->getIdProduit();

            if (isset($produitsDejaVus[$idProduit])) {
                continue;
            }
            $produitsDejaVus[$idProduit] = true;

            $quantiteCommandee = $this->ligneCdeRepository->quantiteCommandeeParProduit($commande, $produit);
            $quantiteDejaLivree = $this->ligneBLRepository->quantiteLivreeParProduit($commande, $produit);
            $restantALivrer = $quantiteCommandee - $quantiteDejaLivree;

            // Couple déjà totalement soldé : exclu (RG-VTE-24).
            if ($restantALivrer <= 0) {
                continue;
            }

            $lignesResultat[] = new LignePreparationBonLivraison(
                produit: $produit,
                reference: $produit->getReference() ?? '',
                libelle: $produit->getLibelle() ?? '',
                quantiteCommandee: $quantiteCommandee,
                quantiteDejaLivree: $quantiteDejaLivree,
                restantALivrer: $restantALivrer,
            );
        }

        return new PreparationBonLivraisonResultat($commande, $lignesResultat);
    }
}
