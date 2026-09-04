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
use App\Domain\Exception\LigneRequiseException;
use App\Domain\Exception\NumeroBonLivraisonExistantException;
use App\Domain\Exception\QuantiteLivreeExcedentaireException;
use App\Domain\Exception\StockInsuffisantException;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * UC-M4-01, étapes 5-7 (Tâche 4 du sous-lot ① du module M4) —
 * `ValiderBonLivraisonUseCase::execute()`, contre la vraie base, le vrai
 * `GestionnaireStock` et la vraie table `AuditLog`.
 *
 * Premier use case du sous-lot où saisir un document de vente fait
 * RÉELLEMENT bouger le stock (mouvement LIVRAISON, sens S) — complémentaire
 * de `SaisirEntreeStockUseCaseTest` (M3, sens E).
 *
 * Couverture : cas nominal (mouvement, stock, RefBonLivraison, TypeTiers),
 * RG-VTE-20 (dépassement refusé), RG-VTE-21 (stock insuffisant, Tâche 6),
 * RG-VTE-22 (numéro dupliqué), RG-VTE-25/Décision #4 (lignes nulles), livraison
 * PARTIELLE suivie d'une SECONDE livraison (cumul contrôlé aux deux étapes).
 *
 * ISOLATION — même patron que `SaisirEntreeStockUseCaseTest`/
 * `PreparerBonLivraisonUseCaseTest` : transaction DBAL ouverte en setUp(),
 * annulée en tearDown().
 */
final class ValiderBonLivraisonUseCaseTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private ValiderBonLivraisonUseCase $useCase;

    private CreerCommandeUseCase $creerCommandeUseCase;

    private CreerModifierProduitUseCase $creerProduitUseCase;

    private SaisirEntreeStockUseCase $saisirEntreeStockUseCase;

    private Magasin $magasin1;

    private Client $client;

    private Fournisseur $fournisseur;

    private int $compteur = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->useCase = self::getContainer()->get(ValiderBonLivraisonUseCase::class);
        $this->creerCommandeUseCase = self::getContainer()->get(CreerCommandeUseCase::class);
        $this->creerProduitUseCase = self::getContainer()->get(CreerModifierProduitUseCase::class);
        $this->saisirEntreeStockUseCase = self::getContainer()->get(SaisirEntreeStockUseCase::class);

        $this->connection->beginTransaction();

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        $this->magasin1 = $magasin1;

        $client = new Client();
        $client->setNom('Client de test T4-T4 (Tâche 4, M4)');
        $this->entityManager->persist($client);
        $this->entityManager->flush();
        $this->client = $client;

        $fournisseur = new Fournisseur();
        $fournisseur->setNomFournisseur('Fournisseur de test T4-T4 (Tâche 4, M4)');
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
     * Cas nominal : le stock décrémente de la quantité livrée, un mouvement
     * LIVRAISON (sens S) est écrit avec TypeTiers=CLIENT, la commande porte
     * désormais RefBonLivraison (RG-VTE-27), et une entrée CREATION est
     * journalisée sur le BonLivraison en plus du MOUVEMENT_STOCK automatique.
     */
    public function testUneValidationNominaleEnregistreLeBLDecrementeLeStockEtMetAJourLaCommande(): void
    {
        $produit = $this->creerProduitJetable();
        $this->approvisionnerJetable($produit, 30);
        $commande = $this->creerCommandeJetable($produit, 20, 'BC-T4-'.substr(uniqid(), -8));

        $numBonLivraison = 'BL-T4-'.substr(uniqid(), -8);
        $donnees = new ValiderBonLivraisonCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idCommande: $commande->getIdCommande(),
            numBonLivraison: $numBonLivraison,
            lignes: [new LigneBonLivraisonCommande(idProduit: (string) $produit->getIdProduit(), quantite: '15')],
        );

        $resultat = $this->useCase->execute($commande, $donnees, 'testeur.uc-m4-01-t4');

        self::assertNotNull($resultat->bonLivraison->getIdBonLivraison());
        self::assertSame($numBonLivraison, $resultat->bonLivraison->getNumBonLivraison());
        self::assertSame($commande->getIdCommande(), $resultat->bonLivraison->getCommande()?->getIdCommande());
        self::assertSame($this->magasin1->getIdMagasin(), $resultat->bonLivraison->getIdMagasin(), 'Magasin hérité de la Commande (Décision #3).');

        $ligne = $this->connection->fetchAssociative(
            'SELECT * FROM LigneBL WHERE IDBonLivraison = ?',
            [$resultat->bonLivraison->getIdBonLivraison()],
        );
        self::assertNotFalse($ligne);
        self::assertSame('15', (string) $ligne['Quantité']);
        self::assertSame($produit->getReference(), $ligne['Référence']);
        self::assertSame($produit->getLibelle(), $ligne['LibProd']);

        $stockApres = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame('15', (string) $stockApres, '30 en stock - 15 livrés = 15.');

        $mouvements = $this->connection->fetchAllAssociative(
            'SELECT * FROM MouvementStock WHERE IDProduit = ? AND TypeDocumentSource = ?',
            [$produit->getIdProduit(), 'BON_LIVRAISON'],
        );
        self::assertCount(1, $mouvements);
        self::assertSame('S', $mouvements[0]['Sens']);
        self::assertSame('LIVRAISON', $mouvements[0]['TypeMouvement']);
        self::assertSame('15', (string) $mouvements[0]['Quantité']);
        self::assertSame('SYMFONY', $mouvements[0]['Application'], 'CLAUDE.md règle 7 : signé SYMFONY.');
        self::assertSame('MANUEL', $mouvements[0]['Origine'], 'Scénario S2 : saisie manuelle du BL.');
        self::assertSame($numBonLivraison, $mouvements[0]['NumDocumentSource']);
        self::assertSame('CLIENT', $mouvements[0]['TypeTiers']);
        self::assertSame($this->client->getIdClient(), (string) $mouvements[0]['IDTiers']);
        self::assertSame($this->client->getNom(), $mouvements[0]['NomTiers']);

        $this->entityManager->refresh($commande);
        self::assertSame($numBonLivraison, $commande->getRefBonLivraison(), 'RG-VTE-27.');

        $auditsBL = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Entite = ? AND IDEntite = ?',
            ['BonLivraison', $resultat->bonLivraison->getIdBonLivraison()],
        );
        self::assertCount(1, $auditsBL, 'Exactement une entrée CREATION doit être produite sur BonLivraison.');
        self::assertSame('CREATION', $auditsBL[0]['Action']);

        $auditsMouvement = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Entite = ? AND Action = ?',
            ['MouvementStock', 'MOUVEMENT_STOCK'],
        );
        self::assertNotEmpty($auditsMouvement, 'GestionnaireStock doit journaliser MOUVEMENT_STOCK automatiquement.');
    }

    /**
     * RG-VTE-20 : Σ livré (déjà livré + demandé) > Σ commandé — refusé,
     * message exact, aucune écriture (ni BonLivraison, ni mouvement).
     */
    public function testUnDepassementDeLaQuantiteCommandeeEstRefuse(): void
    {
        $produit = $this->creerProduitJetable();
        $this->approvisionnerJetable($produit, 50);
        $commande = $this->creerCommandeJetable($produit, 10, 'BC-T4-DEP-'.substr(uniqid(), -8));

        $donnees = new ValiderBonLivraisonCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idCommande: $commande->getIdCommande(),
            numBonLivraison: 'BL-T4-DEP-'.substr(uniqid(), -8),
            lignes: [new LigneBonLivraisonCommande(idProduit: (string) $produit->getIdProduit(), quantite: '15')],
        );

        $this->expectException(QuantiteLivreeExcedentaireException::class);

        try {
            $this->useCase->execute($commande, $donnees, 'testeur.uc-m4-01-t4');
        } finally {
            $compterBL = (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM BonLivraison WHERE IDCommande = ?',
                [$commande->getIdCommande()],
            );
            self::assertSame(0, $compterBL, 'RG-VTE-20 : aucun BonLivraison ne doit avoir été créé.');

            $stock = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
            self::assertSame('50', (string) $stock, 'RG-VTE-20 : le stock ne doit pas bouger.');
        }
    }

    /**
     * RG-VTE-21 : le stock physiquement disponible est INFÉRIEUR à la
     * quantité demandée, alors même que la quantité demandée reste dans la
     * limite commandée (donc RG-VTE-20 ne déclenche pas) — refus par
     * `GestionnaireStock` (RG-STK-05, seul composant autorisé à écrire
     * Stock/MouvementStock, réutilisé nativement, pas d'exception dédiée
     * dans ce use case), message exact de `StockInsuffisantException::pour()`
     * (matrice RG-VTE-21 : « Stock insuffisant pour {référence} : disponible
     * {n}, demandé {m}. »). AUCUNE écriture ne doit subsister : ni
     * BonLivraison, ni LigneBL, ni MouvementStock, ni Stock modifié — la
     * transaction ouverte par `ValiderBonLivraisonUseCase::execute()` doit
     * tout annuler, y compris le BonLivraison/LigneBL déjà flush() avant
     * l'appel à `GestionnaireStock` (cf. `executeCoeur()`).
     */
    public function testUnStockInsuffisantEstRefuse(): void
    {
        $produit = $this->creerProduitJetable();
        $this->approvisionnerJetable($produit, 5);
        $commande = $this->creerCommandeJetable($produit, 20, 'BC-T4-STOCK-'.substr(uniqid(), -8));

        $numBonLivraison = 'BL-T4-STOCK-'.substr(uniqid(), -8);
        $donnees = new ValiderBonLivraisonCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idCommande: $commande->getIdCommande(),
            numBonLivraison: $numBonLivraison,
            // 10 <= 20 commandés (RG-VTE-20 passerait), mais > 5 en stock.
            lignes: [new LigneBonLivraisonCommande(idProduit: (string) $produit->getIdProduit(), quantite: '10')],
        );

        $messageAttendu = sprintf(
            'Stock insuffisant pour %s : disponible %s, demandé %s.',
            $produit->getReference(),
            '5',
            '10',
        );

        try {
            $this->useCase->execute($commande, $donnees, 'testeur.uc-m4-01-t4');
            self::fail('StockInsuffisantException attendue.');
        } catch (StockInsuffisantException $exception) {
            self::assertSame($messageAttendu, $exception->getMessage(), 'RG-VTE-21 : message exact de la matrice des règles.');
        }

        $compterBL = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM BonLivraison WHERE NumBonLivraison = ?',
            [$numBonLivraison],
        );
        self::assertSame(0, $compterBL, 'RG-VTE-21 : aucun BonLivraison ne doit subsister après rollback.');

        $compterLigneBL = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM LigneBL WHERE IDProduit = ?',
            [$produit->getIdProduit()],
        );
        self::assertSame(0, $compterLigneBL, 'RG-VTE-21 : aucune LigneBL ne doit subsister après rollback.');

        $compterMouvements = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM MouvementStock WHERE IDProduit = ? AND TypeDocumentSource = ?',
            [$produit->getIdProduit(), 'BON_LIVRAISON'],
        );
        self::assertSame(0, $compterMouvements, 'RG-VTE-21 : aucun mouvement LIVRAISON ne doit avoir été écrit.');

        $stock = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame('5', (string) $stock, 'RG-VTE-21 : le stock ne doit pas bouger.');
    }

    /**
     * RG-VTE-22 : un numéro de bon de livraison déjà utilisé (par une autre
     * commande) est refusé, message exact.
     */
    public function testUnNumeroDeBLDejaUtiliseEstRefuse(): void
    {
        $produit1 = $this->creerProduitJetable();
        $this->approvisionnerJetable($produit1, 20);
        $commande1 = $this->creerCommandeJetable($produit1, 10, 'BC-T4-NUM1-'.substr(uniqid(), -8));

        $numBonLivraison = 'BL-T4-DUP-'.substr(uniqid(), -8);
        $donnees1 = new ValiderBonLivraisonCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idCommande: $commande1->getIdCommande(),
            numBonLivraison: $numBonLivraison,
            lignes: [new LigneBonLivraisonCommande(idProduit: (string) $produit1->getIdProduit(), quantite: '5')],
        );
        $this->useCase->execute($commande1, $donnees1, 'testeur.uc-m4-01-t4');

        $produit2 = $this->creerProduitJetable();
        $this->approvisionnerJetable($produit2, 20);
        $commande2 = $this->creerCommandeJetable($produit2, 10, 'BC-T4-NUM2-'.substr(uniqid(), -8));

        $donnees2 = new ValiderBonLivraisonCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idCommande: $commande2->getIdCommande(),
            numBonLivraison: $numBonLivraison,
            lignes: [new LigneBonLivraisonCommande(idProduit: (string) $produit2->getIdProduit(), quantite: '5')],
        );

        $this->expectException(NumeroBonLivraisonExistantException::class);

        try {
            $this->useCase->execute($commande2, $donnees2, 'testeur.uc-m4-01-t4');
        } finally {
            $compterBL = (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM BonLivraison WHERE IDCommande = ?',
                [$commande2->getIdCommande()],
            );
            self::assertSame(0, $compterBL, 'RG-VTE-22 : aucun second BonLivraison ne doit avoir été créé.');
        }
    }

    /**
     * CORRECTIF (04/09/2026, demande du porteur de projet) : le numéro de
     * BL est FACULTATIF — un `numBonLivraison` null génère un numéro au
     * format `BL-{magasin}-{type}-{année}-{mois}-{séquence 3 chiffres}`
     * (`GenerateurNumeroBonLivraisonAuto`).
     */
    public function testUnNumeroDeBLAbsentEstGenereAutomatiquement(): void
    {
        $produit = $this->creerProduitJetable();
        $this->approvisionnerJetable($produit, 30);
        $commande = $this->creerCommandeJetable($produit, 10, 'BC-T4-AUTO-'.substr(uniqid(), -8));

        $donnees = new ValiderBonLivraisonCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idCommande: $commande->getIdCommande(),
            numBonLivraison: null,
            lignes: [new LigneBonLivraisonCommande(idProduit: (string) $produit->getIdProduit(), quantite: '5')],
        );

        $resultat = $this->useCase->execute($commande, $donnees, 'testeur.uc-m4-01-t4');

        $numeroGenere = $resultat->bonLivraison->getNumBonLivraison();
        self::assertNotNull($numeroGenere);
        self::assertMatchesRegularExpression(
            sprintf('/^BL-%s-ALC-\d{4}-\d{2}-\d{3}$/', preg_quote((string) $this->magasin1->getIdMagasin(), '/')),
            $numeroGenere,
        );
    }

    /**
     * Livraison PARTIELLE suivie d'une SECONDE livraison sur la même
     * commande (Cas 1, CLAUDE.md « livraisons multiples possibles ») :
     * cumul contrôlé aux DEUX étapes — la seconde livraison passe tant que
     * le cumul reste ≤ la quantité commandée, une troisième dépassant le
     * total est refusée.
     */
    public function testUneLivraisonPartielleSuivieDUneSecondeLivraisonCumuleCorrectement(): void
    {
        $produit = $this->creerProduitJetable();
        $this->approvisionnerJetable($produit, 40);
        $commande = $this->creerCommandeJetable($produit, 20, 'BC-T4-CUMUL-'.substr(uniqid(), -8));

        // Première livraison : 15 sur 20 commandés.
        $donnees1 = new ValiderBonLivraisonCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idCommande: $commande->getIdCommande(),
            numBonLivraison: 'BL-T4-CUMUL-1-'.substr(uniqid(), -8),
            lignes: [new LigneBonLivraisonCommande(idProduit: (string) $produit->getIdProduit(), quantite: '15')],
        );
        $this->useCase->execute($commande, $donnees1, 'testeur.uc-m4-01-t4');

        $stockApresPremiere = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame('25', (string) $stockApresPremiere, '40 - 15 = 25.');

        // Deuxième livraison : 5 restants sur 20 -> solde exactement soldé.
        $donnees2 = new ValiderBonLivraisonCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idCommande: $commande->getIdCommande(),
            numBonLivraison: 'BL-T4-CUMUL-2-'.substr(uniqid(), -8),
            lignes: [new LigneBonLivraisonCommande(idProduit: (string) $produit->getIdProduit(), quantite: '5')],
        );
        $resultat2 = $this->useCase->execute($commande, $donnees2, 'testeur.uc-m4-01-t4');

        self::assertNotNull($resultat2->bonLivraison->getIdBonLivraison());

        $stockApresSeconde = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame('20', (string) $stockApresSeconde, '25 - 5 = 20.');

        $this->entityManager->refresh($commande);
        self::assertSame($donnees2->numBonLivraison, $commande->getRefBonLivraison(), 'RefBonLivraison porte le DERNIER BL (RG-VTE-27).');

        $mouvements = $this->connection->fetchAllAssociative(
            'SELECT * FROM MouvementStock WHERE IDProduit = ? AND TypeDocumentSource = ? ORDER BY IDMouvement ASC',
            [$produit->getIdProduit(), 'BON_LIVRAISON'],
        );
        self::assertCount(2, $mouvements, 'Deux mouvements LIVRAISON distincts, un par BL.');

        // Troisième tentative : la commande est désormais totalement soldée
        // (15 + 5 = 20), toute quantité supplémentaire dépasse.
        $donnees3 = new ValiderBonLivraisonCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idCommande: $commande->getIdCommande(),
            numBonLivraison: 'BL-T4-CUMUL-3-'.substr(uniqid(), -8),
            lignes: [new LigneBonLivraisonCommande(idProduit: (string) $produit->getIdProduit(), quantite: '1')],
        );

        $this->expectException(QuantiteLivreeExcedentaireException::class);
        $this->useCase->execute($commande, $donnees3, 'testeur.uc-m4-01-t4');
    }

    /**
     * Décision #4 (brief Tâche 4) : toutes les lignes filtrées à zéro par
     * RG-VTE-25 (quantité nulle) -> `LigneRequiseException::pourBonLivraison()`,
     * rien n'est écrit.
     */
    public function testToutesLesLignesAQuantiteNulleSontRefuseesSansEcriture(): void
    {
        $produit = $this->creerProduitJetable();
        $this->approvisionnerJetable($produit, 10);
        $commande = $this->creerCommandeJetable($produit, 10, 'BC-T4-ZERO-'.substr(uniqid(), -8));

        $donnees = new ValiderBonLivraisonCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idCommande: $commande->getIdCommande(),
            numBonLivraison: 'BL-T4-ZERO-'.substr(uniqid(), -8),
            lignes: [new LigneBonLivraisonCommande(idProduit: (string) $produit->getIdProduit(), quantite: '0')],
        );

        $this->expectException(LigneRequiseException::class);

        try {
            $this->useCase->execute($commande, $donnees, 'testeur.uc-m4-01-t4');
        } finally {
            $compterBL = (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM BonLivraison WHERE IDCommande = ?',
                [$commande->getIdCommande()],
            );
            self::assertSame(0, $compterBL);
        }
    }

    private function creerProduitJetable(): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('T4BLV%s%02d', substr(uniqid(), -8), $this->compteur++),
            libelle: 'Produit jetable T4 (Tâche 4, M4)',
            description: null,
            idMagasin: $this->magasin1->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.uc-m4-01-t4')->produit;
    }

    /**
     * Alimente le stock du produit AVANT toute livraison. Sauf dans
     * `testUnStockInsuffisantEstRefuse` (Tâche 6, RG-VTE-21), chaque test
     * approvisionne largement au-delà de ce qu'il livre pour isoler
     * RG-VTE-20/22 et le cumul, sans heurter `StockInsuffisantException`.
     */
    private function approvisionnerJetable(Produit $produit, int $quantite): void
    {
        $commande = new SaisirEntreeStockCommande(
            idMagasin: $this->magasin1->getIdMagasin(),
            idFournisseur: $this->fournisseur->getIdFournisseur(),
            refLivraison: 'APP-T4-'.substr(uniqid(), -8).'-'.$this->compteur++,
            dateAppro: new \DateTimeImmutable('2026-01-01'),
            lignes: [new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        $this->saisirEntreeStockUseCase->execute($commande, 'testeur.uc-m4-01-t4');
    }

    private function creerCommandeJetable(Produit $produit, int $quantite, string $numeroBonCommande): Commande
    {
        $commande = new CreerCommandeCommande(
            idClient: $this->client->getIdClient(),
            idMagasin: null,
            commun: false,
            dateCommande: new \DateTimeImmutable('2026-02-01'),
            numeroBonCommande: $numeroBonCommande,
            lignes: [new LigneCommandeCommande(idProduit: (string) $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        return $this->creerCommandeUseCase->execute($commande, 'testeur.uc-m4-01-t4')->commande;
    }
}
