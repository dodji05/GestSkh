<?php

declare(strict_types=1);

namespace App\Controller\Vente;

use App\Application\Command\CreerModifierTiersCommande;
use App\Application\UseCase\CreerModifierClientUseCase;
use App\Domain\Entity\Client;
use App\Domain\Entity\User;
use App\Domain\Exception\SimilariteDetecteeException;
use App\Domain\Service\PerimetreMagasinResolver;
use App\Infrastructure\Repository\ClientRepository;
use App\Infrastructure\Repository\ProduitRepository;
use App\Infrastructure\Repository\StockRepository;
use App\Infrastructure\Security\Permission;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Endpoints JSON en lecture seule (+ une création minimale, Tâche 3)
 * consommés par les contrôleurs Stimulus des 3 formulaires de saisie de
 * vente (BC Cas 1, vente directe Cas 3, livraison sans BC Cas 2) — spec
 * docs/superpowers/specs/2026-08-23-formulaire-saisie-vente-dynamique-design.md.
 *
 * Aucune logique métier ici (CLAUDE.md règle 3) : chaque action délègue
 * entièrement à un repository ou à un use case déjà existant.
 *
 * Accès : Décision validée (session du 2026-08-23, voir
 * docs/Lot3/10_Securite.md §2) — ces endpoints ne sont PAS protégés par
 * `Permission::GERER_TIERS` (qui resterait trop restrictif pour un
 * magasinier saisissant un BC), mais par la même condition que "peut
 * accéder à au moins un des 3 formulaires de vente qui les consomme" :
 * `CREER_COMMANDE` (`ROLE_MAGASINIER`+`ROLE_ADMIN`) OU `VENTE_DIRECTE` OU
 * `LIVRAISON_SANS_BC` (`ROLE_MAGASINIER`+`ROLE_SECRETAIRE`+`ROLE_ADMIN`
 * pour ces deux dernières, voir `PermissionVoter.php`) — au total
 * `ROLE_MAGASINIER`, `ROLE_SECRETAIRE` et `ROLE_ADMIN`, les 3 seuls rôles
 * métier du système. `User::getRoles()` ajoute toujours `ROLE_USER` (patron
 * Symfony) : un compte dont `roles` serait vide en base (état incomplet,
 * jamais censé arriver) serait donc authentifié sans porter aucune de ces
 * 3 permissions — d'où le choix de les nommer explicitement plutôt que de
 * s'appuyer sur `IS_AUTHENTICATED_FULLY`.
 */
final class RechercheDocumentVenteController extends AbstractController
{
    #[Route('/api/vente/clients/recherche', name: 'vente_recherche_clients', methods: ['GET'])]
    public function rechercherClients(Request $request, ClientRepository $clientRepository): JsonResponse
    {
        $this->exigerAccesFormulaireVente();

        $q = (string) $request->query->get('q', '');

        $clients = $clientRepository->rechercherParNom($q);

        return new JsonResponse(array_map(
            static fn ($client): array => [
                'idClient' => $client->getIdClient(),
                'nom' => $client->getNom(),
            ],
            $clients,
        ));
    }

    #[Route('/api/vente/produits/recherche', name: 'vente_recherche_produits', methods: ['GET'])]
    public function rechercherProduits(
        Request $request,
        ProduitRepository $produitRepository,
        StockRepository $stockRepository,
        PerimetreMagasinResolver $perimetreMagasinResolver,
    ): JsonResponse {
        $this->exigerAccesFormulaireVente();

        /** @var User $utilisateur */
        $utilisateur = $this->getUser();
        $perimetre = $perimetreMagasinResolver->pour($utilisateur);

        $q = (string) $request->query->get('q', '');

        // Case « commun » retirée des formulaires de vente (décision du
        // porteur de projet, revue finale de branche) : `commun` est
        // désormais toujours `false` à la soumission, donc cette recherche
        // reste simplement toujours filtrée par le périmètre magasin de
        // l'utilisateur — aucun paramètre `commun` à lire ici.
        $produits = $produitRepository->rechercherParReferenceOuLibelle($q, $perimetre);
        $quantites = $stockRepository->trouverQuantitesParProduits($produits);

        return new JsonResponse(array_map(
            static fn ($produit): array => [
                'idProduit' => $produit->getIdProduit(),
                'reference' => $produit->getReference(),
                'libelle' => $produit->getLibelle(),
                'quantiteStock' => $quantites[(string) $produit->getIdProduit()] ?? '0',
            ],
            $produits,
        ));
    }

    #[Route('/api/vente/clients/creation-rapide', name: 'vente_creation_rapide_client', methods: ['POST'])]
    public function creerClientRapide(
        Request $request,
        ValidatorInterface $validator,
        CreerModifierClientUseCase $useCase,
    ): JsonResponse {
        $this->exigerAccesFormulaireVente();

        try {
            $donnees = json_decode($request->getContent(), true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return new JsonResponse(['erreurs' => ['Corps de requête JSON invalide.']], 400);
        }

        if (!$this->isCsrfTokenValid('vente-creation-rapide-client', (string) ($donnees['_csrf_token'] ?? ''))) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }

        $commande = new CreerModifierTiersCommande(
            idTiers: null,
            nom: (string) ($donnees['nom'] ?? ''),
            numeroIfu: null,
            telephone: $this->chaineOuNull($donnees['telephone'] ?? null),
            email: null,
            codeClient: null,
            observations: null,
            confirmerMalgreSimilarite: true === ($donnees['confirmer_malgre_similarite'] ?? false),
        );

        $erreurs = array_map(
            static fn ($violation): string => (string) $violation->getMessage(),
            iterator_to_array($validator->validate($commande)),
        );

        if ([] !== $erreurs) {
            return new JsonResponse(['erreurs' => $erreurs], 422);
        }

        /** @var User $utilisateur */
        $utilisateur = $this->getUser();

        try {
            $resultat = $useCase->execute(null, $commande, $utilisateur->getUserIdentifier());

            /** @var Client $client */
            $client = $resultat->tiers;

            return new JsonResponse(['idClient' => $client->getIdClient(), 'nom' => $client->getNom()], 201);
        } catch (SimilariteDetecteeException $exception) {
            return new JsonResponse(['alerteSimilarite' => $exception->getMessage()], 409);
        }
    }

    private function chaineOuNull(mixed $valeur): ?string
    {
        return null === $valeur || '' === $valeur ? null : (string) $valeur;
    }

    /**
     * Défense en profondeur : un utilisateur qui ne peut saisir AUCUN des 3
     * documents de vente n'a aucune raison légitime d'appeler ces endpoints
     * (formulaires jamais atteints dans l'UI dans ce cas).
     */
    private function exigerAccesFormulaireVente(): void
    {
        if (
            !$this->isGranted(Permission::CREER_COMMANDE)
            && !$this->isGranted(Permission::VENTE_DIRECTE)
            && !$this->isGranted(Permission::LIVRAISON_SANS_BC)
        ) {
            throw $this->createAccessDeniedException('Accès refusé.');
        }
    }
}
