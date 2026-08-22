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
 * Test HTTP de `AccueilController::index()` : parcours nominal (200 pour un
 * utilisateur authentifié), rejet d'accès anonyme (redirection vers la
 * connexion), et couverture des liens de navigation par rôle/permission
 * (ajoutée en Tâche 5 du plan de refonte AdminLTE).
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
     * Un administrateur voit les 10 domaines de la nav : la hiérarchie de rôles
     * (`security.yaml`, `ROLE_ADMIN: [ROLE_SECRETAIRE, ROLE_MAGASINIER]`)
     * satisfait toutes les permissions vérifiées par `_navigation.html.twig`,
     * y compris les 3 liens de création de vente (`vente_directe_nouveau`,
     * `livraison_sans_bc_nouveau`, `commande_nouveau`) ajoutés par le correctif
     * « liens de création de vente manquants » (commit 29b3ca2 sur main, avant
     * la refonte AdminLTE) — ce test était resté figé à 7 routes et n'avait
     * jamais été mis à jour ; corrigé ici (gap de couverture réel, cf. brief
     * Tâche 5).
     */
    public function testUnAdminVoitLesDixLiensDeNavigation(): void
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
            'vente_directe_nouveau',
            'livraison_sans_bc_nouveau',
            'commande_nouveau',
        ];

        foreach ($routesAttendues as $route) {
            $url = $router->generate($route);
            self::assertCount(1, $crawler->filter(sprintf('a[href="%s"]', $url)), sprintf('Un administrateur doit voir le lien vers %s.', $route));
        }
    }

    /**
     * VENTE_DIRECTE et LIVRAISON_SANS_BC sont ouvertes à
     * ROLE_MAGASINIER/ROLE_SECRETAIRE/ROLE_ADMIN (`PermissionVoter::ROLES_PAR_PERMISSION`).
     * CREER_COMMANDE est réservée magasinier/admin depuis la révision v2.2
     * (docs/00_REVISION_v2.2_Permission_Creation_Commande.md) : un
     * magasinier doit donc voir ses 3 liens de création.
     */
    public function testUnMagasinierVoitSesTroisLiensDeCreation(): void
    {
        $utilisateur = $this->creerUtilisateurJetable('nav-magasinier-creation', ['ROLE_MAGASINIER']);
        $this->client->loginUser($utilisateur);

        $crawler = $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();

        $router = self::getContainer()->get('router');

        $urlVenteDirecte = $router->generate('vente_directe_nouveau');
        self::assertCount(1, $crawler->filter(sprintf('a[href="%s"]', $urlVenteDirecte)), 'VENTE_DIRECTE (magasinier/secrétaire/admin) : un magasinier doit voir le lien Vente directe.');

        $urlLivraisonSansBc = $router->generate('livraison_sans_bc_nouveau');
        self::assertCount(1, $crawler->filter(sprintf('a[href="%s"]', $urlLivraisonSansBc)), 'LIVRAISON_SANS_BC (magasinier/secrétaire/admin) : un magasinier doit voir le lien Livraison sans BC.');

        $urlCommande = $router->generate('commande_nouveau');
        self::assertCount(1, $crawler->filter(sprintf('a[href="%s"]', $urlCommande)), 'CREER_COMMANDE (magasinier/admin, révision v2.2) : un magasinier doit voir le lien Nouveau bon de commande.');
    }

    /**
     * Pendant de `testUnMagasinierVoitSesTroisLiensDeCreation` : depuis la
     * révision v2.2, CREER_COMMANDE est retirée à ROLE_SECRETAIRE — le lien
     * `commande_nouveau` doit désormais lui être invisible, alors qu'il
     * lui était accessible avant cette révision.
     */
    public function testUneSecretaireNeVoitPasLeLienCommande(): void
    {
        $utilisateur = $this->creerUtilisateurJetable('nav-secretaire-commande', ['ROLE_SECRETAIRE']);
        $this->client->loginUser($utilisateur);

        $crawler = $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();

        $urlCommande = self::getContainer()->get('router')->generate('commande_nouveau');
        self::assertCount(0, $crawler->filter(sprintf('a[href="%s"]', $urlCommande)), 'CREER_COMMANDE (magasinier/admin, révision v2.2) : une secrétaire ne doit plus voir le lien Nouveau bon de commande.');
    }

    /**
     * Confirme l'absence de toute référence résiduelle à l'ancienne mécanique
     * de shell/préférence d'affichage (pré-AdminLTE) dans les tests — devrait
     * déjà être vrai depuis la Tâche 4, cette assertion le vérifie dans le
     * cadre de la couverture de cette tâche.
     */
    public function testAucuneReferenceALancienneMecaniqueDeShell(): void
    {
        $racineProjet = __DIR__ . '/../..';
        $motifs = ['PreferenceAffichageController', 'layout_controller', 'shell--'];
        $fichiersAvecReference = [];

        foreach (['src', 'templates', 'assets', 'tests'] as $repertoire) {
            $iterateur = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($racineProjet . '/' . $repertoire, \FilesystemIterator::SKIP_DOTS)
            );

            foreach ($iterateur as $fichier) {
                if (!$fichier->isFile() || $fichier->getRealPath() === __FILE__) {
                    continue;
                }

                $contenu = file_get_contents($fichier->getRealPath());
                foreach ($motifs as $motif) {
                    if (str_contains($contenu, $motif)) {
                        $fichiersAvecReference[] = $fichier->getPathname() . ' (' . $motif . ')';
                        break;
                    }
                }
            }
        }

        self::assertSame([], $fichiersAvecReference, 'Aucun fichier de src/, templates/, assets/ ou tests/ ne doit plus référencer PreferenceAffichageController, layout_controller ou une classe shell--* (ancienne mécanique pré-AdminLTE).');
    }

    /**
     * Le lien Déconnexion (`app_logout`) a été déplacé dans `app-header` par
     * la refonte AdminLTE (Tâche 2) : confirme que ce déplacement n'a pas fait
     * disparaître la fonctionnalité — présent pour un utilisateur authentifié,
     * absent pour un anonyme (qui n'atteint même pas la page, cf.
     * `testUnAnonymeEstRedirigeVersLaConnexion`).
     */
    public function testLeLienDeconnexionEstPresentPourUnUtilisateurAuthentifie(): void
    {
        $utilisateur = $this->creerUtilisateurJetable('nav-logout', ['ROLE_MAGASINIER']);
        $this->client->loginUser($utilisateur);

        $crawler = $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();

        $urlLogout = self::getContainer()->get('router')->generate('app_logout');
        self::assertCount(1, $crawler->filter(sprintf('a[href="%s"]', $urlLogout)), 'Un utilisateur authentifié doit voir le lien Déconnexion (app-header, Tâche 2).');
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
