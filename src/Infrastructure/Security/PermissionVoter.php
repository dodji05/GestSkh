<?php

declare(strict_types=1);

namespace App\Infrastructure\Security;

use App\Domain\Entity\BonLivraison;
use App\Domain\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

/**
 * Voter unique pour toutes les permissions applicatives (docs/Lot3/10_Securite.md
 * §2 — matrice des permissions). Une seule permission par vérification, jamais
 * de rôle vérifié directement en dehors de ce voter.
 *
 * `supports()` accepte l'attribut sous forme de chaîne : Symfony caste toujours
 * `$attribute` en `string` avant d'appeler `voteOnAttribute()` (cf.
 * `Voter::vote()` dans vendor/symfony/security-core), y compris lorsque
 * `isGranted()` est appelé avec l'enum `Permission` directement (enum backed
 * `string`, casté automatiquement). `Permission::tryFrom()` fait donc à la fois
 * office de filtre et de re-résolution typée.
 */
final class PermissionVoter extends Voter
{
    /**
     * Rôles autorisés par permission, dérivés colonne par colonne de la matrice
     * (docs/Lot3/10_Securite.md §2). MODIFIER_BL et ANNULER_BL n'y figurent pas :
     * elles dépendent d'un subject (`BonLivraison`) et sont traitées à part.
     *
     * @var array<string, list<string>>
     */
    private const ROLES_PAR_PERMISSION = [
        // Réservé à l'administrateur.
        Permission::SUPPRIMER_PRODUIT->value => ['ROLE_ADMIN'],
        Permission::CREER_COMPENSATION->value => ['ROLE_ADMIN'],
        Permission::LANCER_CONTROLE_COHERENCE->value => ['ROLE_ADMIN'],
        Permission::CONSULTER_AUDIT->value => ['ROLE_ADMIN'],
        Permission::EXPORTER_DONNEES->value => ['ROLE_ADMIN'],
        Permission::GERER_UTILISATEURS->value => ['ROLE_ADMIN'],

        // Tout rôle authentifié (magasinier, secrétaire ou admin).
        Permission::VENTE_DIRECTE->value => ['ROLE_MAGASINIER', 'ROLE_SECRETAIRE', 'ROLE_ADMIN'],
        Permission::LIVRAISON_SANS_BC->value => ['ROLE_MAGASINIER', 'ROLE_SECRETAIRE', 'ROLE_ADMIN'],
        Permission::VALIDER_BL->value => ['ROLE_MAGASINIER', 'ROLE_SECRETAIRE', 'ROLE_ADMIN'],

        // Secrétaire ou administrateur (la hiérarchie de rôle fait le reste :
        // ROLE_ADMIN se résout aussi en ROLE_SECRETAIRE, cf. security.yaml).
        Permission::CREER_COMMANDE->value => ['ROLE_SECRETAIRE', 'ROLE_ADMIN'],
        Permission::REGULARISER_COMMANDE->value => ['ROLE_SECRETAIRE', 'ROLE_ADMIN'],
        Permission::GERER_TIERS->value => ['ROLE_SECRETAIRE', 'ROLE_ADMIN'],
        Permission::SUPPRIMER_COMMANDE_SANS_BL->value => ['ROLE_SECRETAIRE', 'ROLE_ADMIN'],
        Permission::CREER_MODIFIER_PRODUIT->value => ['ROLE_SECRETAIRE', 'ROLE_ADMIN'],
        Permission::GERER_MAGASINS->value => ['ROLE_SECRETAIRE', 'ROLE_ADMIN'],

        // Magasinier ou administrateur.
        Permission::SAISIR_ENTREE_STOCK->value => ['ROLE_MAGASINIER', 'ROLE_ADMIN'],
        Permission::MODIFIER_ANNULER_ENTREE_STOCK->value => ['ROLE_MAGASINIER', 'ROLE_ADMIN'],
        Permission::CREER_SAISIR_INVENTAIRE->value => ['ROLE_MAGASINIER', 'ROLE_ADMIN'],
        Permission::VALIDER_INVENTAIRE->value => ['ROLE_MAGASINIER', 'ROLE_ADMIN'],
        Permission::ANNULER_INVENTAIRE->value => ['ROLE_MAGASINIER', 'ROLE_ADMIN'],
    ];

    public function __construct(
        private readonly RoleHierarchyInterface $roleHierarchy,
        #[Autowire(param: 'controle_role_bl_actif')]
        private readonly bool $controleRoleBlActif,
    ) {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return null !== Permission::tryFrom($attribute);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $permission = Permission::from($attribute);
        $utilisateur = $token->getUser();

        if (!$utilisateur instanceof User) {
            return false;
        }

        if (Permission::MODIFIER_BL === $permission || Permission::ANNULER_BL === $permission) {
            return $this->voteModifierOuAnnulerBl($subject, $token, $utilisateur);
        }

        return $this->aUnRoleParmi($token, self::ROLES_PAR_PERMISSION[$permission->value] ?? []);
    }

    /**
     * RG-MAG (docs/Lot3/10_Securite.md §2) : le créateur d'un BL peut le modifier
     * ou l'annuler ; l'administrateur agit sur tous. Le contrôle par rôle reste
     * implémenté mais désactivé par défaut (« en sourdine » — décision validée,
     * comportement WinDev reconduit) : tant que `controle_role_bl_actif` est à
     * `false`, tout magasinier ou secrétaire authentifié peut agir, pas
     * seulement le créateur. Resserrable sans redéploiement de code.
     */
    private function voteModifierOuAnnulerBl(mixed $subject, TokenInterface $token, User $utilisateur): bool
    {
        if (!$subject instanceof BonLivraison) {
            return false;
        }

        if ($this->aUnRoleParmi($token, ['ROLE_ADMIN'])) {
            return true;
        }

        if (!$this->controleRoleBlActif) {
            return $this->aUnRoleParmi($token, ['ROLE_MAGASINIER', 'ROLE_SECRETAIRE']);
        }

        return $subject->getSaisiPar() === $utilisateur->getUserIdentifier();
    }

    /**
     * @param list<string> $roles
     */
    private function aUnRoleParmi(TokenInterface $token, array $roles): bool
    {
        $rolesEtendus = $this->roleHierarchy->getReachableRoleNames($token->getRoleNames());

        foreach ($roles as $role) {
            if (in_array($role, $rolesEtendus, true)) {
                return true;
            }
        }

        return false;
    }
}
