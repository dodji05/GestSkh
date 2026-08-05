<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Domain\Entity\Magasin;
use App\Domain\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * UC-M2-01 — test HTTP léger du premier contrôleur du module M2, et premier
 * consommateur RÉEL de `Permission::CREER_MODIFIER_PRODUIT` (M1, jusqu'ici
 * uniquement exercée par les tests unitaires de `PermissionVoter`, jamais
 * par une vraie requête).
 *
 * Contrairement à `SecurityFirewallTest`, `$client->loginUser()` est utilisé
 * ici délibérément : ce test ne vise pas à prouver l'authenticator ou le
 * throttling (déjà couverts), seulement le CÂBLAGE
 * `denyAccessUnlessGranted(Permission::CREER_MODIFIER_PRODUIT)` du
 * contrôleur et le parcours nominal de bout en bout.
 *
 * ISOLATION — même patron que `SecurityFirewallTest` : `disableReboot()`
 * pour garder une seule connexion DBAL sur toute la séquence de requêtes, et
 * un rollback en tearDown() (AuditLog est immuable, CLAUDE.md règle 6).
 *
 * Vérification exhaustive du formulaire (tous les cas d'erreur, tous les
 * rôles) hors périmètre : Tâche 9.
 */
final class ProduitControllerTest extends WebTestCase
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
     * La matrice des permissions (docs/Lot3/10_Securite.md §2) réserve
     * CREER_MODIFIER_PRODUIT au secrétaire et à l'administrateur : un
     * magasinier authentifié doit être refusé (403), pas seulement redirigé
     * vers /login (il EST authentifié — c'est bien une autorisation refusée,
     * pas une authentification manquante).
     */
    public function testUnMagasinierEstRefuseSurLeFormulaireDeCreation(): void
    {
        $utilisateur = $this->creerUtilisateurJetable('refus', ['ROLE_MAGASINIER']);
        $this->client->loginUser($utilisateur);

        $this->client->request('GET', '/produits/nouveau');

        self::assertResponseStatusCodeSame(403, 'RG-MAG : CREER_MODIFIER_PRODUIT est refusée à un simple magasinier.');
    }

    /**
     * Parcours nominal de bout en bout, via de vraies requêtes HTTP : un
     * secrétaire authentifié charge le formulaire, le soumet avec un jeton
     * CSRF réel (crawlé, pas forgé), et se retrouve redirigé vers la liste
     * avec le produit réellement inséré.
     */
    public function testUnSecretaireCreeUnProduitDeBoutEnBout(): void
    {
        $utilisateur = $this->creerUtilisateurJetable('creation', ['ROLE_SECRETAIRE']);
        $this->client->loginUser($utilisateur);

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');

        $crawler = $this->client->request('GET', '/produits/nouveau');
        self::assertResponseIsSuccessful();

        $reference = 'T2CTRL'.substr(uniqid(), -8);

        $formulaire = $crawler->selectButton('Enregistrer')->form([
            'reference' => $reference,
            'libelle' => 'Produit créé via HTTP',
            'description' => 'Créé par ProduitControllerTest',
            'id_magasin' => $magasin1->getIdMagasin(),
        ]);
        $this->client->submit($formulaire);

        self::assertResponseRedirects('/produits', 302, 'Une création réussie doit rediriger vers la liste.');

        $ligne = $this->connection->fetchAssociative(
            'SELECT IDProduit, code_barre_produit FROM Produit WHERE Référence = ?',
            [$reference],
        );
        self::assertNotFalse($ligne, 'Le produit doit avoir été réellement inséré en base.');
        self::assertMatchesRegularExpression('/^2\d{12}$/', (string) $ligne['code_barre_produit']);

        $ligneStock = $this->connection->fetchAssociative('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$ligne['IDProduit']]);
        self::assertNotFalse($ligneStock, 'RG-REF-05 : le stock doit avoir été initialisé.');
        self::assertSame('0', (string) $ligneStock['QtéEnStock']);
    }

    /**
     * @param list<string> $roles
     */
    private function creerUtilisateurJetable(string $prefixe, array $roles): User
    {
        // Email volontairement COURT (et non le format habituel
        // `test.uc-xx…@example.test` des autres suites, trop long) :
        // Produit.SaisiPar est une colonne LEGACY figée en VARCHAR(40)
        // (docs/Lot1/02_Dictionnaire_Donnees.md A.7), contrairement à
        // MouvementStock/AuditLog.Utilisateur (VARCHAR(180), tables
        // nouvelles) — CreerModifierProduitUseCase y écrit l'identifiant
        // utilisateur (l'email) tel quel. Un email de test trop long y
        // provoquerait une troncature SQL réelle (1406 "Data too long"),
        // hors du périmètre de cette tâche à corriger (voir rapport de
        // Tâche 2 : limite préexistante, partagée par tous les documents
        // legacy à SaisiPar VARCHAR(40)).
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
