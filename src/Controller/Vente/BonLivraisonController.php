<?php

declare(strict_types=1);

namespace App\Controller\Vente;

use App\Application\Command\LigneBonLivraisonCommande;
use App\Application\Command\MettreAJourFactureBonLivraisonCommande;
use App\Application\Command\ValiderBonLivraisonCommande;
use App\Application\UseCase\MettreAJourFactureBonLivraisonUseCase;
use App\Application\UseCase\ModifierAnnulerBonLivraisonUseCase;
use App\Application\UseCase\ModifierAnnulerLignesBonLivraisonCommunesUseCase;
use App\Application\UseCase\PreparerBonLivraisonUseCase;
use App\Application\UseCase\ValiderBonLivraisonUseCase;
use App\Domain\Entity\BonLivraison;
use App\Domain\Entity\Commande;
use App\Domain\Entity\LigneBL;
use App\Domain\Entity\Produit;
use App\Domain\Entity\User;
use App\Domain\Exception\ClientObligatoireException;
use App\Domain\Exception\LigneRequiseException;
use App\Domain\Exception\NumeroBonLivraisonExistantException;
use App\Domain\Exception\NumeroFactureDejaRenseigneException;
use App\Domain\Exception\ProduitMagasinIncompatibleException;
use App\Domain\Exception\QuantiteLivreeExcedentaireException;
use App\Domain\Exception\StockInsuffisantException;
use App\Domain\Service\PerimetreMagasinResolver;
use App\Infrastructure\Repository\BonLivraisonRepository;
use App\Infrastructure\Repository\ClientRepository;
use App\Infrastructure\Repository\CommandeRepository;
use App\Infrastructure\Repository\LigneBLRepository;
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
    private const TAILLE_PAGE = 50;

    /**
     * Écran de gestion des bons de livraison (spec
     * 2026-08-29-ecran-gestion-bons-livraison-design.md §3) : liste
     * centralisée des BL des 3 cas de vente, filtre par date de livraison,
     * pagination — même patron que `CommandeController::liste()`/
     * `listeParEtat()`.
     */
    #[Route('/bons-livraison', name: 'bon_livraison_liste', methods: ['GET'])]
    public function liste(
        Request $request,
        BonLivraisonRepository $bonLivraisonRepository,
        PerimetreMagasinResolver $perimetreMagasinResolver,
    ): Response {
        $this->denyAccessUnlessGranted(Permission::CONSULTER_DOCUMENTS_VENTE);

        /** @var User $utilisateur */
        $utilisateur = $this->getUser();
        $perimetre = $perimetreMagasinResolver->pour($utilisateur);

        $filtreDateDebut = (string) $request->query->get('date_debut', '');
        $filtreDateFin = (string) $request->query->get('date_fin', '');
        $dateDebutParsee = $this->parseDateDebutDeJournee($filtreDateDebut);
        $dateFinParsee = $this->parseFinDeJournee($filtreDateFin);

        $nombreTotal = $bonLivraisonRepository->compterVisiblesPar($perimetre, $dateDebutParsee, $dateFinParsee);
        $nombrePages = max(1, (int) ceil($nombreTotal / self::TAILLE_PAGE));
        $page = min($nombrePages, max(1, (int) $request->query->get('page', '1')));
        $offset = ($page - 1) * self::TAILLE_PAGE;

        $bonsLivraison = $bonLivraisonRepository->listerTousVisiblesPar(
            $perimetre,
            $dateDebutParsee,
            $dateFinParsee,
            limite: self::TAILLE_PAGE,
            offset: $offset,
        );

        // Bouton "Mettre à jour la facture" actif uniquement si NumFacture
        // absent — `null` ET chaîne vide/blanche traités identiquement
        // (spec §6, demande explicite du porteur de projet).
        $facturesAbsentes = [];
        foreach ($bonsLivraison as $bonLivraison) {
            $facturesAbsentes[(string) $bonLivraison->getIdBonLivraison()] = !$bonLivraison->aUnNumeroFacture();
        }

        return $this->render('vente/bons-livraison/liste.html.twig', [
            'bonsLivraison' => $bonsLivraison,
            'facturesAbsentes' => $facturesAbsentes,
            'page' => $page,
            'nombrePages' => $nombrePages,
            'filtreDateDebut' => $filtreDateDebut,
            'filtreDateFin' => $filtreDateFin,
        ]);
    }

    /**
     * Liste des BL sans numéro de facture (spec 2026-12-02-bl-sans-facture) :
     * lecture seule, filtres période/client/produit, même patron que `liste()`.
     * Le numéro de proforma est ignoré (seul `NumFacture` compte).
     */
    #[Route('/bons-livraison/sans-facture', name: 'bon_livraison_sans_facture', methods: ['GET'])]
    public function sansFacture(
        Request $request,
        BonLivraisonRepository $bonLivraisonRepository,
        ClientRepository $clientRepository,
        PerimetreMagasinResolver $perimetreMagasinResolver,
    ): Response {
        $this->denyAccessUnlessGranted(Permission::CONSULTER_DOCUMENTS_VENTE);

        /** @var User $utilisateur */
        $utilisateur = $this->getUser();
        $perimetre = $perimetreMagasinResolver->pour($utilisateur);

        $filtreDateDebut = (string) $request->query->get('date_debut', '');
        $filtreDateFin = (string) $request->query->get('date_fin', '');
        $dateDebutParsee = $this->parseDateDebutDeJournee($filtreDateDebut);
        $dateFinParsee = $this->parseFinDeJournee($filtreDateFin);

        // Client : identifiant numérique existant, sinon filtre ignoré.
        $filtreClientBrut = (string) $request->query->get('client', '');
        $clientFiltre = ctype_digit($filtreClientBrut) ? $clientRepository->find($filtreClientBrut) : null;
        $filtreIdClient = null !== $clientFiltre ? $filtreClientBrut : '';

        $filtreProduit = trim((string) $request->query->get('produit', ''));
        $produitFiltre = '' === $filtreProduit ? null : $filtreProduit;

        $nombreTotal = $bonLivraisonRepository->compterVisiblesPar(
            $perimetre,
            $dateDebutParsee,
            $dateFinParsee,
            client: $clientFiltre,
            produit: $produitFiltre,
            sansFacture: true,
        );
        $nombrePages = max(1, (int) ceil($nombreTotal / self::TAILLE_PAGE));
        $page = min($nombrePages, max(1, (int) $request->query->get('page', '1')));
        $offset = ($page - 1) * self::TAILLE_PAGE;

        $bonsLivraison = $bonLivraisonRepository->listerTousVisiblesPar(
            $perimetre,
            $dateDebutParsee,
            $dateFinParsee,
            limite: self::TAILLE_PAGE,
            offset: $offset,
            client: $clientFiltre,
            produit: $produitFiltre,
            sansFacture: true,
        );

        $facturesAbsentes = [];
        foreach ($bonsLivraison as $bonLivraison) {
            $facturesAbsentes[(string) $bonLivraison->getIdBonLivraison()] = !$bonLivraison->aUnNumeroFacture();
        }

        return $this->render('vente/bons-livraison/sans-facture.html.twig', [
            'bonsLivraison' => $bonsLivraison,
            'facturesAbsentes' => $facturesAbsentes,
            'clients' => $clientRepository->findBy([], ['nom' => 'ASC']),
            'page' => $page,
            'nombrePages' => $nombrePages,
            'filtreDateDebut' => $filtreDateDebut,
            'filtreDateFin' => $filtreDateFin,
            'filtreIdClient' => $filtreIdClient,
            'filtreProduit' => $filtreProduit,
        ]);
    }

    /**
     * Même patron que `CommandeController::parseDateDebutDeJournee()`.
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
     * Même patron que `CommandeController::parseFinDeJournee()`.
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
     * Mise à jour du numéro de facture (spec
     * 2026-08-29-ecran-gestion-bons-livraison-design.md §5.4) — écran
     * dédié, un seul champ, AUCUNE autre information modifiable. Même ordre
     * résolution/cloisonnement/permission que `modifier()`/`annuler()`.
     *
     * La garde métier (refus si `NumFacture` déjà renseigné) N'EST PAS
     * dupliquée ici (CLAUDE.md règle 3) : ce contrôleur se contente de
     * catcher `NumeroFactureDejaRenseigneException` levée par le use case et
     * de la transformer en flash + redirection.
     */
    #[Route('/bons-livraison/{id}/facture', name: 'bon_livraison_maj_facture', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function majFacture(
        string $id,
        Request $request,
        BonLivraisonRepository $bonLivraisonRepository,
        CommandeRepository $commandeRepository,
        LigneBLRepository $ligneBLRepository,
        MettreAJourFactureBonLivraisonUseCase $useCase,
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

        if (!$commandeRepository->estVisiblePar($commande, $perimetre)) {
            throw $this->createNotFoundException('Bon de livraison introuvable.');
        }

        $this->denyAccessUnlessGranted(Permission::MODIFIER_BL, $bonLivraison);

        $erreurs = [];

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('bon-livraison-maj-facture-'.$id, (string) $request->request->get('_csrf_token'))) {
                throw $this->createAccessDeniedException('Jeton CSRF invalide.');
            }

            $donnees = new MettreAJourFactureBonLivraisonCommande(
                numFacture: $this->valeurOuNull($request, 'num_facture'),
            );

            $erreurs = $this->extraireMessages($validator->validate($donnees));

            if ([] === $erreurs) {
                try {
                    $useCase->execute($bonLivraison, (string) $donnees->numFacture, $utilisateur->getUserIdentifier());

                    $this->addFlash('success', 'Numéro de facture mis à jour.');

                    return $this->redirectToRoute('bon_livraison_liste');
                } catch (NumeroFactureDejaRenseigneException $exception) {
                    $this->addFlash('warning', $exception->getMessage());

                    return $this->redirectToRoute('bon_livraison_liste');
                }
            }
        }

        // Refus GET direct si la facture est déjà renseignée (le bouton est
        // déjà désactivé côté liste, mais un accès direct par URL doit être
        // refusé tout pareil — même garde que le use case, appliquée ici
        // uniquement pour éviter d'afficher un formulaire inutile ; la
        // garde AUTORITATIVE reste dans le use case, jamais dupliquée en
        // logique de refus ici).
        if ($request->isMethod('GET') && $bonLivraison->aUnNumeroFacture()) {
            $this->addFlash('warning', NumeroFactureDejaRenseigneException::pourBonLivraison((string) $bonLivraison->getNumBonLivraison())->getMessage());

            return $this->redirectToRoute('bon_livraison_liste');
        }

        // Affichage en lecture seule du BL (demande du porteur de projet,
        // 2026-08-29) : mêmes lignes que celles listées par `annuler()`
        // (`LigneBLRepository::trouverParBonLivraison()`) — aucun champ
        // éditable ajouté, ce contrôleur reste à un seul champ de saisie
        // (le numéro de facture).
        $lignes = $ligneBLRepository->trouverParBonLivraison($bonLivraison);

        return $this->render('vente/bons-livraison/maj-facture.html.twig', [
            'bonLivraison' => $bonLivraison,
            'lignes' => $lignes,
            'erreurs' => $erreurs,
        ]);
    }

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
                    $resultatValidation = $validerUseCase->execute($commande, $donnees, $utilisateur->getUserIdentifier());

                    $this->addFlash('success', 'Bon de livraison validé.');

                    return $this->redirectToRoute('bon_livraison_resume', ['id' => $resultatValidation->bonLivraison->getIdBonLivraison()]);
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
     * Écran de résumé après soumission d'un BL (Cas 1/2/3, spec
     * 2026-08-27-ecran-resume-bl-design.md §2) — remplace les redirections
     * directes vers `commande_livrables`/le formulaire vidé. Même
     * résolution/cloisonnement que `modifier()`/`annuler()` (404 générique
     * hors périmètre), permission `Permission::VALIDER_BL` — suite
     * immédiate d'une validation, les boutons Modifier/Supprimer
     * re-vérifient `MODIFIER_BL`/`ANNULER_BL` séparément au clic.
     *
     * Quantité commandée par ligne (colonne ajoutée à la demande du porteur
     * de projet, 2026-08-27) : `LigneCdeRepository::quantiteCommandeeParProduit()`
     * par produit de la ligne — pour Cas 2/3, la `LigneCde` reflète
     * toujours la `LigneBL` (cascade), la colonne affiche donc la même
     * valeur que « quantité livrée » ; pour Cas 1, elle peut différer (BC
     * livré partiellement/en plusieurs fois).
     */
    #[Route('/bons-livraison/{id}/resume', name: 'bon_livraison_resume', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function resume(
        string $id,
        BonLivraisonRepository $bonLivraisonRepository,
        CommandeRepository $commandeRepository,
        LigneBLRepository $ligneBLRepository,
        LigneCdeRepository $ligneCdeRepository,
        PerimetreMagasinResolver $perimetreMagasinResolver,
    ): Response {
        $this->denyAccessUnlessGranted(Permission::VALIDER_BL);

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

        if (!$commandeRepository->estVisiblePar($commande, $perimetre)) {
            throw $this->createNotFoundException('Bon de livraison introuvable.');
        }

        $lignes = $ligneBLRepository->trouverParBonLivraison($bonLivraison);

        $quantitesCommandees = [];
        foreach ($lignes as $ligne) {
            $produit = $ligne->getProduit();

            if ($produit instanceof Produit) {
                $quantitesCommandees[(string) $produit->getIdProduit()] = $ligneCdeRepository->quantiteCommandeeParProduit($commande, $produit);
            }
        }

        return $this->render('vente/bons-livraison/resume.html.twig', [
            'bonLivraison' => $bonLivraison,
            'lignes' => $lignes,
            'quantitesCommandees' => $quantitesCommandees,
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
     * **Docblock corrigé (fix Important #3, revue finale whole-branch)** —
     * une version antérieure de ce paragraphe affirmait qu'aucune route
     * « afficher » dédiée à un `BonLivraison` n'existait dans ce module :
     * faux depuis la Tâche 9 (`resume()`, route `bon_livraison_resume`,
     * ci-dessus). Succès de la branche ligne à ligne : redirige vers
     * `bon_livraison_resume` avec l'id du BL modifié (en-tête jamais
     * recréé par ce mécanisme). Succès de la branche document entier :
     * redirige vers `bon_livraison_resume` avec l'id du NOUVEAU BL recréé
     * (`$resultat->nouveauBonLivraison`, jamais `null` sur ce chemin — voir
     * fix Important #2).
     *
     * **Restriction ALC-only LEVÉE** (spec 2026-08-27-ecran-resume-bl-design.md
     * §3) : la cascade Commande (suppression/resync du BC auto-généré, Cas
     * 2 SBC non régularisé/Cas 3 VD) est désormais portée par
     * `ModifierAnnulerBonLivraisonUseCase`/
     * `ModifierAnnulerLignesBonLivraisonCommunesUseCase` eux-mêmes
     * (`Commande::estAutoGenereeModifiable()`) — ce contrôleur n'a plus
     * besoin de connaître le type de la commande pour refuser l'accès.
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
        StockRepository $stockRepository,
        ClientRepository $clientRepository,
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

        // Cloisonnement : un utilisateur hors périmètre ne doit jamais
        // recevoir la moindre information sur ce document — `estVisiblePar()`
        // reste donc le tout premier filtre, toujours un 404 générique.
        if (!$commandeRepository->estVisiblePar($commande, $perimetre)) {
            throw $this->createNotFoundException('Bon de livraison introuvable.');
        }

        $this->denyAccessUnlessGranted(Permission::MODIFIER_BL, $bonLivraison);

        $ligneALigne = true === $bonLivraison->isCommun() && !$perimetre->estAdministrateur;

        $erreurs = [];

        // `$donnees`/`$nouvelIdClient` (branche document-entier uniquement —
        // le mécanisme ligne-à-ligne ne recrée jamais l'en-tête, ces champs
        // n'y ont donc pas de sens) doivent survivre à un POST refusé pour
        // repasser au template ce que l'utilisateur vient de saisir — même
        // patron que `preparer()`.
        $donnees = null;
        $nouvelIdClient = null;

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
                        $resultatLignes = $useCaseLignes->execute($bonLivraison, $perimetre, $lignes, $utilisateur->getUserIdentifier());

                        $this->addFlash('success', 'Bon de livraison modifié.');

                        // Fix Important #2 (revue finale whole-branch) :
                        // `commande_livrables` ne liste QUE les commandes
                        // Cas 1 (ALC) — cul-de-sac pour un BL Cas 2/3.
                        // `$resultatLignes->bonLivraison` porte TOUJOURS
                        // l'en-tête (jamais recréé/supprimé par ce use case,
                        // voir son docblock), redirige donc systématiquement
                        // vers l'écran de résumé (Tâche 9).
                        return $this->redirectToRoute('bon_livraison_resume', ['id' => $resultatLignes->bonLivraison->getIdBonLivraison()]);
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
                // Le template rend ce champ en lecture seule, mais on ne
                // fait jamais confiance au client : même un POST forgé avec
                // un autre `num_bon_livraison` est ignoré.
                //
                // `numFacture`/`numProforma`/`dateLivraison`/client
                // MODIFIABLES (demande du porteur de projet, 2026-08-27,
                // revient sur le choix précédent de les reporter tels
                // quels) : lus depuis le POST comme n'importe quel champ de
                // formulaire, plus de repli automatique sur les valeurs de
                // `$bonLivraison` — `Assert\NotBlank` sur `dateLivraison`
                // refuse proprement une soumission sans date, exactement
                // comme sur le formulaire de préparation initiale
                // (`preparer()`).
                $donnees = new ValiderBonLivraisonCommande(
                    idCommande: $commande->getIdCommande(),
                    numBonLivraison: $bonLivraison->getNumBonLivraison(),
                    numFacture: $this->valeurOuNull($request, 'num_facture'),
                    numProforma: $this->valeurOuNull($request, 'num_proforma'),
                    dateLivraison: $this->dateOuNull($request, 'date_livraison'),
                    lignes: $lignes,
                );

                $nouvelIdClient = $this->valeurOuNull($request, 'id_client');

                $erreurs = $this->extraireMessages($validator->validate($donnees));

                if ([] === $erreurs) {
                    try {
                        $resultat = $useCase->execute($bonLivraison, $donnees, $utilisateur->getUserIdentifier(), $nouvelIdClient);

                        $this->addFlash('success', 'Bon de livraison modifié.');

                        // Fix Important #2 (revue finale whole-branch) :
                        // `commande_livrables` ne liste QUE les commandes
                        // Cas 1 (ALC) — cul-de-sac pour un BL Cas 2/3.
                        // `$resultat->nouveauBonLivraison` n'est jamais
                        // `null` sur ce chemin de succès (T13, `$donnees`
                        // n'est pas `null` ici) — la garde ci-dessous ne fait
                        // que satisfaire le typage nullable de
                        // `ModifierAnnulerBonLivraisonResultat` (partagé avec
                        // T14, où il l'est réellement). Redirige vers
                        // l'écran de résumé (Tâche 9) avec le NOUVEAU BL
                        // recréé.
                        if (!$resultat->nouveauBonLivraison instanceof BonLivraison) {
                            throw new \LogicException('Bon de livraison recréé introuvable après modification : anomalie.');
                        }

                        return $this->redirectToRoute('bon_livraison_resume', ['id' => $resultat->nouveauBonLivraison->getIdBonLivraison()]);
                    } catch (
                        LigneRequiseException|
                        QuantiteLivreeExcedentaireException|
                        NumeroBonLivraisonExistantException|
                        ProduitMagasinIncompatibleException|
                        StockInsuffisantException|
                        ClientObligatoireException $exception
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

        // Formulaire aligné sur les formulaires d'ajout (demande du porteur
        // de projet, 2026-08-27) : réutilise `_tableau_lignes_produits.html.twig`
        // (recherche produit par autocomplete, `/api/vente/produits/recherche`
        // — déjà filtrée par périmètre magasin côté serveur, compatible telle
        // quelle avec les deux modes document-entier/ligne-à-ligne) plutôt que
        // le menu déroulant + lignes fixes précédent. `produitsInitiaux`/
        // `stocksInitiaux` permettent au tableau d'afficher référence/libellé/
        // stock des lignes déjà existantes sans un aller-retour autocomplete.
        $lignesInitiales = array_map(
            static fn (LigneBL $ligne): array => [
                'idProduit' => (string) $ligne->getProduit()?->getIdProduit(),
                'quantite' => $ligne->getQuantite(),
            ],
            $lignesExistantes,
        );

        $produitsLignes = array_filter(array_map(
            static fn (LigneBL $ligne): ?Produit => $ligne->getProduit(),
            $lignesExistantes,
        ));

        $produitsInitiaux = [];
        foreach ($produitsLignes as $produit) {
            $produitsInitiaux[(string) $produit->getIdProduit()] = $produit;
        }

        $stocksInitiaux = $stockRepository->trouverQuantitesParProduits($produitsLignes);

        // Client/facture/proforma/date modifiables (demande du porteur de
        // projet, 2026-08-27), document-entier seulement — même patron de
        // réaffichage que `CommandeController` (modification de BC) :
        // `$nouvelIdClient` (soumission refusée) prime sur le client actuel
        // de la commande, dont le nom est retrouvé pour préremplir le champ
        // de recherche (`_champ_recherche_client.html.twig`).
        $idClientAffiche = $nouvelIdClient ?? $commande->getClient()?->getIdClient();
        $nomClientAffiche = '';
        if (null !== $idClientAffiche) {
            $clientAffiche = $nouvelIdClient
                ? $clientRepository->find($nouvelIdClient)
                : $commande->getClient();
            $nomClientAffiche = $clientAffiche?->getNom() ?? '';
        }

        return $this->render('vente/bons-livraison/modifier.html.twig', [
            'bonLivraison' => $bonLivraison,
            'ligneALigne' => $ligneALigne,
            'erreurs' => $erreurs,
            'lignesInitiales' => $lignesInitiales,
            'produitsInitiaux' => $produitsInitiaux,
            'stocksInitiaux' => $stocksInitiaux,
            'donnees' => $donnees,
            'idClientInitial' => $idClientAffiche,
            'nomClientInitial' => $nomClientAffiche,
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
     * **Redirection post-succès (fix Important #2, revue finale
     * whole-branch)** : contrairement à `modifier()`, le BL n'existe PLUS
     * après une annulation document entier — `bon_livraison_resume` n'est
     * donc pas utilisable dans cette branche. Redirige vers la route
     * d'entrée adaptée au `type` de la commande (même patron que le bouton
     * « Nouveau » de `resume.html.twig`) : `livraison_sans_bc_nouveau`
     * (SBC), `vente_directe_nouveau` (VD), `commande_livrables` sinon
     * (ALC). La branche ligne à ligne (annulation PARTIELLE), elle, laisse
     * le BL survivre : redirige vers `bon_livraison_resume` comme
     * `modifier()`.
     *
     * **Restriction ALC-only LEVÉE** (spec 2026-08-27-ecran-resume-bl-design.md
     * §3) : la cascade Commande (suppression/resync du BC auto-généré, Cas
     * 2 SBC non régularisé/Cas 3 VD) est désormais portée par
     * `ModifierAnnulerBonLivraisonUseCase`/
     * `ModifierAnnulerLignesBonLivraisonCommunesUseCase` eux-mêmes
     * (`Commande::estAutoGenereeModifiable()`) — ce contrôleur n'a plus
     * besoin de connaître le type de la commande pour refuser l'accès.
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

        // Cloisonnement — même correctif et même raison que `modifier()`
        // (voir son commentaire).
        if (!$commandeRepository->estVisiblePar($commande, $perimetre)) {
            throw $this->createNotFoundException('Bon de livraison introuvable.');
        }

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

            // Fix Important #2 (revue finale whole-branch) :
            // `commande_livrables` ne liste QUE les commandes Cas 1 (ALC) —
            // cul-de-sac pour un BL Cas 2/3.
            if ($ligneALigne) {
                // Annulation PARTIELLE (ligne à ligne) : le BL survit
                // toujours (en-tête jamais supprimé par ce use case) —
                // redirige vers l'écran de résumé (Tâche 9) avec son id.
                $resultatLignes = $useCaseLignes->execute($bonLivraison, $perimetre, [], $utilisateur->getUserIdentifier());

                $this->addFlash('success', 'Bon de livraison annulé.');

                return $this->redirectToRoute('bon_livraison_resume', ['id' => $resultatLignes->bonLivraison->getIdBonLivraison()]);
            }

            // Annulation document entier (T14) : le BL vient d'être
            // supprimé physiquement — `bon_livraison_resume` n'est donc pas
            // utilisable ici. Même patron que le bouton « Nouveau » de
            // `resume.html.twig` : redirige vers la route d'entrée adaptée
            // au TYPE de la commande, lue AVANT l'appel au use case (`$commande`
            // résolue en tout début de méthode — l'annulation document
            // entier ne supprime la Commande en cascade que pour un BC
            // auto-généré non régularisé, ce qui ne change pas son `type`).
            $useCase->execute($bonLivraison, null, $utilisateur->getUserIdentifier());

            $this->addFlash('success', 'Bon de livraison annulé.');

            return match ($commande->getType()) {
                'SBC' => $this->redirectToRoute('livraison_sans_bc_nouveau'),
                'VD' => $this->redirectToRoute('vente_directe_nouveau'),
                default => $this->redirectToRoute('commande_livrables'),
            };
        }

        return $this->render('vente/bons-livraison/annuler.html.twig', [
            'bonLivraison' => $bonLivraison,
            'ligneALigne' => $ligneALigne,
            'lignesExistantes' => $lignesExistantes,
        ]);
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
