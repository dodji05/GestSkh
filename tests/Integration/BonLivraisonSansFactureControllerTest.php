<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerCommandeCommande;
use App\Application\Command\CreerModifierProduitCommande;
use App\Application\Command\LigneBonLivraisonCommande;
use App\Application\Command\LigneCommandeCommande;
use App\Application\Command\LigneEntreeStockCommande;
use App\Application\Command\SaisirEntreeStockCommande;
use App\Application\Command\ValiderBonLivraisonCommande;
use App\Application\UseCase\CreerCommandeUseCase;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Application\UseCase\SaisirEntreeStockUseCase;
use App\Application\UseCase\ValiderBonLivraisonUseCase;
use App\Domain\Entity\BonLivraison;
use App\Domain\Entity\Client;
use App\Domain\Entity\Fournisseur;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class BonLivraisonSansFactureControllerTest extends WebTestCase
{
    private const MOT_DE_PASSE = 'Provisoire-2026-Xk!';

    private KernelBrowser $client;

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private UserPasswordHasherInterface $passwordHasher;

    private Magasin $magasin1;

    private Fournisseur $fournisseur;

    private int $compteur = 0;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->passwordHasher = self::getContainer()->get(UserPasswordHasherInterface::class);

        $this->connection->beginTransaction();

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        $this->magasin1 = $magasin1;

        $fournisseur = new Fournisseur();
        $fournisseur->setNomFournisseur('Fournisseur test écran liste BL '.substr(uniqid(), -8));
        $this->entityManager->persist($fournisseur);
        $this->entityManager->flush();
        $this->fournisseur = $fournisseur;
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    private const URL = '/bons-livraison/sans-facture';

    private const PERIODE = ['date_debut' => '2020-06-16', 'date_fin' => '2020-06-16'];

    public function testLaListeNAfficheQueLesBlSansFacture(): void
    {
        $this->client->loginUser($this->creerUtilisateurJetable('admin-sf', ['ROLE_ADMIN']));
        $client = $this->creerClientJetable();
        $produit = $this->creerProduitJetable();
        $blAvec = $this->creerBlAlcJetable($client, $produit, 2, 'FACT-SF-01');
        $blSans = $this->creerBlAlcJetable($client, $produit, 2, null);
        $blProforma = $this->creerBlAlcJetable($client, $produit, 2, null);
        $blProforma->setNumProforma('PRO-SF-01');
        $this->entityManager->flush();

        $this->client->request('GET', self::URL, self::PERIODE);

        self::assertResponseIsSuccessful();
        $contenu = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString($blAvec->getNumBonLivraison(), $contenu);
        self::assertStringContainsString($blSans->getNumBonLivraison(), $contenu);
        self::assertStringContainsString($blProforma->getNumBonLivraison(), $contenu);
    }

    public function testFiltreClientEtProduit(): void
    {
        $this->client->loginUser($this->creerUtilisateurJetable('admin-sf-filtre', ['ROLE_ADMIN']));
        $clientA = $this->creerClientJetable();
        $clientB = $this->creerClientJetable();
        $produitA = $this->creerProduitJetable();
        $produitB = $this->creerProduitJetable();
        $blA = $this->creerBlAlcJetable($clientA, $produitA, 2, null);
        $blB = $this->creerBlAlcJetable($clientB, $produitB, 2, null);

        $this->client->request('GET', self::URL, self::PERIODE + ['client' => (string) $clientA->getIdClient()]);
        $contenu = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString($blA->getNumBonLivraison(), $contenu);
        self::assertStringNotContainsString($blB->getNumBonLivraison(), $contenu);

        $this->client->request('GET', self::URL, self::PERIODE + ['produit' => $produitB->getReference()]);
        $contenu = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString($blB->getNumBonLivraison(), $contenu);
        self::assertStringNotContainsString($blA->getNumBonLivraison(), $contenu);
    }

    public function testUnMagasinierAccedeEtNeVoitPasLesBlDUnAutreMagasin(): void
    {
        $magasin2 = $this->entityManager->getRepository(Magasin::class)->find('2');
        self::assertInstanceOf(Magasin::class, $magasin2);

        $client = $this->creerClientJetable();
        $blMagasin1 = $this->creerBlAlcJetable($client, $this->creerProduitJetable(), 2, null);
        $blMagasin2 = $this->creerBlAlcJetable($client, $this->creerProduitJetable($magasin2), 2, null);

        $magasinier = $this->creerUtilisateurJetable('magasinier-sf', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $this->client->request('GET', self::URL, self::PERIODE);

        self::assertResponseIsSuccessful();
        $contenu = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString($blMagasin1->getNumBonLivraison(), $contenu);
        self::assertStringNotContainsString($blMagasin2->getNumBonLivraison(), $contenu);
    }

    public function testUnClientInconnuOuNonNumeriqueDansLUrlNeProduitPasD500(): void
    {
        $this->client->loginUser($this->creerUtilisateurJetable('admin-sf-url', ['ROLE_ADMIN']));

        $this->client->request('GET', self::URL, self::PERIODE + ['client' => 'abc']);
        self::assertResponseIsSuccessful();

        $this->client->request('GET', self::URL, self::PERIODE + ['client' => '99999999']);
        self::assertResponseIsSuccessful();
    }

    public function testLeMenuContientLeLienBlSansFacture(): void
    {
        $this->client->loginUser($this->creerUtilisateurJetable('admin-sf-menu', ['ROLE_ADMIN']));

        $this->client->request('GET', '/bons-livraison', self::PERIODE);

        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, $this->client->getCrawler()->filter('a[href$="/bons-livraison/sans-facture"]')->count());
    }

    public function testUtilisateurNonAuthentifieEstRedirigeVersLaConnexion(): void
    {
        $this->client->request('GET', self::URL);

        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $this->client->getResponse()->headers->get('Location'));
    }

    private function creerClientJetable(): Client
    {
        $client = new Client();
        $client->setNom('Client test écran liste BL '.substr(uniqid(), -8));
        $this->entityManager->persist($client);
        $this->entityManager->flush();

        return $client;
    }

    private function creerProduitJetable(?Magasin $magasin = null): Produit
    {
        $creerProduitUseCase = static::getContainer()->get(CreerModifierProduitUseCase::class);

        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('LSBL%s%02d', substr(uniqid(), -8), $this->compteur++),
            libelle: 'Produit test écran liste BL',
            description: null,
            idMagasin: ($magasin ?? $this->magasin1)->getIdMagasin(),
        );

        return $creerProduitUseCase->execute(null, $commande, 'testeur.ecran-liste-bl')->produit;
    }

    private function approvisionnerJetable(Produit $produit, int $quantite): void
    {
        $saisirEntreeStockUseCase = static::getContainer()->get(SaisirEntreeStockUseCase::class);

        $commande = new SaisirEntreeStockCommande(
            idMagasin: $produit->getMagasin()?->getIdMagasin(),
            idFournisseur: $this->fournisseur->getIdFournisseur(),
            refLivraison: sprintf('APP-LSBL-%s%02d', substr(uniqid(), -8), $this->compteur++),
            dateAppro: new \DateTimeImmutable('2020-01-01'),
            lignes: [new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        $saisirEntreeStockUseCase->execute($commande, 'testeur.ecran-liste-bl');
    }

    private function creerBlAlcJetable(Client $client, Produit $produit, int $quantite, ?string $numFacture): BonLivraison
    {
        $creerCommandeUseCase = static::getContainer()->get(CreerCommandeUseCase::class);
        $validerBonLivraisonUseCase = static::getContainer()->get(ValiderBonLivraisonUseCase::class);

        $this->approvisionnerJetable($produit, $quantite);

        $commandeCommande = new CreerCommandeCommande(
            idClient: $client->getIdClient(),
            idMagasin: null,
            commun: false,
            dateCommande: new \DateTimeImmutable('2020-06-15'),
            numeroBonCommande: sprintf('BC-LSBL-%s%02d', substr(uniqid(), -8), $this->compteur++),
            lignes: [new LigneCommandeCommande(idProduit: (string) $produit->getIdProduit(), quantite: (string) $quantite)],
        );
        $commande = $creerCommandeUseCase->execute($commandeCommande, 'testeur.ecran-liste-bl')->commande;

        $donnees = new ValiderBonLivraisonCommande(
            numFacture: $numFacture,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2020-06-16'),
            idCommande: $commande->getIdCommande(),
            numBonLivraison: sprintf('BL-LSBL-%s%02d', substr(uniqid(), -8), $this->compteur++),
            lignes: [new LigneBonLivraisonCommande(idProduit: (string) $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        return $validerBonLivraisonUseCase->execute($commande, $donnees, 'testeur.ecran-liste-bl')->bonLivraison;
    }

    private function creerUtilisateurJetable(string $prefixe, array $roles): User
    {
        $utilisateur = new User();
        $utilisateur->setEmail(sprintf('t.%s.%s@t.test', $prefixe, substr(uniqid(), -8)));
        $utilisateur->setRoles($roles);
        $utilisateur->setPassword($this->passwordHasher->hashPassword($utilisateur, self::MOT_DE_PASSE));
        $utilisateur->setFirstConnexion(false);

        $this->entityManager->persist($utilisateur);
        $this->entityManager->flush();

        self::assertNotNull($utilisateur->getId(), 'Précondition : l\'utilisateur jetable doit avoir été réellement persisté.');

        return $utilisateur;
    }
}
