<?php

declare(strict_types=1);

namespace App\Controller\Referentiel;

use App\Application\Command\CreerModifierTiersCommande;
use App\Application\UseCase\CreerModifierClientUseCase;
use App\Application\UseCase\CreerModifierFournisseurUseCase;
use App\Domain\Entity\User;
use App\Domain\Exception\SimilariteDetecteeException;
use App\Infrastructure\Repository\ClientRepository;
use App\Infrastructure\Repository\FournisseurRepository;
use App\Infrastructure\Security\Permission;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * UC-M2-03 — création et modification d'un client ou d'un fournisseur.
 *
 * Aucune logique métier ici (CLAUDE.md règle 3) : validation de forme
 * (`Assert`), chargement de la fiche à modifier (simple accès en lecture par
 * identifiant, pas une règle) et traduction de `SimilariteDetecteeException`
 * (RG-REF-07) en alerte non bloquante sont tout ce que ce contrôleur fait.
 * Les deux actions `formulaireClient()`/`formulaireFournisseur()` partagent
 * le même DTO (`CreerModifierTiersCommande`) et le même gabarit Twig
 * (`templates/referentiel/tiers/formulaire.html.twig`), mais chacune
 * s'adresse à son propre use case et à son propre repository — les deux
 * entités ne sont pas symétriques (`Client` a `email`/`codeClient`,
 * `Fournisseur` a `observations`, voir les use cases).
 *
 * `Permission::GERER_TIERS` (secrétaire + admin, déjà M1) protège les cinq
 * actions.
 */
final class TiersController extends AbstractController
{
    #[Route('/tiers', name: 'tiers_liste', methods: ['GET'])]
    public function liste(ClientRepository $clientRepository, FournisseurRepository $fournisseurRepository): Response
    {
        $this->denyAccessUnlessGranted(Permission::GERER_TIERS);

        return $this->render('referentiel/tiers/liste.html.twig', [
            'clients' => $clientRepository->createQueryBuilder('c')
                ->orderBy('c.nom', 'ASC')
                ->getQuery()
                ->getResult(),
            'fournisseurs' => $fournisseurRepository->createQueryBuilder('f')
                ->orderBy('f.nomFournisseur', 'ASC')
                ->getQuery()
                ->getResult(),
        ]);
    }

    #[Route('/tiers/clients/nouveau', name: 'tiers_client_nouveau', methods: ['GET', 'POST'])]
    #[Route('/tiers/clients/{id}/modifier', name: 'tiers_client_modifier', methods: ['GET', 'POST'])]
    public function formulaireClient(
        Request $request,
        ValidatorInterface $validator,
        CreerModifierClientUseCase $useCase,
        ClientRepository $clientRepository,
        ?string $id = null,
    ): Response {
        $this->denyAccessUnlessGranted(Permission::GERER_TIERS);

        $clientExistant = null;
        if (null !== $id) {
            $clientExistant = $clientRepository->find($id);

            if (null === $clientExistant) {
                throw $this->createNotFoundException(sprintf('Client %s introuvable.', $id));
            }
        }

        $erreurs = [];
        $alerteSimilarite = null;
        $commande = null;

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('tiers-client', (string) $request->request->get('_csrf_token'))) {
                throw $this->createAccessDeniedException('Jeton CSRF invalide.');
            }

            $commande = $this->construireCommande($request);
            $erreurs = $this->extraireMessages($validator->validate($commande));

            if ([] === $erreurs) {
                try {
                    /** @var User $utilisateur */
                    $utilisateur = $this->getUser();

                    $useCase->execute($clientExistant, $commande, $utilisateur->getUserIdentifier());

                    $this->addFlash('success', null === $clientExistant ? 'Client créé.' : 'Client modifié.');

                    return $this->redirectToRoute('tiers_liste');
                } catch (SimilariteDetecteeException $exception) {
                    // RG-REF-07 : alerte non bloquante, PAS une erreur de
                    // validation — le formulaire est réaffiché avec la
                    // saisie préservée et une case à cocher pour confirmer
                    // malgré la similarité.
                    $alerteSimilarite = $exception->getMessage();
                }
            }
        }

        return $this->render('referentiel/tiers/formulaire.html.twig', [
            'type' => 'client',
            'tiers' => $clientExistant,
            'commande' => $commande,
            'erreurs' => $erreurs,
            'alerteSimilarite' => $alerteSimilarite,
            'csrfTokenId' => 'tiers-client',
        ]);
    }

    #[Route('/tiers/fournisseurs/nouveau', name: 'tiers_fournisseur_nouveau', methods: ['GET', 'POST'])]
    #[Route('/tiers/fournisseurs/{id}/modifier', name: 'tiers_fournisseur_modifier', methods: ['GET', 'POST'])]
    public function formulaireFournisseur(
        Request $request,
        ValidatorInterface $validator,
        CreerModifierFournisseurUseCase $useCase,
        FournisseurRepository $fournisseurRepository,
        ?string $id = null,
    ): Response {
        $this->denyAccessUnlessGranted(Permission::GERER_TIERS);

        $fournisseurExistant = null;
        if (null !== $id) {
            $fournisseurExistant = $fournisseurRepository->find($id);

            if (null === $fournisseurExistant) {
                throw $this->createNotFoundException(sprintf('Fournisseur %s introuvable.', $id));
            }
        }

        $erreurs = [];
        $alerteSimilarite = null;
        $commande = null;

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('tiers-fournisseur', (string) $request->request->get('_csrf_token'))) {
                throw $this->createAccessDeniedException('Jeton CSRF invalide.');
            }

            $commande = $this->construireCommande($request);
            $erreurs = $this->extraireMessages($validator->validate($commande));

            if ([] === $erreurs) {
                try {
                    /** @var User $utilisateur */
                    $utilisateur = $this->getUser();

                    $useCase->execute($fournisseurExistant, $commande, $utilisateur->getUserIdentifier());

                    $this->addFlash('success', null === $fournisseurExistant ? 'Fournisseur créé.' : 'Fournisseur modifié.');

                    return $this->redirectToRoute('tiers_liste');
                } catch (SimilariteDetecteeException $exception) {
                    $alerteSimilarite = $exception->getMessage();
                }
            }
        }

        return $this->render('referentiel/tiers/formulaire.html.twig', [
            'type' => 'fournisseur',
            'tiers' => $fournisseurExistant,
            'commande' => $commande,
            'erreurs' => $erreurs,
            'alerteSimilarite' => $alerteSimilarite,
            'csrfTokenId' => 'tiers-fournisseur',
        ]);
    }

    private function construireCommande(Request $request): CreerModifierTiersCommande
    {
        return new CreerModifierTiersCommande(
            idTiers: $this->valeurOuNull($request, 'id_tiers'),
            nom: (string) $request->request->get('nom'),
            numeroIfu: $this->valeurOuNull($request, 'numero_ifu'),
            telephone: $this->valeurOuNull($request, 'telephone'),
            email: $this->valeurOuNull($request, 'email'),
            codeClient: $this->valeurOuNull($request, 'code_client'),
            observations: $this->valeurOuNull($request, 'observations'),
            confirmerMalgreSimilarite: '1' === $request->request->get('confirmer_malgre_similarite'),
        );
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
