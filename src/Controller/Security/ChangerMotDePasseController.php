<?php

declare(strict_types=1);

namespace App\Controller\Security;

use App\Application\Command\ChangerMotDePasseCommande;
use App\Application\UseCase\ChangerMotDePasseUseCase;
use App\Domain\Entity\User;
use App\Domain\Exception\MotDePasseInvalideException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * UC-M1-03 — GET affiche le formulaire, POST délègue au use case. Aucune
 * logique métier ici (CLAUDE.md règle 3) : la vérification de l'ancien mot de
 * passe, la contrainte de force et l'audit sont tous portés par
 * ChangerMotDePasseUseCase / ChangerMotDePasseCommande.
 */
final class ChangerMotDePasseController extends AbstractController
{
    #[Route('/changer-mot-de-passe', name: 'app_changer_mot_de_passe', methods: ['GET', 'POST'])]
    public function __invoke(
        Request $request,
        ValidatorInterface $validator,
        ChangerMotDePasseUseCase $useCase,
    ): Response {
        /** @var User $user */
        $user = $this->getUser();

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('submit', (string) $request->request->get('_csrf_token'))) {
                throw $this->createAccessDeniedException('Jeton CSRF invalide.');
            }

            $commande = new ChangerMotDePasseCommande(
                ancienMotDePasse: (string) $request->request->get('ancien_mot_de_passe'),
                nouveauMotDePasse: (string) $request->request->get('nouveau_mot_de_passe'),
                confirmationNouveauMotDePasse: (string) $request->request->get('confirmation_nouveau_mot_de_passe'),
            );

            $erreurs = $this->extraireMessages($validator->validate($commande));

            if ($erreurs === []) {
                try {
                    $useCase->execute($user, $commande);

                    $this->addFlash('success', 'Mot de passe modifié.');

                    // Pas de route d'accueil définie à ce stade du projet
                    // (M2+ non développés) : '/' est la cible par défaut du
                    // pare-feu après une authentification (security.yaml).
                    return $this->redirect('/');
                } catch (MotDePasseInvalideException $exception) {
                    $erreurs = [$exception->getMessage()];
                }
            }

            return $this->render('security/changer_mot_de_passe.html.twig', [
                'erreurs' => $erreurs,
            ]);
        }

        return $this->render('security/changer_mot_de_passe.html.twig', [
            'erreurs' => [],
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
}
