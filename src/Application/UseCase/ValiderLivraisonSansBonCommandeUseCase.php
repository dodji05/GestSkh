<?php

declare(strict_types=1);

namespace App\Application\UseCase;

use App\Application\Command\LigneLivraisonSansBonCommandeCommande;
use App\Application\Command\ValiderLivraisonSansBonCommandeCommande;
use App\Application\Result\ValiderLivraisonSansBonCommandeResultat;
use App\Domain\Entity\BonLivraison;
use App\Domain\Entity\Client;
use App\Domain\Entity\Commande;
use App\Domain\Entity\LigneBL;
use App\Domain\Entity\LigneCde;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Exception\ClientObligatoireException;
use App\Domain\Exception\LigneRequiseException;
use App\Domain\Exception\NumeroBonLivraisonExistantException;
use App\Domain\Exception\ProduitMagasinIncompatibleException;
use App\Domain\Exception\QuantiteInvalideException;
use App\Domain\Exception\StockInsuffisantException;
use App\Domain\Service\DemandeMouvement;
use App\Domain\Service\GenerateurNumeroBonCommandeAuto;
use App\Domain\Service\GenerateurNumeroBonLivraisonAuto;
use App\Domain\Service\GestionnaireStock;
use App\Infrastructure\Audit\Action;
use App\Infrastructure\Audit\AuditTrail;
use App\Infrastructure\Legacy\IdentifiantLegacyTronque;
use App\Infrastructure\Repository\BonLivraisonRepository;
use App\Infrastructure\Repository\ClientRepository;
use App\Infrastructure\Repository\ProduitRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * UC-M4-02/03 (docs/Lot2/05_SFD) — validation d'une livraison sans bon de
 * commande (Cas 2, `SBC`, CLAUDE.md « Les trois workflows de vente ») : le
 * `BonLivraison` est saisi directement par l'utilisateur ET la `Commande`
 * est auto-générée AVEC un numéro PROVISOIRE, mais reste en attente de
 * régularisation (`EstRegularise=0`) — à la différence du Cas 3 (`VD`,
 * `ValiderVenteDirecteUseCase`, sous-lot ②) où elle est auto-régularisée
 * immédiatement dans le même geste. La régularisation ultérieure (saisie du
 * vrai n° de BC du client) est hors périmètre de cette tâche (Tâche 3 de ce
 * sous-lot).
 *
 * Contrôle de permission (`Permission::LIVRAISON_SANS_BC`) fait par le
 * contrôleur, jamais ici (CLAUDE.md règle 3) — même philosophie que
 * `CreerCommandeUseCase`/`ValiderBonLivraisonUseCase`/`ValiderVenteDirecteUseCase`.
 * Le cloisonnement (produit soumis hors périmètre de l'utilisateur
 * non-admin) est lui aussi entièrement posé par le contrôleur AVANT
 * d'appeler `execute()` — même patron exact que
 * `VenteDirecteController::nouveau()` (fix I-1 inclus).
 *
 * Transaction gérée MANUELLEMENT ici (`beginTransaction()`/`commit()`/
 * `rollBack()`), PAS via `EntityManagerInterface::wrapInTransaction()` —
 * même patron et même justification que `ValiderVenteDirecteUseCase` :
 * `wrapInTransaction()` fermerait l'EntityManager sur les refus métier
 * ATTENDUS (RG-VTE-01/02/04/22), alors que le contrôleur doit pouvoir
 * réafficher le formulaire dans la MÊME requête après un tel refus.
 *
 * Décision #1 (Décision #1 du sous-lot ②, reconduite) : DEUX audits
 * `CREATION` distincts sont journalisés (BL puis Commande), en plus des
 * audits `MOUVEMENT_STOCK` automatiques de `GestionnaireStock`. `AuditLog`
 * n'a pas de colonne `Origine` (c'est une colonne `MouvementStock`
 * uniquement) — l'information « la Commande est d'origine automatique »
 * (SFD, scénario S3) est donc transmise via le paramètre `motif` de
 * `AuditTrail::construire()`, UNIQUEMENT sur l'audit `CREATION` de la
 * `Commande` (rien sur celui du BL, qui reste une saisie humaine standard,
 * même patron que `ValiderBonLivraisonUseCase::journaliserCreation()`).
 *
 * Décision #2 (brief Tâche 2, RG-VTE-07, docs/Lot1/03_Etats_Documents.md
 * §1.1 — état `AUTO_EN_ATTENTE_REGULARISATION`) : `Esttraite=1,
 * EstCompleted=0, EstRegularise=0` sont posés sur la `Commande` dès sa
 * création, SANS appel à `setDateDeRegularisation()` (reste `null`) — à la
 * différence du Cas 3 (`ValiderVenteDirecteUseCase`, `EstCompleted=1,
 * EstRegularise=1, DateDeRegularisation=aujourd'hui`).
 *
 * Décision #3 : le mouvement de stock reste `Origine: 'MANUEL'` — c'est une
 * saisie humaine du BL qui déclenche le mouvement, même si le document
 * `Commande`, lui, est auto-généré (même constante que
 * `ValiderBonLivraisonUseCase::ORIGINE_MOUVEMENT`/`ValiderVenteDirecteUseCase::ORIGINE_MOUVEMENT`).
 */
final class ValiderLivraisonSansBonCommandeUseCase
{
    /** CLAUDE.md règle 7 : toute écriture Symfony est signée SYMFONY. */
    private const APPLICATION = 'SYMFONY';

    /** docs/Lot1/04_Specification_MouvementStock_Audit_Inventaire.md, scénario S2 — même décision que le Cas 1/Cas 3. */
    private const ORIGINE_MOUVEMENT = 'MANUEL';

    /** Décision #1 : motif transmis sur l'audit CREATION de la Commande auto-générée. */
    private const MOTIF_COMMANDE_AUTO_GENEREE = 'Génération automatique (Cas 2 — Livraison sans bon de commande)';

    /** Commande.SaisiPar/ModifiéPar : VARCHAR(40) — Dictionnaire A.1. */
    private const COMMANDE_IDENTIFIANT_LONGUEUR_MAX = 40;

    /** BonLivraison.SaisiPar : VARCHAR(40) — Dictionnaire A.3. */
    private const BL_SAISI_PAR_LONGUEUR_MAX = 40;

    /**
     * BonLivraison.ModifiePar : VARCHAR(50) — SEULE exception de longueur,
     * ET faute d'orthographe figée (sans accent) — Dictionnaire A.3,
     * CLAUDE.md « points d'attention du schéma legacy ».
     */
    private const BL_MODIFIE_PAR_LONGUEUR_MAX = 50;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ClientRepository $clientRepository,
        private readonly ProduitRepository $produitRepository,
        private readonly BonLivraisonRepository $bonLivraisonRepository,
        private readonly GestionnaireStock $gestionnaireStock,
        private readonly GenerateurNumeroBonCommandeAuto $generateurNumeroBonCommandeAuto,
        private readonly AuditTrail $auditTrail,
        private readonly GenerateurNumeroBonLivraisonAuto $generateurNumeroBonLivraisonAuto,
    ) {
    }

    /**
     * @throws ClientObligatoireException           RG-VTE-01, client manquant
     * @throws LigneRequiseException                 RG-VTE-01, aucune ligne
     *                                                (`LigneRequiseException::pourBonLivraison()`,
     *                                                décision actée en Tâche 1)
     * @throws QuantiteInvalideException             RG-VTE-02, quantité ≤ 0
     * @throws ProduitMagasinIncompatibleException   RG-VTE-04, produit d'un
     *                                                autre magasin que celui
     *                                                déterminé par la
     *                                                première ligne (ou
     *                                                identifiant de produit
     *                                                inconnu, défense en
     *                                                profondeur)
     * @throws NumeroBonLivraisonExistantException   RG-VTE-22, numéro déjà
     *                                                utilisé
     * @throws StockInsuffisantException             RG-VTE-21, levée
     *                                                nativement par
     *                                                `GestionnaireStock`
     */
    public function execute(ValiderLivraisonSansBonCommandeCommande $donnees, string $utilisateur): ValiderLivraisonSansBonCommandeResultat
    {
        $connexion = $this->entityManager->getConnection();
        $connexion->beginTransaction();

        try {
            $resultat = $this->executeCoeur($donnees, $utilisateur);

            $connexion->commit();

            return $resultat;
        } catch (
            ClientObligatoireException|
            LigneRequiseException|
            QuantiteInvalideException|
            ProduitMagasinIncompatibleException|
            NumeroBonLivraisonExistantException|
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
     * `ValiderBonLivraisonUseCase`/`ValiderVenteDirecteUseCase`).
     */
    private function executeCoeur(ValiderLivraisonSansBonCommandeCommande $donnees, string $utilisateur): ValiderLivraisonSansBonCommandeResultat
    {
        $this->exigerUneTransactionOuverte();

        // (a) RG-VTE-01 : client obligatoire.
        $client = $this->resoudreClientObligatoire($donnees->idClient);

        // (a) RG-VTE-01 : au moins une ligne — message BL (décision actée en
        // Tâche 1, `LigneRequiseException::pourBonLivraison()`).
        if ([] === $donnees->lignes) {
            throw LigneRequiseException::pourBonLivraison();
        }

        // (b) RG-VTE-02 : quantité > 0 sur CHAQUE ligne, validée AVANT toute
        // résolution de produit/magasin — même ordre que `CreerCommandeUseCase`.
        foreach ($donnees->lignes as $ligne) {
            if ((int) $ligne->quantite <= 0) {
                throw QuantiteInvalideException::pourCommande();
            }
        }

        $commun = $donnees->commun ?? false;

        // (c) Magasin/commun calculés depuis la PREMIÈRE ligne — jamais
        // saisis (même décision #1bis que `CreerCommandeUseCase`).
        $premiereLigne = $donnees->lignes[0];
        $premierProduit = $this->resoudreProduit($premiereLigne->idProduit);
        $magasin = $premierProduit->getMagasin();

        if (!$magasin instanceof Magasin) {
            throw ProduitMagasinIncompatibleException::produitIntrouvable();
        }

        $lignesResolues = [];
        foreach ($donnees->lignes as $index => $ligneLivraisonSansBC) {
            $produit = 0 === $index ? $premierProduit : $this->resoudreProduit($ligneLivraisonSansBC->idProduit);

            // (c) RG-VTE-04 : chaque ligne APRÈS la première doit porter un
            // produit du même magasin que celui déterminé à la première
            // ligne, sauf si `commun` est coché.
            if ($index > 0 && !$commun) {
                $magasinProduit = $produit->getMagasin();
                if (!$magasinProduit instanceof Magasin || $magasinProduit->getIdMagasin() !== $magasin->getIdMagasin()) {
                    throw ProduitMagasinIncompatibleException::pourVente($magasin);
                }
            }

            $lignesResolues[] = ['produit' => $produit, 'quantite' => (int) $ligneLivraisonSansBC->quantite];
        }

        $maintenant = new \DateTimeImmutable();

        // (d) Numéro de BL FACULTATIF (correctif 04/09/2026) : généré si
        // absent — voir docblock de classe et de
        // `ValiderLivraisonSansBonCommandeCommande`.
        $numBonLivraison = $donnees->numBonLivraison;
        if (null === $numBonLivraison || '' === trim($numBonLivraison)) {
            $numBonLivraison = $this->generateurNumeroBonLivraisonAuto->generer(
                (string) $magasin->getIdMagasin(),
                'SBC',
                $maintenant,
            );
        }

        // RG-VTE-22 : unicité du numéro de bon de livraison.
        if (null !== $this->bonLivraisonRepository->rechercherParNumero($numBonLivraison)) {
            throw NumeroBonLivraisonExistantException::dejaUtilise();
        }

        // (e) Génération du numéro de BC auto, à partir du numéro de BL
        // saisi et de la date système (JAMAIS d'une date saisie par
        // l'utilisateur — aucun champ date dans ce DTO).
        $numeroBonCommandeAuto = $this->generateurNumeroBonCommandeAuto->genererDepuisBL($numBonLivraison, $maintenant);

        $identifiantLegacyCommande = IdentifiantLegacyTronque::pour($utilisateur, self::COMMANDE_IDENTIFIANT_LONGUEUR_MAX);

        // (f) Persist Commande — type `SBC` (PAS `SLC`, valeur historique
        // morte, CLAUDE.md), état `AUTO_EN_ATTENTE_REGULARISATION`
        // (RG-VTE-07, décision #2) : `Esttraite=1, EstCompleted=0,
        // EstRegularise=0`, `DateDeRegularisation` reste `null`.
        $commandeEntite = new Commande();
        $commandeEntite->setType('SBC');
        $commandeEntite->setClient($client);
        $commandeEntite->setIdMagasin($magasin->getIdMagasin());
        $commandeEntite->setCommun($commun);
        $commandeEntite->setDateCommande($maintenant);
        $commandeEntite->setNumeroBonCommande($numeroBonCommandeAuto);
        $commandeEntite->setSaisiPar($identifiantLegacyCommande);
        $commandeEntite->setSaisiLe($maintenant);
        $commandeEntite->setModifiePar($identifiantLegacyCommande);
        $commandeEntite->setModifieLe($maintenant);
        $commandeEntite->setEstTraitee(true);
        $commandeEntite->setEstCompleted(false);
        $commandeEntite->setEstRegularise(false);

        $this->entityManager->persist($commandeEntite);
        $this->entityManager->flush();

        // (f) LigneCde recopiées des lignes livrées (RG-VTE-05).
        foreach ($lignesResolues as $donneesLigne) {
            /** @var Produit $produit */
            $produit = $donneesLigne['produit'];
            /** @var int $quantite */
            $quantite = $donneesLigne['quantite'];

            $ligneCde = new LigneCde();
            $ligneCde->setCommande($commandeEntite);
            $ligneCde->setProduit($produit);
            $ligneCde->setReference($produit->getReference());
            $ligneCde->setLibProd($produit->getLibelle());
            $ligneCde->setQuantite($quantite);

            $this->entityManager->persist($ligneCde);
        }

        $this->entityManager->flush();

        $identifiantLegacyBLSaisiPar = IdentifiantLegacyTronque::pour($utilisateur, self::BL_SAISI_PAR_LONGUEUR_MAX);
        $identifiantLegacyBLModifiePar = IdentifiantLegacyTronque::pour($utilisateur, self::BL_MODIFIE_PAR_LONGUEUR_MAX);

        $idClient = $client->getIdClient();
        $nomClient = $client->getNom() ?? '';

        // (g) Persist BonLivraison, lié à cette Commande auto-générée —
        // magasin/commun hérités, même patron que `ValiderBonLivraisonUseCase`.
        $bonLivraison = new BonLivraison();
        $bonLivraison->setCommande($commandeEntite);
        $bonLivraison->setIdClient($idClient);
        $bonLivraison->setNumBonLivraison($numBonLivraison);
        $bonLivraison->setIdMagasin($magasin->getIdMagasin());
        $bonLivraison->setCommun($commun);
        $bonLivraison->setDateLivraison($donnees->dateLivraison);
        $bonLivraison->setNumFacture($donnees->numFacture);
        $bonLivraison->setNumProforma($donnees->numProforma);
        $bonLivraison->setSaisiPar($identifiantLegacyBLSaisiPar);
        $bonLivraison->setSaisiLe($maintenant);
        $bonLivraison->setModifiePar($identifiantLegacyBLModifiePar);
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
            $ligneBL->setReference($produit->getReference());
            $ligneBL->setLibProd($produit->getLibelle());
            $ligneBL->setQuantite((string) $quantite);

            $this->entityManager->persist($ligneBL);

            $lignesPersistees[] = ['produit' => $produit, 'quantite' => $quantite, 'ligne' => $ligneBL];
        }

        $this->entityManager->flush();

        // RG-VTE-27 : la commande porte la référence de son propre BL.
        $commandeEntite->setRefBonLivraison($numBonLivraison);
        $this->entityManager->flush();

        // (h) GestionnaireStock — un mouvement LIVRAISON par ligne
        // (CLAUDE.md règle 4, RG-VTE-21 levée nativement, aucun
        // pré-contrôle dédié — décision #3, Origine reste MANUEL).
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
                saisiPar: $identifiantLegacyBLSaisiPar,
            );
        }

        $this->gestionnaireStock->enregistrerMouvements($demandes);

        // (i) Deux audits CREATION distincts — décision #1.
        $this->journaliserCreationBonLivraison($bonLivraison, $utilisateur, $lignesResolues);
        $this->journaliserCreationCommande($commandeEntite, $utilisateur, $lignesResolues);

        return new ValiderLivraisonSansBonCommandeResultat($bonLivraison, $commandeEntite);
    }

    private function exigerUneTransactionOuverte(): void
    {
        if (!$this->entityManager->getConnection()->isTransactionActive()) {
            throw new \LogicException('ValiderLivraisonSansBonCommandeUseCase::executeCoeur() doit être appelé depuis une transaction déjà ouverte.');
        }
    }

    private function resoudreClientObligatoire(?string $idClient): Client
    {
        if (null === $idClient || '' === $idClient) {
            throw ClientObligatoireException::pourCommande();
        }

        $client = $this->clientRepository->find($idClient);

        if (!$client instanceof Client) {
            throw ClientObligatoireException::pourCommande();
        }

        return $client;
    }

    /**
     * Défense en profondeur (même patron que `CreerCommandeUseCase::resoudreProduit()`) :
     * un identifiant de produit inconnu (formulaire trafiqué, produit
     * supprimé entre le chargement du formulaire et la soumission) est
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
    private function journaliserCreationBonLivraison(BonLivraison $bonLivraison, string $utilisateur, array $lignes): void
    {
        $lignesAudit = $this->lignesAudit($lignes);

        $entree = $this->auditTrail->construire(
            action: Action::CREATION,
            utilisateur: $utilisateur,
            application: self::APPLICATION,
            entite: 'BonLivraison',
            idEntite: $bonLivraison->getIdBonLivraison(),
            numDocument: $bonLivraison->getNumBonLivraison(),
            idMagasin: $bonLivraison->getIdMagasin(),
            // Rien sur `motif` : saisie humaine standard du BL, à la
            // différence de l'audit de la Commande ci-dessous (décision #1).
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

    /**
     * @param list<array{produit: Produit, quantite: int}> $lignes
     */
    private function journaliserCreationCommande(Commande $commandeEntite, string $utilisateur, array $lignes): void
    {
        $lignesAudit = $this->lignesAudit($lignes);

        $entree = $this->auditTrail->construire(
            action: Action::CREATION,
            utilisateur: $utilisateur,
            application: self::APPLICATION,
            entite: 'Commande',
            idEntite: $commandeEntite->getIdCommande(),
            numDocument: $commandeEntite->getNumeroBonCommande(),
            idMagasin: $commandeEntite->getIdMagasin(),
            // Décision #1 : seul moyen de transmettre « origine automatique »
            // (SFD, scénario S3) — `AuditLog` n'a pas de colonne `Origine`
            // (réservée à `MouvementStock`).
            motif: self::MOTIF_COMMANDE_AUTO_GENEREE,
            nouvellesValeurs: [
                'idClient' => $commandeEntite->getClient()?->getIdClient(),
                'type' => $commandeEntite->getType(),
                'commun' => $commandeEntite->isCommun(),
                'numeroBonCommande' => $commandeEntite->getNumeroBonCommande(),
                'estTraitee' => $commandeEntite->isEstTraitee(),
                'estCompleted' => $commandeEntite->isEstCompleted(),
                'estRegularise' => $commandeEntite->isEstRegularise(),
                'dateDeRegularisation' => $commandeEntite->getDateDeRegularisation()?->format('Y-m-d'),
                'lignes' => $lignesAudit,
            ],
        );

        $this->entityManager->persist($entree);
        $this->entityManager->flush();
    }

    /**
     * Liste (et NON tableau associatif indexé par produit) : si le
     * formulaire soumet deux lignes portant le MÊME produit (RG-VTE-01/02/04
     * ne l'interdisent pas), chaque ligne saisie doit apparaître dans
     * l'audit sans écraser la précédente — reconstitution d'historique,
     * docs/Lot3/11_Matrice_Tracabilite.
     *
     * @param list<array{produit: Produit, quantite: int}> $lignes
     * @return list<array{idProduit: string, quantite: int}>
     */
    private function lignesAudit(array $lignes): array
    {
        $lignesAudit = [];
        foreach ($lignes as $donnees) {
            /** @var Produit $produit */
            $produit = $donnees['produit'];
            $lignesAudit[] = [
                'idProduit' => (string) $produit->getIdProduit(),
                'quantite' => $donnees['quantite'],
            ];
        }

        return $lignesAudit;
    }
}
