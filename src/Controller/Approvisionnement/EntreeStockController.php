<?php

declare(strict_types=1);

namespace App\Controller\Approvisionnement;

use App\Application\Command\LigneEntreeStockCommande;
use App\Application\Command\SaisirEntreeStockCommande;
use App\Application\UseCase\SaisirEntreeStockUseCase;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\User;
use App\Domain\Exception\MagasinObligatoireException;
use App\Domain\Exception\ProduitMagasinIncompatibleException;
use App\Domain\Exception\QuantiteInvalideException;
use App\Domain\Exception\RefLivraisonDejaUtiliseeException;
use App\Infrastructure\Repository\FournisseurRepository;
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
        $idMagasinSelectionne = $this->valeurOuNull($request, 'id_magasin');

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
