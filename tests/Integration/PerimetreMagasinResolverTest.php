<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Domain\Entity\Magasin;
use App\Domain\Entity\User;
use App\Domain\Service\PerimetreMagasinResolver;
use App\Infrastructure\Repository\MagasinRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Test du resolver de cloisonnement magasin (RG-MAG-01/02, CLAUDE.md).
 *
 * Teste les trois cas :
 * 1. Administrateur (ROLE_ADMIN) : voit tous les magasins
 * 2. Non-administrateur avec magasin assigné : ne voit que son magasin
 * 3. Non-administrateur sans magasin assigné : ne voit aucun magasin (état transitoire)
 *
 * ISOLATION — chaque test s'exécute dans une transaction DBAL ouverte par
 * setUp() et annulée par tearDown().
 */
final class PerimetreMagasinResolverTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private PerimetreMagasinResolver $resolver;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();

        // Instancie le resolver avec le repository, plutôt que de le récupérer
        // du conteneur (qui n'expose pas les services privés). Même approche
        // que GestionnaireStock et ControleurCoherenceStock pour l'injection
        // dans les test : utilise directement le repository du conteneur.
        $magasinRepository = $this->entityManager->getRepository(Magasin::class);
        \assert($magasinRepository instanceof MagasinRepository);
        $this->resolver = new PerimetreMagasinResolver($magasinRepository);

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
     * Cas 1 : Administrateur (ROLE_ADMIN) voit tous les magasins.
     */
    public function testAdministrateurVoitTousLesMagasins(): void
    {
        // Crée deux magasins
        $magasin1 = $this->creerMagasinJetable('Magasin 1');
        $magasin2 = $this->creerMagasinJetable('Magasin 2');

        // Crée un administrateur (sans magasin assigné)
        $admin = $this->creerUtilisateurJetable(
            roles: ['ROLE_ADMIN'],
            magasin: null,
        );

        // Résout son périmètre
        $perimetre = $this->resolver->pour($admin);

        // Assertions
        self::assertTrue($perimetre->estAdministrateur, 'L\'administrateur doit être reconnu comme tel.');
        self::assertContains(
            $magasin1->getIdMagasin(),
            $perimetre->idsMagasinsVisibles,
            'L\'administrateur doit voir le magasin 1.',
        );
        self::assertContains(
            $magasin2->getIdMagasin(),
            $perimetre->idsMagasinsVisibles,
            'L\'administrateur doit voir le magasin 2.',
        );
        self::assertGreaterThanOrEqual(2, count($perimetre->idsMagasinsVisibles), 'L\'administrateur doit voir au moins ses 2 magasins.');

        // Test de la méthode peutVoirMagasin()
        self::assertTrue(
            $perimetre->peutVoirMagasin($magasin1->getIdMagasin() ?? ''),
            'L\'administrateur doit pouvoir voir magasin 1.',
        );
        self::assertTrue(
            $perimetre->peutVoirMagasin($magasin2->getIdMagasin() ?? ''),
            'L\'administrateur doit pouvoir voir magasin 2.',
        );
        self::assertTrue(
            $perimetre->peutVoirMagasin('99999'),
            'L\'administrateur doit pouvoir voir n\'importe quel magasin.',
        );
    }

    /**
     * Cas 2 : Non-administrateur avec magasin assigné ne voit que son magasin.
     */
    public function testNonAdminAvecMagasinVoitUniquementSonMagasin(): void
    {
        // Crée deux magasins
        $magasin1 = $this->creerMagasinJetable('Magasin 1');
        $magasin2 = $this->creerMagasinJetable('Magasin 2');

        // Crée un magasinier rattaché au magasin 1
        $magasinier = $this->creerUtilisateurJetable(
            roles: ['ROLE_MAGASINIER'],
            magasin: $magasin1,
        );

        // Résout son périmètre
        $perimetre = $this->resolver->pour($magasinier);

        // Assertions
        self::assertFalse($perimetre->estAdministrateur, 'Le magasinier ne doit pas être administrateur.');
        self::assertContains(
            $magasin1->getIdMagasin(),
            $perimetre->idsMagasinsVisibles,
            'Le magasinier doit voir son magasin.',
        );
        self::assertNotContains(
            $magasin2->getIdMagasin(),
            $perimetre->idsMagasinsVisibles,
            'Le magasinier ne doit pas voir l\'autre magasin.',
        );
        self::assertCount(1, $perimetre->idsMagasinsVisibles, 'Le magasinier doit voir exactement 1 magasin.');

        // Test de la méthode peutVoirMagasin()
        self::assertTrue(
            $perimetre->peutVoirMagasin($magasin1->getIdMagasin() ?? ''),
            'Le magasinier doit pouvoir voir son magasin.',
        );
        self::assertFalse(
            $perimetre->peutVoirMagasin($magasin2->getIdMagasin() ?? ''),
            'Le magasinier ne doit pas pouvoir voir l\'autre magasin.',
        );
    }

    /**
     * Cas 3 : Non-administrateur sans magasin assigné ne voit aucun magasin (état transitoire post-migration).
     */
    public function testNonAdminSansMagasinVoitAucunMagasin(): void
    {
        // Crée deux magasins
        $this->creerMagasinJetable('Magasin 1');
        $this->creerMagasinJetable('Magasin 2');

        // Crée un utilisateur sans magasin assigné
        $utilisateur = $this->creerUtilisateurJetable(
            roles: ['ROLE_SECRETAIRE'],
            magasin: null,
        );

        // Résout son périmètre
        $perimetre = $this->resolver->pour($utilisateur);

        // Assertions
        self::assertFalse($perimetre->estAdministrateur, 'L\'utilisateur ne doit pas être administrateur.');
        self::assertCount(0, $perimetre->idsMagasinsVisibles, 'L\'utilisateur sans magasin ne doit voir aucun magasin.');

        // Test de la méthode peutVoirMagasin() : ne doit rien voir
        self::assertFalse(
            $perimetre->peutVoirMagasin('1'),
            'L\'utilisateur sans magasin ne doit pouvoir voir aucun magasin.',
        );
    }

    /**
     * Test du cas limite : ROLE_ADMIN prime sur l'absence de magasin assigné.
     */
    public function testAdminSansMagasinAssigneVoitTousLesMagasins(): void
    {
        // Crée deux magasins
        $magasin1 = $this->creerMagasinJetable('Magasin 1');
        $magasin2 = $this->creerMagasinJetable('Magasin 2');

        // Crée un administrateur sans magasin assigné
        $admin = $this->creerUtilisateurJetable(
            roles: ['ROLE_ADMIN'],
            magasin: null,
        );

        // Résout son périmètre
        $perimetre = $this->resolver->pour($admin);

        // Assertions
        self::assertTrue($perimetre->estAdministrateur, 'L\'administrateur doit être reconnu.');
        self::assertGreaterThanOrEqual(2, count($perimetre->idsMagasinsVisibles), 'L\'administrateur doit voir au moins ses 2 magasins.');
    }

    /**
     * Crée un magasin de test.
     */
    private function creerMagasinJetable(string $nom): Magasin
    {
        $magasin = new Magasin();
        $magasin->setNomMagasin($nom);
        $magasin->setEstActive(true);

        $this->entityManager->persist($magasin);
        $this->entityManager->flush();

        self::assertNotNull($magasin->getIdMagasin(), 'Le magasin doit avoir un ID après persistance.');

        return $magasin;
    }

    /**
     * Crée un utilisateur de test.
     *
     * @param list<string> $roles
     */
    private function creerUtilisateurJetable(array $roles, ?Magasin $magasin): User
    {
        $utilisateur = new User();
        $utilisateur->setEmail(\sprintf('test.perimetre.%s@example.test', uniqid('', true)));
        $utilisateur->setRoles($roles);
        $utilisateur->setPassword('dummy-hash');
        if ($magasin !== null) {
            $utilisateur->setMagasin($magasin);
        }

        $this->entityManager->persist($utilisateur);
        $this->entityManager->flush();

        self::assertNotNull($utilisateur->getId(), 'L\'utilisateur doit avoir un ID après persistance.');

        return $utilisateur;
    }
}
