<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use App\Domain\Entity\BonLivraison;
use App\Domain\Entity\User;
use App\Infrastructure\Security\Permission;
use App\Infrastructure\Security\PermissionVoter;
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
        $token = $this->creerToken($this->creerUtilisateur('secretaire@skh.test'), ['ROLE_SECRETAIRE']);

        // Appel naturel : l'INSTANCE de l'enum, pas Permission::CREER_COMMANDE->value.
        $resultat = $voter->vote($token, null, [Permission::CREER_COMMANDE]);

        self::assertSame(
            VoterInterface::ACCESS_GRANTED,
            $resultat,
            'isGranted(Permission::CREER_COMMANDE, ...) doit accorder l\'accès à ROLE_SECRETAIRE — '
            .'si ce test échoue avec ACCESS_ABSTAIN, supports() rejette silencieusement l\'instance d\'enum.'
        );
    }

    public function testIsGrantedAvecInstanceDEnumRefuseLAccesPourUnRoleNonAutorise(): void
    {
        $voter = $this->creerVoter();
        $token = $this->creerToken($this->creerUtilisateur('magasinier@skh.test'), ['ROLE_MAGASINIER']);

        // CREER_COMMANDE est réservé à ROLE_SECRETAIRE/ROLE_ADMIN : un magasinier
        // seul doit être refusé — et non pas abstenu (ce qui masquerait le bug).
        $resultat = $voter->vote($token, null, [Permission::CREER_COMMANDE]);

        self::assertSame(VoterInterface::ACCESS_DENIED, $resultat);
    }

    public function testIsGrantedAvecLaValeurStringFonctionneAussi(): void
    {
        $voter = $this->creerVoter();
        $token = $this->creerToken($this->creerUtilisateur('secretaire@skh.test'), ['ROLE_SECRETAIRE']);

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
}
