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
use App\Domain\Exception\MagasinObligatoireException;
use App\Domain\Exception\ProduitMagasinIncompatibleException;
use App\Domain\Exception\QuantiteInvalideException;
use App\Domain\Exception\RefLivraisonDejaUtiliseeException;
use App\Infrastructure\Repository\EntreeStockRepository;
use App\Infrastructure\Repository\FournisseurRepository;
use App\Infrastructure\Repository\LigneEntreStockRepository;
use App\Infrastructure\Repository\MagasinRepository;
use App\Infrastructure\Repository\ProduitRepository;
use App\Infrastructure\Security\Permission;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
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
 */
final class EntreeStockController extends AbstractController
{
    /**
     * Nombre de lignes vierges affichées par défaut. Décision #4 du plan :
     * pas de mécanisme de préservation de saisie inter-écrans ni d'ajout de
     * ligne en JavaScript — un formulaire simple avec un nombre fixe de
     * lignes suffit (des lignes vides sont silencieusement ignorées côté
     * contrôleur), cohérent avec le refus explicite de complexité
     * supplémentaire sur cet écran.
     */
    private const NOMBRE_LIGNES_FORMULAIRE = 10;

    #[Route('/entrees-stock/nouveau', name: 'entree_stock_nouveau', methods: ['GET', 'POST'])]
    public function formulaire(
        Request $request,
        ValidatorInterface $validator,
        SaisirEntreeStockUseCase $useCase,
        MagasinRepository $magasinRepository,
        FournisseurRepository $fournisseurRepository,
        ProduitRepository $produitRepository,
    ): Response {
        $this->denyAccessUnlessGranted(Permission::SAISIR_ENTREE_STOCK);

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
                    QuantiteInvalideException $exception
                ) {
                    $erreurs = [$exception->getMessage()];
                }
            }
        }

        $magasin = null !== $idMagasinSelectionne ? $magasinRepository->find($idMagasinSelectionne) : null;

        return $this->render('approvisionnement/entrees/formulaire.html.twig', [
            'commande' => $commande,
            'erreurs' => $erreurs,
            'magasins' => $magasinRepository->findBy([], ['nomMagasin' => 'ASC']),
            'fournisseurs' => $fournisseurRepository->findBy([], ['nomFournisseur' => 'ASC']),
            'produits' => $magasin instanceof Magasin ? $produitRepository->trouverParMagasin($magasin) : [],
            'idMagasinSelectionne' => $idMagasinSelectionne,
            'nombreLignes' => self::NOMBRE_LIGNES_FORMULAIRE,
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
     */
    #[Route('/entrees-stock/{id}', name: 'entree_stock_afficher', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function afficher(
        string $id,
        EntreeStockRepository $entreeStockRepository,
        LigneEntreStockRepository $ligneEntreStockRepository,
        MagasinRepository $magasinRepository,
    ): Response {
        $this->denyAccessUnlessGranted(Permission::MODIFIER_ANNULER_ENTREE_STOCK);

        $entreeStock = $entreeStockRepository->find($id);

        if (!$entreeStock instanceof EntreeStock) {
            throw $this->createNotFoundException('Entrée de stock introuvable.');
        }

        return $this->render('approvisionnement/entrees/afficher.html.twig', [
            'entreeStock' => $entreeStock,
            'lignes' => $ligneEntreStockRepository->trouverParEntree($entreeStock),
            'magasin' => $magasinRepository->find($entreeStock->getIdMagasin()),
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
        ModifierAnnulerEntreeStockUseCase $useCase,
    ): Response {
        $this->denyAccessUnlessGranted(Permission::MODIFIER_ANNULER_ENTREE_STOCK);

        if (!$this->isCsrfTokenValid('entree-stock-annuler-'.$id, (string) $request->request->get('_csrf_token'))) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }

        $entreeStock = $entreeStockRepository->find($id);

        if (!$entreeStock instanceof EntreeStock) {
            throw $this->createNotFoundException('Entrée de stock introuvable.');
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
     * N'EST PAS RESSAISISSABLE ici : il reste celui de l'entrée d'origine
     * (`EntreeStock::getIdMagasin()`), jamais lu depuis la requête. Une
     * entrée de stock modifiée reste rattachée au même magasin — aucun cas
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
        MagasinRepository $magasinRepository,
        FournisseurRepository $fournisseurRepository,
        ProduitRepository $produitRepository,
    ): Response {
        $this->denyAccessUnlessGranted(Permission::MODIFIER_ANNULER_ENTREE_STOCK);

        $entreeStock = $entreeStockRepository->find($id);

        if (!$entreeStock instanceof EntreeStock) {
            throw $this->createNotFoundException('Entrée de stock introuvable.');
        }

        $magasin = $magasinRepository->find($entreeStock->getIdMagasin());

        $erreurs = [];
        $commande = null;

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('entree-stock-modifier-'.$id, (string) $request->request->get('_csrf_token'))) {
                throw $this->createAccessDeniedException('Jeton CSRF invalide.');
            }

            $commande = new SaisirEntreeStockCommande(
                idMagasin: $entreeStock->getIdMagasin(),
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
                    QuantiteInvalideException $exception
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

        $lignesExistantes = $ligneEntreStockRepository->trouverParEntree($entreeStock);

        return $this->render('approvisionnement/entrees/modifier.html.twig', [
            'entreeStock' => $entreeStock,
            'commande' => $commande,
            'erreurs' => $erreurs,
            'magasin' => $magasin,
            'lignesExistantes' => $lignesExistantes,
            'fournisseurs' => $fournisseurRepository->findBy([], ['nomFournisseur' => 'ASC']),
            'produits' => $magasin instanceof Magasin ? $produitRepository->trouverParMagasin($magasin) : [],
            'nombreLignes' => max(self::NOMBRE_LIGNES_FORMULAIRE, count($lignesExistantes)),
        ]);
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
