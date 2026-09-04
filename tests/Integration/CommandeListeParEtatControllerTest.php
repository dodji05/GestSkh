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

final class CommandeListeParEtatControllerTest extends WebTestCase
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

    private Magasin $magasin1;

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

        $this->connection->beginTransaction();

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        $this->magasin1 = $magasin1;

        $client = new Client();
        $client->setNom('Client HTTP état livraison '.substr(uniqid(), -8));
        $this->entityManager->persist($client);
        $this->entityManager->flush();
        $this->client_ = $client;

        $fournisseur = new Fournisseur();
        $fournisseur->setNomFournisseur('Fournisseur HTTP état livraison '.substr(uniqid(), -8));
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

    public function testLesQuatreRoutesSontAccessiblesAUnMagasinier(): void
    {
        $magasinier = $this->creerUtilisateurJetable('etl-acces', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        foreach (['/commandes/en-cours', '/commandes/partiellement-livrees', '/commandes/livrees', '/commandes/toutes'] as $chemin) {
            $this->client->request('GET', $chemin);
            self::assertResponseIsSuccessful(sprintf('%s doit être accessible à un magasinier.', $chemin));
        }
    }

    public function testCommandeEnCoursNAfficheQueLesCommandesSansLivraison(): void
    {
        $magasinier = $this->creerUtilisateurJetable('etl-encours', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $produit = $this->creerProduitJetable();
        $this->approvisionnerJetable($produit, 20);

        $commandeEnCours = $this->creerCommandeAlcJetable($produit, 10, 'BC-ETL-ENCOURS');
        $commandeLivree = $this->creerCommandeAlcJetable($produit, 5, 'BC-ETL-LIVREE');
        $this->validerBLJetable($commandeLivree, $produit, 5);

        $crawler = $this->client->request('GET', '/commandes/en-cours');
        self::assertResponseIsSuccessful();
        $texte = $crawler->text();

        self::assertStringContainsString('BC-ETL-ENCOURS', $texte);
        self::assertStringNotContainsString('BC-ETL-LIVREE', $texte);
    }

    public function testCommandePartiellementLivreeProposeCompleterLaLivraisonPasModifier(): void
    {
        $magasinier = $this->creerUtilisateurJetable('etl-partiel', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $produit = $this->creerProduitJetable();
        $this->approvisionnerJetable($produit, 20);

        $commande = $this->creerCommandeAlcJetable($produit, 10, 'BC-ETL-PARTIEL');
        $this->validerBLJetable($commande, $produit, 4);

        $crawler = $this->client->request('GET', '/commandes/partiellement-livrees');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('BC-ETL-PARTIEL', $crawler->text());

        self::assertGreaterThan(
            0,
            $crawler->filter('a.skh-icon-btn[data-tooltip="Compléter la livraison"]')->count(),
            'Le lien "Compléter la livraison" doit être présent.',
        );
        self::assertSame(0, $crawler->filter('a.skh-icon-btn[data-tooltip="Modifier"]')->count(), 'Aucun lien "Modifier" pour une commande partiellement livrée.');
    }

    public function testCommandeEntierementLivreeNeProposeNiCreerBlNiModifier(): void
    {
        $magasinier = $this->creerUtilisateurJetable('etl-livree', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $produit = $this->creerProduitJetable();
        $this->approvisionnerJetable($produit, 20);

        $commande = $this->creerCommandeAlcJetable($produit, 5, 'BC-ETL-COMPLETE');
        $this->validerBLJetable($commande, $produit, 5);

        $crawler = $this->client->request('GET', '/commandes/livrees');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('BC-ETL-COMPLETE', $crawler->text());

        self::assertSame(0, $crawler->filter('a.skh-icon-btn[data-tooltip="Créer un BL"]')->count());
        self::assertSame(0, $crawler->filter('a.skh-icon-btn[data-tooltip="Compléter la livraison"]')->count());
        self::assertSame(0, $crawler->filter('a.skh-icon-btn[data-tooltip="Modifier"]')->count());
    }

    public function testFiltreDateExclutLesCommandesHorsPeriode(): void
    {
        $magasinier = $this->creerUtilisateurJetable('etl-date', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $produit = $this->creerProduitJetable();

        $this->creerCommandeAlcJetableADate($produit, new \DateTimeImmutable('2019-01-01'), 'BC-ETL-HORS-PERIODE');
        $this->creerCommandeAlcJetableADate($produit, new \DateTimeImmutable('2020-06-15'), 'BC-ETL-DANS-PERIODE');

        $crawler = $this->client->request('GET', '/commandes/toutes?date_debut=2020-06-01&date_fin=2020-06-30');
        self::assertResponseIsSuccessful();
        $texte = $crawler->text();

        self::assertStringContainsString('BC-ETL-DANS-PERIODE', $texte);
        self::assertStringNotContainsString('BC-ETL-HORS-PERIODE', $texte);
    }

    /**
     * Finding Important #2 (revue finale) : le filtre par état s'applique
     * APRÈS le chargement de la page SQL (triée par date décroissante) —
     * une commande livrée plus ancienne que 50 commandes en cours peut donc
     * tomber sur une page 2, laissant la page 1 vide. Le message affiché
     * dans ce cas doit être différent de "Aucun bon de commande." (qui
     * laisserait croire qu'aucune commande livrée n'existe).
     */
    /**
     * CORRECTIF (04/09/2026, demande du porteur de projet — pagination
     * numérotée) : avant, `$limite`/`$offset` étaient appliqués aux
     * candidates AVANT le filtre par état — une commande livrée pouvait
     * donc se retrouver reléguée sur une "page suivante" fictive alors que
     * la page 1 affichait 0 résultat pour l'état demandé (voir l'historique
     * git de ce test, qui documentait ce symptôme comme comportement
     * attendu). Depuis le correctif, le filtre par état est appliqué AVANT
     * la pagination : une seule commande livrée, même entourée de 50
     * commandes en cours plus récentes, apparaît désormais directement en
     * page 1 de "commandes livrées".
     */
    public function testUneSeuleCommandeDansLEtatDemandeApparaitEnPage1MemeEntoureeDeBeaucoupDAutresEtats(): void
    {
        $magasinier = $this->creerUtilisateurJetable('etl-pagevide', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $produit = $this->creerProduitJetable();
        $this->approvisionnerJetable($produit, 100);

        // Commande livrée, datée AVANT les 50 commandes en cours ci-dessous
        // (tri par date décroissante : elle apparaît donc APRÈS elles dans
        // l'ordre du tri, sur les 51 candidates chargées).
        $commandeLivree = $this->creerCommandeAlcJetableADate($produit, new \DateTimeImmutable('2020-06-01'), 'BC-ETL-PAGEVIDE-LIVREE', 1);
        $this->validerBLJetable($commandeLivree, $produit, 1);

        for ($i = 0; $i < 50; ++$i) {
            $this->creerCommandeAlcJetableADate($produit, new \DateTimeImmutable('2020-06-15'), 'BC-ETL-PAGEVIDE-ENCOURS-'.$i, 1);
        }

        // Fenêtre de dates restreinte à ce jeu de données jetable, pour
        // isoler le scénario des commandes déjà présentes en base (fixtures
        // partagées avec d'autres tests d'intégration).
        $fenetre = 'date_debut=2020-06-01&date_fin=2020-06-15';

        $crawlerPage1 = $this->client->request('GET', '/commandes/livrees?'.$fenetre);
        self::assertResponseIsSuccessful();

        self::assertStringContainsString('BC-ETL-PAGEVIDE-LIVREE', $crawlerPage1->text());
    }

    private function creerProduitJetable(): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('ETLC%s%02d', substr(uniqid(), -8), $this->compteur++),
            libelle: 'Produit HTTP état livraison',
            description: null,
            idMagasin: $this->magasin1->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.etl-http')->produit;
    }

    private function approvisionnerJetable(Produit $produit, int $quantite): void
    {
        $commande = new SaisirEntreeStockCommande(
            idMagasin: (string) $produit->getMagasin()?->getIdMagasin(),
            idFournisseur: $this->fournisseur->getIdFournisseur(),
            refLivraison: sprintf('APPETL%s%02d', substr(uniqid(), -8), $this->compteur++),
            dateAppro: new \DateTimeImmutable('2020-01-01'),
            lignes: [new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        $this->saisirEntreeStockUseCase->execute($commande, 'testeur.etl-http');
    }

    private function creerCommandeAlcJetable(Produit $produit, int $quantite, string $numeroBonCommande): Commande
    {
        return $this->creerCommandeAlcJetableADate($produit, new \DateTimeImmutable('2020-06-15'), $numeroBonCommande, $quantite);
    }

    private function creerCommandeAlcJetableADate(Produit $produit, \DateTimeImmutable $date, string $numeroBonCommande, int $quantite = 10): Commande
    {
        $commande = new CreerCommandeCommande(
            idClient: $this->client_->getIdClient(),
            idMagasin: null,
            commun: false,
            dateCommande: $date,
            numeroBonCommande: $numeroBonCommande.'-'.substr(uniqid(), -6),
            lignes: [new LigneCommandeCommande(idProduit: (string) $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        return $this->creerCommandeUseCase->execute($commande, 'testeur.etl-http')->commande;
    }

    private function validerBLJetable(Commande $commande, Produit $produit, int $quantite): void
    {
        $donnees = new ValiderBonLivraisonCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2020-06-16'),
            idCommande: $commande->getIdCommande(),
            numBonLivraison: sprintf('BL-ETL-%s%02d', substr(uniqid(), -8), $this->compteur++),
            lignes: [new LigneBonLivraisonCommande(idProduit: (string) $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        $this->validerBonLivraisonUseCase->execute($commande, $donnees, 'testeur.etl-http');
    }

    /**
     * @param list<string> $roles
     */
    private function creerUtilisateurJetable(string $prefixe, array $roles): User
    {
        $utilisateur = new User();
        $utilisateur->setEmail(sprintf('etlhttp.%s.%s@t.test', $prefixe, substr(uniqid(), -8)));
        $utilisateur->setRoles($roles);
        $utilisateur->setPassword($this->passwordHasher->hashPassword($utilisateur, self::MOT_DE_PASSE));
        $utilisateur->setFirstConnexion(false);

        $this->entityManager->persist($utilisateur);
        $this->entityManager->flush();

        self::assertNotNull($utilisateur->getId());

        return $utilisateur;
    }
}
