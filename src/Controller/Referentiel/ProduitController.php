<?php

declare(strict_types=1);

namespace App\Controller\Referentiel;

use App\Application\Command\CreerModifierProduitCommande;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Application\UseCase\GenererCodesBarresManquantsUseCase;
use App\Application\UseCase\ListerMagasinsUseCase;
use App\Application\UseCase\SupprimerProduitUseCase;
use App\Domain\Entity\User;
use App\Domain\Exception\MagasinObligatoireException;
use App\Domain\Exception\ReferenceInvalideException;
use App\Domain\Exception\SuppressionProduitImpossibleException;
use App\Domain\Service\PerimetreMagasinResolver;
use App\Infrastructure\Repository\LigneBLRepository;
use App\Infrastructure\Repository\LigneEntreStockRepository;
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
 * UC-M2-01 — création et modification d'un produit. Premier contrôleur du
 * module M2, premier consommateur réel de
 * `Permission::CREER_MODIFIER_PRODUIT` (M1, jusqu'ici testée exhaustivement
 * mais jamais appelée en dehors des tests de `PermissionVoter`).
 *
 * Aucune logique métier ici (CLAUDE.md règle 3) : validation de forme
 * (`Assert`), chargement de la fiche à modifier (simple accès en lecture par
 * identifiant, pas une règle — patron `ChangerMotDePasseController`/`User`)
 * et rendu sont tout ce que ce contrôleur fait. Les règles RG-REF (unicité
 * de la référence, magasin obligatoire, troncature du libellé, génération du
 * code-barre, initialisation du stock, audit) sont toutes portées par
 * `CreerModifierProduitUseCase`.
 *
 * `IsGranted` (attribut) n'est PAS utilisé : son paramètre `$attribute` est
 * typé `string|Expression|\Closure` (vendor/symfony/security-http/Attribute/IsGranted.php)
 * — lui passer directement `Permission::CREER_MODIFIER_PRODUIT` (un cas
 * d'enum backed) provoquerait un `TypeError` à l'instanciation de l'attribut.
 * `denyAccessUnlessGranted()` avec l'INSTANCE de l'enum est l'usage réel pour
 * lequel `PermissionVoter` a été conçu et testé (cf. son docblock, bug
 * corrigé en M1 Tâche 5).
 */
final class ProduitController extends AbstractController
{
    private const TAILLE_PAGE = 50;

    /**
     * Tâche 8 (M2) : premier câblage réel de `PerimetreMagasinResolver`
     * (M1) — jusqu'ici construit et testé, mais sans aucun consommateur.
     * Le service reste pur (pas d'accès à `Security` : c'est ce contrôleur,
     * pas le resolver, qui va chercher l'utilisateur courant via
     * `$this->getUser()`, CLAUDE.md règle 3). Administrateur : tous les
     * produits, aucun filtrage. Autre rôle : uniquement ceux du/des magasin(s)
     * visibles (`ProduitRepository::listerVisiblesPar()`).
     *
     * Pagination (demande du porteur de projet, 2026-08-28) — même patron
     * que les autres listes déjà paginées de ce projet : `?page=`, taille
     * fixe, `self::TAILLE_PAGE + 1` lignes demandées pour détecter une page
     * suivante sans `COUNT()` séparé. Stock chargé en BATCH
     * (`StockRepository::trouverQuantitesParProduits()`, déjà existante) sur
     * les seuls produits de la page — jamais une requête par produit.
     */
    #[Route('/produits', name: 'produit_liste', methods: ['GET'])]
    public function liste(
        Request $request,
        ProduitRepository $produitRepository,
        StockRepository $stockRepository,
        PerimetreMagasinResolver $perimetreMagasinResolver,
    ): Response {
        /** @var User $utilisateur */
        $utilisateur = $this->getUser();

        $perimetre = $perimetreMagasinResolver->pour($utilisateur);

        $recherche = (string) $request->query->get('q', '');
        $page = max(1, (int) $request->query->get('page', '1'));
        $offset = ($page - 1) * self::TAILLE_PAGE;

        $produits = $produitRepository->listerVisiblesPar($perimetre, $recherche, limite: self::TAILLE_PAGE + 1, offset: $offset);

        $pageSuivanteExiste = count($produits) > self::TAILLE_PAGE;
        if ($pageSuivanteExiste) {
            $produits = array_slice($produits, 0, self::TAILLE_PAGE);
        }

        $stocks = $stockRepository->trouverQuantitesParProduits($produits);

        return $this->render('referentiel/produits/liste.html.twig', [
            'produits' => $produits,
            'stocks' => $stocks,
            'page' => $page,
            'pageSuivanteExiste' => $pageSuivanteExiste,
            'recherche' => $recherche,
        ]);
    }

    #[Route('/produits/nouveau', name: 'produit_nouveau', methods: ['GET', 'POST'])]
    #[Route('/produits/{id}/modifier', name: 'produit_modifier', methods: ['GET', 'POST'])]
    public function formulaire(
        Request $request,
        ValidatorInterface $validator,
        CreerModifierProduitUseCase $useCase,
        ListerMagasinsUseCase $listerMagasins,
        ProduitRepository $produitRepository,
        PerimetreMagasinResolver $perimetreMagasinResolver,
        ?string $id = null,
    ): Response {
        $this->denyAccessUnlessGranted(Permission::CREER_MODIFIER_PRODUIT);

        $produitExistant = null;
        if (null !== $id) {
            $produitExistant = $produitRepository->find($id);

            if (null === $produitExistant) {
                throw $this->createNotFoundException(sprintf('Produit %s introuvable.', $id));
            }

            // Revue finale de branche M2 (finding Important I-1) :
            // cloisonnement par magasin (CLAUDE.md § « Cloisonnement par
            // magasin ») — un produit masqué du listing d'un magasinier/
            // secrétaire ne doit pas rester accessible par URL directe.
            // `createNotFoundException()` (pas un 403) : cohérent avec le
            // traitement déjà en place pour un ID inexistant, ne révèle pas
            // l'existence du produit à qui n'a pas le droit de le voir.
            /** @var User $utilisateur */
            $utilisateur = $this->getUser();
            $perimetre = $perimetreMagasinResolver->pour($utilisateur);
            $idMagasinProduit = $produitExistant->getMagasin()?->getIdMagasin();

            if (null === $idMagasinProduit || !$perimetre->peutVoirMagasin($idMagasinProduit)) {
                throw $this->createNotFoundException(sprintf('Produit %s introuvable.', $id));
            }
        }

        $erreurs = [];
        $commande = null;

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('submit', (string) $request->request->get('_csrf_token'))) {
                throw $this->createAccessDeniedException('Jeton CSRF invalide.');
            }

            $commande = new CreerModifierProduitCommande(
                idProduit: $produitExistant?->getIdProduit(),
                reference: (string) $request->request->get('reference'),
                libelle: (string) $request->request->get('libelle'),
                description: $this->valeurOuNull($request, 'description'),
                idMagasin: null === $produitExistant ? $this->valeurOuNull($request, 'id_magasin') : null,
            );

            $erreurs = $this->extraireMessages($validator->validate($commande));

            if ([] === $erreurs) {
                try {
                    /** @var User $utilisateur */
                    $utilisateur = $this->getUser();

                    $resultat = $useCase->execute($produitExistant, $commande, $utilisateur->getUserIdentifier());

                    if ($resultat->libelleTronque) {
                        // RG-REF-02, message exact de la matrice des règles.
                        $this->addFlash('warning', 'Le libellé sera tronqué à 40 caractères.');
                    }

                    $this->addFlash('success', null === $produitExistant ? 'Produit créé.' : 'Produit modifié.');

                    return $this->redirectToRoute('produit_liste');
                } catch (ReferenceInvalideException|MagasinObligatoireException $exception) {
                    $erreurs = [$exception->getMessage()];
                }
            }
        }

        return $this->render('referentiel/produits/formulaire.html.twig', [
            'produit' => $produitExistant,
            'commande' => $commande,
            'magasins' => $listerMagasins->execute(),
            'erreurs' => $erreurs,
        ]);
    }

    /**
     * UC-M2-02 — suppression d'un produit (RG-REF-06). Deuxième consommateur
     * réel de `Permission::SUPPRIMER_PRODUIT` (M1, admin seul dans
     * `PermissionVoter`), après les tests unitaires de la Tâche 1.
     *
     * Toute la logique (comptage des cinq tables référençant le produit,
     * audit, suppression) est portée par `SupprimerProduitUseCase` — ce
     * contrôleur ne fait que charger la fiche, vérifier le CSRF et traduire
     * l'exception métier en message flash (CLAUDE.md règle 3).
     */
    #[Route('/produits/{id}/supprimer', name: 'produit_supprimer', methods: ['POST'])]
    public function supprimer(
        Request $request,
        string $id,
        ProduitRepository $produitRepository,
        SupprimerProduitUseCase $useCase,
    ): Response {
        $this->denyAccessUnlessGranted(Permission::SUPPRIMER_PRODUIT);

        $produit = $produitRepository->find($id);

        if (null === $produit) {
            throw $this->createNotFoundException(sprintf('Produit %s introuvable.', $id));
        }

        if (!$this->isCsrfTokenValid('supprimer-produit', (string) $request->request->get('_csrf_token'))) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }

        try {
            /** @var User $utilisateur */
            $utilisateur = $this->getUser();

            $useCase->execute($produit, $utilisateur->getUserIdentifier());

            $this->addFlash('success', 'Produit supprimé.');
        } catch (SuppressionProduitImpossibleException $exception) {
            // RG-REF-06, message exact de la matrice des règles.
            $this->addFlash('danger', $exception->getMessage());
        }

        return $this->redirectToRoute('produit_liste');
    }

    /**
     * Fiche détaillée d'un produit : stock actuel/virtuel + totaux
     * approvisionné/sorti + 3 onglets (Mouvements/Entrées/Sorties).
     * Cloisonnement : même patron EXACT que `formulaire()` ci-dessus (404
     * générique, jamais 403, si le produit est hors périmètre).
     *
     * Source Entrées/Sorties (révision du porteur de projet, 2026-08-28) :
     * `LigneEntreStock`/`LigneBL` (jointes à `EntréeStock`/`BonLivraison`),
     * PAS `MouvementStock`. Contrairement à `MouvementStock` — qui a un trou
     * d'historique avant le début de son traçage (dette D3) ET garde toutes
     * les versions révolues d'un document modifié (snapshot/annulation-
     * restockage/recréation, `MouvementStock` immuable) — ces deux tables
     * ne contiennent QUE l'état actuellement en vigueur : un document
     * modifié est physiquement supprimé puis recréé (CLAUDE.md, mécanisme
     * de modification d'un document validé), donc aucune version fantôme
     * n'y apparaît jamais. Identique pour tous les rôles : plus besoin de
     * masquer ANNULATION_LIVRAISON/ANNULATION_APPROVISIONNEMENT ni de
     * dédupliquer par version, le problème n'existe pas à la source.
     * `Stock virtuel` (Σ entrées − Σ sorties) diverge donc de `Stock actuel`
     * uniquement en présence d'un ajustement d'inventaire manuel
     * (`AJUSTEMENT_INVENTAIRE`, `MouvementStock` uniquement) — distinction
     * volontaire, pas un défaut.
     *
     * Hors périmètre de ce changement : les mouvements `COMPENSATION`
     * (correction manuelle d'un mouvement erroné,
     * `GestionnaireStock::corrigerMouvementErrone()`) et les ajustements
     * d'inventaire n'existent que dans `MouvementStock` et ne sont donc plus
     * représentés sur cette fiche.
     */
    #[Route('/produits/{id}/fiche', name: 'produit_fiche', methods: ['GET'])]
    public function fiche(
        string $id,
        ProduitRepository $produitRepository,
        LigneEntreStockRepository $ligneEntreStockRepository,
        LigneBLRepository $ligneBLRepository,
        StockRepository $stockRepository,
        PerimetreMagasinResolver $perimetreMagasinResolver,
    ): Response {
        $produit = $produitRepository->find($id);

        if (null === $produit) {
            throw $this->createNotFoundException(sprintf('Produit %s introuvable.', $id));
        }

        /** @var User $utilisateur */
        $utilisateur = $this->getUser();
        $perimetre = $perimetreMagasinResolver->pour($utilisateur);
        $idMagasinProduit = $produit->getMagasin()?->getIdMagasin();

        if (null === $idMagasinProduit || !$perimetre->peutVoirMagasin($idMagasinProduit)) {
            throw $this->createNotFoundException(sprintf('Produit %s introuvable.', $id));
        }

        $stock = $stockRepository->trouverParProduit($produit);
        $stockActuel = $stock?->getQuantiteEnStock() ?? '0';

        $totalApprovisionne = 0;
        $entrees = [];

        foreach ($ligneEntreStockRepository->trouverParProduit($produit) as $ligne) {
            $quantite = (int) $ligne->getQuantite();
            $totalApprovisionne += $quantite;

            $entrees[] = [
                'date' => $ligne->getEntreeStock()?->getDateAppro(),
                'document' => $ligne->getEntreeStock()?->getRefLivraison(),
                'quantite' => $quantite,
                'idEntreeStock' => $ligne->getEntreeStock()?->getIdEntreeStock(),
            ];
        }

        $totalSorti = 0;
        $sorties = [];

        foreach ($ligneBLRepository->trouverParProduit($produit) as $ligne) {
            $quantite = (int) $ligne->getQuantite();
            $totalSorti += $quantite;

            $sorties[] = [
                'date' => $ligne->getBonLivraison()?->getDateLivraison(),
                'document' => $ligne->getBonLivraison()?->getNumBonLivraison(),
                'quantite' => $quantite,
                'idBonLivraison' => $ligne->getBonLivraison()?->getIdBonLivraison(),
            ];
        }

        // Onglet "Mouvements" (demande du porteur de projet) : fusion
        // Entrées+Sorties triée par date — pas une requête supplémentaire,
        // dérivée des deux tableaux ci-dessus.
        $mouvements = array_merge(
            array_map(static fn (array $entree): array => $entree + ['sens' => 'E'], $entrees),
            array_map(static fn (array $sortie): array => $sortie + ['sens' => 'S'], $sorties),
        );
        usort(
            $mouvements,
            static fn (array $a, array $b): int => ($a['date'] ?? new \DateTimeImmutable('@0')) <=> ($b['date'] ?? new \DateTimeImmutable('@0')),
        );

        return $this->render('referentiel/produits/fiche.html.twig', [
            'produit' => $produit,
            'stockActuel' => $stockActuel,
            'stockVirtuel' => $totalApprovisionne - $totalSorti,
            'totalApprovisionne' => $totalApprovisionne,
            'totalSorti' => $totalSorti,
            // Plus récent en premier (demande du porteur de projet).
            'mouvements' => array_reverse($mouvements),
            'entrees' => array_reverse($entrees),
            'sorties' => array_reverse($sorties),
        ]);
    }

    /**
     * UC-M2-06 — écran unique (pas de récapitulatif intermédiaire,
     * contrairement au transfert : ici il n'y a ni stock ni similarité à
     * prévisualiser) : le GET liste les deux ensembles de RG-REF-14
     * (produits sans code-barre, groupes de doublon), le POST régénère la
     * sélection (sélective ou en masse — toutes les cases sont pré-cochées
     * dans le template) et revient sur le même écran.
     *
     * Toute la logique (génération EAN-13, RG-REF-12/13/14, audit) est
     * portée par `GenererCodesBarresManquantsUseCase` — ce contrôleur ne
     * fait que vérifier le CSRF, extraire la sélection et traduire le
     * résultat en message flash (CLAUDE.md règle 3).
     */
    #[Route('/produits/codes-barres', name: 'produit_codes_barres', methods: ['GET', 'POST'])]
    public function codesBarres(
        Request $request,
        GenererCodesBarresManquantsUseCase $useCase,
    ): Response {
        $this->denyAccessUnlessGranted(Permission::GENERER_CODES_BARRES);

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('produit-codes-barres-generer', (string) $request->request->get('_csrf_token'))) {
                throw $this->createAccessDeniedException('Jeton CSRF invalide.');
            }

            /** @var User $utilisateur */
            $utilisateur = $this->getUser();

            // Bouton « Tout régénérer » (docs/00_REVISION_v2.6_Regeneration_Codes_Barres_Doublons.md §1) :
            // les IDs sont recalculés ICI, côté serveur, au moment du clic —
            // jamais depuis les cases à cocher soumises par le client (qui
            // pourraient être absentes du POST si le formulaire a été
            // manipulé, ou simplement obsolètes si la liste a changé entre
            // l'affichage et la soumission).
            $ids = $request->request->has('tout')
                ? $useCase->listerCandidats()->tousLesIds()
                : $this->extraireIdsProduits($request);

            $resultat = $useCase->execute($ids, $utilisateur->getUserIdentifier());

            $this->addFlash('success', sprintf(
                '%d code(s)-barre régénéré(s).',
                count($resultat->produitsRegeneres),
            ));

            return $this->redirectToRoute('produit_codes_barres');
        }

        return $this->render('referentiel/codes_barres/rattrapage.html.twig', [
            'candidats' => $useCase->listerCandidats(),
        ]);
    }

    /**
     * Même convention que `TransfertProduitController::extraireIdsProduits()` :
     * cases à cocher nommées `ids_produits[{IDProduit}]`, une clé par produit.
     *
     * @return list<string>
     */
    private function extraireIdsProduits(Request $request): array
    {
        return array_map(strval(...), array_keys($request->request->all('ids_produits')));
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
}
