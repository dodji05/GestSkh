<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerCommandeCommande;
use App\Application\Command\CreerModifierProduitCommande;
use App\Application\Command\LigneBonLivraisonCommande;
use App\Application\Command\LigneCommandeCommande;
use App\Application\Command\LigneEntreeStockCommande;
use App\Application\Command\LigneLivraisonSansBonCommandeCommande;
use App\Application\Command\LigneVenteDirecteCommande;
use App\Application\Command\SaisirEntreeStockCommande;
use App\Application\Command\ValiderBonLivraisonCommande;
use App\Application\Command\ValiderLivraisonSansBonCommandeCommande;
use App\Application\Command\ValiderVenteDirecteCommande;
use App\Application\UseCase\CreerCommandeUseCase;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Application\UseCase\SaisirEntreeStockUseCase;
use App\Application\UseCase\ValiderBonLivraisonUseCase;
use App\Application\UseCase\ValiderLivraisonSansBonCommandeUseCase;
use App\Application\UseCase\ValiderVenteDirecteUseCase;
use App\Domain\Entity\BonLivraison;
use App\Domain\Entity\Client;
use App\Domain\Entity\Commande;
use App\Domain\Entity\Fournisseur;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Spec 2026-08-27-ecran-resume-bl-design.md §2/§6 — test HTTP réel de
 * `BonLivraisonController::resume()` et des redirections post-validation
 * des 3 workflows de vente.
 */
final class BonLivraisonResumeControllerTest extends WebTestCase
{
    private const MOT_DE_PASSE = 'Provisoire-2026-Xk!';

    private KernelBrowser $client;

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private UserPasswordHasherInterface $passwordHasher;

    private CreerCommandeUseCase $creerCommandeUseCase;

    private CreerModifierProduitUseCase $creerProduitUseCase;

    private SaisirEntreeStockUseCase $saisirEntreeStockUseCase;

    private ValiderBonLivraisonUseCase $validerBonLivraisonUseCase;

    private ValiderVenteDirecteUseCase $validerVenteDirecteUseCase;

    private ValiderLivraisonSansBonCommandeUseCase $validerLivraisonSansBonCommandeUseCase;

    private Magasin $magasin1;

    private Magasin $magasin2;

    private Client $client_;

    private Fournisseur $fournisseur;

    private int $compteur = 0;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->passwordHasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        $this->creerCommandeUseCase = self::getContainer()->get(CreerCommandeUseCase::class);
        $this->creerProduitUseCase = self::getContainer()->get(CreerModifierProduitUseCase::class);
        $this->saisirEntreeStockUseCase = self::getContainer()->get(SaisirEntreeStockUseCase::class);
        $this->validerBonLivraisonUseCase = self::getContainer()->get(ValiderBonLivraisonUseCase::class);
        $this->validerVenteDirecteUseCase = self::getContainer()->get(ValiderVenteDirecteUseCase::class);
        $this->validerLivraisonSansBonCommandeUseCase = self::getContainer()->get(ValiderLivraisonSansBonCommandeUseCase::class);

        $this->connection->beginTransaction();

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        $magasin2 = $this->entityManager->getRepository(Magasin::class)->find('2');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        self::assertInstanceOf(Magasin::class, $magasin2, 'Précondition : le magasin 2 doit exister.');
        $this->magasin1 = $magasin1;
        $this->magasin2 = $magasin2;

        $client = new Client();
        $client->setNom('Client HTTP résumé BL '.substr(uniqid(), -8));
        $this->entityManager->persist($client);
        $this->entityManager->flush();
        $this->client_ = $client;

        $fournisseur = new Fournisseur();
        $fournisseur->setNomFournisseur('Fournisseur HTTP résumé BL '.substr(uniqid(), -8));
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

    public function testValiderUnBlCas1RedirigeVersLeResumeEtLAfficheAvecLesBonsBoutons(): void
    {
        $magasinier = $this->creerUtilisateurJetable('resume-cas1', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 10);
        $commande = $this->creerCommandeJetable($produit, 5);

        $crawler = $this->client->request('GET', sprintf('/commandes/%s/preparer-bl', $commande->getIdCommande()));
        self::assertResponseIsSuccessful();
        $csrfToken = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', sprintf('/commandes/%s/preparer-bl', $commande->getIdCommande()), [
            'num_bon_livraison' => $this->numeroJetable('BL'),
            'date_livraison' => '2026-02-01',
            'lignes' => [0 => ['id_produit' => (string) $produit->getIdProduit(), 'quantite' => '5']],
            '_csrf_token' => $csrfToken,
        ]);

        self::assertTrue($this->client->getResponse()->isRedirect(), 'La validation doit rediriger.');
        $location = $this->client->getResponse()->headers->get('Location');
        self::assertNotNull($location);
        self::assertStringContainsString('/resume', $location, 'Cas 1 doit désormais rediriger vers l\'écran de résumé.');

        $crawler = $this->client->request('GET', $location);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->selectLink('Modifier'));
        self::assertCount(1, $crawler->selectLink('Supprimer'));
        self::assertCount(1, $crawler->selectLink('Nouveau'));
    }

    public function testValiderUneVenteDirecteRedirigeVersLeResumeAvecLeBoutonNouveauVersVenteDirecte(): void
    {
        $magasinier = $this->creerUtilisateurJetable('resume-cas3', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 10);

        $crawler = $this->client->request('GET', '/vente-directe/nouveau');
        self::assertResponseIsSuccessful();
        $csrfToken = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', '/vente-directe/nouveau', [
            'id_client' => $this->client_->getIdClient(),
            'num_bon_livraison' => $this->numeroJetable('BLVD'),
            'date_livraison' => '2026-02-01',
            'lignes' => [0 => ['id_produit' => (string) $produit->getIdProduit(), 'quantite' => '5']],
            '_csrf_token' => $csrfToken,
        ]);

        self::assertTrue($this->client->getResponse()->isRedirect());
        $location = $this->client->getResponse()->headers->get('Location');
        self::assertNotNull($location);
        self::assertStringContainsString('/resume', $location);

        $crawler = $this->client->request('GET', $location);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->selectLink('Nouveau'));
        self::assertSame('/vente-directe/nouveau', parse_url((string) $crawler->selectLink('Nouveau')->link()->getUri(), \PHP_URL_PATH));
    }

    public function testValiderUneLivraisonSansBcRedirigeVersLeResumeAvecLeBoutonNouveauVersLivraisonSansBc(): void
    {
        $magasinier = $this->creerUtilisateurJetable('resume-cas2', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 10);

        $crawler = $this->client->request('GET', '/livraison-sans-bc/nouveau');
        self::assertResponseIsSuccessful();
        $csrfToken = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', '/livraison-sans-bc/nouveau', [
            'id_client' => $this->client_->getIdClient(),
            'num_bon_livraison' => $this->numeroJetable('BLSBC'),
            'date_livraison' => '2026-02-01',
            'lignes' => [0 => ['id_produit' => (string) $produit->getIdProduit(), 'quantite' => '5']],
            '_csrf_token' => $csrfToken,
        ]);

        self::assertTrue($this->client->getResponse()->isRedirect());
        $location = $this->client->getResponse()->headers->get('Location');
        self::assertNotNull($location);
        self::assertStringContainsString('/resume', $location);

        $crawler = $this->client->request('GET', $location);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->selectLink('Nouveau'));
        self::assertSame('/livraison-sans-bc/nouveau', parse_url((string) $crawler->selectLink('Nouveau')->link()->getUri(), \PHP_URL_PATH));
    }

    public function testUnUtilisateurHorsPerimetreRecoit404SurLeResume(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 10);
        $bonLivraison = $this->validerVenteDirecteJetable($produit, 5);

        $magasinierAutreMagasin = $this->creerUtilisateurJetable('resume-hors-perim', ['ROLE_MAGASINIER']);
        $magasinierAutreMagasin->setMagasin($this->magasin2);
        $this->entityManager->flush();
        $this->client->loginUser($magasinierAutreMagasin);

        $this->client->request('GET', sprintf('/bons-livraison/%s/resume', $bonLivraison->getIdBonLivraison()));
        self::assertResponseStatusCodeSame(404, 'Un utilisateur hors périmètre ne doit voir aucun résumé (404, pas 403).');
    }

    public function testUnUtilisateurNonAuthentifieEstRefuseSurLeResume(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 10);
        $bonLivraison = $this->validerVenteDirecteJetable($produit, 5);

        $this->client->request('GET', sprintf('/bons-livraison/%s/resume', $bonLivraison->getIdBonLivraison()));
        self::assertResponseRedirects();
    }

    private function creerCommandeJetable(Produit $produit, int $quantite): Commande
    {
        $commande = new CreerCommandeCommande(
            idClient: $this->client_->getIdClient(),
            idMagasin: null,
            commun: false,
            dateCommande: new \DateTimeImmutable('2026-02-01'),
            numeroBonCommande: $this->numeroJetable('BC'),
            lignes: [new LigneCommandeCommande(idProduit: (string) $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        return $this->creerCommandeUseCase->execute($commande, 'testeur.resume')->commande;
    }

    private function validerVenteDirecteJetable(Produit $produit, int $quantite): BonLivraison
    {
        $donnees = new ValiderVenteDirecteCommande(
            numFacture: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idClient: $this->client_->getIdClient(),
            commun: false,
            numBonLivraison: $this->numeroJetable('BLVD'),
            lignes: [new LigneVenteDirecteCommande(idProduit: (string) $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        return $this->validerVenteDirecteUseCase->execute($donnees, 'testeur.resume')->bonLivraison;
    }

    private function approvisionnerJetable(Produit $produit, int $quantite): void
    {
        $commande = new SaisirEntreeStockCommande(
            idMagasin: (string) $produit->getMagasin()?->getIdMagasin(),
            idFournisseur: $this->fournisseur->getIdFournisseur(),
            refLivraison: $this->numeroJetable('APP'),
            dateAppro: new \DateTimeImmutable('2026-01-01'),
            lignes: [new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        $this->saisirEntreeStockUseCase->execute($commande, 'testeur.resume');
    }

    private function creerProduitJetable(Magasin $magasin): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: $this->numeroJetable('RESP'),
            libelle: 'Produit HTTP résumé BL',
            description: null,
            idMagasin: $magasin->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.resume')->produit;
    }

    /**
     * @param list<string> $roles
     */
    private function creerUtilisateurJetable(string $prefixe, array $roles): User
    {
        $utilisateur = new User();
        $utilisateur->setEmail(sprintf('resume.%s.%s@t.test', $prefixe, substr(uniqid(), -8)));
        $utilisateur->setRoles($roles);
        $utilisateur->setPassword($this->passwordHasher->hashPassword($utilisateur, self::MOT_DE_PASSE));
        $utilisateur->setFirstConnexion(false);

        $this->entityManager->persist($utilisateur);
        $this->entityManager->flush();

        self::assertNotNull($utilisateur->getId(), 'Précondition : l\'utilisateur jetable doit avoir été réellement persisté.');

        return $utilisateur;
    }

    private function numeroJetable(string $prefixe): string
    {
        return sprintf('%s-RES%s%02d', $prefixe, substr(uniqid(), -10), $this->compteur++);
    }
}
