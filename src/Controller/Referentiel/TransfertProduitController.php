<?php

declare(strict_types=1);

namespace App\Controller\Referentiel;

use App\Application\Command\TransfertProduitCommande;
use App\Application\UseCase\TransfererProduitsUseCase;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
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
     * destination) transite par des champs cachés/cases à cocher du
     * formulaire de récapitulatif — revalidée intégralement ici (produits et
     * magasin rechargés depuis leurs identifiants, jamais fait confiance à
     * autre chose que ce que le use case revérifie lui-même).
     *
     * Revue de la Tâche 4 : en cas de refus RG-REF-11 sur UN produit du lot
     * (tout ou rien — rien n'est transféré), on NE redirige PLUS vers la
     * liste des produits. On réaffiche le récapitulatif (200, même sélection
     * complète) avec un message identifiant le produit fautif — l'utilisateur
     * n'a alors qu'à décocher CE produit précis et confirmer à nouveau, sans
     * ressaisir tout le lot depuis l'écran de sélection.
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

            return $this->redirectToRoute('produit_liste');
        } catch (TransfertProduitRefuseException $exception) {
            // Tout ou rien : RIEN n'a été transféré, pas même les produits
            // du lot traités avant celui en échec (TransfererProduitsUseCase::execute()
            // a annulé la transaction). Sélection préservée : on réaffiche
            // le récapitulatif complet, pas une redirection qui la perdrait.
            //
            // $produits est rechargé À NEUF plutôt que réutilisé tel quel :
            // les objets déjà en main peuvent porter, EN MÉMOIRE seulement,
            // le magasin de destination pour un produit du lot traité AVEC
            // SUCCÈS avant l'échec du suivant (rollback SQL, mais un simple
            // ROLLBACK ne "dé-fait" jamais un setMagasin() déjà exécuté sur
            // l'objet PHP) — afficher CES objets montrerait un magasin actuel
            // FAUX. Une requête neuve (le use case a détaché toutes les
            // entités via clear(), sans fermer l'EntityManager) revient
            // chercher l'état RÉEL, post-rollback, en base.
            $produitsActuels = $produitRepository->trouverParIdentifiants($idsProduits);
            $lignes = $useCase->preparerRecapitulatif($produitsActuels, $magasinDestination);

            return $this->render('referentiel/transfert/recapitulatif.html.twig', [
                'lignes' => $lignes,
                'magasinDestination' => $magasinDestination,
                'erreur' => $this->messageAvecProduitFautif($exception),
            ]);
        }
    }

    /**
     * Enrichit le message d'exception (laissé EXACTEMENT tel quel — matrice
     * des règles, CLAUDE.md règle 8) avec la référence et le libellé du
     * produit fautif, quand `TransfererProduitsUseCase` l'a fourni.
     */
    private function messageAvecProduitFautif(TransfertProduitRefuseException $exception): string
    {
        $produit = $exception->getProduit();

        if (!$produit instanceof Produit) {
            return $exception->getMessage();
        }

        return sprintf(
            'Produit %s (%s) : %s',
            $produit->getReference(),
            $produit->getLibelle(),
            $exception->getMessage(),
        );
    }

    /**
     * Écran « historique des transferts » (SFD §2) : construit directement
     * sur les entrées d'audit du transfert (RG-REF-09 : aucun mouvement de
     * stock, donc aucune autre table à interroger). Les magasins sont
     * préchargés en une seule requête (pas de N+1 sur les noms de magasin,
     * table de quelques lignes).
     *
     * Revue de la Tâche 4 : « filtrable par période et par magasin »
     * (docs/00_REVISION_v2.1_Transfert_CodesBarres.md §2) — deux filtres
     * optionnels, lus en query string (GET, pas de CSRF nécessaire pour une
     * simple lecture filtrée) et appliqués par
     * `AuditLogRepository::rechercherTransfertsProduits()`, jamais en
     * mémoire ici.
     */
    #[Route('/produits/transfert/historique', name: 'produit_transfert_historique', methods: ['GET'])]
    public function historique(
        Request $request,
        AuditLogRepository $auditLogRepository,
        MagasinRepository $magasinRepository,
    ): Response {
        $this->denyAccessUnlessGranted(Permission::TRANSFERER_PRODUIT);

        $filtreDateDebut = (string) $request->query->get('date_debut', '');
        $filtreDateFin = (string) $request->query->get('date_fin', '');
        $filtreIdMagasin = $this->valeurOuNullQuery($request, 'id_magasin');

        $entrees = $auditLogRepository->rechercherTransfertsProduits(
            dateDebut: $this->parseDateDebutDeJournee($filtreDateDebut),
            dateFin: $this->parseFinDeJournee($filtreDateFin),
            idMagasin: $filtreIdMagasin,
        );

        $magasins = $magasinRepository->createQueryBuilder('m')
            ->orderBy('m.nomMagasin', 'ASC')
            ->getQuery()
            ->getResult();

        $magasinsParId = [];
        foreach ($magasins as $magasin) {
            /** @var Magasin $magasin */
            $magasinsParId[(string) $magasin->getIdMagasin()] = $magasin;
        }

        return $this->render('referentiel/transfert/historique.html.twig', [
            'entrees' => $entrees,
            'magasinsParId' => $magasinsParId,
            'magasins' => $magasins,
            'filtreDateDebut' => $filtreDateDebut,
            'filtreDateFin' => $filtreDateFin,
            'filtreIdMagasin' => $filtreIdMagasin,
        ]);
    }

    /**
     * `date_debut` (format `YYYY-MM-DD`, `<input type="date">`) interprété
     * comme le tout début de la journée (00:00:00) — filtre inclusif.
     */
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

    /**
     * `date_fin` interprété comme la toute fin de la journée (23:59:59) —
     * sans cela, une date de fin filtrerait à tort tout ce qui a été
     * enregistré APRÈS minuit ce jour-là.
     */
    private function parseFinDeJournee(string $valeur): ?\DateTimeImmutable
    {
        if ('' === $valeur) {
            return null;
        }

        try {
            return new \DateTimeImmutable($valeur.' 23:59:59.999999');
        } catch (\Exception) {
            return null;
        }
    }

    private function valeurOuNullQuery(Request $request, string $champ): ?string
    {
        $valeur = $request->query->get($champ);

        return null === $valeur || '' === $valeur ? null : (string) $valeur;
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
