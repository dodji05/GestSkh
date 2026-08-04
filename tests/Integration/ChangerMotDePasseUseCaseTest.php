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
 * mot de passe, contre la vraie base, le vrai hasher du conteneur et la
 * vraie table `AuditLog`.
 *
 * ISOLATION — chaque test s'exécute dans une transaction DBAL ouverte par
 * setUp() et annulée par tearDown() (même patron que GestionnaireStockTest) :
 * AuditLog étant immuable (CLAUDE.md règle 6), le rollback est le seul
 * nettoyage possible d'une ligne d'audit écrite par erreur.
 *
 * L'entité `User` de chaque test EST persistée (creerUtilisateurJetable(),
 * patron `GestionnaireStockTest::creerProduitJetable()`), et relue depuis la
 * base après l'appel au use case (`entityManager->refresh()`) avant toute
 * assertion sur `first_connexion`/le hash — pas seulement l'objet PHP déjà
 * en mémoire après mutation directe par les setters. C'est ce qui prouve que
 * le `flush()` interne au use case écrit réellement l'entité, et pas
 * seulement l'entrée d'audit : un `flush()` qui deviendrait un no-op sur
 * `User`, ou une régression qui détacherait l'entité avant le flush, ferait
 * échouer ces tests plutôt que de passer silencieusement.
 */
final class ChangerMotDePasseUseCaseTest extends KernelTestCase
{
    private const ANCIEN_MOT_DE_PASSE = 'Provisoire-2026-Xk!';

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
     *
     * Les assertions sur l'utilisateur portent sur l'état RELU EN BASE
     * (`refresh()`), pas sur l'objet déjà mis à jour en mémoire par les
     * setters du use case.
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
        $this->entityManager->refresh($utilisateur);

        self::assertNotSame($hashAvant, $utilisateur->getPassword(), 'Le hash relu en base doit avoir changé.');
        self::assertTrue(
            $this->passwordHasher->isPasswordValid($utilisateur, 'Nouveau-MdP-2026!'),
            'Le nouveau mot de passe relu en base doit être vérifiable par le hasher.',
        );
        self::assertFalse($utilisateur->isFirstConnexion(), 'RG-SEC-03 : first_connexion doit être levé EN BASE après le changement.');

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
            // NB : wrapInTransaction() ferme l'EntityManager dès qu'une
            // exception le traverse (comportement standard de Doctrine ORM) —
            // entityManager->refresh() n'est donc plus utilisable ici. On relit
            // en SQL brut par la Connection DBAL (toujours valide), qui est
            // aussi le patron déjà établi dans GestionnaireStockTest pour ces
            // mêmes chemins d'échec.
            $ligneUtilisateur = $this->connection->fetchAssociative(
                'SELECT password, first_connexion FROM user WHERE id = ?',
                [$utilisateur->getId()],
            );

            self::assertSame($hashAvant, $ligneUtilisateur['password'], 'Le mot de passe relu en base ne doit pas avoir changé.');
            self::assertSame(1, (int) $ligneUtilisateur['first_connexion'], 'first_connexion relu en base ne doit pas avoir été levé.');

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
        $hashAvant = $utilisateur->getPassword();

        $commande = new ChangerMotDePasseCommande(
            ancienMotDePasse: self::ANCIEN_MOT_DE_PASSE,
            nouveauMotDePasse: self::ANCIEN_MOT_DE_PASSE,
            confirmationNouveauMotDePasse: self::ANCIEN_MOT_DE_PASSE,
        );

        try {
            $this->useCase->execute($utilisateur, $commande);
            self::fail('MotDePasseInvalideException attendue.');
        } catch (MotDePasseInvalideException) {
            // Voir le commentaire de testUnAncienMotDePasseIncorrectEstRefuse :
            // l'EntityManager est fermé par wrapInTransaction() dès qu'une
            // exception le traverse, d'où la lecture en SQL brut plutôt qu'un
            // refresh() de l'entité.
            $ligneUtilisateur = $this->connection->fetchAssociative(
                'SELECT password, first_connexion FROM user WHERE id = ?',
                [$utilisateur->getId()],
            );

            self::assertSame($hashAvant, $ligneUtilisateur['password'], 'Le mot de passe relu en base ne doit pas avoir changé.');
            self::assertSame(1, (int) $ligneUtilisateur['first_connexion'], 'first_connexion relu en base ne doit pas avoir été levé.');
        }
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
     * Construit un User et le persiste réellement (patron
     * `GestionnaireStockTest::creerProduitJetable()`) : email unique par
     * exécution, précondition vérifiée sur l'ID généré par la base — même
     * garde que `self::assertNotNull($produit->getIdProduit(), ...)` là-bas.
     */
    private function creerUtilisateurJetable(bool $firstConnexion): User
    {
        $utilisateur = new User();
        $utilisateur->setEmail(\sprintf('test.uc-m1-03.%s@example.test', uniqid('', true)));
        $utilisateur->setRoles(['ROLE_MAGASINIER']);
        $utilisateur->setPassword($this->passwordHasher->hashPassword($utilisateur, self::ANCIEN_MOT_DE_PASSE));
        $utilisateur->setFirstConnexion($firstConnexion);

        $this->entityManager->persist($utilisateur);
        $this->entityManager->flush();

        self::assertNotNull($utilisateur->getId(), 'Précondition : l\'utilisateur jetable doit avoir été réellement persisté.');

        return $utilisateur;
    }
}
