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

final class BonLivraisonListeControllerTest extends WebTestCase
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

    public function testLaListeAfficheUnBlAvecSesColonnes(): void
    {
        $admin = $this->creerUtilisateurJetable('admin-liste-bl', ['ROLE_ADMIN']);
        $this->client->loginUser($admin);

        $client = $this->creerClientJetable();
        $produit = $this->creerProduitJetable();
        $bl = $this->creerBlAlcJetable($client, $produit, 5, 'FACT-TEST-01');

        // Filtre de date scopé sur la date de livraison des BL jetables
        // (`creerBlAlcJetable()`, `2020-06-16`) : la base de test contient
        // un volume réaliste de bons de livraison réels bien plus récents,
        // qui domineraient sinon la première page (tri par date de
        // livraison décroissante côté repository, Task 1).
        $this->client->request('GET', '/bons-livraison', ['date_debut' => '2020-06-16', 'date_fin' => '2020-06-16']);

        self::assertResponseIsSuccessful();
        $contenu = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString($bl->getNumBonLivraison(), $contenu);
        self::assertStringContainsString('FACT-TEST-01', $contenu);
        self::assertStringContainsString($client->getNom(), $contenu);
    }

    public function testLeBoutonMajFactureEstPresentSiFactureAbsenteEtAbsentSiRenseignee(): void
    {
        $admin = $this->creerUtilisateurJetable('admin-liste-bl-facture', ['ROLE_ADMIN']);
        $this->client->loginUser($admin);

        $client = $this->creerClientJetable();
        $produit = $this->creerProduitJetable();
        $blSansFacture = $this->creerBlAlcJetable($client, $produit, 5, null);
        $blAvecFacture = $this->creerBlAlcJetable($client, $produit, 5, 'FACT-DEJA-LA');

        // Même filtre de date que le test précédent — même raison.
        $this->client->request('GET', '/bons-livraison', ['date_debut' => '2020-06-16', 'date_fin' => '2020-06-16']);

        self::assertResponseIsSuccessful();
        $crawler = $this->client->getCrawler();

        $lienSansFacture = $crawler->filter(sprintf('a[href*="/bons-livraison/%s/facture"]', $blSansFacture->getIdBonLivraison()));
        self::assertGreaterThan(0, $lienSansFacture->count(), 'Le lien de mise à jour de facture doit exister quand NumFacture est absent.');

        $lienAvecFacture = $crawler->filter(sprintf('a[href*="/bons-livraison/%s/facture"]', $blAvecFacture->getIdBonLivraison()));
        self::assertCount(0, $lienAvecFacture, 'Aucun lien cliquable de mise à jour de facture quand NumFacture est déjà renseigné.');
    }

    public function testUnMagasinierAuthentifieAccedeALaListe(): void
    {
        $magasinier = $this->creerUtilisateurJetable('magasinier-liste-bl', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $this->client->request('GET', '/bons-livraison');

        self::assertResponseIsSuccessful();
    }

    private function creerClientJetable(): Client
    {
        $client = new Client();
        $client->setNom('Client test écran liste BL '.substr(uniqid(), -8));
        $this->entityManager->persist($client);
        $this->entityManager->flush();

        return $client;
    }

    private function creerProduitJetable(): Produit
    {
        $creerProduitUseCase = static::getContainer()->get(CreerModifierProduitUseCase::class);

        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('LSBL%s%02d', substr(uniqid(), -8), $this->compteur++),
            libelle: 'Produit test écran liste BL',
            description: null,
            idMagasin: $this->magasin1->getIdMagasin(),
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
