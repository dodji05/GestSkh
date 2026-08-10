<?php

declare(strict_types=1);

namespace App\Controller\Inventaire;

use App\Application\Command\CreerInventaireCommande;
use App\Application\Command\LigneComptageCommande;
use App\Application\Command\LigneInventaireCommande;
use App\Application\Command\SaisirComptageCommande;
use App\Application\UseCase\AnnulerInventaireUseCase;
use App\Application\UseCase\CreerInventaireUseCase;
use App\Application\UseCase\SaisirComptageUseCase;
use App\Application\UseCase\ValiderInventaireUseCase;
use App\Domain\Entity\Inventaire;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\User;
use App\Domain\Exception\CommentaireObligatoireException;
use App\Domain\Exception\InventaireEnCoursException;
use App\Domain\Exception\InventaireNonEnCoursException;
use App\Domain\Exception\MagasinObligatoireException;
use App\Domain\Exception\ProduitDejaDansInventaireException;
use App\Domain\Exception\ProduitMagasinIncompatibleException;
use App\Domain\Exception\QuantiteInvalideException;
use App\Domain\Service\PerimetreMagasin;
use App\Domain\Service\PerimetreMagasinResolver;
use App\Infrastructure\Repository\InventaireRepository;
use App\Infrastructure\Repository\LigneInventaireRepository;
use App\Infrastructure\Repository\MagasinRepository;
use App\Infrastructure\Repository\ProduitRepository;
use App\Infrastructure\Security\Permission;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Tâche 4 (M6) — contrôleur et point d'entrée HTTP des quatre use cases du
 * module Inventaires (Tâches 1-3, déjà validées). Patron identique à
 * `EntreeStockController` (M3, contrôleur de référence explicitement désigné
 * par le brief) : `IsGranted` (attribut) N'EST PAS utilisé — même raison que
 * partout ailleurs dans le projet (`Permission` est un enum backed,
 * l'attribut ne peut pas le recevoir) — `denyAccessUnlessGranted()`/`isGranted()`
 * avec l'INSTANCE de l'enum est l'usage réel attendu. Cloisonnement IDOR via
 * `verifierPerimetre()` + `createNotFoundException()` (jamais
 * `createAccessDeniedException()` pour un accès direct par ID hors périmètre
 * — ne pas confirmer l'existence d'une ressource à qui n'a pas le droit de la
 * voir), `magasinsVisiblesPar()` pour restreindre les sélecteurs de magasin.
 *
 * Aucune règle métier ici (CLAUDE.md règle 3) : les 4 use cases (`CreerInventaireUseCase`,
 * `SaisirComptageUseCase`, `ValiderInventaireUseCase`, `AnnulerInventaireUseCase`)
 * portent déjà RG-INV-01 à -12 en intégralité. Ce contrôleur ne fait QUE
 * validation de forme, permissions, cloisonnement, extraction de requête et
 * rendu. Les messages d'erreur affichés sont ceux, déjà exacts (CLAUDE.md
 * règle 8), des exceptions catchées ci-dessous — jamais réécrits.
 *
 * DÉCISION — `valider()` suit le MÊME patron GET+POST (écran de confirmation
 * dédié, sur la même route) que `annuler()`, plutôt qu'un simple
 * `onsubmit="return confirm(...)"` JavaScript (brief, section Templates :
 * ambiguïté explicitement laissée à l'implémenteur, « à toi de trancher en
 * documentant »). Justification : le brief lui-même relève que le patron du
 * projet pour TOUTES les actions destructives/significatives précédentes
 * (`EntreeStockController::annuler()`, `BonLivraisonController::annuler()`)
 * est un écran GET dédié — un `confirm()` JS serait une incohérence
 * introduite sans raison fonctionnelle. La validation d'un inventaire est
 * IRRÉVERSIBLE (RG-INV-10 : aucune transition sortante depuis `VALIDE`) et
 * génère des mouvements de stock (RG-INV-09) — une action au moins aussi
 * significative que l'annulation, qui bénéficie déjà de cet écran. Chaque
 * action garde son propre jeton CSRF nommé (`'inventaire-valider-'.$id`,
 * `'inventaire-annuler-'.$id`), jamais un jeton `submit` générique partagé.
 */
final class InventaireController extends AbstractController
{
    /**
     * Nombre de lignes vierges affichées par défaut en mode « sélection de
     * produits précis » du formulaire de création — même patron/justification
     * que `EntreeStockController::NOMBRE_LIGNES_FORMULAIRE` (M3) : pas de
     * mécanisme d'ajout de ligne en JavaScript, un formulaire à nombre fixe
     * de lignes suffit, les lignes vides sont ignorées silencieusement.
     */
    private const NOMBRE_LIGNES_FORMULAIRE = 10;

    /**
     * UC-M6-05 (implicite) : liste des inventaires visibles par
     * l'utilisateur — aucune permission de consultation séparée n'est
     * documentée pour ce module (contrairement à M4/M3, brief) : la même
     * permission que la création/saisie couvre aussi la consultation de la
     * liste.
     */
    #[Route('/inventaires', name: 'inventaire_liste', methods: ['GET'])]
    public function liste(
        InventaireRepository $inventaireRepository,
        PerimetreMagasinResolver $perimetreMagasinResolver,
    ): Response {
        $this->denyAccessUnlessGranted(Permission::CREER_SAISIR_INVENTAIRE);

        /** @var User $utilisateur */
        $utilisateur = $this->getUser();
        $perimetre = $perimetreMagasinResolver->pour($utilisateur);

        return $this->render('inventaire/liste.html.twig', [
            'inventaires' => $inventaireRepository->listerVisiblesPar($perimetre),
        ]);
    }

    /**
     * UC-M6-01 — création d'un inventaire : sélecteur de magasin restreint au
     * périmètre (même patron `id_magasin` en GET pour le sélecteur, POST pour
     * la soumission, que `EntreeStockController::formulaire()`), sélection de
     * produits précis OU case « tout le magasin » (`lignes` vide envoyée au
     * DTO = peuplement complet, décision déjà actée en Tâche 1/2).
     */
    #[Route('/inventaires/nouveau', name: 'inventaire_nouveau', methods: ['GET', 'POST'])]
    public function creer(
        Request $request,
        CreerInventaireUseCase $useCase,
        MagasinRepository $magasinRepository,
        ProduitRepository $produitRepository,
        PerimetreMagasinResolver $perimetreMagasinResolver,
    ): Response {
        $this->denyAccessUnlessGranted(Permission::CREER_SAISIR_INVENTAIRE);

        /** @var User $utilisateur */
        $utilisateur = $this->getUser();
        $perimetre = $perimetreMagasinResolver->pour($utilisateur);

        $erreurs = [];

        // Même patron que EntreeStockController::formulaire() (finding
        // Critical, revue Tâche 2 de M3) : le sélecteur de magasin est en
        // GET (auto-submit), la soumission en POST — sources différentes
        // selon la méthode HTTP.
        $idMagasinSelectionne = $request->isMethod('POST')
            ? $this->valeurOuNull($request, 'id_magasin')
            : $this->valeurOuNullQuery($request, 'id_magasin');

        $toutLeMagasin = true;
        $lignesSelectionnees = [];

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('inventaire-creer', (string) $request->request->get('_csrf_token'))) {
                throw $this->createAccessDeniedException('Jeton CSRF invalide.');
            }

            // Contrôle d'accès en ÉCRITURE (même patron/justification que
            // EntreeStockController::formulaire(), finding Critical Tâche 4
            // de M3) : le sélecteur restreint côté gabarit n'empêche qu'une
            // sélection via l'UI, un POST forgé pourrait viser un magasin
            // hors périmètre.
            if (null !== $idMagasinSelectionne && !$perimetre->peutVoirMagasin($idMagasinSelectionne)) {
                throw $this->createAccessDeniedException('Magasin non autorisé.');
            }

            $toutLeMagasin = '1' === $request->request->get('tout_le_magasin');
            $lignesSelectionnees = $toutLeMagasin ? [] : $this->extraireLignes($request);

            $commande = new CreerInventaireCommande(
                idMagasin: $idMagasinSelectionne,
                date: $this->dateOuNull($request, 'date_inventaire'),
                commentaire: $this->valeurOuNull($request, 'commentaire'),
                lignes: $lignesSelectionnees,
            );

            try {
                $inventaire = $useCase->execute($commande, $utilisateur->getUserIdentifier());

                $this->addFlash('success', \sprintf('Inventaire %s créé.', (string) $inventaire->getNumInventaire()));

                return $this->redirectToRoute('inventaire_comptage', ['id' => $inventaire->getIdInventaire()]);
            } catch (
                MagasinObligatoireException|
                InventaireEnCoursException|
                ProduitMagasinIncompatibleException|
                ProduitDejaDansInventaireException $exception
            ) {
                $erreurs = [$exception->getMessage()];
            }
        }

        $magasin = null !== $idMagasinSelectionne ? $magasinRepository->find($idMagasinSelectionne) : null;

        return $this->render('inventaire/formulaire.html.twig', [
            'erreurs' => $erreurs,
            'magasins' => $this->magasinsVisiblesPar($perimetre, $magasinRepository),
            'produits' => $magasin instanceof Magasin ? $produitRepository->trouverParMagasin($magasin) : [],
            'idMagasinSelectionne' => $idMagasinSelectionne,
            'toutLeMagasin' => $toutLeMagasin,
            'nombreLignes' => self::NOMBRE_LIGNES_FORMULAIRE,
        ]);
    }

    /**
     * UC-M6-02 — saisie du comptage d'un inventaire `EN_COURS` : résolution
     * + cloisonnement (`verifierPerimetre()`) AVANT tout traitement, GET
     * comme POST — même patron que `EntreeStockController::modifier()`.
     */
    #[Route('/inventaires/{id}/comptage', name: 'inventaire_comptage', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function comptage(
        string $id,
        Request $request,
        InventaireRepository $inventaireRepository,
        LigneInventaireRepository $ligneInventaireRepository,
        SaisirComptageUseCase $useCase,
        PerimetreMagasinResolver $perimetreMagasinResolver,
    ): Response {
        $this->denyAccessUnlessGranted(Permission::CREER_SAISIR_INVENTAIRE);

        $inventaire = $inventaireRepository->find($id);

        if (!$inventaire instanceof Inventaire) {
            throw $this->createNotFoundException('Inventaire introuvable.');
        }

        $this->verifierPerimetre($inventaire, $perimetreMagasinResolver);

        $erreurs = [];

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('inventaire-comptage-'.$id, (string) $request->request->get('_csrf_token'))) {
                throw $this->createAccessDeniedException('Jeton CSRF invalide.');
            }

            $commande = new SaisirComptageCommande(lignes: $this->extraireLignesComptage($request));

            try {
                /** @var User $utilisateur */
                $utilisateur = $this->getUser();

                $useCase->execute($inventaire, $commande, $utilisateur->getUserIdentifier());

                $this->addFlash('success', 'Comptage enregistré.');

                return $this->redirectToRoute('inventaire_comptage', ['id' => $id]);
            } catch (InventaireNonEnCoursException|QuantiteInvalideException $exception) {
                $erreurs = [$exception->getMessage()];

                // Rien n'a été écrit, l'entité en mémoire reste cohérente
                // avec la base (patron EntreeStockController::modifier()) —
                // pas de rechargement nécessaire ici, aucune écriture
                // partielle n'a pu se produire (transaction manuelle du use
                // case, tout ou rien).
            }
        }

        return $this->render('inventaire/comptage.html.twig', [
            'inventaire' => $inventaire,
            'lignes' => $ligneInventaireRepository->trouverParInventaire($inventaire),
            'erreurs' => $erreurs,
        ]);
    }

    /**
     * UC-M6-03 — validation d'un inventaire `EN_COURS` : écran GET de
     * confirmation (récapitulatif des lignes comptées) + exécution POST sur
     * la MÊME route, patron `BonLivraisonController::annuler()` (voir
     * docblock de la classe pour la justification de ce choix pour
     * `valider()`).
     */
    #[Route('/inventaires/{id}/valider', name: 'inventaire_valider', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function valider(
        string $id,
        Request $request,
        InventaireRepository $inventaireRepository,
        LigneInventaireRepository $ligneInventaireRepository,
        ValiderInventaireUseCase $useCase,
        PerimetreMagasinResolver $perimetreMagasinResolver,
    ): Response {
        // RG-INV-12 : message EXACT (CLAUDE.md règle 8), copié depuis
        // docs/Lot2/07_Matrice_Regles_Metier.md — ne pas paraphraser.
        $this->denyAccessUnlessGranted(Permission::VALIDER_INVENTAIRE, null, "Vous n'êtes pas autorisé à valider un inventaire.");

        $inventaire = $inventaireRepository->find($id);

        if (!$inventaire instanceof Inventaire) {
            throw $this->createNotFoundException('Inventaire introuvable.');
        }

        $this->verifierPerimetre($inventaire, $perimetreMagasinResolver);

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('inventaire-valider-'.$id, (string) $request->request->get('_csrf_token'))) {
                throw $this->createAccessDeniedException('Jeton CSRF invalide.');
            }

            try {
                /** @var User $utilisateur */
                $utilisateur = $this->getUser();

                $useCase->execute($inventaire, $utilisateur->getUserIdentifier());

                $this->addFlash('success', 'Inventaire validé.');

                return $this->redirectToRoute('inventaire_liste');
            } catch (InventaireNonEnCoursException|CommentaireObligatoireException $exception) {
                $this->addFlash('danger', $exception->getMessage());

                // RG-INV-07 : un écart non commenté renvoie vers le comptage
                // (pas vers ce récapitulatif de validation) — c'est là que le
                // commentaire manquant se saisit, même logique que le retour
                // au récapitulatif de `EntreeStockController::annuler()`
                // (retour à l'écran où l'utilisateur peut agir sur le refus).
                return $this->redirectToRoute('inventaire_comptage', ['id' => $id]);
            }
        }

        return $this->render('inventaire/confirmation-validation.html.twig', [
            'inventaire' => $inventaire,
            'lignes' => $ligneInventaireRepository->trouverParInventaire($inventaire),
        ]);
    }

    /**
     * UC-M6-04 — annulation d'un inventaire `EN_COURS` : écran GET de
     * confirmation + exécution POST sur la MÊME route, patron EXACT de
     * `BonLivraisonController::annuler()` (brief) — jamais un lien GET
     * destructif.
     */
    #[Route('/inventaires/{id}/annuler', name: 'inventaire_annuler', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function annuler(
        string $id,
        Request $request,
        InventaireRepository $inventaireRepository,
        LigneInventaireRepository $ligneInventaireRepository,
        AnnulerInventaireUseCase $useCase,
        PerimetreMagasinResolver $perimetreMagasinResolver,
    ): Response {
        $this->denyAccessUnlessGranted(Permission::ANNULER_INVENTAIRE);

        $inventaire = $inventaireRepository->find($id);

        if (!$inventaire instanceof Inventaire) {
            throw $this->createNotFoundException('Inventaire introuvable.');
        }

        $this->verifierPerimetre($inventaire, $perimetreMagasinResolver);

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('inventaire-annuler-'.$id, (string) $request->request->get('_csrf_token'))) {
                throw $this->createAccessDeniedException('Jeton CSRF invalide.');
            }

            try {
                /** @var User $utilisateur */
                $utilisateur = $this->getUser();

                $useCase->execute($inventaire, $utilisateur->getUserIdentifier());

                $this->addFlash('success', 'Inventaire annulé.');

                return $this->redirectToRoute('inventaire_liste');
            } catch (InventaireNonEnCoursException $exception) {
                $this->addFlash('danger', $exception->getMessage());

                return $this->redirectToRoute('inventaire_liste');
            }
        }

        return $this->render('inventaire/confirmation-annulation.html.twig', [
            'inventaire' => $inventaire,
            'lignes' => $ligneInventaireRepository->trouverParInventaire($inventaire),
        ]);
    }

    /**
     * Cloisonnement (même patron que `EntreeStockController::verifierPerimetre()`) :
     * `createNotFoundException()`, jamais un 403, pour ne pas confirmer
     * l'existence de l'inventaire à un utilisateur hors périmètre (accès
     * direct par ID, IDOR).
     */
    private function verifierPerimetre(Inventaire $inventaire, PerimetreMagasinResolver $perimetreMagasinResolver): void
    {
        /** @var User $utilisateur */
        $utilisateur = $this->getUser();
        $perimetre = $perimetreMagasinResolver->pour($utilisateur);

        $idMagasin = $inventaire->getMagasin()?->getIdMagasin();

        if (null === $idMagasin || !$perimetre->peutVoirMagasin($idMagasin)) {
            throw $this->createNotFoundException('Inventaire introuvable.');
        }
    }

    /**
     * Liste des magasins sélectionnables dans le formulaire de création :
     * tous pour un administrateur, uniquement ceux du périmètre sinon — même
     * patron que `EntreeStockController::magasinsVisiblesPar()`.
     *
     * @return list<Magasin>
     */
    private function magasinsVisiblesPar(PerimetreMagasin $perimetre, MagasinRepository $magasinRepository): array
    {
        if ($perimetre->estAdministrateur) {
            return $magasinRepository->findBy([], ['nomMagasin' => 'ASC']);
        }

        if ([] === $perimetre->idsMagasinsVisibles) {
            return [];
        }

        return $magasinRepository->findBy(['idMagasin' => $perimetre->idsMagasinsVisibles], ['nomMagasin' => 'ASC']);
    }

    /**
     * @return list<LigneInventaireCommande>
     */
    private function extraireLignes(Request $request): array
    {
        $lignesBrutes = $request->request->all('lignes');

        $lignes = [];
        foreach ($lignesBrutes as $ligneBrute) {
            $idProduit = is_array($ligneBrute) ? (string) ($ligneBrute['id_produit'] ?? '') : '';

            // Ligne vierge (formulaire à nombre fixe de lignes, même patron
            // que EntreeStockController::extraireLignes()) : ignorée
            // silencieusement.
            if ('' === $idProduit) {
                continue;
            }

            $lignes[] = new LigneInventaireCommande(idProduit: $idProduit);
        }

        return $lignes;
    }

    /**
     * @return list<LigneComptageCommande>
     */
    private function extraireLignesComptage(Request $request): array
    {
        $lignesBrutes = $request->request->all('lignes');

        $lignes = [];
        foreach ($lignesBrutes as $ligneBrute) {
            $idLigneInventaire = is_array($ligneBrute) ? (string) ($ligneBrute['id_ligne_inventaire'] ?? '') : '';
            $quantiteComptee = is_array($ligneBrute) ? (string) ($ligneBrute['quantite_comptee'] ?? '') : '';
            $commentaire = is_array($ligneBrute) ? (string) ($ligneBrute['commentaire'] ?? '') : '';

            // Une ligne sans quantité saisie n'est pas une saisie de
            // comptage pour ce produit (formulaire pré-rempli avec toutes
            // les lignes de l'inventaire, comptage encore partiel autorisé
            // par RG-INV-08) : ignorée silencieusement, pas une erreur.
            if ('' === $idLigneInventaire || '' === $quantiteComptee) {
                continue;
            }

            $lignes[] = new LigneComptageCommande(
                idLigneInventaire: $idLigneInventaire,
                quantiteComptee: $quantiteComptee,
                commentaire: '' === $commentaire ? null : $commentaire,
            );
        }

        return $lignes;
    }

    private function valeurOuNull(Request $request, string $champ): ?string
    {
        $valeur = $request->request->get($champ);

        return null === $valeur || '' === $valeur ? null : (string) $valeur;
    }

    private function valeurOuNullQuery(Request $request, string $champ): ?string
    {
        $valeur = $request->query->get($champ);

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
