<?php

declare(strict_types=1);

namespace App\Application\UseCase;

use App\Application\Command\LigneBonLivraisonCommande;
use App\Application\Command\ValiderBonLivraisonCommande;
use App\Application\Result\ValiderBonLivraisonResultat;
use App\Domain\Entity\BonLivraison;
use App\Domain\Entity\Commande;
use App\Domain\Entity\LigneBL;
use App\Domain\Entity\Produit;
use App\Domain\Exception\LigneRequiseException;
use App\Domain\Exception\NumeroBonLivraisonExistantException;
use App\Domain\Exception\ProduitMagasinIncompatibleException;
use App\Domain\Exception\QuantiteLivreeExcedentaireException;
use App\Domain\Exception\StockInsuffisantException;
use App\Domain\Service\DemandeMouvement;
use App\Domain\Service\GenerateurNumeroBonLivraisonAuto;
use App\Domain\Service\GestionnaireStock;
use App\Infrastructure\Audit\Action;
use App\Infrastructure\Audit\AuditTrail;
use App\Infrastructure\Legacy\IdentifiantLegacyTronque;
use App\Infrastructure\Repository\BonLivraisonRepository;
use App\Infrastructure\Repository\LigneBLRepository;
use App\Infrastructure\Repository\LigneCdeRepository;
use App\Infrastructure\Repository\ProduitRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * UC-M4-01, étapes 5-7 (docs/Lot2/05_SFD ; docs/Lot1/03_Etats_Documents.md
 * §2.2, transitions T3/T4/T11) — validation d'un bon de livraison (Cas 1,
 * `ALC`). **Première écriture réelle de ce sous-lot qui touche le stock**
 * (mouvement `LIVRAISON`, Sens `S`) : contrairement à `CreerCommandeUseCase`
 * (étapes 1-3, jamais de stock) et `PreparerBonLivraisonUseCase` (étape 4,
 * T10, lecture seule stricte), ce use case appelle `GestionnaireStock`
 * (CLAUDE.md règle 4).
 *
 * Contrôle de permission (`Permission::VALIDER_BL`) fait par le contrôleur,
 * jamais ici (CLAUDE.md règle 3) — même philosophie que `CreerCommandeUseCase`/
 * `SaisirEntreeStockUseCase`. La résolution de la `Commande` et la
 * vérification de cloisonnement (`CommandeRepository::estVisiblePar()`) sont
 * elles aussi déjà faites par le contrôleur AVANT d'appeler `execute()` —
 * exactement comme `BonLivraisonController::preparer()` le fait pour
 * `PreparerBonLivraisonUseCase::execute(Commande $commande)` : la `Commande`
 * est passée en paramètre déjà résolue et déjà vérifiée, plutôt que
 * re-résolue ici depuis `ValiderBonLivraisonCommande::$idCommande` — cela
 * évite deux chemins de résolution divergents (IDOR potentiel si le DTO
 * portait un `idCommande` différent de celui de la route) et réutilise le
 * même patron de cloisonnement déjà revu en Tâche 3.
 *
 * Transaction gérée MANUELLEMENT ici (`beginTransaction()`/`commit()`/
 * `rollBack()`), PAS via `EntityManagerInterface::wrapInTransaction()` —
 * même patron et même justification que `CreerCommandeUseCase`/
 * `SaisirEntreeStockUseCase` (contrairement à `PreparerBonLivraisonUseCase`,
 * qui lui reste en lecture seule stricte) : `wrapInTransaction()` fermerait
 * l'EntityManager sur les refus métier ATTENDUS (RG-VTE-20/22/25), alors que
 * le contrôleur doit pouvoir réafficher le formulaire de validation dans la
 * MÊME requête après un tel refus.
 *
 * Origine du mouvement `MANUEL` (docs/Lot1/04_Specification_MouvementStock_Audit_Inventaire.md,
 * scénario S2 — livraison partielle Cas 1, T11) : saisie manuelle d'un BL,
 * pas une création automatique (contrairement au Cas 2/3, `Origine = AUTO`,
 * hors périmètre de ce sous-lot).
 */
final class ValiderBonLivraisonUseCase
{
    /** CLAUDE.md règle 7 : toute écriture Symfony est signée SYMFONY. */
    private const APPLICATION = 'SYMFONY';

    /** docs/Lot1/04_Specification_MouvementStock_Audit_Inventaire.md, scénario S2. */
    private const ORIGINE_MOUVEMENT = 'MANUEL';

    /** BonLivraison.SaisiPar : VARCHAR(40) — Dictionnaire A.3. */
    private const SAISI_PAR_LONGUEUR_MAX = 40;

    /**
     * BonLivraison.ModifiePar : VARCHAR(50) — SEULE exception de longueur
     * (Dictionnaire A.3, CLAUDE.md « points d'attention du schéma legacy »),
     * ET faute d'orthographe figée (sans accent, contrairement à
     * `Commande.ModifiéPar`, NOT NULL et VARCHAR(40) lui).
     */
    private const MODIFIE_PAR_LONGUEUR_MAX = 50;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ProduitRepository $produitRepository,
        private readonly LigneCdeRepository $ligneCdeRepository,
        private readonly LigneBLRepository $ligneBLRepository,
        private readonly BonLivraisonRepository $bonLivraisonRepository,
        private readonly GestionnaireStock $gestionnaireStock,
        private readonly AuditTrail $auditTrail,
        private readonly GenerateurNumeroBonLivraisonAuto $generateurNumeroBonLivraisonAuto,
    ) {
    }

    /**
     * @throws LigneRequiseException               Décision #4 : aucune ligne
     *                                               exploitable après
     *                                               filtrage RG-VTE-25
     * @throws QuantiteLivreeExcedentaireException  RG-VTE-20, Σ livré > Σ
     *                                               commandé
     * @throws NumeroBonLivraisonExistantException  RG-VTE-22, numéro déjà
     *                                               utilisé
     * @throws ProduitMagasinIncompatibleException  Défense en profondeur,
     *                                               identifiant de produit
     *                                               inconnu
     * @throws StockInsuffisantException            RG-VTE-21, levée
     *                                               nativement par
     *                                               `GestionnaireStock`
     */
    public function execute(Commande $commande, ValiderBonLivraisonCommande $donnees, string $utilisateur): ValiderBonLivraisonResultat
    {
        $connexion = $this->entityManager->getConnection();
        $connexion->beginTransaction();

        try {
            $resultat = $this->executeCoeur($commande, $donnees, $utilisateur);

            $connexion->commit();

            return $resultat;
        } catch (
            LigneRequiseException|
            QuantiteLivreeExcedentaireException|
            NumeroBonLivraisonExistantException|
            ProduitMagasinIncompatibleException|
            StockInsuffisantException $exception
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
     * Cœur de la validation, SANS gestion de transaction — l'appelant DOIT
     * déjà avoir une transaction ouverte sur la même connexion (voir le
     * docblock de la classe, même garde-fou que `CreerCommandeUseCase`/
     * `SaisirEntreeStockUseCase`).
     *
     * PUBLIC (et non `private`) exactement pour la même raison que
     * `SaisirEntreeStockUseCase::executeCoeur()` : sous-lot ④ (UC-M4-06/07,
     * `ModifierAnnulerBonLivraisonUseCase`) réutilise cette méthode pour la
     * recréation (T13), imbriquée dans SA PROPRE transaction, plutôt que de
     * dupliquer RG-VTE-20/21/22/25/27 — même factorisation que M3
     * (`ModifierAnnulerEntreeStockUseCase` / `SaisirEntreeStockUseCase`).
     */
    public function executeCoeur(Commande $commande, ValiderBonLivraisonCommande $donnees, string $utilisateur): ValiderBonLivraisonResultat
    {
        $this->exigerUneTransactionOuverte();

        // RG-VTE-25 : filtrage silencieux des lignes à quantité nulle/négative.
        $lignesUtiles = array_values(array_filter(
            $donnees->lignes,
            static fn (LigneBonLivraisonCommande $ligne): bool => (int) $ligne->quantite > 0,
        ));

        // Décision #4 : toutes les lignes filtrées à zéro -> rien n'est écrit.
        if ([] === $lignesUtiles) {
            throw LigneRequiseException::pourBonLivraison();
        }

        // Numéro de BL FACULTATIF (correctif 04/09/2026) : généré si absent
        // — voir docblock de classe et de `ValiderBonLivraisonCommande`.
        $numBonLivraison = $donnees->numBonLivraison;
        if (null === $numBonLivraison || '' === trim($numBonLivraison)) {
            $numBonLivraison = $this->generateurNumeroBonLivraisonAuto->generer(
                (string) $commande->getIdMagasin(),
                (string) $commande->getType(),
                new \DateTimeImmutable(),
            );
        }

        // RG-VTE-22 : unicité du numéro de bon de livraison.
        if (null !== $this->bonLivraisonRepository->rechercherParNumero($numBonLivraison)) {
            throw NumeroBonLivraisonExistantException::dejaUtilise();
        }

        // Client de la commande, capturé au moment T — AVANT toute mutation
        // (même leçon que M3, finding I-2 : NomTiers doit survivre à une
        // éventuelle suppression future du document).
        $client = $commande->getClient();
        $idClient = $client?->getIdClient();
        $nomClient = $client?->getNom() ?? '';

        // RG-VTE-20 : pour chaque ligne restante, vérifie que le cumul
        // (déjà livré + quantité en cours de CETTE soumission, produit par
        // produit) ne dépasse pas la quantité commandée. Le cumul "en cours"
        // est tenu par produit (pas seulement par ligne) pour parer une
        // soumission qui porterait deux lignes du même produit — défense en
        // profondeur, le formulaire prérempli n'en propose normalement
        // qu'une par produit (`PreparerBonLivraisonUseCase`, dédoublonnage).
        $quantiteEnCoursParProduit = [];
        $lignesResolues = [];

        foreach ($lignesUtiles as $ligne) {
            $produit = $this->resoudreProduit($ligne->idProduit);
            $quantiteDemandee = (int) $ligne->quantite;

            $idProduit = (string) $produit->getIdProduit();
            $quantiteEnCoursParProduit[$idProduit] = ($quantiteEnCoursParProduit[$idProduit] ?? 0) + $quantiteDemandee;

            $dejaLivre = $this->ligneBLRepository->quantiteLivreeParProduit($commande, $produit);
            $commandee = $this->ligneCdeRepository->quantiteCommandeeParProduit($commande, $produit);
            $totalApresCetteSoumission = $dejaLivre + $quantiteEnCoursParProduit[$idProduit];

            if ($totalApresCetteSoumission > $commandee) {
                throw QuantiteLivreeExcedentaireException::pour(
                    $produit,
                    $dejaLivre,
                    $commandee,
                    max(0, $commandee - $dejaLivre),
                );
            }

            $lignesResolues[] = ['produit' => $produit, 'quantite' => $quantiteDemandee];
        }

        $identifiantLegacySaisiPar = IdentifiantLegacyTronque::pour($utilisateur, self::SAISI_PAR_LONGUEUR_MAX);
        $identifiantLegacyModifiePar = IdentifiantLegacyTronque::pour($utilisateur, self::MODIFIE_PAR_LONGUEUR_MAX);
        $maintenant = new \DateTimeImmutable();

        // Décision #3 (plan) : magasin/commun HÉRITÉS de la Commande, aucun
        // champ magasin ressaisi sur le BL.
        $bonLivraison = new BonLivraison();
        $bonLivraison->setCommande($commande);
        $bonLivraison->setIdClient($idClient);
        $bonLivraison->setNumBonLivraison($numBonLivraison);
        $bonLivraison->setIdMagasin($commande->getIdMagasin());
        $bonLivraison->setCommun($commande->isCommun());
        $bonLivraison->setDateLivraison($donnees->dateLivraison);
        $bonLivraison->setNumFacture($donnees->numFacture);
        $bonLivraison->setNumProforma($donnees->numProforma);
        $bonLivraison->setSaisiPar($identifiantLegacySaisiPar);
        $bonLivraison->setSaisiLe($maintenant);
        $bonLivraison->setModifiePar($identifiantLegacyModifiePar);
        $bonLivraison->setModifieLe($maintenant);

        $this->entityManager->persist($bonLivraison);
        $this->entityManager->flush();

        $lignesPersistees = [];
        foreach ($lignesResolues as $donneesLigne) {
            /** @var Produit $produit */
            $produit = $donneesLigne['produit'];
            /** @var int $quantite */
            $quantite = $donneesLigne['quantite'];

            $ligneBL = new LigneBL();
            $ligneBL->setBonLivraison($bonLivraison);
            $ligneBL->setProduit($produit);
            // Champs figés au moment de la saisie, même patron que
            // `LigneCde`/`LigneEntreStock` (CLAUDE.md, « points d'attention
            // du schéma legacy ») : PAS une FK vivante, une copie.
            $ligneBL->setReference($produit->getReference());
            $ligneBL->setLibProd($produit->getLibelle());
            $ligneBL->setQuantite((string) $quantite);

            $this->entityManager->persist($ligneBL);

            $lignesPersistees[] = ['produit' => $produit, 'quantite' => $quantite, 'ligne' => $ligneBL];
        }

        $this->entityManager->flush();

        $demandes = [];
        foreach ($lignesPersistees as $donneesLigne) {
            /** @var Produit $produit */
            $produit = $donneesLigne['produit'];
            /** @var int $quantite */
            $quantite = $donneesLigne['quantite'];
            /** @var LigneBL $ligneBL */
            $ligneBL = $donneesLigne['ligne'];

            $demandes[] = new DemandeMouvement(
                produit: $produit,
                sens: 'S',
                quantite: (string) $quantite,
                typeMouvement: 'LIVRAISON',
                origine: self::ORIGINE_MOUVEMENT,
                application: self::APPLICATION,
                typeDocumentSource: 'BON_LIVRAISON',
                idDocumentSource: $bonLivraison->getIdBonLivraison(),
                idLigneDocumentSource: $ligneBL->getIdLigneBonLivraison(),
                numDocumentSource: $bonLivraison->getNumBonLivraison(),
                typeTiers: 'CLIENT',
                idTiers: $idClient,
                nomTiers: $nomClient,
                saisiPar: $identifiantLegacySaisiPar,
            );
        }

        // CLAUDE.md règle 4 : GestionnaireStock, seul écrivain de
        // Stock/MouvementStock — RG-VTE-21 (stock insuffisant) est levée
        // NATIVEMENT ici, message déjà exact (StockInsuffisantException).
        // Audite lui-même MOUVEMENT_STOCK par ligne, en plus de la CREATION
        // journalisée ci-dessous sur le BonLivraison lui-même.
        $this->gestionnaireStock->enregistrerMouvements($demandes);

        // RG-VTE-27 : la commande porte désormais la référence du dernier BL.
        $commande->setRefBonLivraison($numBonLivraison);
        $this->entityManager->flush();

        $this->journaliserCreation($bonLivraison, $utilisateur, $lignesResolues);

        return new ValiderBonLivraisonResultat($bonLivraison);
    }

    private function exigerUneTransactionOuverte(): void
    {
        if (!$this->entityManager->getConnection()->isTransactionActive()) {
            throw new \LogicException('ValiderBonLivraisonUseCase::executeCoeur() doit être appelé depuis une transaction déjà ouverte.');
        }
    }

    /**
     * Défense en profondeur (même patron que `CreerCommandeUseCase::resoudreProduit()`) :
     * un identifiant de produit inconnu (formulaire trafiqué, produit
     * supprimé entre l'affichage de la préparation et la soumission) est
     * refusé plutôt que de traverser silencieusement.
     */
    private function resoudreProduit(string $idProduit): Produit
    {
        $produit = $this->produitRepository->find($idProduit);

        if (!$produit instanceof Produit) {
            throw ProduitMagasinIncompatibleException::produitIntrouvable();
        }

        return $produit;
    }

    /**
     * @param list<array{produit: Produit, quantite: int}> $lignes
     */
    private function journaliserCreation(BonLivraison $bonLivraison, string $utilisateur, array $lignes): void
    {
        $lignesAudit = [];
        foreach ($lignes as $donneesLigne) {
            /** @var Produit $produit */
            $produit = $donneesLigne['produit'];
            $lignesAudit[(string) $produit->getIdProduit()] = $donneesLigne['quantite'];
        }

        $entree = $this->auditTrail->construire(
            action: Action::CREATION,
            utilisateur: $utilisateur,
            application: self::APPLICATION,
            entite: 'BonLivraison',
            idEntite: $bonLivraison->getIdBonLivraison(),
            numDocument: $bonLivraison->getNumBonLivraison(),
            idMagasin: $bonLivraison->getIdMagasin(),
            nouvellesValeurs: [
                'idCommande' => $bonLivraison->getCommande()?->getIdCommande(),
                'idClient' => $bonLivraison->getIdClient(),
                'numBonLivraison' => $bonLivraison->getNumBonLivraison(),
                'commun' => $bonLivraison->isCommun(),
                'lignes' => $lignesAudit,
            ],
        );

        $this->entityManager->persist($entree);
        $this->entityManager->flush();
    }
}
