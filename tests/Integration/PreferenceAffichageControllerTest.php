<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Domain\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Tâche 2 (plan UI, coquille de navigation) — test de fumée HTTP de
 * `PreferenceAffichageController::enregistrer()` : couverture exhaustive
 * volontairement hors périmètre (Task 5 du plan, brief Tâche 2). Ce test
 * couvre uniquement le parcours nominal (204 + session écrite), le rejet
 * CSRF (403) et le rejet de validation stricte (400, session non modifiée).
 *
 * Même patron d'isolation que `MagasinControllerTest` : `disableReboot()`,
 * rollback DBAL en tearDown() — même si cette action n'écrit rien en base,
 * la création de l'utilisateur jetable, elle, y écrit.
 */
final class PreferenceAffichageControllerTest extends WebTestCase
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

    public function testUnUtilisateurAuthentifiePeutEnregistrerSaPreference(): void
    {
        $utilisateur = $this->creerUtilisateurJetable('pref-ok', ['ROLE_MAGASINIER']);
        $this->client->loginUser($utilisateur);

        $jeton = $this->genererJetonCsrf();

        $this->client->request(
            'POST',
            '/preferences/affichage',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode(['disposition' => 'haute', 'reduite' => true, '_csrf_token' => $jeton], JSON_THROW_ON_ERROR),
        );

        self::assertResponseStatusCodeSame(204);

        $session = $this->client->getRequest()->getSession();
        self::assertSame('haute', $session->get('ui.disposition'));
        self::assertTrue($session->get('ui.reduite'));
    }

    public function testUnJetonCsrfInvalideEstRefuse(): void
    {
        $utilisateur = $this->creerUtilisateurJetable('pref-csrf', ['ROLE_MAGASINIER']);
        $this->client->loginUser($utilisateur);

        $this->client->request(
            'POST',
            '/preferences/affichage',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode(['disposition' => 'haute', 'reduite' => true, '_csrf_token' => 'invalide'], JSON_THROW_ON_ERROR),
        );

        self::assertResponseStatusCodeSame(403);
    }

    public function testUneDispositionHorsWhitelistEstRefuseeSansEcritureEnSession(): void
    {
        $utilisateur = $this->creerUtilisateurJetable('pref-400', ['ROLE_MAGASINIER']);
        $this->client->loginUser($utilisateur);

        $jeton = $this->genererJetonCsrf();

        $this->client->request(
            'POST',
            '/preferences/affichage',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode(['disposition' => 'diagonale', 'reduite' => true, '_csrf_token' => $jeton], JSON_THROW_ON_ERROR),
        );

        self::assertResponseStatusCodeSame(400);

        $session = $this->client->getRequest()->getSession();
        self::assertFalse($session->has('ui.disposition'), 'Aucune écriture en session en cas de 400.');
    }

    public function testUneValeurReduiteNonBooleenneEstRefusee(): void
    {
        $utilisateur = $this->creerUtilisateurJetable('pref-bool', ['ROLE_MAGASINIER']);
        $this->client->loginUser($utilisateur);

        $jeton = $this->genererJetonCsrf();

        $this->client->request(
            'POST',
            '/preferences/affichage',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode(['disposition' => 'laterale', 'reduite' => 'oui', '_csrf_token' => $jeton], JSON_THROW_ON_ERROR),
        );

        self::assertResponseStatusCodeSame(400, 'reduite doit être un booléen strict, pas une coercition de string.');
    }

    /**
     * Bout en bout Tâche 1 (`base.html.twig` lit `app.session.get('ui.disposition', ...)`)
     * + Tâche 2 (`PreferenceAffichageController` écrit `ui.disposition` en
     * session) réunies — le SEUL test du module qui les vérifie ensemble.
     * Sans lui, une clé de session mal orthographiée d'un côté (ex.
     * `ui.disposition` écrit ici, `ui.dispositions` lu là) passerait
     * inaperçue malgré des tests unitaires par tâche tous verts : ce test
     * enregistre réellement une préférence via `POST /preferences/affichage`,
     * PUIS vérifie que `GET /` (Tâche 4) rend bien `#app-shell` avec la classe
     * CSS correspondante.
     */
    public function testUnePreferenceEnregistreeEstReflecteeSurLeShellDeLaPageSuivante(): void
    {
        $utilisateur = $this->creerUtilisateurJetable('pref-e2e', ['ROLE_MAGASINIER']);
        $this->client->loginUser($utilisateur);

        $jeton = $this->genererJetonCsrf();

        $this->client->request(
            'POST',
            '/preferences/affichage',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode(['disposition' => 'haute', 'reduite' => false, '_csrf_token' => $jeton], JSON_THROW_ON_ERROR),
        );

        self::assertResponseStatusCodeSame(204, 'Précondition : la préférence doit avoir été réellement enregistrée en session.');

        $crawler = $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();
        $classesAppShell = $crawler->filter('#app-shell')->attr('class');
        self::assertNotNull($classesAppShell);
        self::assertStringContainsString('shell--haute', $classesAppShell, 'base.html.twig (Tâche 1) doit lire "ui.disposition" écrit par PreferenceAffichageController (Tâche 2).');
    }

    /**
     * Endpoint testé exclusivement en JSON (`fetch()`, pas de formulaire
     * HTML rendu) : impossible de récupérer le jeton via
     * `$crawler->filter('input[name="_csrf_token"]')` comme le font les
     * autres tests d'intégration du projet (ex. `VenteDirecteControllerTest`).
     * Une requête GET légère (`edition_etat_stock`, aucune permission dédiée)
     * démarre d'abord une session authentifiée réelle ; le jeton est ensuite
     * généré via `CsrfTokenManager`, qui exige un `Request` courant sur la
     * pile (`RequestStack::getSession()`) — poussé/retiré manuellement ici
     * avec la MÊME session que celle du client de test, pour que le jeton
     * généré soit valide vis-à-vis de la requête POST réelle qui suit.
     */
    private function genererJetonCsrf(): string
    {
        $this->client->request('GET', '/editions/etats/stock');
        self::assertResponseIsSuccessful('Précondition : la session doit démarrer via une requête authentifiée réelle.');

        $session = $this->client->getRequest()->getSession();

        /** @var RequestStack $requestStack */
        $requestStack = self::getContainer()->get('request_stack');
        $requeteFictive = Request::create('/');
        $requeteFictive->setSession($session);
        $requestStack->push($requeteFictive);

        try {
            $jeton = (string) self::getContainer()->get('security.csrf.token_manager')->getToken('preference-affichage');
            // Le token est écrit sur l'objet Session courant, mais rien ne le
            // persiste vers le stockage tant qu'aucun cycle requête/réponse
            // réel ne se termine (c'est normalement `SessionListener::onKernelResponse`
            // qui appelle save()) : sans cet appel explicite, la requête POST
            // suivante rechargerait une session sans le jeton fraîchement posé.
            $session->save();
        } finally {
            $requestStack->pop();
        }

        return $jeton;
    }

    /**
     * @param list<string> $roles
     */
    private function creerUtilisateurJetable(string $prefixe, array $roles): User
    {
        $utilisateur = new User();
        $utilisateur->setEmail(sprintf('t2.%s.%s@t.test', $prefixe, substr(uniqid(), -8)));
        $utilisateur->setRoles($roles);
        $utilisateur->setPassword($this->passwordHasher->hashPassword($utilisateur, self::MOT_DE_PASSE));
        $utilisateur->setFirstConnexion(false);

        $this->entityManager->persist($utilisateur);
        $this->entityManager->flush();

        self::assertNotNull($utilisateur->getId(), 'Précondition : l\'utilisateur jetable doit avoir été réellement persisté.');

        return $utilisateur;
    }
}
