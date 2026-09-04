<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerModifierProduitCommande;
use App\Application\Command\LigneEntreeStockCommande;
use App\Application\Command\LigneLivraisonSansBonCommandeCommande;
use App\Application\Command\SaisirEntreeStockCommande;
use App\Application\Command\ValiderLivraisonSansBonCommandeCommande;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Application\UseCase\SaisirEntreeStockUseCase;
use App\Application\UseCase\ValiderLivraisonSansBonCommandeUseCase;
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
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * UC-M4-02/03 (Tâche 4 du sous-lot ③ du module M4) —
 * `ValiderLivraisonSansBonCommandeUseCase::execute()` (Cas 2, `SBC`,
 * CLAUDE.md « Les trois workflows de vente »), contre la vraie base, le vrai
 * `GestionnaireStock` et la vraie table `AuditLog`.
 *
 * Patron directement dupliqué de `ValiderVenteDirecteUseCaseTest` (sous-lot
 * ②, Cas 3 `VD`, déjà mergé dans `main`) : mêmes fixtures, mêmes assertions
 * SQL directes. Les différences fonctionnelles avec le Cas 3 sont commentées
 * au fil des tests (flags de régularisation INVERSÉS, visibilité dans les
 * listings de régularisation/non-soldées).
 *
 * ISOLATION — transaction DBAL ouverte en setUp(), annulée en tearDown().
 */
final class ValiderLivraisonSansBonCommandeUseCaseTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private ValiderLivraisonSansBonCommandeUseCase $useCase;

    private CreerModifierProduitUseCase $creerProduitUseCase;

    private SaisirEntreeStockUseCase $saisirEntreeStockUseCase;

    private CommandeRepository $commandeRepository;

    private ValidatorInterface $validator;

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
        $this->useCase = self::getContainer()->get(ValiderLivraisonSansBonCommandeUseCase::class);
        $this->creerProduitUseCase = self::getContainer()->get(CreerModifierProduitUseCase::class);
        $this->saisirEntreeStockUseCase = self::getContainer()->get(SaisirEntreeStockUseCase::class);
        $this->commandeRepository = self::getContainer()->get(CommandeRepository::class);
        $this->validator = self::getContainer()->get(ValidatorInterface::class);

        $this->connection->beginTransaction();

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        $magasin2 = $this->entityManager->getRepository(Magasin::class)->find('2');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        self::assertInstanceOf(Magasin::class, $magasin2, 'Précondition : le magasin 2 doit exister.');
        $this->magasin1 = $magasin1;
        $this->magasin2 = $magasin2;

        $client = new Client();
        $client->setNom('Client de test T4-M4-SBC (sous-lot 3, Tâche 4)');
        $this->entityManager->persist($client);
        $this->entityManager->flush();
        $this->client = $client;

        $fournisseur = new Fournisseur();
        $fournisseur->setNomFournisseur('Fournisseur de test T4-M4-SBC (sous-lot 3, Tâche 4)');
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
     * Cas nominal : BC auto-généré (numéro, type SBC, flags INVERSES du Cas
     * 3), BL créé et lié, lignes du BC identiques à celles du BL soumis
     * (RG-VTE-05), mouvement LIVRAISON écrit et stock décrémenté, deux
     * audits CREATION distincts (BonLivraison, Commande).
     */
    public function testUneValidationNominaleGenereLeBCEtLeBLDecrementeLeStockEtJournaliseDeuxAudits(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 30);

        $numBonLivraison = 'BL-T4-SBC-'.substr(uniqid(), -8);
        $donnees = new ValiderLivraisonSansBonCommandeCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idClient: $this->client->getIdClient(),
            commun: false,
            numBonLivraison: $numBonLivraison,
            lignes: [new LigneLivraisonSansBonCommandeCommande(idProduit: (string) $produit->getIdProduit(), quantite: '12')],
        );

        $aujourdhui = new \DateTimeImmutable();
        $resultat = $this->useCase->execute($donnees, 'testeur.uc-m4-03-t4');

        $numeroAttendu = sprintf('BC-%s-BL-%s', $aujourdhui->format('d/m/Y'), $numBonLivraison);
        self::assertSame($numeroAttendu, $resultat->commande->getNumeroBonCommande(), 'Format du numéro provisoire BC-{d/m/Y}-BL-{numBL}.');
        self::assertSame('SBC', $resultat->commande->getType(), 'Type SBC, jamais SLC (valeur historique morte).');
        self::assertNotNull($resultat->bonLivraison->getIdBonLivraison());
        self::assertSame($resultat->commande->getIdCommande(), $resultat->bonLivraison->getCommande()?->getIdCommande(), 'Le BL est lié au BC auto-généré.');

        $ligneCommande = $this->connection->fetchAssociative(
            'SELECT * FROM Commande WHERE IDCommande = ?',
            [$resultat->commande->getIdCommande()],
        );
        self::assertNotFalse($ligneCommande);
        self::assertSame(1, (int) $ligneCommande['Esttraite']);
        // INVERSE du Cas 3 (ValiderVenteDirecteUseCaseTest) : la Commande
        // du Cas 2 reste en attente de régularisation.
        self::assertSame(0, (int) $ligneCommande['EstCompleted']);
        self::assertSame(0, (int) $ligneCommande['EstRegularise']);
        self::assertNull($ligneCommande['DateDeRegularisation'], 'Décision #2 : jamais régularisée dans cette transaction.');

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
     * (`BL-{magasin}-SBC-{année}-{mois}-{séquence}`) AVANT d'être encapsulé
     * dans le numéro de BC provisoire par `GenerateurNumeroBonCommandeAuto`.
     */
    public function testUnNumeroDeBLAbsentEstGenereAutomatiquementEtEncapsuleDansLeBC(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 30);

        $donnees = new ValiderLivraisonSansBonCommandeCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idClient: $this->client->getIdClient(),
            commun: false,
            numBonLivraison: null,
            lignes: [new LigneLivraisonSansBonCommandeCommande(idProduit: (string) $produit->getIdProduit(), quantite: '12')],
        );

        $aujourdhui = new \DateTimeImmutable();
        $resultat = $this->useCase->execute($donnees, 'testeur.uc-m4-03-t4');

        $numeroGenere = $resultat->bonLivraison->getNumBonLivraison();
        self::assertNotNull($numeroGenere);
        self::assertMatchesRegularExpression(
            sprintf('/^BL-%s-SBC-\d{4}-\d{2}-\d{3}$/', preg_quote((string) $this->magasin1->getIdMagasin(), '/')),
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

        $numBonLivraison = 'BL-T4-NOCLIENT-'.substr(uniqid(), -8);
        $donnees = new ValiderLivraisonSansBonCommandeCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idClient: null,
            commun: false,
            numBonLivraison: $numBonLivraison,
            lignes: [new LigneLivraisonSansBonCommandeCommande(idProduit: (string) $produit->getIdProduit(), quantite: '5')],
        );

        try {
            $this->useCase->execute($donnees, 'testeur.uc-m4-03-t4');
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
        $numBonLivraison = 'BL-T4-NOLIGNE-'.substr(uniqid(), -8);
        $donnees = new ValiderLivraisonSansBonCommandeCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idClient: $this->client->getIdClient(),
            commun: false,
            numBonLivraison: $numBonLivraison,
            lignes: [],
        );

        try {
            $this->useCase->execute($donnees, 'testeur.uc-m4-03-t4');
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

        $numBonLivraison = 'BL-T4-QTEZERO-'.substr(uniqid(), -8);
        $donnees = new ValiderLivraisonSansBonCommandeCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idClient: $this->client->getIdClient(),
            commun: false,
            numBonLivraison: $numBonLivraison,
            lignes: [new LigneLivraisonSansBonCommandeCommande(idProduit: (string) $produit->getIdProduit(), quantite: '0')],
        );

        try {
            $this->useCase->execute($donnees, 'testeur.uc-m4-03-t4');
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

        $numBonLivraison = 'BL-T4-MELANGE-'.substr(uniqid(), -8);
        $donnees = new ValiderLivraisonSansBonCommandeCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idClient: $this->client->getIdClient(),
            commun: false,
            numBonLivraison: $numBonLivraison,
            lignes: [
                new LigneLivraisonSansBonCommandeCommande(idProduit: (string) $produitMagasin1->getIdProduit(), quantite: '3'),
                new LigneLivraisonSansBonCommandeCommande(idProduit: (string) $produitMagasin2->getIdProduit(), quantite: '2'),
            ],
        );

        try {
            $this->useCase->execute($donnees, 'testeur.uc-m4-03-t4');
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

        $numBonLivraison = 'BL-T4-COMMUN-'.substr(uniqid(), -8);
        $donnees = new ValiderLivraisonSansBonCommandeCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idClient: $this->client->getIdClient(),
            commun: true,
            numBonLivraison: $numBonLivraison,
            lignes: [
                new LigneLivraisonSansBonCommandeCommande(idProduit: (string) $produitMagasin1->getIdProduit(), quantite: '3'),
                new LigneLivraisonSansBonCommandeCommande(idProduit: (string) $produitMagasin2->getIdProduit(), quantite: '2'),
            ],
        );

        $resultat = $this->useCase->execute($donnees, 'testeur.uc-m4-03-t4');

        self::assertTrue($resultat->commande->isCommun());
        self::assertTrue($resultat->bonLivraison->isCommun());

        $lignesCde = $this->connection->fetchAllAssociative('SELECT * FROM LigneCde WHERE IDCommande = ?', [$resultat->commande->getIdCommande()]);
        $lignesBL = $this->connection->fetchAllAssociative('SELECT * FROM LigneBL WHERE IDBonLivraison = ?', [$resultat->bonLivraison->getIdBonLivraison()]);
        self::assertCount(2, $lignesCde, 'Les deux lignes doivent être acceptées.');
        self::assertCount(2, $lignesBL);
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

        $numBonLivraison = 'BL-T4-STOCK-'.substr(uniqid(), -8);
        $donnees = new ValiderLivraisonSansBonCommandeCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idClient: $this->client->getIdClient(),
            commun: false,
            numBonLivraison: $numBonLivraison,
            lignes: [new LigneLivraisonSansBonCommandeCommande(idProduit: (string) $produit->getIdProduit(), quantite: '10')],
        );

        $messageAttendu = sprintf(
            'Stock insuffisant pour %s : disponible %s, demandé %s.',
            $produit->getReference(),
            '5',
            '10',
        );

        try {
            $this->useCase->execute($donnees, 'testeur.uc-m4-03-t4');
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

        $numBonLivraison = 'BL-T4-DUP-'.substr(uniqid(), -8);
        $donnees1 = new ValiderLivraisonSansBonCommandeCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idClient: $this->client->getIdClient(),
            commun: false,
            numBonLivraison: $numBonLivraison,
            lignes: [new LigneLivraisonSansBonCommandeCommande(idProduit: (string) $produit1->getIdProduit(), quantite: '5')],
        );
        $this->useCase->execute($donnees1, 'testeur.uc-m4-03-t4');

        $produit2 = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit2, 20);

        $donnees2 = new ValiderLivraisonSansBonCommandeCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idClient: $this->client->getIdClient(),
            commun: false,
            numBonLivraison: $numBonLivraison,
            lignes: [new LigneLivraisonSansBonCommandeCommande(idProduit: (string) $produit2->getIdProduit(), quantite: '5')],
        );

        try {
            $this->useCase->execute($donnees2, 'testeur.uc-m4-03-t4');
            self::fail('NumeroBonLivraisonExistantException attendue.');
        } catch (NumeroBonLivraisonExistantException $exception) {
            self::assertSame('Ce numéro de bon de livraison existe déjà.', $exception->getMessage());
        }

        $compterBL = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM BonLivraison WHERE NumBonLivraison = ?', [$numBonLivraison]);
        self::assertSame(1, $compterBL, 'Un seul BonLivraison (le premier) doit exister pour ce numéro.');
    }

    /**
     * RG-VTE-07 (INVERSE du sous-lot ②, Cas 3) : le BC auto-généré du Cas 2
     * reste en attente de régularisation — il DOIT apparaître dans
     * `CommandeRepository::listerEnAttenteDeRegularisationVisiblesPar()`.
     * Si ce n'est pas le cas, c'est un défaut réel à signaler plutôt qu'un
     * test à ajuster pour le faire passer artificiellement.
     */
    public function testLaCommandeAutoGistereeApparaitParmiCellesEnAttenteDeRegularisation(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 10);

        $numBonLivraison = 'BL-T4-ENATTENTE-'.substr(uniqid(), -8);
        $donnees = new ValiderLivraisonSansBonCommandeCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idClient: $this->client->getIdClient(),
            commun: false,
            numBonLivraison: $numBonLivraison,
            lignes: [new LigneLivraisonSansBonCommandeCommande(idProduit: (string) $produit->getIdProduit(), quantite: '4')],
        );

        $resultat = $this->useCase->execute($donnees, 'testeur.uc-m4-03-t4');

        $perimetreAdmin = new PerimetreMagasin(estAdministrateur: true, idsMagasinsVisibles: []);
        $enAttente = $this->commandeRepository->listerEnAttenteDeRegularisationVisiblesPar($perimetreAdmin);

        $idsEnAttente = array_map(static fn ($commande) => $commande->getIdCommande(), $enAttente);

        self::assertContains(
            $resultat->commande->getIdCommande(),
            $idsEnAttente,
            'La Commande SBC auto-générée doit apparaître comme "en attente de régularisation".',
        );
    }

    /**
     * Non-confusion avec le Cas 1 (`ALC`) : la Commande auto-générée du Cas
     * 2 (`SBC`) n'a pas vocation à être « soldée » par des livraisons
     * multiples au sens du Cas 1 — elle ne doit donc pas apparaître dans
     * `CommandeRepository::listerNonSolderesVisiblesPar()` (listing dédié au
     * Cas 1). Si ce n'est pas le cas, c'est un défaut réel à signaler plutôt
     * qu'un test à ajuster pour le faire passer artificiellement.
     */
    public function testLaCommandeAutoGistereeNApparaitPasParmiLesNonSoldeesDuCas1(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 10);

        $numBonLivraison = 'BL-T4-NONSOLDE-'.substr(uniqid(), -8);
        $donnees = new ValiderLivraisonSansBonCommandeCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idClient: $this->client->getIdClient(),
            commun: false,
            numBonLivraison: $numBonLivraison,
            lignes: [new LigneLivraisonSansBonCommandeCommande(idProduit: (string) $produit->getIdProduit(), quantite: '4')],
        );

        $resultat = $this->useCase->execute($donnees, 'testeur.uc-m4-03-t4');

        $perimetreAdmin = new PerimetreMagasin(estAdministrateur: true, idsMagasinsVisibles: []);
        $nonSoldees = $this->commandeRepository->listerNonSolderesVisiblesPar($perimetreAdmin);

        $idsNonSoldees = array_map(static fn ($commande) => $commande->getIdCommande(), $nonSoldees);

        self::assertNotContains(
            $resultat->commande->getIdCommande(),
            $idsNonSoldees,
            'La Commande SBC auto-générée ne doit pas apparaître dans le listing "non soldées" du Cas 1 (ALC).',
        );
    }

    /**
     * `Assert\Length(max: 33)` sur `numBonLivraison` : posée dès la
     * conception du DTO (Tâche 1 de ce sous-lot), pas un correctif après
     * coup — un numéro de 34 caractères ou plus doit être refusé par la
     * validation Symfony, AVANT tout appel au use case.
     */
    public function testUnNumeroDeBLTropLongEstRefuseParLaValidation(): void
    {
        $numBonLivraisonTropLong = str_repeat('X', 34);
        self::assertSame(34, \strlen($numBonLivraisonTropLong));

        $donnees = new ValiderLivraisonSansBonCommandeCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idClient: $this->client->getIdClient(),
            commun: false,
            numBonLivraison: $numBonLivraisonTropLong,
            lignes: [new LigneLivraisonSansBonCommandeCommande(idProduit: '1', quantite: '1')],
        );

        $violations = $this->validator->validate($donnees);

        self::assertGreaterThan(0, \count($violations), 'Un numéro de bon de livraison de 34 caractères doit être refusé par la validation.');
        self::assertSame(
            'Le numéro de bon de livraison ne peut pas dépasser 33 caractères.',
            $violations[0]->getMessage(),
        );

        $numBonLivraisonLimite = str_repeat('Y', 33);
        $donneesValides = new ValiderLivraisonSansBonCommandeCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idClient: $this->client->getIdClient(),
            commun: false,
            numBonLivraison: $numBonLivraisonLimite,
            lignes: [new LigneLivraisonSansBonCommandeCommande(idProduit: '1', quantite: '1')],
        );

        $violationsLimite = $this->validator->validate($donneesValides);
        self::assertCount(0, $violationsLimite, 'Un numéro de bon de livraison de 33 caractères (la borne) doit être accepté par la validation.');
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
            reference: sprintf('T4SBC%s%02d', substr(uniqid(), -8), $this->compteur++),
            libelle: 'Produit jetable T4 SBC (sous-lot 3, M4)',
            description: null,
            idMagasin: $magasin->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.uc-m4-03-t4')->produit;
    }

    private function approvisionnerJetable(Produit $produit, int $quantite): void
    {
        $commande = new SaisirEntreeStockCommande(
            idMagasin: (string) $produit->getMagasin()?->getIdMagasin(),
            idFournisseur: $this->fournisseur->getIdFournisseur(),
            refLivraison: 'APP-T4-SBC-'.substr(uniqid(), -8).'-'.$this->compteur++,
            dateAppro: new \DateTimeImmutable('2026-01-01'),
            lignes: [new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        $this->saisirEntreeStockUseCase->execute($commande, 'testeur.uc-m4-03-t4');
    }
}
