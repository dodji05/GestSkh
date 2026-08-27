<?php

declare(strict_types=1);

namespace App\Application\UseCase;

use App\Application\Command\LigneBonLivraisonCommande;
use App\Application\Command\ValiderBonLivraisonCommande;
use App\Application\Result\ModifierAnnulerBonLivraisonResultat;
use App\Domain\Entity\BonLivraison;
use App\Domain\Entity\Client;
use App\Domain\Entity\Commande;
use App\Domain\Entity\LigneBL;
use App\Domain\Entity\LigneCde;
use App\Domain\Entity\Produit;
use App\Domain\Exception\ClientObligatoireException;
use App\Domain\Exception\LigneRequiseException;
use App\Domain\Exception\NumeroBonLivraisonExistantException;
use App\Domain\Exception\ProduitMagasinIncompatibleException;
use App\Domain\Exception\QuantiteLivreeExcedentaireException;
use App\Domain\Exception\StockInsuffisantException;
use App\Domain\Service\DemandeMouvement;
use App\Domain\Service\GestionnaireStock;
use App\Infrastructure\Audit\Action;
use App\Infrastructure\Audit\AuditTrail;
use App\Infrastructure\Legacy\IdentifiantLegacyTronque;
use App\Infrastructure\Repository\BonLivraisonRepository;
use App\Infrastructure\Repository\ClientRepository;
use App\Infrastructure\Repository\LigneBLRepository;
use App\Infrastructure\Repository\LigneCdeRepository;
use App\Infrastructure\Repository\ProduitRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * UC-M4-06/07 — modifier ou annuler un bon de livraison déjà validé.
 * Mécanisme T13 (modification) / T14 (annulation pure) de
 * docs/Lot1/03_Etats_Documents.md §2.2 : snapshot → mouvements d'annulation
 * → suppression physique → [recréation]. Réplique FIDÈLE du PRÉCÉDENT posé
 * par `ModifierAnnulerEntreeStockUseCase` (UC-M3-02, CLAUDE.md l'annonce
 * explicitement) — même structure, adaptée à `BonLivraison`/`LigneBL`.
 *
 * Contrôle de permission fait par le contrôleur, jamais ici (CLAUDE.md règle
 * 3). Le routage document-entier (BL non-`commun`, OU acteur administrateur)
 * est également une décision du contrôleur (Tâche 4 de ce sous-lot) — ce use
 * case traite TOUJOURS le document entier, sans connaître le périmètre
 * magasin ni le rôle de l'utilisateur.
 *
 * Un SEUL use case pour T13 et T14 (même décision que M3), distingués par
 * `$nouvellesValeurs` : `null` = annulation pure (T14), non-null =
 * modification (T13, les nouvelles valeurs remplacent le BL après annulation
 * de l'ancien). Reflète le mécanisme documenté : une modification EST une
 * annulation suivie d'une recréation, jamais un UPDATE en place.
 *
 * Contrairement à M3 (`ModifierAnnulerEntreeStockUseCase`), AUCUNE
 * vérification de stock en lecture seule avant écriture : l'annulation d'un
 * BL restocke (mouvement `ANNULATION_LIVRAISON`, sens `E`, une ENTRÉE) — une
 * entrée ne peut jamais faire passer `QtéEnStock` sous zéro, l'équivalent de
 * RG-APP-07 (M3, une SORTIE d'annulation qui pouvait échouer) n'a donc pas
 * d'équivalent ici. Confirmé en comparant à `ValiderBonLivraisonUseCase`, qui
 * ne fait lui non plus aucun pré-contrôle dédié.
 *
 * FACTORISATION avec `ValiderBonLivraisonUseCase` (T13 seulement) : la
 * recréation réutilise `ValiderBonLivraisonUseCase::executeCoeur()` — même
 * validation RG-VTE-20/21/22/25/27, mêmes mouvements `LIVRAISON`, même
 * audit `CREATION` — plutôt que de dupliquer cette logique ici.
 * `executeCoeur()` a été rendu `public` spécifiquement pour cet usage (voir
 * son docblock). RG-VTE-22 (unicité `NumBonLivraison`) ne se déclenche PAS à
 * tort sur le même numéro réutilisé (RG-VTE-30) : au moment où
 * `executeCoeur()` vérifie l'unicité, l'ancien `BonLivraison` a déjà été
 * physiquement supprimé (étape ③ ci-dessous), dans la MÊME transaction —
 * `BonLivraisonRepository::rechercherParNumero()` ne le voit donc plus. Même
 * raisonnement pour `LigneBLRepository::quantiteLivreeParProduit()`
 * (RG-VTE-20) : l'ancienne ligne n'existe plus au moment du recomptage, pas
 * de double comptage.
 *
 * `NumFacture`/`NumProforma`/`DateLivraison` : **MODIFIABLES depuis la
 * Tâche « champs modifiables » (2026-08-27, décision explicite du porteur
 * de projet)** — revient sur la décision antérieure (RG-VTE-28 lu comme
 * « toujours reportés ») : `modifier.html.twig` expose désormais ces 3
 * champs à la saisie, et `BonLivraisonController::modifier()` construit
 * `$nouvellesValeurs` avec les valeurs RÉELLEMENT soumises (plus de report
 * automatique des valeurs d'origine). `ValiderBonLivraisonUseCase::executeCoeur()`
 * les pose directement sur le `BonLivraison` recréé depuis `$nouvellesValeurs`
 * — ce use case ne les reporte plus lui-même après coup (l'ancien filet
 * défensif écraserait sinon silencieusement la modification acceptée par le
 * contrôleur).
 *
 * T14 (annulation pure) s'arrête après l'étape ③ (suppression physique) —
 * hormis le report de `RefBonLivraison` (fix I-4, voir plus bas). AUCUNE
 * autre écriture sur `Commande` : son état
 * (`ENREGISTREE`/`PARTIELLEMENT_LIVREE`, RG-VTE-32) est CALCULÉ depuis
 * l'agrégat livré/commandé, jamais stocké (docs/Lot1/03_Etats_Documents.md
 * §1.1).
 *
 * **Fix I-4** (revue finale whole-branch, sous-lot ④) — `RefBonLivraison`
 * (RG-VTE-27, champ STOCKÉ, contrairement à l'état ci-dessus) porte le
 * numéro du DERNIER BL ÉMIS. Sur T13 (modification), il est déjà mis à jour
 * par `ValiderBonLivraisonUseCase::executeCoeur()` lors de la recréation —
 * inchangé ici. Sur T14 (annulation pure), avant ce fix, il continuait à
 * pointer le numéro du BL qui vient d'être supprimé physiquement. Trois
 * options possibles : (a) reporter le numéro du BL restant le plus récent
 * de la commande s'il en reste un ; (b) le remettre à `null` s'il n'y en a
 * plus ; (c) laisser tel quel avec un commentaire (RG-VTE-27 n'est
 * qu'INFORMATIVE dans la matrice, pas ⛔). **Option (a)/(b) combinées
 * retenue** : `BonLivraisonRepository::trouverLePlusRecentPourCommande()`
 * (tri par `IDBonLivraison` DESC, l'ordre d'INSERTION réel) donne le BL
 * restant le plus récent, ou `null` — reporté directement sur
 * `Commande.RefBonLivraison`. Écarté (c) : (a)/(b) ne coûtent qu'une requête
 * indexée sur une FK déjà présente (`BonLivraison.commande`), disproportion
 * nulle face au risque (un champ stocké pointant un document supprimé,
 * potentiellement lu par un import/export externe qui ne recalculerait rien).
 *
 * Transaction MANUELLE (pas `wrapInTransaction()`), même patron et même
 * justification que M3 : `clear()` sur un refus métier ATTENDU (RG-VTE-20/
 * 21/22/25, relevé pendant la recréation T13), `close()` sur toute autre
 * exception.
 */
final class ModifierAnnulerBonLivraisonUseCase
{
    /** CLAUDE.md règle 7 : toute écriture Symfony est signée SYMFONY. */
    private const APPLICATION = 'SYMFONY';

    /**
     * Origine des mouvements d'annulation (restockage). Même raisonnement
     * que M3 (finding I-1) : une annulation déclenchée par un utilisateur
     * reste une saisie MANUELLE au sens du contrat WinDev (`MouvementStock.Origine` :
     * `MANUEL` · `AUTO` · `MIGRATION`).
     */
    private const ORIGINE_MOUVEMENT = 'MANUEL';

    /** BonLivraison.SaisiPar : VARCHAR(40) — Dictionnaire A.3, même limite que M3. */
    private const IDENTIFIANT_LEGACY_LONGUEUR_MAX = 40;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly LigneBLRepository $ligneBLRepository,
        private readonly LigneCdeRepository $ligneCdeRepository,
        private readonly BonLivraisonRepository $bonLivraisonRepository,
        private readonly ProduitRepository $produitRepository,
        private readonly ClientRepository $clientRepository,
        private readonly GestionnaireStock $gestionnaireStock,
        private readonly AuditTrail $auditTrail,
        private readonly ValiderBonLivraisonUseCase $validerBonLivraisonUseCase,
    ) {
    }

    /**
     * @param string|null $nouvelIdClient Client modifiable (demande du
     *                                     porteur de projet, 2026-08-27) —
     *                                     T13 (modification) seulement,
     *                                     ignoré sur T14 (annulation pure,
     *                                     `$nouvellesValeurs` null). `null`
     *                                     ou identique au client actuel =
     *                                     aucun changement.
     *
     * @throws LigneRequiseException               RG-VTE-25 (T13 seulement,
     *                                               propagée par la
     *                                               recréation)
     * @throws QuantiteLivreeExcedentaireException  RG-VTE-20 (T13 seulement)
     * @throws NumeroBonLivraisonExistantException  RG-VTE-22 (T13 seulement)
     * @throws ProduitMagasinIncompatibleException  Défense en profondeur
     *                                               (T13 seulement)
     * @throws StockInsuffisantException            RG-VTE-21 (T13 seulement)
     * @throws ClientObligatoireException           `$nouvelIdClient` fourni
     *                                               mais introuvable (T13
     *                                               seulement)
     */
    public function execute(
        BonLivraison $bonLivraison,
        ?ValiderBonLivraisonCommande $nouvellesValeurs,
        string $utilisateur,
        ?string $nouvelIdClient = null,
    ): ModifierAnnulerBonLivraisonResultat {
        $connexion = $this->entityManager->getConnection();
        $connexion->beginTransaction();

        try {
            // Fix I-2 (revue finale whole-branch, sous-lot ④) : le contrôleur
            // résout le BonLivraison AVANT l'ouverture de cette transaction,
            // sans verrou — deux modifications concurrentes du MÊME BL
            // pourraient sinon produire un double restockage (le verrou de
            // `GestionnaireStock` sérialise les mouvements de STOCK, il ne
            // déduplique pas deux snapshots/suppressions du MÊME document).
            // Relecture sous verrou pessimiste, DANS la transaction, dès
            // l'entrée : même patron que `StockRepository::trouverOuCreerEtVerrouillerPourProduit()`
            // (`setLockMode(LockMode::PESSIMISTIC_WRITE)`), ici via
            // `EntityManager::find()` — quand l'entité est déjà en
            // identity map (cas du contrôleur), Doctrine ré-émet un VRAI
            // `SELECT … FOR UPDATE` et RAFRAÎCHIT l'entité depuis la base
            // (`UnitOfWork::find()` → `EntityPersister::refresh()` en
            // présence d'un lock mode), ce n'est pas un simple retour de
            // cache.
            $bonLivraisonVerrouille = $this->entityManager->find(
                BonLivraison::class,
                $bonLivraison->getIdBonLivraison(),
                LockMode::PESSIMISTIC_WRITE,
            );

            if (!$bonLivraisonVerrouille instanceof BonLivraison) {
                // Anomalie : le BL a disparu entre la résolution du
                // contrôleur et l'ouverture de cette transaction (déjà
                // supprimé par une autre requête concurrente ayant gagné la
                // course). Pas un refus métier attendu : \Throwable,
                // close() plus bas.
                throw new \LogicException(sprintf(
                    'Le bon de livraison %s a disparu avant l\'acquisition du verrou : modification/annulation concurrente.',
                    $bonLivraison->getIdBonLivraison() ?? '?',
                ));
            }

            $bonLivraison = $bonLivraisonVerrouille;

            $lignes = $this->ligneBLRepository->trouverParBonLivraison($bonLivraison);

            $identifiantLegacy = IdentifiantLegacyTronque::pour(
                $utilisateur,
                self::IDENTIFIANT_LEGACY_LONGUEUR_MAX,
            );

            // NumDocumentSource/IdDocumentSource DOIVENT être capturés AVANT
            // la suppression physique (étape ③) : CLAUDE.md, « les
            // mouvements conservent NumDocumentSource, l'histoire survit à
            // la suppression du document ».
            $idBonLivraisonOrigine = $bonLivraison->getIdBonLivraison();
            $numDocumentSourceOrigine = $bonLivraison->getNumBonLivraison();

            // Même raison que M3 (I-2) : le client doit être figé AVANT la
            // suppression physique — après quoi le mouvement
            // ANNULATION_LIVRAISON devient la SEULE trace exploitable côté
            // stock pour retrouver le client d'origine.
            $commandeOrigine = $bonLivraison->getCommande();

            // Protection TOCTOU supplémentaire (spec 2026-08-27 §4a) :
            // relecture sous verrou pessimiste, DANS la transaction, AVANT
            // de décider si la Commande doit être supprimée/resynchronisée
            // en cascade — évite de supprimer une Commande qui vient d'être
            // régularisée en concurrence par un autre utilisateur (même
            // famille de risque que le fix I-2 sur le verrou de
            // BonLivraison ci-dessus).
            if (null !== $commandeOrigine) {
                $commandeVerrouillee = $this->entityManager->find(
                    Commande::class,
                    $commandeOrigine->getIdCommande(),
                    LockMode::PESSIMISTIC_WRITE,
                );

                if ($commandeVerrouillee instanceof Commande) {
                    $commandeOrigine = $commandeVerrouillee;
                }
            }

            $clientOrigine = $commandeOrigine?->getClient();
            $idClientOrigine = $clientOrigine?->getIdClient();
            $nomClientOrigine = $clientOrigine?->getNom();

            // Étape ① — snapshot complet (en-tête + toutes les lignes) →
            // AuditLog, AVANT toute suppression : ce sont les seules valeurs
            // encore lisibles une fois le BL physiquement supprimé.
            $this->journaliserSuppression($bonLivraison, $lignes, $utilisateur, null !== $nouvellesValeurs);

            // Étape ② — un ANNULATION_LIVRAISON (sens E, restockage) par
            // ligne existante.
            $demandesAnnulation = [];
            foreach ($lignes as $ligne) {
                $demandesAnnulation[] = new DemandeMouvement(
                    produit: $this->produitDeLaLigne($ligne),
                    sens: 'E',
                    quantite: (string) $ligne->getQuantite(),
                    typeMouvement: 'ANNULATION_LIVRAISON',
                    origine: self::ORIGINE_MOUVEMENT,
                    application: self::APPLICATION,
                    typeDocumentSource: 'BON_LIVRAISON',
                    idDocumentSource: $idBonLivraisonOrigine,
                    idLigneDocumentSource: $ligne->getIdLigneBonLivraison(),
                    numDocumentSource: $numDocumentSourceOrigine,
                    typeTiers: null !== $clientOrigine ? 'CLIENT' : null,
                    idTiers: $idClientOrigine,
                    nomTiers: $nomClientOrigine,
                    saisiPar: $identifiantLegacy,
                );
            }
            $this->gestionnaireStock->enregistrerMouvements($demandesAnnulation);

            // Étape ③ — suppression physique : LIGNES d'abord, EN-TÊTE
            // ensuite. `LigneBL.IDBonLivraison` est en `ON DELETE CASCADE`
            // en base (contrairement à `LigneEntreStock.IDEntréeStock`,
            // `NO ACTION`) — mais on ne compte JAMAIS sur ce CASCADE : la
            // suppression explicite, ligne par ligne, garantit le même ordre
            // applicatif et la même traçabilité que M3, quelle que soit la
            // contrainte FK sous-jacente (voir LigneBLRepository::trouverParBonLivraison()).
            foreach ($lignes as $ligne) {
                $this->entityManager->remove($ligne);
            }
            $this->entityManager->flush();

            $this->entityManager->remove($bonLivraison);
            $this->entityManager->flush();

            // Étapes ④/⑤ — T13 seulement : recréation via
            // ValiderBonLivraisonUseCase::executeCoeur() (voir le docblock
            // de la classe pour la justification de cette factorisation).
            // T14 (annulation pure) s'arrête ici : aucune écriture
            // supplémentaire sur Commande, son état est calculé (RG-VTE-32).
            $nouveauBonLivraison = null;
            if (null !== $nouvellesValeurs && null !== $commandeOrigine) {
                // Client modifiable (demande du porteur de projet,
                // 2026-08-27) : le mécanisme annulation/recréation réémet de
                // toute façon un mouvement ANNULATION_LIVRAISON (client
                // d'ORIGINE, déjà capturé ci-dessus dans $idClientOrigine)
                // puis un mouvement LIVRAISON — changer le client de
                // $commandeOrigine ICI, AVANT executeCoeur(), fait porter ce
                // NOUVEAU mouvement le nouveau client, sans jamais toucher au
                // mouvement d'annulation déjà émis à l'étape ②. Applicable
                // aux 3 Cas (ALC/SBC/VD) — décision explicite du porteur de
                // projet malgré la restriction similaire sur la modification
                // de BC (`ModifierCommandeUseCase`, bloquée dès qu'un BL
                // existe) : ce cas-ci diffère car un NOUVEAU mouvement de
                // stock est de toute façon réémis, contrairement à un BC
                // seul qui ne mouvemente jamais le stock (CLAUDE.md).
                if (null !== $nouvelIdClient && $nouvelIdClient !== $idClientOrigine) {
                    $this->changerClientCommande($commandeOrigine, $nouvelIdClient, $utilisateur);
                }

                // Fix Critical (round de correction 1, revue Task 3) : la
                // resynchronisation des LigneCde du BC auto-généré DOIT
                // précéder l'appel à `executeCoeur()`, pas le suivre — voir
                // le docblock de `resynchroniserLigneCdeDepuisNouvellesLignes()`
                // pour l'explication complète du bug (RG-VTE-20 comparait la
                // nouvelle quantité totale à d'ANCIENNES LigneCde pas encore
                // resynchronisées, rejetant à tort toute augmentation de
                // quantité).
                if ($commandeOrigine->estAutoGenereeModifiable()) {
                    $lignesUtiles = array_values(array_filter(
                        $nouvellesValeurs->lignes,
                        static fn (LigneBonLivraisonCommande $ligne): bool => (int) $ligne->quantite > 0,
                    ));

                    $this->resynchroniserLigneCdeDepuisNouvellesLignes($commandeOrigine, $lignesUtiles, $utilisateur);
                }

                // NumFacture/NumProforma/DateLivraison MODIFIABLES (demande
                // du porteur de projet, 2026-08-27, revient sur le choix
                // précédent de toujours les reporter tels quels) :
                // `executeCoeur()` les pose déjà sur `$nouveauBonLivraison`
                // directement depuis `$nouvellesValeurs` (voir
                // `ValiderBonLivraisonUseCase::executeCoeur()`) — plus aucun
                // report défensif ici, il écraserait silencieusement la
                // modification que le contrôleur vient d'accepter.
                $resultat = $this->validerBonLivraisonUseCase->executeCoeur($commandeOrigine, $nouvellesValeurs, $utilisateur);
                $nouveauBonLivraison = $resultat->bonLivraison;
            } elseif (null !== $commandeOrigine) {
                if ($commandeOrigine->estAutoGenereeModifiable()) {
                    // Cascade Commande (spec 2026-08-27-ecran-resume-bl-design.md
                    // §4a) : annulation Cas 2 SBC non régularisé/Cas 3 VD —
                    // le BC auto-généré n'a plus de raison d'être sans le BL
                    // qui l'a fait naître (risque de « commande fantôme »,
                    // handoff 2026-08-24 §6.1) : suppression en cascade,
                    // même transaction.
                    $this->supprimerCommandeAutoGenereeEnCascade($commandeOrigine, $utilisateur);
                } else {
                    // Fix I-4 (revue finale whole-branch, sous-lot ④) —
                    // RG-VTE-27 : `RefBonLivraison` porte le numéro du
                    // DERNIER BL ÉMIS. S'applique au Cas 1 (ALC) ET au SBC
                    // déjà régularisé (identité métier propre, traité comme
                    // le Cas 1 — décision spec §1) : reporter le numéro du
                    // BL restant le plus RÉCEMMENT créé pour cette commande
                    // s'il en reste un, sinon `null`.
                    $bonLivraisonRestant = $this->bonLivraisonRepository->trouverLePlusRecentPourCommande($commandeOrigine);
                    $commandeOrigine->setRefBonLivraison($bonLivraisonRestant?->getNumBonLivraison());
                    $this->entityManager->flush();
                }
            }

            $connexion->commit();

            return new ModifierAnnulerBonLivraisonResultat($nouveauBonLivraison);
        } catch (
            LigneRequiseException|
            QuantiteLivreeExcedentaireException|
            NumeroBonLivraisonExistantException|
            ProduitMagasinIncompatibleException|
            StockInsuffisantException|
            ClientObligatoireException $exception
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
     * `LigneBL.produit` est une FK réelle `nullable: false` : une ligne
     * persistée en base a TOUJOURS un produit. Même style défensif que
     * `ModifierAnnulerEntreeStockUseCase::produitDeLaLigne()`.
     */
    private function produitDeLaLigne(LigneBL $ligne): Produit
    {
        $produit = $ligne->getProduit();

        if (!$produit instanceof Produit) {
            throw new \LogicException(sprintf(
                'La ligne %s n\'a pas de produit associé : anomalie de données.',
                $ligne->getIdLigneBonLivraison() ?? '?',
            ));
        }

        return $produit;
    }

    /**
     * @param list<LigneBL> $lignes
     */
    private function journaliserSuppression(BonLivraison $bonLivraison, array $lignes, string $utilisateur, bool $avecRecreation): void
    {
        $anciennesValeurs = [
            'idCommande' => $bonLivraison->getCommande()?->getIdCommande(),
            'idClient' => $bonLivraison->getIdClient(),
            'numBonLivraison' => $bonLivraison->getNumBonLivraison(),
            'numFacture' => $bonLivraison->getNumFacture(),
            'idMagasin' => $bonLivraison->getIdMagasin(),
            'commun' => $bonLivraison->isCommun(),
            'lignes' => array_map(
                static fn (LigneBL $ligne): array => [
                    'idProduit' => $ligne->getProduit()?->getIdProduit(),
                    'reference' => $ligne->getReference(),
                    'libProd' => $ligne->getLibProd(),
                    'quantite' => $ligne->getQuantite(),
                ],
                $lignes,
            ),
        ];

        // Motif : « Modification BL validé — recréation » (T13,
        // docs/Lot1/03_Etats_Documents.md §2.2, T13) pour rester exactement
        // au libellé de la doc de référence ; « Annulation BL validé » (T14)
        // formulé par symétrie, la doc ne fixant pas de libellé mot pour mot
        // pour ce cas (contrairement à T13) — CLAUDE.md règle 8 ne s'applique
        // qu'aux MESSAGES D'ERREUR de la matrice des règles, pas au motif
        // libre de l'audit.
        $motif = $avecRecreation ? 'Modification BL validé — recréation' : 'Annulation BL validé';

        $entree = $this->auditTrail->construire(
            action: Action::SUPPRESSION,
            utilisateur: $utilisateur,
            application: self::APPLICATION,
            entite: 'BonLivraison',
            idEntite: $bonLivraison->getIdBonLivraison(),
            numDocument: $bonLivraison->getNumBonLivraison(),
            idMagasin: $bonLivraison->getIdMagasin(),
            motif: $motif,
            anciennesValeurs: $anciennesValeurs,
        );

        $this->entityManager->persist($entree);
        $this->entityManager->flush();
    }

    /**
     * Cascade Commande — modification (T13, spec
     * 2026-08-27-ecran-resume-bl-design.md §4a). Resync complet : les
     * anciennes `LigneCde` sont supprimées et recréées à l'identique des
     * NOUVELLES valeurs saisies — même transformation qu'à la création
     * initiale par `ValiderLivraisonSansBonCommandeUseCase`/
     * `ValiderVenteDirecteUseCase` (produit/quantité recopiés, aucun
     * contrôle de dépassement : le BC suit désormais le BL).
     *
     * **Fix Critical (round de correction 1, revue Task 3)** : cette méthode
     * est appelée AVANT `ValiderBonLivraisonUseCase::executeCoeur()`, pas
     * après — et reconstruit les nouvelles `LigneCde` directement depuis
     * `$nouvellesValeurs->lignes` (le DTO de saisie), PAS depuis les
     * `LigneBL` du nouveau `BonLivraison` (qui n'existe pas encore à ce
     * stade). La version initiale de ce fichier appelait `executeCoeur()`
     * D'ABORD, puis resynchronisait ensuite à partir du `BonLivraison`
     * fraîchement créé : mais `executeCoeur()` lève RG-VTE-20
     * (`QuantiteLivreeExcedentaireException`) en comparant la quantité
     * demandée à `LigneCdeRepository::quantiteCommandeeParProduit()`, qui
     * lisait alors encore les ANCIENNES `LigneCde` (pas encore
     * resynchronisées, la resync arrivant après). Résultat : toute
     * AUGMENTATION de quantité sur un BL Cas 2/3 (ex. livrer 8 au lieu de 5
     * déjà commandés) était refusée à tort, alors que le docblock de cette
     * méthode annonçait explicitement « aucun contrôle de dépassement : le
     * BC suit désormais le BL ». En resynchronisant AVANT `executeCoeur()`,
     * `quantiteCommandeeParProduit()` lit déjà les nouvelles `LigneCde` au
     * moment du contrôle RG-VTE-20, qui devient donc un no-op pour ce cas
     * (nouvelle quantité commandée == nouvelle quantité livrée par
     * construction) — conforme à l'intention documentée.
     *
     * @param list<LigneBonLivraisonCommande> $lignesUtiles Déjà filtrées
     *                                                       (RG-VTE-25,
     *                                                       quantité > 0),
     *                                                       même filtre que
     *                                                       `executeCoeur()`
     */
    /**
     * Changement de client (demande du porteur de projet, 2026-08-27) —
     * modifie `Commande.client` (jamais `BonLivraison.idClient` directement,
     * reporté par `ValiderBonLivraisonUseCase::executeCoeur()` à la
     * recréation, comme pour tout nouveau BL) et journalise un audit
     * `MODIFICATION` dédié sur la Commande — même patron que
     * `ModifierCommandeUseCase::journaliserModification()`.
     */
    private function changerClientCommande(Commande $commande, string $nouvelIdClient, string $utilisateur): void
    {
        $nouveauClient = $this->clientRepository->find($nouvelIdClient);

        if (!$nouveauClient instanceof Client) {
            throw ClientObligatoireException::pourCommande();
        }

        $ancienClient = $commande->getClient();

        $commande->setClient($nouveauClient);
        $this->entityManager->flush();

        $entree = $this->auditTrail->construire(
            action: Action::MODIFICATION,
            utilisateur: $utilisateur,
            application: self::APPLICATION,
            entite: 'Commande',
            idEntite: $commande->getIdCommande(),
            numDocument: $commande->getNumeroBonCommande(),
            idMagasin: $commande->getIdMagasin(),
            motif: 'Changement de client depuis la modification du bon de livraison',
            anciennesValeurs: [
                'idClient' => $ancienClient?->getIdClient(),
                'nomClient' => $ancienClient?->getNom(),
            ],
            nouvellesValeurs: [
                'idClient' => $nouveauClient->getIdClient(),
                'nomClient' => $nouveauClient->getNom(),
            ],
        );

        $this->entityManager->persist($entree);
        $this->entityManager->flush();
    }

    private function resynchroniserLigneCdeDepuisNouvellesLignes(Commande $commande, array $lignesUtiles, string $utilisateur): void
    {
        $anciennesLignes = $this->ligneCdeRepository->trouverParCommande($commande);
        foreach ($anciennesLignes as $ancienneLigne) {
            $this->entityManager->remove($ancienneLigne);
        }
        $this->entityManager->flush();

        $nouvellesLignesCde = [];
        foreach ($lignesUtiles as $ligne) {
            $produit = $this->resoudreProduitPourResync($ligne->idProduit);

            $ligneCde = new LigneCde();
            $ligneCde->setCommande($commande);
            $ligneCde->setProduit($produit);
            // Champs figés au moment de la saisie, même patron que
            // `ValiderBonLivraisonUseCase::executeCoeur()` pour `LigneBL` :
            // PAS une FK vivante, une copie de l'état du produit à cet
            // instant.
            $ligneCde->setReference($produit->getReference());
            $ligneCde->setLibProd($produit->getLibelle());
            $ligneCde->setQuantite((int) $ligne->quantite);

            $this->entityManager->persist($ligneCde);
            $nouvellesLignesCde[] = $ligneCde;
        }
        $this->entityManager->flush();

        // Audit posé APRÈS le flush ci-dessus : reflète les valeurs
        // RÉELLEMENT persistées (produit résolu, référence/libellé figés),
        // pas les valeurs brutes du DTO — même exigence que pour tout autre
        // audit `CREATION`/`MODIFICATION` de cette classe.
        $this->journaliserResyncLigneCde($commande, $nouvellesLignesCde, $utilisateur);
    }

    /**
     * Même patron que `ValiderBonLivraisonUseCase::resoudreProduit()`
     * (défense en profondeur : identifiant de produit inconnu refusé plutôt
     * que de traverser silencieusement). Dupliqué ici plutôt que réutilisé
     * car `resoudreProduit()` y est `private` — pas de factorisation
     * possible sans élargir sa visibilité, hors périmètre de ce fix.
     */
    private function resoudreProduitPourResync(string $idProduit): Produit
    {
        $produit = $this->produitRepository->find($idProduit);

        if (!$produit instanceof Produit) {
            throw ProduitMagasinIncompatibleException::produitIntrouvable();
        }

        return $produit;
    }

    /**
     * Cascade Commande — annulation (T14, spec
     * 2026-08-27-ecran-resume-bl-design.md §4a). Supprime la Commande
     * auto-générée et ses `LigneCde` dans la MÊME transaction que la
     * suppression du BL — snapshot `AuditLog` AVANT suppression (même
     * patron que `journaliserSuppression()` pour le BL).
     */
    private function supprimerCommandeAutoGenereeEnCascade(Commande $commande, string $utilisateur): void
    {
        $lignesCde = $this->ligneCdeRepository->trouverParCommande($commande);

        $this->journaliserSuppressionCommande($commande, $lignesCde, $utilisateur);

        foreach ($lignesCde as $ligneCde) {
            $this->entityManager->remove($ligneCde);
        }
        $this->entityManager->flush();

        $this->entityManager->remove($commande);
        $this->entityManager->flush();
    }

    /**
     * @param list<LigneCde> $lignes
     */
    private function journaliserSuppressionCommande(Commande $commande, array $lignes, string $utilisateur): void
    {
        $entree = $this->auditTrail->construire(
            action: Action::SUPPRESSION,
            utilisateur: $utilisateur,
            application: self::APPLICATION,
            entite: 'Commande',
            idEntite: $commande->getIdCommande(),
            numDocument: $commande->getNumeroBonCommande(),
            idMagasin: $commande->getIdMagasin(),
            motif: 'Annulation BC auto-généré (Cas 2/3 non régularisé)',
            anciennesValeurs: [
                'idClient' => $commande->getClient()?->getIdClient(),
                'type' => $commande->getType(),
                'numeroBonCommande' => $commande->getNumeroBonCommande(),
                'lignes' => array_map(
                    static fn (LigneCde $ligne): array => [
                        'idProduit' => $ligne->getProduit()?->getIdProduit(),
                        'reference' => $ligne->getReference(),
                        'libProd' => $ligne->getLibProd(),
                        'quantite' => $ligne->getQuantite(),
                    ],
                    $lignes,
                ),
            ],
        );

        $this->entityManager->persist($entree);
        $this->entityManager->flush();
    }

    /**
     * @param list<LigneCde> $lignesCde
     */
    private function journaliserResyncLigneCde(Commande $commande, array $lignesCde, string $utilisateur): void
    {
        $entree = $this->auditTrail->construire(
            action: Action::MODIFICATION,
            utilisateur: $utilisateur,
            application: self::APPLICATION,
            entite: 'Commande',
            idEntite: $commande->getIdCommande(),
            numDocument: $commande->getNumeroBonCommande(),
            idMagasin: $commande->getIdMagasin(),
            motif: 'Resynchronisation LigneCde après modification du BL (Cas 2/3 non régularisé)',
            nouvellesValeurs: [
                'lignes' => array_map(
                    static fn (LigneCde $ligne): array => [
                        'idProduit' => $ligne->getProduit()?->getIdProduit(),
                        'reference' => $ligne->getReference(),
                        'libProd' => $ligne->getLibProd(),
                        'quantite' => $ligne->getQuantite(),
                    ],
                    $lignesCde,
                ),
            ],
        );

        $this->entityManager->persist($entree);
        $this->entityManager->flush();
    }
}
