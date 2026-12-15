<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerCommandeCommande;
use App\Application\Command\CreerModifierProduitCommande;
use App\Application\Command\LigneBonLivraisonCommande;
use App\Application\Command\LigneCommandeCommande;
use App\Application\Command\LigneEntreeStockCommande;
use App\Application\Command\LigneLivraisonSansBonCommandeCommande;
use App\Application\Command\SaisirEntreeStockCommande;
use App\Application\Command\ValiderBonLivraisonCommande;
use App\Application\Command\ValiderLivraisonSansBonCommandeCommande;
use App\Application\UseCase\CreerCommandeUseCase;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Application\UseCase\SaisirEntreeStockUseCase;
use App\Application\UseCase\ValiderBonLivraisonUseCase;
use App\Application\UseCase\ValiderLivraisonSansBonCommandeUseCase;
use App\Domain\Entity\BonLivraison;
use App\Domain\Entity\Client;
use App\Domain\Entity\Commande;
use App\Domain\Entity\Fournisseur;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Service\PerimetreMagasin;
use App\Infrastructure\Repository\BonLivraisonRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class BonLivraisonRepositoryListeTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private BonLivraisonRepository $bonLivraisonRepository;

    private CreerCommandeUseCase $creerCommandeUseCase;

    private CreerModifierProduitUseCase $creerProduitUseCase;

    private SaisirEntreeStockUseCase $saisirEntreeStockUseCase;

    private ValiderBonLivraisonUseCase $validerBonLivraisonUseCase;

    private ValiderLivraisonSansBonCommandeUseCase $validerLivraisonSansBonCommandeUseCase;

    private Magasin $magasin1;

    private Magasin $magasin2;

    private Client $client;

    private Fournisseur $fournisseur;

    private int $compteur = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->bonLivraisonRepository = self::getContainer()->get(BonLivraisonRepository::class);
        $this->creerCommandeUseCase = self::getContainer()->get(CreerCommandeUseCase::class);
        $this->creerProduitUseCase = self::getContainer()->get(CreerModifierProduitUseCase::class);
        $this->saisirEntreeStockUseCase = self::getContainer()->get(SaisirEntreeStockUseCase::class);
        $this->validerBonLivraisonUseCase = self::getContainer()->get(ValiderBonLivraisonUseCase::class);
        $this->validerLivraisonSansBonCommandeUseCase = self::getContainer()->get(ValiderLivraisonSansBonCommandeUseCase::class);

        $this->connection->beginTransaction();

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        $this->magasin1 = $magasin1;

        $magasin2 = $this->entityManager->getRepository(Magasin::class)->find('2');
        self::assertInstanceOf(Magasin::class, $magasin2, 'Précondition : le magasin 2 doit exister.');
        $this->magasin2 = $magasin2;

        $client = new Client();
        $client->setNom('Client test liste BL '.substr(uniqid(), -8));
        $this->entityManager->persist($client);
        $this->entityManager->flush();
        $this->client = $client;

        $fournisseur = new Fournisseur();
        $fournisseur->setNomFournisseur('Fournisseur test liste BL '.substr(uniqid(), -8));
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

    public function testUnBlDuMagasin1EstVisibleParUnMagasinierDuMagasin1MaisPasDuMagasin2(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 10);
        $bl = $this->creerBlAlcJetable($produit, 5);

        $perimetreMagasin1 = new PerimetreMagasin(estAdministrateur: false, idsMagasinsVisibles: [$this->magasin1->getIdMagasin()]);
        $resultatMagasin1 = $this->bonLivraisonRepository->listerTousVisiblesPar($perimetreMagasin1, null, null);
        $idsMagasin1 = array_map(static fn (BonLivraison $b): ?string => $b->getIdBonLivraison(), $resultatMagasin1);
        self::assertContains($bl->getIdBonLivraison(), $idsMagasin1);

        $perimetreMagasin2 = new PerimetreMagasin(estAdministrateur: false, idsMagasinsVisibles: [$this->magasin2->getIdMagasin()]);
        $resultatMagasin2 = $this->bonLivraisonRepository->listerTousVisiblesPar($perimetreMagasin2, null, null);
        $idsMagasin2 = array_map(static fn (BonLivraison $b): ?string => $b->getIdBonLivraison(), $resultatMagasin2);
        self::assertNotContains($bl->getIdBonLivraison(), $idsMagasin2);
    }

    public function testUnAdministrateurVoitLesBlDesDeuxMagasins(): void
    {
        $produit1 = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit1, 10);
        $bl1 = $this->creerBlAlcJetable($produit1, 5);
        $produit2 = $this->creerProduitJetable($this->magasin2);
        $this->approvisionnerJetable($produit2, 10);
        $bl2 = $this->creerBlSbcJetable($produit2, 3);

        $perimetreAdmin = new PerimetreMagasin(estAdministrateur: true, idsMagasinsVisibles: []);
        $resultat = $this->bonLivraisonRepository->listerTousVisiblesPar($perimetreAdmin, null, null);
        $ids = array_map(static fn (BonLivraison $b): ?string => $b->getIdBonLivraison(), $resultat);

        self::assertContains($bl1->getIdBonLivraison(), $ids);
        self::assertContains($bl2->getIdBonLivraison(), $ids);
    }

    public function testFiltreDateBornesIncluses(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 30);
        $blAvant = $this->creerBlAlcJetableADate($produit, new \DateTimeImmutable('2020-01-01'), 5);
        $blDansLaPeriode = $this->creerBlAlcJetableADate($produit, new \DateTimeImmutable('2020-06-15'), 5);
        $blApres = $this->creerBlAlcJetableADate($produit, new \DateTimeImmutable('2020-12-31'), 5);

        $perimetreAdmin = new PerimetreMagasin(estAdministrateur: true, idsMagasinsVisibles: []);
        $resultat = $this->bonLivraisonRepository->listerTousVisiblesPar(
            $perimetreAdmin,
            new \DateTimeImmutable('2020-06-01 00:00:00'),
            new \DateTimeImmutable('2020-06-30 23:59:59'),
        );

        $ids = array_map(static fn (BonLivraison $b): ?string => $b->getIdBonLivraison(), $resultat);
        self::assertContains($blDansLaPeriode->getIdBonLivraison(), $ids);
        self::assertNotContains($blAvant->getIdBonLivraison(), $ids);
        self::assertNotContains($blApres->getIdBonLivraison(), $ids);
    }

    public function testLimiteEtOffsetPaginentEtLeClientEstChargeEnEager(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 20);
        $bl1 = $this->creerBlAlcJetableADate($produit, new \DateTimeImmutable('2099-03-01'), 5);
        $bl2 = $this->creerBlAlcJetableADate($produit, new \DateTimeImmutable('2099-03-02'), 5);

        $this->entityManager->clear();

        $perimetreAdmin = new PerimetreMagasin(estAdministrateur: true, idsMagasinsVisibles: []);
        $page1 = $this->bonLivraisonRepository->listerTousVisiblesPar($perimetreAdmin, null, null, limite: 1, offset: 0);

        self::assertCount(1, $page1);
        self::assertSame($bl2->getIdBonLivraison(), $page1[0]->getIdBonLivraison(), 'DESC : le plus récent (2099-03-02) en premier.');
        self::assertNotNull($page1[0]->getCommande());
        self::assertNotNull($page1[0]->getCommande()->getClient());
        self::assertSame($this->client->getNom(), $page1[0]->getCommande()->getClient()->getNom());
    }

    public function testUnBlCommunVisibleViaLignesAuMagasinierDuMagasinDeLaLigneMemeSiPasDelEntete(): void
    {
        // Cas commun ligne-à-ligne : un BL d'en-tête magasin 1, mais avec une
        // ligne pour un produit du magasin 2. Le magasinier du magasin 2 doit
        // voir le BL car au moins une LigneBL pointe vers son magasin.

        $produit1 = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit1, 10);

        $produit2 = $this->creerProduitJetable($this->magasin2);
        $this->approvisionnerJetable($produit2, 10);

        // Créer une commande commun avec lignes des deux magasins
        $commandeCommune = new CreerCommandeCommande(
            idClient: $this->client->getIdClient(),
            idMagasin: null,
            commun: true,
            dateCommande: new \DateTimeImmutable('2020-06-15'),
            numeroBonCommande: sprintf('BC-LBL-COMMUN-%s%02d', substr(uniqid(), -8), $this->compteur++),
            lignes: [
                new LigneCommandeCommande(idProduit: (string) $produit1->getIdProduit(), quantite: '5'),
                new LigneCommandeCommande(idProduit: (string) $produit2->getIdProduit(), quantite: '5'),
            ],
        );
        $commande = $this->creerCommandeUseCase->execute($commandeCommune, 'testeur.liste-bl')->commande;

        // La commande doit être commun et rattachée au magasin 1 (premier produit)
        self::assertTrue($commande->isCommun());
        self::assertSame($this->magasin1->getIdMagasin(), $commande->getIdMagasin());

        // Créer un BL à partir de cette commande
        $donnees = new ValiderBonLivraisonCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2020-06-15'),
            idCommande: $commande->getIdCommande(),
            numBonLivraison: sprintf('BL-COMMUN-LBL-%s%02d', substr(uniqid(), -8), $this->compteur++),
            lignes: [
                new LigneBonLivraisonCommande(idProduit: (string) $produit1->getIdProduit(), quantite: '5'),
                new LigneBonLivraisonCommande(idProduit: (string) $produit2->getIdProduit(), quantite: '5'),
            ],
        );
        $bl = $this->validerBonLivraisonUseCase->execute($commande, $donnees, 'testeur.liste-bl')->bonLivraison;

        // Le BL doit être commun et rattaché au magasin 1
        self::assertTrue($bl->isCommun());
        self::assertSame($this->magasin1->getIdMagasin(), $bl->getIdMagasin());

        // Magasinier du magasin 2 : doit voir le BL car il a une ligne magasin 2
        $perimetreMagasin2 = new PerimetreMagasin(estAdministrateur: false, idsMagasinsVisibles: [(string) $this->magasin2->getIdMagasin()]);
        $resultatMagasin2 = $this->bonLivraisonRepository->listerTousVisiblesPar($perimetreMagasin2, null, null);
        $idsMagasin2 = array_map(static fn (BonLivraison $b): ?string => $b->getIdBonLivraison(), $resultatMagasin2);
        self::assertContains($bl->getIdBonLivraison(), $idsMagasin2, 'BL commun visible au magasinier 2 car au moins une ligne est du magasin 2.');

        // Magasinier du magasin 1 : doit aussi voir le BL (c'est son magasin d'en-tête)
        $perimetreMagasin1 = new PerimetreMagasin(estAdministrateur: false, idsMagasinsVisibles: [(string) $this->magasin1->getIdMagasin()]);
        $resultatMagasin1 = $this->bonLivraisonRepository->listerTousVisiblesPar($perimetreMagasin1, null, null);
        $idsMagasin1 = array_map(static fn (BonLivraison $b): ?string => $b->getIdBonLivraison(), $resultatMagasin1);
        self::assertContains($bl->getIdBonLivraison(), $idsMagasin1, 'BL commun visible au magasinier 1 (magasin d\'en-tête).');
    }

    public function testSansFactureExclutLesBlAvecFactureEtInclutNullVideBlancEtProformaSeule(): void
    {
        $date = new \DateTimeImmutable('2098-05-05');
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 40);
        $blAvecFacture = $this->creerBlAlcJetableADate($produit, $date, 5);
        $blNull = $this->creerBlAlcJetableADate($produit, $date, 5);
        $blBlanc = $this->creerBlAlcJetableADate($produit, $date, 5);
        $blProforma = $this->creerBlAlcJetableADate($produit, $date, 5);
        $blAvecFacture->setNumFacture('F1');
        $blBlanc->setNumFacture('  ');
        $blProforma->setNumProforma('PRO-1');
        $this->entityManager->flush();

        $admin = new PerimetreMagasin(estAdministrateur: true, idsMagasinsVisibles: []);
        $debut = $date->setTime(0, 0);
        $fin = $date->setTime(23, 59, 59);
        $resultat = $this->bonLivraisonRepository->listerTousVisiblesPar($admin, $debut, $fin, sansFacture: true);
        $ids = array_map(static fn (BonLivraison $b): ?string => $b->getIdBonLivraison(), $resultat);

        self::assertNotContains($blAvecFacture->getIdBonLivraison(), $ids);
        self::assertContains($blNull->getIdBonLivraison(), $ids);
        self::assertContains($blBlanc->getIdBonLivraison(), $ids);
        self::assertContains($blProforma->getIdBonLivraison(), $ids);
        self::assertSame(
            count($resultat),
            $this->bonLivraisonRepository->compterVisiblesPar($admin, $debut, $fin, sansFacture: true),
        );
    }

    public function testFiltreClientNeRetourneQueLesBlDeCeClient(): void
    {
        $date = new \DateTimeImmutable('2098-05-06');
        $autreClient = new Client();
        $autreClient->setNom('Autre client test liste BL '.substr(uniqid(), -8));
        $this->entityManager->persist($autreClient);
        $this->entityManager->flush();

        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 20);
        $blClient = $this->creerBlAlcJetableADate($produit, $date, 5);
        $blAutre = $this->creerBlAlcJetableADate($produit, $date, 5, $autreClient);

        $admin = new PerimetreMagasin(estAdministrateur: true, idsMagasinsVisibles: []);
        $debut = $date->setTime(0, 0);
        $fin = $date->setTime(23, 59, 59);
        $resultat = $this->bonLivraisonRepository->listerTousVisiblesPar($admin, $debut, $fin, client: $this->client);
        $ids = array_map(static fn (BonLivraison $b): ?string => $b->getIdBonLivraison(), $resultat);

        self::assertContains($blClient->getIdBonLivraison(), $ids);
        self::assertNotContains($blAutre->getIdBonLivraison(), $ids);
        self::assertSame(1, $this->bonLivraisonRepository->compterVisiblesPar($admin, $debut, $fin, client: $this->client));
    }

    public function testFiltreProduitParReferenceEtParLibelleSansDoublonSurPlusieursLignes(): void
    {
        $date = new \DateTimeImmutable('2098-05-07');
        $produit1 = $this->creerProduitJetable($this->magasin1);
        $produit2 = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit1, 10);
        $this->approvisionnerJetable($produit2, 10);

        $commande = $this->creerCommandeUseCase->execute(new CreerCommandeCommande(
            idClient: $this->client->getIdClient(),
            idMagasin: null,
            commun: false,
            dateCommande: $date,
            numeroBonCommande: sprintf('BC-LBL-2L-%s%02d', substr(uniqid(), -8), $this->compteur++),
            lignes: [
                new LigneCommandeCommande(idProduit: (string) $produit1->getIdProduit(), quantite: '2'),
                new LigneCommandeCommande(idProduit: (string) $produit2->getIdProduit(), quantite: '2'),
            ],
        ), 'testeur.liste-bl')->commande;
        $bl = $this->validerBonLivraisonUseCase->execute($commande, new ValiderBonLivraisonCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: $date,
            idCommande: $commande->getIdCommande(),
            numBonLivraison: sprintf('BL-LBL-2L-%s%02d', substr(uniqid(), -8), $this->compteur++),
            lignes: [
                new LigneBonLivraisonCommande(idProduit: (string) $produit1->getIdProduit(), quantite: '2'),
                new LigneBonLivraisonCommande(idProduit: (string) $produit2->getIdProduit(), quantite: '2'),
            ],
        ), 'testeur.liste-bl')->bonLivraison;

        $admin = new PerimetreMagasin(estAdministrateur: true, idsMagasinsVisibles: []);
        $debut = $date->setTime(0, 0);
        $fin = $date->setTime(23, 59, 59);

        // Libellé commun aux 2 lignes : un seul BL, pas de doublon.
        $parLibelle = $this->bonLivraisonRepository->listerTousVisiblesPar($admin, $debut, $fin, produit: 'Produit test liste');
        self::assertCount(1, $parLibelle);
        self::assertSame($bl->getIdBonLivraison(), $parLibelle[0]->getIdBonLivraison());
        self::assertSame(1, $this->bonLivraisonRepository->compterVisiblesPar($admin, $debut, $fin, produit: 'Produit test liste'));

        // Référence d'une seule ligne.
        $parReference = $this->bonLivraisonRepository->listerTousVisiblesPar($admin, $debut, $fin, produit: (string) $produit1->getReference());
        self::assertCount(1, $parReference);
        self::assertSame(1, $this->bonLivraisonRepository->compterVisiblesPar($admin, $debut, $fin, produit: (string) $produit1->getReference()));
    }

    public function testFiltreProduitTraiteLesJokersLikeCommeLitteraux(): void
    {
        $date = new \DateTimeImmutable('2098-05-08');
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 10);
        $bl = $this->creerBlAlcJetableADate($produit, $date, 5);

        $admin = new PerimetreMagasin(estAdministrateur: true, idsMagasinsVisibles: []);
        $debut = $date->setTime(0, 0);
        $fin = $date->setTime(23, 59, 59);

        self::assertSame([], $this->bonLivraisonRepository->listerTousVisiblesPar($admin, $debut, $fin, produit: '%'));
        self::assertSame(0, $this->bonLivraisonRepository->compterVisiblesPar($admin, $debut, $fin, produit: '%'));
        self::assertSame([], $this->bonLivraisonRepository->listerTousVisiblesPar($admin, $debut, $fin, produit: '_'));
        self::assertNotNull($bl->getIdBonLivraison());
    }

    public function testFiltresCombinesAvecCloisonnementMagasin(): void
    {
        $date = new \DateTimeImmutable('2098-05-09');
        $produit1 = $this->creerProduitJetable($this->magasin1);
        $produit2 = $this->creerProduitJetable($this->magasin2);
        $this->approvisionnerJetable($produit1, 10);
        $this->approvisionnerJetable($produit2, 10);
        $blMagasin1 = $this->creerBlAlcJetableADate($produit1, $date, 5);
        $blMagasin2 = $this->creerBlAlcJetableADate($produit2, $date, 5);

        $magasinier1 = new PerimetreMagasin(estAdministrateur: false, idsMagasinsVisibles: [(string) $this->magasin1->getIdMagasin()]);
        $debut = $date->setTime(0, 0);
        $fin = $date->setTime(23, 59, 59);
        $resultat = $this->bonLivraisonRepository->listerTousVisiblesPar($magasinier1, $debut, $fin, client: $this->client, sansFacture: true);
        $ids = array_map(static fn (BonLivraison $b): ?string => $b->getIdBonLivraison(), $resultat);

        self::assertContains($blMagasin1->getIdBonLivraison(), $ids);
        self::assertNotContains($blMagasin2->getIdBonLivraison(), $ids);
        self::assertSame(1, $this->bonLivraisonRepository->compterVisiblesPar($magasinier1, $debut, $fin, client: $this->client, sansFacture: true));
    }

    public function testFiltreProduitCombineAuCloisonnementCommunVoitLeDocumentEntierMaisPasUnBlNonCommunAutreMagasin(): void
    {
        $date = new \DateTimeImmutable('2020-06-15');
        $produit1 = $this->creerProduitJetable($this->magasin1);
        $produit2 = $this->creerProduitJetable($this->magasin2);
        $produit3 = $this->creerProduitJetable($this->magasin2);
        $this->approvisionnerJetable($produit1, 10);
        $this->approvisionnerJetable($produit2, 10);
        $this->approvisionnerJetable($produit3, 10);

        // (a) BL commun : lignes magasin 1 + magasin 2, rattaché au magasin 1.
        $commande = $this->creerCommandeUseCase->execute(new CreerCommandeCommande(
            idClient: $this->client->getIdClient(),
            idMagasin: null,
            commun: true,
            dateCommande: $date,
            numeroBonCommande: sprintf('BC-LBL-FPC-%s%02d', substr(uniqid(), -8), $this->compteur++),
            lignes: [
                new LigneCommandeCommande(idProduit: (string) $produit1->getIdProduit(), quantite: '2'),
                new LigneCommandeCommande(idProduit: (string) $produit2->getIdProduit(), quantite: '2'),
            ],
        ), 'testeur.liste-bl')->commande;
        $blCommun = $this->validerBonLivraisonUseCase->execute($commande, new ValiderBonLivraisonCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: $date,
            idCommande: $commande->getIdCommande(),
            numBonLivraison: sprintf('BL-LBL-FPC-%s%02d', substr(uniqid(), -8), $this->compteur++),
            lignes: [
                new LigneBonLivraisonCommande(idProduit: (string) $produit1->getIdProduit(), quantite: '2'),
                new LigneBonLivraisonCommande(idProduit: (string) $produit2->getIdProduit(), quantite: '2'),
            ],
        ), 'testeur.liste-bl')->bonLivraison;
        self::assertTrue($blCommun->isCommun());

        // (b) BL non commun du magasin 2 dont le produit correspond au filtre.
        $blAutreMagasin = $this->creerBlAlcJetableADate($produit3, $date, 2);
        self::assertFalse($blAutreMagasin->isCommun());

        $magasinier1 = new PerimetreMagasin(estAdministrateur: false, idsMagasinsVisibles: [(string) $this->magasin1->getIdMagasin()]);
        $debut = $date->setTime(0, 0);
        $fin = $date->setTime(23, 59, 59);

        // (a) Le filtre vise le produit magasin 2 de la ligne du document commun : visible.
        $filtreCommun = (string) $produit2->getReference();
        $resultat = $this->bonLivraisonRepository->listerTousVisiblesPar($magasinier1, $debut, $fin, produit: $filtreCommun, sansFacture: true);
        $ids = array_map(static fn (BonLivraison $b): ?string => $b->getIdBonLivraison(), $resultat);
        self::assertContains($blCommun->getIdBonLivraison(), $ids, 'Le BL commun est visible en entier, y compris via la ligne du magasin 2.');
        self::assertSame(1, $this->bonLivraisonRepository->compterVisiblesPar($magasinier1, $debut, $fin, produit: $filtreCommun, sansFacture: true));

        // (b) Le filtre vise un produit d'un BL non commun du magasin 2 : invisible.
        $filtreAutre = (string) $produit3->getReference();
        $resultat = $this->bonLivraisonRepository->listerTousVisiblesPar($magasinier1, $debut, $fin, produit: $filtreAutre, sansFacture: true);
        $ids = array_map(static fn (BonLivraison $b): ?string => $b->getIdBonLivraison(), $resultat);
        self::assertNotContains($blAutreMagasin->getIdBonLivraison(), $ids);
        self::assertSame(0, $this->bonLivraisonRepository->compterVisiblesPar($magasinier1, $debut, $fin, produit: $filtreAutre, sansFacture: true));
    }

    public function testSansParametresOptionnelsLeComportementActuelEstInchange(): void
    {
        $date = new \DateTimeImmutable('2098-05-10');
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 10);
        $bl = $this->creerBlAlcJetableADate($produit, $date, 5);
        $bl->setNumFacture('F-AVEC');
        $this->entityManager->flush();

        $admin = new PerimetreMagasin(estAdministrateur: true, idsMagasinsVisibles: []);
        $debut = $date->setTime(0, 0);
        $fin = $date->setTime(23, 59, 59);
        $resultat = $this->bonLivraisonRepository->listerTousVisiblesPar($admin, $debut, $fin);
        $ids = array_map(static fn (BonLivraison $b): ?string => $b->getIdBonLivraison(), $resultat);

        self::assertContains($bl->getIdBonLivraison(), $ids);
        self::assertSame(count($resultat), $this->bonLivraisonRepository->compterVisiblesPar($admin, $debut, $fin));
    }

    private function creerProduitJetable(Magasin $magasin): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('LBL%s%02d', substr(uniqid(), -8), $this->compteur++),
            libelle: 'Produit test liste BL',
            description: null,
            idMagasin: $magasin->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.liste-bl')->produit;
    }

    private function creerBlAlcJetable(Produit $produit, int $quantite): BonLivraison
    {
        return $this->creerBlAlcJetableADate($produit, new \DateTimeImmutable('2020-06-15'), $quantite);
    }

    private function creerBlAlcJetableADate(Produit $produit, \DateTimeImmutable $date, int $quantite, ?Client $client = null): BonLivraison
    {
        $commandeCommande = new CreerCommandeCommande(
            idClient: ($client ?? $this->client)->getIdClient(),
            idMagasin: null,
            commun: false,
            dateCommande: $date,
            numeroBonCommande: sprintf('BC-LBL-%s%02d', substr(uniqid(), -8), $this->compteur++),
            lignes: [new LigneCommandeCommande(idProduit: (string) $produit->getIdProduit(), quantite: (string) $quantite)],
        );
        $commande = $this->creerCommandeUseCase->execute($commandeCommande, 'testeur.liste-bl')->commande;

        $donnees = new ValiderBonLivraisonCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: $date,
            idCommande: $commande->getIdCommande(),
            numBonLivraison: sprintf('BL-LBL-%s%02d', substr(uniqid(), -8), $this->compteur++),
            lignes: [new LigneBonLivraisonCommande(idProduit: (string) $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        return $this->validerBonLivraisonUseCase->execute($commande, $donnees, 'testeur.liste-bl')->bonLivraison;
    }

    private function creerBlSbcJetable(Produit $produit, int $quantite): BonLivraison
    {
        $donnees = new ValiderLivraisonSansBonCommandeCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2020-06-15'),
            idClient: $this->client->getIdClient(),
            commun: false,
            numBonLivraison: sprintf('BL-SBC-LBL-%s%02d', substr(uniqid(), -8), $this->compteur++),
            lignes: [new LigneLivraisonSansBonCommandeCommande(idProduit: (string) $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        return $this->validerLivraisonSansBonCommandeUseCase->execute($donnees, 'testeur.liste-bl')->bonLivraison;
    }

    private function approvisionnerJetable(Produit $produit, int $quantite): void
    {
        $commande = new SaisirEntreeStockCommande(
            idMagasin: $produit->getMagasin()?->getIdMagasin(),
            idFournisseur: $this->fournisseur->getIdFournisseur(),
            refLivraison: $this->numeroJetable('APP'),
            dateAppro: new \DateTimeImmutable('2020-01-01'),
            lignes: [new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        $this->saisirEntreeStockUseCase->execute($commande, 'testeur.liste-bl');
    }

    private function numeroJetable(string $prefixe): string
    {
        return sprintf('%s-LBL-%s%02d', $prefixe, substr(uniqid(), -10), $this->compteur++);
    }
}
