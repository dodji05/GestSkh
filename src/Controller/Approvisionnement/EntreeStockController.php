<?php

declare(strict_types=1);

namespace App\Controller\Approvisionnement;

use App\Application\Command\LigneEntreeStockCommande;
use App\Application\Command\SaisirEntreeStockCommande;
use App\Application\UseCase\ModifierAnnulerEntreeStockUseCase;
use App\Application\UseCase\SaisirEntreeStockUseCase;
use App\Domain\Entity\EntreeStock;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\User;
use App\Domain\Exception\AnnulationEntreeImpossibleException;
use App\Domain\Exception\FournisseurIntrouvableException;
use App\Domain\Exception\LigneRequiseException;
use App\Domain\Exception\MagasinObligatoireException;
use App\Domain\Exception\ProduitMagasinIncompatibleException;
use App\Domain\Exception\QuantiteInvalideException;
use App\Domain\Exception\RefLivraisonDejaUtiliseeException;
use App\Domain\Service\PerimetreMagasin;
use App\Domain\Service\PerimetreMagasinResolver;
use App\Infrastructure\Repository\EntreeStockRepository;
use App\Infrastructure\Repository\FournisseurRepository;
use App\Infrastructure\Repository\LigneEntreStockRepository;
use App\Infrastructure\Repository\MagasinRepository;
use App\Infrastructure\Repository\ProduitRepository;
use App\Infrastructure\Repository\StockRepository;
use App\Infrastructure\Security\Permission;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * UC-M3-01 — saisie d'une entrée de stock. Premier contrôleur du module M3,
 * premier consommateur réel de `Permission::SAISIR_ENTREE_STOCK` en dehors
 * des tests de `PermissionVoter`.
 *
 * Aucune logique métier ici (CLAUDE.md règle 3) : validation de forme
 * (`Assert`), extraction des champs de la requête et rendu sont tout ce que
 * ce contrôleur fait. Les règles RG-APP (magasin obligatoire, unicité de la
 * référence de livraison, agrégation des lignes, cohérence produit/magasin,
 * mouvements de stock, audit) sont toutes portées par
 * `SaisirEntreeStockUseCase`.
 *
 * `IsGranted` (attribut) n'est PAS utilisé : même raison que
 * `ProduitController` (son docblock détaille le `TypeError` que provoquerait
 * `Permission`, un enum backed, passé à l'attribut). `denyAccessUnlessGranted()`
 * avec l'INSTANCE de l'enum est l'usage réel attendu.
 *
 * Tâche 4 (UC-M3-03, historique) a aussi câblé `PerimetreMagasinResolver`
 * (M1/M2) RÉTROACTIVEMENT sur les quatre actions déjà en place
 * (`formulaire`, `afficher`, `annuler`, `modifier`) : la revue de la Tâche 3
 * avait confirmé qu'aucun cloisonnement par magasin n'était câblé nulle part
 * dans ce contrôleur (gap déjà présent depuis la Tâche 2). `verifierPerimetre()`
 * applique le patron IDOR de `ProduitController::formulaire()` (finding I-1,
 * revue finale M2) sur les trois accès directs par identifiant ;
 * `magasinsVisiblesPar()` restreint les sélecteurs de magasin (`formulaire()`,
 * `historique()`) au même patron que `ProduitRepository::listerVisiblesPar()`.
 */
final class EntreeStockController extends AbstractController
{
    /**
     * Taille de page de l'écran d'historique — même valeur que
     * `ProduitController::TAILLE_PAGE` (aucune raison métier d'en avoir une
     * différente), nommée séparément pour ne pas coupler les deux écrans.
     */
    private const TAILLE_PAGE_HISTORIQUE = 50;

    /**
     * Recherche produit du formulaire de saisie/modification d'une entrée
     * (même autocomplétion que les écrans de vente), TOUJOURS restreinte au
     * magasin de l'entrée : `id_magasin` est obligatoire et doit être dans le
     * périmètre de l'utilisateur (sinon 403, jamais de résultat hors magasin).
     */
    #[Route('/api/approvisionnement/produits/recherche', name: 'entree_stock_recherche_produits', methods: ['GET'])]
    public function rechercherProduits(
        Request $request,
        ProduitRepository $produitRepository,
        StockRepository $stockRepository,
        PerimetreMagasinResolver $perimetreMagasinResolver,
    ): JsonResponse {
        if (!$this->isGranted(Permission::SAISIR_ENTREE_STOCK) && !$this->isGranted(Permission::MODIFIER_ANNULER_ENTREE_STOCK)) {
            throw $this->createAccessDeniedException('Accès refusé.');
        }

        /** @var User $utilisateur */
        $utilisateur = $this->getUser();
        $perimetre = $perimetreMagasinResolver->pour($utilisateur);

        $idMagasin = $this->valeurOuNullQuery($request, 'id_magasin');

        if (null === $idMagasin) {
            return new JsonResponse([]);
        }

        if (!$perimetre->peutVoirMagasin($idMagasin)) {
            throw $this->createAccessDeniedException('Magasin non autorisé.');
        }

        $produits = $produitRepository->rechercherParReferenceOuLibelle((string) $request->query->get('q', ''), $perimetre, $idMagasin);
        $quantites = $stockRepository->trouverQuantitesParProduits($produits);

        return new JsonResponse(array_map(
            static fn ($produit): array => [
                'idProduit' => $produit->getIdProduit(),
                'reference' => $produit->getReference(),
                'libelle' => $produit->getLibelle(),
                'quantiteStock' => $quantites[(string) $produit->getIdProduit()] ?? '0',
            ],
            $produits,
        ));
    }

    #[Route('/entrees-stock/nouveau', name: 'entree_stock_nouveau', methods: ['GET', 'POST'])]
    public function formulaire(
        Request $request,
        ValidatorInterface $validator,
        SaisirEntreeStockUseCase $useCase,
        MagasinRepository $magasinRepository,
        FournisseurRepository $fournisseurRepository,
        ProduitRepository $produitRepository,
        StockRepository $stockRepository,
        PerimetreMagasinResolver $perimetreMagasinResolver,
    ): Response {
        $this->denyAccessUnlessGranted(Permission::SAISIR_ENTREE_STOCK);

        /** @var User $utilisateur */
        $utilisateur = $this->getUser();
        $perimetre = $perimetreMagasinResolver->pour($utilisateur);

        $erreurs = [];
        $commande = null;

        // Revue Tâche 2 (finding Critical) : `id_magasin` n'a pas la même
        // source selon la requête. Le formulaire de SÉLECTION du magasin est
        // en `method="get"` (auto-submit au `onchange`, pour recharger la
        // liste de produits restreinte au magasin choisi SANS perdre la
        // saisie déjà tapée dans le formulaire de soumission) : Symfony ne
        // peuple `$request->request` que pour POST/PUT/PATCH, un GET doit
        // donc lire `$request->query`. Le formulaire de SOUMISSION, lui, est
        // en `method="post"` et transmet `id_magasin` via un champ caché du
        // même corps POST que `ref_livraison`/les lignes : il doit rester lu
        // via `$request->request`, comme n'importe quel autre champ du
        // formulaire de soumission (`valeurOuNull()`, déjà utilisé plus bas
        // pour `id_fournisseur`/`ref_livraison`/`date_appro`/les lignes).
        $idMagasinSelectionne = $request->isMethod('POST')
            ? $this->valeurOuNull($request, 'id_magasin')
            : $this->valeurOuNullQuery($request, 'id_magasin');

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('submit', (string) $request->request->get('_csrf_token'))) {
                throw $this->createAccessDeniedException('Jeton CSRF invalide.');
            }

            // Revue Tâche 4 (finding Critical) : le sélecteur restreint côté
            // gabarit (`magasinsVisiblesPar()`) n'empêche qu'une sélection
            // via l'UI — un POST forgé directement (`id_magasin` d'un autre
            // magasin, avec des produits réellement rattachés à CE magasin
            // pour passer RG-APP-05) atteignait quand même
            // `SaisirEntreeStockUseCase::execute()`, qui ne connaît que la
            // cohérence produit/magasin de la commande, jamais l'identité de
            // l'utilisateur qui soumet. Contrôle d'accès en ÉCRITURE, donc
            // `createAccessDeniedException()` (403) plutôt que
            // `createNotFoundException()` (404, réservé aux accès directs
            // par ID d'une ressource EXISTANTE sur `afficher`/`annuler`/
            // `modifier` — ici il n'y a aucune entrée dont l'existence
            // serait confirmée/infirmée, seulement une tentative d'écrire
            // dans un magasin hors périmètre). Contrôle posé dans le
            // CONTRÔLEUR, pas dans le use case (CLAUDE.md règle 3) — même
            // patron que `verifierPerimetre()` sur les trois autres actions.
            if (null !== $idMagasinSelectionne && !$perimetre->peutVoirMagasin($idMagasinSelectionne)) {
                throw $this->createAccessDeniedException('Magasin non autorisé.');
            }

            $commande = new SaisirEntreeStockCommande(
                idMagasin: $idMagasinSelectionne,
                idFournisseur: $this->valeurOuNull($request, 'id_fournisseur'),
                refLivraison: (string) $request->request->get('ref_livraison'),
                dateAppro: $this->dateOuNull($request, 'date_appro'),
                lignes: $this->extraireLignes($request),
            );

            $erreurs = $this->extraireMessages($validator->validate($commande));

            if ([] === $erreurs) {
                try {
                    /** @var User $utilisateur */
                    $utilisateur = $this->getUser();

                    $useCase->execute($commande, $utilisateur->getUserIdentifier());

                    $this->addFlash('success', 'Entrée de stock enregistrée.');

                    return $this->redirectToRoute('entree_stock_nouveau');
                } catch (
                    MagasinObligatoireException|
                    RefLivraisonDejaUtiliseeException|
                    ProduitMagasinIncompatibleException|
                    QuantiteInvalideException|
                    FournisseurIntrouvableException|
                    LigneRequiseException $exception
                ) {
                    $erreurs = [$exception->getMessage()];
                }
            }
        }

        $lignesReaffichees = $this->lignesPourReaffichage($commande?->lignes ?? [], $produitRepository, $stockRepository);

        return $this->render('approvisionnement/entrees/formulaire.html.twig', [
            'commande' => $commande,
            'erreurs' => $erreurs,
            'magasins' => $this->magasinsVisiblesPar($perimetre, $magasinRepository),
            'fournisseurs' => $fournisseurRepository->findBy([], ['nomFournisseur' => 'ASC']),
            'idMagasinSelectionne' => $idMagasinSelectionne,
            'lignesInitiales' => $lignesReaffichees['lignes'],
            'produitsInitiauxParId' => $lignesReaffichees['produits'],
            'stocksInitiauxParId' => $lignesReaffichees['stocks'],
        ]);
    }

    /**
     * UC-M3-02, écran 1/2 : récapitulatif d'une entrée de stock existante,
     * point d'entrée du parcours modification/annulation. Chargement en
     * lecture seule (aucune règle métier ici, CLAUDE.md règle 3) — le choix
     * entre « Modifier » (lien vers `entree_stock_modifier`) et « Annuler »
     * (formulaire POST direct vers `entree_stock_annuler`, la confirmation
     * étant précisément CE récapitulatif complet, cf. brief Tâche 3 : « un
     * écran... permettant de charger une entrée existante, d'afficher un
     * récapitulatif... de choisir Modifier ou Annuler ») est fait par le
     * gabarit, pas par ce contrôleur.
     *
     * Cloisonnement (revue Tâche 3, gap confirmé — décision #8) : accès
     * direct par identifiant, même patron que
     * `ProduitController::formulaire()` (finding I-1, revue finale M2) —
     * `createNotFoundException()` (PAS un 403, qui confirmerait l'existence
     * de l'entrée à un utilisateur qui n'a pas le droit de la voir) si
     * l'entrée est hors périmètre.
     *
     * UC-M3-03 (Tâche 4) : ce récapitulatif est aussi le point d'entrée
     * « détail » référencé par l'écran d'historique. Les mouvements de stock
     * générés par l'entrée ne sont PLUS affichés ici (demande du porteur de
     * projet, 2026-09-01) — écran de saisie/consultation d'approvisionnement,
     * pas un écran d'audit (la piste d'audit complète reste consultable
     * ailleurs, réservée à l'administrateur).
     */
    #[Route('/entrees-stock/{id}', name: 'entree_stock_afficher', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function afficher(
        string $id,
        EntreeStockRepository $entreeStockRepository,
        LigneEntreStockRepository $ligneEntreStockRepository,
        PerimetreMagasinResolver $perimetreMagasinResolver,
    ): Response {
        // UC-M3-03 (Tâche 4) : ce récapitulatif est maintenant AUSSI le point
        // d'entrée « détail » de l'historique (SFD : « accès au détail des
        // lignes et aux mouvements générés »), atteignable par
        // `ROLE_SECRETAIRE` (titulaire de
        // `CONSULTER_HISTORIQUE_APPROVISIONNEMENTS` mais PAS de
        // `MODIFIER_ANNULER_ENTREE_STOCK`, cf. `PermissionVoter`). Un seul
        // `denyAccessUnlessGranted()` sur `MODIFIER_ANNULER_ENTREE_STOCK`
        // exclurait donc à tort la secrétaire de la consultation en lecture
        // seule — elle n'a accès ni à « Modifier » ni à « Annuler » (le
        // gabarit `afficher.html.twig` reste à cloisonner par bouton si
        // besoin, pas par cette porte d'entrée), seulement au récapitulatif.
        if (!$this->isGranted(Permission::MODIFIER_ANNULER_ENTREE_STOCK)
            && !$this->isGranted(Permission::CONSULTER_HISTORIQUE_APPROVISIONNEMENTS)) {
            throw $this->createAccessDeniedException();
        }

        $entreeStock = $entreeStockRepository->find($id);

        if (!$entreeStock instanceof EntreeStock) {
            throw $this->createNotFoundException('Entrée de stock introuvable.');
        }

        $lignes = $ligneEntreStockRepository->trouverParEntree($entreeStock);
        $magasin = $ligneEntreStockRepository->resoudreMagasin($lignes);

        $this->verifierPerimetre($magasin, $perimetreMagasinResolver);

        return $this->render('approvisionnement/entrees/afficher.html.twig', [
            'entreeStock' => $entreeStock,
            'lignes' => $lignes,
            'magasin' => $magasin,
        ]);
    }

    /**
     * UC-M3-02 — T22 (annulation pure) : `ModifierAnnulerEntreeStockUseCase::execute()`
     * avec `$nouvellesValeurs = null`. CSRF dédié par entrée
     * (`entree-stock-annuler-{id}`), même patron que
     * `TransfertProduitController` (jetons nommés par action, pas un jeton
     * `submit` générique partagé entre tous les écrans du contrôleur).
     */
    #[Route('/entrees-stock/{id}/annuler', name: 'entree_stock_annuler', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function annuler(
        string $id,
        Request $request,
        EntreeStockRepository $entreeStockRepository,
        LigneEntreStockRepository $ligneEntreStockRepository,
        ModifierAnnulerEntreeStockUseCase $useCase,
        PerimetreMagasinResolver $perimetreMagasinResolver,
    ): Response {
        $this->denyAccessUnlessGranted(Permission::MODIFIER_ANNULER_ENTREE_STOCK);

        $entreeStock = $entreeStockRepository->find($id);

        if (!$entreeStock instanceof EntreeStock) {
            throw $this->createNotFoundException('Entrée de stock introuvable.');
        }

        // Cloisonnement (revue Tâche 3, gap confirmé — décision #8) : sans
        // ce contrôle, un magasinier du magasin B pourrait annuler une
        // entrée du magasin A en devinant/énumérant l'`id` (IDOR). Placé
        // AVANT la vérification CSRF — même ordre que
        // `ProduitController::supprimer()` (charger, vérifier
        // l'existence/le périmètre, PUIS le jeton) — pour qu'une entrée hors
        // périmètre réponde 404 même si l'appelant ne connaît/ne peut pas
        // fournir de jeton CSRF valide pour cet `id` (il n'a jamais pu
        // charger la page qui l'aurait généré).
        $magasin = $ligneEntreStockRepository->resoudreMagasin($ligneEntreStockRepository->trouverParEntree($entreeStock));
        $this->verifierPerimetre($magasin, $perimetreMagasinResolver);

        if (!$this->isCsrfTokenValid('entree-stock-annuler-'.$id, (string) $request->request->get('_csrf_token'))) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }

        try {
            /** @var User $utilisateur */
            $utilisateur = $this->getUser();

            $useCase->execute($entreeStock, null, $utilisateur->getUserIdentifier());

            $this->addFlash('success', 'Entrée de stock annulée.');

            return $this->redirectToRoute('entree_stock_nouveau');
        } catch (AnnulationEntreeImpossibleException $exception) {
            // RG-APP-07 : rien n'a été écrit (vérifiée en tout premier, avant
            // toute écriture). Retour au récapitulatif de CETTE entrée,
            // toujours là — pas de redirection vers une liste qui la ferait
            // perdre de vue.
            $this->addFlash('danger', $exception->getMessage());

            return $this->redirectToRoute('entree_stock_afficher', ['id' => $id]);
        }
    }

    /**
     * UC-M3-02 — T21 (modification) : formulaire pré-rempli avec les valeurs
     * actuelles de l'entrée (GET), soumission déclenchant
     * `ModifierAnnulerEntreeStockUseCase::execute()` avec les nouvelles
     * valeurs (POST).
     *
     * Contrairement au formulaire de création (`formulaire()`), LE MAGASIN
     * N'EST PAS RESSAISISSABLE ici : il reste celui de l'entrée d'origine,
     * résolu via ses lignes (`LigneEntreStockRepository::resoudreMagasin()`),
     * jamais lu depuis la requête. Une entrée de stock modifiée reste
     * rattachée au même magasin — aucun cas
     * d'usage documenté (SFD UC-M3-02) ne demande de la transférer vers un
     * autre magasin au passage, et fixer le magasin ainsi élimine tout le
     * mécanisme GET/query-string de rechargement du sélecteur (et le bug
     * Critical qu'il avait provoqué en Tâche 2) : il n'y a ici qu'un seul
     * magasin possible, connu dès le chargement de l'entrée.
     */
    #[Route('/entrees-stock/{id}/modifier', name: 'entree_stock_modifier', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function modifier(
        string $id,
        Request $request,
        ValidatorInterface $validator,
        ModifierAnnulerEntreeStockUseCase $useCase,
        EntreeStockRepository $entreeStockRepository,
        LigneEntreStockRepository $ligneEntreStockRepository,
        FournisseurRepository $fournisseurRepository,
        ProduitRepository $produitRepository,
        StockRepository $stockRepository,
        PerimetreMagasinResolver $perimetreMagasinResolver,
    ): Response {
        $this->denyAccessUnlessGranted(Permission::MODIFIER_ANNULER_ENTREE_STOCK);

        $entreeStock = $entreeStockRepository->find($id);

        if (!$entreeStock instanceof EntreeStock) {
            throw $this->createNotFoundException('Entrée de stock introuvable.');
        }

        // Lignes chargées AVANT le contrôle de périmètre : le magasin réel
        // de l'entrée en dérive (CLAUDE.md, cf. docblock de
        // `LigneEntreStockRepository::resoudreMagasin()`) — `EntreeStock.IDMagasin`
        // n'est pas fiable. Réutilisées telles quelles plus bas pour le
        // rendu (même `id`, donc mêmes lignes, y compris après un rechargement
        // sur exception).
        $lignesExistantes = $ligneEntreStockRepository->trouverParEntree($entreeStock);
        $magasin = $ligneEntreStockRepository->resoudreMagasin($lignesExistantes);

        // Cloisonnement (revue Tâche 3, gap confirmé — décision #8) : même
        // contrôle que `afficher()`/`annuler()`, avant tout traitement
        // (GET comme POST).
        $this->verifierPerimetre($magasin, $perimetreMagasinResolver);

        $erreurs = [];
        $commande = null;

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('entree-stock-modifier-'.$id, (string) $request->request->get('_csrf_token'))) {
                throw $this->createAccessDeniedException('Jeton CSRF invalide.');
            }

            $commande = new SaisirEntreeStockCommande(
                idMagasin: $magasin?->getIdMagasin(),
                idFournisseur: $this->valeurOuNull($request, 'id_fournisseur'),
                refLivraison: (string) $request->request->get('ref_livraison'),
                dateAppro: $this->dateOuNull($request, 'date_appro'),
                lignes: $this->extraireLignes($request),
            );

            $erreurs = $this->extraireMessages($validator->validate($commande));

            if ([] === $erreurs) {
                try {
                    /** @var User $utilisateur */
                    $utilisateur = $this->getUser();

                    $resultat = $useCase->execute($entreeStock, $commande, $utilisateur->getUserIdentifier());

                    $this->addFlash('success', 'Entrée de stock modifiée.');

                    return $this->redirectToRoute('entree_stock_afficher', [
                        'id' => $resultat->nouvelleEntreeStock?->getIdEntreeStock(),
                    ]);
                } catch (
                    AnnulationEntreeImpossibleException|
                    MagasinObligatoireException|
                    RefLivraisonDejaUtiliseeException|
                    ProduitMagasinIncompatibleException|
                    QuantiteInvalideException|
                    FournisseurIntrouvableException|
                    LigneRequiseException $exception
                ) {
                    // Toute exception ici (y compris RG-APP-07 sur l'annulation
                    // préalable) annule TOUTE la transaction (tout ou rien,
                    // CLAUDE.md règle 5) : l'entrée d'origine, rechargée
                    // ci-dessous pour réafficher le formulaire, est donc
                    // TOUJOURS celle d'avant la tentative.
                    $erreurs = [$exception->getMessage()];
                    $entreeStock = $entreeStockRepository->find($id);

                    if (!$entreeStock instanceof EntreeStock) {
                        throw $this->createNotFoundException('Entrée de stock introuvable.');
                    }
                }
            }
        }

        // Lignes réaffichées : celles que l'utilisateur vient de soumettre
        // (en cas d'erreur), sinon celles de l'entrée existante.
        $lignesSource = null !== $commande
            ? $commande->lignes
            : array_map(
                static fn ($ligne): LigneEntreeStockCommande => new LigneEntreeStockCommande(
                    idProduit: (string) $ligne->getProduit()?->getIdProduit(),
                    quantite: (string) $ligne->getQuantite(),
                ),
                array_values(array_filter($lignesExistantes, static fn ($ligne): bool => null !== $ligne->getProduit())),
            );
        $lignesReaffichees = $this->lignesPourReaffichage($lignesSource, $produitRepository, $stockRepository);

        return $this->render('approvisionnement/entrees/modifier.html.twig', [
            'entreeStock' => $entreeStock,
            'commande' => $commande,
            'erreurs' => $erreurs,
            'magasin' => $magasin,
            'fournisseurs' => $fournisseurRepository->findBy([], ['nomFournisseur' => 'ASC']),
            'lignesInitiales' => $lignesReaffichees['lignes'],
            'produitsInitiauxParId' => $lignesReaffichees['produits'],
            'stocksInitiauxParId' => $lignesReaffichees['stocks'],
        ]);
    }

    /**
     * Prépare les données du tableau dynamique (partiel
     * `vente/_tableau_lignes_produits.html.twig`) pour les lignes à
     * réafficher : référence/libellé par produit et stock courant.
     *
     * @param list<LigneEntreeStockCommande> $lignes
     *
     * @return array{lignes: list<array{idProduit: string, quantite: string}>, produits: array<string, \App\Domain\Entity\Produit>, stocks: array<string, string>}
     */
    private function lignesPourReaffichage(array $lignes, ProduitRepository $produitRepository, StockRepository $stockRepository): array
    {
        $resultat = ['lignes' => [], 'produits' => [], 'stocks' => []];

        if ([] === $lignes) {
            return $resultat;
        }

        $produits = $produitRepository->findBy(['idProduit' => array_map(static fn (LigneEntreeStockCommande $l): string => $l->idProduit, $lignes)]);
        $stocks = $stockRepository->trouverQuantitesParProduits($produits);

        foreach ($produits as $produit) {
            $resultat['produits'][(string) $produit->getIdProduit()] = $produit;
            $resultat['stocks'][(string) $produit->getIdProduit()] = $stocks[(string) $produit->getIdProduit()] ?? '0';
        }

        foreach ($lignes as $ligne) {
            $resultat['lignes'][] = ['idProduit' => $ligne->idProduit, 'quantite' => $ligne->quantite];
        }

        return $resultat;
    }

    /**
     * UC-M3-03 (Tâche 4) — historique des entrées de stock : recherche par
     * fournisseur, magasin, période, référence de livraison (tous filtres
     * optionnels, combinables). Même patron d'écran que
     * `TransfertProduitController::historique()` (M2, Tâche 4) : filtres via
     * `$request->query` (GET), dates au format `YYYY-MM-DD` interprétées
     * comme début/fin de journée.
     *
     * Détail : chaque ligne renvoie vers `entree_stock_afficher` — pas de
     * doublon d'écran ici, décision de l'implémenteur documentée dans le
     * rapport de tâche (brief : « le listing courant et l'historique de
     * recherche peuvent être le même écran... » ne s'applique pas
     * directement ici puisque `formulaire()` ne liste rien ; c'est
     * `afficher()`, déjà l'écran de détail T22/T21, qui joue ce rôle).
     *
     * Cloisonnement (décision #8) : `EntreeStockRepository::rechercherHistorique()`
     * filtre par `$perimetre` (non-administrateur → uniquement les
     * `idsMagasinsVisibles`), même patron que
     * `ProduitRepository::listerVisiblesPar()`. Le sélecteur de magasin du
     * formulaire de filtre est lui aussi restreint (`magasinsVisiblesPar()`)
     * pour qu'un magasinier ne puisse même pas TENTER de filtrer sur un
     * autre magasin.
     *
     * Pagination (demande du porteur de projet, 2026-09-01) — même patron
     * que les autres listes déjà paginées du projet (`ProduitController::liste()`) :
     * `?page=`, taille fixe, `self::TAILLE_PAGE + 1` LIGNES (pas entrées,
     * cf. `LigneEntreStockRepository::trouverParEntreesPagine()`) demandées
     * pour détecter une page suivante sans `COUNT()` séparé.
     * `EntreeStockRepository::rechercherHistorique()` reste appelée SANS
     * limite/offset — elle résout uniquement l'ensemble des entrées
     * autorisées par les filtres/le périmètre (borné, ~500 lignes sur les
     * données actuelles, aucun `COUNT()` non plus), la pagination réelle
     * s'appliquant ensuite au niveau ligne.
     */
    #[Route('/entrees-stock', name: 'entree_stock_historique', methods: ['GET'])]
    public function historique(
        Request $request,
        EntreeStockRepository $entreeStockRepository,
        LigneEntreStockRepository $ligneEntreStockRepository,
        MagasinRepository $magasinRepository,
        FournisseurRepository $fournisseurRepository,
        PerimetreMagasinResolver $perimetreMagasinResolver,
    ): Response {
        $this->denyAccessUnlessGranted(Permission::CONSULTER_HISTORIQUE_APPROVISIONNEMENTS);

        /** @var User $utilisateur */
        $utilisateur = $this->getUser();
        $perimetre = $perimetreMagasinResolver->pour($utilisateur);

        $idFournisseurFiltre = $this->valeurOuNullQuery($request, 'id_fournisseur');
        $idMagasinFiltre = $this->valeurOuNullQuery($request, 'id_magasin');
        $refLivraisonFiltre = $this->valeurOuNullQuery($request, 'ref_livraison');
        $filtreDateDebut = (string) $request->query->get('date_debut', '');
        $filtreDateFin = (string) $request->query->get('date_fin', '');

        $fournisseur = null !== $idFournisseurFiltre ? $fournisseurRepository->find($idFournisseurFiltre) : null;
        $magasin = null !== $idMagasinFiltre ? $magasinRepository->find($idMagasinFiltre) : null;

        $entrees = $entreeStockRepository->rechercherHistorique(
            fournisseur: $fournisseur,
            magasin: $magasin,
            dateDebut: $this->parseDateDebutDeJournee($filtreDateDebut),
            dateFin: $this->parseFinDeJournee($filtreDateFin),
            refLivraison: $refLivraisonFiltre,
            perimetre: $perimetre,
        );

        $magasinsVisibles = $this->magasinsVisiblesPar($perimetre, $magasinRepository);

        // Demande du porteur de projet (2026-09-01) : l'écran affiche
        // désormais une ligne de tableau par PRODUIT approvisionné (date +
        // référence de livraison de l'en-tête, répétées sur chaque ligne),
        // pas une ligne par entrée — pagination au niveau ligne (une seule
        // entrée peut porter des centaines de lignes).
        $page = max(1, (int) $request->query->get('page', '1'));
        $offset = ($page - 1) * self::TAILLE_PAGE_HISTORIQUE;

        $lignes = $ligneEntreStockRepository->trouverParEntreesPagine(
            $entrees,
            limite: self::TAILLE_PAGE_HISTORIQUE + 1,
            offset: $offset,
        );

        $pageSuivanteExiste = count($lignes) > self::TAILLE_PAGE_HISTORIQUE;
        if ($pageSuivanteExiste) {
            $lignes = array_slice($lignes, 0, self::TAILLE_PAGE_HISTORIQUE);
        }

        return $this->render('approvisionnement/entrees/historique.html.twig', [
            'lignes' => $lignes,
            'page' => $page,
            'pageSuivanteExiste' => $pageSuivanteExiste,
            'magasins' => $magasinsVisibles,
            'fournisseurs' => $fournisseurRepository->findBy([], ['nomFournisseur' => 'ASC']),
            'filtreIdFournisseur' => $idFournisseurFiltre,
            'filtreIdMagasin' => $idMagasinFiltre,
            'filtreRefLivraison' => $refLivraisonFiltre,
            'filtreDateDebut' => $filtreDateDebut,
            'filtreDateFin' => $filtreDateFin,
        ]);
    }

    /**
     * Cloisonnement (décision #8, câblage rétroactif sur les actions
     * existantes de la Tâche 2/3 — gap confirmé par la revue de Tâche 3) :
     * même patron que `ProduitController::formulaire()` (finding I-1, revue
     * finale M2) — `createNotFoundException()`, jamais un 403, pour ne pas
     * confirmer l'existence de l'entrée à un utilisateur hors périmètre.
     *
     * Prend le magasin déjà RÉSOLU par l'appelant
     * (`LigneEntreStockRepository::resoudreMagasin()`, dérivé du produit —
     * jamais `EntreeStock.IDMagasin`, non fiable) plutôt que l'entrée elle-même,
     * pour ne calculer qu'une fois le magasin déjà nécessaire à l'affichage.
     * `null` (entrée sans ligne exploitable) est refusé à tout
     * non-administrateur — un administrateur, lui, voit tout quel que soit
     * le résultat de la résolution.
     */
    private function verifierPerimetre(?Magasin $magasin, PerimetreMagasinResolver $perimetreMagasinResolver): void
    {
        /** @var User $utilisateur */
        $utilisateur = $this->getUser();
        $perimetre = $perimetreMagasinResolver->pour($utilisateur);

        if ($perimetre->estAdministrateur) {
            return;
        }

        if (!$magasin instanceof Magasin || !$perimetre->peutVoirMagasin((string) $magasin->getIdMagasin())) {
            throw $this->createNotFoundException('Entrée de stock introuvable.');
        }
    }

    /**
     * Liste des magasins sélectionnables dans un formulaire (création ou
     * filtre d'historique) : tous pour un administrateur, uniquement ceux du
     * périmètre sinon — pour qu'un magasinier/une secrétaire ne puisse même
     * pas TENTER de sélectionner un autre magasin.
     *
     * @return list<Magasin>
     */
    private function magasinsVisiblesPar(PerimetreMagasin $perimetre, MagasinRepository $magasinRepository): array
    {
        if ($perimetre->estAdministrateur) {
            return $magasinRepository->findBy([], ['nomMagasin' => 'ASC']);
        }

        if ([] === $perimetre->idsMagasinsVisibles) {
            return [];
        }

        return $magasinRepository->findBy(['idMagasin' => $perimetre->idsMagasinsVisibles], ['nomMagasin' => 'ASC']);
    }

    /**
     * `date_debut` (format `YYYY-MM-DD`, `<input type="date">`) interprété
     * comme le tout début de la journée (00:00:00) — filtre inclusif. Même
     * patron que `TransfertProduitController::parseDateDebutDeJournee()`.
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
     * `date_fin` interprété comme la toute fin de la journée (23:59:59) —
     * sans cela, une date de fin filtrerait à tort tout ce qui a été
     * enregistré APRÈS minuit ce jour-là. Même patron que
     * `TransfertProduitController::parseFinDeJournee()`.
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
     * @return list<LigneEntreeStockCommande>
     */
    private function extraireLignes(Request $request): array
    {
        $lignesBrutes = $request->request->all('lignes');

        $lignes = [];
        foreach ($lignesBrutes as $ligneBrute) {
            $idProduit = is_array($ligneBrute) ? (string) ($ligneBrute['id_produit'] ?? '') : '';
            $quantite = is_array($ligneBrute) ? (string) ($ligneBrute['quantite'] ?? '') : '';

            // Ligne vierge (formulaire à nombre fixe de lignes, décision #4) :
            // ignorée silencieusement, ce n'est pas une saisie.
            if ('' === $idProduit || '' === $quantite) {
                continue;
            }

            $lignes[] = new LigneEntreeStockCommande(idProduit: $idProduit, quantite: $quantite);
        }

        return $lignes;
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

    private function valeurOuNull(Request $request, string $champ): ?string
    {
        $valeur = $request->request->get($champ);

        return null === $valeur || '' === $valeur ? null : (string) $valeur;
    }

    /**
     * Même patron que `TransfertProduitController::valeurOuNullQuery()` :
     * lecture d'un paramètre de query string (GET), jamais du corps POST.
     */
    private function valeurOuNullQuery(Request $request, string $champ): ?string
    {
        $valeur = $request->query->get($champ);

        return null === $valeur || '' === $valeur ? null : (string) $valeur;
    }

    private function dateOuNull(Request $request, string $champ): ?\DateTimeImmutable
    {
        $valeur = $this->valeurOuNull($request, $champ);

        if (null === $valeur) {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $valeur);

        return false !== $date ? $date : null;
    }
}
