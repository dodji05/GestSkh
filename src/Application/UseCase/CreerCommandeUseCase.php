<?php

declare(strict_types=1);

namespace App\Application\UseCase;

use App\Application\Command\CreerCommandeCommande;
use App\Application\Result\CreerCommandeResultat;
use App\Domain\Entity\Client;
use App\Domain\Entity\Commande;
use App\Domain\Entity\LigneCde;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Exception\ClientObligatoireException;
use App\Domain\Exception\LigneRequiseException;
use App\Domain\Exception\NumeroBonCommandeDoublonException;
use App\Domain\Exception\ProduitMagasinIncompatibleException;
use App\Domain\Exception\QuantiteInvalideException;
use App\Domain\Service\GenerateurNumeroBonCommandeCas1;
use App\Infrastructure\Audit\Action;
use App\Infrastructure\Audit\AuditTrail;
use App\Infrastructure\Legacy\IdentifiantLegacyTronque;
use App\Infrastructure\Repository\ClientRepository;
use App\Infrastructure\Repository\CommandeRepository;
use App\Infrastructure\Repository\ProduitRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * UC-M4-01, étapes 1-3 (docs/Lot2/05_SFD) — création d'un bon de commande
 * (Cas 1, `ALC`). **Aucun impact sur le stock** : CLAUDE.md, « invariants du
 * stock », « une commande ne modifie jamais le stock » — ce use case
 * n'injecte ni n'appelle jamais `GestionnaireStock` (CLAUDE.md règle 4, la
 * violer serait un défaut Critical).
 *
 * Contrôle de permission (`Permission::CREER_COMMANDE`) fait par le
 * contrôleur, jamais ici (CLAUDE.md règle 3), même philosophie que
 * `SaisirEntreeStockUseCase`/`CreerModifierProduitUseCase`.
 *
 * Transaction gérée MANUELLEMENT ici (`beginTransaction()`/`commit()`/
 * `rollBack()`), PAS via `EntityManagerInterface::wrapInTransaction()` —
 * même patron et même justification que `SaisirEntreeStockUseCase` (M3,
 * Critical trouvé et corrigé en Tâche 2 de ce module) et
 * `CreerModifierProduitUseCase` (M2) : `wrapInTransaction()` ferme
 * systématiquement l'EntityManager sur TOUTE exception, y compris les refus
 * métier ATTENDUS de ce use case (RG-VTE-01/02/04), alors que le contrôleur
 * doit pouvoir réafficher le formulaire dans la MÊME requête après un tel
 * refus.
 *
 * **Décision #1bis (revue post-Tâche 1, fait foi sur le brief)** : le
 * formulaire de bon de commande N'A PAS de sélecteur de magasin — contraire
 * à l'entrée de stock (M3). `CreerCommandeCommande::$idMagasin` est ignoré
 * ici : le magasin du document est CALCULÉ à partir du produit de la
 * PREMIÈRE ligne soumise (`$lignes[0]`), jamais lu depuis le DTO. Chaque
 * ligne SUIVANTE doit porter un produit du même magasin (RG-VTE-04), sauf
 * `commun` coché.
 *
 * Cloisonnement (défense en profondeur, décision #4 documentée dans le
 * rapport de Tâche 2) : la vérification « le produit soumis appartient au
 * périmètre magasin de l'utilisateur non-admin » est faite dans le
 * CONTRÔLEUR (`CommandeController::nouveau()`), pas ici — même patron
 * exact que le fix Critical de `EntreeStockController::formulaire()` (M3
 * Tâche 4), qui vérifie `PerimetreMagasin::peutVoirMagasin()` AVANT
 * d'appeler le use case plutôt que de faire porter un service
 * d'autorisation (`PerimetreMagasinResolver`) par la couche Application.
 * Aucun use case existant du projet (`SaisirEntreeStockUseCase`,
 * `CreerModifierProduitUseCase`…) n'injecte `PerimetreMagasinResolver` — le
 * conserver ainsi maintient l'uniformité : le use case ne connaît QUE la
 * cohérence produit ↔ document (RG-VTE-04), jamais l'identité de
 * l'utilisateur qui soumet.
 */
final class CreerCommandeUseCase
{
    /** CLAUDE.md règle 7 : toute écriture Symfony est signée SYMFONY. */
    private const APPLICATION = 'SYMFONY';

    /**
     * Structure figée : `Commande.SaisiPar`/`ModifiéPar` sont VARCHAR(40)
     * (Dictionnaire A.1, confirmé par `Commande.php`) — même convention que
     * `SaisirEntreeStockUseCase`/`CreerModifierProduitUseCase`
     * (`IdentifiantLegacyTronque`).
     */
    private const IDENTIFIANT_LEGACY_LONGUEUR_MAX = 40;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ClientRepository $clientRepository,
        private readonly ProduitRepository $produitRepository,
        private readonly CommandeRepository $commandeRepository,
        private readonly AuditTrail $auditTrail,
        private readonly GenerateurNumeroBonCommandeCas1 $generateurNumero,
    ) {
    }

    /**
     * @throws ClientObligatoireException          RG-VTE-01, client manquant
     * @throws LigneRequiseException                RG-VTE-01, aucune ligne
     * @throws QuantiteInvalideException            RG-VTE-02, quantité ≤ 0
     * @throws ProduitMagasinIncompatibleException  RG-VTE-04, produit d'un
     *                                               autre magasin que celui
     *                                               déterminé par la
     *                                               première ligne (ou
     *                                               identifiant de produit
     *                                               inconnu, défense en
     *                                               profondeur)
     */
    public function execute(CreerCommandeCommande $commande, string $utilisateur): CreerCommandeResultat
    {
        $connexion = $this->entityManager->getConnection();
        $connexion->beginTransaction();

        try {
            $resultat = $this->executeCoeur($commande, $utilisateur);

            $connexion->commit();

            return $resultat;
        } catch (
            ClientObligatoireException|
            LigneRequiseException|
            QuantiteInvalideException|
            ProduitMagasinIncompatibleException|
            NumeroBonCommandeDoublonException $exception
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
     * Cœur de la création, SANS gestion de transaction — l'appelant DOIT
     * déjà avoir une transaction ouverte sur la même connexion (voir le
     * docblock de la classe, même garde-fou que `SaisirEntreeStockUseCase`).
     */
    private function executeCoeur(CreerCommandeCommande $commande, string $utilisateur): CreerCommandeResultat
    {
        $this->exigerUneTransactionOuverte();

        // RG-VTE-01 : client obligatoire.
        $client = $this->resoudreClientObligatoire($commande->idClient);

        // RG-VTE-01 : au moins une ligne.
        if ([] === $commande->lignes) {
            throw LigneRequiseException::pourCommande();
        }

        // RG-VTE-02 : quantité > 0 sur CHAQUE ligne, validée AVANT toute
        // résolution de produit/magasin — même ordre que le brief (§Séquence
        // attendue, étape 3 avant étape 4).
        foreach ($commande->lignes as $ligne) {
            if ((int) $ligne->quantite <= 0) {
                throw QuantiteInvalideException::pourCommande();
            }
        }

        $commun = $commande->commun ?? false;

        // Décision #1bis : le magasin du document est calculé à partir du
        // produit de la PREMIÈRE ligne — jamais saisi, jamais lu depuis
        // `$commande->idMagasin` (DTO conservé tel quel dans sa forme pour
        // rester cohérent avec `SaisirEntreeStockCommande`, mais ignoré ici).
        $premiereLigne = $commande->lignes[0];
        $premierProduit = $this->resoudreProduit($premiereLigne->idProduit);
        $magasin = $premierProduit->getMagasin();

        if (!$magasin instanceof Magasin) {
            // Défense en profondeur : un produit sans magasin rattaché ne
            // peut structurellement pas déterminer le magasin du document —
            // même famille de défaut que RG-VTE-04 (référence produit
            // incohérente), CLAUDE.md règle 8 (signalé, pas inventé).
            throw ProduitMagasinIncompatibleException::produitIntrouvable();
        }

        $identifiantLegacy = IdentifiantLegacyTronque::pour(
            $utilisateur,
            self::IDENTIFIANT_LEGACY_LONGUEUR_MAX,
        );

        $maintenant = new \DateTimeImmutable();

        // Révision docs/superpowers/specs/2026-08-22-confirmation-bl-et-modification-bc-design.md
        // §4 : numéro facultatif, auto-généré si vide. Un numéro fourni
        // n'est JAMAIS écrasé.
        $numeroBonCommande = $commande->numeroBonCommande;
        if (null === $numeroBonCommande || '' === $numeroBonCommande) {
            $numeroBonCommande = $this->generateurNumero->generer($magasin->getIdMagasin() ?? '0', $maintenant);
        }

        // RG-VTE-10 (répliqué depuis RegulariserCommandeUseCase, même
        // patron que RG-REF-07) : alerte NON bloquante si le numéro saisi
        // par l'utilisateur existe déjà pour CE client — seulement si un
        // numéro a été explicitement fourni (un numéro auto-généré, résolu
        // juste au-dessus, ne peut pas être un doublon).
        if (
            null !== $commande->numeroBonCommande
            && '' !== $commande->numeroBonCommande
            && !$commande->confirmerMalgreDoublon
            && $this->commandeRepository->existeNumeroPourClient($commande->numeroBonCommande, $client, '0')
        ) {
            throw NumeroBonCommandeDoublonException::pour();
        }

        $commandeEntite = new Commande();
        $commandeEntite->setType('ALC');
        $commandeEntite->setClient($client);
        $commandeEntite->setIdMagasin($magasin->getIdMagasin());
        $commandeEntite->setCommun($commun);
        // Correctif (revue Tâche 2, finding Important) : `DateCommande` est
        // une SAISIE de l'étape 1 du SFD (« Sélection du client, date, n° de
        // bon de commande »), pas la date système — à la différence de
        // `SaisiLe`/`ModifiéLe` ci-dessous, qui restent, eux, calculés au
        // moment de l'écriture. `Assert\NotBlank` sur
        // `CreerCommandeCommande::$dateCommande` garantit qu'elle n'est
        // jamais `null` à ce stade.
        $commandeEntite->setDateCommande($commande->dateCommande);
        // Même correctif : le numéro RÉEL du bon de commande fourni par le
        // client (pas le numéro provisoire auto-généré des Cas 2/3,
        // RG-VTE-06/07, hors périmètre de ce sous-lot `ALC`).
        $commandeEntite->setNumeroBonCommande($numeroBonCommande);
        $commandeEntite->setSaisiPar($identifiantLegacy);
        $commandeEntite->setSaisiLe($maintenant);
        // `ModifiéPar` est NOT NULL (Commande.php) : aucune modification n'a
        // encore eu lieu à la création, même valeur que `SaisiPar` — patron
        // que `CreerModifierProduitUseCase` applique déjà pour `Produit`.
        $commandeEntite->setModifiePar($identifiantLegacy);
        $commandeEntite->setModifieLe($maintenant);
        $commandeEntite->setEstTraitee(false);
        $commandeEntite->setEstCompleted(false);
        $commandeEntite->setEstRegularise(false);

        $this->entityManager->persist($commandeEntite);
        $this->entityManager->flush();

        $lignesPersistees = [];

        foreach ($commande->lignes as $index => $ligneCommande) {
            $produit = 0 === $index ? $premierProduit : $this->resoudreProduit($ligneCommande->idProduit);

            // RG-VTE-04 : chaque ligne APRÈS la première doit porter un
            // produit du même magasin que celui déterminé à la première
            // ligne, sauf si `commun` est coché.
            if ($index > 0 && !$commun) {
                $magasinProduit = $produit->getMagasin();
                if (!$magasinProduit instanceof Magasin || $magasinProduit->getIdMagasin() !== $magasin->getIdMagasin()) {
                    throw ProduitMagasinIncompatibleException::pourVente($magasin);
                }
            }

            $ligneCde = new LigneCde();
            $ligneCde->setCommande($commandeEntite);
            $ligneCde->setProduit($produit);
            // Champs figés au moment de la saisie, même patron que
            // `LigneEntreStock` (CLAUDE.md, « points d'attention du schéma
            // legacy ») : PAS une FK vivante, une copie.
            $ligneCde->setReference($produit->getReference());
            $ligneCde->setLibProd($produit->getLibelle());
            $ligneCde->setQuantite((int) $ligneCommande->quantite);

            $this->entityManager->persist($ligneCde);

            $lignesPersistees[] = ['produit' => $produit, 'quantite' => (int) $ligneCommande->quantite];
        }

        $this->entityManager->flush();

        // Aucun appel à GestionnaireStock ici (CLAUDE.md règle 4/invariants
        // du stock) : une commande ne mouvemente jamais le stock.

        $this->journaliserCreation($commandeEntite, $utilisateur, $lignesPersistees);

        return new CreerCommandeResultat($commandeEntite);
    }

    private function exigerUneTransactionOuverte(): void
    {
        if (!$this->entityManager->getConnection()->isTransactionActive()) {
            throw new \LogicException('CreerCommandeUseCase::executeCoeur() doit être appelé depuis une transaction déjà ouverte.');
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
     * Défense en profondeur (même patron que `SaisirEntreeStockUseCase::executeCoeur()`,
     * RG-APP-05) : un identifiant de produit inconnu (formulaire trafiqué,
     * produit supprimé entre le chargement du formulaire et la soumission)
     * est refusé plutôt que de traverser silencieusement.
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
    private function journaliserCreation(Commande $commandeEntite, string $utilisateur, array $lignes): void
    {
        $lignesAudit = [];
        foreach ($lignes as $donnees) {
            /** @var Produit $produit */
            $produit = $donnees['produit'];
            $lignesAudit[(string) $produit->getIdProduit()] = $donnees['quantite'];
        }

        $entree = $this->auditTrail->construire(
            action: Action::CREATION,
            utilisateur: $utilisateur,
            application: self::APPLICATION,
            entite: 'Commande',
            idEntite: $commandeEntite->getIdCommande(),
            // Correctif (revue Tâche 2) : `NuméroBonCommande` (numéro RÉEL
            // fourni par le client) est désormais toujours renseigné à la
            // création — même patron que `EntreeStock.RefLivraison` comme
            // `numDocument`, plus parlant que l'IDCommande technique.
            numDocument: $commandeEntite->getNumeroBonCommande(),
            idMagasin: $commandeEntite->getIdMagasin(),
            nouvellesValeurs: [
                'idClient' => $commandeEntite->getClient()?->getIdClient(),
                'type' => $commandeEntite->getType(),
                'commun' => $commandeEntite->isCommun(),
                'dateCommande' => $commandeEntite->getDateCommande()?->format('Y-m-d'),
                'numeroBonCommande' => $commandeEntite->getNumeroBonCommande(),
                'lignes' => $lignesAudit,
            ],
        );

        $this->entityManager->persist($entree);
        $this->entityManager->flush();
    }
}
