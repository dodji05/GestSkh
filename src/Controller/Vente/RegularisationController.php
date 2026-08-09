<?php

declare(strict_types=1);

namespace App\Controller\Vente;

use App\Application\Command\RegulariserCommandeCommande;
use App\Application\UseCase\RegulariserCommandeUseCase;
use App\Domain\Entity\Commande;
use App\Domain\Entity\User;
use App\Domain\Exception\CommandeDejaRegulariseeException;
use App\Domain\Exception\NumeroBonCommandeDoublonException;
use App\Domain\Service\PerimetreMagasinResolver;
use App\Infrastructure\Repository\BonLivraisonRepository;
use App\Infrastructure\Repository\CommandeRepository;
use App\Infrastructure\Repository\LigneBLRepository;
use App\Infrastructure\Security\Permission;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * UC-M4-04 — régularisation d'un bon de commande (Cas 2, `SBC`) : saisie du
 * véritable numéro de BC du client et de la date de régularisation, sur une
 * `Commande` auto-générée en attente (`Esttraite=1, EstCompleted=0,
 * EstRegularise=0`).
 *
 * Aucune logique métier ici (CLAUDE.md règle 3) : extraction des champs de
 * la requête, contrôle d'accès/cloisonnement et traduction des exceptions
 * métier en réponse HTTP sont tout ce que ce contrôleur fait — les règles
 * RG-VTE-09/10 restent entièrement portées par `RegulariserCommandeUseCase`.
 *
 * `IsGranted` (attribut) volontairement PAS utilisé — même raison que
 * partout ailleurs dans ce module (enum backed → `TypeError`) :
 * `denyAccessUnlessGranted()` avec l'INSTANCE de l'enum.
 *
 * `Permission::REGULARISER_COMMANDE` protège les deux actions : celui qui
 * peut voir la liste des BC en attente doit pouvoir en régulariser un — pas
 * une permission différente qui romprait la cohérence du parcours (même
 * philosophie que `CommandeController::listerLivrables()`/
 * `BonLivraisonController::preparer()`).
 */
final class RegularisationController extends AbstractController
{
    /**
     * UC-M4-04 — listing des BC en attente de régularisation visibles par
     * l'utilisateur, point d'entrée vers `regulariser()`. Cloisonnement déjà
     * appliqué par `CommandeRepository::listerEnAttenteDeRegularisationVisiblesPar()` :
     * rien à filtrer ici, même patron que `CommandeController::listerLivrables()`.
     */
    #[Route('/regularisation', name: 'regularisation_liste', methods: ['GET'])]
    public function liste(
        CommandeRepository $commandeRepository,
        PerimetreMagasinResolver $perimetreMagasinResolver,
    ): Response {
        $this->denyAccessUnlessGranted(Permission::REGULARISER_COMMANDE);

        /** @var User $utilisateur */
        $utilisateur = $this->getUser();
        $perimetre = $perimetreMagasinResolver->pour($utilisateur);

        $commandes = $commandeRepository->listerEnAttenteDeRegularisationVisiblesPar($perimetre);

        return $this->render('vente/regularisation/liste.html.twig', [
            'commandes' => $commandes,
        ]);
    }

    /**
     * Cloisonnement, accès direct par ID (même patron exact que
     * `BonLivraisonController::preparer()`) : `createNotFoundException()` —
     * PAS un 403, qui confirmerait l'existence de la commande à un
     * utilisateur hors périmètre — résolue UNE SEULE FOIS ici, avant la
     * branche GET/POST.
     *
     * Le BL lié n'a PAS de relation Doctrine directe depuis `Commande`
     * (`Commande::getBonLivraisons()` n'existe pas — structure legacy
     * figée, CLAUDE.md règle 1) : résolu via
     * `BonLivraisonRepository::findOneBy(['commande' => $commande])`
     * (méthode héritée de `ServiceEntityRepository`, aucun ajout de
     * méthode dédiée nécessaire). Une commande `SBC` n'a par construction
     * qu'UN SEUL BL lié (`ValiderLivraisonSansBonCommandeUseCase` crée les
     * deux dans la même transaction, un-pour-un) — `findOneBy()` suffit,
     * pas de `findBy()`. Même raisonnement pour ses lignes : `LigneBL` n'a
     * aucune collection inverse sur `BonLivraison` (Dictionnaire A.4,
     * structure legacy figée) — `LigneBLRepository::findBy(['bonLivraison'
     * => $bonLivraison])` (méthode héritée, même patron) les résout pour
     * l'affichage en lecture seule.
     *
     * Exceptions métier traduites séparément (patron RG-REF-07,
     * `TiersController::formulaireClient()`) :
     * - `CommandeDejaRegulariseeException` (RG-VTE-09) : erreur DIRECTE,
     *   pas de réaffichage de formulaire — l'action n'est simplement plus
     *   disponible (la commande a déjà été régularisée, par un autre
     *   utilisateur ou un double-clic, entre l'affichage et la soumission).
     * - `NumeroBonCommandeDoublonException` (RG-VTE-10) : réaffichage du
     *   MÊME formulaire avec `'alerteDoublon' => $exception->getMessage()`,
     *   la saisie déjà tapée reste préservée, case de confirmation
     *   affichée.
     */
    #[Route('/regularisation/{id}', name: 'regularisation_formulaire', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function regulariser(
        string $id,
        Request $request,
        CommandeRepository $commandeRepository,
        BonLivraisonRepository $bonLivraisonRepository,
        LigneBLRepository $ligneBLRepository,
        RegulariserCommandeUseCase $useCase,
        ValidatorInterface $validator,
        PerimetreMagasinResolver $perimetreMagasinResolver,
    ): Response {
        $this->denyAccessUnlessGranted(Permission::REGULARISER_COMMANDE);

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

        // Fix Critical (revue whole-branch, sous-lot ③, finding C-1) :
        // `estVisiblePar()` ne vérifie QUE le cloisonnement magasin, jamais
        // que cette commande est réellement un BC « en attente de
        // régularisation » (SFD UC-M4-04, précondition ; RG-VTE-08). Sans ce
        // contrôle, une commande Cas 1 (`ALC`) du même magasin — ou une
        // commande déjà régularisée par un autre chemin — passait le premier
        // contrôle et affichait le formulaire complet. `estEnAttenteDeRegularisation()`
        // réutilise EXACTEMENT le même triplet de flags que
        // `CommandeRepository::listerEnAttenteDeRegularisationVisiblesPar()`
        // (docblock de la méthode sur l'entité). Même patron 404 que le
        // cloisonnement ci-dessus (pas un 403, pas un formulaire suivi d'un
        // refus au POST — l'action est simplement indisponible).
        if (!$commande->estEnAttenteDeRegularisation()) {
            throw $this->createNotFoundException('Commande introuvable.');
        }

        $bonLivraison = $bonLivraisonRepository->findOneBy(['commande' => $commande]);
        $lignesBL = null !== $bonLivraison ? $ligneBLRepository->findBy(['bonLivraison' => $bonLivraison]) : [];

        $erreurs = [];
        $erreurRegularisation = null;
        $alerteDoublon = null;
        $donnees = null;

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('regulariser', (string) $request->request->get('_csrf_token'))) {
                throw $this->createAccessDeniedException('Jeton CSRF invalide.');
            }

            $donnees = new RegulariserCommandeCommande(
                numeroBonCommande: (string) $request->request->get('numero_bon_commande'),
                dateRegularisation: $this->dateOuNull($request, 'date_regularisation'),
                confirmerMalgreDoublon: '1' === $request->request->get('confirmer_malgre_doublon'),
            );

            $erreurs = $this->extraireMessages($validator->validate($donnees));

            if ([] === $erreurs) {
                try {
                    $useCase->execute($commande, $donnees, $utilisateur->getUserIdentifier());

                    $this->addFlash('success', 'Bon de commande régularisé.');

                    return $this->redirectToRoute('regularisation_liste');
                } catch (CommandeDejaRegulariseeException $exception) {
                    // RG-VTE-09 : action devenue indisponible, erreur
                    // directe — pas de réaffichage de formulaire.
                    $erreurRegularisation = $exception->getMessage();
                } catch (NumeroBonCommandeDoublonException $exception) {
                    // RG-VTE-10 : alerte non bloquante, PAS une erreur de
                    // validation — le formulaire est réaffiché avec la
                    // saisie préservée et une case à cocher pour confirmer
                    // malgré le doublon.
                    $alerteDoublon = $exception->getMessage();
                }
            }
        }

        return $this->render('vente/regularisation/formulaire.html.twig', [
            'commande' => $commande,
            'bonLivraison' => $bonLivraison,
            'lignesBL' => $lignesBL,
            'donnees' => $donnees,
            'erreurs' => $erreurs,
            'erreurRegularisation' => $erreurRegularisation,
            'alerteDoublon' => $alerteDoublon,
        ]);
    }

    /**
     * Même patron que `EntreeStockController::dateOuNull()`/
     * `CommandeController::dateOuNull()` : un `<input type="date">` vide ou
     * mal formé donne `null` — à charge du use case d'appliquer le défaut à
     * aujourd'hui (`RegulariserCommandeCommande`, décision actée en
     * Tâche 1), jamais une erreur 500 sur un format inattendu.
     */
    private function dateOuNull(Request $request, string $champ): ?\DateTimeImmutable
    {
        $valeur = $request->request->get($champ);

        if (null === $valeur || '' === $valeur) {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $valeur);

        return false !== $date ? $date : null;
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
