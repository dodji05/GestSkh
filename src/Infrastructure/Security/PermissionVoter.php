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
 * `supports()`/`voteOnAttribute()` élargissent le type du parent (`string
 * $attribute`) en `mixed $attribute` — élargissement contravariant valide en
 * PHP. Nécessaire : Symfony NE caste PAS un cas d'enum backed en `string` avant
 * d'appeler `supports()` (un cas d'enum reste un objet). Avec `string
 * $attribute`, `isGranted(Permission::CREER_COMMANDE, ...)` — l'appel naturel
 * avec l'enum, précisément ce pour quoi on choisit un enum backed plutôt que
 * des constantes `string` — lève un `TypeError` **dans** `supports()`, que
 * `Voter::vote()` avale silencieusement (il matche le message d'erreur et fait
 * `continue`, traitant le voter comme "ne supporte pas cet attribut") :
 * l'accès est alors refusé sans aucune exception ni log, y compris pour un
 * administrateur. Élargir en `mixed` et résoudre nous-mêmes
 * (`$attribute instanceof Permission ? $attribute : Permission::tryFrom($attribute)`)
 * couvre à la fois `isGranted(Permission::X, ...)` et
 * `isGranted('X', ...)` (valeur `string` brute).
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
        // Réservé à l'administrateur. GERER_MAGASINS y figure : la matrice
        // (docs/Lot3/10_Securite.md §2, ligne « Gérer magasins, magasiniers »)
        // note Secrétaire en ○ (lecture seule) — décision #8 du plan M1 :
        // une ligne « ○ » signifie que l'action d'ÉCRITURE correspondante est
        // refusée à ce rôle. Corrigé suite revue (le brief l'avait groupée par
        // erreur avec les permissions Secrétaire ● comme CREER_COMMANDE).
        Permission::SUPPRIMER_PRODUIT->value => ['ROLE_ADMIN'],
        Permission::CREER_COMPENSATION->value => ['ROLE_ADMIN'],
        Permission::LANCER_CONTROLE_COHERENCE->value => ['ROLE_ADMIN'],
        Permission::CONSULTER_AUDIT->value => ['ROLE_ADMIN'],
        Permission::EXPORTER_DONNEES->value => ['ROLE_ADMIN'],
        Permission::GERER_UTILISATEURS->value => ['ROLE_ADMIN'],
        Permission::GERER_MAGASINS->value => ['ROLE_ADMIN'],
        Permission::GENERER_CODES_BARRES->value => ['ROLE_ADMIN'],
        Permission::REGULARISER_STOCK->value => ['ROLE_ADMIN'],

        // Tout rôle authentifié (magasinier, secrétaire ou admin).
        Permission::VENTE_DIRECTE->value => ['ROLE_MAGASINIER', 'ROLE_SECRETAIRE', 'ROLE_ADMIN'],
        Permission::LIVRAISON_SANS_BC->value => ['ROLE_MAGASINIER', 'ROLE_SECRETAIRE', 'ROLE_ADMIN'],
        Permission::VALIDER_BL->value => ['ROLE_MAGASINIER', 'ROLE_SECRETAIRE', 'ROLE_ADMIN'],

        // Secrétaire ou administrateur (la hiérarchie de rôle fait le reste :
        // ROLE_ADMIN se résout aussi en ROLE_SECRETAIRE, cf. security.yaml).
        Permission::REGULARISER_COMMANDE->value => ['ROLE_SECRETAIRE', 'ROLE_ADMIN'],
        Permission::GERER_TIERS->value => ['ROLE_SECRETAIRE', 'ROLE_ADMIN'],
        Permission::SUPPRIMER_COMMANDE_SANS_BL->value => ['ROLE_SECRETAIRE', 'ROLE_ADMIN'],
        Permission::CREER_MODIFIER_PRODUIT->value => ['ROLE_SECRETAIRE', 'ROLE_ADMIN'],
        // Décision révisée (docs/00_REVISION_v2.5_Permission_Transfert_Produit.md) : la question ouverte
        // n°1 du CLAUDE.md n'avait en réalité jamais été tranchée (« admin seul » était un défaut
        // d'implémentation, pas une décision validée) — élargie à la secrétaire, même patron que les
        // permissions ci-dessus.
        Permission::TRANSFERER_PRODUIT->value => ['ROLE_SECRETAIRE', 'ROLE_ADMIN'],

        // Magasinier ou administrateur.
        // Décision révisée (docs/Lot3/10_Securite.md §2) : la création d'un bon
        // de commande (Cas 1, ALC) revient au magasinier, pas à la secrétaire —
        // c'est lui qui connaît les besoins réels de son magasin. Retiré de
        // ROLE_SECRETAIRE (précédemment seul rôle habilité avec ROLE_ADMIN).
        Permission::CREER_COMMANDE->value => ['ROLE_MAGASINIER', 'ROLE_ADMIN'],
        Permission::CREER_SAISIR_INVENTAIRE->value => ['ROLE_MAGASINIER', 'ROLE_ADMIN'],
        Permission::VALIDER_INVENTAIRE->value => ['ROLE_MAGASINIER', 'ROLE_ADMIN'],
        Permission::ANNULER_INVENTAIRE->value => ['ROLE_MAGASINIER', 'ROLE_ADMIN'],

        // Secrétaire ou administrateur.
        // Décision révisée (docs/00_REVISION_v2.7_Retrait_Approvisionnement_Magasinier.md) :
        // le magasinier perd le droit de saisir/modifier/annuler une entrée de
        // stock — il ne garde qu'un accès en lecture (cf.
        // CONSULTER_HISTORIQUE_APPROVISIONNEMENTS ci-dessous, inchangée). La
        // secrétaire hérite du droit d'écriture, même patron que
        // TRANSFERER_PRODUIT/CREER_MODIFIER_PRODUIT ci-dessus.
        Permission::SAISIR_ENTREE_STOCK->value => ['ROLE_SECRETAIRE', 'ROLE_ADMIN'],
        Permission::MODIFIER_ANNULER_ENTREE_STOCK->value => ['ROLE_SECRETAIRE', 'ROLE_ADMIN'],

        // Tout rôle authentifié (docs/Lot3/10_Securite.md §2, ligne
        // « Consulter l'historique ») — magasinier, secrétaire ou admin.
        // Inchangée par docs/00_REVISION_v2.7_Retrait_Approvisionnement_Magasinier.md :
        // le magasinier garde la consultation de l'historique de ses produits.
        Permission::CONSULTER_HISTORIQUE_APPROVISIONNEMENTS->value => ['ROLE_MAGASINIER', 'ROLE_SECRETAIRE', 'ROLE_ADMIN'],

        // UC-M4-08 : recherche/consultation des documents de vente — même
        // triplet que CONSULTER_HISTORIQUE_APPROVISIONNEMENTS ci-dessus.
        Permission::CONSULTER_DOCUMENTS_VENTE->value => ['ROLE_MAGASINIER', 'ROLE_SECRETAIRE', 'ROLE_ADMIN'],
    ];

    public function __construct(
        private readonly RoleHierarchyInterface $roleHierarchy,
        #[Autowire(param: 'controle_role_bl_actif')]
        private readonly bool $controleRoleBlActif,
    ) {
    }

    protected function supports(mixed $attribute, mixed $subject): bool
    {
        return null !== $this->resoudrePermission($attribute);
    }

    protected function voteOnAttribute(mixed $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $permission = $this->resoudrePermission($attribute);

        if (null === $permission) {
            // Ne devrait pas arriver : Voter::vote() n'appelle voteOnAttribute()
            // qu'après un supports() positif. Garde défensive, refus par défaut.
            return false;
        }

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
     * Résout `$attribute` en `Permission`, que Symfony l'ait transmis comme
     * l'instance d'enum passée à `isGranted()` ou comme sa valeur `string`.
     */
    private function resoudrePermission(mixed $attribute): ?Permission
    {
        if ($attribute instanceof Permission) {
            return $attribute;
        }

        if (!is_string($attribute)) {
            return null;
        }

        return Permission::tryFrom($attribute);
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
