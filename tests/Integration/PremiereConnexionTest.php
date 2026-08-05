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
 * Tâche 9 (M1) — UC-M1-03 côté HTTP : redirection forcée à la première
 * connexion (`PremiereConnexionSubscriber`) et changement de mot de passe
 * (`ChangerMotDePasseController`), exercés par de VRAIES requêtes HTTP via
 * `WebTestCase` — formulaire `/changer-mot-de-passe` réellement crawlé et
 * soumis (CSRF `submit` inclus, distinct du jeton `authenticate` du
 * formulaire de connexion).
 *
 * Ce fichier NE duplique PAS `ChangerMotDePasseUseCaseTest` (Tâche 3), qui
 * teste déjà `ChangerMotDePasseUseCase` directement (sans HTTP) : ancien mot
 * de passe erroné, nouveau === ancien, succès avec vérification en base. Ici,
 * c'est la couche HTTP complète (formulaire → contrôleur → use case →
 * affichage) qui est prouvée — y compris ce que le use case seul ne peut pas
 * démontrer : la redirection forcée de `PremiereConnexionSubscriber` (qui
 * réagit à `Security::getUser()` sur une VRAIE session authentifiée) et le
 * message affiché tel qu'un utilisateur le voit réellement.
 *
 * ISOLATION — patron identique à `SecurityFirewallTest` (Tâche 8) :
 * `$client->disableReboot()` neutralise le rebootage du kernel entre
 * requêtes (`KernelBrowser::doRequest()`), pour qu'une seule connexion DBAL
 * porte toute la séquence — la transaction ouverte en setUp() reste donc
 * active (et visible) sur toute la séquence de requêtes, y compris les
 * écritures faites par le vrai firewall, `PremiereConnexionSubscriber` et
 * `ChangerMotDePasseUseCase`. Le rollback en tearDown() est le seul nettoyage
 * possible pour `AuditLog`, immuable (CLAUDE.md règle 6 : pas de DELETE).
 *
 * Email jetable unique par test (`uniqid()`, préfixe distinct par scénario) :
 * même isolation que la Tâche 8, nécessaire ici aussi pour que le limiteur de
 * throttling de connexion ne mélange jamais deux scénarios qui se
 * reconnectent plusieurs fois (cas du test de succès, qui se déconnecte puis
 * se reconnecte).
 */
final class PremiereConnexionTest extends WebTestCase
{
    private const MOT_DE_PASSE_PROVISOIRE = 'Provisoire-2026-Xk!';

    private const NOUVEAU_MOT_DE_PASSE = 'Nouveau-MdP-2026!';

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
     * RG-SEC-03 : un utilisateur authentifié avec `first_connexion = true`
     * est redirigé vers `/changer-mot-de-passe`, quelle que soit la route
     * demandée — `/magasins` sert ici de route « quelconque », comme la
     * Tâche 8 l'a déjà utilisée pour prouver `access_control`.
     */
    public function testUnePremiereConnexionRedirigeToutAccesVersLeChangementDeMotDePasse(): void
    {
        $email = $this->creerUtilisateurJetable('redirection', firstConnexion: true);
        $this->seConnecter($email, self::MOT_DE_PASSE_PROVISOIRE);

        $this->client->request('GET', '/magasins');

        self::assertResponseRedirects(
            '/changer-mot-de-passe',
            302,
            'RG-SEC-03 : toute route hors changement de mot de passe/logout/login doit rediriger tant que first_connexion est vrai.',
        );
    }

    /**
     * Contre-preuve : hors première connexion (`first_connexion = false`),
     * la même route reste directement accessible — la redirection n'est pas
     * une redirection systématique, elle est conditionnée par le flag.
     */
    public function testUneConnexionHorsPremiereConnexionNeRedirigePas(): void
    {
        $email = $this->creerUtilisateurJetable('pas-premiere', firstConnexion: false);
        $this->seConnecter($email, self::MOT_DE_PASSE_PROVISOIRE);

        $this->client->request('GET', '/magasins');

        self::assertResponseIsSuccessful('Sans première connexion, une route protégée doit rester directement accessible.');
    }

    /**
     * Un nouveau mot de passe trop court ou trop faible (contrainte
     * `MotDePasseValide` : longueur ≥ 10 + force minimale MEDIUM) est refusé
     * par le validateur AVANT même d'atteindre le use case — message affiché,
     * aucun changement en base.
     */
    public function testUnNouveauMotDePasseTropCourtOuTropFaibleEstRefuseAvecUnMessageClair(): void
    {
        $email = $this->creerUtilisateurJetable('trop-faible', firstConnexion: true);
        $this->seConnecter($email, self::MOT_DE_PASSE_PROVISOIRE);

        $crawler = $this->client->request('GET', '/changer-mot-de-passe');
        $formulaire = $crawler->selectButton('Changer le mot de passe')->form([
            'ancien_mot_de_passe' => self::MOT_DE_PASSE_PROVISOIRE,
            'nouveau_mot_de_passe' => 'aaaaaaaaaa',
            'confirmation_nouveau_mot_de_passe' => 'aaaaaaaaaa',
        ]);
        $crawler = $this->client->submit($formulaire);

        self::assertResponseIsSuccessful('Un mot de passe trop faible ne doit pas rediriger : le formulaire est ré-affiché avec l\'erreur.');
        self::assertSelectorExists('.alert-danger', 'Un message d\'erreur doit être affiché.');
        self::assertNotSame('', trim($crawler->filter('.alert-danger')->text()), 'Le message d\'erreur ne doit pas être vide.');

        $ligneUtilisateur = $this->connection->fetchAssociative(
            'SELECT password, first_connexion FROM user WHERE email = ?',
            [$email],
        );
        self::assertSame(1, (int) $ligneUtilisateur['first_connexion'], 'first_connexion ne doit pas avoir été levé par un refus.');
        self::assertTrue(
            $this->passwordHasher->isPasswordValid($this->rehydraterUtilisateur($ligneUtilisateur), self::MOT_DE_PASSE_PROVISOIRE),
            'Le mot de passe ne doit pas avoir changé.',
        );
    }

    /**
     * Nouveau mot de passe identique à l'ancien : refusé par le use case
     * (pas par le validateur — les deux valeurs sont individuellement
     * valides), message métier exact affiché.
     */
    public function testUnNouveauMotDePasseIdentiqueALAncienEstRefuse(): void
    {
        $email = $this->creerUtilisateurJetable('identique', firstConnexion: true);
        $this->seConnecter($email, self::MOT_DE_PASSE_PROVISOIRE);

        $crawler = $this->client->request('GET', '/changer-mot-de-passe');
        $formulaire = $crawler->selectButton('Changer le mot de passe')->form([
            'ancien_mot_de_passe' => self::MOT_DE_PASSE_PROVISOIRE,
            'nouveau_mot_de_passe' => self::MOT_DE_PASSE_PROVISOIRE,
            'confirmation_nouveau_mot_de_passe' => self::MOT_DE_PASSE_PROVISOIRE,
        ]);
        $crawler = $this->client->submit($formulaire);

        self::assertResponseIsSuccessful();
        self::assertSame(
            'Le nouveau mot de passe doit être différent de l\'ancien.',
            trim($crawler->filter('.alert-danger')->text()),
            'MotDePasseInvalideException::identiqueAAncien() — message métier exact.',
        );

        $ligneUtilisateur = $this->connection->fetchAssociative(
            'SELECT first_connexion FROM user WHERE email = ?',
            [$email],
        );
        self::assertSame(1, (int) $ligneUtilisateur['first_connexion'], 'first_connexion ne doit pas avoir été levé par un refus.');
    }

    /**
     * Ancien mot de passe erroné : refusé par le use case (vérification du
     * hash courant), message métier exact affiché, aucun changement en base.
     */
    public function testUnAncienMotDePasseErroneEstRefuse(): void
    {
        $email = $this->creerUtilisateurJetable('ancien-errone', firstConnexion: true);
        $this->seConnecter($email, self::MOT_DE_PASSE_PROVISOIRE);

        $crawler = $this->client->request('GET', '/changer-mot-de-passe');
        $formulaire = $crawler->selectButton('Changer le mot de passe')->form([
            'ancien_mot_de_passe' => 'CeciEstFaux-123!',
            'nouveau_mot_de_passe' => self::NOUVEAU_MOT_DE_PASSE,
            'confirmation_nouveau_mot_de_passe' => self::NOUVEAU_MOT_DE_PASSE,
        ]);
        $crawler = $this->client->submit($formulaire);

        self::assertResponseIsSuccessful();
        self::assertSame(
            'L\'ancien mot de passe est incorrect.',
            trim($crawler->filter('.alert-danger')->text()),
            'MotDePasseInvalideException::ancienIncorrect() — message métier exact.',
        );

        $ligneUtilisateur = $this->connection->fetchAssociative(
            'SELECT password, first_connexion FROM user WHERE email = ?',
            [$email],
        );
        self::assertSame(1, (int) $ligneUtilisateur['first_connexion'], 'first_connexion ne doit pas avoir été levé par un refus.');
        self::assertTrue(
            $this->passwordHasher->isPasswordValid($this->rehydraterUtilisateur($ligneUtilisateur), self::MOT_DE_PASSE_PROVISOIRE),
            'Le mot de passe ne doit pas avoir changé.',
        );
    }

    /**
     * Revue finale M1 — Finding Important : la protection CSRF n'était
     * jamais testée en situation d'échec. Contrairement au formulaire de
     * connexion (jeton `authenticate`, vérifié par le firewall lui-même),
     * ce formulaire porte le jeton `submit`, vérifié À LA MAIN par
     * `ChangerMotDePasseController::__invoke()` :
     * `if (!$this->isCsrfTokenValid('submit', ...)) { throw
     * $this->createAccessDeniedException(...); }` — un jeton forgé (le vrai
     * formulaire est crawlé, seule sa valeur est écrasée) doit donc lever
     * une `AccessDeniedException`. L'utilisateur étant déjà pleinement
     * authentifié à ce stade (aucun `AccessDeniedHandler` custom dans
     * security.yaml), le comportement par défaut de Symfony est une réponse
     * 403 — jamais le rendu de succès, et surtout jamais l'exécution du use
     * case : c'est cette dernière garantie (mot de passe INCHANGÉ, relu
     * directement en base, pas seulement l'absence de redirection de
     * succès) qui prouve que le contrôle a bien eu lieu AVANT
     * `ChangerMotDePasseUseCase::execute()`.
     *
     * Retirer `authenticate` de `stateless_token_ids` ne suffirait pas à
     * casser ce formulaire (jeton `submit`, vérifié applicativement, pas par
     * le firewall) — mais un `isCsrfTokenValid()` qui deviendrait
     * accidentellement permissif, ou une suppression pure et simple de ce
     * contrôle dans le contrôleur, laisserait les 160 tests existants au
     * vert : aucun d'eux ne soumet un jeton invalide.
     */
    public function testUnJetonCsrfInvalideSurLeChangementDeMotDePasseEstRefuse(): void
    {
        $email = $this->creerUtilisateurJetable('csrf-nego', firstConnexion: true);
        $this->seConnecter($email, self::MOT_DE_PASSE_PROVISOIRE);

        $crawler = $this->client->request('GET', '/changer-mot-de-passe');
        $formulaire = $crawler->selectButton('Changer le mot de passe')->form([
            'ancien_mot_de_passe' => self::MOT_DE_PASSE_PROVISOIRE,
            'nouveau_mot_de_passe' => self::NOUVEAU_MOT_DE_PASSE,
            'confirmation_nouveau_mot_de_passe' => self::NOUVEAU_MOT_DE_PASSE,
            '_csrf_token' => 'jeton-invalide',
        ]);
        $this->client->submit($formulaire);

        self::assertResponseStatusCodeSame(403, 'Un jeton CSRF invalide sur ce formulaire doit être refusé par le contrôleur (AccessDeniedException) avant tout appel au use case.');

        // Preuve la plus forte : le mot de passe n'a PAS changé en base — on
        // ne se fie pas seulement à l'absence de redirection de succès.
        $ligneUtilisateur = $this->connection->fetchAssociative(
            'SELECT password, first_connexion FROM user WHERE email = ?',
            [$email],
        );
        self::assertSame(1, (int) $ligneUtilisateur['first_connexion'], 'first_connexion ne doit pas avoir été levé par un jeton CSRF invalide.');
        self::assertTrue(
            $this->passwordHasher->isPasswordValid($this->rehydraterUtilisateur($ligneUtilisateur), self::MOT_DE_PASSE_PROVISOIRE),
            'Le mot de passe ne doit pas avoir changé quand le jeton CSRF est invalide.',
        );
        self::assertFalse(
            $this->passwordHasher->isPasswordValid($this->rehydraterUtilisateur($ligneUtilisateur), self::NOUVEAU_MOT_DE_PASSE),
            'Le nouveau mot de passe ne doit surtout pas avoir été appliqué.',
        );
    }

    /**
     * Cas nominal complet : succès → `first_connexion` levé EN BASE, une
     * seule entrée d'audit MODIFICATION sans AUCUNE valeur de mot de passe
     * (assertion explicite sur `AnciennesValeurs`/`NouvellesValeurs`, pas
     * seulement sur l'absence d'exception — `ChangerMotDePasseUseCase` ne
     * passe d'ailleurs aucune valeur du tout à `AuditTrail::construire()`,
     * les deux colonnes doivent donc être NULL), puis la connexion SUIVANTE
     * (nouveau mot de passe) n'est plus jamais redirigée vers le
     * changement de mot de passe.
     */
    public function testUnChangementReussiLeveFirstConnexionEtLaConnexionSuivanteNeRedirigePlus(): void
    {
        $email = $this->creerUtilisateurJetable('succes', firstConnexion: true);
        $this->seConnecter($email, self::MOT_DE_PASSE_PROVISOIRE);

        $crawler = $this->client->request('GET', '/changer-mot-de-passe');
        $formulaire = $crawler->selectButton('Changer le mot de passe')->form([
            'ancien_mot_de_passe' => self::MOT_DE_PASSE_PROVISOIRE,
            'nouveau_mot_de_passe' => self::NOUVEAU_MOT_DE_PASSE,
            'confirmation_nouveau_mot_de_passe' => self::NOUVEAU_MOT_DE_PASSE,
        ]);
        $this->client->submit($formulaire);

        self::assertResponseRedirects(null, 302, 'Un changement réussi doit rediriger hors du formulaire.');
        self::assertNotSame(
            '/changer-mot-de-passe',
            $this->client->getResponse()->headers->get('Location'),
            'La redirection de succès ne doit pas renvoyer vers le formulaire de changement.',
        );

        $ligneUtilisateur = $this->connection->fetchAssociative(
            'SELECT password, first_connexion FROM user WHERE email = ?',
            [$email],
        );
        self::assertSame(0, (int) $ligneUtilisateur['first_connexion'], 'RG-SEC-03 : first_connexion doit être levé EN BASE après le changement.');
        self::assertTrue(
            $this->passwordHasher->isPasswordValid($this->rehydraterUtilisateur($ligneUtilisateur), self::NOUVEAU_MOT_DE_PASSE),
            'Le nouveau mot de passe relu en base doit être vérifiable par le hasher.',
        );

        $lignesAudit = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Utilisateur = ? AND Action = ? ORDER BY IDAudit ASC',
            [$email, 'MODIFICATION'],
        );
        self::assertCount(1, $lignesAudit, 'Exactement une entrée MODIFICATION doit être produite.');
        self::assertSame('SYMFONY', $lignesAudit[0]['Application'], 'CLAUDE.md règle 7 : signé SYMFONY.');
        self::assertSame('User', $lignesAudit[0]['Entite']);

        // RG-AUD-07 — assertion explicite sur le contenu JSON, pas seulement
        // sur l'absence d'exception au décodage : ChangerMotDePasseUseCase ne
        // transmet aucune valeur à AuditTrail::construire(), les deux
        // colonnes doivent donc être NULL — la preuve la plus forte qu'aucune
        // valeur de mot de passe, ancienne ou nouvelle, n'y figure.
        self::assertNull($lignesAudit[0]['AnciennesValeurs'], 'Aucune valeur, donc aucun mot de passe, ne doit être journalisée en AnciennesValeurs.');
        self::assertNull($lignesAudit[0]['NouvellesValeurs'], 'Aucune valeur, donc aucun mot de passe, ne doit être journalisée en NouvellesValeurs.');

        // Contenu intégral de la ligne d'audit : aucun des deux mots de passe
        // ne doit apparaître nulle part, y compris dans une colonne inattendue.
        $contenuIntegral = '';
        foreach ($lignesAudit[0] as $valeur) {
            $contenuIntegral .= '|'.(string) $valeur;
        }
        self::assertStringNotContainsString(self::MOT_DE_PASSE_PROVISOIRE, $contenuIntegral);
        self::assertStringNotContainsString(self::NOUVEAU_MOT_DE_PASSE, $contenuIntegral);

        // Preuve HTTP finale : déconnexion puis reconnexion avec le NOUVEAU
        // mot de passe — la route protégée doit être immédiatement accessible,
        // sans plus jamais être redirigée vers le changement de mot de passe.
        $this->client->request('GET', '/logout');
        $crawler = $this->client->request('GET', '/login');
        $formulaire = $crawler->selectButton('Se connecter')->form([
            '_username' => $email,
            '_password' => self::NOUVEAU_MOT_DE_PASSE,
        ]);
        $this->client->submit($formulaire);

        self::assertResponseRedirects(null, 302, 'La reconnexion avec le nouveau mot de passe doit réussir.');
        self::assertNotSame('/login', $this->client->getResponse()->headers->get('Location'));

        $this->client->request('GET', '/magasins');
        self::assertResponseIsSuccessful('Après changement réussi, la connexion suivante ne doit plus jamais rediriger vers le changement de mot de passe.');
    }

    /**
     * Soumet le formulaire de connexion réel (patron `SecurityFirewallTest`).
     */
    private function seConnecter(string $email, string $motDePasse): void
    {
        $crawler = $this->client->request('GET', '/login');
        $formulaire = $crawler->selectButton('Se connecter')->form([
            '_username' => $email,
            '_password' => $motDePasse,
        ]);
        $this->client->submit($formulaire);
    }

    /**
     * Reconstruit un `User` minimal (email + hash) à seule fin de faire
     * vérifier un hash par `UserPasswordHasherInterface::isPasswordValid()`,
     * qui exige une instance de `PasswordAuthenticatedUserInterface` — la
     * ligne SQL brute lue depuis `user` n'en est pas une.
     */
    private function rehydraterUtilisateur(array $ligneUtilisateur): User
    {
        $utilisateur = new User();
        $utilisateur->setPassword($ligneUtilisateur['password']);

        return $utilisateur;
    }

    /**
     * Construit un User réel et le persiste (patron
     * `SecurityFirewallTest::creerUtilisateurJetable()`) : email unique par
     * test ET par appel (préfixe distinct par scénario, en plus de
     * `uniqid()`).
     */
    private function creerUtilisateurJetable(string $prefixe, bool $firstConnexion): string
    {
        $email = \sprintf('test.uc-m1-t9.%s.%s@example.test', $prefixe, uniqid('', true));

        $utilisateur = new User();
        $utilisateur->setEmail($email);
        $utilisateur->setRoles(['ROLE_MAGASINIER']);
        $utilisateur->setPassword($this->passwordHasher->hashPassword($utilisateur, self::MOT_DE_PASSE_PROVISOIRE));
        $utilisateur->setFirstConnexion($firstConnexion);

        $this->entityManager->persist($utilisateur);
        $this->entityManager->flush();

        self::assertNotNull($utilisateur->getId(), 'Précondition : l\'utilisateur jetable doit avoir été réellement persisté.');

        return $email;
    }
}
