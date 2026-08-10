<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Domain\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Tâche 4 (plan UI, coquille de navigation) — test de fumée HTTP de
 * `AccueilController::index()` : couverture exhaustive volontairement hors
 * périmètre (Task 5 du plan, brief Tâche 4). Ce test couvre uniquement le
 * parcours nominal (200 pour un utilisateur authentifié) et le rejet d'accès
 * anonyme (redirection vers la connexion, via `access_control` générique).
 */
final class AccueilControllerTest extends WebTestCase
{
    private const MOT_DE_PASSE = 'Provisoire-2026-Xk!';

    private KernelBrowser $client;

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private UserPasswordHasherInterface $passwordHasher;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->passwordHasher = self::getContainer()->get(UserPasswordHasherInterface::class);

        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testUnUtilisateurAuthentifieAccedeALaccueil(): void
    {
        $utilisateur = $this->creerUtilisateurJetable('accueil-ok', ['ROLE_MAGASINIER']);
        $this->client->loginUser($utilisateur);

        $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Bienvenue');
    }

    public function testUnAnonymeEstRedirigeVersLaConnexion(): void
    {
        $this->client->request('GET', '/');

        self::assertResponseRedirects();
    }

    /**
     * Connexion réelle (formulaire `/login` réellement crawlé et soumis, PAS
     * `loginUser()` qui contourne entièrement le firewall) sans lien profond
     * mémorisé au préalable : `default_target_path: app_accueil`
     * (config/packages/security.yaml) doit rediriger vers `/`. Même patron
     * que `SecurityFirewallTest::testUneConnexionReussieOuvreLaSessionEtJournaliseSansMotif()`.
     */
    public function testUneConnexionReussieSansLienProfondRedirigeVersLaccueil(): void
    {
        $utilisateur = $this->creerUtilisateurJetable('connexion-cible', ['ROLE_MAGASINIER']);

        $crawler = $this->client->request('GET', '/login');
        $formulaire = $crawler->selectButton('Se connecter')->form([
            '_username' => $utilisateur->getEmail(),
            '_password' => self::MOT_DE_PASSE,
        ]);
        $this->client->submit($formulaire);

        self::assertResponseRedirects('/', 302, 'Sans lien profond mémorisé, default_target_path (security.yaml) doit rediriger vers app_accueil (/).');

        $this->client->followRedirect();

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Bienvenue');
    }

    /**
     * Visibilité de la nav par rôle (`_navigation.html.twig`, `is_granted()`
     * par permission — `PermissionVoter`) : 3 cas représentatifs, pas les 27
     * permissions. GERER_TIERS est réservé secrétaire/admin (`Permission.php`,
     * `PermissionVoter::ROLES_PAR_PERMISSION`) : un magasinier ne doit pas voir
     * le lien Tiers.
     */
    public function testUnMagasinierNeVoitPasLeLienTiers(): void
    {
        $utilisateur = $this->creerUtilisateurJetable('nav-magasinier', ['ROLE_MAGASINIER']);
        $this->client->loginUser($utilisateur);

        $crawler = $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();

        $urlTiers = self::getContainer()->get('router')->generate('tiers_liste');
        self::assertCount(0, $crawler->filter(sprintf('a[href="%s"]', $urlTiers)), 'GERER_TIERS (secrétaire/admin) : un magasinier ne doit pas voir le lien Tiers.');
    }

    /**
     * CREER_SAISIR_INVENTAIRE est réservé magasinier/admin : une secrétaire ne
     * doit pas voir le lien Inventaires.
     */
    public function testUneSecretaireNeVoitPasLeLienInventaires(): void
    {
        $utilisateur = $this->creerUtilisateurJetable('nav-secretaire', ['ROLE_SECRETAIRE']);
        $this->client->loginUser($utilisateur);

        $crawler = $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();

        $urlInventaires = self::getContainer()->get('router')->generate('inventaire_liste');
        self::assertCount(0, $crawler->filter(sprintf('a[href="%s"]', $urlInventaires)), 'CREER_SAISIR_INVENTAIRE (magasinier/admin) : une secrétaire ne doit pas voir le lien Inventaires.');
    }

    /**
     * Un administrateur voit les 7 domaines de la nav : la hiérarchie de rôles
     * (`security.yaml`, `ROLE_ADMIN: [ROLE_SECRETAIRE, ROLE_MAGASINIER]`)
     * satisfait toutes les permissions vérifiées par `_navigation.html.twig`.
     */
    public function testUnAdminVoitLesSeptLiensDeNavigation(): void
    {
        $utilisateur = $this->creerUtilisateurJetable('nav-admin', ['ROLE_ADMIN']);
        $this->client->loginUser($utilisateur);

        $crawler = $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();

        $router = self::getContainer()->get('router');
        $routesAttendues = [
            'produit_liste',
            'tiers_liste',
            'magasins_liste',
            'entree_stock_historique',
            'vente_recherche_liste',
            'inventaire_liste',
            'edition_etat_stock',
        ];

        foreach ($routesAttendues as $route) {
            $url = $router->generate($route);
            self::assertCount(1, $crawler->filter(sprintf('a[href="%s"]', $url)), sprintf('Un administrateur doit voir le lien vers %s.', $route));
        }
    }

    /**
     * @param list<string> $roles
     */
    private function creerUtilisateurJetable(string $prefixe, array $roles): User
    {
        $utilisateur = new User();
        $utilisateur->setEmail(sprintf('t4.%s.%s@t.test', $prefixe, substr(uniqid(), -8)));
        $utilisateur->setRoles($roles);
        $utilisateur->setPassword($this->passwordHasher->hashPassword($utilisateur, self::MOT_DE_PASSE));
        $utilisateur->setFirstConnexion(false);

        $this->entityManager->persist($utilisateur);
        $this->entityManager->flush();

        self::assertNotNull($utilisateur->getId(), 'Précondition : l\'utilisateur jetable doit avoir été réellement persisté.');

        return $utilisateur;
    }
}
