<?php

declare(strict_types=1);

namespace App\Controller\Vente;

use App\Application\Command\LigneBonLivraisonCommande;
use App\Application\Command\ValiderBonLivraisonCommande;
use App\Application\UseCase\PreparerBonLivraisonUseCase;
use App\Application\UseCase\ValiderBonLivraisonUseCase;
use App\Domain\Entity\Commande;
use App\Domain\Entity\User;
use App\Domain\Exception\LigneRequiseException;
use App\Domain\Exception\NumeroBonLivraisonExistantException;
use App\Domain\Exception\ProduitMagasinIncompatibleException;
use App\Domain\Exception\QuantiteLivreeExcedentaireException;
use App\Domain\Exception\StockInsuffisantException;
use App\Domain\Service\PerimetreMagasinResolver;
use App\Infrastructure\Repository\CommandeRepository;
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

        return $this->render('vente/bons-livraison/preparer.html.twig', [
            'resultat' => $resultat,
            'erreurs' => $erreurs,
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
