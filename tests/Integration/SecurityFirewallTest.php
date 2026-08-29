<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Domain\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Tâche 8 (M1) — premier test HTTP fonctionnel du projet : pare-feu
 * (`config/packages/security.yaml`) exercé par de VRAIES requêtes HTTP via
 * `WebTestCase`, formulaire `/login` réellement crawlé et soumis (CSRF inclus),
 * et non par le raccourci `$client->loginUser()` — qui contournerait
 * entièrement l'authenticator et ne prouverait ni l'audit (M7,
 * `SecurityAuditSubscriber`, non modifié ici) ni le throttling (Tâche 2).
 *
 * ISOLATION — variante HTTP du patron transactionnel déjà établi
 * (`ChangerMotDePasseUseCaseTest`, `SecurityAuditSubscriberTest`) : par défaut,
 * `KernelBrowser` REBOOTE le kernel (donc reconstruit le conteneur et rouvre
 * une connexion DBAL neuve) avant chaque requête suivant la première
 * (`KernelBrowser::doRequest()`, `vendor/symfony/framework-bundle/
 * KernelBrowser.php`). Une transaction ouverte sur la connexion capturée en
 * setUp() deviendrait alors invisible des requêtes suivantes (connexion PDO
 * différente ⇒ isolation MySQL), et l'utilisateur jetable qu'on y a persisté
 * serait introuvable au moment de l'authentification. `$client->disableReboot()`
 * neutralise ce rebootage : un seul kernel, un seul conteneur, une seule
 * connexion DBAL pour tout le test — la transaction ouverte en setUp() reste
 * donc active (et visible) sur toute la séquence de requêtes, y compris les
 * écritures faites par le vrai firewall et par `SecurityAuditSubscriber`
 * (persist()+flush() sans transaction explicite : ils s'exécutent dans la
 * transaction déjà ouverte par le test, sans la clôturer). Le rollback en
 * tearDown() est le seul nettoyage possible pour `AuditLog`, immuable
 * (CLAUDE.md règle 6 : pas de DELETE).
 *
 * RG-SEC — le message d'échec ne doit jamais distinguer « compte inexistant »
 * de « mot de passe faux » : `AuthenticatorManager::isSensitiveException()`
 * (vendor/symfony/security-http/Authentication/AuthenticatorManager.php)
 * réécrit toute `UserNotFoundException` en `BadCredentialsException` générique
 * avant même de dispatcher `LoginFailureEvent` — donc avant que
 * `SecurityAuditSubscriber` ou le contrôleur de connexion ne la voient. Le test
 * vérifie l'observable (texte affiché strictement identique), pas
 * l'implémentation.
 *
 * RISQUE RÉSIDUEL — throttling inter-exécutions : aucun
 * `config/packages/rate_limiter.yaml` n'existe dans ce projet (Tâche 2,
 * décision assumée) ; `login_throttling` utilise donc la politique Symfony
 * par défaut, dont le compteur global par IP (25 tentatives/minute) est
 * stocké sur le cache fichier — un stockage qui SURVIT au rollback de
 * tearDown() (ce n'est pas une écriture en base). Des exécutions répétées
 * et rapprochées de cette classe (boucle d'édition locale, retry CI dans la
 * même minute) peuvent donc, en théorie, faire échouer
 * testLeSixiemeEchecConsecutifEstBloqueParLeThrottling() pour une raison
 * étrangère au code testé. Le compteur PAR COMPTE (email unique par
 * scénario, cf. ci-dessus) reste, lui, correctement isolé — seul le
 * compteur global par IP est concerné, et seulement en cas d'exécutions
 * très rapprochées.
 */
final class SecurityFirewallTest extends WebTestCase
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

    /**
     * Connexion réussie : session ouverte (preuve : une route protégée devient
     * accessible juste après, sans nouvelle authentification), redirection
     * hors de /login, et exactement une entrée d'audit CONNEXION sans motif.
     */
    public function testUneConnexionReussieOuvreLaSessionEtJournaliseSansMotif(): void
    {
        $email = $this->creerUtilisateurJetable('connexion-ok');

        $crawler = $this->client->request('GET', '/login');
        $formulaire = $crawler->selectButton('Se connecter')->form([
            '_username' => $email,
            '_password' => self::MOT_DE_PASSE,
        ]);
        $this->client->submit($formulaire);

        self::assertResponseRedirects(null, 302, 'Une connexion réussie doit rediriger hors de /login.');
        self::assertNotSame('/login', $this->client->getResponse()->headers->get('Location'), 'La redirection ne doit pas renvoyer vers /login.');

        // Preuve que la session est réellement ouverte : une route protégée,
        // inaccessible sans authentification, répond maintenant.
        $this->client->request('GET', '/magasins');
        self::assertResponseIsSuccessful('Une route protégée doit être accessible juste après une connexion réussie.');

        $lignes = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Utilisateur = ? AND Action = ? ORDER BY IDAudit ASC',
            [$email, 'CONNEXION'],
        );

        self::assertCount(1, $lignes, 'Une connexion réussie doit produire exactement une entrée CONNEXION.');
        self::assertNull($lignes[0]['Motif'], 'Une connexion réussie ne porte aucun motif.');
        self::assertSame('SYMFONY', $lignes[0]['Application'], 'CLAUDE.md règle 7 : signé SYMFONY.');
    }

    /**
     * Échec par mot de passe faux : redirection PRG vers /login puis message
     * générique affiché, entrée d'audit CONNEXION/motif « échec ».
     */
    public function testUnMotDePasseFauxEchoueAvecUnMessageGeneriqueEtEstJournalise(): void
    {
        $email = $this->creerUtilisateurJetable('mdp-faux');

        $crawler = $this->client->request('GET', '/login');
        $formulaire = $crawler->selectButton('Se connecter')->form([
            '_username' => $email,
            '_password' => 'CeciEstFaux-123!',
        ]);
        $this->client->submit($formulaire);

        // Patron officiel Symfony (DefaultAuthenticationFailureHandler) :
        // Post-Redirect-Get — l'échec redirige d'abord vers /login (302),
        // l'erreur n'étant rendue que sur le GET suivant (session).
        self::assertResponseRedirects('/login', 302, 'Un échec de connexion redirige vers /login (PRG), pas un 200 direct.');
        $crawler = $this->client->followRedirect();

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.skh-auth__error', 'Un message d\'erreur doit être affiché.');
        self::assertCount(1, $crawler->filter('.skh-auth__error'), 'Un seul message d\'erreur ne doit être affiché — jamais un indice supplémentaire sur le champ fautif.');

        $lignes = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Utilisateur = ? AND Action = ? ORDER BY IDAudit ASC',
            [$email, 'CONNEXION'],
        );

        self::assertCount(1, $lignes, 'Un échec doit produire exactement une entrée CONNEXION.');
        self::assertSame('échec', $lignes[0]['Motif'], 'Dictionnaire A.14 : motif "échec" (accent compris).');
    }

    /**
     * Revue finale M1 — Finding Important : la protection CSRF n'était
     * jamais testée en situation d'échec. Un jeton `_csrf_token` forgé (le
     * vrai formulaire est crawlé, seule sa valeur est écrasée) doit être
     * refusé exactement comme un mauvais mot de passe :
     * `CsrfProtectionListener::checkPassport()`
     * (vendor/symfony/security-http/EventListener/CsrfProtectionListener.php)
     * lève `InvalidCsrfTokenException` — une `AuthenticationException` comme
     * une autre — que `AuthenticatorManager` traite via le même
     * `failureHandler` (PRG vers /login) que `BadCredentialsException`.
     * `UserBadge::getUserIdentifier()` reste utilisable même si le badge
     * n'est jamais résolu (l'identifiant est fourni au constructeur,
     * indépendamment du chargement de l'utilisateur), donc
     * `SecurityAuditSubscriber::onLoginFailure()` journalise normalement.
     *
     * Retirer `enable_csrf: true` de security.yaml, ou `authenticate` de
     * `stateless_token_ids` (config/packages/csrf.yaml), laisserait ce test
     * seul détecter la régression : sans ce test, un jeton toujours accepté
     * n'aurait fait échouer aucun des tests existants (tous soumettent le
     * vrai jeton crawlé).
     */
    public function testUnJetonCsrfInvalideSurLaConnexionEstRefuse(): void
    {
        $email = $this->creerUtilisateurJetable('csrf-nego');

        $crawler = $this->client->request('GET', '/login');
        $formulaire = $crawler->selectButton('Se connecter')->form([
            '_username' => $email,
            '_password' => self::MOT_DE_PASSE,
            '_csrf_token' => 'jeton-invalide',
        ]);
        $this->client->submit($formulaire);

        // Même comportement observable qu'un mauvais mot de passe : PRG vers
        // /login, jamais une session ouverte directement.
        self::assertResponseRedirects('/login', 302, 'Un jeton CSRF invalide doit échouer comme un mauvais mot de passe (PRG vers /login).');

        // Preuve la plus forte : aucune session n'a été ouverte — une route
        // protégée reste inaccessible juste après.
        $this->client->request('GET', '/magasins');
        self::assertResponseRedirects('/login', 302, 'Un jeton CSRF invalide ne doit jamais ouvrir de session.');

        $lignes = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Utilisateur = ? AND Action = ? ORDER BY IDAudit ASC',
            [$email, 'CONNEXION'],
        );

        self::assertCount(1, $lignes, 'Un jeton CSRF invalide doit tout de même être journalisé comme un échec de connexion.');
        self::assertSame('échec', $lignes[0]['Motif'], 'Dictionnaire A.14 : motif "échec" (accent compris), même cause CSRF.');
    }

    /**
     * RG-SEC : un compte inexistant et un mot de passe faux ne doivent
     * produire AUCUNE différence observable dans le message affiché —
     * comparaison caractère pour caractère entre les deux scénarios.
     */
    public function testUnCompteInexistantEtUnMotDePasseFauxProduisentLeMemeMessage(): void
    {
        $emailExistant = $this->creerUtilisateurJetable('rg-sec-existant');
        $emailInexistant = \sprintf('inexistant.%s@example.test', uniqid('', true));

        $texteMotDePasseFaux = $this->tenterConnexionEtLireMessage($emailExistant, 'CeciEstFaux-123!');
        $texteCompteInexistant = $this->tenterConnexionEtLireMessage($emailInexistant, 'PeuImporte-123!');

        self::assertNotSame('', $texteMotDePasseFaux, 'Précondition : un message doit être affiché.');
        self::assertSame(
            $texteMotDePasseFaux,
            $texteCompteInexistant,
            'RG-SEC : le message doit être rigoureusement identique, que ce soit le compte ou le mot de passe qui soit faux — ne jamais révéler quel champ est en cause.',
        );

        // L'entrée d'audit du compte inexistant reprend l'identifiant tenté
        // (UserBadge), toujours motif "échec" — même traitement que pour un
        // mot de passe faux, à la seule différence de l'identifiant journalisé.
        $lignes = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Utilisateur = ? AND Action = ? ORDER BY IDAudit ASC',
            [$emailInexistant, 'CONNEXION'],
        );
        self::assertCount(1, $lignes, 'La tentative sur un compte inexistant doit tout de même être journalisée.');
        self::assertSame('échec', $lignes[0]['Motif']);
    }

    /**
     * Déconnexion : la route protégée redevient inaccessible, et l'audit
     * porte une entrée DECONNEXION sans motif, après la CONNEXION.
     */
    public function testUneDeconnexionFermeLaSessionEtJournalise(): void
    {
        $email = $this->creerUtilisateurJetable('deconnexion');

        $crawler = $this->client->request('GET', '/login');
        $formulaire = $crawler->selectButton('Se connecter')->form([
            '_username' => $email,
            '_password' => self::MOT_DE_PASSE,
        ]);
        $this->client->submit($formulaire);

        $this->client->request('GET', '/magasins');
        self::assertResponseIsSuccessful('Précondition : la session doit être ouverte avant la déconnexion.');

        $this->client->request('GET', '/logout');
        self::assertResponseRedirects(null, 302, 'La déconnexion doit rediriger.');

        $this->client->request('GET', '/magasins');
        self::assertResponseRedirects('/login', 302, 'Après déconnexion, la route protégée doit de nouveau rediriger vers /login.');

        $lignes = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Utilisateur = ? ORDER BY IDAudit ASC',
            [$email],
        );

        self::assertCount(2, $lignes, 'CONNEXION puis DECONNEXION — rien de plus.');
        self::assertSame('CONNEXION', $lignes[0]['Action']);
        self::assertNull($lignes[0]['Motif']);
        self::assertSame('DECONNEXION', $lignes[1]['Action'], 'A-01 : la déconnexion est journalisée DECONNEXION.');
        self::assertNull($lignes[1]['Motif'], 'Une déconnexion ne porte aucun motif.');
    }

    /**
     * Throttling (Tâche 2, security.yaml `login_throttling.max_attempts: 5`) :
     * après 5 échecs consécutifs sur le MÊME couple email+IP, la 6e tentative
     * est bloquée par le limiteur AVANT même la vérification des identifiants
     * — la preuve la plus forte est qu'elle échoue MÊME AVEC le bon mot de
     * passe, ce qu'aucune assertion sur le seul texte du message ne
     * démontrerait aussi solidement.
     *
     * Email jetable dédié à ce seul test (jamais réutilisé, ni par une
     * tentative réussie ni par un autre test) : le limiteur local est indexé
     * sur username+IP (`DefaultLoginRateLimiter::getLimiters()`,
     * vendor/symfony/security-http/RateLimiter/DefaultLoginRateLimiter.php),
     * partager l'email avec un autre scénario polluerait son compteur.
     */
    public function testLeSixiemeEchecConsecutifEstBloqueParLeThrottling(): void
    {
        $email = $this->creerUtilisateurJetable('throttling-6e');

        for ($tentative = 1; $tentative <= 5; ++$tentative) {
            $crawler = $this->client->request('GET', '/login');
            $formulaire = $crawler->selectButton('Se connecter')->form([
                '_username' => $email,
                '_password' => 'MotDePasseFaux-'.$tentative,
            ]);
            $this->client->submit($formulaire);

            self::assertResponseRedirects('/login', 302, \sprintf('La tentative #%d doit échouer normalement (PRG vers /login).', $tentative));
        }

        // 6e tentative : avec le BON mot de passe cette fois. Si le
        // throttling fonctionne, elle échoue quand même — la preuve ne
        // dépend d'aucun mot de passe volontairement faux.
        $crawler = $this->client->request('GET', '/login');
        $formulaire = $crawler->selectButton('Se connecter')->form([
            '_username' => $email,
            '_password' => self::MOT_DE_PASSE,
        ]);
        $this->client->submit($formulaire);

        self::assertResponseRedirects('/login', 302, 'La 6e tentative doit rester bloquée (PRG vers /login), bloquée par le throttling.');

        // Preuve indépendante du message affiché : la session ne doit pas
        // être ouverte malgré le bon mot de passe.
        $this->client->request('GET', '/magasins');
        self::assertResponseRedirects('/login', 302, 'Le throttling doit empêcher toute session, même avec les bons identifiants au 6e essai.');

        $lignes = $this->connection->fetchAllAssociative(
            'SELECT Action, Motif FROM AuditLog WHERE Utilisateur = ? AND Action = ? ORDER BY IDAudit ASC',
            [$email, 'CONNEXION'],
        );

        self::assertCount(6, $lignes, 'Les 6 tentatives (5 échecs de mot de passe + 1 blocage throttling) doivent toutes être journalisées.');
        foreach ($lignes as $rang => $ligne) {
            self::assertSame('échec', $ligne['Motif'], \sprintf('La tentative #%d doit être journalisée en échec.', $rang + 1));
        }
    }

    /**
     * Accès à une route protégée sans session préalable : redirection
     * standard `access_control` (302 vers /login), pas un 401/403.
     */
    public function testUnAccesSansAuthentificationRedirigeVersLeLogin(): void
    {
        $this->client->request('GET', '/magasins');

        self::assertResponseRedirects('/login', 302, '« aucun accès sans authentification » : une route protégée redirige vers /login.');
    }

    /**
     * Soumet le formulaire de connexion réel et renvoie le texte du message
     * d'erreur affiché (élément `.skh-auth__error`), pour comparaison entre
     * scénarios d'échec (RG-SEC).
     */
    private function tenterConnexionEtLireMessage(string $email, string $motDePasse): string
    {
        $crawler = $this->client->request('GET', '/login');
        $formulaire = $crawler->selectButton('Se connecter')->form([
            '_username' => $email,
            '_password' => $motDePasse,
        ]);
        $this->client->submit($formulaire);

        self::assertResponseRedirects('/login', 302);
        $crawler = $this->client->followRedirect();

        self::assertResponseIsSuccessful();

        return trim($crawler->filter('.skh-auth__error')->text());
    }

    /**
     * Construit un User réel et le persiste (patron
     * `ChangerMotDePasseUseCaseTest::creerUtilisateurJetable()`) : email
     * unique par test ET par appel (préfixe distinct par scénario, en plus de
     * `uniqid()`) — nécessaire pour que le limiteur de throttling (indexé sur
     * l'identifiant) ne mélange jamais les compteurs de deux tests.
     */
    private function creerUtilisateurJetable(string $prefixe): string
    {
        $email = \sprintf('test.uc-m1-t8.%s.%s@example.test', $prefixe, uniqid('', true));

        $utilisateur = new User();
        $utilisateur->setEmail($email);
        $utilisateur->setRoles(['ROLE_MAGASINIER']);
        $utilisateur->setPassword($this->passwordHasher->hashPassword($utilisateur, self::MOT_DE_PASSE));
        $utilisateur->setFirstConnexion(false);

        $this->entityManager->persist($utilisateur);
        $this->entityManager->flush();

        self::assertNotNull($utilisateur->getId(), 'Précondition : l\'utilisateur jetable doit avoir été réellement persisté.');

        return $email;
    }
}
