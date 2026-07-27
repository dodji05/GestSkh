<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Authenticator\AuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Component\Security\Http\Event\LogoutEvent;

/**
 * A-01 (docs/Lot3/12_Plan_de_Tests.md) — l'étage 1 de l'audit sur les
 * événements de sécurité : connexion réussie, connexion refusée, déconnexion
 * (Dictionnaire A.14).
 *
 * Les trois événements sont de VRAIS objets `security-http`, construits avec
 * un passeport, un jeton et un utilisateur réels — aucun double d'événement.
 * Ils sont DISPATCHÉS par le dispatcher du conteneur, et non passés en main
 * propre au sujet : le test prouve donc aussi le câblage (autoconfiguration
 * `EventSubscriberInterface`, sans tag manuel), et pas seulement le corps des
 * trois poignées. Une régression qui casserait l'enregistrement du sujet — un
 * `exclude:` malencontreux dans services.yaml, par exemple — serait vue ici.
 *
 * RG-AUD-07 : ce test aborde l'absence de mot de passe par l'autre bout que
 * AuditImmutabilityTest. Là-bas on prouve que le filtre de AuditTrail retire
 * les clés sensibles ; ici on prouve que le chemin « sécurité » ne lui soumet
 * jamais de mot de passe — alors même que le passeport en transporte un en
 * clair. Le mot de passe utilisé est unique à chaque exécution et recherché
 * dans TOUTES les colonnes des trois lignes produites.
 *
 * Isolation : transaction DBAL annulée en fin de test. Les lignes AuditLog
 * sont immuables et non supprimables (CLAUDE.md règle 6) — c'est le seul
 * nettoyage possible. L'identifiant utilisateur est en outre unique par
 * exécution : les assertions ne peuvent jamais viser la ligne d'une autre
 * exécution.
 */
final class SecurityAuditSubscriberTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private EventDispatcherInterface $eventDispatcher;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->eventDispatcher = self::getContainer()->get('event_dispatcher');
    }

    public function testLesTroisEvenementsDeSecuriteProduisentTroisEntreesDAuditDistinctes(): void
    {
        $identifiant = 'magasinier.'.uniqid('a01-', true);
        $motDePasse = 'MotDePasseEnClair-'.uniqid('secret-', true);

        $utilisateur = new InMemoryUser($identifiant, $motDePasse, ['ROLE_USER']);
        $passeport = new Passport(
            new UserBadge($identifiant, static fn (): UserInterface => $utilisateur),
            new PasswordCredentials($motDePasse),
        );
        $jeton = new UsernamePasswordToken($utilisateur, 'main', $utilisateur->getRoles());
        $requete = new Request();

        // L'authentificateur n'est utilisé par aucune des trois poignées ; il
        // n'est là que parce que les constructeurs d'événements l'exigent.
        // Un stub, donc, et pas un mock : aucune interaction n'est attendue.
        $authentificateur = self::createStub(AuthenticatorInterface::class);

        $this->connection->beginTransaction();

        try {
            $this->eventDispatcher->dispatch(
                new LoginSuccessEvent($authentificateur, $passeport, $jeton, $requete, null, 'main'),
            );
            $this->eventDispatcher->dispatch(
                new LoginFailureEvent(
                    new BadCredentialsException('Identifiants invalides.'),
                    $authentificateur,
                    $requete,
                    null,
                    'main',
                    $passeport,
                ),
            );
            $this->eventDispatcher->dispatch(new LogoutEvent($requete, $jeton));

            $lignes = $this->connection->fetchAllAssociative(
                'SELECT * FROM AuditLog WHERE Utilisateur = ? ORDER BY IDAudit ASC',
                [$identifiant],
            );

            self::assertCount(
                3,
                $lignes,
                'A-01 : les trois événements de sécurité doivent produire trois entrées d\'audit distinctes — ni moins (poignée muette), ni plus (doublon).',
            );

            [$connexion, $echec, $deconnexion] = $lignes;

            // 1. Connexion réussie — CONNEXION, sans motif.
            self::assertSame('CONNEXION', $connexion['Action'], 'A-01 : une connexion réussie est journalisée CONNEXION.');
            self::assertNull($connexion['Motif'], 'A-01 : une connexion réussie n\'a pas de motif — c\'est ce qui la distingue d\'un échec.');
            self::assertSame($identifiant, $connexion['Utilisateur'], 'A-01 : l\'utilisateur vient du passeport.');

            // 2. Connexion refusée — CONNEXION + Motif « échec » (Dictionnaire A.14).
            self::assertSame('CONNEXION', $echec['Action'], 'A-01 : un échec de connexion reste journalisé CONNEXION, distingué par son motif.');
            self::assertSame('échec', $echec['Motif'], 'A-01 : le motif d\'un échec vaut exactement « échec » (accent compris).');
            self::assertSame($identifiant, $echec['Utilisateur'], 'A-01 : l\'identifiant tenté est repris du UserBadge du passeport.');

            // 3. Déconnexion — DECONNEXION.
            self::assertSame('DECONNEXION', $deconnexion['Action'], 'A-01 : une déconnexion est journalisée DECONNEXION.');
            self::assertNull($deconnexion['Motif'], 'A-01 : une déconnexion n\'a pas de motif.');
            self::assertSame($identifiant, $deconnexion['Utilisateur'], 'A-01 : l\'utilisateur vient du jeton.');

            foreach ($lignes as $rang => $ligne) {
                self::assertSame('SYMFONY', $ligne['Application'], \sprintf('CLAUDE.md règle 7 : l\'entrée #%d doit être signée SYMFONY.', $rang + 1));

                // Un événement de sécurité ne décrit aucun changement d'état
                // métier : les deux colonnes de valeurs doivent rester vides.
                // C'est aussi la garantie qu'aucun contenu de passeport n'y a
                // été déversé au passage.
                self::assertNull($ligne['AnciennesValeurs'], \sprintf('L\'entrée #%d ne doit porter aucune ancienne valeur.', $rang + 1));
                self::assertNull($ligne['NouvellesValeurs'], \sprintf('L\'entrée #%d ne doit porter aucune nouvelle valeur.', $rang + 1));
            }

            // RG-AUD-07 — le mot de passe en clair transporté par le passeport
            // ne doit apparaître dans AUCUNE colonne d'AUCUNE des trois lignes.
            // On balaie les colonnes telles que la base les rend, sans passer
            // par l'entité : une fuite dans une colonne non exposée par un
            // getter serait tout de même détectée.
            $contenuIntegral = '';
            foreach ($lignes as $ligne) {
                foreach ($ligne as $valeur) {
                    $contenuIntegral .= '|'.(string) $valeur;
                }
            }

            self::assertStringNotContainsString(
                $motDePasse,
                $contenuIntegral,
                'RG-AUD-07 : aucun mot de passe ne doit apparaître dans la piste d\'audit, même quand le passeport en transporte un en clair.',
            );
        } finally {
            $this->connection->rollBack();
        }
    }

    /**
     * SessionId — docs/Lot3/11_Matrice_Tracabilite.md en fait la réponse à
     * « depuis quelle machine ? » pour ces trois événements, l'adresse IP étant
     * délibérément non journalisée (docs/Lot3/10_Securite.md §7).
     *
     * Le test dispatche les trois VRAIS événements sur une requête portant une
     * session démarrée, et exige que les trois lignes produites portent
     * exactement l'identifiant de cette session — pas seulement « une valeur
     * non nulle ». Une poignée qui oublierait de renseigner sessionId, ou qui
     * le prendrait ailleurs que dans la requête, échouerait ici.
     */
    public function testLesTroisEvenementsRenseignentLIdentifiantDeSession(): void
    {
        $identifiant = 'magasinier.'.uniqid('sid-', true);

        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $identifiantDeSession = $session->getId();

        self::assertNotSame('', $identifiantDeSession, 'Pré-requis du test : la session doit porter un identifiant une fois démarrée.');

        $requete = new Request();
        $requete->setSession($session);

        $utilisateur = new InMemoryUser($identifiant, 'peu-importe', ['ROLE_USER']);
        $passeport = new Passport(
            new UserBadge($identifiant, static fn (): UserInterface => $utilisateur),
            new PasswordCredentials('peu-importe'),
        );
        $jeton = new UsernamePasswordToken($utilisateur, 'main', $utilisateur->getRoles());
        $authentificateur = self::createStub(AuthenticatorInterface::class);

        $this->connection->beginTransaction();

        try {
            $this->eventDispatcher->dispatch(
                new LoginSuccessEvent($authentificateur, $passeport, $jeton, $requete, null, 'main'),
            );
            $this->eventDispatcher->dispatch(
                new LoginFailureEvent(
                    new BadCredentialsException('Identifiants invalides.'),
                    $authentificateur,
                    $requete,
                    null,
                    'main',
                    $passeport,
                ),
            );
            $this->eventDispatcher->dispatch(new LogoutEvent($requete, $jeton));

            $lignes = $this->connection->fetchAllAssociative(
                'SELECT Action, Motif, SessionId FROM AuditLog WHERE Utilisateur = ? ORDER BY IDAudit ASC',
                [$identifiant],
            );

            self::assertCount(3, $lignes, 'Les trois événements doivent toujours produire trois entrées.');

            foreach ($lignes as $rang => $ligne) {
                self::assertSame(
                    $identifiantDeSession,
                    $ligne['SessionId'],
                    \sprintf(
                        'L\'entrée #%d (%s) doit porter l\'identifiant de la session de la requête — c\'est la seule trace de provenance conservée.',
                        $rang + 1,
                        $ligne['Action'],
                    ),
                );
            }
        } finally {
            $this->connection->rollBack();
        }
    }

    /**
     * Le pendant du test précédent : sans session attachée (pare-feu
     * `stateless: true`, ou appel hors contexte HTTP), les trois poignées
     * doivent journaliser un SessionId nul — et surtout ne pas lever
     * d'exception. `Request::getSession()` jetterait une
     * SessionNotFoundException si la garde `hasSession()` disparaissait : cette
     * régression-là serait vue ici, et pas par le test précédent.
     */
    public function testAucuneSessionNEmpecheLaJournalisation(): void
    {
        $identifiant = 'magasinier.'.uniqid('nosid-', true);

        $utilisateur = new InMemoryUser($identifiant, 'peu-importe', ['ROLE_USER']);
        $passeport = new Passport(
            new UserBadge($identifiant, static fn (): UserInterface => $utilisateur),
            new PasswordCredentials('peu-importe'),
        );
        $jeton = new UsernamePasswordToken($utilisateur, 'main', $utilisateur->getRoles());
        $authentificateur = self::createStub(AuthenticatorInterface::class);

        // Requête nue : aucune session attachée.
        $requete = new Request();
        self::assertFalse($requete->hasSession(), 'Pré-requis du test : la requête ne doit porter aucune session.');

        $this->connection->beginTransaction();

        try {
            $this->eventDispatcher->dispatch(
                new LoginSuccessEvent($authentificateur, $passeport, $jeton, $requete, null, 'main'),
            );
            $this->eventDispatcher->dispatch(
                new LoginFailureEvent(
                    new BadCredentialsException('Identifiants invalides.'),
                    $authentificateur,
                    $requete,
                    null,
                    'main',
                    $passeport,
                ),
            );
            $this->eventDispatcher->dispatch(new LogoutEvent($requete, $jeton));

            $lignes = $this->connection->fetchAllAssociative(
                'SELECT Action, SessionId FROM AuditLog WHERE Utilisateur = ? ORDER BY IDAudit ASC',
                [$identifiant],
            );

            self::assertCount(3, $lignes, 'L\'absence de session ne doit pas empêcher la journalisation — les trois entrées restent attendues.');

            foreach ($lignes as $rang => $ligne) {
                self::assertNull(
                    $ligne['SessionId'],
                    \sprintf('L\'entrée #%d (%s) doit porter un SessionId nul en l\'absence de session.', $rang + 1, $ligne['Action']),
                );
            }
        } finally {
            $this->connection->rollBack();
        }
    }
}
