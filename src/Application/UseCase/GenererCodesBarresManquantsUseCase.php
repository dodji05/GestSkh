<?php

declare(strict_types=1);

namespace App\Application\UseCase;

use App\Application\Result\CandidatsRattrapageCodeBarres;
use App\Application\Result\GenerationCodesBarresResultat;
use App\Application\Result\GroupeDoublonCodeBarre;
use App\Domain\Entity\Produit;
use App\Domain\Service\AttributeurCodeBarreUnique;
use App\Infrastructure\Audit\Action;
use App\Infrastructure\Audit\AuditTrail;
use App\Infrastructure\Repository\ProduitRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * UC-M2-06 — rattrapage des codes-barres manquants ou en doublon
 * (docs/Lot2/05_SFD_Specifications_Fonctionnelles.md,
 * docs/00_REVISION_v2.6_Regeneration_Codes_Barres_Doublons.md §1 — décision
 * qui referme la question ouverte « codes-barres en doublon » du CLAUDE.md :
 * TOUS les membres d'un groupe en doublon sont régénérés, pas seulement le
 * plus récent — renverse docs/00_REVISION_v2.1_Transfert_CodesBarres.md §1).
 *
 * Bouton « Tout régénérer » (`ProduitController::codesBarres()`) : appelle
 * `execute()` avec la liste COMPLÈTE des IDs de `listerCandidats()`,
 * recalculée côté serveur au moment du clic — même méthode `execute()`,
 * aucune logique dupliquée pour ce cas.
 *
 * Contrôle de permission (`Permission::GENERER_CODES_BARRES`, admin seul —
 * le SFD dit explicitement « Acteur : administrateur ») fait par le
 * contrôleur, jamais ici (CLAUDE.md règle 3 — même philosophie que les
 * autres use cases de ce module).
 *
 * Réutilise `AttributeurCodeBarreUnique` (Tâche 1, factorisé à cette tâche
 * depuis `CreerModifierProduitUseCase`) pour la génération elle-même : même
 * algorithme RG-REF-12/13, pas de logique dupliquée.
 */
final class GenererCodesBarresManquantsUseCase
{
    /** CLAUDE.md règle 7 : toute écriture Symfony est signée SYMFONY. */
    private const APPLICATION = 'SYMFONY';

    /** Aucun texte exact imposé par la matrice des règles pour ce motif. */
    private const MOTIF_AUDIT = 'Rattrapage code-barre';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ProduitRepository $produitRepository,
        private readonly AttributeurCodeBarreUnique $attributeurCodeBarre,
        private readonly AuditTrail $auditTrail,
    ) {
    }

    /**
     * Liste d'affichage (écran GET) : les deux ensembles de RG-REF-14 —
     * produits sans code-barre, et groupes de doublon (chaque groupe trié du
     * plus ancien au plus récent ; TOUS les membres sont régénérables,
     * révision v2.6). Lecture seule, mais
     * `wrapInTransaction()` conservé (AR-06, même patron que
     * `ListerMagasinsUseCase` : une règle sans exception se fait respecter
     * plus sûrement qu'une règle à exceptions).
     */
    public function listerCandidats(): CandidatsRattrapageCodeBarres
    {
        return $this->entityManager->wrapInTransaction(
            fn (): CandidatsRattrapageCodeBarres => $this->construireCandidats(),
        );
    }

    /**
     * Génération réelle — sélective ou en masse (tout ou une partie de la
     * liste transmise), une seule transaction pour l'ensemble du lot
     * (CLAUDE.md règle 5).
     *
     * Les identifiants soumis qui ne correspondent PLUS à un candidat
     * ÉLIGIBLE au moment de l'exécution (identifiant inconnu, produit déjà
     * régénéré entre-temps par un autre administrateur, ou plus en doublon)
     * sont silencieusement ignorés — ce n'est pas une erreur bloquante pour
     * le reste du lot : `construireCandidats()` est recalculé EN DIRECT ici
     * (pas réutilisé depuis un éventuel appel antérieur à
     * `listerCandidats()`), ce qui protège naturellement contre une
     * sélection devenue partiellement obsolète entre l'affichage de l'écran
     * et la soumission du formulaire. RG-REF-14 elle-même n'a besoin
     * d'AUCUNE vérification supplémentaire : un produit à code déjà valide
     * et unique ne peut, par construction, jamais figurer dans
     * `construireCandidats()`.
     *
     * @param list<string> $idsSelectionnes
     */
    public function execute(array $idsSelectionnes, string $utilisateur): GenerationCodesBarresResultat
    {
        return $this->entityManager->wrapInTransaction(
            function () use ($idsSelectionnes, $utilisateur): GenerationCodesBarresResultat {
                $eligibles = $this->indexerEligibles($this->construireCandidats());

                $regeneres = [];
                foreach ($idsSelectionnes as $id) {
                    $produit = $eligibles[$id] ?? null;

                    if (null === $produit) {
                        continue;
                    }

                    $this->regenererUnProduit($produit, $utilisateur);
                    $regeneres[] = $produit;
                }

                return new GenerationCodesBarresResultat($regeneres);
            },
        );
    }

    private function regenererUnProduit(Produit $produit, string $utilisateur): void
    {
        $ancienCode = $produit->getCodeBarreProduit();
        $nouveauCode = $this->attributeurCodeBarre->genererUnique();

        $produit->setCodeBarreProduit($nouveauCode);
        $this->entityManager->flush();

        // Audit MODIFICATION par produit dont le code-barre change (UC-M2-06
        // §Scénario nominal, étape 4), ancien et nouveau code exposés.
        $entree = $this->auditTrail->construire(
            action: Action::MODIFICATION,
            utilisateur: $utilisateur,
            application: self::APPLICATION,
            entite: 'Produit',
            idEntite: $produit->getIdProduit(),
            idMagasin: $produit->getMagasin()?->getIdMagasin(),
            motif: self::MOTIF_AUDIT,
            anciennesValeurs: ['codeBarreProduit' => $ancienCode],
            nouvellesValeurs: ['codeBarreProduit' => $nouveauCode],
        );

        $this->entityManager->persist($entree);
        $this->entityManager->flush();
    }

    private function construireCandidats(): CandidatsRattrapageCodeBarres
    {
        $sansCodeBarre = $this->produitRepository->trouverSansCodeBarre();

        $groupesEnDoublon = [];
        foreach ($this->produitRepository->trouverGroupesCodeBarresEnDoublon() as $codeBarre => $produits) {
            // Cast explicite : les codes-barres sont des chaînes ENTIÈREMENT
            // numériques ('2' + 12 chiffres) — PHP caste automatiquement une
            // clé de tableau qui ressemble à un entier décimal canonique en
            // véritable `int`, quel que soit le type déclaré de la valeur
            // d'origine (`trouverGroupesCodeBarresEnDoublon()` déclare pourtant
            // `array<string, list<Produit>>`).
            $groupesEnDoublon[] = new GroupeDoublonCodeBarre((string) $codeBarre, $produits);
        }

        return new CandidatsRattrapageCodeBarres($sansCodeBarre, $groupesEnDoublon);
    }

    /**
     * @return array<string, Produit> IDProduit => Produit, tous les
     *                                 candidats actuellement éligibles à une
     *                                 régénération (sans code, ou membre
     *                                 d'un groupe de doublon — TOUS les
     *                                 membres, révision v2.6).
     */
    private function indexerEligibles(CandidatsRattrapageCodeBarres $candidats): array
    {
        $index = [];

        foreach ($candidats->sansCodeBarre as $produit) {
            $index[(string) $produit->getIdProduit()] = $produit;
        }

        foreach ($candidats->groupesEnDoublon as $groupe) {
            foreach ($groupe->produits as $produit) {
                $index[(string) $produit->getIdProduit()] = $produit;
            }
        }

        return $index;
    }
}
