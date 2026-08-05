<?php

declare(strict_types=1);

namespace App\Controller\Referentiel;

use App\Application\Command\TransfertProduitCommande;
use App\Application\UseCase\TransfererProduitsUseCase;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\User;
use App\Domain\Exception\TransfertProduitRefuseException;
use App\Infrastructure\Repository\AuditLogRepository;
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
 * UC-M2-05 — transfert d'un ou plusieurs produits entre magasins. Contrôleur
 * séparé de `ProduitController` (au choix de l'implémenteur, brief Tâche 4) :
 * un parcours à trois écrans (sélection → récapitulatif → confirmation) plus
 * l'historique, assez distinct du CRUD simple de `ProduitController` pour
 * mériter son propre fichier.
 *
 * Aucune logique métier ici (CLAUDE.md règle 3) : les trois contrôles
 * RG-REF-11 (même magasin, inventaire en cours), la mise à jour de
 * `Produit.IDMagasin` et l'audit sont tous portés par
 * `TransfererProduitsUseCase`. Ce contrôleur ne fait que valider la forme des
 * commandes, charger les entités par identifiant (accès en lecture, pas une
 * règle) et traduire l'exception métier en message flash.
 *
 * `Permission::TRANSFERER_PRODUIT` (admin seul) protège les trois actions,
 * y compris l'historique : c'est un écran dédié à cette fonctionnalité, pas
 * l'écran général de consultation d'audit (`Permission::CONSULTER_AUDIT`,
 * pas encore construit à ce stade du plan).
 */
final class TransfertProduitController extends AbstractController
{
    /**
     * Écran 1 (sélection) : liste des produits à cocher + magasin de
     * destination. Même soumission POST qui, si la commande est valide,
     * enchaîne directement sur le récapitulatif (écran 2) — pas de
     * redirection intermédiaire, pour ne pas avoir à faire transiter la
     * sélection par la session entre deux requêtes.
     */
    #[Route('/produits/transfert', name: 'produit_transfert_selection', methods: ['GET', 'POST'])]
    public function selection(
        Request $request,
        ValidatorInterface $validator,
        ProduitRepository $produitRepository,
        MagasinRepository $magasinRepository,
        TransfererProduitsUseCase $useCase,
    ): Response {
        $this->denyAccessUnlessGranted(Permission::TRANSFERER_PRODUIT);

        $erreurs = [];
        $commande = null;

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('produit-transfert-selection', (string) $request->request->get('_csrf_token'))) {
                throw $this->createAccessDeniedException('Jeton CSRF invalide.');
            }

            $commande = new TransfertProduitCommande(
                idsProduits: $this->extraireIdsProduits($request),
                idMagasinDestination: $this->valeurOuNull($request, 'id_magasin_destination'),
            );

            $erreurs = $this->extraireMessages($validator->validate($commande));

            if ([] === $erreurs) {
                $magasinDestination = $magasinRepository->find((string) $commande->idMagasinDestination);
                $produits = $produitRepository->trouverParIdentifiants($commande->idsProduits);

                if (!$magasinDestination instanceof Magasin) {
                    $erreurs[] = 'Magasin de destination introuvable.';
                } elseif (count($produits) !== count($commande->idsProduits)) {
                    $erreurs[] = 'Un ou plusieurs produits sélectionnés sont introuvables.';
                } else {
                    $lignes = $useCase->preparerRecapitulatif($produits, $magasinDestination);

                    return $this->render('referentiel/transfert/recapitulatif.html.twig', [
                        'lignes' => $lignes,
                        'magasinDestination' => $magasinDestination,
                        'idsProduits' => $commande->idsProduits,
                    ]);
                }
            }
        }

        return $this->render('referentiel/transfert/selection.html.twig', [
            'produits' => $produitRepository->createQueryBuilder('p')
                ->orderBy('p.reference', 'ASC')
                ->getQuery()
                ->getResult(),
            'magasins' => $magasinRepository->createQueryBuilder('m')
                ->orderBy('m.nomMagasin', 'ASC')
                ->getQuery()
                ->getResult(),
            'commande' => $commande,
            'erreurs' => $erreurs,
        ]);
    }

    /**
     * Écran 3 (confirmation) : soumission du récapitulatif, exécution RÉELLE
     * du transfert. La sélection (identifiants produits + magasin de
     * destination) transite par des champs cachés du formulaire de
     * récapitulatif — revalidée intégralement ici (produits et magasin
     * rechargés depuis leurs identifiants, jamais fait confiance à autre
     * chose que ce que le use case revérifie lui-même).
     */
    #[Route('/produits/transfert/confirmer', name: 'produit_transfert_confirmer', methods: ['POST'])]
    public function confirmer(
        Request $request,
        ProduitRepository $produitRepository,
        MagasinRepository $magasinRepository,
        TransfererProduitsUseCase $useCase,
    ): Response {
        $this->denyAccessUnlessGranted(Permission::TRANSFERER_PRODUIT);

        if (!$this->isCsrfTokenValid('produit-transfert-confirmer', (string) $request->request->get('_csrf_token'))) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }

        $idsProduits = $this->extraireIdsProduits($request);
        $magasinDestination = $magasinRepository->find((string) $request->request->get('id_magasin_destination'));
        $produits = $produitRepository->trouverParIdentifiants($idsProduits);

        if (!$magasinDestination instanceof Magasin || [] === $produits) {
            throw $this->createNotFoundException('Sélection de transfert invalide ou expirée.');
        }

        try {
            /** @var User $utilisateur */
            $utilisateur = $this->getUser();

            $resultat = $useCase->execute($produits, $magasinDestination, $utilisateur->getUserIdentifier());

            $this->addFlash('success', sprintf(
                '%d produit(s) transféré(s) vers %s.',
                count($resultat->produitsTransferes),
                $magasinDestination->getNomMagasin(),
            ));
        } catch (TransfertProduitRefuseException $exception) {
            // Tout ou rien (wrapInTransaction) : RIEN n'a été transféré,
            // pas même les produits du lot traités avant celui en échec.
            $this->addFlash('danger', $exception->getMessage());
        }

        return $this->redirectToRoute('produit_liste');
    }

    /**
     * Écran « historique des transferts » (SFD §2) : construit directement
     * sur les entrées d'audit du transfert (RG-REF-09 : aucun mouvement de
     * stock, donc aucune autre table à interroger). Les magasins sont
     * préchargés en une seule requête (pas de N+1 sur les noms de magasin,
     * table de quelques lignes).
     */
    #[Route('/produits/transfert/historique', name: 'produit_transfert_historique', methods: ['GET'])]
    public function historique(
        AuditLogRepository $auditLogRepository,
        MagasinRepository $magasinRepository,
    ): Response {
        $this->denyAccessUnlessGranted(Permission::TRANSFERER_PRODUIT);

        $entrees = $auditLogRepository->rechercherTransfertsProduits();

        $magasinsParId = [];
        foreach ($magasinRepository->createQueryBuilder('m')->getQuery()->getResult() as $magasin) {
            /** @var Magasin $magasin */
            $magasinsParId[(string) $magasin->getIdMagasin()] = $magasin;
        }

        return $this->render('referentiel/transfert/historique.html.twig', [
            'entrees' => $entrees,
            'magasinsParId' => $magasinsParId,
        ]);
    }

    /**
     * Les cases à cocher sont nommées `ids_produits[{IDProduit}]` (une clé
     * par produit, valeur "1") plutôt que `ids_produits[]` : une case NON
     * cochée n'est simplement pas transmise (comportement HTML standard des
     * cases à cocher), et chaque case a un nom UNIQUE sur la page — condition
     * nécessaire pour que le composant `Form` de Symfony (utilisé par les
     * tests HTTP) associe correctement la valeur à SON produit, plutôt qu'à
     * la position de la case dans le DOM (`ids_produits[]` partagé par 1000+
     * cases ne s'adresse pas par valeur dans ce composant — seuls les
     * boutons radio sont fusionnés en un seul champ à choix multiple).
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
