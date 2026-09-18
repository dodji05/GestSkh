<?php

declare(strict_types=1);

namespace App\Controller\Vente;

use App\Application\Command\LigneVenteDirecteCommande;
use App\Application\Command\ValiderVenteDirecteCommande;
use App\Application\UseCase\ValiderVenteDirecteUseCase;
use App\Domain\Entity\Produit;
use App\Domain\Entity\User;
use App\Domain\Exception\ClientObligatoireException;
use App\Domain\Exception\LigneRequiseException;
use App\Domain\Exception\NumeroBonLivraisonExistantException;
use App\Domain\Exception\ProduitMagasinIncompatibleException;
use App\Domain\Exception\QuantiteInvalideException;
use App\Domain\Exception\StockInsuffisantException;
use App\Domain\Service\PerimetreMagasinResolver;
use App\Infrastructure\Repository\BonLivraisonRepository;
use App\Infrastructure\Repository\ClientRepository;
use App\Infrastructure\Repository\CommandeRepository;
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
 * UC-M4-02/03 (docs/Lot2/05_SFD) — vente directe (Cas 3, `VD`) : saisie
 * directe d'un bon de livraison, bon de commande auto-généré et
 * auto-régularisé dans le même geste (CLAUDE.md « Les trois workflows de
 * vente »). Fichier séparé de `CommandeController`/`BonLivraisonController` :
 * ce workflow a son propre menu (CLAUDE.md) et ne réutilise ni la résolution
 * d'une `Commande` existante (contrairement à `BonLivraisonController`, Cas
 * 1), ni la création d'une `Commande` sans stock (contrairement à
 * `CommandeController::nouveau()`, Cas 1) — un seul écran, un seul use case,
 * qui écrit les deux documents.
 *
 * Aucune logique métier ici (CLAUDE.md règle 3) : extraction des champs de
 * la requête, contrôle d'accès, cloisonnement en défense en profondeur et
 * rendu sont tout ce que ce contrôleur fait. Les règles RG-VTE (client/
 * lignes obligatoires, quantité, cohérence produit/magasin, unicité du n°
 * de BL, audits) sont toutes portées par `ValiderVenteDirecteUseCase`.
 *
 * `IsGranted` (attribut) volontairement PAS utilisé — même raison que
 * partout ailleurs dans ce module (enum backed → `TypeError`) :
 * `denyAccessUnlessGranted()` avec l'INSTANCE de l'enum.
 *
 * Permission `Permission::VENTE_DIRECTE` (déjà existante, câblée pour les
 * trois rôles ROLE_MAGASINIER/ROLE_SECRETAIRE/ROLE_ADMIN dans
 * `PermissionVoter`) — décision #7 du brief : utilisée telle quelle, aucune
 * permission créée.
 *
 * Cloisonnement (défense en profondeur, décision #4 du rapport de Tâche 2
 * du sous-lot ①) : un produit soumis (via une requête forgée) hors du
 * périmètre magasin de l'utilisateur non-admin est refusé
 * (`createAccessDeniedException()`, 403) AVANT tout appel au use case.
 *
 * Fix I-1 (revue finale whole-branch du sous-lot ②) : à la différence du
 * Cas 1 où mouvementer le stock passe TOUJOURS par une `Commande` déjà
 * visible dans le périmètre de l'utilisateur
 * (`BonLivraisonController::preparer()` → `CommandeRepository::estVisiblePar()`),
 * la vente directe crée le document ET mouvemente le stock dans le même
 * geste — lever TOTALEMENT ce contrôle quand `commun` est coché
 * permettrait donc à un magasinier non-admin de décrémenter le stock d'un
 * magasin qu'il ne voit même pas, sur un document qu'il ne reverra jamais
 * après coup (`estVisiblePar()` renverrait `false`, aucune de ses lignes
 * n'étant dans son périmètre). Décision actée avec le porteur de projet :
 * quand `commun` EST coché ET que l'utilisateur n'est PAS administrateur,
 * RG-VTE-04 (portée par le use case) autorise toujours le mélange de
 * produits des deux magasins, MAIS au moins une ligne doit porter un
 * produit du périmètre de l'utilisateur — sinon refus 403, même famille de
 * contrôle que le cas `!$commun` ci-dessous.
 */
final class VenteDirecteController extends AbstractController
{
    /**
     * Nombre de lignes vierges affichées par défaut — même décision que
     * `CommandeController::NOMBRE_LIGNES_FORMULAIRE` (M3/M4) : formulaire
     * simple à nombre fixe de lignes, pas d'ajout dynamique JS.
     */
    private const NOMBRE_LIGNES_FORMULAIRE = 10;

    /**
     * Taille de page fixe — même valeur et même raisonnement que
     * `RechercheVenteController::TAILLE_PAGE`/`CommandeController::TAILLE_PAGE`.
     */
    private const TAILLE_PAGE = 50;

    /**
     * Réorganisation menu (2026-08-23) : le menu « Vente directe » redirige
     * désormais vers cette liste plutôt que directement vers le formulaire
     * — le bouton « Nouveau » de la vue mène à `vente_directe_nouveau`.
     * Réutilise `CommandeRepository::listerToutesVisiblesPar()` (déjà
     * écrite pour la liste de gestion des BC), filtrée sur `VD` uniquement.
     *
     * Pagination (demande du porteur de projet, 2026-08-27) : même patron
     * que `CommandeController::liste()`/`RechercheVenteController::liste()`
     * — `?page=`, taille fixe, `self::TAILLE_PAGE + 1` lignes demandées pour
     * détecter une page suivante sans `COUNT()` séparé.
     */
    #[Route('/vente-directe', name: 'vente_directe_liste', methods: ['GET'])]
    public function liste(
        Request $request,
        CommandeRepository $commandeRepository,
        BonLivraisonRepository $bonLivraisonRepository,
        PerimetreMagasinResolver $perimetreMagasinResolver,
    ): Response {
        $this->denyAccessUnlessGranted(Permission::VENTE_DIRECTE);

        /** @var User $utilisateur */
        $utilisateur = $this->getUser();
        $perimetre = $perimetreMagasinResolver->pour($utilisateur);

        $filtreDateDebut = (string) $request->query->get('date_debut', '');
        $filtreDateFin = (string) $request->query->get('date_fin', '');
        $dateDebut = $this->parseDateDebutDeJournee($filtreDateDebut);
        $dateFin = $this->parseFinDeJournee($filtreDateFin);

        $nombreTotal = $commandeRepository->compterVisiblesPar($perimetre, ['VD'], $dateDebut, $dateFin);
        $nombrePages = max(1, (int) ceil($nombreTotal / self::TAILLE_PAGE));
        $page = min($nombrePages, max(1, (int) $request->query->get('page', '1')));
        $offset = ($page - 1) * self::TAILLE_PAGE;

        $commandes = $commandeRepository->listerToutesVisiblesPar(
            $perimetre,
            ['VD'],
            limite: self::TAILLE_PAGE,
            offset: $offset,
            dateDebut: $dateDebut,
            dateFin: $dateFin,
        );

        // Modifier/Supprimer le BL directement depuis cette liste (demande
        // du porteur de projet, 18/09/2026) : chaque commande VD a AU PLUS
        // UN bon de livraison vivant (annuler un BL VD supprime son BC en
        // cascade, voir BonLivraisonRepository::trouverParCommandes()) — 1
        // requête batchée pour toute la page, pas de N+1.
        $bonsLivraisonParCommande = $bonLivraisonRepository->trouverParCommandes($commandes);

        return $this->render('vente/vente-directe/liste.html.twig', [
            'commandes' => $commandes,
            'bonsLivraisonParCommande' => $bonsLivraisonParCommande,
            'page' => $page,
            'nombrePages' => $nombrePages,
            'filtreDateDebut' => $filtreDateDebut,
            'filtreDateFin' => $filtreDateFin,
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

    #[Route('/vente-directe/nouveau', name: 'vente_directe_nouveau', methods: ['GET', 'POST'])]
    public function nouveau(
        Request $request,
        ValidatorInterface $validator,
        ValiderVenteDirecteUseCase $useCase,
        ProduitRepository $produitRepository,
        StockRepository $stockRepository,
        ClientRepository $clientRepository,
        PerimetreMagasinResolver $perimetreMagasinResolver,
    ): Response {
        $this->denyAccessUnlessGranted(Permission::VENTE_DIRECTE);

        /** @var User $utilisateur */
        $utilisateur = $this->getUser();
        $perimetre = $perimetreMagasinResolver->pour($utilisateur);

        $erreurs = [];
        $donnees = null;

        // Même patron que `CommandeController::nouveau()` (fix I-1/I-2,
        // revue finale sous-lot ①) : source UNIQUE de l'état de la case
        // `commun` pour ce rendu — POST sur soumission, query string sinon.
        $communSelectionne = $request->isMethod('POST')
            ? '1' === (string) $request->request->get('commun', '')
            : '1' === (string) $request->query->get('commun', '');

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('vente-directe', (string) $request->request->get('_csrf_token'))) {
                throw $this->createAccessDeniedException('Jeton CSRF invalide.');
            }

            $lignes = $this->extraireLignes($request);
            $commun = $communSelectionne;

            // Cloisonnement (défense en profondeur, décision #4, fix I-1) :
            // voir docblock de la classe. Boucle UNIQUE, adaptée au lieu de
            // dupliquée : quand `!$commun`, comportement inchangé (refus dès
            // la première ligne hors périmètre) ; quand `$commun`, aucun
            // refus ligne à ligne mais au moins une ligne DOIT être dans le
            // périmètre, sinon refus après la boucle.
            if (!$perimetre->estAdministrateur) {
                $auMoinsUneLigneDansPerimetre = false;

                foreach ($lignes as $ligne) {
                    $produit = $produitRepository->find($ligne->idProduit);

                    $ligneDansPerimetre = $produit instanceof Produit
                        && null !== $produit->getMagasin()
                        && $perimetre->peutVoirMagasin((string) $produit->getMagasin()->getIdMagasin());

                    if ($ligneDansPerimetre) {
                        $auMoinsUneLigneDansPerimetre = true;
                    } elseif (!$commun) {
                        throw $this->createAccessDeniedException('Produit hors périmètre.');
                    }
                }

                if ($commun && !$auMoinsUneLigneDansPerimetre) {
                    throw $this->createAccessDeniedException('Produit hors périmètre.');
                }
            }

            $donnees = new ValiderVenteDirecteCommande(
                idClient: $this->valeurOuNull($request, 'id_client'),
                commun: $commun,
                numBonLivraison: $this->valeurOuNull($request, 'num_bon_livraison'),
                numFacture: $this->valeurOuNull($request, 'num_facture'),
                dateLivraison: $this->dateOuNull($request, 'date_livraison'),
                lignes: $lignes,
            );

            // Seule la contrainte de forme `Assert\NotBlank`/`Assert\Length`
            // sur `numBonLivraison` est vérifiée ici — RG-VTE-01/02/04/22
            // restent portées par le use case (CLAUDE.md règle 3), même
            // patron que `CommandeController::nouveau()`/`BonLivraisonController::preparer()`.
            $erreurs = $this->extraireMessages($validator->validate($donnees));

            if ([] === $erreurs) {
                try {
                    $resultat = $useCase->execute($donnees, $utilisateur->getUserIdentifier());

                    $this->addFlash('success', 'Vente directe enregistrée.');

                    return $this->redirectToRoute('bon_livraison_resume', ['id' => $resultat->bonLivraison->getIdBonLivraison()]);
                } catch (
                    ClientObligatoireException|
                    LigneRequiseException|
                    QuantiteInvalideException|
                    ProduitMagasinIncompatibleException|
                    NumeroBonLivraisonExistantException|
                    StockInsuffisantException $exception
                ) {
                    $erreurs = [$exception->getMessage()];
                }
            }
        }

        // Dette de tests, priorité #7 : même patron que
        // `CommandeController::nouveau()` (RG-VTE-10) — sur un POST refusé,
        // `$donnees` (le DTO soumis) porte la saisie de l'utilisateur pour
        // les lignes et le client ; sans cette normalisation, le tableau de
        // lignes et le nom du client disparaissaient au réaffichage.
        $lignesInitiales = null !== $donnees
            ? array_map(
                static fn (LigneVenteDirecteCommande $ligne): array => [
                    'idProduit' => $ligne->idProduit,
                    'quantite' => (int) $ligne->quantite,
                ],
                $donnees->lignes,
            )
            : [];

        $produitsInitiauxParId = [];
        $stocksInitiauxParId = [];

        if ([] !== $lignesInitiales) {
            $produitsInitiaux = $produitRepository->trouverParIdentifiants(array_column($lignesInitiales, 'idProduit'));

            foreach ($produitsInitiaux as $produitInitial) {
                $produitsInitiauxParId[(string) $produitInitial->getIdProduit()] = $produitInitial;
            }

            $stocksInitiauxParId = $stockRepository->trouverQuantitesParProduits($produitsInitiaux);
        }

        $nomClientInitial = null;

        if (null !== $donnees && null !== $donnees->idClient) {
            $clientInitial = $clientRepository->find($donnees->idClient);
            $nomClientInitial = $clientInitial?->getNom();
        }

        return $this->render('vente/vente-directe/formulaire.html.twig', [
            'donnees' => $donnees,
            'erreurs' => $erreurs,
            'nombreLignes' => self::NOMBRE_LIGNES_FORMULAIRE,
            'lignesInitiales' => $lignesInitiales,
            'produitsInitiauxParId' => $produitsInitiauxParId,
            'stocksInitiauxParId' => $stocksInitiauxParId,
            'nomClientInitial' => $nomClientInitial,
        ]);
    }

    /**
     * @return list<LigneVenteDirecteCommande>
     */
    private function extraireLignes(Request $request): array
    {
        $lignesBrutes = $request->request->all('lignes');

        $lignes = [];
        foreach ($lignesBrutes as $ligneBrute) {
            $idProduit = is_array($ligneBrute) ? (string) ($ligneBrute['id_produit'] ?? '') : '';
            $quantite = is_array($ligneBrute) ? (string) ($ligneBrute['quantite'] ?? '') : '';

            // Ligne vierge (formulaire à nombre fixe de lignes) : ignorée
            // silencieusement, même patron que `CommandeController`.
            if ('' === $idProduit || '' === $quantite) {
                continue;
            }

            $lignes[] = new LigneVenteDirecteCommande(idProduit: $idProduit, quantite: $quantite);
        }

        return $lignes;
    }

    private function valeurOuNull(Request $request, string $champ): ?string
    {
        $valeur = $request->request->get($champ);

        return null === $valeur || '' === $valeur ? null : (string) $valeur;
    }

    /**
     * Même patron que `CommandeController::dateOuNull()`/`BonLivraisonController::dateOuNull()`/
     * `LivraisonSansBonCommandeController::dateOuNull()` (M4 Tâche 2/3) : un
     * `<input type="date">` vide ou mal formé donne `null`, à charge de
     * `Assert\NotBlank` (sur `ValiderVenteDirecteCommande::$dateLivraison`)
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
