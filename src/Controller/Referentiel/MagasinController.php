<?php

declare(strict_types=1);

namespace App\Controller\Referentiel;

use App\Application\Command\ModifierMagasinCommande;
use App\Application\Command\ModifierMagasinierCommande;
use App\Application\UseCase\ModifierMagasinierUseCase;
use App\Application\UseCase\ModifierMagasinUseCase;
use App\Domain\Entity\User;
use App\Infrastructure\Repository\MagasinierRepository;
use App\Infrastructure\Repository\MagasinRepository;
use App\Infrastructure\Security\Permission;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * UC-M2-04 — consultation et modification des magasins et magasiniers.
 *
 * Nom de classe identique à `App\Controller\MagasinController` (JSON,
 * `/magasins`, M0) mais namespace distinct (`Controller\Referentiel`) :
 * aucun conflit de classe, noms de route distincts (`magasins_liste` vs
 * `magasin_liste`).
 *
 * Aucune logique métier ici (CLAUDE.md règle 3) : validation de forme
 * (`Assert`), chargement des fiches à modifier (simple accès en lecture par
 * identifiant) et délégation aux deux use cases. Pas de création possible
 * (décision #7 du plan M2) : `find()` introuvable → 404, jamais une
 * nouvelle fiche.
 *
 * `Permission::GERER_MAGASINS` (admin seul, déjà M1) protège les quatre
 * actions.
 */
final class MagasinController extends AbstractController
{
    #[Route('/referentiel/magasins', name: 'magasins_liste', methods: ['GET'])]
    public function liste(MagasinRepository $magasinRepository, MagasinierRepository $magasinierRepository): Response
    {
        $this->denyAccessUnlessGranted(Permission::GERER_MAGASINS);

        return $this->render('referentiel/magasins/liste.html.twig', [
            'magasins' => $magasinRepository->createQueryBuilder('m')
                ->orderBy('m.nomMagasin', 'ASC')
                ->getQuery()
                ->getResult(),
            'magasiniers' => $magasinierRepository->createQueryBuilder('mg')
                ->orderBy('mg.nom', 'ASC')
                ->getQuery()
                ->getResult(),
        ]);
    }

    #[Route('/referentiel/magasins/{id}/modifier', name: 'magasin_modifier', methods: ['GET', 'POST'])]
    public function formulaireMagasin(
        Request $request,
        ValidatorInterface $validator,
        ModifierMagasinUseCase $useCase,
        MagasinRepository $magasinRepository,
        MagasinierRepository $magasinierRepository,
        string $id,
    ): Response {
        $this->denyAccessUnlessGranted(Permission::GERER_MAGASINS);

        $magasin = $magasinRepository->find($id);
        if (null === $magasin) {
            throw $this->createNotFoundException(sprintf('Magasin %s introuvable.', $id));
        }

        $erreurs = [];
        $commande = null;

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('magasin', (string) $request->request->get('_csrf_token'))) {
                throw $this->createAccessDeniedException('Jeton CSRF invalide.');
            }

            $commande = new ModifierMagasinCommande(
                idMagasin: $id,
                nomMagasin: (string) $request->request->get('nom_magasin'),
                estActive: null !== $request->request->get('est_active'),
                idMagasinier: $this->valeurOuNull($request, 'id_magasinier'),
            );
            $erreurs = $this->extraireMessages($validator->validate($commande));

            if ([] === $erreurs) {
                /** @var User $utilisateur */
                $utilisateur = $this->getUser();

                $useCase->execute($magasin, $commande, $utilisateur->getUserIdentifier());

                $this->addFlash('success', 'Magasin modifié.');

                return $this->redirectToRoute('magasins_liste');
            }
        }

        return $this->render('referentiel/magasins/formulaire.html.twig', [
            'type' => 'magasin',
            'magasin' => $magasin,
            'magasiniers' => $magasinierRepository->createQueryBuilder('mg')
                ->orderBy('mg.nom', 'ASC')
                ->getQuery()
                ->getResult(),
            'commande' => $commande,
            'erreurs' => $erreurs,
            'csrfTokenId' => 'magasin',
        ]);
    }

    #[Route('/referentiel/magasiniers/{id}/modifier', name: 'magasinier_modifier', methods: ['GET', 'POST'])]
    public function formulaireMagasinier(
        Request $request,
        ValidatorInterface $validator,
        ModifierMagasinierUseCase $useCase,
        MagasinierRepository $magasinierRepository,
        string $id,
    ): Response {
        $this->denyAccessUnlessGranted(Permission::GERER_MAGASINS);

        $magasinier = $magasinierRepository->find($id);
        if (null === $magasinier) {
            throw $this->createNotFoundException(sprintf('Magasinier %s introuvable.', $id));
        }

        $erreurs = [];
        $commande = null;

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('magasinier', (string) $request->request->get('_csrf_token'))) {
                throw $this->createAccessDeniedException('Jeton CSRF invalide.');
            }

            $commande = new ModifierMagasinierCommande(
                idMagasinier: $id,
                nom: $this->valeurOuNull($request, 'nom'),
                prenom: $this->valeurOuNull($request, 'prenom'),
                telephone: $this->valeurOuNull($request, 'telephone'),
                type: $this->valeurOuNull($request, 'type'),
                estActive: null !== $request->request->get('est_active'),
            );
            $erreurs = $this->extraireMessages($validator->validate($commande));

            if ([] === $erreurs) {
                $useCase->execute($magasinier, $commande);

                $this->addFlash('success', 'Magasinier modifié.');

                return $this->redirectToRoute('magasins_liste');
            }
        }

        return $this->render('referentiel/magasins/formulaire.html.twig', [
            'type' => 'magasinier',
            'magasinier' => $magasinier,
            'commande' => $commande,
            'erreurs' => $erreurs,
            'csrfTokenId' => 'magasinier',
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

    private function valeurOuNull(Request $request, string $champ): ?string
    {
        $valeur = $request->request->get($champ);

        return null === $valeur || '' === $valeur ? null : (string) $valeur;
    }
}
