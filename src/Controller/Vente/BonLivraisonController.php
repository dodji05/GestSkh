<?php

declare(strict_types=1);

namespace App\Controller\Vente;

use App\Application\Command\LigneBonLivraisonCommande;
use App\Application\Command\ValiderBonLivraisonCommande;
use App\Application\UseCase\ModifierAnnulerBonLivraisonUseCase;
use App\Application\UseCase\ModifierAnnulerLignesBonLivraisonCommunesUseCase;
use App\Application\UseCase\PreparerBonLivraisonUseCase;
use App\Application\UseCase\ValiderBonLivraisonUseCase;
use App\Domain\Entity\BonLivraison;
use App\Domain\Entity\Commande;
use App\Domain\Entity\LigneBL;
use App\Domain\Entity\Produit;
use App\Domain\Entity\User;
use App\Domain\Exception\LigneRequiseException;
use App\Domain\Exception\NumeroBonLivraisonExistantException;
use App\Domain\Exception\ProduitMagasinIncompatibleException;
use App\Domain\Exception\QuantiteLivreeExcedentaireException;
use App\Domain\Exception\StockInsuffisantException;
use App\Domain\Service\PerimetreMagasinResolver;
use App\Infrastructure\Repository\BonLivraisonRepository;
use App\Infrastructure\Repository\CommandeRepository;
use App\Infrastructure\Repository\LigneBLRepository;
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
 * UC-M4-01, étape 4 (docs/Lot2/05_SFD) — préparation ET validation d'un bon
 * de livraison à partir d'une commande.
 *
 * Fichier séparé de `CommandeController` (décision documentée dans le
 * rapport de Tâche 3) : le brief mentionnait `BonLivraisonController::preparer()`
 * — bien que le plan laissât le choix ouvert, cette séparation par ENTITÉ
 * CIBLE (`BonLivraisonController` pour tout ce qui prépare/valide un futur
 * `BonLivraison`, `CommandeController` pour tout ce qui lit/écrit une
 * `Commande`) est la même famille de découpage que
 * `EntreeStockController`/`ProduitController` (M2/M3) : chaque contrôleur
 * porte le nom de l'entité qu'il fait AVANCER, pas seulement celle qu'il lit
 * en entrée. `listerLivrables()`, lui, reste dans `CommandeController` car
 * il ne fait que LISTER des `Commande` — voir son docblock.
 *
 * **Décision Tâche 4 : route GET+POST FUSIONNÉE** sur `/commandes/{id}/preparer-bl`
 * plutôt qu'une route de soumission séparée — même patron déjà établi par
 * `CommandeController::nouveau()` (M4 Tâche 2) et `EntreeStockController::formulaire()`
 * (M3) : GET affiche, POST soumet, sur la MÊME route. Cohérent avec le
 * docblock de la Tâche 3, qui annonçait explicitement que la Tâche 4
 * « complèterait ce même contrôleur » plutôt que d'ouvrir un second
 * endpoint. Une route séparée (ex. `bon_livraison_valider`) aurait dupliqué
 * la résolution de la `Commande` + le contrôle de cloisonnement
 * (`estVisiblePar()`) sans bénéfice : le POST a de toute façon besoin de la
 * MÊME commande, avec la MÊME vérification de périmètre, pour construire le
 * bon de livraison.
 *
 * `IsGranted` (attribut) volontairement PAS utilisé — même raison que
 * partout ailleurs dans ce module (enum backed → `TypeError`) :
 * `denyAccessUnlessGranted()` avec l'INSTANCE de l'enum.
 */
final class BonLivraisonController extends AbstractController
{
    /**
     * Nombre de lignes vierges affichées par défaut sur le formulaire de
     * modification, quand elles ne suffisent pas à couvrir les lignes déjà
     * existantes — même décision (#4, M3) que `CommandeController`/
     * `EntreeStockController::modifier()`.
     */
    private const NOMBRE_LIGNES_FORMULAIRE = 10;

    /**
     * Permission `Permission::VALIDER_BL` : même permission que
     * `CommandeController::listerLivrables()` — celui qui peut voir la
     * liste des commandes livrables doit pouvoir ouvrir la préparation de
     * l'une d'entre elles, pas une permission différente qui romprait la
     * cohérence du parcours. S'applique aussi bien au GET (affichage) qu'au
     * POST (validation) : un utilisateur qui n'a pas le droit de valider un
     * BL n'a pas non plus à voir l'écran qui le lui proposerait.
     *
     * Cloisonnement, accès direct par ID (patron M3 Tâche 4 /
     * `EntreeStockController::verifierPerimetre()`, revue finale M2
     * finding I-1) : `createNotFoundException()` — PAS un 403, qui
     * confirmerait l'existence de la commande à un utilisateur hors
     * périmètre — appliqué DÈS l'écriture de cette action (pas de fix a
     * posteriori cette fois, contrairement au gap comblé rétroactivement en
     * M3 Tâche 4). Résolue UNE SEULE FOIS ici, avant la branche GET/POST :
     * le POST utilise la MÊME `Commande`, jamais un `idCommande` posté
     * séparément (défense IDOR, voir docblock de `ValiderBonLivraisonUseCase`).
     *
     * Visibilité déléguée à `CommandeRepository::estVisiblePar()` (fix
     * Critical, round 1 de revue de Tâche 3) : même règle qu'au listing
     * `CommandeController::listerLivrables()` — un document `commun` doit
     * rester accessible aux deux magasiniers concernés, pas seulement celui
     * de `Commande.IDMagasin`. Centraliser cette règle dans le repository
     * évite la duplication divergente qui causait le bug initial.
     */
    #[Route('/commandes/{id}/preparer-bl', name: 'bon_livraison_preparer', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function preparer(
        string $id,
        Request $request,
        CommandeRepository $commandeRepository,
        PreparerBonLivraisonUseCase $preparerUseCase,
        ValiderBonLivraisonUseCase $validerUseCase,
        ValidatorInterface $validator,
        PerimetreMagasinResolver $perimetreMagasinResolver,
        StockRepository $stockRepository,
    ): Response {
        $this->denyAccessUnlessGranted(Permission::VALIDER_BL);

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

        $erreurs = [];

        // Fix I-3 (revue finale whole-branch) : `$donnees` doit survivre à
        // un POST refusé pour être repassé à la vue — sinon le template
        // retombe sur ses valeurs par défaut codées en dur (date du jour,
        // champs vides) et l'utilisateur perd silencieusement sa saisie au
        // réaffichage après erreur. Même patron que
        // `VenteDirecteController::nouveau()`/`LivraisonSansBonCommandeController::nouveau()`
        // (`$donnees = null` avant la branche POST, repassé tel quel à
        // `render()`).
        $donnees = null;

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('valider-bl', (string) $request->request->get('_csrf_token'))) {
                throw $this->createAccessDeniedException('Jeton CSRF invalide.');
            }

            // `idCommande` vient de la Commande déjà résolue et vérifiée
            // ci-dessus, JAMAIS d'un champ posté — voir docblock de la
            // classe (défense IDOR).
            $donnees = new ValiderBonLivraisonCommande(
                idCommande: $commande->getIdCommande(),
                numBonLivraison: $this->valeurOuNull($request, 'num_bon_livraison'),
                numFacture: $this->valeurOuNull($request, 'num_facture'),
                numProforma: $this->valeurOuNull($request, 'num_proforma'),
                dateLivraison: $this->dateOuNull($request, 'date_livraison'),
                lignes: $this->extraireLignes($request),
            );

            // RG-VTE-20/22/25 restent portées par le use case (CLAUDE.md
            // règle 3) : seule la contrainte de forme `Assert\NotBlank` sur
            // `numBonLivraison` est vérifiée ici, même patron que
            // `CommandeController::nouveau()`.
            $erreurs = $this->extraireMessages($validator->validate($donnees));

            if ([] === $erreurs) {
                try {
                    $validerUseCase->execute($commande, $donnees, $utilisateur->getUserIdentifier());

                    $this->addFlash('success', 'Bon de livraison validé.');

                    return $this->redirectToRoute('commande_livrables');
                } catch (
                    LigneRequiseException|
                    QuantiteLivreeExcedentaireException|
                    NumeroBonLivraisonExistantException|
                    ProduitMagasinIncompatibleException|
                    StockInsuffisantException $exception
                ) {
                    // Finding Important (revue de Tâche 4) : `ValiderBonLivraisonUseCase`
                    // fait `entityManager->clear()` sur ce type d'exception
                    // métier attendue (patron établi, CLAUDE.md) — la
                    // `Commande` chargée en tout début de méthode est donc
                    // désormais DÉTACHÉE de l'EntityManager. La réutiliser
                    // telle quelle pour ré-exécuter `PreparerBonLivraisonUseCase`
                    // (qui interroge `LigneCdeRepository`/`LigneBLRepository`
                    // via des `QueryBuilder` liés à l'entité) n'est pas
                    // garanti par Doctrine. Même patron que
                    // `EntreeStockController::modifier()` (M3) après un
                    // `clear()` similaire : on RECHARGE une entité fraîche
                    // depuis le repository plutôt que de réutiliser l'objet
                    // potentiellement détaché.
                    $erreurs = [$exception->getMessage()];

                    $commande = $commandeRepository->find($id);

                    if (!$commande instanceof Commande) {
                        throw $this->createNotFoundException('Commande introuvable.');
                    }
                }
            }
        }

        $resultat = $preparerUseCase->execute($commande);

        $produitsLignes = array_map(
            static fn ($ligne) => $ligne->produit,
            $resultat->lignes,
        );
        $stocksInitiaux = $stockRepository->trouverQuantitesParProduits($produitsLignes);

        return $this->render('vente/bons-livraison/preparer.html.twig', [
            'resultat' => $resultat,
            'erreurs' => $erreurs,
            'stocksInitiaux' => $stocksInitiaux,
            'donnees' => $donnees,
        ]);
    }

    /**
     * UC-M4-06/07 (sous-lot ④, Tâche 4) — modifier un bon de livraison déjà
     * validé. Réplique le patron GET+POST fusionné de `preparer()` (même
     * décision : une seule route, GET affiche, POST soumet).
     *
     * Résolution + cloisonnement + permission (dans cet ordre, même patron
     * que `preparer()`/`EntreeStockController::modifier()`) :
     * 1. `find()` → 404 si absent (jamais 403 : ne pas confirmer l'existence
     *    d'un BL hors périmètre à un utilisateur non autorisé).
     * 2. `CommandeRepository::estVisiblePar()` sur la commande liée → 404 si
     *    hors périmètre — AVANT le contrôle de permission lui-même (défense
     *    en profondeur à deux niveaux, brief).
     * 3. `denyAccessUnlessGranted(Permission::MODIFIER_BL, $bonLivraison)` —
     *    subject = l'instance, patron déjà câblé dans `PermissionVoter`.
     *
     * **Routage central de ce sous-lot** (décision de PRÉSENTATION, pas
     * métier — brief) : un BL `commun` traité par un utilisateur
     * NON-administrateur passe par `ModifierAnnulerLignesBonLivraisonCommunesUseCase`
     * (mécanisme ligne à ligne, ne touche jamais aux lignes de l'autre
     * magasinier) ; tout le reste (BL non-`commun`, OU acteur administrateur)
     * passe par `ModifierAnnulerBonLivraisonUseCase` (mécanisme document
     * entier : snapshot → annulation → suppression → recréation).
     *
     * Liste de produits (GET comme réaffichage après refus POST) :
     * `ProduitRepository::listerVisiblesPar($perimetre)` dans LES DEUX
     * branches — pas seulement la branche ligne à ligne. Décision prise ici
     * (non explicitement demandée par le brief pour la branche document
     * entier) : un administrateur voit tous les produits (comportement
     * inchangé), un non-administrateur ne voit que les produits de son
     * propre magasin même sur un BL non-`commun` — cohérent avec le
     * cloisonnement affiché partout ailleurs (`CommandeController::nouveau()`
     * envoie la liste complète UNIQUEMENT parce que la case `commun` peut
     * élargir le périmètre à la volée ; ici, un BL non-`commun` ne peut de
     * toute façon jamais accueillir de produit hors magasin sans devenir
     * incohérent). Simple confort d'affichage : la défense en profondeur
     * réelle contre un `idProduit` forgé reste le contrôle explicite
     * ci-dessous (branche ligne à ligne) et `ValiderBonLivraisonUseCase::resoudreProduit()`
     * / `ModifierAnnulerLignesBonLivraisonCommunesUseCase::resoudreProduitDuPerimetre()`
     * côté use case.
     *
     * Pas de route « afficher » dédiée à un `BonLivraison` dans ce module à
     * ce stade (seul `preparer()` existe, sur la `Commande`) : succès (des
     * deux branches) redirige vers `commande_livrables`, même redirection
     * que `preparer()` après validation — décision documentée dans le
     * rapport de tâche plutôt que d'inventer une route « afficher » hors
     * périmètre de ce brief.
     *
     * **Restriction TEMPORAIRE Cas 1 (`ALC`) UNIQUEMENT** (finding Critique
     * C-1, revue finale whole-branch du sous-lot ④, décidée avec le porteur
     * de projet) : `refuserSiCommandeNonAlc()` est appelée — voir le
     * docblock de cette méthode privée pour le détail des deux mécanismes
     * concrets qu'elle empêche (RG-VTE-05 cassée en modification, commande
     * fantôme en annulation). **Ordre corrigé en round 2 de la revue
     * finale** : le cloisonnement (`estVisiblePar()`) passe TOUJOURS en
     * premier, avant ce refus de type — un utilisateur hors périmètre ne
     * doit jamais recevoir une réponse qui diffère selon le type de la
     * commande (403 « type non disponible » vs 404), ce qui révélerait
     * l'existence et le type d'un document qu'il ne devrait même pas
     * pouvoir soupçonner. La permission (`denyAccessUnlessGranted`) reste
     * ensuite, comme avant.
     */
    #[Route('/bons-livraison/{id}/modifier', name: 'bon_livraison_modifier', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function modifier(
        string $id,
        Request $request,
        BonLivraisonRepository $bonLivraisonRepository,
        CommandeRepository $commandeRepository,
        LigneBLRepository $ligneBLRepository,
        ProduitRepository $produitRepository,
        ModifierAnnulerBonLivraisonUseCase $useCase,
        ModifierAnnulerLignesBonLivraisonCommunesUseCase $useCaseLignes,
        ValidatorInterface $validator,
        PerimetreMagasinResolver $perimetreMagasinResolver,
    ): Response {
        $bonLivraison = $bonLivraisonRepository->find($id);

        if (!$bonLivraison instanceof BonLivraison) {
            throw $this->createNotFoundException('Bon de livraison introuvable.');
        }

        $commande = $bonLivraison->getCommande();

        if (!$commande instanceof Commande) {
            throw $this->createNotFoundException('Bon de livraison introuvable.');
        }

        /** @var User $utilisateur */
        $utilisateur = $this->getUser();
        $perimetre = $perimetreMagasinResolver->pour($utilisateur);

        // Cloisonnement AVANT le refus de type (fix revue finale round 2) :
        // un utilisateur hors périmètre ne doit jamais recevoir la moindre
        // information distincte selon le type de la commande (VD/SBC vs
        // ALC) — un tel utilisateur ne devrait même pas savoir que ce
        // document existe. `estVisiblePar()` reste donc le tout premier
        // filtre, toujours un 404 générique ; `refuserSiCommandeNonAlc()`
        // n'est atteinte qu'après, pour quelqu'un qui peut déjà voir le
        // document.
        if (!$commandeRepository->estVisiblePar($commande, $perimetre)) {
            throw $this->createNotFoundException('Bon de livraison introuvable.');
        }

        $this->refuserSiCommandeNonAlc($commande);

        $this->denyAccessUnlessGranted(Permission::MODIFIER_BL, $bonLivraison);

        $ligneALigne = true === $bonLivraison->isCommun() && !$perimetre->estAdministrateur;

        $erreurs = [];

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('bon-livraison-modifier-'.$id, (string) $request->request->get('_csrf_token'))) {
                throw $this->createAccessDeniedException('Jeton CSRF invalide.');
            }

            $lignes = $this->extraireLignes($request);

            if ($ligneALigne) {
                if ([] === $lignes) {
                    // Fix I-1 (revue finale whole-branch, sous-lot ④) : un
                    // POST « modifier » dont toutes les quantités ont été
                    // effacées ne doit JAMAIS être interprété comme une
                    // annulation silencieuse de la portion de l'utilisateur.
                    // La branche document entier refuse déjà proprement ce
                    // cas via `LigneRequiseException` (RG-VTE-25, levée par
                    // le use case) ; ici, aucun use case ne connaît la
                    // notion de « modification à lignes vides » pour la
                    // portion d'un seul magasinier — on réutilise donc la
                    // MÊME exception/le MÊME message, sans jamais appeler
                    // `$useCaseLignes->execute()` avec une liste vide.
                    // L'annulation réelle de la portion de l'utilisateur
                    // reste possible, mais uniquement depuis l'écran
                    // `annuler()` dédié (écran de confirmation explicite),
                    // jamais via une soumission vide du formulaire de
                    // modification.
                    $erreurs = [LigneRequiseException::pourBonLivraison()->getMessage()];
                } else {
                    // Défense en profondeur (brief, même famille de contrôle
                    // que `CommandeController::nouveau()`/`VenteDirecteController::nouveau()`) :
                    // un idProduit forgé hors périmètre de l'utilisateur est
                    // refusé AVANT tout appel au use case, sur les VRAIS
                    // produits chargés en base (pas sur ce que le sélecteur
                    // affichait).
                    foreach ($lignes as $ligne) {
                        $produit = $produitRepository->find($ligne->idProduit);

                        if (!$produit instanceof Produit
                            || null === $produit->getMagasin()
                            || !$perimetre->peutVoirMagasin((string) $produit->getMagasin()->getIdMagasin())
                        ) {
                            throw $this->createAccessDeniedException('Produit hors périmètre.');
                        }
                    }

                    try {
                        $useCaseLignes->execute($bonLivraison, $perimetre, $lignes, $utilisateur->getUserIdentifier());

                        $this->addFlash('success', 'Bon de livraison modifié.');

                        return $this->redirectToRoute('commande_livrables');
                    } catch (
                        LigneRequiseException|
                        QuantiteLivreeExcedentaireException|
                        ProduitMagasinIncompatibleException|
                        StockInsuffisantException $exception
                    ) {
                        $erreurs = [$exception->getMessage()];

                        $bonLivraison = $bonLivraisonRepository->find($id);

                        if (!$bonLivraison instanceof BonLivraison) {
                            throw $this->createNotFoundException('Bon de livraison introuvable.');
                        }
                    }
                }
            } else {
                // `idCommande` vient de la Commande déjà résolue et vérifiée
                // ci-dessus, jamais d'un champ posté — même défense IDOR que
                // `preparer()`.
                //
                // Fix I-3 (revue finale whole-branch, sous-lot ④) :
                // `numBonLivraison` vient TOUJOURS de l'entité `BonLivraison`
                // déjà résolue, JAMAIS du champ posté — RG-VTE-30 impose la
                // réutilisation du numéro d'origine lors de la recréation.
                // Le template rend désormais ce champ en lecture seule, mais
                // on ne fait jamais confiance au client : même un POST
                // forgé avec un autre `num_bon_livraison` est ignoré.
                //
                // Fix round 1 (revue Tâche 3, régression introduite par la
                // Tâche 2) : `numFacture`/`numProforma`/`dateLivraison`
                // reportés depuis le `BonLivraison` EXISTANT — même principe
                // que `numBonLivraison` ci-dessus, pas depuis un champ posté
                // (`modifier.html.twig` n'expose d'ailleurs aucun de ces 3
                // champs à l'utilisateur, cf. CLAUDE.md § « Modification d'un
                // BL validé » : la recréation reporte les valeurs d'origine,
                // elle ne les redemande pas). `?? new \DateTimeImmutable()`
                // : `BonLivraison.DateLivraison` est NULLABLE en base
                // (cohabitation WinDev, un très vieux BL saisi par WinDev
                // pourrait ne pas l'avoir) alors que le DTO porte
                // `Assert\NotBlank` sur ce champ — une modification qui ne
                // touche même pas la date ne doit pas échouer pour autant,
                // on retombe sur la date du jour de la modification.
                $donnees = new ValiderBonLivraisonCommande(
                    idCommande: $commande->getIdCommande(),
                    numBonLivraison: $bonLivraison->getNumBonLivraison(),
                    numFacture: $bonLivraison->getNumFacture(),
                    numProforma: $bonLivraison->getNumProforma(),
                    dateLivraison: $bonLivraison->getDateLivraison() ?? new \DateTimeImmutable(),
                    lignes: $lignes,
                );

                $erreurs = $this->extraireMessages($validator->validate($donnees));

                if ([] === $erreurs) {
                    try {
                        $useCase->execute($bonLivraison, $donnees, $utilisateur->getUserIdentifier());

                        $this->addFlash('success', 'Bon de livraison modifié.');

                        return $this->redirectToRoute('commande_livrables');
                    } catch (
                        LigneRequiseException|
                        QuantiteLivreeExcedentaireException|
                        NumeroBonLivraisonExistantException|
                        ProduitMagasinIncompatibleException|
                        StockInsuffisantException $exception
                    ) {
                        // Même patron que `preparer()` : le use case a fait
                        // `entityManager->clear()` sur ce refus métier
                        // attendu, le BonLivraison chargé en tout début de
                        // méthode est désormais détaché — rechargement
                        // depuis le repository avant de réafficher.
                        $erreurs = [$exception->getMessage()];

                        $bonLivraison = $bonLivraisonRepository->find($id);

                        if (!$bonLivraison instanceof BonLivraison) {
                            throw $this->createNotFoundException('Bon de livraison introuvable.');
                        }
                    }
                }
            }
        }

        $lignesExistantes = $ligneBLRepository->trouverParBonLivraison($bonLivraison);

        if ($ligneALigne) {
            $lignesExistantes = array_values(array_filter(
                $lignesExistantes,
                static fn (LigneBL $ligne): bool => $perimetre->peutVoirMagasin(
                    (string) ($ligne->getProduit()?->getMagasin()?->getIdMagasin() ?? ''),
                ),
            ));
        }

        return $this->render('vente/bons-livraison/modifier.html.twig', [
            'bonLivraison' => $bonLivraison,
            'ligneALigne' => $ligneALigne,
            'erreurs' => $erreurs,
            'lignesExistantes' => $lignesExistantes,
            'produits' => $produitRepository->listerVisiblesPar($perimetre),
            'nombreLignes' => max(self::NOMBRE_LIGNES_FORMULAIRE, count($lignesExistantes)),
        ]);
    }

    /**
     * UC-M4-06/07 (sous-lot ④, Tâche 4) — annuler un bon de livraison déjà
     * validé. Écran de CONFIRMATION explicite en GET (récapitulatif, pas de
     * champ de saisie), l'annulation elle-même est déclenchée par le POST —
     * CLAUDE.md, règle générale de prudence sur les actions destructives
     * irréversibles : jamais un simple lien GET.
     *
     * Même résolution + cloisonnement + permission (`Permission::ANNULER_BL`)
     * que `modifier()`, même routage document-entier/ligne-à-ligne — mais
     * `$nouvellesValeurs = null` / `$nouvellesLignesDuPerimetre = []` :
     * annulation PURE, jamais de recréation.
     *
     * **Restriction TEMPORAIRE Cas 1 (`ALC`) UNIQUEMENT** (finding Critique
     * C-1, revue finale whole-branch du sous-lot ④, décidée avec le porteur
     * de projet) : même `refuserSiCommandeNonAlc()` que `modifier()`, appelée
     * au même point — APRÈS le cloisonnement (`estVisiblePar()`), voir son
     * docblock pour la raison de cet ordre (round 2 de la revue finale).
     * Sur `annuler()` en particulier, une annulation VD/SBC
     * laisserait une COMMANDE FANTÔME : le BC auto-généré resterait en base
     * bloqué en régularisation à vie (`SBC`) ou soldé sans aucune livraison
     * réelle (`VD`), sans qu'aucun mécanisme existant ne le nettoie.
     */
    #[Route('/bons-livraison/{id}/annuler', name: 'bon_livraison_annuler', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function annuler(
        string $id,
        Request $request,
        BonLivraisonRepository $bonLivraisonRepository,
        CommandeRepository $commandeRepository,
        LigneBLRepository $ligneBLRepository,
        ModifierAnnulerBonLivraisonUseCase $useCase,
        ModifierAnnulerLignesBonLivraisonCommunesUseCase $useCaseLignes,
        PerimetreMagasinResolver $perimetreMagasinResolver,
    ): Response {
        $bonLivraison = $bonLivraisonRepository->find($id);

        if (!$bonLivraison instanceof BonLivraison) {
            throw $this->createNotFoundException('Bon de livraison introuvable.');
        }

        $commande = $bonLivraison->getCommande();

        if (!$commande instanceof Commande) {
            throw $this->createNotFoundException('Bon de livraison introuvable.');
        }

        /** @var User $utilisateur */
        $utilisateur = $this->getUser();
        $perimetre = $perimetreMagasinResolver->pour($utilisateur);

        // Cloisonnement AVANT le refus de type — même correctif et même
        // raison que `modifier()` (voir son commentaire).
        if (!$commandeRepository->estVisiblePar($commande, $perimetre)) {
            throw $this->createNotFoundException('Bon de livraison introuvable.');
        }

        $this->refuserSiCommandeNonAlc($commande);

        $this->denyAccessUnlessGranted(Permission::ANNULER_BL, $bonLivraison);

        $ligneALigne = true === $bonLivraison->isCommun() && !$perimetre->estAdministrateur;

        $lignesExistantes = $ligneBLRepository->trouverParBonLivraison($bonLivraison);

        if ($ligneALigne) {
            $lignesExistantes = array_values(array_filter(
                $lignesExistantes,
                static fn (LigneBL $ligne): bool => $perimetre->peutVoirMagasin(
                    (string) ($ligne->getProduit()?->getMagasin()?->getIdMagasin() ?? ''),
                ),
            ));
        }

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('bon-livraison-annuler-'.$id, (string) $request->request->get('_csrf_token'))) {
                throw $this->createAccessDeniedException('Jeton CSRF invalide.');
            }

            if ($ligneALigne) {
                $useCaseLignes->execute($bonLivraison, $perimetre, [], $utilisateur->getUserIdentifier());
            } else {
                $useCase->execute($bonLivraison, null, $utilisateur->getUserIdentifier());
            }

            $this->addFlash('success', 'Bon de livraison annulé.');

            return $this->redirectToRoute('commande_livrables');
        }

        return $this->render('vente/bons-livraison/annuler.html.twig', [
            'bonLivraison' => $bonLivraison,
            'ligneALigne' => $ligneALigne,
            'lignesExistantes' => $lignesExistantes,
        ]);
    }

    /**
     * Finding Critique C-1 (revue finale whole-branch du sous-lot ④, décidée
     * avec le porteur de projet) — factorisée pour `modifier()` ET
     * `annuler()` (pas de logique dupliquée, brief point 2).
     *
     * POURQUOI cette restriction existe (brief point 3), les DEUX mécanismes
     * concrets qu'elle empêche :
     * - **Modification (Cas 3 `VD` ou Cas 2 `SBC`)** : `ModifierAnnulerBonLivraisonUseCase`
     *   annule puis recrée le `BonLivraison`, mais ne touche JAMAIS au BC
     *   auto-généré (`Commande`) ni à ses `LigneCde` — RG-VTE-05 (cohérence
     *   BC↔BL) se retrouve cassée : le BC garde ses anciennes lignes/quantités
     *   alors que le BL vient d'en recevoir de nouvelles.
     * - **Annulation (Cas 3 `VD` ou Cas 2 `SBC`)** : le BL est supprimé mais
     *   le BC auto-généré, lui, reste en base — une COMMANDE FANTÔME : pour
     *   `SBC` (`EstRegularise=0`), elle reste bloquée À VIE dans l'écran de
     *   régularisation (plus aucun BL derrière) ; pour `VD`
     *   (`EstRegularise=1` dès la création), elle apparaît comme une vente
     *   soldée sans qu'aucune livraison n'ait jamais réellement eu lieu.
     *
     * PAS une règle métier permanente de la matrice des règles (07) :
     * restriction TEMPORAIRE de ce sous-lot, traitement dédié reporté à un
     * sous-lot futur (brief). Le Cas 1 (`ALC`) reste seul concerné par
     * `modifier()`/`annuler()` pour l'instant.
     *
     * `createAccessDeniedException()` (→ 403) plutôt qu'un 404 : le document
     * existe et est visible dans le périmètre de l'utilisateur, ce n'est pas
     * un problème de cloisonnement — un 404 mentirait sur son existence.
     * Plutôt qu'un message d'erreur silencieux ou un flash+redirection, un
     * refus HTTP explicite avec message clair est plus honnête sur l'état
     * réel du système (brief point 1).
     *
     * ORDRE D'APPEL — délibérément AVANT le cloisonnement/la permission
     * (brief point 1, décision actée avec le porteur de projet) : cette
     * restriction est une limite de FONCTIONNALITÉ (« pas encore disponible
     * pour ce type de vente »), pas un contrôle de sécurité par périmètre —
     * elle s'applique UNIFORMÉMENT, quel que soit l'utilisateur. Elle est
     * néanmoins appelée seulement APRÈS que le BL a été résolu et sa
     * Commande chargée : un identifiant de BL totalement inexistant continue
     * de recevoir le 404 habituel avant même d'atteindre ce contrôle.
     */
    private function refuserSiCommandeNonAlc(Commande $commande): void
    {
        if ('ALC' !== $commande->getType()) {
            throw $this->createAccessDeniedException(sprintf(
                "La modification et l'annulation d'un bon de livraison ne sont pas encore disponibles pour ce type de vente (%s). "
                .'Cette fonctionnalité est réservée aux livraisons issues d\'un bon de commande (Cas 1) pour le moment.',
                (string) $commande->getType(),
            ));
        }
    }

    /**
     * @return list<LigneBonLivraisonCommande>
     */
    private function extraireLignes(Request $request): array
    {
        $lignesBrutes = $request->request->all('lignes');

        $lignes = [];
        foreach ($lignesBrutes as $ligneBrute) {
            $idProduit = is_array($ligneBrute) ? (string) ($ligneBrute['id_produit'] ?? '') : '';
            $quantite = is_array($ligneBrute) ? (string) ($ligneBrute['quantite'] ?? '') : '';

            // Ligne à quantité vide/nulle : ignorée dès l'extraction (même
            // filtrage silencieux que RG-VTE-25 côté use case — double
            // filet, mais le use case reste la SEULE source de vérité pour
            // le refus "aucune ligne exploitable", pas ce contrôleur).
            if ('' === $idProduit || '' === $quantite) {
                continue;
            }

            $lignes[] = new LigneBonLivraisonCommande(idProduit: $idProduit, quantite: $quantite);
        }

        return $lignes;
    }

    private function valeurOuNull(Request $request, string $champ): ?string
    {
        $valeur = $request->request->get($champ);

        return null === $valeur || '' === $valeur ? null : (string) $valeur;
    }

    /**
     * Même patron que `CommandeController::dateOuNull()` (M4 Tâche 2) : un
     * `<input type="date">` vide ou mal formé donne `null`, à charge de
     * `Assert\NotBlank` (sur `ValiderBonLivraisonCommande::$dateLivraison`)
     * de produire le refus — pas une erreur 500 sur un format inattendu.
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
