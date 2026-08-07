<?php

declare(strict_types=1);

namespace App\Application\UseCase;

use App\Application\Command\SaisirEntreeStockCommande;
use App\Application\Result\SaisirEntreeStockResultat;
use App\Domain\Entity\EntreeStock;
use App\Domain\Entity\Fournisseur;
use App\Domain\Entity\LigneEntreStock;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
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
use App\Infrastructure\Repository\EntreeStockRepository;
use App\Infrastructure\Repository\FournisseurRepository;
use App\Infrastructure\Repository\MagasinRepository;
use App\Infrastructure\Repository\ProduitRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * UC-M3-01 — saisie d'une entrée de stock (docs/Lot2/05_SFD, §UC-M3-01).
 * Premier use case du projet où saisir un document métier fait réellement
 * bouger `Stock`/`MouvementStock` via `GestionnaireStock` (CLAUDE.md règle 4).
 *
 * Contrôle de permission (`Permission::SAISIR_ENTREE_STOCK`) fait par le
 * contrôleur, jamais ici (CLAUDE.md règle 3 — même philosophie que
 * `CreerModifierProduitUseCase`).
 *
 * Revue du plan (Tâche 2) : transaction gérée MANUELLEMENT ici plutôt que via
 * `EntityManagerInterface::wrapInTransaction()` — même patron et même
 * justification que `CreerModifierProduitUseCase::execute()` (relire son
 * docblock pour le détail complet). `wrapInTransaction()` ferme
 * systématiquement l'EntityManager (`close()` dans son `finally`) sur TOUTE
 * exception, y compris les refus métier ATTENDUS de ce use case
 * (RG-APP-02/03/04/05) : le contrôleur doit pouvoir réafficher le formulaire
 * dans la MÊME requête après un tel refus, ce qui suppose de recharger la
 * liste des produits du magasin choisi (`ProduitRepository::trouverParMagasin()`)
 * — un accès EntityManager après le `catch`, exactement le scénario qui
 * provoquait un `EntityManagerClosed` (500) avant la correction de M2 Tâche
 * 4/correction finale. `entityManager->clear()` détache les entités gérées
 * sans fermer l'EntityManager ; une erreur véritablement inattendue garde,
 * elle, la fermeture complète (protection standard de Doctrine).
 *
 * REVUE TÂCHE 3 (UC-M3-02, `ModifierAnnulerEntreeStockUseCase`) : la
 * construction d'une entrée de stock (magasin, unicité de la référence de
 * livraison, agrégation des lignes, RG-APP-04/05, mouvements
 * APPROVISIONNEMENT, audit CREATION) est désormais extraite dans
 * `executeCoeur()`, SANS aucune gestion de transaction — `execute()`
 * ci-dessous n'est plus qu'un mince wrapper transactionnel autour d'elle.
 *
 * Pourquoi cette factorisation plutôt que d'appeler `execute()` tel quel
 * depuis la Tâche 3 (T21, recréation d'une entrée après annulation) : T21 a
 * besoin d'englober snapshot + annulation + suppression + recréation dans
 * UNE SEULE transaction (CLAUDE.md règle 5). Appeler `execute()` imbriqué
 * dedans aurait ouvert une seconde transaction DBAL sur la MÊME connexion :
 * `beginTransaction()`/`commit()`/`rollBack()` de Doctrine DBAL gèrent
 * l'imbrication par un simple compteur (pas de vraies savepoints ici), si
 * bien qu'un `rollBack()` interne à `execute()` — sur un refus RG-APP
 * attendu de la recréation, par ex. — aurait marqué la connexion
 * "rollback-only" et fait échouer le `commit()` externe de la Tâche 3 de
 * façon peu lisible. Pire : le `entityManager->clear()` du `catch` métier
 * d'`execute()` aurait détaché TOUTES les entités gérées, y compris celles
 * déjà écrites par la Tâche 3 dans la même transaction (snapshot d'audit,
 * entrée en cours de suppression). `executeCoeur()` ne touche jamais la
 * connexion : il peut être appelé en toute sécurité depuis une transaction
 * déjà ouverte par un appelant tiers, exactement comme `GestionnaireStock`
 * l'exige de lui-même (`exigerUneTransactionOuverte()`, repris ici à
 * l'identique).
 */
final class SaisirEntreeStockUseCase
{
    /** CLAUDE.md règle 7 : toute écriture Symfony est signée SYMFONY. */
    private const APPLICATION = 'SYMFONY';

    /**
     * Origine du mouvement : saisie manuelle d'une entrée de stock.
     * `MouvementStock.Origine` est un domaine FERMÉ (`docs/Lot3/14_Contrat_Interoperabilite_WinDev.md` :
     * `MANUEL` · `AUTO` · `MIGRATION`), confirmé par le scénario S1
     * (Approvisionnement, T20) de `docs/Lot1/04_Specification_MouvementStock_Audit_Inventaire.md`,
     * qui fixe explicitement `Origine = MANUEL` pour ce cas précis. `'SAISIE'`
     * (finding I-1, revue finale de branche M3) était une valeur inédite,
     * absente du domaine contractuel — invisible pour WinDev, qui filtre sur
     * `Origine` en lisant la même table (CLAUDE.md règle 7).
     */
    private const ORIGINE_MOUVEMENT = 'MANUEL';

    /**
     * Structure figée : `EntréeStock.SaisiPar` est VARCHAR(40) — même
     * convention que `CreerModifierProduitUseCase` (voir
     * `IdentifiantLegacyTronque` pour le détail complet, applicable à tout
     * le projet).
     */
    private const IDENTIFIANT_LEGACY_LONGUEUR_MAX = 40;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MagasinRepository $magasinRepository,
        private readonly ProduitRepository $produitRepository,
        private readonly FournisseurRepository $fournisseurRepository,
        private readonly EntreeStockRepository $entreeStockRepository,
        private readonly GestionnaireStock $gestionnaireStock,
        private readonly AuditTrail $auditTrail,
    ) {
    }

    /**
     * @throws MagasinObligatoireException        RG-APP-02, magasin manquant
     * @throws RefLivraisonDejaUtiliseeException   RG-APP-03, référence de
     *                                             livraison déjà utilisée
     * @throws ProduitMagasinIncompatibleException RG-APP-05, produit hors du
     *                                             magasin de l'entrée (ou
     *                                             identifiant de produit
     *                                             inconnu — défense en
     *                                             profondeur contre un
     *                                             formulaire trafiqué, le
     *                                             sélecteur réel étant
     *                                             restreint côté contrôleur)
     * @throws QuantiteInvalideException           RG-APP-04, quantité
     *                                             agrégée (décision #3) ≤ 0
     */
    public function execute(SaisirEntreeStockCommande $commande, string $utilisateur): SaisirEntreeStockResultat
    {
        $connexion = $this->entityManager->getConnection();
        $connexion->beginTransaction();

        try {
            $resultat = $this->executeCoeur($commande, $utilisateur);

            $connexion->commit();

            return $resultat;
        } catch (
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
     * Cœur de la saisie, SANS gestion de transaction — l'appelant DOIT
     * déjà avoir une transaction ouverte sur la même connexion (voir le
     * docblock de la classe). `execute()` ci-dessus est le seul appelant
     * "racine" ; `ModifierAnnulerEntreeStockUseCase` (Tâche 3) est le second,
     * imbriqué dans sa propre transaction.
     *
     * @throws MagasinObligatoireException        RG-APP-02, magasin manquant
     * @throws RefLivraisonDejaUtiliseeException   RG-APP-03, référence de
     *                                             livraison déjà utilisée
     * @throws ProduitMagasinIncompatibleException RG-APP-05, produit hors du
     *                                             magasin de l'entrée
     * @throws QuantiteInvalideException           RG-APP-04, quantité
     *                                             agrégée (décision #3) ≤ 0
     * @throws FournisseurIntrouvableException     RG-APP-01, fournisseur
     *                                             manquant ou inexistant (M-1)
     * @throws LigneRequiseException               RG-APP-01, aucune ligne
     *                                             exploitable après
     *                                             agrégation (finding I-3)
     */
    public function executeCoeur(SaisirEntreeStockCommande $commande, string $utilisateur): SaisirEntreeStockResultat
    {
        $this->exigerUneTransactionOuverte();

        $magasin = $this->resoudreMagasinObligatoire($commande->idMagasin);

        $this->verifierRefLivraisonUnique($commande->refLivraison);

        // Décision #3 : agrégation AUTOMATIQUE des lignes portant le même
        // idProduit (quantités sommées), AVANT toute validation de ligne
        // — transformation silencieuse, pas de confirmation en deux temps.
        $quantitesParIdProduit = $this->agregerLignesParProduit($commande->lignes);

        // RG-APP-01 (finding I-3, revue finale M3) : « ...et au moins une
        // ligne » — le texte complet de la règle, jamais vérifié avant ce
        // correctif. Contrôle posé ICI, APRÈS l'agrégation mais AVANT toute
        // écriture (même le premier `flush()` de l'EntreeStock, quelques
        // lignes plus bas) : sans lui, un formulaire soumis avec toutes ses
        // lignes vides créait un en-tête orphelin qui consommait
        // définitivement la RefLivraison (contrainte UNIQUE).
        if ([] === $quantitesParIdProduit) {
            throw LigneRequiseException::pourEntreeStock();
        }

        $fournisseur = $this->resoudreFournisseurObligatoire($commande->idFournisseur);

        $identifiantLegacy = IdentifiantLegacyTronque::pour(
            $utilisateur,
            self::IDENTIFIANT_LEGACY_LONGUEUR_MAX,
        );

        $entreeStock = new EntreeStock();
        $entreeStock->setFournisseur($fournisseur);
        $entreeStock->setDateAppro($commande->dateAppro);
        $entreeStock->setRefLivraison($commande->refLivraison);
        $entreeStock->setIdMagasin($magasin->getIdMagasin());
        $entreeStock->setSaisiPar($identifiantLegacy);
        $entreeStock->setSaisiLe(new \DateTimeImmutable());

        $this->entityManager->persist($entreeStock);
        $this->entityManager->flush();

        $lignesEntreStock = [];
        foreach ($quantitesParIdProduit as $idProduit => $quantite) {
            $produit = $this->produitRepository->find($idProduit);

            // RG-APP-05 : un produit hors du magasin de l'entrée (ou
            // introuvable — même traitement, défense en profondeur) est
            // refusé. `MouvementStock.IDMagasin` vient toujours du
            // produit (CLAUDE.md), jamais de l'en-tête du document :
            // c'est précisément ce que cette vérification protège.
            if (!$produit instanceof Produit || $produit->getMagasin()?->getIdMagasin() !== $magasin->getIdMagasin()) {
                throw ProduitMagasinIncompatibleException::pour($magasin);
            }

            // RG-APP-04 : validée ICI, sur la quantité APRÈS agrégation,
            // avec le message exact de la matrice des règles — plutôt
            // que de dépendre du message générique de
            // `GestionnaireStock::validerQuantite()`
            // (`QuantiteInvalideException::doitEtreStrictementPositive()`).
            if ($quantite <= 0) {
                throw QuantiteInvalideException::pourEntreeStock();
            }

            $ligne = new LigneEntreStock();
            $ligne->setProduit($produit);
            // Champs figés au moment de la saisie, même patron que
            // `LigneCde` (CLAUDE.md, « points d'attention du schéma
            // legacy ») : PAS une FK vivante, une copie.
            $ligne->setReference($produit->getReference());
            $ligne->setLibelle($produit->getLibelle());
            $ligne->setQuantite($quantite);
            $ligne->setEntreeStock($entreeStock);

            $this->entityManager->persist($ligne);

            $lignesEntreStock[] = ['produit' => $produit, 'quantite' => $quantite, 'ligne' => $ligne];
        }

        $this->entityManager->flush();

        $demandes = [];
        foreach ($lignesEntreStock as $donnees) {
            /** @var Produit $produit */
            $produit = $donnees['produit'];
            /** @var int $quantite */
            $quantite = $donnees['quantite'];
            /** @var LigneEntreStock $ligne */
            $ligne = $donnees['ligne'];

            $demandes[] = new DemandeMouvement(
                produit: $produit,
                sens: 'E',
                quantite: (string) $quantite,
                typeMouvement: 'APPROVISIONNEMENT',
                origine: self::ORIGINE_MOUVEMENT,
                application: self::APPLICATION,
                typeDocumentSource: 'ENTREE_STOCK',
                idDocumentSource: $entreeStock->getIdEntreeStock(),
                idLigneDocumentSource: $ligne->getIdLigneEntreStock(),
                numDocumentSource: $entreeStock->getRefLivraison(),
                // I-2 (revue finale M3) : scénario S1 (spécification
                // MouvementStock, T20) impose TypeTiers/IDTiers/NomTiers =
                // FOURNISSEUR/{id}/{nom au moment T} sur le mouvement
                // APPROVISIONNEMENT — NomTiers fait partie des « champs à ne
                // jamais omettre » du contrat WinDev, le nom figé au moment
                // du mouvement, car après une annulation pure (T22) l'entrée
                // est physiquement supprimée et le mouvement devient la SEULE
                // trace exploitable côté stock pour retrouver le fournisseur.
                typeTiers: 'FOURNISSEUR',
                idTiers: $fournisseur->getIdFournisseur(),
                nomTiers: $fournisseur->getNomFournisseur(),
                saisiPar: $identifiantLegacy,
            );
        }

        // CLAUDE.md règle 4 : GestionnaireStock, seul écrivain de
        // Stock/MouvementStock — audite lui-même MOUVEMENT_STOCK par
        // ligne, en plus de la CREATION journalisée ci-dessous sur
        // l'entrée elle-même (deux écritures d'audit distinctes).
        $this->gestionnaireStock->enregistrerMouvements($demandes);

        $this->journaliserCreation($entreeStock, $utilisateur, $quantitesParIdProduit);

        return new SaisirEntreeStockResultat($entreeStock);
    }

    /**
     * Même garde-fou que `GestionnaireStock::exigerUneTransactionOuverte()`,
     * et pour la même raison (docblock de la classe) : `executeCoeur()` ne
     * gère pas sa propre transaction, un appelant qui l'invoquerait sans
     * transaction déjà ouverte laisserait le mouvement de stock, l'entrée et
     * l'audit se répartir sur plusieurs transactions distinctes.
     */
    private function exigerUneTransactionOuverte(): void
    {
        if (!$this->entityManager->getConnection()->isTransactionActive()) {
            throw new \LogicException('SaisirEntreeStockUseCase::executeCoeur() doit être appelé depuis une transaction déjà ouverte.');
        }
    }

    private function resoudreMagasinObligatoire(?string $idMagasin): Magasin
    {
        if (null === $idMagasin || '' === $idMagasin) {
            throw MagasinObligatoireException::pourEntreeStock();
        }

        $magasin = $this->magasinRepository->find($idMagasin);

        if (!$magasin instanceof Magasin) {
            throw MagasinObligatoireException::pourEntreeStock();
        }

        return $magasin;
    }

    /**
     * M-1 (revue finale de branche M3) : `SaisirEntreeStockCommande::$idFournisseur`
     * n'est vérifié par le validateur Symfony que pour la présence d'une
     * valeur non vide — un identifiant inexistant en base (`find()` retourne
     * `null`) traversait silencieusement, créant une entrée SANS fournisseur
     * alors que RG-APP-01 le rend obligatoire. Même patron que
     * `resoudreMagasinObligatoire()`.
     */
    private function resoudreFournisseurObligatoire(?string $idFournisseur): Fournisseur
    {
        if (null === $idFournisseur || '' === $idFournisseur) {
            throw FournisseurIntrouvableException::pourEntreeStock();
        }

        $fournisseur = $this->fournisseurRepository->find($idFournisseur);

        if (!$fournisseur instanceof Fournisseur) {
            throw FournisseurIntrouvableException::pourEntreeStock();
        }

        return $fournisseur;
    }

    private function verifierRefLivraisonUnique(string $refLivraison): void
    {
        $existante = $this->entreeStockRepository->rechercherParRefLivraison($refLivraison);

        if (null !== $existante) {
            throw RefLivraisonDejaUtiliseeException::dejaUtilisee();
        }
    }

    /**
     * Décision #3 : les lignes portant le même `idProduit` sont sommées,
     * AVANT toute validation de ligne (RG-APP-04/RG-APP-05) — transformation
     * silencieuse, pas de confirmation en deux temps.
     *
     * @param list<\App\Application\Command\LigneEntreeStockCommande> $lignes
     * @return array<string, int> quantité totale indexée par idProduit,
     *                            ordre de première apparition préservé
     */
    private function agregerLignesParProduit(array $lignes): array
    {
        $quantitesParIdProduit = [];

        foreach ($lignes as $ligne) {
            $quantitesParIdProduit[$ligne->idProduit] =
                ($quantitesParIdProduit[$ligne->idProduit] ?? 0) + (int) $ligne->quantite;
        }

        return $quantitesParIdProduit;
    }

    /**
     * @param array<string, int> $quantitesParIdProduit
     */
    private function journaliserCreation(EntreeStock $entreeStock, string $utilisateur, array $quantitesParIdProduit): void
    {
        $entree = $this->auditTrail->construire(
            action: Action::CREATION,
            utilisateur: $utilisateur,
            application: self::APPLICATION,
            entite: 'EntreeStock',
            idEntite: $entreeStock->getIdEntreeStock(),
            numDocument: $entreeStock->getRefLivraison(),
            idMagasin: $entreeStock->getIdMagasin(),
            nouvellesValeurs: [
                'idFournisseur' => $entreeStock->getFournisseur()?->getIdFournisseur(),
                'refLivraison' => $entreeStock->getRefLivraison(),
                'dateAppro' => $entreeStock->getDateAppro()?->format('Y-m-d'),
                'lignes' => $quantitesParIdProduit,
            ],
        );

        $this->entityManager->persist($entree);
        $this->entityManager->flush();
    }
}
