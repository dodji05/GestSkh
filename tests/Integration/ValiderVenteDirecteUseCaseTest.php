<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerModifierProduitCommande;
use App\Application\Command\LigneEntreeStockCommande;
use App\Application\Command\LigneVenteDirecteCommande;
use App\Application\Command\SaisirEntreeStockCommande;
use App\Application\Command\ValiderVenteDirecteCommande;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Application\UseCase\SaisirEntreeStockUseCase;
use App\Application\UseCase\ValiderVenteDirecteUseCase;
use App\Domain\Entity\Client;
use App\Domain\Entity\Fournisseur;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Exception\ClientObligatoireException;
use App\Domain\Exception\LigneRequiseException;
use App\Domain\Exception\NumeroBonLivraisonExistantException;
use App\Domain\Exception\ProduitMagasinIncompatibleException;
use App\Domain\Exception\QuantiteInvalideException;
use App\Domain\Exception\StockInsuffisantException;
use App\Domain\Service\PerimetreMagasin;
use App\Infrastructure\Repository\CommandeRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * UC-M4-02/03 (Tâche 3 du sous-lot ② du module M4) —
 * `ValiderVenteDirecteUseCase::execute()` (Cas 3, `VD`, CLAUDE.md « Les
 * trois workflows de vente »), contre la vraie base, le vrai
 * `GestionnaireStock` et la vraie table `AuditLog`.
 *
 * Patron directement calqué sur `ValiderBonLivraisonUseCaseTest` (sous-lot
 * ①, déjà mergé) et `CreerCommandeUseCaseTest` : mêmes fixtures (magasins,
 * client, produits jetables, approvisionnement via
 * `SaisirEntreeStockUseCase`), mêmes assertions SQL directes.
 *
 * ISOLATION — transaction DBAL ouverte en setUp(), annulée en tearDown().
 */
final class ValiderVenteDirecteUseCaseTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private ValiderVenteDirecteUseCase $useCase;

    private CreerModifierProduitUseCase $creerProduitUseCase;

    private SaisirEntreeStockUseCase $saisirEntreeStockUseCase;

    private CommandeRepository $commandeRepository;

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
        $this->useCase = self::getContainer()->get(ValiderVenteDirecteUseCase::class);
        $this->creerProduitUseCase = self::getContainer()->get(CreerModifierProduitUseCase::class);
        $this->saisirEntreeStockUseCase = self::getContainer()->get(SaisirEntreeStockUseCase::class);
        $this->commandeRepository = self::getContainer()->get(CommandeRepository::class);

        $this->connection->beginTransaction();

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        $magasin2 = $this->entityManager->getRepository(Magasin::class)->find('2');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        self::assertInstanceOf(Magasin::class, $magasin2, 'Précondition : le magasin 2 doit exister.');
        $this->magasin1 = $magasin1;
        $this->magasin2 = $magasin2;

        $client = new Client();
        $client->setNom('Client de test T3-M4-VD (sous-lot 2, Tâche 3)');
        $this->entityManager->persist($client);
        $this->entityManager->flush();
        $this->client = $client;

        $fournisseur = new Fournisseur();
        $fournisseur->setNomFournisseur('Fournisseur de test T3-M4-VD (sous-lot 2, Tâche 3)');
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

    /**
     * Cas nominal : BC auto-généré (numéro, type VD, flags de régularisation
     * immédiate), BL créé et lié, lignes du BC identiques à celles du BL
     * soumis (RG-VTE-05), mouvement LIVRAISON écrit et stock décrémenté,
     * deux audits CREATION distincts (BonLivraison, Commande).
     */
    public function testUneValidationNominaleGenereLeBCEtLeBLDecrementeLeStockEtJournaliseDeuxAudits(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 30);

        $numBonLivraison = 'BL-T3-VD-'.substr(uniqid(), -8);
        $donnees = new ValiderVenteDirecteCommande(
            numFacture: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idClient: $this->client->getIdClient(),
            commun: false,
            numBonLivraison: $numBonLivraison,
            lignes: [new LigneVenteDirecteCommande(idProduit: (string) $produit->getIdProduit(), quantite: '12')],
        );

        $aujourdhui = new \DateTimeImmutable();
        $resultat = $this->useCase->execute($donnees, 'testeur.uc-m4-02-t3');

        $numeroAttendu = sprintf('BC-%s-BL-%s', $aujourdhui->format('d/m/Y'), $numBonLivraison);
        self::assertSame($numeroAttendu, $resultat->commande->getNumeroBonCommande(), 'Format du numéro provisoire BC-{d/m/Y}-BL-{numBL}.');
        self::assertSame('VD', $resultat->commande->getType(), 'Type VD, jamais SLC (valeur historique morte).');
        self::assertNotNull($resultat->bonLivraison->getIdBonLivraison());
        self::assertSame($resultat->commande->getIdCommande(), $resultat->bonLivraison->getCommande()?->getIdCommande(), 'Le BL est lié au BC auto-généré.');

        $ligneCommande = $this->connection->fetchAssociative(
            'SELECT * FROM Commande WHERE IDCommande = ?',
            [$resultat->commande->getIdCommande()],
        );
        self::assertNotFalse($ligneCommande);
        self::assertSame(1, (int) $ligneCommande['Esttraite']);
        self::assertSame(1, (int) $ligneCommande['EstCompleted']);
        self::assertSame(1, (int) $ligneCommande['EstRegularise']);
        self::assertSame($aujourdhui->format('Y-m-d'), substr((string) $ligneCommande['DateDeRegularisation'], 0, 10), 'RG-VTE-06 : régularisée dès la création.');

        $ligneCde = $this->connection->fetchAssociative(
            'SELECT * FROM LigneCde WHERE IDCommande = ?',
            [$resultat->commande->getIdCommande()],
        );
        $ligneBL = $this->connection->fetchAssociative(
            'SELECT * FROM LigneBL WHERE IDBonLivraison = ?',
            [$resultat->bonLivraison->getIdBonLivraison()],
        );
        self::assertNotFalse($ligneCde);
        self::assertNotFalse($ligneBL);
        self::assertSame($ligneBL['Référence'], $ligneCde['Référence'], 'RG-VTE-05 : lignes du BC identiques à celles du BL.');
        self::assertSame($ligneBL['LibProd'], $ligneCde['LibProd']);
        self::assertSame((string) $ligneBL['Quantité'], (string) $ligneCde['Quantité']);
        self::assertSame('12', (string) $ligneCde['Quantité']);

        $stockApres = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame('18', (string) $stockApres, '30 en stock - 12 livrés = 18.');

        $mouvements = $this->connection->fetchAllAssociative(
            'SELECT * FROM MouvementStock WHERE IDProduit = ? AND TypeDocumentSource = ?',
            [$produit->getIdProduit(), 'BON_LIVRAISON'],
        );
        self::assertCount(1, $mouvements);
        self::assertSame('S', $mouvements[0]['Sens']);
        self::assertSame('LIVRAISON', $mouvements[0]['TypeMouvement']);
        self::assertSame('12', (string) $mouvements[0]['Quantité']);

        $auditsBL = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Entite = ? AND IDEntite = ? AND Action = ?',
            ['BonLivraison', $resultat->bonLivraison->getIdBonLivraison(), 'CREATION'],
        );
        $auditsCommande = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Entite = ? AND IDEntite = ? AND Action = ?',
            ['Commande', $resultat->commande->getIdCommande(), 'CREATION'],
        );
        self::assertCount(1, $auditsBL, 'Un audit CREATION distinct sur le BonLivraison.');
        self::assertCount(1, $auditsCommande, 'Un audit CREATION distinct sur la Commande.');
        self::assertSame('SYMFONY', $auditsBL[0]['Application']);
        self::assertSame('SYMFONY', $auditsCommande[0]['Application']);
    }

    /**
     * CORRECTIF (04/09/2026, demande du porteur de projet) : numéro de BL
     * FACULTATIF — généré via `GenerateurNumeroBonLivraisonAuto`
     * (`BL-{magasin}-VD-{année}-{mois}-{séquence}`) AVANT d'être encapsulé
     * dans le numéro de BC provisoire par `GenerateurNumeroBonCommandeAuto`.
     */
    public function testUnNumeroDeBLAbsentEstGenereAutomatiquementEtEncapsuleDansLeBC(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 30);

        $donnees = new ValiderVenteDirecteCommande(
            numFacture: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idClient: $this->client->getIdClient(),
            commun: false,
            numBonLivraison: null,
            lignes: [new LigneVenteDirecteCommande(idProduit: (string) $produit->getIdProduit(), quantite: '12')],
        );

        $aujourdhui = new \DateTimeImmutable();
        $resultat = $this->useCase->execute($donnees, 'testeur.uc-m4-02-t3');

        $numeroGenere = $resultat->bonLivraison->getNumBonLivraison();
        self::assertNotNull($numeroGenere);
        self::assertMatchesRegularExpression(
            sprintf('/^BL-%s-VD-\d{4}-\d{2}-\d{3}$/', preg_quote((string) $this->magasin1->getIdMagasin(), '/')),
            $numeroGenere,
        );

        $numeroBcAttendu = sprintf('BC-%s-BL-%s', $aujourdhui->format('d/m/Y'), $numeroGenere);
        self::assertSame($numeroBcAttendu, $resultat->commande->getNumeroBonCommande(), 'Le numéro généré est bien encapsulé dans le BC provisoire.');
    }

    /**
     * RG-VTE-01 : client absent (idClient null) — refusé, rien écrit.
     */
    public function testUnClientAbsentEstRefuseSansEcriture(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 10);

        $numBonLivraison = 'BL-T3-NOCLIENT-'.substr(uniqid(), -8);
        $donnees = new ValiderVenteDirecteCommande(
            numFacture: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idClient: null,
            commun: false,
            numBonLivraison: $numBonLivraison,
            lignes: [new LigneVenteDirecteCommande(idProduit: (string) $produit->getIdProduit(), quantite: '5')],
        );

        try {
            $this->useCase->execute($donnees, 'testeur.uc-m4-02-t3');
            self::fail('ClientObligatoireException attendue.');
        } catch (ClientObligatoireException $exception) {
            self::assertSame('Veuillez sélectionner un client.', $exception->getMessage());
        }

        $this->assertRienEcritPour($numBonLivraison, $produit, '10');
    }

    /**
     * RG-VTE-01 : aucune ligne — refusé, rien écrit.
     */
    public function testAucuneLigneEstRefuseeSansEcriture(): void
    {
        $numBonLivraison = 'BL-T3-NOLIGNE-'.substr(uniqid(), -8);
        $donnees = new ValiderVenteDirecteCommande(
            numFacture: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idClient: $this->client->getIdClient(),
            commun: false,
            numBonLivraison: $numBonLivraison,
            lignes: [],
        );

        try {
            $this->useCase->execute($donnees, 'testeur.uc-m4-02-t3');
            self::fail('LigneRequiseException attendue.');
        } catch (LigneRequiseException $exception) {
            self::assertSame('Un bon de livraison doit comporter au moins une ligne.', $exception->getMessage());
        }

        $compterBL = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM BonLivraison WHERE NumBonLivraison = ?', [$numBonLivraison]);
        self::assertSame(0, $compterBL);
    }

    /**
     * RG-VTE-02 : quantité <= 0 sur une ligne — refusé, rien écrit.
     */
    public function testUneQuantiteInvalideEstRefuseeSansEcriture(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 10);

        $numBonLivraison = 'BL-T3-QTEZERO-'.substr(uniqid(), -8);
        $donnees = new ValiderVenteDirecteCommande(
            numFacture: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idClient: $this->client->getIdClient(),
            commun: false,
            numBonLivraison: $numBonLivraison,
            lignes: [new LigneVenteDirecteCommande(idProduit: (string) $produit->getIdProduit(), quantite: '0')],
        );

        try {
            $this->useCase->execute($donnees, 'testeur.uc-m4-02-t3');
            self::fail('QuantiteInvalideException attendue.');
        } catch (QuantiteInvalideException $exception) {
            self::assertSame('La quantité commandée doit être supérieure à zéro.', $exception->getMessage());
        }

        $this->assertRienEcritPour($numBonLivraison, $produit, '10');
    }

    /**
     * RG-VTE-04 : sans `commun`, une seconde ligne portant un produit d'un
     * AUTRE magasin que celui de la première ligne est refusée.
     */
    public function testUnMelangeDeMagasinsSansCommunEstRefuse(): void
    {
        $produitMagasin1 = $this->creerProduitJetable($this->magasin1);
        $produitMagasin2 = $this->creerProduitJetable($this->magasin2);
        $this->approvisionnerJetable($produitMagasin1, 10);
        $this->approvisionnerJetable($produitMagasin2, 10);

        $numBonLivraison = 'BL-T3-MELANGE-'.substr(uniqid(), -8);
        $donnees = new ValiderVenteDirecteCommande(
            numFacture: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idClient: $this->client->getIdClient(),
            commun: false,
            numBonLivraison: $numBonLivraison,
            lignes: [
                new LigneVenteDirecteCommande(idProduit: (string) $produitMagasin1->getIdProduit(), quantite: '3'),
                new LigneVenteDirecteCommande(idProduit: (string) $produitMagasin2->getIdProduit(), quantite: '2'),
            ],
        );

        try {
            $this->useCase->execute($donnees, 'testeur.uc-m4-02-t3');
            self::fail('ProduitMagasinIncompatibleException attendue.');
        } catch (ProduitMagasinIncompatibleException $exception) {
            self::assertSame(
                sprintf('Ce produit appartient au magasin %s. Cochez "document commun" pour mélanger les magasins.', $this->magasin1->getNomMagasin()),
                $exception->getMessage(),
            );
        }

        $compterBL = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM BonLivraison WHERE NumBonLivraison = ?', [$numBonLivraison]);
        self::assertSame(0, $compterBL, 'RG-VTE-04 : aucun BonLivraison ne doit avoir été créé.');
    }

    /**
     * RG-VTE-04 : le MÊME mélange de magasins, mais avec `commun=true`,
     * doit réussir — les deux lignes acceptées, Commande et BonLivraison
     * portent `commun=true`.
     */
    public function testUnMelangeDeMagasinsAvecCommunEstAccepte(): void
    {
        $produitMagasin1 = $this->creerProduitJetable($this->magasin1);
        $produitMagasin2 = $this->creerProduitJetable($this->magasin2);
        $this->approvisionnerJetable($produitMagasin1, 10);
        $this->approvisionnerJetable($produitMagasin2, 10);

        $numBonLivraison = 'BL-T3-COMMUN-'.substr(uniqid(), -8);
        $donnees = new ValiderVenteDirecteCommande(
            numFacture: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idClient: $this->client->getIdClient(),
            commun: true,
            numBonLivraison: $numBonLivraison,
            lignes: [
                new LigneVenteDirecteCommande(idProduit: (string) $produitMagasin1->getIdProduit(), quantite: '3'),
                new LigneVenteDirecteCommande(idProduit: (string) $produitMagasin2->getIdProduit(), quantite: '2'),
            ],
        );

        $resultat = $this->useCase->execute($donnees, 'testeur.uc-m4-02-t3');

        self::assertTrue($resultat->commande->isCommun());
        self::assertTrue($resultat->bonLivraison->isCommun());

        $lignesCde = $this->connection->fetchAllAssociative('SELECT * FROM LigneCde WHERE IDCommande = ?', [$resultat->commande->getIdCommande()]);
        $lignesBL = $this->connection->fetchAllAssociative('SELECT * FROM LigneBL WHERE IDBonLivraison = ?', [$resultat->bonLivraison->getIdBonLivraison()]);
        self::assertCount(2, $lignesCde, 'Les deux lignes doivent être acceptées.');
        self::assertCount(2, $lignesBL);
    }

    /**
     * RG-VTE-06 : `EstRegularise=1` ET `DateDeRegularisation` posée dès la
     * création — pas un état intermédiaire à 0/null.
     */
    public function testLaCommandeEstRegulariseeDesLaCreation(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 10);

        $numBonLivraison = 'BL-T3-REG-'.substr(uniqid(), -8);
        $donnees = new ValiderVenteDirecteCommande(
            numFacture: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idClient: $this->client->getIdClient(),
            commun: false,
            numBonLivraison: $numBonLivraison,
            lignes: [new LigneVenteDirecteCommande(idProduit: (string) $produit->getIdProduit(), quantite: '4')],
        );

        $resultat = $this->useCase->execute($donnees, 'testeur.uc-m4-02-t3');

        $ligne = $this->connection->fetchAssociative('SELECT EstRegularise, DateDeRegularisation FROM Commande WHERE IDCommande = ?', [$resultat->commande->getIdCommande()]);
        self::assertNotFalse($ligne);
        self::assertSame(1, (int) $ligne['EstRegularise']);
        self::assertNotNull($ligne['DateDeRegularisation'], 'RG-VTE-06 : pas un état intermédiaire, régularisée dès la création.');
    }

    /**
     * RG-VTE-21 : stock initial insuffisant — refusé, transaction atomique
     * (CLAUDE.md règle 5) : rien ne subsiste, ni Commande, ni BonLivraison,
     * ni Stock, ni MouvementStock, ni AuditLog.
     */
    public function testUnStockInsuffisantEstRefuseSansAucuneEcriture(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 5);

        $numBonLivraison = 'BL-T3-STOCK-'.substr(uniqid(), -8);
        $donnees = new ValiderVenteDirecteCommande(
            numFacture: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idClient: $this->client->getIdClient(),
            commun: false,
            numBonLivraison: $numBonLivraison,
            lignes: [new LigneVenteDirecteCommande(idProduit: (string) $produit->getIdProduit(), quantite: '10')],
        );

        $messageAttendu = sprintf(
            'Stock insuffisant pour %s : disponible %s, demandé %s.',
            $produit->getReference(),
            '5',
            '10',
        );

        try {
            $this->useCase->execute($donnees, 'testeur.uc-m4-02-t3');
            self::fail('StockInsuffisantException attendue.');
        } catch (StockInsuffisantException $exception) {
            self::assertSame($messageAttendu, $exception->getMessage(), 'RG-VTE-21 : message exact de la matrice des règles.');
        }

        $compterCommande = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM Commande WHERE RefBonLivraison = ?', [$numBonLivraison]);
        self::assertSame(0, $compterCommande, 'Aucune Commande ne doit subsister après rollback.');

        $compterBL = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM BonLivraison WHERE NumBonLivraison = ?', [$numBonLivraison]);
        self::assertSame(0, $compterBL, 'Aucun BonLivraison ne doit subsister après rollback.');

        $compterLigneBL = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM LigneBL WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame(0, $compterLigneBL, 'Aucune LigneBL ne doit subsister après rollback.');

        $compterMouvements = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM MouvementStock WHERE IDProduit = ? AND TypeDocumentSource = ?',
            [$produit->getIdProduit(), 'BON_LIVRAISON'],
        );
        self::assertSame(0, $compterMouvements, 'Aucun mouvement LIVRAISON ne doit avoir été écrit.');

        $stock = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame('5', (string) $stock, 'Le stock ne doit pas bouger.');

        $compterAudits = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM AuditLog WHERE Entite IN (?, ?) AND NumDocument = ?',
            ['Commande', 'BonLivraison', $numBonLivraison],
        );
        self::assertSame(0, $compterAudits, 'Aucun audit CREATION ne doit subsister après rollback.');
    }

    /**
     * RG-VTE-22 : un numéro de bon de livraison déjà utilisé est refusé.
     */
    public function testUnNumeroDeBLDejaUtiliseEstRefuse(): void
    {
        $produit1 = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit1, 20);

        $numBonLivraison = 'BL-T3-DUP-'.substr(uniqid(), -8);
        $donnees1 = new ValiderVenteDirecteCommande(
            numFacture: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idClient: $this->client->getIdClient(),
            commun: false,
            numBonLivraison: $numBonLivraison,
            lignes: [new LigneVenteDirecteCommande(idProduit: (string) $produit1->getIdProduit(), quantite: '5')],
        );
        $this->useCase->execute($donnees1, 'testeur.uc-m4-02-t3');

        $produit2 = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit2, 20);

        $donnees2 = new ValiderVenteDirecteCommande(
            numFacture: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idClient: $this->client->getIdClient(),
            commun: false,
            numBonLivraison: $numBonLivraison,
            lignes: [new LigneVenteDirecteCommande(idProduit: (string) $produit2->getIdProduit(), quantite: '5')],
        );

        try {
            $this->useCase->execute($donnees2, 'testeur.uc-m4-02-t3');
            self::fail('NumeroBonLivraisonExistantException attendue.');
        } catch (NumeroBonLivraisonExistantException $exception) {
            self::assertSame('Ce numéro de bon de livraison existe déjà.', $exception->getMessage());
        }

        $compterBL = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM BonLivraison WHERE NumBonLivraison = ?', [$numBonLivraison]);
        self::assertSame(1, $compterBL, 'Un seul BonLivraison (le premier) doit exister pour ce numéro.');
    }

    /**
     * Le BC auto-généré et auto-régularisé (Cas 3, VD) ne doit JAMAIS être
     * présenté à la régularisation manuelle (SFD) : il ne doit donc pas
     * apparaître dans `CommandeRepository::listerNonSolderesVisiblesPar()`.
     * Si ce n'est pas le cas, c'est un défaut réel à signaler (brief Tâche
     * 3) plutôt qu'un test à ajuster pour le faire passer artificiellement.
     */
    public function testLaCommandeAutoGistereeNApparaitPasParmiLesNonSoldees(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 10);

        $numBonLivraison = 'BL-T3-NONSOLDE-'.substr(uniqid(), -8);
        $donnees = new ValiderVenteDirecteCommande(
            numFacture: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idClient: $this->client->getIdClient(),
            commun: false,
            numBonLivraison: $numBonLivraison,
            lignes: [new LigneVenteDirecteCommande(idProduit: (string) $produit->getIdProduit(), quantite: '4')],
        );

        $resultat = $this->useCase->execute($donnees, 'testeur.uc-m4-02-t3');

        $perimetreAdmin = new PerimetreMagasin(estAdministrateur: true, idsMagasinsVisibles: []);
        $nonSoldees = $this->commandeRepository->listerNonSolderesVisiblesPar($perimetreAdmin);

        $idsNonSoldees = array_map(static fn ($commande) => $commande->getIdCommande(), $nonSoldees);

        self::assertNotContains(
            $resultat->commande->getIdCommande(),
            $idsNonSoldees,
            'La Commande VD auto-générée et auto-régularisée ne doit jamais apparaître comme "non soldée".',
        );
    }

    private function assertRienEcritPour(string $numBonLivraison, Produit $produit, string $stockAttendu): void
    {
        $compterBL = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM BonLivraison WHERE NumBonLivraison = ?', [$numBonLivraison]);
        self::assertSame(0, $compterBL, 'Aucun BonLivraison ne doit avoir été créé.');

        $stock = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame($stockAttendu, (string) $stock, 'Le stock ne doit pas bouger.');
    }

    private function creerProduitJetable(Magasin $magasin): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('T3VD%s%02d', substr(uniqid(), -8), $this->compteur++),
            libelle: 'Produit jetable T3 VD (sous-lot 2, M4)',
            description: null,
            idMagasin: $magasin->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.uc-m4-02-t3')->produit;
    }

    private function approvisionnerJetable(Produit $produit, int $quantite): void
    {
        $commande = new SaisirEntreeStockCommande(
            idMagasin: (string) $produit->getMagasin()?->getIdMagasin(),
            idFournisseur: $this->fournisseur->getIdFournisseur(),
            refLivraison: 'APP-T3-VD-'.substr(uniqid(), -8).'-'.$this->compteur++,
            dateAppro: new \DateTimeImmutable('2026-01-01'),
            lignes: [new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        $this->saisirEntreeStockUseCase->execute($commande, 'testeur.uc-m4-02-t3');
    }
}
