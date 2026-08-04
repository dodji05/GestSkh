<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\ChangerMotDePasseCommande;
use App\Application\UseCase\ChangerMotDePasseUseCase;
use App\Domain\Entity\User;
use App\Domain\Exception\MotDePasseInvalideException;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * UC-M1-03 (docs/Lot2/05_SFD_Specifications_Fonctionnelles.md) — changement de
 * mot de passe, contre le vrai hasher du conteneur et la vraie table
 * `AuditLog`.
 *
 * ISOLATION — chaque test s'exécute dans une transaction DBAL ouverte par
 * setUp() et annulée par tearDown() (même patron que GestionnaireStockTest) :
 * AuditLog étant immuable (CLAUDE.md règle 6), le rollback est le seul
 * nettoyage possible d'une ligne d'audit écrite par erreur.
 *
 * L'entité `User` manipulée ici N'EST PAS persistée (voir
 * creerUtilisateurJetable()) : `skh_db_test` a un retard de migration sur la
 * table `user`, constaté en écrivant ce test et hors de portée de la Tâche 3
 * — détaillé dans task-3-report.md. Cela ne réduit pas la portée du test sur
 * ce que couvre UC-M1-03 : la vérification de l'ancien mot de passe, le
 * calcul du nouveau hash et la levée de first_connexion se font tous en
 * mémoire sur l'objet User (aucun SELECT/INSERT `user` requis) ; seule
 * l'écriture d'AuditLog, qui EST vérifiée contre la vraie base, dépend d'une
 * table non affectée par ce retard.
 */
final class ChangerMotDePasseUseCaseTest extends KernelTestCase
{
    private const ANCIEN_MOT_DE_PASSE = 'Provisoire-2026-Xk!';

    private static int $prochainId = 900000;

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private ChangerMotDePasseUseCase $useCase;

    private UserPasswordHasherInterface $passwordHasher;

    private ValidatorInterface $validator;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->useCase = self::getContainer()->get(ChangerMotDePasseUseCase::class);
        $this->passwordHasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        $this->validator = self::getContainer()->get(ValidatorInterface::class);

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
     * Cas nominal : ancien mot de passe correct, nouveau conforme et
     * différent — mot de passe changé, first_connexion levé, exactement une
     * entrée d'audit MODIFICATION sans aucune valeur de mot de passe.
     */
    public function testUnChangementValideMetAJourLeMotDePasseEtLeveFirstConnexion(): void
    {
        $utilisateur = $this->creerUtilisateurJetable(firstConnexion: true);
        $hashAvant = $utilisateur->getPassword();

        $commande = new ChangerMotDePasseCommande(
            ancienMotDePasse: self::ANCIEN_MOT_DE_PASSE,
            nouveauMotDePasse: 'Nouveau-MdP-2026!',
            confirmationNouveauMotDePasse: 'Nouveau-MdP-2026!',
        );

        self::assertCount(0, $this->validator->validate($commande), 'Précondition : la commande doit être valide.');

        $this->useCase->execute($utilisateur, $commande);

        self::assertNotSame($hashAvant, $utilisateur->getPassword(), 'Le hash doit avoir changé.');
        self::assertTrue(
            $this->passwordHasher->isPasswordValid($utilisateur, 'Nouveau-MdP-2026!'),
            'Le nouveau mot de passe doit être vérifiable par le hasher.',
        );
        self::assertFalse($utilisateur->isFirstConnexion(), 'RG-SEC-03 : first_connexion doit être levé après le changement.');

        $lignes = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Entite = ? AND IDEntite = ? ORDER BY IDAudit ASC',
            ['User', (string) $utilisateur->getId()],
        );

        self::assertCount(1, $lignes, 'Exactement une entrée d\'audit doit être produite.');
        self::assertSame('MODIFICATION', $lignes[0]['Action']);
        self::assertSame('SYMFONY', $lignes[0]['Application'], 'CLAUDE.md règle 7 : signé SYMFONY.');
        self::assertSame($utilisateur->getUserIdentifier(), $lignes[0]['Utilisateur']);

        // RG-AUD-07 — aucune valeur de mot de passe, ancienne ou nouvelle, ne
        // doit apparaître dans AUCUNE colonne de la ligne d'audit.
        $contenuIntegral = '';
        foreach ($lignes[0] as $valeur) {
            $contenuIntegral .= '|'.(string) $valeur;
        }

        self::assertStringNotContainsString(self::ANCIEN_MOT_DE_PASSE, $contenuIntegral);
        self::assertStringNotContainsString('Nouveau-MdP-2026!', $contenuIntegral);
    }

    public function testUnAncienMotDePasseIncorrectEstRefuse(): void
    {
        $utilisateur = $this->creerUtilisateurJetable(firstConnexion: true);
        $hashAvant = $utilisateur->getPassword();

        $commande = new ChangerMotDePasseCommande(
            ancienMotDePasse: 'CeciEstFaux-123!',
            nouveauMotDePasse: 'Nouveau-MdP-2026!',
            confirmationNouveauMotDePasse: 'Nouveau-MdP-2026!',
        );

        $this->expectException(MotDePasseInvalideException::class);

        try {
            $this->useCase->execute($utilisateur, $commande);
        } finally {
            self::assertSame($hashAvant, $utilisateur->getPassword(), 'Le mot de passe ne doit pas avoir changé.');
            self::assertTrue($utilisateur->isFirstConnexion(), 'first_connexion ne doit pas avoir été levé.');

            $lignes = $this->connection->fetchAllAssociative(
                'SELECT * FROM AuditLog WHERE Entite = ? AND IDEntite = ?',
                ['User', (string) $utilisateur->getId()],
            );
            self::assertCount(0, $lignes, 'Aucune entrée d\'audit ne doit être produite en cas de refus.');
        }
    }

    public function testUnNouveauMotDePasseIdentiqueALAncienEstRefuse(): void
    {
        $utilisateur = $this->creerUtilisateurJetable(firstConnexion: true);

        $commande = new ChangerMotDePasseCommande(
            ancienMotDePasse: self::ANCIEN_MOT_DE_PASSE,
            nouveauMotDePasse: self::ANCIEN_MOT_DE_PASSE,
            confirmationNouveauMotDePasse: self::ANCIEN_MOT_DE_PASSE,
        );

        $this->expectException(MotDePasseInvalideException::class);

        $this->useCase->execute($utilisateur, $commande);
    }

    /**
     * L'ancien mot de passe est exigé et vérifié même hors première connexion
     * (brief Tâche 3 : « exigé systématiquement »).
     */
    public function testLAncienMotDePasseEstExigeMemeHorsPremiereConnexion(): void
    {
        $utilisateur = $this->creerUtilisateurJetable(firstConnexion: false);

        $commande = new ChangerMotDePasseCommande(
            ancienMotDePasse: 'CeciEstFaux-123!',
            nouveauMotDePasse: 'Nouveau-MdP-2026!',
            confirmationNouveauMotDePasse: 'Nouveau-MdP-2026!',
        );

        $this->expectException(MotDePasseInvalideException::class);

        $this->useCase->execute($utilisateur, $commande);
    }

    public function testLaContrainteDeMotDePasseRefuseUnMotDePasseTropCourtOuTropFaible(): void
    {
        $tropCourt = new ChangerMotDePasseCommande(
            ancienMotDePasse: self::ANCIEN_MOT_DE_PASSE,
            nouveauMotDePasse: 'Ab1!',
            confirmationNouveauMotDePasse: 'Ab1!',
        );
        self::assertGreaterThan(0, \count($this->validator->validate($tropCourt)), 'Un mot de passe de moins de 10 caractères doit être refusé.');

        $tropFaible = new ChangerMotDePasseCommande(
            ancienMotDePasse: self::ANCIEN_MOT_DE_PASSE,
            nouveauMotDePasse: 'aaaaaaaaaa',
            confirmationNouveauMotDePasse: 'aaaaaaaaaa',
        );
        self::assertGreaterThan(0, \count($this->validator->validate($tropFaible)), 'Un mot de passe trop faible doit être refusé même s\'il fait 10 caractères ou plus.');
    }

    public function testLaConfirmationDoitCorrespondreAuNouveauMotDePasse(): void
    {
        $commande = new ChangerMotDePasseCommande(
            ancienMotDePasse: self::ANCIEN_MOT_DE_PASSE,
            nouveauMotDePasse: 'Nouveau-MdP-2026!',
            confirmationNouveauMotDePasse: 'AutreChose-2026!',
        );

        self::assertGreaterThan(0, \count($this->validator->validate($commande)), 'Une confirmation différente du nouveau mot de passe doit être refusée.');
    }

    /**
     * Construit un User SANS le persister (pas de persist()/flush() sur cet
     * objet).
     *
     * Pourquoi : `skh_db_test` accuse un retard de migration constaté en
     * écrivant ce test — `user.IDMagasin` (migrations/Version20260804141426,
     * Tâche 2, déjà mergée) n'existe que sur `skh_db`, pas sur son réplica de
     * test (`doctrine:migrations:status` sous APP_ENV=test le confirme : 1
     * migration exécutée sur 2 disponibles). Toute lecture ou écriture de
     * `user` via l'ORM échoue donc ici avec « Unknown column 'IDMagasin' »,
     * quelles que soient les valeurs manipulées — Doctrine construit son SQL
     * depuis le mapping statique de l'entité, pas depuis le schéma réel.
     * `doctrine:migrations:migrate` contre `skh_db_test` exige des droits DDL
     * (`skh_app` ne les a pas, RG documentée dans config/packages/
     * doctrine.yaml) — hors de portée de cette tâche, signalé dans le rapport
     * plutôt que contourné.
     *
     * L'identifiant est néanmoins renseigné par réflexion, pour que les
     * assertions sur `AuditLog.IDEntite` (colonne bien réelle, elle) portent
     * une valeur représentative plutôt qu'une chaîne vide.
     */
    private function creerUtilisateurJetable(bool $firstConnexion): User
    {
        $utilisateur = new User();
        $utilisateur->setEmail(\sprintf('test.uc-m1-03.%s@example.test', uniqid('', true)));
        $utilisateur->setRoles(['ROLE_MAGASINIER']);
        $utilisateur->setPassword($this->passwordHasher->hashPassword($utilisateur, self::ANCIEN_MOT_DE_PASSE));
        $utilisateur->setFirstConnexion($firstConnexion);

        $proprieteId = new \ReflectionProperty(User::class, 'id');
        $proprieteId->setValue($utilisateur, ++self::$prochainId);

        return $utilisateur;
    }
}
