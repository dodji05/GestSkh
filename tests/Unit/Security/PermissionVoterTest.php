<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use App\Domain\Entity\BonLivraison;
use App\Domain\Entity\User;
use App\Infrastructure\Security\Permission;
use App\Infrastructure\Security\PermissionVoter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchy;

/**
 * Test unitaire de `PermissionVoter`, sans kernel — la vérification exhaustive
 * de la matrice des 21 permissions × 3 rôles est le périmètre de la Tâche 10.
 *
 * Ce test couvre spécifiquement deux points relevés en revue de la Tâche 5 :
 *
 * 1. L'appel naturel `isGranted(Permission::X, ...)` — avec l'INSTANCE d'enum,
 *    pas sa valeur `string` — doit réellement accorder/refuser l'accès. Avant
 *    correction, `supports(string $attribute, ...)` typait `$attribute` en
 *    `string` pur : un cas d'enum backed n'est PAS casté automatiquement en
 *    `string` par PHP (contrairement à ce qu'un docblock erroné affirmait), et
 *    `Voter::vote()` avale silencieusement le `TypeError` qui en résulte,
 *    traitant le voter comme "ne supporte pas cet attribut" — refus silencieux,
 *    y compris pour un administrateur, sans exception ni log.
 * 2. `GERER_MAGASINS` doit être ROLE_ADMIN seul (docs/Lot3/10_Securite.md §2 :
 *    Secrétaire en ○ lecture seule sur cette ligne — décision #8 du plan M1 :
 *    une ligne « ○ » refuse l'action d'écriture à ce rôle).
 */
final class PermissionVoterTest extends TestCase
{
    private function creerVoter(bool $controleRoleBlActif = false): PermissionVoter
    {
        $roleHierarchy = new RoleHierarchy([
            'ROLE_ADMIN' => ['ROLE_SECRETAIRE', 'ROLE_MAGASINIER'],
        ]);

        return new PermissionVoter($roleHierarchy, $controleRoleBlActif);
    }

    /**
     * @param list<string> $roles
     */
    private function creerToken(?User $utilisateur, array $roles): TokenInterface
    {
        $token = $this->createStub(TokenInterface::class);
        $token->method('getUser')->willReturn($utilisateur);
        $token->method('getRoleNames')->willReturn($roles);

        return $token;
    }

    private function creerUtilisateur(string $email): User
    {
        $utilisateur = new User();
        $utilisateur->setEmail($email);

        return $utilisateur;
    }

    public function testIsGrantedAvecInstanceDEnumAccordeLAccesPourUnRoleAutorise(): void
    {
        $voter = $this->creerVoter();
        $token = $this->creerToken($this->creerUtilisateur('magasinier@skh.test'), ['ROLE_MAGASINIER']);

        // Appel naturel : l'INSTANCE de l'enum, pas Permission::CREER_COMMANDE->value.
        $resultat = $voter->vote($token, null, [Permission::CREER_COMMANDE]);

        self::assertSame(
            VoterInterface::ACCESS_GRANTED,
            $resultat,
            'isGranted(Permission::CREER_COMMANDE, ...) doit accorder l\'accès à ROLE_MAGASINIER — '
            .'si ce test échoue avec ACCESS_ABSTAIN, supports() rejette silencieusement l\'instance d\'enum.'
        );
    }

    public function testIsGrantedAvecInstanceDEnumRefuseLAccesPourUnRoleNonAutorise(): void
    {
        $voter = $this->creerVoter();
        $token = $this->creerToken($this->creerUtilisateur('secretaire@skh.test'), ['ROLE_SECRETAIRE']);

        // CREER_COMMANDE est réservé à ROLE_MAGASINIER/ROLE_ADMIN (révision v2.2,
        // docs/00_REVISION_v2.2_Permission_Creation_Commande.md) : une secrétaire
        // seule doit être refusée — et non pas abstenue (ce qui masquerait le bug).
        $resultat = $voter->vote($token, null, [Permission::CREER_COMMANDE]);

        self::assertSame(VoterInterface::ACCESS_DENIED, $resultat);
    }

    public function testIsGrantedAvecLaValeurStringFonctionneAussi(): void
    {
        $voter = $this->creerVoter();
        $token = $this->creerToken($this->creerUtilisateur('magasinier@skh.test'), ['ROLE_MAGASINIER']);

        $resultat = $voter->vote($token, null, [Permission::CREER_COMMANDE->value]);

        self::assertSame(VoterInterface::ACCESS_GRANTED, $resultat);
    }

    public function testUnAdministrateurEstToujoursAccordeSurUnePermissionReserveeParInstanceDEnum(): void
    {
        $voter = $this->creerVoter();
        $token = $this->creerToken($this->creerUtilisateur('admin@skh.test'), ['ROLE_ADMIN']);

        $resultat = $voter->vote($token, null, [Permission::CONSULTER_AUDIT]);

        self::assertSame(VoterInterface::ACCESS_GRANTED, $resultat);
    }

    public function testGererMagasinsEstReserveALAdministrateur(): void
    {
        $voter = $this->creerVoter();

        $tokenSecretaire = $this->creerToken($this->creerUtilisateur('secretaire@skh.test'), ['ROLE_SECRETAIRE']);
        $tokenAdmin = $this->creerToken($this->creerUtilisateur('admin@skh.test'), ['ROLE_ADMIN']);

        self::assertSame(
            VoterInterface::ACCESS_DENIED,
            $voter->vote($tokenSecretaire, null, [Permission::GERER_MAGASINS]),
            'GERER_MAGASINS : la Secrétaire est en lecture seule (○) sur cette ligne de la matrice, '
            .'donc refusée en écriture — docs/Lot3/10_Securite.md §2.'
        );

        self::assertSame(
            VoterInterface::ACCESS_GRANTED,
            $voter->vote($tokenAdmin, null, [Permission::GERER_MAGASINS])
        );
    }

    public function testModifierBlControleEnSourdineParDefautAccordeAuMagasinierNonCreateur(): void
    {
        $voter = $this->creerVoter(controleRoleBlActif: false);
        $token = $this->creerToken($this->creerUtilisateur('magasinier@skh.test'), ['ROLE_MAGASINIER']);

        $bl = new BonLivraison();
        $bl->setSaisiPar('quelquun-dautre@skh.test');

        self::assertSame(
            VoterInterface::ACCESS_GRANTED,
            $voter->vote($token, $bl, [Permission::MODIFIER_BL]),
            'Toggle désactivé (défaut) : le contrôle par rôle est "en sourdine", tout magasinier peut agir.'
        );
    }

    public function testModifierBlControleActifRefuseAUnNonCreateurNonAdmin(): void
    {
        $voter = $this->creerVoter(controleRoleBlActif: true);
        $token = $this->creerToken($this->creerUtilisateur('magasinier@skh.test'), ['ROLE_MAGASINIER']);

        $bl = new BonLivraison();
        $bl->setSaisiPar('quelquun-dautre@skh.test');

        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($token, $bl, [Permission::MODIFIER_BL]));
    }

    public function testModifierBlControleActifAccordeAuCreateur(): void
    {
        $voter = $this->creerVoter(controleRoleBlActif: true);
        $token = $this->creerToken($this->creerUtilisateur('magasinier@skh.test'), ['ROLE_MAGASINIER']);

        $bl = new BonLivraison();
        $bl->setSaisiPar('magasinier@skh.test');

        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($token, $bl, [Permission::MODIFIER_BL]));
    }

    // -----------------------------------------------------------------
    // Tâche 10 — matrice complète des permissions (docs/Lot3/10_Securite.md
    // §2). Les libellés ●/○/— de la matrice sont recopiés tels quels comme
    // oracle : ● et ○ (lecture seule) sur une ligne d'ACTION signifient
    // respectivement "autorisé"/"refusé" pour l'écriture vérifiée par
    // PermissionVoter, — signifie refusé. MODIFIER_BL et ANNULER_BL sont
    // exclues de cette matrice : elles dépendent d'un subject (BonLivraison)
    // et sont couvertes par les tests dédiés ci-dessus/ci-dessous.
    // -----------------------------------------------------------------

    /**
     * Une ligne par (permission, rôle, verdict attendu), recopiée de
     * docs/Lot3/10_Securite.md §2. ROLE_ADMIN est de fait accordé sur
     * TOUTES les lignes de la matrice ("Tout, plus paramétrage,
     * compensations, audit, exports" — §1) : c'est le comportement
     * observable vérifié ici, indépendamment du mécanisme interne du voter
     * (qui liste ROLE_ADMIN explicitement dans chaque case, cf. revue de la
     * Tâche 5 — la hiérarchie de rôle reste un filet, pas le mécanisme
     * principal).
     *
     * @return iterable<string, array{Permission, list<string>, bool}>
     */
    public static function matricePermissionsProvider(): iterable
    {
        // Référentiels.
        yield 'CREER_MODIFIER_PRODUIT × Magasinier (○ lecture seule)' => [Permission::CREER_MODIFIER_PRODUIT, ['ROLE_MAGASINIER'], false];
        yield 'CREER_MODIFIER_PRODUIT × Secrétaire (●)' => [Permission::CREER_MODIFIER_PRODUIT, ['ROLE_SECRETAIRE'], true];
        yield 'CREER_MODIFIER_PRODUIT × Admin (●)' => [Permission::CREER_MODIFIER_PRODUIT, ['ROLE_ADMIN'], true];

        yield 'SUPPRIMER_PRODUIT × Magasinier (—)' => [Permission::SUPPRIMER_PRODUIT, ['ROLE_MAGASINIER'], false];
        yield 'SUPPRIMER_PRODUIT × Secrétaire (—)' => [Permission::SUPPRIMER_PRODUIT, ['ROLE_SECRETAIRE'], false];
        yield 'SUPPRIMER_PRODUIT × Admin (●)' => [Permission::SUPPRIMER_PRODUIT, ['ROLE_ADMIN'], true];

        yield 'GERER_TIERS × Magasinier (—)' => [Permission::GERER_TIERS, ['ROLE_MAGASINIER'], false];
        yield 'GERER_TIERS × Secrétaire (●)' => [Permission::GERER_TIERS, ['ROLE_SECRETAIRE'], true];
        yield 'GERER_TIERS × Admin (●)' => [Permission::GERER_TIERS, ['ROLE_ADMIN'], true];

        yield 'GERER_MAGASINS × Magasinier (—)' => [Permission::GERER_MAGASINS, ['ROLE_MAGASINIER'], false];
        yield 'GERER_MAGASINS × Secrétaire (○ lecture seule)' => [Permission::GERER_MAGASINS, ['ROLE_SECRETAIRE'], false];
        yield 'GERER_MAGASINS × Admin (●)' => [Permission::GERER_MAGASINS, ['ROLE_ADMIN'], true];

        // Approvisionnements. docs/00_REVISION_v2.7_Retrait_Approvisionnement_Magasinier.md :
        // le magasinier perd SAISIR_ENTREE_STOCK/MODIFIER_ANNULER_ENTREE_STOCK,
        // la secrétaire les reçoit (même patron que TRANSFERER_PRODUIT).
        yield 'SAISIR_ENTREE_STOCK × Magasinier (—)' => [Permission::SAISIR_ENTREE_STOCK, ['ROLE_MAGASINIER'], false];
        yield 'SAISIR_ENTREE_STOCK × Secrétaire (●)' => [Permission::SAISIR_ENTREE_STOCK, ['ROLE_SECRETAIRE'], true];
        yield 'SAISIR_ENTREE_STOCK × Admin (●)' => [Permission::SAISIR_ENTREE_STOCK, ['ROLE_ADMIN'], true];

        yield 'MODIFIER_ANNULER_ENTREE_STOCK × Magasinier (—)' => [Permission::MODIFIER_ANNULER_ENTREE_STOCK, ['ROLE_MAGASINIER'], false];
        yield 'MODIFIER_ANNULER_ENTREE_STOCK × Secrétaire (●)' => [Permission::MODIFIER_ANNULER_ENTREE_STOCK, ['ROLE_SECRETAIRE'], true];
        yield 'MODIFIER_ANNULER_ENTREE_STOCK × Admin (●)' => [Permission::MODIFIER_ANNULER_ENTREE_STOCK, ['ROLE_ADMIN'], true];

        yield 'CONSULTER_HISTORIQUE_APPROVISIONNEMENTS × Magasinier (●)' => [Permission::CONSULTER_HISTORIQUE_APPROVISIONNEMENTS, ['ROLE_MAGASINIER'], true];
        yield 'CONSULTER_HISTORIQUE_APPROVISIONNEMENTS × Secrétaire (●)' => [Permission::CONSULTER_HISTORIQUE_APPROVISIONNEMENTS, ['ROLE_SECRETAIRE'], true];
        yield 'CONSULTER_HISTORIQUE_APPROVISIONNEMENTS × Admin (●)' => [Permission::CONSULTER_HISTORIQUE_APPROVISIONNEMENTS, ['ROLE_ADMIN'], true];

        // Ventes.
        yield 'CREER_COMMANDE × Magasinier (●)' => [Permission::CREER_COMMANDE, ['ROLE_MAGASINIER'], true];
        yield 'CREER_COMMANDE × Secrétaire (—)' => [Permission::CREER_COMMANDE, ['ROLE_SECRETAIRE'], false];
        yield 'CREER_COMMANDE × Admin (●)' => [Permission::CREER_COMMANDE, ['ROLE_ADMIN'], true];

        yield 'VENTE_DIRECTE × Magasinier (●)' => [Permission::VENTE_DIRECTE, ['ROLE_MAGASINIER'], true];
        yield 'VENTE_DIRECTE × Secrétaire (●)' => [Permission::VENTE_DIRECTE, ['ROLE_SECRETAIRE'], true];
        yield 'VENTE_DIRECTE × Admin (●)' => [Permission::VENTE_DIRECTE, ['ROLE_ADMIN'], true];

        yield 'LIVRAISON_SANS_BC × Magasinier (●)' => [Permission::LIVRAISON_SANS_BC, ['ROLE_MAGASINIER'], true];
        yield 'LIVRAISON_SANS_BC × Secrétaire (●)' => [Permission::LIVRAISON_SANS_BC, ['ROLE_SECRETAIRE'], true];
        yield 'LIVRAISON_SANS_BC × Admin (●)' => [Permission::LIVRAISON_SANS_BC, ['ROLE_ADMIN'], true];

        yield 'VALIDER_BL × Magasinier (●)' => [Permission::VALIDER_BL, ['ROLE_MAGASINIER'], true];
        yield 'VALIDER_BL × Secrétaire (●)' => [Permission::VALIDER_BL, ['ROLE_SECRETAIRE'], true];
        yield 'VALIDER_BL × Admin (●)' => [Permission::VALIDER_BL, ['ROLE_ADMIN'], true];

        yield 'REGULARISER_COMMANDE × Magasinier (—)' => [Permission::REGULARISER_COMMANDE, ['ROLE_MAGASINIER'], false];
        yield 'REGULARISER_COMMANDE × Secrétaire (●)' => [Permission::REGULARISER_COMMANDE, ['ROLE_SECRETAIRE'], true];
        yield 'REGULARISER_COMMANDE × Admin (●)' => [Permission::REGULARISER_COMMANDE, ['ROLE_ADMIN'], true];

        yield 'SUPPRIMER_COMMANDE_SANS_BL × Magasinier (—)' => [Permission::SUPPRIMER_COMMANDE_SANS_BL, ['ROLE_MAGASINIER'], false];
        yield 'SUPPRIMER_COMMANDE_SANS_BL × Secrétaire (●)' => [Permission::SUPPRIMER_COMMANDE_SANS_BL, ['ROLE_SECRETAIRE'], true];
        yield 'SUPPRIMER_COMMANDE_SANS_BL × Admin (●)' => [Permission::SUPPRIMER_COMMANDE_SANS_BL, ['ROLE_ADMIN'], true];

        // Stock et mouvements.
        yield 'CREER_COMPENSATION × Magasinier (—)' => [Permission::CREER_COMPENSATION, ['ROLE_MAGASINIER'], false];
        yield 'CREER_COMPENSATION × Secrétaire (—)' => [Permission::CREER_COMPENSATION, ['ROLE_SECRETAIRE'], false];
        yield 'CREER_COMPENSATION × Admin (●)' => [Permission::CREER_COMPENSATION, ['ROLE_ADMIN'], true];

        yield 'LANCER_CONTROLE_COHERENCE × Magasinier (—)' => [Permission::LANCER_CONTROLE_COHERENCE, ['ROLE_MAGASINIER'], false];
        yield 'LANCER_CONTROLE_COHERENCE × Secrétaire (—)' => [Permission::LANCER_CONTROLE_COHERENCE, ['ROLE_SECRETAIRE'], false];
        yield 'LANCER_CONTROLE_COHERENCE × Admin (●)' => [Permission::LANCER_CONTROLE_COHERENCE, ['ROLE_ADMIN'], true];

        // Inventaires.
        yield 'CREER_SAISIR_INVENTAIRE × Magasinier (●)' => [Permission::CREER_SAISIR_INVENTAIRE, ['ROLE_MAGASINIER'], true];
        yield 'CREER_SAISIR_INVENTAIRE × Secrétaire (—)' => [Permission::CREER_SAISIR_INVENTAIRE, ['ROLE_SECRETAIRE'], false];
        yield 'CREER_SAISIR_INVENTAIRE × Admin (●)' => [Permission::CREER_SAISIR_INVENTAIRE, ['ROLE_ADMIN'], true];

        yield 'VALIDER_INVENTAIRE × Magasinier (●)' => [Permission::VALIDER_INVENTAIRE, ['ROLE_MAGASINIER'], true];
        yield 'VALIDER_INVENTAIRE × Secrétaire (—)' => [Permission::VALIDER_INVENTAIRE, ['ROLE_SECRETAIRE'], false];
        yield 'VALIDER_INVENTAIRE × Admin (●)' => [Permission::VALIDER_INVENTAIRE, ['ROLE_ADMIN'], true];

        yield 'ANNULER_INVENTAIRE × Magasinier (●)' => [Permission::ANNULER_INVENTAIRE, ['ROLE_MAGASINIER'], true];
        yield 'ANNULER_INVENTAIRE × Secrétaire (—)' => [Permission::ANNULER_INVENTAIRE, ['ROLE_SECRETAIRE'], false];
        yield 'ANNULER_INVENTAIRE × Admin (●)' => [Permission::ANNULER_INVENTAIRE, ['ROLE_ADMIN'], true];

        // Audit.
        yield 'CONSULTER_AUDIT × Magasinier (—)' => [Permission::CONSULTER_AUDIT, ['ROLE_MAGASINIER'], false];
        yield 'CONSULTER_AUDIT × Secrétaire (—)' => [Permission::CONSULTER_AUDIT, ['ROLE_SECRETAIRE'], false];
        yield 'CONSULTER_AUDIT × Admin (●)' => [Permission::CONSULTER_AUDIT, ['ROLE_ADMIN'], true];

        // Éditions.
        yield 'EXPORTER_DONNEES × Magasinier (—)' => [Permission::EXPORTER_DONNEES, ['ROLE_MAGASINIER'], false];
        yield 'EXPORTER_DONNEES × Secrétaire (○ lecture seule)' => [Permission::EXPORTER_DONNEES, ['ROLE_SECRETAIRE'], false];
        yield 'EXPORTER_DONNEES × Admin (●)' => [Permission::EXPORTER_DONNEES, ['ROLE_ADMIN'], true];

        // Administration.
        yield 'GERER_UTILISATEURS × Magasinier (—)' => [Permission::GERER_UTILISATEURS, ['ROLE_MAGASINIER'], false];
        yield 'GERER_UTILISATEURS × Secrétaire (—)' => [Permission::GERER_UTILISATEURS, ['ROLE_SECRETAIRE'], false];
        yield 'GERER_UTILISATEURS × Admin (●)' => [Permission::GERER_UTILISATEURS, ['ROLE_ADMIN'], true];

        // Référentiels — transfert de produit (UC-M2-05, révision v2.5 : admin + secrétaire).
        yield 'TRANSFERER_PRODUIT × Magasinier (—)' => [Permission::TRANSFERER_PRODUIT, ['ROLE_MAGASINIER'], false];
        yield 'TRANSFERER_PRODUIT × Secrétaire (●)' => [Permission::TRANSFERER_PRODUIT, ['ROLE_SECRETAIRE'], true];
        yield 'TRANSFERER_PRODUIT × Admin (●)' => [Permission::TRANSFERER_PRODUIT, ['ROLE_ADMIN'], true];

        // Référentiels — rattrapage des codes-barres (UC-M2-06, SFD : « Acteur :
        // administrateur »).
        yield 'GENERER_CODES_BARRES × Magasinier (—)' => [Permission::GENERER_CODES_BARRES, ['ROLE_MAGASINIER'], false];
        yield 'GENERER_CODES_BARRES × Secrétaire (—)' => [Permission::GENERER_CODES_BARRES, ['ROLE_SECRETAIRE'], false];
        yield 'GENERER_CODES_BARRES × Admin (●)' => [Permission::GENERER_CODES_BARRES, ['ROLE_ADMIN'], true];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('matricePermissionsProvider')]
    public function testMatricePermissions(Permission $permission, array $roles, bool $accesAttendu): void
    {
        $voter = $this->creerVoter();
        $email = sprintf('%s@skh.test', strtolower(str_replace('ROLE_', '', $roles[0])));
        $token = $this->creerToken($this->creerUtilisateur($email), $roles);

        $resultat = $voter->vote($token, null, [$permission]);

        self::assertSame(
            $accesAttendu ? VoterInterface::ACCESS_GRANTED : VoterInterface::ACCESS_DENIED,
            $resultat,
            sprintf(
                '%s pour %s : attendu %s selon docs/Lot3/10_Securite.md §2.',
                $permission->value,
                implode(',', $roles),
                $accesAttendu ? 'ACCESS_GRANTED' : 'ACCESS_DENIED',
            ),
        );
    }

    // -----------------------------------------------------------------
    // ANNULER_BL — pendant symétrique de MODIFIER_BL (aucun test existant
    // sur ANNULER_BL avant la Tâche 10). Même règle RG-MAG : le créateur du
    // BL ou l'administrateur peuvent annuler ; le contrôle par rôle est en
    // sourdine par défaut (`controle_role_bl_actif = false`).
    // -----------------------------------------------------------------

    public function testAnnulerBlControleEnSourdineParDefautAccordeAuMagasinierNonCreateur(): void
    {
        $voter = $this->creerVoter(controleRoleBlActif: false);
        $token = $this->creerToken($this->creerUtilisateur('magasinier@skh.test'), ['ROLE_MAGASINIER']);

        $bl = new BonLivraison();
        $bl->setSaisiPar('quelquun-dautre@skh.test');

        self::assertSame(
            VoterInterface::ACCESS_GRANTED,
            $voter->vote($token, $bl, [Permission::ANNULER_BL]),
            'Toggle désactivé (défaut) : le contrôle par rôle est "en sourdine", tout magasinier peut annuler.'
        );
    }

    public function testAnnulerBlControleEnSourdineParDefautAccordeAuSecretaireNonCreateur(): void
    {
        $voter = $this->creerVoter(controleRoleBlActif: false);
        $token = $this->creerToken($this->creerUtilisateur('secretaire@skh.test'), ['ROLE_SECRETAIRE']);

        $bl = new BonLivraison();
        $bl->setSaisiPar('quelquun-dautre@skh.test');

        self::assertSame(
            VoterInterface::ACCESS_GRANTED,
            $voter->vote($token, $bl, [Permission::ANNULER_BL]),
            'Toggle désactivé (défaut) : le contrôle par rôle est "en sourdine", toute secrétaire peut annuler.'
        );
    }

    public function testAnnulerBlControleActifRefuseAUnNonCreateurNonAdmin(): void
    {
        $voter = $this->creerVoter(controleRoleBlActif: true);
        $token = $this->creerToken($this->creerUtilisateur('magasinier@skh.test'), ['ROLE_MAGASINIER']);

        $bl = new BonLivraison();
        $bl->setSaisiPar('quelquun-dautre@skh.test');

        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($token, $bl, [Permission::ANNULER_BL]));
    }

    public function testAnnulerBlControleActifAccordeAuCreateur(): void
    {
        $voter = $this->creerVoter(controleRoleBlActif: true);
        $token = $this->creerToken($this->creerUtilisateur('magasinier@skh.test'), ['ROLE_MAGASINIER']);

        $bl = new BonLivraison();
        $bl->setSaisiPar('magasinier@skh.test');

        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($token, $bl, [Permission::ANNULER_BL]));
    }

    public function testAnnulerBlControleActifAccordeAAdminSurBlNonCree(): void
    {
        $voter = $this->creerVoter(controleRoleBlActif: true);
        $token = $this->creerToken($this->creerUtilisateur('admin@skh.test'), ['ROLE_ADMIN']);

        $bl = new BonLivraison();
        $bl->setSaisiPar('quelquun-dautre@skh.test');

        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($token, $bl, [Permission::ANNULER_BL]));
    }
}
