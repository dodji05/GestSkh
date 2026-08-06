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
 * UC-M2-04 — test HTTP léger du contrôleur `Controller\Referentiel\MagasinController` :
 * câblage de `Permission::GERER_MAGASINS` (admin SEUL, contrairement à
 * `GERER_TIERS`) et parcours nominal de modification d'un magasin et d'un
 * magasinier.
 *
 * Même patron d'isolation que `TiersControllerTest` : `disableReboot()`,
 * rollback DBAL en tearDown().
 *
 * Vérification exhaustive hors périmètre : Tâche 11.
 */
final class MagasinControllerTest extends WebTestCase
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

    public function testUnSecretaireEstRefuseSurLaListeDesMagasins(): void
    {
        // GERER_MAGASINS est réservée à l'ADMIN SEUL (correction de revue de
        // la Tâche 5 du plan M1) — contrairement à GERER_TIERS, un secrétaire
        // n'y a aucun accès, pas même en lecture.
        $utilisateur = $this->creerUtilisateurJetable('magasin-refus', ['ROLE_SECRETAIRE']);
        $this->client->loginUser($utilisateur);

        $this->client->request('GET', '/referentiel/magasins');

        self::assertResponseStatusCodeSame(403, 'GERER_MAGASINS est réservée à l\'administrateur.');
    }

    public function testUnAdminModifieUnMagasinDeBoutEnBout(): void
    {
        $admin = $this->creerUtilisateurJetable('magasin-admin', ['ROLE_ADMIN']);
        $this->client->loginUser($admin);

        $crawler = $this->client->request('GET', '/referentiel/magasins/1/modifier');
        self::assertResponseIsSuccessful();

        $nouveauNom = 'Magasin HTTP '.substr(uniqid(), -8);

        $formulaire = $crawler->selectButton('Enregistrer')->form([
            'nom_magasin' => $nouveauNom,
            'id_magasinier' => '2',
        ]);
        $formulaire['est_active']->tick();

        $this->client->submit($formulaire);

        self::assertResponseRedirects('/referentiel/magasins', 302, 'Une modification réussie doit rediriger vers la liste.');

        $ligne = $this->connection->fetchAssociative('SELECT * FROM Magasin WHERE IDMagasin = 1');
        self::assertNotFalse($ligne);
        self::assertSame($nouveauNom, $ligne['NomMagasin']);
        self::assertSame('2', (string) $ligne['IDMagasinier']);

        $lignesAudit = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Entite = ? AND IDEntite = ?',
            ['Magasin', '1'],
        );
        self::assertCount(1, $lignesAudit);
        self::assertSame('MODIFICATION', $lignesAudit[0]['Action']);
    }

    public function testUnAdminModifieUnMagasinierDeBoutEnBout(): void
    {
        $admin = $this->creerUtilisateurJetable('magasinier-admin', ['ROLE_ADMIN']);
        $this->client->loginUser($admin);

        $crawler = $this->client->request('GET', '/referentiel/magasiniers/1/modifier');
        self::assertResponseIsSuccessful();

        $nouveauNom = 'Magasinier HTTP '.substr(uniqid(), -8);

        $formulaire = $crawler->selectButton('Enregistrer')->form([
            'nom' => $nouveauNom,
            'telephone' => '0102030405',
        ]);
        $formulaire['est_active']->tick();

        $this->client->submit($formulaire);

        self::assertResponseRedirects('/referentiel/magasins', 302);

        $ligne = $this->connection->fetchAssociative('SELECT * FROM Magasinier WHERE IDMagasinier = 1');
        self::assertNotFalse($ligne);
        self::assertSame($nouveauNom, $ligne['Nom']);

        $lignesAudit = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Entite = ? AND IDEntite = ?',
            ['Magasinier', '1'],
        );
        self::assertCount(1, $lignesAudit, 'Audit automatique de l\'étage 2 seulement, aucun doublon.');
        self::assertSame('system', $lignesAudit[0]['Utilisateur']);
    }

    /**
     * @param list<string> $roles
     */
    private function creerUtilisateurJetable(string $prefixe, array $roles): User
    {
        $utilisateur = new User();
        $utilisateur->setEmail(sprintf('t7.%s.%s@t.test', $prefixe, substr(uniqid(), -8)));
        $utilisateur->setRoles($roles);
        $utilisateur->setPassword($this->passwordHasher->hashPassword($utilisateur, self::MOT_DE_PASSE));
        $utilisateur->setFirstConnexion(false);

        $this->entityManager->persist($utilisateur);
        $this->entityManager->flush();

        self::assertNotNull($utilisateur->getId(), 'Précondition : l\'utilisateur jetable doit avoir été réellement persisté.');

        return $utilisateur;
    }
}
