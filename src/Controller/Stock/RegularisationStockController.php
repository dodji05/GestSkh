<?php

declare(strict_types=1);

namespace App\Controller\Stock;

use App\Application\Command\RegulariserStockCommande;
use App\Application\UseCase\RegulariserStockUseCase;
use App\Domain\Entity\Produit;
use App\Domain\Entity\User;
use App\Domain\Exception\CommentaireObligatoireException;
use App\Domain\Exception\ProduitIntrouvableException;
use App\Domain\Exception\QuantiteInvalideException;
use App\Domain\Exception\RegularisationSansEcartException;
use App\Infrastructure\Repository\MagasinRepository;
use App\Infrastructure\Repository\MouvementStockRepository;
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
 * Régularisation manuelle du stock d'un produit (demande du porteur de
 * projet, 2026-12-15) : admin seul (`Permission::REGULARISER_STOCK`), une
 * nouvelle quantité en stock est saisie, l'écart est calculé — jamais
 * saisi — et journalisé via `GestionnaireStock::regulariserStock()`
 * (`TypeMouvement='REGULARISATION_STOCK'` sur `MouvementStock`, seul moyen
 * de distinguer ces mouvements des mouvements ordinaires).
 *
 * Aucune logique métier ici (CLAUDE.md règle 3) : calcul de l'écart,
 * verrouillage du stock, écriture de `MouvementStock`/`Stock` et audit sont
 * tous portés par `GestionnaireStock`/`RegulariserStockUseCase`.
 */
final class RegularisationStockController extends AbstractController
{
    #[Route('/stock/regularisation', name: 'stock_regularisation_formulaire', methods: ['GET', 'POST'])]
    public function formulaire(
        Request $request,
        ValidatorInterface $validator,
        RegulariserStockUseCase $useCase,
        ProduitRepository $produitRepository,
        StockRepository $stockRepository,
        MouvementStockRepository $mouvementStockRepository,
        MagasinRepository $magasinRepository,
    ): Response {
        $this->denyAccessUnlessGranted(Permission::REGULARISER_STOCK);

        $erreurs = [];
        $idProduitSelectionne = $this->valeurOuNull($request, 'id_produit', enPost: $request->isMethod('POST'));

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('stock-regularisation', (string) $request->request->get('_csrf_token'))) {
                throw $this->createAccessDeniedException('Jeton CSRF invalide.');
            }

            $commande = new RegulariserStockCommande(
                idProduit: $idProduitSelectionne,
                nouvelleQuantite: $this->valeurOuNull($request, 'nouvelle_quantite', enPost: true),
                motif: $this->valeurOuNull($request, 'motif', enPost: true),
            );

            $erreurs = $this->extraireMessages($validator->validate($commande));

            if ([] === $erreurs) {
                try {
                    /** @var User $utilisateur */
                    $utilisateur = $this->getUser();

                    $useCase->execute($commande, $utilisateur->getUserIdentifier());

                    $this->addFlash('success', 'Stock régularisé.');

                    return $this->redirectToRoute('stock_regularisation_formulaire');
                } catch (
                    ProduitIntrouvableException|
                    CommentaireObligatoireException|
                    QuantiteInvalideException|
                    RegularisationSansEcartException $exception
                ) {
                    $erreurs = [$exception->getMessage()];
                }
            }
        }

        $produitSelectionne = null !== $idProduitSelectionne ? $produitRepository->find($idProduitSelectionne) : null;
        $stockActuel = $produitSelectionne instanceof Produit ? $stockRepository->trouverParProduit($produitSelectionne) : null;

        // Historique affiché directement sous le formulaire (demande du
        // porteur de projet, 15/12/2026) : les 20 dernières régularisations,
        // filtrées sur le produit sélectionné s'il y en a un — pas de
        // pagination ici, l'écran dédié (stock_regularisation_historique)
        // reste la référence pour une consultation complète filtrée par
        // période.
        $regularisationsRecentes = $mouvementStockRepository->rechercherParPeriode(
            dateDebut: null,
            dateFin: null,
            magasinsVisibles: $magasinRepository->findBy([], ['nomMagasin' => 'ASC']),
            produit: $produitSelectionne,
            typeMouvement: 'REGULARISATION_STOCK',
        );

        return $this->render('stock/regularisation/formulaire.html.twig', [
            'erreurs' => $erreurs,
            'produits' => $produitRepository->createQueryBuilder('p')->orderBy('p.reference', 'ASC')->getQuery()->getResult(),
            'produitSelectionne' => $produitSelectionne,
            'quantiteActuelle' => $stockActuel?->getQuantiteEnStock() ?? '0',
            'idProduitSelectionne' => $idProduitSelectionne,
            'regularisationsRecentes' => \array_slice($regularisationsRecentes, 0, 20),
        ]);
    }

    /**
     * Historique des régularisations — filtrable par produit et par
     * période. `typeMouvement: 'REGULARISATION_STOCK'` sur
     * `MouvementStockRepository::rechercherParPeriode()` : seul écran du
     * projet à filtrer sur cette valeur, cohérent avec la demande
     * (« ce mvt est unique visible par le super ou l'admin ») — réservé à
     * la même permission que le formulaire, pas à `CONSULTER_AUDIT`.
     */
    #[Route('/stock/regularisations', name: 'stock_regularisation_historique', methods: ['GET'])]
    public function historique(
        Request $request,
        MouvementStockRepository $mouvementStockRepository,
        ProduitRepository $produitRepository,
        MagasinRepository $magasinRepository,
    ): Response {
        $this->denyAccessUnlessGranted(Permission::REGULARISER_STOCK);

        $idProduitFiltre = $this->valeurOuNull($request, 'id_produit', enPost: false);
        $filtreDateDebut = (string) $request->query->get('date_debut', '');
        $filtreDateFin = (string) $request->query->get('date_fin', '');

        $produitFiltre = null !== $idProduitFiltre ? $produitRepository->find($idProduitFiltre) : null;

        $regularisations = $mouvementStockRepository->rechercherParPeriode(
            dateDebut: $this->parseDateDebutDeJournee($filtreDateDebut),
            dateFin: $this->parseFinDeJournee($filtreDateFin),
            // Permission::REGULARISER_STOCK est réservée à ROLE_ADMIN : pas
            // besoin de résoudre un périmètre magasin restreint, l'admin
            // voit toujours tous les magasins.
            magasinsVisibles: $magasinRepository->findBy([], ['nomMagasin' => 'ASC']),
            produit: $produitFiltre,
            typeMouvement: 'REGULARISATION_STOCK',
        );

        return $this->render('stock/regularisation/historique.html.twig', [
            'regularisations' => $regularisations,
            'produits' => $produitRepository->createQueryBuilder('p')->orderBy('p.reference', 'ASC')->getQuery()->getResult(),
            'filtreIdProduit' => $idProduitFiltre,
            'filtreDateDebut' => $filtreDateDebut,
            'filtreDateFin' => $filtreDateFin,
        ]);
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

    private function valeurOuNull(Request $request, string $champ, bool $enPost): ?string
    {
        $valeur = $enPost ? $request->request->get($champ) : $request->query->get($champ);

        return null === $valeur || '' === $valeur ? null : (string) $valeur;
    }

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
}
