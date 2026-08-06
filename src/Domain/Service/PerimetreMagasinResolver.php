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
 *
 * ATTENTION (revue Tâche 8, M2) — cette détection n'est PAS structurellement
 * équivalente à un `Permission::X` réservé à `['ROLE_ADMIN']` dans
 * `PermissionVoter` : celui-ci vérifie l'appartenance après expansion par
 * `role_hierarchy` (`RoleHierarchyInterface::getReachableRoleNames()`), alors
 * qu'ici c'est une lecture BRUTE des rôles. Les deux coïncident aujourd'hui
 * uniquement parce que `config/packages/security.yaml` ne fait jamais
 * remonter un autre rôle VERS `ROLE_ADMIN` (la hiérarchie actuelle ne va que
 * de `ROLE_ADMIN` vers ses enfants). Un futur module qui déduirait « cet
 * écran n'a pas besoin de cloisonnement parce que seul un admin peut
 * l'atteindre » à partir d'une permission admin-only DOIT vérifier cette
 * hypothèse à nouveau si la hiérarchie de rôles change un jour dans ce sens
 * — ne pas la considérer acquise par construction.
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
