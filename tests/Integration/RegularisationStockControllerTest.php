<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerModifierProduitCommande;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Régularisation manuelle du stock (demande du porteur de projet,
 * 2026-12-15) : `Permission::REGULARISER_STOCK`, admin seul.
 *
 * Même patron d'isolation que `EntreeStockControllerTest` :
 * `disableReboot()` + rollback en `tearDown()` (`MouvementStock` immuable).
 */
final class RegularisationStockControllerTest extends WebTestCase
{
    private const MOT_DE_PASSE = 'Provisoire-2026-Xk!';

    private KernelBrowser $client;

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private UserPasswordHasherInterface $passwordHasher;

    private CreerModifierProduitUseCase $creerProduitUseCase;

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
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testUneSecretaireNaPasAccesALEcranDeRegularisation(): void
    {
        $secretaire = $this->creerUtilisateurJetable('secretaire', ['ROLE_SECRETAIRE']);
        $this->client->loginUser($secretaire);

        $this->client->request('GET', '/stock/regularisation');

        self::assertResponseStatusCodeSame(403);
    }

    public function testUnMagasinierNaPasAccesALEcranDeRegularisation(): void
    {
        $magasinier = $this->creerUtilisateurJetable('magasinier', ['ROLE_MAGASINIER']);
        $this->client->loginUser($magasinier);

        $this->client->request('GET', '/stock/regularisation');

        self::assertResponseStatusCodeSame(403);
    }

    public function testUnAdminRegulariseLeStockALaHausseEtLecartEstJuste(): void
    {
        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');

        $admin = $this->creerUtilisateurJetable('admin-hausse', ['ROLE_ADMIN']);
        $this->client->loginUser($admin);

        $produit = $this->creerProduitJetable($magasin1);

        $crawler = $this->client->request('GET', '/stock/regularisation', ['id_produit' => $produit->getIdProduit()]);
        self::assertResponseIsSuccessful();

        $token = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', '/stock/regularisation', [
            '_csrf_token' => $token,
            'id_produit' => $produit->getIdProduit(),
            'nouvelle_quantite' => '25',
            'motif' => 'Comptage physique du 15/12/2026',
        ]);

        self::assertResponseRedirects('/stock/regularisation');

        $quantite = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame('25', (string) $quantite, 'Le stock doit refléter directement la NOUVELLE quantité saisie (produit créé à 0).');

        $mouvement = $this->connection->fetchAssociative(
            'SELECT Sens, Quantité, StockAvant, StockAprès, TypeMouvement, Commentaire FROM MouvementStock WHERE IDProduit = ? ORDER BY IDMouvement DESC LIMIT 1',
            [$produit->getIdProduit()],
        );
        self::assertNotFalse($mouvement, 'Un MouvementStock doit avoir été créé.');
        self::assertSame('E', $mouvement['Sens']);
        self::assertSame('25', (string) $mouvement['Quantité']);
        self::assertSame('0', (string) $mouvement['StockAvant']);
        self::assertSame('25', (string) $mouvement['StockAprès']);
        self::assertSame('REGULARISATION_STOCK', $mouvement['TypeMouvement']);
        self::assertSame('Comptage physique du 15/12/2026', $mouvement['Commentaire']);
    }

    public function testUneRegularisationSansMotifEstRefusee(): void
    {
        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');

        $admin = $this->creerUtilisateurJetable('admin-sans-motif', ['ROLE_ADMIN']);
        $this->client->loginUser($admin);

        $produit = $this->creerProduitJetable($magasin1);

        $crawler = $this->client->request('GET', '/stock/regularisation', ['id_produit' => $produit->getIdProduit()]);
        $token = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        $crawler = $this->client->request('POST', '/stock/regularisation', [
            '_csrf_token' => $token,
            'id_produit' => $produit->getIdProduit(),
            'nouvelle_quantite' => '10',
            'motif' => '',
        ]);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('motif', $crawler->filter('.alert-danger')->text());

        $quantite = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame('0', (string) $quantite, 'Le stock (créé à 0 par RG-REF-05) ne doit pas avoir été modifié si le motif est refusé.');
    }

    public function testUneRegularisationVersLaMemeQuantiteEstRefusee(): void
    {
        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');

        $admin = $this->creerUtilisateurJetable('admin-sans-ecart', ['ROLE_ADMIN']);
        $this->client->loginUser($admin);

        $produit = $this->creerProduitJetable($magasin1);

        $crawler = $this->client->request('GET', '/stock/regularisation', ['id_produit' => $produit->getIdProduit()]);
        $token = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        // Produit créé à 0 (RG-REF-05) : régulariser vers 0 ne change rien.
        $crawler = $this->client->request('POST', '/stock/regularisation', [
            '_csrf_token' => $token,
            'id_produit' => $produit->getIdProduit(),
            'nouvelle_quantite' => '0',
            'motif' => 'Tentative sans écart',
        ]);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('rien à régulariser', $crawler->filter('.alert-danger')->text());
    }

    public function testLHistoriqueAfficheLaRegularisationEtLaFiltreParProduit(): void
    {
        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');

        $admin = $this->creerUtilisateurJetable('admin-historique', ['ROLE_ADMIN']);
        $this->client->loginUser($admin);

        $produitA = $this->creerProduitJetable($magasin1);
        $produitB = $this->creerProduitJetable($magasin1);

        foreach ([$produitA, $produitB] as $produit) {
            $crawler = $this->client->request('GET', '/stock/regularisation', ['id_produit' => $produit->getIdProduit()]);
            $token = $crawler->filter('input[name="_csrf_token"]')->attr('value');
            $this->client->request('POST', '/stock/regularisation', [
                '_csrf_token' => $token,
                'id_produit' => $produit->getIdProduit(),
                'nouvelle_quantite' => '7',
                'motif' => 'Test historique '.$produit->getIdProduit(),
            ]);
        }

        $crawler = $this->client->request('GET', '/stock/regularisations', ['id_produit' => $produitA->getIdProduit()]);
        self::assertResponseIsSuccessful();

        $texte = $crawler->filter('table')->last()->text();
        self::assertStringContainsString((string) $produitA->getReference(), $texte);
        self::assertStringNotContainsString((string) $produitB->getReference(), $texte);
    }

    private function creerProduitJetable(Magasin $magasin): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('TREG%s%02d', substr(uniqid(), -10), $this->compteur++),
            libelle: 'Produit jetable RegularisationStockControllerTest',
            description: null,
            idMagasin: $magasin->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.regularisation-stock')->produit;
    }

    private function creerUtilisateurJetable(string $prefixe, array $roles): User
    {
        $utilisateur = new User();
        $utilisateur->setEmail(sprintf('treg.%s.%s@t.test', $prefixe, substr(uniqid(), -8)));
        $utilisateur->setRoles($roles);
        $utilisateur->setPassword($this->passwordHasher->hashPassword($utilisateur, self::MOT_DE_PASSE));
        $utilisateur->setFirstConnexion(false);

        $this->entityManager->persist($utilisateur);
        $this->entityManager->flush();

        self::assertNotNull($utilisateur->getId(), 'Précondition : l\'utilisateur jetable doit avoir été réellement persisté.');

        return $utilisateur;
    }
}
