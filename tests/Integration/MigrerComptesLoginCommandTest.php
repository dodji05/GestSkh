<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Domain\Entity\Login;
use App\Domain\Entity\Magasin;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * UC-M1-02 (Tâche 11, M1) — migration Login→user (`app:auth:migrer-comptes-login`)
 * éprouvée bout en bout : vraie base MySQL, vrai flux interactif
 * (`CommandTester::setInputs()`), vraie commande sortie du conteneur (donc
 * avec ses vraies dépendances injectées — hasher, validateur, AuditTrail).
 *
 * ISOLATION — délibérément DIFFÉRENTE du patron « transaction ouverte en
 * setUp() / rollback en tearDown() » utilisé ailleurs (GestionnaireStockTest,
 * ChangerMotDePasseUseCaseTest, SecurityFirewallTest). Deux raisons, l'une
 * technique et bloquante, l'autre de privilège MySQL :
 *
 *   1. La commande gère SES PROPRES transactions, une par compte
 *      (`EntityManager::wrapInTransaction()`, cf. docblock de classe de
 *      MigrerComptesLoginCommand) et appelle `ManagerRegistry::resetManager()`
 *      après le chemin idempotent (email déjà pris) et après toute exception
 *      inattendue. Envelopper le test dans une transaction externe ouverte sur
 *      la même Connection DBAL exposerait ce test au comportement de
 *      NESTING de Doctrine DBAL sans savepoints (désactivés par défaut) :
 *      le rollback interne de `wrapInTransaction()` sur le chemin idempotent
 *      marquerait la transaction externe "rollback only", et TOUT compte
 *      suivant dans le même test échouerait à son tour — exactement le
 *      scénario de ré-exécution/idempotence que ce fichier doit vérifier.
 *      Un test qui casse la fonctionnalité qu'il vérifie n'est pas une
 *      isolation, c'est un faux négatif en puissance.
 *   2. Même si (1) n'existait pas, `AuditLog` est en écriture réelle
 *      INSERT-only pour la connexion applicative `skh_app` — un DELETE brut
 *      y est refusé par MySQL au niveau des GRANTs (1142 « command denied »,
 *      vérifié empiriquement CONTRE LA VRAIE BASE DE TEST (`skh_db_test`,
 *      `doctrine.dbal.dbname_suffix` de `when@test` dans
 *      config/packages/doctrine.yaml — PAS `skh_db`, base de dev, une base
 *      distincte) : `DELETE FROM AuditLog ...` y échoue bien avec 1142, alors
 *      que `DELETE FROM Login ...` et `DELETE FROM user ...` y réussissent).
 *      Un rollback n'a normalement pas besoin du privilège DELETE (il annule
 *      au niveau moteur, pas via une requête DML) — mais (1) rend de toute
 *      façon un rollback fiable inatteignable ici.
 *
 * Stratégie retenue : NETTOYAGE EXPLICITE en tearDown(), par DELETE ciblé sur
 * les identifiants uniques (email généré, IDLogin) que chaque test enregistre
 * au fil de l'eau — patron déjà écrit dans le brief de cette tâche. `Login`
 * et `user` acceptent le DELETE (vérifié empiriquement ci-dessus) : ils sont
 * donc nettoyés. `AuditLog`, elle, NE PEUT PAS être nettoyée par ce test — les
 * entrées `CREATION` qu'il produit restent en base en permanence, exactement
 * comme le ferait une vraie migration en production (append-only assumé,
 * cohérent avec CLAUDE.md règle 6). C'est un choix assumé, pas un oubli : les
 * assertions qui portent sur `AuditLog` filtrent toujours sur `IDEntite`
 * (l'id du `user` créé, unique par exécution grâce à l'auto-incrément) ou sur
 * un email jetable unique (`uniqid()`), donc aucune assertion ne peut être
 * polluée par les lignes laissées par des exécutions précédentes.
 *
 * Chaque compte `Login` créé par ce fichier est ACTIF (`CompteActif = true`) —
 * aucune fixture de ce type n'existe dans la base de dev (les 4 comptes
 * existants y sont tous `CompteActif = 0`, vérifié). `findAll()` dans
 * `execute()` parcourt TOUTE la table `Login` : les 4 comptes inactifs
 * préexistants sont donc eux aussi traités à chaque exécution de la commande
 * pendant ces tests (signalés, jamais interactifs — aucune question n'est
 * posée pour un compte inactif), sans effet sur l'ordre des réponses
 * fournies à `setInputs()`, qui ne couvre que les comptes ACTIFS.
 */
final class MigrerComptesLoginCommandTest extends KernelTestCase
{
    private Connection $connection;

    private UserPasswordHasherInterface $passwordHasher;

    /** @var list<string> IDLogin créés par le test en cours, supprimés en tearDown() */
    private array $idsLoginACreer = [];

    /** @var list<string> emails `user` potentiellement créés, retrouvés et supprimés en tearDown() */
    private array $emailsUserAVerifier = [];

    protected function setUp(): void
    {
        self::bootKernel();

        $manager = self::getContainer()->get('doctrine')->getManager();
        \assert($manager instanceof EntityManagerInterface);
        $this->connection = $manager->getConnection();
        $this->passwordHasher = self::getContainer()->get(UserPasswordHasherInterface::class);
    }

    protected function tearDown(): void
    {
        // user est supprimable (vérifié empiriquement, cf. docblock de classe) :
        // retrouvé par email jetable puisqu'aucun id n'est connu à l'avance.
        foreach ($this->emailsUserAVerifier as $email) {
            $this->connection->executeStatement('DELETE FROM user WHERE email = ?', [$email]);
        }

        // Login est supprimable lui aussi (même vérification) : par IDLogin,
        // connu dès la création puisque IDENTITY est auto-incrémenté au flush.
        foreach ($this->idsLoginACreer as $idLogin) {
            $this->connection->executeStatement('DELETE FROM Login WHERE IDLogin = ?', [$idLogin]);
        }

        // AuditLog : PAS de nettoyage possible ici (cf. docblock de classe,
        // point 2 — DELETE refusé par les GRANTs MySQL de skh_app). Les
        // entrées CREATION produites par ce fichier restent en base.

        parent::tearDown();
    }

    /**
     * Cas nominal complet (checklist Tâche 11) : `user` créé avec le bon
     * rôle et `first_connexion = true`, `Login.MotDePasse` neutralisé à NULL
     * (pas une chaîne vide), `Login.CodeAgent`/`NumAgent` STRICTEMENT
     * inchangés, `AuditLog` CREATION avec `Utilisateur = 'system'`
     * (constante UTILISATEUR_MIGRATION, PAS l'email du compte migré), et
     * aucune valeur de mot de passe (ni le provisoire en clair, ni son hash)
     * nulle part dans la ligne d'audit. Réponse "Aucun (administrateur)" à la
     * question du magasin : couvre aussi `user.IDMagasin` restant NULL.
     */
    public function testCompteActifMigreCreeUserAvecRoleAuditSystemEtLoginNeutralisee(): void
    {
        $codeAgentAvant = \sprintf('CA-%s', uniqid());
        $numAgentAvant = \sprintf('NA-%s', uniqid());

        $login = $this->creerLoginJetable(
            utilisateur: \sprintf('t11-nominal-%s', uniqid()),
            role: 'MAGASINIER',
            administrateur: false,
            codeAgent: $codeAgentAvant,
            numAgent: $numAgentAvant,
        );

        $commandTester = $this->creerCommandTester();
        // Réponse 1 (Question email) : chaîne vide → accepte le défaut.
        // Réponse 2 (ChoiceQuestion magasin) : index 0 → "Aucun (administrateur)".
        $commandTester->setInputs(['', '0']);
        $statusCode = $commandTester->execute([]);

        $affichage = $commandTester->getDisplay();
        $texte = $this->normaliserAffichage($affichage);

        self::assertSame(Command::SUCCESS, $statusCode, 'Un compte migré avec succès, seul dans le lot, doit rendre Command::SUCCESS.');
        self::assertStringContainsString(
            '1 compte(s) migré(s), 0 déjà migré(s) (idempotence), 0 ignoré(s).',
            $texte,
            'Le résumé doit compter exactement 1 migration, sans déjà-migré ni ignoré.',
        );

        self::assertMatchesRegularExpression(
            '/Compte migré → user #(\d+) \(([^)]+)\)/u',
            $texte,
            'La ligne de confirmation doit indiquer l\'id user et l\'email utilisés.',
        );
        preg_match('/Compte migré → user #(\d+) \(([^)]+)\)/u', $texte, $captures);
        $idUser = $captures[1];
        $email = $captures[2];
        $this->emailsUserAVerifier[] = $email;

        preg_match('/Mot de passe provisoire \(affiché une seule fois\) : (\S+)/u', $texte, $capturesMdp);
        self::assertArrayHasKey(1, $capturesMdp, 'Le mot de passe provisoire doit être affiché exactement une fois.');
        $motDePasseProvisoire = $capturesMdp[1];

        $ligneUser = $this->connection->fetchAssociative(
            'SELECT id, email, roles, first_connexion, password, IDMagasin FROM user WHERE email = ?',
            [$email],
        );
        self::assertNotFalse($ligneUser, 'Le user créé doit être relisible en base.');
        self::assertSame($idUser, (string) $ligneUser['id']);
        self::assertSame(1, (int) $ligneUser['first_connexion'], 'first_connexion doit être levé (true) pour un compte migré.');
        self::assertNull($ligneUser['IDMagasin'], '« Aucun (administrateur) » doit laisser user.IDMagasin à NULL.');

        $roles = json_decode((string) $ligneUser['roles'], true, 512, \JSON_THROW_ON_ERROR);
        self::assertContains('ROLE_MAGASINIER', $roles, 'Login.Role=MAGASINIER doit se traduire par ROLE_MAGASINIER.');

        self::assertTrue(
            $this->passwordHasher->isPasswordValid(
                $this->utilisateurTemporairePourVerificationHash((string) $ligneUser['password']),
                $motDePasseProvisoire,
            ),
            'Le mot de passe provisoire affiché doit être celui réellement haché en base.',
        );

        $ligneLogin = $this->connection->fetchAssociative(
            'SELECT MotDePasse, CodeAgent, NumAgent FROM Login WHERE IDLogin = ?',
            [$login->getIdLogin()],
        );
        self::assertNotFalse($ligneLogin);
        self::assertNull($ligneLogin['MotDePasse'], 'Login.MotDePasse doit être neutralisé à NULL, pas une chaîne vide.');
        self::assertSame($codeAgentAvant, $ligneLogin['CodeAgent'], 'Login.CodeAgent ne doit JAMAIS changer.');
        self::assertSame($numAgentAvant, $ligneLogin['NumAgent'], 'Login.NumAgent ne doit JAMAIS changer.');

        $lignesAudit = $this->connection->fetchAllAssociative(
            "SELECT * FROM AuditLog WHERE Entite = 'User' AND IDEntite = ? ORDER BY IDAudit ASC",
            [$idUser],
        );
        self::assertCount(1, $lignesAudit, 'Exactement une entrée d\'audit CREATION doit être produite pour ce user.');
        self::assertSame('CREATION', $lignesAudit[0]['Action']);
        self::assertSame(
            'system',
            $lignesAudit[0]['Utilisateur'],
            'Constante UTILISATEUR_MIGRATION : l\'acteur audité est "system", jamais l\'email du compte migré (tour de correction Tâche 6).',
        );
        self::assertSame('SYMFONY', $lignesAudit[0]['Application'], 'CLAUDE.md règle 7 : signé SYMFONY.');
        self::assertNull($lignesAudit[0]['IDMagasin'], 'Cohérent avec "Aucun (administrateur)".');

        // RG-AUD-07 : ni le mot de passe provisoire en clair, ni son hash, ne
        // doivent apparaître dans AUCUNE colonne de la ligne d'audit.
        $contenuIntegral = '';
        foreach ($lignesAudit[0] as $valeur) {
            $contenuIntegral .= '|'.(string) $valeur;
        }
        self::assertStringNotContainsString($motDePasseProvisoire, $contenuIntegral, 'Le mot de passe provisoire en clair ne doit apparaître nulle part dans l\'audit.');
        self::assertStringNotContainsString((string) $ligneUser['password'], $contenuIntegral, 'Le hash du mot de passe ne doit apparaître nulle part dans l\'audit.');

        // Même vérification côté sortie console : le hash ne doit jamais y
        // apparaître (seul le mot de passe en clair y est affiché, une fois,
        // par construction — c'est le comportement documenté de la commande).
        self::assertStringNotContainsString((string) $ligneUser['password'], $affichage, 'Le hash du mot de passe ne doit jamais être affiché en console.');
    }

    /**
     * Compte inactif (`CompteActif = false`) : non migré, signalé dans la
     * sortie, aucune écriture `user`. Aucune question interactive n'est posée
     * (le compte est filtré avant l'étage interactif) : `setInputs([])` est
     * volontairement vide, et une entrée non consommée n'aurait de toute
     * façon aucun effet.
     */
    public function testCompteInactifNestPasMigreEtEstSignaleSansEcritureUser(): void
    {
        $utilisateurLogin = \sprintf('t11-inactif-%s', uniqid());

        $login = $this->creerLoginJetable(
            utilisateur: $utilisateurLogin,
            role: 'MAGASINIER',
            administrateur: false,
            compteActif: false,
        );

        $commandTester = $this->creerCommandTester();
        $commandTester->setInputs([]);
        $statusCode = $commandTester->execute([]);

        $affichage = $commandTester->getDisplay();

        self::assertSame(Command::SUCCESS, $statusCode, 'Aucun compte actif dans le lot (si seul ce compte inactif existe) : SUCCESS.');
        self::assertStringContainsString(
            \sprintf('Compte « %s » (IDLogin %s) : CompteActif=0 — non migré (comportement conforme).', $utilisateurLogin, $login->getIdLogin()),
            $affichage,
            'Le compte inactif doit être explicitement signalé, avec son identifiant.',
        );

        $ligneUser = $this->connection->fetchAssociative(
            "SELECT id FROM user WHERE email LIKE ?",
            [\sprintf('%%%s%%', strtolower($utilisateurLogin))],
        );
        self::assertFalse($ligneUser, 'Aucun user ne doit avoir été créé pour un compte inactif.');
    }

    /**
     * Ré-exécution après une première migration réussie, en conservant le
     * même email (celui par défaut, accepté deux fois de suite) : la
     * violation de contrainte UNIQUE sur user.email est interceptée
     * proprement (pas de stacktrace SQL brut, pas de doublon), le compte est
     * compté « déjà migré » — PAS une erreur — et le code de sortie reste
     * Command::SUCCESS puisque ce compte est seul dans le lot des deux runs.
     */
    public function testReExecutionApresMigrationReussieEstIdempotenteSansDoublon(): void
    {
        $login = $this->creerLoginJetable(
            utilisateur: \sprintf('t11-idempotence-%s', uniqid()),
            role: 'SECRETAIRE',
            administrateur: false,
        );

        $premiereExecution = $this->creerCommandTester();
        $premiereExecution->setInputs(['', '0']);
        $statutPremiereExecution = $premiereExecution->execute([]);

        self::assertSame(Command::SUCCESS, $statutPremiereExecution, 'Précondition : la première migration doit réussir.');
        preg_match('/Compte migré → user #(\d+) \(([^)]+)\)/u', $this->normaliserAffichage($premiereExecution->getDisplay()), $captures);
        self::assertArrayHasKey(2, $captures, 'Précondition : la première exécution doit avoir migré le compte.');
        $idUser = $captures[1];
        $email = $captures[2];
        $this->emailsUserAVerifier[] = $email;

        $deuxiemeExecution = $this->creerCommandTester();
        // Même réponse email (chaîne vide → même défaut déterministe) : c'est
        // précisément ce qui doit déclencher le chemin idempotent.
        $deuxiemeExecution->setInputs(['', '0']);
        $statutDeuxiemeExecution = $deuxiemeExecution->execute([]);

        $texteDeuxiemeExecution = $this->normaliserAffichage($deuxiemeExecution->getDisplay());

        self::assertSame(
            Command::SUCCESS,
            $statutDeuxiemeExecution,
            'Un compte "déjà migré" est un succès idempotent, PAS une erreur : Command::SUCCESS attendu, pas FAILURE.',
        );
        self::assertStringContainsString(
            '0 compte(s) migré(s), 1 déjà migré(s) (idempotence), 0 ignoré(s).',
            $texteDeuxiemeExecution,
            'Le résumé de la deuxième exécution doit compter le compte en "déjà migré", pas en "migré" ni en "ignoré".',
        );
        self::assertStringContainsString(
            \sprintf('Email « %s » déjà attribué à un compte user existant', $email),
            $texteDeuxiemeExecution,
        );

        $lignesUser = $this->connection->fetchAllAssociative('SELECT id FROM user WHERE email = ?', [$email]);
        self::assertCount(1, $lignesUser, 'Aucun doublon : une seule ligne user pour cet email après les deux exécutions.');
        self::assertSame($idUser, (string) $lignesUser[0]['id']);

        $lignesAudit = $this->connection->fetchAllAssociative(
            "SELECT IDAudit FROM AuditLog WHERE Entite = 'User' AND IDEntite = ?",
            [$idUser],
        );
        self::assertCount(1, $lignesAudit, 'La tentative idempotente ne doit produire AUCUNE nouvelle entrée d\'audit — seule celle de la première migration doit exister.');
    }

    /**
     * Le magasin choisi interactivement (par son INDEX numérique dans la
     * liste, comme un opérateur pressé le ferait) doit être correctement
     * assigné à `user.IDMagasin` — et reporté sur `AuditLog.IDMagasin`.
     *
     * Le premier magasin de la liste triée par nom (index 1 du choix, index 0
     * étant "Aucun (administrateur)") est utilisé directement depuis le
     * repository, comme le fait la commande elle-même — pas de magasin
     * jetable créé ici (deux magasins réels existent déjà en base de dev,
     * brief Tâche 11 : acceptable de les réutiliser).
     */
    public function testMagasinChoisiInteractivementEstAssigneAUser(): void
    {
        $manager = self::getContainer()->get('doctrine')->getManager();
        \assert($manager instanceof EntityManagerInterface);

        $magasins = $manager->getRepository(Magasin::class)->findBy([], ['nomMagasin' => 'ASC']);
        self::assertNotEmpty($magasins, 'Précondition : au moins un magasin doit exister en base pour ce test.');
        $premierMagasin = $magasins[0];
        \assert($premierMagasin instanceof Magasin);

        $login = $this->creerLoginJetable(
            utilisateur: \sprintf('t11-magasin-%s', uniqid()),
            role: 'MAGASINIER',
            administrateur: false,
        );

        $commandTester = $this->creerCommandTester();
        // Réponse 2 : index "1" = le premier magasin de la liste triée (index
        // 0 étant "Aucun (administrateur)").
        $commandTester->setInputs(['', '1']);
        $statusCode = $commandTester->execute([]);

        self::assertSame(Command::SUCCESS, $statusCode);

        $texte = $this->normaliserAffichage($commandTester->getDisplay());
        preg_match('/Compte migré → user #(\d+) \(([^)]+)\)/u', $texte, $captures);
        self::assertArrayHasKey(2, $captures, 'Précondition : le compte doit avoir été migré.');
        $idUser = $captures[1];
        $email = $captures[2];
        $this->emailsUserAVerifier[] = $email;

        $ligneUser = $this->connection->fetchAssociative('SELECT IDMagasin FROM user WHERE id = ?', [$idUser]);
        self::assertNotFalse($ligneUser);
        self::assertSame(
            $premierMagasin->getIdMagasin(),
            (string) $ligneUser['IDMagasin'],
            'Le magasin choisi interactivement (index 1 = premier magasin trié par nom) doit être assigné à user.IDMagasin.',
        );

        $ligneAudit = $this->connection->fetchAssociative(
            "SELECT IDMagasin FROM AuditLog WHERE Entite = 'User' AND IDEntite = ? ORDER BY IDAudit DESC LIMIT 1",
            [$idUser],
        );
        self::assertNotFalse($ligneAudit);
        self::assertSame(
            $premierMagasin->getIdMagasin(),
            (string) $ligneAudit['IDMagasin'],
            'L\'entrée d\'audit doit reporter le même magasin que celui assigné au user.',
        );
    }

    /**
     * Rôle non exploitable (`determinerRoles()` retourne null : ni
     * MAGASINIER, ni SECRETAIRE, ni un compte non-administrateur sans rôle) :
     * compte ignoré, compté dans `$ignores`, code de sortie
     * `Command::FAILURE`. Le rejet a lieu AVANT toute question interactive
     * (CLAUDE.md : « en cas de doute, demander, ne pas inventer » — ici on ne
     * demande même pas, on refuse de deviner un rôle), donc `setInputs([])`
     * reste vide.
     *
     * Vérification supplémentaire : un compte ignoré n'est pas un compte
     * migré à moitié — `Login.MotDePasse` ne doit PAS avoir été neutralisé.
     */
    public function testRoleNonReconnuEstIgnoreEtCodeDeSortieEstFailure(): void
    {
        $motDePasseLoginAvant = 'legacy-plaintext-inchange';

        $login = $this->creerLoginJetable(
            utilisateur: \sprintf('t11-role-inconnu-%s', uniqid()),
            role: 'ROLE_INCONNU_JAMAIS_MAPPE',
            administrateur: false,
            motDePasse: $motDePasseLoginAvant,
        );

        $commandTester = $this->creerCommandTester();
        $commandTester->setInputs([]);
        $statusCode = $commandTester->execute([]);

        $texte = $this->normaliserAffichage($commandTester->getDisplay());

        self::assertSame(Command::FAILURE, $statusCode, 'Au moins un compte ignoré doit faire échouer la commande (Command::FAILURE).');
        self::assertStringContainsString('compte ignoré', $texte);
        self::assertStringContainsString(
            '0 compte(s) migré(s), 0 déjà migré(s) (idempotence), 1 ignoré(s).',
            $texte,
        );

        $ligneLogin = $this->connection->fetchAssociative('SELECT MotDePasse FROM Login WHERE IDLogin = ?', [$login->getIdLogin()]);
        self::assertNotFalse($ligneLogin);
        self::assertSame($motDePasseLoginAvant, $ligneLogin['MotDePasse'], 'Un compte ignoré ne doit JAMAIS voir son MotDePasse neutralisé — ce n\'est pas une migration partielle.');
    }

    /**
     * `SymfonyStyle::note()`/`warning()`/`success()` enveloppent leur texte
     * sur plusieurs lignes dès qu'il dépasse la largeur de terminal détectée
     * — largeur nettement plus étroite en environnement non-tty (PHPUnit) :
     * observé empiriquement, un mot de passe généré de 20 caractères suffit
     * à faire basculer la ligne juste après le « : » qui le précède. Cette
     * normalisation retire les marqueurs de marge gauche des blocs
     * (« ! », « > ») EN DÉBUT DE LIGNE UNIQUEMENT, puis recolle toutes les
     * lignes avec un simple espace — pour que les assertions sur le contenu
     * logique de la sortie ne dépendent pas de la largeur de terminal du
     * poste qui exécute les tests. Retirer les marqueurs seulement en tête
     * de ligne (pas globalement) est déterminant : l'alphabet des mots de
     * passe provisoires (`ALPHABET_MOT_DE_PASSE`) contient lui-même un "!",
     * qui doit survivre intact s'il tombe au milieu du texte capturé.
     */
    private function normaliserAffichage(string $affichage): string
    {
        $lignes = preg_split('/\R/u', $affichage) ?: [];

        $lignesNettoyees = array_map(
            static fn (string $ligne): string => preg_replace('/^[ \t]*[!>]+[ \t]*/u', '', $ligne) ?? $ligne,
            $lignes,
        );

        $normalise = preg_replace('/\s+/u', ' ', implode(' ', $lignesNettoyees));

        return trim($normalise ?? '');
    }

    private function creerCommandTester(): CommandTester
    {
        $application = new Application(self::$kernel);
        // find() renvoie un LazyCommand (chargement paresseux depuis le
        // conteneur, cf. Symfony\Bundle\FrameworkBundle\Console\Application) :
        // il délègue run() (et donc getHelper()) à l'instance réelle,
        // construite par le conteneur — DI complète, comme demandé par le
        // brief. Pas d'assertInstanceOf(MigrerComptesLoginCommand::class,...)
        // possible ici, seul le nom est vérifiable côté LazyCommand.
        $command = $application->find('app:auth:migrer-comptes-login');
        self::assertSame('app:auth:migrer-comptes-login', $command->getName());

        return new CommandTester($command);
    }

    /**
     * Construit un `Login` jetable et le persiste réellement (patron
     * `GestionnaireStockTest::creerProduitJetable()` /
     * `ChangerMotDePasseUseCaseTest::creerUtilisateurJetable()`), suivi pour
     * suppression en tearDown() via `$idsLoginACreer`.
     */
    private function creerLoginJetable(
        string $utilisateur,
        ?string $role,
        bool $administrateur,
        bool $compteActif = true,
        ?string $codeAgent = null,
        ?string $numAgent = null,
        ?string $motDePasse = 'legacy-plaintext',
    ): Login {
        $manager = self::getContainer()->get('doctrine')->getManager();
        \assert($manager instanceof EntityManagerInterface);

        $login = new Login();
        $login->setUtilisateur($utilisateur);
        $login->setRole($role);
        $login->setAdministrateur($administrateur);
        $login->setCompteActif($compteActif);
        $login->setCodeAgent($codeAgent ?? \sprintf('CA-%s', uniqid()));
        $login->setNumAgent($numAgent ?? \sprintf('NA-%s', uniqid()));
        $login->setMotDePasse($motDePasse);

        $manager->persist($login);
        $manager->flush();

        self::assertNotNull($login->getIdLogin(), 'Précondition : le Login jetable doit avoir été réellement persisté.');
        $this->idsLoginACreer[] = $login->getIdLogin();

        return $login;
    }

    /**
     * `UserPasswordHasherInterface::isPasswordValid()` a besoin d'un objet
     * `PasswordAuthenticatedUserInterface` — seul son hash (relu en base)
     * compte ici, un `User` minimal reconstruit à la volée suffit, sans
     * jamais re-solliciter le hasher pour PRODUIRE ce hash (seule la
     * commande testée doit l'avoir fait).
     */
    private function utilisateurTemporairePourVerificationHash(string $hashEnBase): \App\Domain\Entity\User
    {
        $utilisateur = new \App\Domain\Entity\User();
        $utilisateur->setPassword($hashEnBase);

        return $utilisateur;
    }
}
