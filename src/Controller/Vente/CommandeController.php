<?php

declare(strict_types=1);

namespace App\Controller\Vente;

use App\Application\Command\CreerCommandeCommande;
use App\Application\Command\LigneCommandeCommande;
use App\Application\Command\ModifierCommandeCommande;
use App\Application\UseCase\CreerCommandeUseCase;
use App\Application\UseCase\ModifierCommandeUseCase;
use App\Application\UseCase\SupprimerCommandeUseCase;
use App\Domain\Entity\Commande;
use App\Domain\Entity\LigneCde;
use App\Domain\Entity\Produit;
use App\Domain\Entity\User;
use App\Domain\Exception\ClientObligatoireException;
use App\Domain\Exception\CommandeADesLivraisonsException;
use App\Domain\Exception\CommandeDejaLivreeException;
use App\Domain\Exception\LigneRequiseException;
use App\Domain\Exception\NumeroBonCommandeDoublonException;
use App\Domain\Exception\ProduitMagasinIncompatibleException;
use App\Domain\Exception\QuantiteInvalideException;
use App\Domain\Service\EtatCommandeCalculateur;
use App\Domain\Service\PerimetreMagasinResolver;
use App\Infrastructure\Repository\ClientRepository;
use App\Infrastructure\Repository\CommandeRepository;
use App\Infrastructure\Repository\LigneCdeRepository;
use App\Infrastructure\Repository\ProduitRepository;
use App\Infrastructure\Repository\StockRepository;
use App\Infrastructure\Security\Permission;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * UC-M4-01, étapes 1-3 — création d'un bon de commande (Cas 1, `ALC`).
 * Porte aussi `listerLivrables()` (étape 4, T10 — Tâche 3) : listing des
 * commandes non soldées, lecture seule, ajouté ici plutôt que dans un
 * contrôleur séparé pour rester à côté de `Commande` (même entité), à la
 * différence de la préparation/validation du BL elle-même
 * (`BonLivraisonController`, nouvelle entité).
 * Aucune logique métier ici (CLAUDE.md règle 3) : extraction des champs de
 * la requête, contrôle d'accès et rendu sont tout ce que ce contrôleur fait.
 * Les règles RG-VTE (client/lignes obligatoires, quantité, cohérence
 * produit/magasin, audit) sont toutes portées par `CreerCommandeUseCase`.
 *
 * `IsGranted` (attribut) n'est PAS utilisé : même raison que
 * `EntreeStockController`/`ProduitController` (enum backed passé à
 * l'attribut provoque un `TypeError`) — `denyAccessUnlessGranted()` avec
 * l'INSTANCE de l'enum est l'usage réel attendu.
 *
 * **Décision #1bis (revue post-Tâche 1)** : AUCUN sélecteur de magasin sur
 * ce formulaire — contraire à `EntreeStockController::formulaire()` (M3).
 * C'est le SÉLECTEUR DE PRODUITS qui affiche/masque dynamiquement, côté
 * client (JS), les produits hors du périmètre de l'utilisateur selon l'état
 * de la case `commun` — le serveur envoie la liste COMPLÈTE des produits
 * (avec le magasin de chacun en attribut `data-magasin`), sans rechargement
 * (fix Minor m-4, revue finale sous-lot ① : l'ancien mécanisme de
 * rechargement GET détruisait la saisie déjà en cours au changement de la
 * case). L'enforcement réel reste entièrement côté serveur (cloisonnement
 * ci-dessous + RG-VTE-04 dans le use case) : ce filtrage client n'est qu'un
 * confort d'affichage, jamais un contrôle de sécurité.
 *
 * **Cloisonnement, décision #4 (documentée dans le rapport de Tâche 2,
 * corrigée en revue finale sous-lot ① — finding Important I-1)** : défense
 * en profondeur posée ICI, avant tout appel au use case — même patron EXACT
 * que le fix Critical de `EntreeStockController::formulaire()` (M3 Tâche
 * 4) : un produit soumis (via une requête forgée) hors du périmètre
 * magasin de l'utilisateur non-admin est refusé
 * (`createAccessDeniedException()`, 403) AVANT toute écriture — UNIQUEMENT
 * quand `commun` N'EST PAS coché. Quand `commun` EST coché, ce contrôle est
 * LEVÉ : RG-VTE-04 (portée par le use case) autorise déjà explicitement le
 * mélange de produits de plusieurs magasins dans ce cas, et le message
 * d'erreur RG-VTE-04 invite l'utilisateur à cocher cette case — un
 * non-administrateur DOIT donc pouvoir créer un document `commun` avec des
 * produits des deux magasins (décision actée avec le porteur de projet).
 * La cohérence produit↔document (RG-VTE-04) reste entièrement portée par le
 * use case, c'est une couche de sécurité SÉPARÉE. Choisi plutôt qu'un
 * service d'autorisation injecté dans le use case pour rester cohérent avec
 * TOUS les use cases existants du projet (aucun n'injecte
 * `PerimetreMagasinResolver`) — voir le docblock de
 * `CreerCommandeUseCase` pour le détail complet de cette décision.
 */
final class CommandeController extends AbstractController
{
    /**
     * Nombre de lignes vierges affichées par défaut — même décision #4 (M3)
     * reconduite ici : formulaire simple à nombre fixe de lignes, pas de
     * mécanisme JS d'ajout dynamique.
     */
    private const NOMBRE_LIGNES_FORMULAIRE = 10;

    #[Route('/commandes/nouveau', name: 'commande_nouveau', methods: ['GET', 'POST'])]
    public function nouveau(
        Request $request,
        ValidatorInterface $validator,
        CreerCommandeUseCase $useCase,
        ClientRepository $clientRepository,
        ProduitRepository $produitRepository,
        StockRepository $stockRepository,
        PerimetreMagasinResolver $perimetreMagasinResolver,
    ): Response {
        $this->denyAccessUnlessGranted(Permission::CREER_COMMANDE);

        /** @var User $utilisateur */
        $utilisateur = $this->getUser();
        $perimetre = $perimetreMagasinResolver->pour($utilisateur);

        $erreurs = [];
        $commande = null;
        // RG-VTE-10 (L2/N2, revue finale) : booléen dédié, PAS une
        // comparaison de chaîne sur le contenu de `erreurs` — même patron
        // que `RegularisationController::regulariser()`/`alerteDoublon`.
        $alerteDoublon = false;

        // I-2 (revue finale sous-lot ①) : source UNIQUE de l'état de la case
        // `commun` pour ce rendu — POST sur soumission, query string sinon —
        // calculée ICI par le contrôleur et transmise explicitement à la vue
        // (pas laissée à `app.request` côté template, qui ne lit que la
        // query string et perd donc l'état sur un POST refusé).
        $communSelectionne = $request->isMethod('POST')
            ? '1' === (string) $request->request->get('commun', '')
            : '1' === (string) $request->query->get('commun', '');

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('submit', (string) $request->request->get('_csrf_token'))) {
                throw $this->createAccessDeniedException('Jeton CSRF invalide.');
            }

            $lignes = $this->extraireLignes($request);
            // Même valeur EXACTE que `$communSelectionne` sur ce POST (I-1) :
            // pas une seconde lecture divergente de la requête.
            $commun = $communSelectionne;

            // Cloisonnement (défense en profondeur, décision #4, corrigée en
            // revue finale — finding Important I-1) : chaque produit soumis
            // doit appartenir au périmètre de l'utilisateur non-admin —
            // UNIQUEMENT quand `commun` N'EST PAS coché. RG-VTE-04 (use
            // case) autorise explicitement le mélange de magasins quand
            // `commun` est coché, et son message d'erreur invite justement
            // l'utilisateur à cocher cette case : un non-administrateur DOIT
            // pouvoir créer un document `commun` avec des produits des deux
            // magasins (décision actée avec le porteur de projet). Contrôle
            // posé AVANT tout appel au use case, sur les VRAIS produits
            // chargés en base (pas sur ce que le sélecteur affichait), pour
            // parer une requête forgée en dehors du périmètre affiché.
            if (!$perimetre->estAdministrateur && !$commun) {
                $produitsParId = [];
                foreach ($produitRepository->trouverParIdentifiants(array_map(
                    static fn (LigneCommandeCommande $ligne): string => $ligne->idProduit,
                    $lignes,
                )) as $produitCharge) {
                    $produitsParId[(string) $produitCharge->getIdProduit()] = $produitCharge;
                }

                foreach ($lignes as $ligne) {
                    $produit = $produitsParId[$ligne->idProduit] ?? null;

                    if ($produit instanceof Produit
                        && null !== $produit->getMagasin()
                        && !$perimetre->peutVoirMagasin((string) $produit->getMagasin()->getIdMagasin())
                    ) {
                        throw $this->createAccessDeniedException('Produit hors périmètre.');
                    }
                }
            }

            $commande = new CreerCommandeCommande(
                idClient: $this->valeurOuNull($request, 'id_client'),
                idMagasin: null,
                commun: $commun,
                dateCommande: $this->dateOuNull($request, 'date_commande'),
                numeroBonCommande: $this->valeurOuNull($request, 'numero_bon_commande'),
                lignes: $lignes,
                confirmerMalgreDoublon: '1' === (string) $request->request->get('confirmer_malgre_doublon', ''),
            );

            // `dateCommande` porte `Assert\NotBlank` (revue du finding
            // Important de Tâche 2, round de fix) : le validateur Symfony la
            // vérifie ICI, avant tout appel au use case — même patron que
            // `EntreeStockController::formulaire()`. `numeroBonCommande` n'en
            // porte plus depuis la révision docs/superpowers/specs/2026-08-22-confirmation-bl-et-modification-bc-design.md
            // §4 (facultatif, auto-généré si vide).
            // RG-VTE-01 (lignes vides) reste, elle, levée par le use case :
            // pas de contrainte `Assert` dédiée sur le DTO (même décision
            // que `SaisirEntreeStockCommande`), le message exact vient donc
            // toujours de `LigneRequiseException::pourCommande()`.
            $erreurs = $this->extraireMessages($validator->validate($commande));

            if ([] === $erreurs) {
                try {
                    $resultat = $useCase->execute($commande, $utilisateur->getUserIdentifier());

                    return $this->redirectToRoute('commande_confirmation', ['id' => $resultat->commande->getIdCommande()]);
                } catch (NumeroBonCommandeDoublonException $exception) {
                    // RG-VTE-10 : alerte non bloquante, PAS une erreur de
                    // validation bloquante — le message reste affiché dans le
                    // bloc d'erreurs normal, mais `$alerteDoublon` (booléen
                    // dédié) est ce qui conditionne la case de confirmation,
                    // pas une comparaison de chaîne sur `$erreurs`.
                    $erreurs = [$exception->getMessage()];
                    $alerteDoublon = true;
                } catch (
                    ClientObligatoireException|
                    LigneRequiseException|
                    QuantiteInvalideException|
                    ProduitMagasinIncompatibleException $exception
                ) {
                    $erreurs = [$exception->getMessage()];
                }
            }
        }

        // N2 (revue finale) : même normalisation que `modifier()` — sur un
        // POST refusé, `$commande` (le DTO soumis) porte la saisie de
        // l'utilisateur pour les lignes ; sans cette normalisation,
        // `lignesExistantes` restait figé à `[]` et l'utilisateur perdait
        // tout son tableau de lignes au réaffichage (RG-VTE-10 ou toute
        // autre erreur métier de ce bloc).
        $lignesExistantes = null !== $commande
            ? array_map(
                static fn (LigneCommandeCommande $ligne): array => [
                    'idProduit' => $ligne->idProduit,
                    'quantite' => (int) $ligne->quantite,
                ],
                $commande->lignes,
            )
            : [];

        $produitsInitiauxParId = [];
        $stocksInitiauxParId = [];

        if ([] !== $lignesExistantes) {
            $produitsInitiaux = $produitRepository->trouverParIdentifiants(array_column($lignesExistantes, 'idProduit'));

            foreach ($produitsInitiaux as $produitInitial) {
                $produitsInitiauxParId[(string) $produitInitial->getIdProduit()] = $produitInitial;
            }

            $stocksInitiauxParId = $stockRepository->trouverQuantitesParProduits($produitsInitiaux);
        }

        // N2 (revue finale) : sur un POST refusé, le champ texte visible du
        // client (`nomClientInitial`) restait vide alors que le champ caché
        // portait bien l'id soumis — l'utilisateur voyait son client
        // « disparaître » du champ de recherche. On retrouve le nom depuis
        // le DTO soumis (`$commande->idClient`), pas depuis
        // `commandeExistante` qui est toujours `null` ici (mode création).
        $nomClientInitial = null;

        if (null !== $commande && null !== $commande->idClient) {
            $clientInitial = $clientRepository->find($commande->idClient);
            $nomClientInitial = $clientInitial?->getNom();
        }

        return $this->render('vente/commandes/formulaire.html.twig', [
            'commande' => $commande,
            'commandeExistante' => null,
            'lignesExistantes' => $lignesExistantes,
            'produitsInitiauxParId' => $produitsInitiauxParId,
            'stocksInitiauxParId' => $stocksInitiauxParId,
            'nomClientInitial' => $nomClientInitial,
            'erreurs' => $erreurs,
            'alerteDoublon' => $alerteDoublon,            'nombreLignes' => max(self::NOMBRE_LIGNES_FORMULAIRE, count($lignesExistantes)),
        ]);
    }

    /**
     * Écran de confirmation après enregistrement d'un BC — docs/superpowers/specs/2026-08-22-confirmation-bl-et-modification-bc-design.md,
     * §2. Propose d'enchaîner directement sur `bon_livraison_preparer`
     * (déjà préempli), de revenir au formulaire vide, ou de modifier le BC
     * qui vient d'être enregistré. Écran de lecture seule, aucune écriture.
     */
    #[Route('/commandes/{id}/confirmation', name: 'commande_confirmation', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function confirmation(
        string $id,
        CommandeRepository $commandeRepository,
        LigneCdeRepository $ligneCdeRepository,
        EtatCommandeCalculateur $etatCommandeCalculateur,
        PerimetreMagasinResolver $perimetreMagasinResolver,
        StockRepository $stockRepository,
    ): Response {
        $this->denyAccessUnlessGranted(Permission::CREER_COMMANDE);

        $commande = $commandeRepository->find($id);

        if (!$commande instanceof Commande) {
            throw $this->createNotFoundException('Commande introuvable.');
        }

        /** @var User $utilisateur */
        $utilisateur = $this->getUser();
        $perimetre = $perimetreMagasinResolver->pour($utilisateur);

        if (!$commandeRepository->estVisiblePar($commande, $perimetre)) {
            throw $this->createNotFoundException('Commande introuvable.');
        }

        // I-2 (revue finale sous-lot ①) : l'écran de confirmation n'a de
        // sens que pour un BC du Cas 1 (`ALC`) — un BC de Cas 2/3 n'y passe
        // jamais (créé directement via un BL, jamais par ce formulaire), le
        // filtrer ici évite d'exposer par erreur un lien vers la
        // modification pour un type qui ne devrait jamais l'atteindre (même
        // patron 404 que le cloisonnement ci-dessus).
        if ('ALC' !== $commande->getType()) {
            throw $this->createNotFoundException('Commande introuvable.');
        }

        if ('ENREGISTREE' !== $etatCommandeCalculateur->etatLivraison($commande)) {
            $this->addFlash('info', 'Cette commande a déjà été livrée.');

            return $this->redirectToRoute('commande_livrables');
        }

        $lignes = $ligneCdeRepository->findBy(['commande' => $commande]);

        // Stock affiché (demande du porteur de projet, 2026-08-27) — même
        // patron que `BonLivraisonController::preparer()`/`modifier()` :
        // `StockRepository::trouverQuantitesParProduits()` sur les produits
        // des lignes de la commande.
        $produitsLignes = array_filter(array_map(
            static fn (LigneCde $ligne): ?Produit => $ligne->getProduit(),
            $lignes,
        ));
        $stocksInitiaux = $stockRepository->trouverQuantitesParProduits($produitsLignes);

        return $this->render('vente/commandes/confirmation.html.twig', [
            'commande' => $commande,
            'lignes' => $lignes,
            'stocksInitiaux' => $stocksInitiaux,
        ]);
    }

    /**
     * Modification d'un BC tant qu'aucun BL n'y est associé — docs/superpowers/specs/2026-08-22-confirmation-bl-et-modification-bc-design.md,
     * §3. Réutilise le même template que la création (`formulaire.html.twig`),
     * préempli avec les valeurs actuelles. Même patron de garde d'accès que
     * `confirmation()` (404 hors périmètre) ; le garde-fou d'ÉTAT (commande
     * déjà livrée) est en revanche levé par `ModifierCommandeUseCase`
     * (CommandeDejaLivreeException) et affiché comme une erreur de
     * formulaire — même patron que `AnnulationEntreeImpossibleException`
     * dans `EntreeStockController::modifier()`.
     */
    #[Route('/commandes/{id}/modifier', name: 'commande_modifier', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function modifier(
        string $id,
        Request $request,
        ValidatorInterface $validator,
        ModifierCommandeUseCase $useCase,
        CommandeRepository $commandeRepository,
        LigneCdeRepository $ligneCdeRepository,
        ProduitRepository $produitRepository,
        StockRepository $stockRepository,
        PerimetreMagasinResolver $perimetreMagasinResolver,
    ): Response {
        $this->denyAccessUnlessGranted(Permission::CREER_COMMANDE);

        $commandeExistante = $commandeRepository->find($id);

        if (!$commandeExistante instanceof Commande) {
            throw $this->createNotFoundException('Commande introuvable.');
        }

        /** @var User $utilisateur */
        $utilisateur = $this->getUser();
        $perimetre = $perimetreMagasinResolver->pour($utilisateur);

        if (!$commandeRepository->estVisiblePar($commandeExistante, $perimetre)) {
            throw $this->createNotFoundException('Commande introuvable.');
        }

        $erreurs = [];
        $commande = null;

        $communSelectionne = $request->isMethod('POST')
            ? '1' === (string) $request->request->get('commun', '')
            : true === $commandeExistante->isCommun();

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('commande-modifier-'.$id, (string) $request->request->get('_csrf_token'))) {
                throw $this->createAccessDeniedException('Jeton CSRF invalide.');
            }

            $lignes = $this->extraireLignes($request);
            $commun = $communSelectionne;

            if (!$perimetre->estAdministrateur && !$commun) {
                $produitsParId = [];
                foreach ($produitRepository->trouverParIdentifiants(array_map(
                    static fn (LigneCommandeCommande $ligne): string => $ligne->idProduit,
                    $lignes,
                )) as $produitCharge) {
                    $produitsParId[(string) $produitCharge->getIdProduit()] = $produitCharge;
                }

                foreach ($lignes as $ligne) {
                    $produit = $produitsParId[$ligne->idProduit] ?? null;

                    if ($produit instanceof Produit
                        && null !== $produit->getMagasin()
                        && !$perimetre->peutVoirMagasin((string) $produit->getMagasin()->getIdMagasin())
                    ) {
                        throw $this->createAccessDeniedException('Produit hors périmètre.');
                    }
                }
            }

            $commande = new ModifierCommandeCommande(
                idCommande: $id,
                idClient: $this->valeurOuNull($request, 'id_client'),
                commun: $commun,
                dateCommande: $this->dateOuNull($request, 'date_commande'),
                numeroBonCommande: $this->valeurOuNull($request, 'numero_bon_commande'),
                lignes: $lignes,
            );

            $erreurs = $this->extraireMessages($validator->validate($commande));

            if ([] === $erreurs) {
                try {
                    $resultat = $useCase->execute($commandeExistante, $commande, $utilisateur->getUserIdentifier());

                    return $this->redirectToRoute('commande_confirmation', ['id' => $resultat->commande->getIdCommande()]);
                } catch (
                    CommandeDejaLivreeException|
                    ClientObligatoireException|
                    LigneRequiseException|
                    QuantiteInvalideException|
                    ProduitMagasinIncompatibleException $exception
                ) {
                    $erreurs = [$exception->getMessage()];
                    // Même patron que EntreeStockController::modifier() : la
                    // transaction a été annulée, on recharge l'état RÉEL
                    // avant de réafficher (le formulaire doit refléter la
                    // base, pas la tentative refusée).
                    $commandeExistante = $commandeRepository->find($id);

                    if (!$commandeExistante instanceof Commande) {
                        throw $this->createNotFoundException('Commande introuvable.');
                    }
                }
            }
        }

        // I-3 (revue finale sous-lot ①) : source UNIQUE des lignes
        // réaffichées — si un POST a été tenté et refusé, `$commande` (le
        // DTO soumis) porte la saisie de l'utilisateur ; la rechargement
        // depuis la base (`$commandeExistante`) ferait perdre silencieusement
        // ses modifications de lignes alors que l'en-tête, lui, resterait
        // celui saisi. Normalisation complète en `list<array{idProduit:
        // string, quantite: int}>` que la source soit le DTO (POST refusé)
        // ou la base (GET initial) : le template n'a plus à distinguer les
        // deux formes.
        $lignesExistantes = null !== $commande
            ? array_map(
                static fn (LigneCommandeCommande $ligne): array => [
                    'idProduit' => $ligne->idProduit,
                    'quantite' => (int) $ligne->quantite,
                ],
                $commande->lignes,
            )
            : array_map(
                static fn (LigneCde $ligne): array => [
                    'idProduit' => (string) $ligne->getProduit()?->getIdProduit(),
                    'quantite' => $ligne->getQuantite(),
                ],
                $ligneCdeRepository->findBy(['commande' => $commandeExistante]),
            );

        // Tâche 8 (intégration du formulaire dynamique) : permet au partiel
        // `_tableau_lignes_produits.html.twig` d'afficher référence/libellé/
        // stock des lignes déjà en base au chargement, sans aller-retour JS
        // vers l'endpoint de recherche produit (ces lignes ne sont pas
        // issues d'une sélection autocomplete sur ce rendu). Le stock n'est
        // PAS porté par `Produit` (voir `Stock::getQuantiteEnStock()`,
        // entité séparée) : une seconde map par idProduit est constituée en
        // plus du produit lui-même, plutôt que d'appeler (à tort) une
        // méthode inexistante sur `Produit` depuis le template.
        // Fix round 1 (revue) : anti-pattern N+1 — un `find()` + un
        // `trouverParProduit()` PAR LIGNE remplacés par les deux méthodes
        // batch déjà prévues pour ce cas (1 requête IN chacune), au lieu de
        // 2 requêtes par ligne de commande.
        $produits = $produitRepository->trouverParIdentifiants(array_column($lignesExistantes, 'idProduit'));
        $produitsInitiauxParId = [];
        foreach ($produits as $produit) {
            $produitsInitiauxParId[(string) $produit->getIdProduit()] = $produit;
        }
        $stocksInitiauxParId = $stockRepository->trouverQuantitesParProduits($produits);

        return $this->render('vente/commandes/formulaire.html.twig', [
            'commande' => $commande,
            'commandeExistante' => $commandeExistante,
            'lignesExistantes' => $lignesExistantes,
            'produitsInitiauxParId' => $produitsInitiauxParId,
            'stocksInitiauxParId' => $stocksInitiauxParId,
            'erreurs' => $erreurs,
            'alerteDoublon' => false,            'nombreLignes' => max(self::NOMBRE_LIGNES_FORMULAIRE, count($lignesExistantes)),
        ]);
    }

    /**
     * Taille de page fixe — même valeur et même raisonnement que
     * `RechercheVenteController::TAILLE_PAGE` (pas de justification métier
     * plus fine disponible, signalée comme telle plutôt que devinée).
     */
    private const TAILLE_PAGE = 50;

    /**
     * Écran de gestion : tous les BC de Cas 1 (`ALC`) et Cas 2 (`SBC`)
     * visibles par l'utilisateur, avec les actions adaptées à leur
     * type/état — docs/superpowers/specs/2026-08-23-liste-gestion-bons-commande-design.md.
     * Distinct de `listerLivrables()` (non soldés `ALC` uniquement, un seul
     * lien) et de `RechercheVenteController::liste()` (recherche avancée en
     * lecture seule, UC-M4-08) : cet écran est le point d'entrée quotidien
     * de gestion (voir, modifier, générer le BL, régulariser, supprimer).
     *
     * Pagination (demande du porteur de projet, 2026-08-27) : même patron
     * que `RechercheVenteController::liste()` — `?page=`, taille fixe,
     * `self::TAILLE_PAGE + 1` lignes demandées pour détecter une page
     * suivante sans `COUNT()` séparé. Corrige au passage le N+1 déjà
     * partiellement traité (fix N-1 ci-dessous, conservé) : ce dernier
     * limitait `etatLivraison()` aux SEULES commandes `ALC`, mais restait
     * O(n) sur le nombre TOTAL de BC `ALC` visibles (839 mesurées) — borné
     * ici au nombre de BC `ALC` de la SEULE page affichée.
     */
    #[Route('/commandes', name: 'commande_liste', methods: ['GET'])]
    public function liste(
        Request $request,
        CommandeRepository $commandeRepository,
        EtatCommandeCalculateur $etatCommandeCalculateur,
        PerimetreMagasinResolver $perimetreMagasinResolver,
    ): Response {
        $this->denyAccessUnlessGranted(Permission::CONSULTER_DOCUMENTS_VENTE);

        /** @var User $utilisateur */
        $utilisateur = $this->getUser();
        $perimetre = $perimetreMagasinResolver->pour($utilisateur);

        $nombreTotal = $commandeRepository->compterVisiblesPar($perimetre);
        $nombrePages = max(1, (int) ceil($nombreTotal / self::TAILLE_PAGE));
        $page = min($nombrePages, max(1, (int) $request->query->get('page', '1')));
        $offset = ($page - 1) * self::TAILLE_PAGE;

        $commandes = $commandeRepository->listerToutesVisiblesPar(
            $perimetre,
            limite: self::TAILLE_PAGE,
            offset: $offset,
        );

        // Fix N-1 (revue finale) : `etatLivraison()` n'est utilisé par le
        // template QUE dans la branche `commande.type == 'ALC'`
        // (`templates/vente/commandes/liste-gestion.html.twig`) — un SBC
        // affiche l'état de régularisation, jamais `etatsLivraison[...]`.
        // Le calculer pour tous les SBC en plus des ALC produisait un N+1
        // massif sans jamais être lu — désormais borné en plus à la SEULE
        // page affichée (pagination ci-dessus).
        //
        // Fix N+1 (résiduel) : `etatLivraison()` appelée une fois PAR
        // commande ALC déclenchait elle-même 2 à 2+2k requêtes (k = produits
        // distincts commandés) — remplacée par `etatsLivraisonPour()`, batch
        // en 3 requêtes fixes pour toute la page affichée.
        $commandesAlc = array_values(array_filter(
            $commandes,
            static fn (Commande $commande): bool => 'ALC' === $commande->getType(),
        ));
        $etatsLivraison = $etatCommandeCalculateur->etatsLivraisonPour($commandesAlc);

        return $this->render('vente/commandes/liste-gestion.html.twig', [
            'commandes' => $commandes,
            'etatsLivraison' => $etatsLivraison,
            'page' => $page,
            'nombrePages' => $nombrePages,
        ]);
    }

    /**
     * Sous-menus "Bons de commande" par état de livraison (Cas 1 `ALC`
     * uniquement) — spec 2026-08-28-sous-menus-commandes-par-etat-livraison-design.md.
     * 4 routes distinctes vers la MÊME action, `$etat` fixé par la route
     * elle-même (jamais par un paramètre de requête utilisateur — pas de
     * confusion possible entre les 4 écrans).
     *
     * Pagination : même patron que `liste()`/`RechercheVenteController::liste()`
     * — `?page=`, `self::TAILLE_PAGE + 1` lignes demandées pour détecter une
     * page suivante sans `COUNT()` séparé. `etatLivraison()` reste borné à la
     * page chargée (même correctif N+1 que `liste()`).
     *
     * Filtre date (`?date_debut=&date_fin=`) : bornes incluses, même patron
     * que `RechercheVenteController::parseDateDebutDeJournee()`/`parseFinDeJournee()`.
     */
    #[Route('/commandes/en-cours', name: 'commande_en_cours', methods: ['GET'])]
    public function listeEnCours(Request $request, CommandeRepository $commandeRepository, EtatCommandeCalculateur $etatCommandeCalculateur, PerimetreMagasinResolver $perimetreMagasinResolver): Response
    {
        return $this->listeParEtat($request, $commandeRepository, $etatCommandeCalculateur, $perimetreMagasinResolver, 'ENREGISTREE', 'commande_en_cours');
    }

    #[Route('/commandes/partiellement-livrees', name: 'commande_partielles', methods: ['GET'])]
    public function listePartielles(Request $request, CommandeRepository $commandeRepository, EtatCommandeCalculateur $etatCommandeCalculateur, PerimetreMagasinResolver $perimetreMagasinResolver): Response
    {
        return $this->listeParEtat($request, $commandeRepository, $etatCommandeCalculateur, $perimetreMagasinResolver, 'PARTIELLEMENT_LIVREE', 'commande_partielles');
    }

    #[Route('/commandes/livrees', name: 'commande_livrees', methods: ['GET'])]
    public function listeLivrees(Request $request, CommandeRepository $commandeRepository, EtatCommandeCalculateur $etatCommandeCalculateur, PerimetreMagasinResolver $perimetreMagasinResolver): Response
    {
        return $this->listeParEtat($request, $commandeRepository, $etatCommandeCalculateur, $perimetreMagasinResolver, 'TOTALEMENT_LIVREE', 'commande_livrees');
    }

    #[Route('/commandes/toutes', name: 'commande_toutes', methods: ['GET'])]
    public function listeToutes(Request $request, CommandeRepository $commandeRepository, EtatCommandeCalculateur $etatCommandeCalculateur, PerimetreMagasinResolver $perimetreMagasinResolver): Response
    {
        return $this->listeParEtat($request, $commandeRepository, $etatCommandeCalculateur, $perimetreMagasinResolver, null, 'commande_toutes');
    }

    private function listeParEtat(
        Request $request,
        CommandeRepository $commandeRepository,
        EtatCommandeCalculateur $etatCommandeCalculateur,
        PerimetreMagasinResolver $perimetreMagasinResolver,
        ?string $etat,
        string $nomRoute,
    ): Response {
        $this->denyAccessUnlessGranted(Permission::CONSULTER_DOCUMENTS_VENTE);

        /** @var User $utilisateur */
        $utilisateur = $this->getUser();
        $perimetre = $perimetreMagasinResolver->pour($utilisateur);

        $filtreDateDebut = (string) $request->query->get('date_debut', '');
        $filtreDateFin = (string) $request->query->get('date_fin', '');

        // Pagination numérotée (04/09/2026, demande du porteur de projet) :
        // l'état de livraison n'étant pas une colonne, il faut connaître
        // l'état de TOUTES les candidates visibles (filtre date + périmètre
        // déjà appliqués en SQL) pour compter/paginer PAR état — voir le
        // docblock de `listerCandidatesEtatLivraisonVisiblesPar()`. Le calcul
        // d'état reste batché (`etatsLivraisonPour()`, O(1) requêtes), donc
        // pas de N+1 réintroduit — seul le nombre de lignes chargées augmente.
        $candidates = $commandeRepository->listerCandidatesEtatLivraisonVisiblesPar(
            $perimetre,
            $this->parseDateDebutDeJournee($filtreDateDebut),
            $this->parseFinDeJournee($filtreDateFin),
        );

        $etatsLivraison = $etatCommandeCalculateur->etatsLivraisonPour($candidates);

        $lignesResultatCompletes = [];
        foreach ($candidates as $commande) {
            $etatCourant = $etatsLivraison[(string) $commande->getIdCommande()];

            if (null !== $etat && $etatCourant !== $etat) {
                continue;
            }

            $lignesResultatCompletes[] = [
                'commande' => $commande,
                'etatLivraison' => $etatCourant,
            ];
        }

        $nombrePages = max(1, (int) ceil(\count($lignesResultatCompletes) / self::TAILLE_PAGE));
        $page = min($nombrePages, max(1, (int) $request->query->get('page', '1')));
        $lignesResultat = \array_slice($lignesResultatCompletes, ($page - 1) * self::TAILLE_PAGE, self::TAILLE_PAGE);

        return $this->render('vente/commandes/liste-par-etat.html.twig', [
            'lignesResultat' => $lignesResultat,
            'etatFiltre' => $etat,
            'nomRoute' => $nomRoute,
            'page' => $page,
            'nombrePages' => $nombrePages,
            'filtreDateDebut' => $filtreDateDebut,
            'filtreDateFin' => $filtreDateFin,
        ]);
    }

    /**
     * Même patron que `RechercheVenteController::parseDateDebutDeJournee()`.
     */
    private function parseDateDebutDeJournee(string $valeur): ?\DateTimeImmutable
    {
        if ('' === $valeur) {
            return null;
        }

        try {
            return new \DateTimeImmutable($valeur.' 00:00:00');
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * Même patron que `RechercheVenteController::parseFinDeJournee()`.
     */
    private function parseFinDeJournee(string $valeur): ?\DateTimeImmutable
    {
        if ('' === $valeur) {
            return null;
        }

        try {
            return new \DateTimeImmutable($valeur.' 23:59:59');
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * RG-VTE-12 — suppression d'un BC sans livraison rattachée. Même patron
     * exact que `ProduitController::supprimer()` : le contrôleur charge la
     * commande, vérifie CSRF + cloisonnement, traduit l'exception métier en
     * flash, jamais de réaffichage de formulaire (CLAUDE.md règle 3).
     */
    #[Route('/commandes/{id}/supprimer', name: 'commande_supprimer', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function supprimer(
        string $id,
        Request $request,
        CommandeRepository $commandeRepository,
        SupprimerCommandeUseCase $useCase,
        PerimetreMagasinResolver $perimetreMagasinResolver,
    ): Response {
        $this->denyAccessUnlessGranted(Permission::SUPPRIMER_COMMANDE_SANS_BL);

        $commande = $commandeRepository->find($id);

        if (!$commande instanceof Commande) {
            throw $this->createNotFoundException('Commande introuvable.');
        }

        /** @var User $utilisateur */
        $utilisateur = $this->getUser();
        $perimetre = $perimetreMagasinResolver->pour($utilisateur);

        if (!$commandeRepository->estVisiblePar($commande, $perimetre)) {
            throw $this->createNotFoundException('Commande introuvable.');
        }

        if (!$this->isCsrfTokenValid('commande-supprimer-'.$id, (string) $request->request->get('_csrf_token'))) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }

        try {
            $useCase->execute($commande, $utilisateur->getUserIdentifier());

            $this->addFlash('success', 'Bon de commande supprimé.');
        } catch (CommandeADesLivraisonsException $exception) {
            $this->addFlash('danger', $exception->getMessage());
        }

        return $this->redirectToRoute('commande_liste');
    }

    /**
     * UC-M4-01, étape 4 (T10, LECTURE SEULE) — listing des commandes non
     * soldées visibles par l'utilisateur, point d'entrée vers la
     * préparation d'un BL (`BonLivraisonController::preparer()`).
     *
     * Permission `Permission::VALIDER_BL` (magasinier + secrétaire + admin) :
     * celui qui peut valider un BL doit pouvoir voir quelles commandes en
     * attendent un — pas `CREER_COMMANDE` (magasinier + admin uniquement
     * depuis la révision de la matrice, exclurait à tort la secrétaire de ce
     * listing alors qu'elle reste habilitée à valider un BL).
     *
     * Cloisonnement déjà appliqué par
     * `EtatCommandeCalculateur::commandesNonSoldeesVisiblesPar()` →
     * `CommandeRepository::listerNonSolderesVisiblesPar()` (Tâche 1) : rien
     * à filtrer ici, même patron que `ProduitController::liste()`.
     *
     * Pagination numérotée (18/09/2026, demande du porteur de projet) :
     * `listerNonSolderesVisiblesPar()` charge TOUTES les candidates (aucun
     * filtre SQL de type ni `LIMIT`/`OFFSET` — seul `estNonSoldee()`, calcul
     * par agrégation de lignes, décide qui reste), la pagination reste donc
     * un découpage PHP après coup, même patron déjà accepté pour
     * `listerCandidatesEtatLivraisonVisiblesPar()`/`listeParEtat()` (« volumes
     * réalistes de commandes, pas de millions de lignes »). Ne PAS basculer
     * vers `listerCandidatesEtatLivraisonVisiblesPar()` (ALC uniquement,
     * cloisonnement SQL) : cette méthode-ci est directement couverte par des
     * tests qui vérifient son comportement (ex.
     * `ValiderVenteDirecteUseCaseTest`/`ValiderLivraisonSansBonCommandeUseCaseTest`),
     * changer de requête changerait la définition métier de « livrable » —
     * hors périmètre de cette demande (UI/pagination uniquement).
     */
    #[Route('/commandes/livrables', name: 'commande_livrables', methods: ['GET'])]
    public function listerLivrables(
        Request $request,
        EtatCommandeCalculateur $etatCommandeCalculateur,
        PerimetreMagasinResolver $perimetreMagasinResolver,
    ): Response {
        $this->denyAccessUnlessGranted(Permission::VALIDER_BL);

        /** @var User $utilisateur */
        $utilisateur = $this->getUser();
        $perimetre = $perimetreMagasinResolver->pour($utilisateur);

        $commandesLivrables = $etatCommandeCalculateur->commandesNonSoldeesVisiblesPar($perimetre);

        $nombrePages = max(1, (int) ceil(\count($commandesLivrables) / self::TAILLE_PAGE));
        $page = min($nombrePages, max(1, (int) $request->query->get('page', '1')));
        $commandes = \array_slice($commandesLivrables, ($page - 1) * self::TAILLE_PAGE, self::TAILLE_PAGE);

        return $this->render('vente/commandes/liste.html.twig', [
            'commandes' => $commandes,
            'page' => $page,
            'nombrePages' => $nombrePages,
        ]);
    }

    /**
     * @return list<LigneCommandeCommande>
     */
    private function extraireLignes(Request $request): array
    {
        $lignesBrutes = $request->request->all('lignes');

        $lignes = [];
        foreach ($lignesBrutes as $ligneBrute) {
            $idProduit = is_array($ligneBrute) ? (string) ($ligneBrute['id_produit'] ?? '') : '';
            $quantite = is_array($ligneBrute) ? (string) ($ligneBrute['quantite'] ?? '') : '';

            // Ligne vierge (formulaire à nombre fixe de lignes) : ignorée
            // silencieusement, même patron que `EntreeStockController`.
            if ('' === $idProduit || '' === $quantite) {
                continue;
            }

            $lignes[] = new LigneCommandeCommande(idProduit: $idProduit, quantite: $quantite);
        }

        return $lignes;
    }

    private function valeurOuNull(Request $request, string $champ): ?string
    {
        $valeur = $request->request->get($champ);

        return null === $valeur || '' === $valeur ? null : (string) $valeur;
    }

    /**
     * Même patron que `EntreeStockController::dateOuNull()` (M3) : un
     * `<input type="date">` vide ou mal formé donne `null`, à charge de
     * `Assert\NotBlank` (sur `CreerCommandeCommande::$dateCommande`) de
     * produire le refus — pas une erreur 500 sur un format inattendu.
     */
    private function dateOuNull(Request $request, string $champ): ?\DateTimeImmutable
    {
        $valeur = $this->valeurOuNull($request, $champ);

        if (null === $valeur) {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $valeur);

        return false !== $date ? $date : null;
    }

    /**
     * @return list<string>
     */
    private function extraireMessages(ConstraintViolationListInterface $violations): array
    {
        $messages = [];
        foreach ($violations as $violation) {
            $messages[] = (string) $violation->getMessage();
        }

        return $messages;
    }
}
