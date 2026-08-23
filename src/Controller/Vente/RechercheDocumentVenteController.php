<?php

declare(strict_types=1);

namespace App\Controller\Vente;

use App\Domain\Entity\User;
use App\Domain\Service\PerimetreMagasinResolver;
use App\Infrastructure\Repository\ClientRepository;
use App\Infrastructure\Repository\ProduitRepository;
use App\Infrastructure\Repository\StockRepository;
use App\Infrastructure\Security\Permission;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Endpoints JSON en lecture seule (+ une création minimale, Tâche 3)
 * consommés par les contrôleurs Stimulus des 3 formulaires de saisie de
 * vente (BC Cas 1, vente directe Cas 3, livraison sans BC Cas 2) — spec
 * docs/superpowers/specs/2026-08-23-formulaire-saisie-vente-dynamique-design.md.
 *
 * Aucune logique métier ici (CLAUDE.md règle 3) : chaque action délègue
 * entièrement à un repository ou à un use case déjà existant.
 *
 * Accès : Décision validée (session du 2026-08-23) — ces endpoints ne sont
 * PAS protégés par `Permission::GERER_TIERS` (qui resterait trop restrictif
 * pour un magasinier saisissant un BC), mais par la même condition que
 * "peut accéder à au moins un des 3 formulaires de vente qui les consomme" :
 * `CREER_COMMANDE` (magasinier+admin) OU `VENTE_DIRECTE` OU
 * `LIVRAISON_SANS_BC` (tout rôle authentifié pour ces deux dernières).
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
