<?php

declare(strict_types=1);

namespace App\Domain\Service;

use App\Domain\Entity\User;
use App\Infrastructure\Repository\MagasinRepository;

/**
 * Résout le périmètre magasin d'un utilisateur (RG-MAG-01/02).
 *
 * Service pur : prend directement un objet User en paramètre (pas d'accès à
 * Symfony\Bundle\SecurityBundle\Security ou AuthorizationCheckerInterface).
 * Testable sans requête HTTP, même philosophie que GestionnaireStock.
 *
 * Détecte l'administrateur en inspectant directement in_array('ROLE_ADMIN', ...)
 * sur getRoles() : la role_hierarchy ne s'applique qu'au isGranted() du Security,
 * pas à la lecture brute des rôles. Un compte admin porte de toute façon
 * ROLE_ADMIN explicitement, donc la vérification directe est correcte.
 */
final class PerimetreMagasinResolver
{
    public function __construct(
        private readonly MagasinRepository $magasinRepository,
    ) {
    }

    /**
     * Résout le périmètre magasin d'un utilisateur.
     *
     * - ROLE_ADMIN → voir tous les magasins
     * - Autre → voir uniquement son magasin assigné (peut être vide)
     */
    public function pour(User $utilisateur): PerimetreMagasin
    {
        $estAdministrateur = in_array('ROLE_ADMIN', $utilisateur->getRoles(), true);

        if ($estAdministrateur) {
            // Administrateur : voir tous les magasins
            $tousLesMagasins = $this->magasinRepository->findAll();
            $idsMagasinsVisibles = array_filter(
                array_map(
                    static fn ($magasin) => $magasin->getIdMagasin(),
                    $tousLesMagasins,
                ),
            );
        } else {
            // Non-administrateur : voir uniquement son magasin assigné
            $magasinUtilisateur = $utilisateur->getMagasin();
            $idMagasin = $magasinUtilisateur?->getIdMagasin();
            $idsMagasinsVisibles = $idMagasin !== null ? [$idMagasin] : [];
        }

        return new PerimetreMagasin($estAdministrateur, $idsMagasinsVisibles);
    }
}
