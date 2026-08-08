<?php

declare(strict_types=1);

namespace App\Controller\Vente;

use App\Application\UseCase\PreparerBonLivraisonUseCase;
use App\Domain\Entity\Commande;
use App\Domain\Entity\User;
use App\Domain\Service\PerimetreMagasinResolver;
use App\Infrastructure\Repository\CommandeRepository;
use App\Infrastructure\Security\Permission;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * UC-M4-01, étape 4 (docs/Lot2/05_SFD) — préparation d'un bon de livraison à
 * partir d'une commande. **T10, LECTURE SEULE** : cette Tâche 3 ne fait
 * qu'AFFICHER le calcul de `PreparerBonLivraisonUseCase` (RG-VTE-24),
 * aucune écriture. La validation/soumission du BL (étapes 5-7) est du
 * ressort de la Tâche 4, qui ajoutera ici (ou complètera ce même contrôleur)
 * l'action `POST` correspondante.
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
     * cohérence du parcours.
     *
     * Cloisonnement, accès direct par ID (patron M3 Tâche 4 /
     * `EntreeStockController::verifierPerimetre()`, revue finale M2
     * finding I-1) : `createNotFoundException()` — PAS un 403, qui
     * confirmerait l'existence de la commande à un utilisateur hors
     * périmètre — appliqué DÈS l'écriture de cette action (pas de fix a
     * posteriori cette fois, contrairement au gap comblé rétroactivement en
     * M3 Tâche 4).
     *
     * Visibilité déléguée à `CommandeRepository::estVisiblePar()` (fix
     * Critical, round 1 de revue de Tâche 3) : même règle qu'au listing
     * `CommandeController::listerLivrables()` — un document `commun` doit
     * rester accessible aux deux magasiniers concernés, pas seulement celui
     * de `Commande.IDMagasin`. Centraliser cette règle dans le repository
     * évite la duplication divergente qui causait le bug initial.
     */
    #[Route('/commandes/{id}/preparer-bl', name: 'bon_livraison_preparer', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function preparer(
        string $id,
        CommandeRepository $commandeRepository,
        PreparerBonLivraisonUseCase $useCase,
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

        $resultat = $useCase->execute($commande);

        return $this->render('vente/bons-livraison/preparer.html.twig', [
            'resultat' => $resultat,
        ]);
    }
}
