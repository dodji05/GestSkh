<?php

declare(strict_types=1);

namespace App\Application\UseCase;

use App\Application\Command\SaisirEntreeStockCommande;
use App\Application\Result\ModifierAnnulerEntreeStockResultat;
use App\Domain\Entity\EntreeStock;
use App\Domain\Entity\LigneEntreStock;
use App\Domain\Entity\Produit;
use App\Domain\Exception\AnnulationEntreeImpossibleException;
use App\Domain\Exception\FournisseurIntrouvableException;
use App\Domain\Exception\LigneRequiseException;
use App\Domain\Exception\MagasinObligatoireException;
use App\Domain\Exception\ProduitMagasinIncompatibleException;
use App\Domain\Exception\QuantiteInvalideException;
use App\Domain\Exception\RefLivraisonDejaUtiliseeException;
use App\Domain\Service\DemandeMouvement;
use App\Domain\Service\GestionnaireStock;
use App\Infrastructure\Audit\Action;
use App\Infrastructure\Audit\AuditTrail;
use App\Infrastructure\Legacy\IdentifiantLegacyTronque;
use App\Infrastructure\Repository\LigneEntreStockRepository;
use App\Infrastructure\Repository\StockRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * UC-M3-02 — modifier ou annuler une entrée de stock déjà validée.
 * Mécanisme T21 (modification) / T22 (annulation pure) de
 * docs/Lot1/03_Etats_Documents.md §3.2 : snapshot → mouvements d'annulation
 * → suppression physique → [recréation]. PREMIÈRE implémentation réelle de ce
 * patron dans le projet (CLAUDE.md documente le même mécanisme pour la
 * modification d'un BL validé, M4, pas encore construit) : la structure
 * ci-dessous est le PRÉCÉDENT que M4 répliquera.
 *
 * Contrôle de permission (`Permission::MODIFIER_ANNULER_ENTREE_STOCK`) fait
 * par le contrôleur, jamais ici (CLAUDE.md règle 3 — même philosophie que
 * tous les autres use cases du projet).
 *
 * Un SEUL use case pour T21 et T22 (décision #6 du plan), distingués par
 * `$nouvellesValeurs` : `null` = annulation pure (T22), non-null = modification
 * (T21, les nouvelles valeurs remplacent l'entrée après annulation de
 * l'ancienne). Reflète le mécanisme documenté : une modification EST une
 * annulation suivie d'une recréation, jamais un UPDATE en place.
 *
 * FACTORISATION avec `SaisirEntreeStockUseCase` (T21 seulement) : la
 * recréation réutilise `SaisirEntreeStockUseCase::executeCoeur()` — même
 * validation RG-APP-01/02/03/04/05, même agrégation de lignes, mêmes
 * mouvements APPROVISIONNEMENT, même audit CREATION — plutôt que de dupliquer
 * cette logique ici. `executeCoeur()` a été extrait spécifiquement pour cet
 * usage (voir son docblock pour le détail complet de pourquoi `execute()` lui-
 * même n'aurait pas pu être appelé imbriqué dans notre transaction).
 * `RefLivraisonDejaUtiliseeException` (RG-APP-03) ne se déclenche PAS à tort
 * sur la même référence réutilisée : au moment où `executeCoeur()` vérifie
 * l'unicité, l'ancienne ligne `EntréeStock` a déjà été physiquement supprimée
 * (étape 4 ci-dessous), dans la MÊME transaction — `verifierRefLivraisonUnique()`
 * ne la voit donc plus.
 *
 * Transaction MANUELLE (pas `wrapInTransaction()`), même patron et même
 * justification que `SaisirEntreeStockUseCase::execute()` : `clear()` sur un
 * refus métier ATTENDU (RG-APP-07, ou toute exception RG-APP relevée pendant
 * la recréation T21), `close()` sur toute autre exception.
 */
final class ModifierAnnulerEntreeStockUseCase
{
    /** CLAUDE.md règle 7 : toute écriture Symfony est signée SYMFONY. */
    private const APPLICATION = 'SYMFONY';

    /**
     * Origine des mouvements d'annulation (restockage inverse).
     * `MouvementStock.Origine` est un domaine FERMÉ (`docs/Lot3/14_Contrat_Interoperabilite_WinDev.md` :
     * `MANUEL` · `AUTO` · `MIGRATION`) — `'ANNULATION'` (finding I-1, revue
     * finale de branche M3) en était absent (et faisait 10 caractères,
     * exactement la limite VARCHAR(10), sans marge). Une annulation déclenchée
     * par un utilisateur reste une saisie MANUELLE au sens du contrat.
     */
    private const ORIGINE_MOUVEMENT = 'MANUEL';

    /** Structure figée : `EntréeStock.SaisiPar` est VARCHAR(40). */
    private const IDENTIFIANT_LEGACY_LONGUEUR_MAX = 40;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly LigneEntreStockRepository $ligneEntreStockRepository,
        private readonly StockRepository $stockRepository,
        private readonly GestionnaireStock $gestionnaireStock,
        private readonly AuditTrail $auditTrail,
        private readonly SaisirEntreeStockUseCase $saisirEntreeStockUseCase,
    ) {
    }

    /**
     * @throws AnnulationEntreeImpossibleException RG-APP-07, stock déjà
     *                                              insuffisant pour au moins
     *                                              un produit de l'entrée —
     *                                              rien n'est écrit
     * @throws MagasinObligatoireException         RG-APP-02 (T21 seulement,
     *                                              propagée par la recréation)
     * @throws RefLivraisonDejaUtiliseeException    RG-APP-03 (T21 seulement)
     * @throws ProduitMagasinIncompatibleException  RG-APP-05 (T21 seulement)
     * @throws QuantiteInvalideException            RG-APP-04 (T21 seulement)
     * @throws FournisseurIntrouvableException      RG-APP-01, fournisseur
     *                                               manquant ou inexistant
     *                                               (T21 seulement, M-1)
     * @throws LigneRequiseException                RG-APP-01, aucune ligne
     *                                               exploitable après
     *                                               agrégation (T21
     *                                               seulement, finding I-3)
     */
    public function execute(
        EntreeStock $entreeStock,
        ?SaisirEntreeStockCommande $nouvellesValeurs,
        string $utilisateur,
    ): ModifierAnnulerEntreeStockResultat {
        $connexion = $this->entityManager->getConnection();
        $connexion->beginTransaction();

        try {
            $lignes = $this->ligneEntreStockRepository->trouverParEntree($entreeStock);

            // Étape 1 — RG-APP-07, EN LECTURE SEULE, AVANT toute écriture :
            // au premier produit dont le stock actuel ne suffit plus à
            // absorber le retrait complet de la ligne, on arrête tout, RIEN
            // n'est encore écrit. Volontairement SANS verrou (décision #7 du
            // plan) : GestionnaireStock::enregistrerMouvements() refait de
            // toute façon la vérification définitive, sous verrou, à l'étape
            // 3 — un cas de concurrence entre les deux échouerait alors avec
            // le message générique StockInsuffisantException, rarissime,
            // accepté tel quel.
            foreach ($lignes as $ligne) {
                $this->verifierStockSuffisantPourAnnulation($ligne);
            }

            $identifiantLegacy = IdentifiantLegacyTronque::pour(
                $utilisateur,
                self::IDENTIFIANT_LEGACY_LONGUEUR_MAX,
            );

            // NumDocumentSource/IdDocumentSource DOIVENT être capturés AVANT
            // la suppression physique (étape 4) : CLAUDE.md, « les mouvements
            // conservent NumDocumentSource, l'histoire survit à la
            // suppression du document ».
            $idEntreeOrigine = $entreeStock->getIdEntreeStock();
            $numDocumentSourceOrigine = $entreeStock->getRefLivraison();

            // I-2 (revue finale M3) : même raison que `NumDocumentSource` —
            // le fournisseur doit être figé AVANT la suppression physique
            // (étape 4), seul moment où `EntreeStock::getFournisseur()` est
            // encore lisible. `NomTiers` fait partie des « champs à ne jamais
            // omettre » du contrat WinDev : après cette annulation, le
            // mouvement ANNULATION_APPROVISIONNEMENT devient la SEULE trace
            // exploitable côté stock pour retrouver le fournisseur d'origine.
            $fournisseurOrigine = $entreeStock->getFournisseur();
            $idFournisseurOrigine = $fournisseurOrigine?->getIdFournisseur();
            $nomFournisseurOrigine = $fournisseurOrigine?->getNomFournisseur();

            // Étape 2 — snapshot complet (en-tête + toutes les lignes) →
            // AuditLog, même patron que SupprimerProduitUseCase : capturé
            // AVANT toute suppression, ce sont les seules valeurs encore
            // lisibles une fois l'entrée physiquement supprimée.
            $this->journaliserSuppression($entreeStock, $lignes, $utilisateur);

            // Étape 3 — un ANNULATION_APPROVISIONNEMENT (sens S) par ligne
            // existante : restockage inverse intégral.
            $demandesAnnulation = [];
            foreach ($lignes as $ligne) {
                $demandesAnnulation[] = new DemandeMouvement(
                    produit: $this->produitDeLaLigne($ligne),
                    sens: 'S',
                    quantite: (string) $ligne->getQuantite(),
                    typeMouvement: 'ANNULATION_APPROVISIONNEMENT',
                    origine: self::ORIGINE_MOUVEMENT,
                    application: self::APPLICATION,
                    typeDocumentSource: 'ENTREE_STOCK',
                    idDocumentSource: $idEntreeOrigine,
                    idLigneDocumentSource: $ligne->getIdLigneEntreStock(),
                    numDocumentSource: $numDocumentSourceOrigine,
                    typeTiers: null !== $fournisseurOrigine ? 'FOURNISSEUR' : null,
                    idTiers: $idFournisseurOrigine,
                    nomTiers: $nomFournisseurOrigine,
                    saisiPar: $identifiantLegacy,
                );
            }
            $this->gestionnaireStock->enregistrerMouvements($demandesAnnulation);

            // Étape 4 — suppression physique : LIGNES d'abord, EN-TÊTE
            // ensuite (contrainte FK réelle `NO ACTION` sur
            // `LigneEntreStock.IDEntréeStock`, l'ordre inverse échouerait en
            // SQL 1451 — voir le docblock de
            // LigneEntreStockRepository::trouverParEntree()).
            foreach ($lignes as $ligne) {
                $this->entityManager->remove($ligne);
            }
            $this->entityManager->flush();

            $this->entityManager->remove($entreeStock);
            $this->entityManager->flush();

            // Étape 5 — T21 seulement : recréation via SaisirEntreeStockUseCase::executeCoeur()
            // (voir le docblock de la classe pour la justification de cette
            // factorisation). T22 (annulation pure) s'arrête ici.
            $nouvelleEntreeStock = null;
            if (null !== $nouvellesValeurs) {
                $resultat = $this->saisirEntreeStockUseCase->executeCoeur($nouvellesValeurs, $utilisateur);
                $nouvelleEntreeStock = $resultat->entreeStock;
            }

            $connexion->commit();

            return new ModifierAnnulerEntreeStockResultat($nouvelleEntreeStock);
        } catch (
            AnnulationEntreeImpossibleException|
            MagasinObligatoireException|
            RefLivraisonDejaUtiliseeException|
            ProduitMagasinIncompatibleException|
            QuantiteInvalideException|
            FournisseurIntrouvableException|
            LigneRequiseException $exception
        ) {
            if ($connexion->isTransactionActive()) {
                $connexion->rollBack();
            }

            $this->entityManager->clear();

            throw $exception;
        } catch (\Throwable $exception) {
            if ($connexion->isTransactionActive()) {
                $connexion->rollBack();
            }

            $this->entityManager->close();

            throw $exception;
        }
    }

    /**
     * RG-APP-07 : `Stock.QtéEnStock - Quantité ≥ 0`, lu directement (aucun
     * verrou — décision #7, voir le commentaire d'appel).
     */
    private function verifierStockSuffisantPourAnnulation(LigneEntreStock $ligne): void
    {
        $produit = $this->produitDeLaLigne($ligne);
        $stock = $this->stockRepository->trouverParProduit($produit);
        $stockActuel = $stock?->getQuantiteEnStock() ?? '0';
        $quantiteARetirer = (string) $ligne->getQuantite();

        if ((int) $stockActuel - (int) $quantiteARetirer < 0) {
            throw AnnulationEntreeImpossibleException::pour($produit, $stockActuel, $quantiteARetirer);
        }
    }

    /**
     * `LigneEntreStock.produit` est une FK réelle `nullable: false` : une
     * ligne persistée en base a TOUJOURS un produit. Le contrôle défensif ici
     * suit le même style que `GestionnaireStock::idMagasinDuProduit()` — une
     * anomalie de données, pas une situation à deviner en silence.
     */
    private function produitDeLaLigne(LigneEntreStock $ligne): Produit
    {
        $produit = $ligne->getProduit();

        if (!$produit instanceof Produit) {
            throw new \LogicException(sprintf(
                'La ligne %s n\'a pas de produit associé : anomalie de données.',
                $ligne->getIdLigneEntreStock() ?? '?',
            ));
        }

        return $produit;
    }

    /**
     * @param list<LigneEntreStock> $lignes
     */
    private function journaliserSuppression(EntreeStock $entreeStock, array $lignes, string $utilisateur): void
    {
        $anciennesValeurs = [
            'idFournisseur' => $entreeStock->getFournisseur()?->getIdFournisseur(),
            'refLivraison' => $entreeStock->getRefLivraison(),
            'dateAppro' => $entreeStock->getDateAppro()?->format('Y-m-d'),
            'idMagasin' => $entreeStock->getIdMagasin(),
            'lignes' => array_map(
                static fn (LigneEntreStock $ligne): array => [
                    'idProduit' => $ligne->getProduit()?->getIdProduit(),
                    'reference' => $ligne->getReference(),
                    'libelle' => $ligne->getLibelle(),
                    'quantite' => $ligne->getQuantite(),
                ],
                $lignes,
            ),
        ];

        $entree = $this->auditTrail->construire(
            action: Action::SUPPRESSION,
            utilisateur: $utilisateur,
            application: self::APPLICATION,
            entite: 'EntreeStock',
            idEntite: $entreeStock->getIdEntreeStock(),
            numDocument: $entreeStock->getRefLivraison(),
            idMagasin: $entreeStock->getIdMagasin(),
            anciennesValeurs: $anciennesValeurs,
        );

        $this->entityManager->persist($entree);
        $this->entityManager->flush();
    }
}
