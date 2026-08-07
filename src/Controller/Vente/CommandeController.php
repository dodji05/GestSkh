<?php

declare(strict_types=1);

namespace App\Controller\Vente;

use App\Application\Command\CreerCommandeCommande;
use App\Application\Command\LigneCommandeCommande;
use App\Application\UseCase\CreerCommandeUseCase;
use App\Domain\Entity\Produit;
use App\Domain\Entity\User;
use App\Domain\Exception\ClientObligatoireException;
use App\Domain\Exception\LigneRequiseException;
use App\Domain\Exception\ProduitMagasinIncompatibleException;
use App\Domain\Exception\QuantiteInvalideException;
use App\Domain\Service\EtatCommandeCalculateur;
use App\Domain\Service\PerimetreMagasin;
use App\Domain\Service\PerimetreMagasinResolver;
use App\Infrastructure\Repository\ClientRepository;
use App\Infrastructure\Repository\ProduitRepository;
use App\Infrastructure\Security\Permission;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * UC-M4-01, étapes 1-3 — création d'un bon de commande (Cas 1, `ALC`).
 * Porte aussi `listerLivrables()` (étape 4, T10 — Tâche 3) : listing des
 * commandes non soldées, lecture seule, ajouté ici plutôt que dans un
 * contrôleur séparé pour rester à côté de `Commande` (même entité), à la
 * différence de la préparation/validation du BL elle-même
 * (`BonLivraisonController`, nouvelle entité).
 * Aucune logique métier ici (CLAUDE.md règle 3) : extraction des champs de
 * la requête, contrôle d'accès et rendu sont tout ce que ce contrôleur fait.
 * Les règles RG-VTE (client/lignes obligatoires, quantité, cohérence
 * produit/magasin, audit) sont toutes portées par `CreerCommandeUseCase`.
 *
 * `IsGranted` (attribut) n'est PAS utilisé : même raison que
 * `EntreeStockController`/`ProduitController` (enum backed passé à
 * l'attribut provoque un `TypeError`) — `denyAccessUnlessGranted()` avec
 * l'INSTANCE de l'enum est l'usage réel attendu.
 *
 * **Décision #1bis (revue post-Tâche 1)** : AUCUN sélecteur de magasin sur
 * ce formulaire — contraire à `EntreeStockController::formulaire()` (M3).
 * C'est le SÉLECTEUR DE PRODUITS qui est restreint au périmètre de
 * l'utilisateur (`ProduitRepository::listerVisiblesPar()`, M2/M3) : un
 * non-admin ne voit que les produits de son propre magasin, sauf si
 * `commun` est coché (sélecteur étendu à tous les produits, cohérent avec
 * le sens de ce flag — pas de mécanisme JS de rechargement dynamique, décision
 * #4 de M3 reconduite : garder le formulaire simple, tous les produits
 * (restreints ou non selon `commun`) sont chargés d'entrée).
 *
 * **Cloisonnement, décision #4 (documentée dans le rapport de Tâche 2)** :
 * défense en profondeur posée ICI, avant tout appel au use case — même
 * patron EXACT que le fix Critical de `EntreeStockController::formulaire()`
 * (M3 Tâche 4) : un produit soumis (via une requête forgée) hors du
 * périmètre magasin de l'utilisateur non-admin est refusé
 * (`createAccessDeniedException()`, 403) AVANT toute écriture — que
 * `commun` soit coché ou non, ce cloisonnement utilisateur↔magasin est une
 * couche de sécurité SÉPARÉE de la cohérence produit↔document (RG-VTE-04,
 * qui reste entièrement portée par le use case). Choisi plutôt qu'un
 * service d'autorisation injecté dans le use case pour rester cohérent avec
 * TOUS les use cases existants du projet (aucun n'injecte
 * `PerimetreMagasinResolver`) — voir le docblock de
 * `CreerCommandeUseCase` pour le détail complet de cette décision.
 */
final class CommandeController extends AbstractController
{
    /**
     * Nombre de lignes vierges affichées par défaut — même décision #4 (M3)
     * reconduite ici : formulaire simple à nombre fixe de lignes, pas de
     * mécanisme JS d'ajout dynamique.
     */
    private const NOMBRE_LIGNES_FORMULAIRE = 10;

    #[Route('/commandes/nouveau', name: 'commande_nouveau', methods: ['GET', 'POST'])]
    public function nouveau(
        Request $request,
        ValidatorInterface $validator,
        CreerCommandeUseCase $useCase,
        ClientRepository $clientRepository,
        ProduitRepository $produitRepository,
        PerimetreMagasinResolver $perimetreMagasinResolver,
    ): Response {
        $this->denyAccessUnlessGranted(Permission::CREER_COMMANDE);

        /** @var User $utilisateur */
        $utilisateur = $this->getUser();
        $perimetre = $perimetreMagasinResolver->pour($utilisateur);

        $erreurs = [];
        $commande = null;

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('submit', (string) $request->request->get('_csrf_token'))) {
                throw $this->createAccessDeniedException('Jeton CSRF invalide.');
            }

            $lignes = $this->extraireLignes($request);
            $commun = '1' === (string) $request->request->get('commun', '');

            // Cloisonnement (défense en profondeur, décision #4) : chaque
            // produit soumis doit appartenir au périmètre de l'utilisateur
            // non-admin — indépendamment de RG-VTE-04/`commun` (couche de
            // sécurité séparée, voir docblock de la classe). Contrôle posé
            // AVANT tout appel au use case, sur les VRAIS produits chargés
            // en base (pas sur ce que le sélecteur affichait), pour parer
            // une requête forgée en dehors du périmètre affiché.
            if (!$perimetre->estAdministrateur) {
                foreach ($lignes as $ligne) {
                    $produit = $produitRepository->find($ligne->idProduit);

                    if ($produit instanceof Produit
                        && null !== $produit->getMagasin()
                        && !$perimetre->peutVoirMagasin((string) $produit->getMagasin()->getIdMagasin())
                    ) {
                        throw $this->createAccessDeniedException('Produit hors périmètre.');
                    }
                }
            }

            $commande = new CreerCommandeCommande(
                idClient: $this->valeurOuNull($request, 'id_client'),
                idMagasin: null,
                commun: $commun,
                dateCommande: $this->dateOuNull($request, 'date_commande'),
                numeroBonCommande: $this->valeurOuNull($request, 'numero_bon_commande'),
                lignes: $lignes,
            );

            // `dateCommande`/`numeroBonCommande` portent `Assert\NotBlank`
            // (revue du finding Important de Tâche 2, round de fix) : le
            // validateur Symfony les vérifie ICI, avant tout appel au use
            // case — même patron que `EntreeStockController::formulaire()`.
            // RG-VTE-01 (lignes vides) reste, elle, levée par le use case :
            // pas de contrainte `Assert` dédiée sur le DTO (même décision
            // que `SaisirEntreeStockCommande`), le message exact vient donc
            // toujours de `LigneRequiseException::pourCommande()`.
            $erreurs = $this->extraireMessages($validator->validate($commande));

            if ([] === $erreurs) {
                try {
                    $useCase->execute($commande, $utilisateur->getUserIdentifier());

                    $this->addFlash('success', 'Bon de commande enregistré.');

                    return $this->redirectToRoute('commande_nouveau');
                } catch (
                    ClientObligatoireException|
                    LigneRequiseException|
                    QuantiteInvalideException|
                    ProduitMagasinIncompatibleException $exception
                ) {
                    $erreurs = [$exception->getMessage()];
                }
            }
        }

        return $this->render('vente/commandes/formulaire.html.twig', [
            'commande' => $commande,
            'erreurs' => $erreurs,
            'clients' => $clientRepository->findBy([], ['nom' => 'ASC']),
            'produits' => $this->produitsSelectionnables($request, $perimetre, $produitRepository),
            'nombreLignes' => self::NOMBRE_LIGNES_FORMULAIRE,
        ]);
    }

    /**
     * UC-M4-01, étape 4 (T10, LECTURE SEULE) — listing des commandes non
     * soldées visibles par l'utilisateur, point d'entrée vers la
     * préparation d'un BL (`BonLivraisonController::preparer()`).
     *
     * Permission `Permission::VALIDER_BL` (magasinier + secrétaire + admin) :
     * celui qui peut valider un BL doit pouvoir voir quelles commandes en
     * attendent un — pas `CREER_COMMANDE` (secrétaire + admin uniquement,
     * exclurait à tort le magasinier de ce listing alors que c'est
     * précisément lui qui livre).
     *
     * Cloisonnement déjà appliqué par
     * `EtatCommandeCalculateur::commandesNonSoldeesVisiblesPar()` →
     * `CommandeRepository::listerNonSolderesVisiblesPar()` (Tâche 1) : rien
     * à filtrer ici, même patron que `ProduitController::liste()`.
     */
    #[Route('/commandes/livrables', name: 'commande_livrables', methods: ['GET'])]
    public function listerLivrables(
        EtatCommandeCalculateur $etatCommandeCalculateur,
        PerimetreMagasinResolver $perimetreMagasinResolver,
    ): Response {
        $this->denyAccessUnlessGranted(Permission::VALIDER_BL);

        /** @var User $utilisateur */
        $utilisateur = $this->getUser();
        $perimetre = $perimetreMagasinResolver->pour($utilisateur);

        $commandes = $etatCommandeCalculateur->commandesNonSoldeesVisiblesPar($perimetre);

        return $this->render('vente/commandes/liste.html.twig', [
            'commandes' => $commandes,
        ]);
    }

    /**
     * Sélecteur de produits (décision #1bis) : restreint au périmètre de
     * l'utilisateur non-admin, sauf si `commun` est coché — auquel cas il
     * s'étend à tous les produits (les deux magasins), cohérent avec le
     * sens de ce flag. Un administrateur voit toujours tous les produits.
     *
     * @return list<Produit>
     */
    private function produitsSelectionnables(
        Request $request,
        PerimetreMagasin $perimetre,
        ProduitRepository $produitRepository,
    ): array {
        $commun = $request->isMethod('POST')
            ? '1' === (string) $request->request->get('commun', '')
            : '1' === (string) $request->query->get('commun', '');

        if ($perimetre->estAdministrateur || $commun) {
            return $produitRepository->findBy([], ['reference' => 'ASC']);
        }

        return $produitRepository->listerVisiblesPar($perimetre);
    }

    /**
     * @return list<LigneCommandeCommande>
     */
    private function extraireLignes(Request $request): array
    {
        $lignesBrutes = $request->request->all('lignes');

        $lignes = [];
        foreach ($lignesBrutes as $ligneBrute) {
            $idProduit = is_array($ligneBrute) ? (string) ($ligneBrute['id_produit'] ?? '') : '';
            $quantite = is_array($ligneBrute) ? (string) ($ligneBrute['quantite'] ?? '') : '';

            // Ligne vierge (formulaire à nombre fixe de lignes) : ignorée
            // silencieusement, même patron que `EntreeStockController`.
            if ('' === $idProduit || '' === $quantite) {
                continue;
            }

            $lignes[] = new LigneCommandeCommande(idProduit: $idProduit, quantite: $quantite);
        }

        return $lignes;
    }

    private function valeurOuNull(Request $request, string $champ): ?string
    {
        $valeur = $request->request->get($champ);

        return null === $valeur || '' === $valeur ? null : (string) $valeur;
    }

    /**
     * Même patron que `EntreeStockController::dateOuNull()` (M3) : un
     * `<input type="date">` vide ou mal formé donne `null`, à charge de
     * `Assert\NotBlank` (sur `CreerCommandeCommande::$dateCommande`) de
     * produire le refus — pas une erreur 500 sur un format inattendu.
     */
    private function dateOuNull(Request $request, string $champ): ?\DateTimeImmutable
    {
        $valeur = $this->valeurOuNull($request, $champ);

        if (null === $valeur) {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $valeur);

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
