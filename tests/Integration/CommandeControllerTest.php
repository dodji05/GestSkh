<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerModifierProduitCommande;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Domain\Entity\Client;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * UC-M4-01, étapes 1-3 (Tâche 2) — test HTTP réel de `CommandeController::nouveau()`.
 * `CreerCommandeUseCaseTest` (Intégration) appelle le use case directement
 * et ne peut donc pas prouver le cloisonnement en écriture (décision #4,
 * appliqué dans le CONTRÔLEUR, pas dans le use case) ni les permissions
 * réelles (`PermissionVoter`) — même complémentarité que
 * `EntreeStockControllerTest` vis-à-vis de `SaisirEntreeStockUseCaseTest`
 * (M3).
 *
 * ISOLATION — même patron que `EntreeStockControllerTest` : `disableReboot()`
 * pour garder une seule connexion DBAL sur toute la séquence de requêtes, et
 * un rollback en tearDown().
 */
final class CommandeControllerTest extends WebTestCase
{
    private const MOT_DE_PASSE = 'Provisoire-2026-Xk!';

    private KernelBrowser $client;

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private UserPasswordHasherInterface $passwordHasher;

    private CreerModifierProduitUseCase $creerProduitUseCase;

    private Magasin $magasin1;

    private Magasin $magasin2;

    private int $compteur = 0;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->passwordHasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        $this->creerProduitUseCase = self::getContainer()->get(CreerModifierProduitUseCase::class);

        $this->connection->beginTransaction();

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        $magasin2 = $this->entityManager->getRepository(Magasin::class)->find('2');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        self::assertInstanceOf(Magasin::class, $magasin2, 'Précondition : le magasin 2 doit exister.');
        $this->magasin1 = $magasin1;
        $this->magasin2 = $magasin2;
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    /**
     * Permission `Permission::CREER_COMMANDE` (secrétaire + admin) : un
     * magasinier n'a pas ce droit, refus réel (403) prouvé via HTTP, pas
     * seulement via `PermissionVoter` en isolation.
     */
    public function testUnMagasinierEstRefuseAvec403(): void
    {
        $magasinier = $this->creerUtilisateurJetable('magasinier', ['ROLE_MAGASINIER']);
        $this->client->loginUser($magasinier);

        $this->client->request('GET', '/commandes/nouveau');

        self::assertResponseStatusCodeSame(403);
    }

    /**
     * Cloisonnement (décision #4, défense en profondeur posée dans le
     * CONTRÔLEUR) : une secrétaire rattachée au magasin 1 qui soumet, via
     * une requête forgée, un produit du magasin 2 (que `commun` soit coché
     * ou non) est refusée avec un 403 — AVANT tout appel au use case, donc
     * avant même la vérification RG-VTE-04. Rien n'est écrit.
     */
    public function testUnProduitHorsPerimetreEstRefuseMemeSansCommun(): void
    {
        $secretaire = $this->creerUtilisateurJetable('secretaire-perimetre', ['ROLE_SECRETAIRE']);
        $secretaire->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($secretaire);

        $client = $this->creerClientJetable();
        $produitMagasin2 = $this->creerProduitJetable($this->magasin2);

        $crawler = $this->client->request('GET', '/commandes/nouveau');
        self::assertResponseIsSuccessful();

        $csrfToken = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', '/commandes/nouveau', [
            'id_client' => $client->getIdClient(),
            'commun' => '0',
            'date_commande' => '2026-01-20',
            'numero_bon_commande' => 'BC-CLIENT-PERIMETRE',
            'lignes' => [
                0 => ['id_produit' => $produitMagasin2->getIdProduit(), 'quantite' => '5'],
            ],
            '_csrf_token' => $csrfToken,
        ]);

        self::assertResponseStatusCodeSame(403, 'Un produit hors périmètre doit être refusé, indépendamment de RG-VTE-04.');

        $commandes = $this->connection->fetchAllAssociative(
            'SELECT IDCommande FROM Commande WHERE IDClient = ?',
            [$client->getIdClient()],
        );
        self::assertCount(0, $commandes, 'Le cloisonnement refusé : rien ne doit avoir été écrit.');
    }

    /**
     * Cas nominal bout en bout : une secrétaire du magasin 1 crée un bon de
     * commande sur un produit de son propre magasin — la commande est
     * enregistrée, le magasin du document est dérivé de ce produit (décision
     * #1bis), aucun mouvement de stock n'est généré.
     */
    public function testUneSecretaireDuMagasin1PeutCreerUneCommandeSurSonMagasin(): void
    {
        $secretaire = $this->creerUtilisateurJetable('secretaire-nominal', ['ROLE_SECRETAIRE']);
        $secretaire->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($secretaire);

        $client = $this->creerClientJetable();
        $produit = $this->creerProduitJetable($this->magasin1);

        $crawler = $this->client->request('GET', '/commandes/nouveau');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(
            (string) $produit->getReference(),
            $crawler->filter('form')->last()->text(),
            'Le sélecteur de produits doit proposer les produits du magasin de la secrétaire.',
        );

        $csrfToken = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', '/commandes/nouveau', [
            'id_client' => $client->getIdClient(),
            'commun' => '0',
            'date_commande' => '2026-01-20',
            'numero_bon_commande' => 'BC-CLIENT-HTTP-NOMINAL',
            'lignes' => [
                0 => ['id_produit' => $produit->getIdProduit(), 'quantite' => '7'],
            ],
            '_csrf_token' => $csrfToken,
        ]);

        self::assertResponseRedirects('/commandes/nouveau');

        $commande = $this->connection->fetchAssociative(
            'SELECT * FROM Commande WHERE IDClient = ?',
            [$client->getIdClient()],
        );
        self::assertNotFalse($commande, 'La commande doit avoir été insérée.');
        self::assertSame('ALC', $commande['type']);
        self::assertSame($this->magasin1->getIdMagasin(), (string) $commande['IDMagasin']);
        // Correctif (revue Tâche 2, finding Important) : la date et le
        // numéro SOUMIS via le formulaire HTTP doivent être ceux persistés.
        self::assertSame('2026-01-20', substr((string) $commande['DateCommande'], 0, 10));
        self::assertSame('BC-CLIENT-HTTP-NOMINAL', $commande['NuméroBonCommande']);

        $stock = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame('0', (string) $stock, 'Une commande ne doit jamais faire bouger le stock.');
    }

    /**
     * Correctif (revue Tâche 2, finding Important) : `dateCommande`/
     * `numeroBonCommande` portent `Assert\NotBlank` — un POST sans ces deux
     * champs réaffiche le formulaire avec les messages dédiés, rien n'est
     * écrit.
     */
    public function testUneSoumissionSansDateNiNumeroDeBonDeCommandeEstRefusee(): void
    {
        $secretaire = $this->creerUtilisateurJetable('secretaire-sans-date', ['ROLE_SECRETAIRE']);
        $secretaire->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($secretaire);

        $client = $this->creerClientJetable();
        $produit = $this->creerProduitJetable($this->magasin1);

        $crawler = $this->client->request('GET', '/commandes/nouveau');
        self::assertResponseIsSuccessful();

        $csrfToken = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        $crawler = $this->client->request('POST', '/commandes/nouveau', [
            'id_client' => $client->getIdClient(),
            'commun' => '0',
            'date_commande' => '',
            'numero_bon_commande' => '',
            'lignes' => [
                0 => ['id_produit' => $produit->getIdProduit(), 'quantite' => '7'],
            ],
            '_csrf_token' => $csrfToken,
        ]);

        self::assertResponseIsSuccessful('Le formulaire doit être réaffiché (200), pas de redirection.');
        self::assertStringContainsString('Veuillez indiquer la date de la commande.', $crawler->filter('.alert-danger')->text());
        self::assertStringContainsString('Veuillez saisir le numéro de bon de commande.', $crawler->filter('.alert-danger')->text());

        $commandes = $this->connection->fetchAllAssociative(
            'SELECT IDCommande FROM Commande WHERE IDClient = ?',
            [$client->getIdClient()],
        );
        self::assertCount(0, $commandes, 'Rien ne doit avoir été écrit.');
    }

    private function creerClientJetable(): Client
    {
        $client = new Client();
        $client->setNom('Client HTTP UC-M4-01 '.substr(uniqid(), -8));
        $this->entityManager->persist($client);
        $this->entityManager->flush();

        return $client;
    }

    private function creerProduitJetable(Magasin $magasin): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('T4HP%s%02d', substr(uniqid(), -9), $this->compteur++),
            libelle: 'Produit HTTP UC-M4-01',
            description: null,
            idMagasin: $magasin->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.uc-m4-01')->produit;
    }

    /**
     * @param list<string> $roles
     */
    private function creerUtilisateurJetable(string $prefixe, array $roles): User
    {
        $utilisateur = new User();
        $utilisateur->setEmail(sprintf('t4.%s.%s@t.test', $prefixe, substr(uniqid(), -8)));
        $utilisateur->setRoles($roles);
        $utilisateur->setPassword($this->passwordHasher->hashPassword($utilisateur, self::MOT_DE_PASSE));
        $utilisateur->setFirstConnexion(false);

        $this->entityManager->persist($utilisateur);
        $this->entityManager->flush();

        self::assertNotNull($utilisateur->getId(), 'Précondition : l\'utilisateur jetable doit avoir été réellement persisté.');

        return $utilisateur;
    }
}
