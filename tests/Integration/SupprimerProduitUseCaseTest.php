<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerModifierProduitCommande;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Application\UseCase\SupprimerProduitUseCase;
use App\Domain\Entity\BonLivraison;
use App\Domain\Entity\Client;
use App\Domain\Entity\Commande;
use App\Domain\Entity\EntreeStock;
use App\Domain\Entity\Inventaire;
use App\Domain\Entity\LigneBL;
use App\Domain\Entity\LigneCde;
use App\Domain\Entity\LigneEntreStock;
use App\Domain\Entity\LigneInventaire;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Exception\SuppressionProduitImpossibleException;
use App\Domain\Service\DemandeMouvement;
use App\Domain\Service\GestionnaireStock;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * UC-M2-02 (docs/Lot2/05_SFD_Specifications_Fonctionnelles.md) — suppression
 * d'un produit, contre la vraie base : les cinq comptages RG-REF-06, le
 * message exact de la matrice des règles, la ligne Stock (contrainte FK réelle
 * `Stock_ibfk_1`, `ON DELETE NO ACTION`, vérifiée en base) et l'audit
 * SUPPRESSION.
 *
 * ISOLATION — même patron que `CreerModifierProduitUseCaseTest`/`GestionnaireStockTest` :
 * chaque test s'exécute dans une transaction DBAL ouverte par setUp() et
 * annulée par tearDown().
 *
 * Couverture des cinq tables de RG-REF-06 (Tâche 9, revue de tâche 3 :
 * seul MouvementStock était initialement prouvé bloquant individuellement) :
 * chacune des cinq — LigneCde, LigneBL, LigneEntreStock, LigneInventaire,
 * MouvementStock — a son propre test l'isolant (les quatre autres comptages
 * à zéro), plus un test de comptage CUMULÉ sur plusieurs tables à la fois.
 * Cas de concurrence sur la génération de code-barre : hors périmètre de ce
 * fichier (Tâche 5/10, `AttributeurCodeBarreUnique`).
 */
final class SupprimerProduitUseCaseTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private CreerModifierProduitUseCase $creerUseCase;

    private SupprimerProduitUseCase $supprimerUseCase;

    private GestionnaireStock $gestionnaireStock;

    private Magasin $magasin;

    private int $compteurReferences = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->creerUseCase = self::getContainer()->get(CreerModifierProduitUseCase::class);
        $this->supprimerUseCase = self::getContainer()->get(SupprimerProduitUseCase::class);
        $this->gestionnaireStock = self::getContainer()->get(GestionnaireStock::class);

        $this->connection->beginTransaction();

        $magasin = $this->entityManager->getRepository(Magasin::class)->find('1');
        self::assertInstanceOf(Magasin::class, $magasin, 'Précondition : le magasin 1 doit exister.');
        $this->magasin = $magasin;
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    /**
     * Cas nominal : un produit sans aucune référence (aucun document, aucun
     * mouvement) est réellement supprimé — Produit ET sa ligne Stock (RG-REF-05
     * en avait créé une à la création ; sans cette suppression, le remove()
     * du produit échouerait avec une violation de contrainte FK réelle) — et
     * exactement une entrée d'audit SUPPRESSION est produite, portant le
     * snapshot des champs clés.
     */
    public function testUnProduitSansReferenceEstReellementSupprimeAvecSaLigneStockEtAudite(): void
    {
        $produit = $this->creerProduitJetable();
        $idProduit = $produit->getIdProduit();

        $ligneStockAvant = $this->connection->fetchAssociative('SELECT IDStock FROM Stock WHERE IDProduit = ?', [$idProduit]);
        self::assertNotFalse($ligneStockAvant, 'Précondition : la ligne Stock doit exister (RG-REF-05).');

        $this->supprimerUseCase->execute($produit, 'testeur.uc-m2-02');

        $ligneProduit = $this->connection->fetchAssociative('SELECT IDProduit FROM Produit WHERE IDProduit = ?', [$idProduit]);
        self::assertFalse($ligneProduit, 'Le produit doit avoir été réellement supprimé.');

        $ligneStockApres = $this->connection->fetchAssociative('SELECT IDStock FROM Stock WHERE IDProduit = ?', [$idProduit]);
        self::assertFalse($ligneStockApres, 'La ligne Stock doit avoir été supprimée avec le produit (contrainte FK réelle).');

        $lignesAudit = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Entite = ? AND IDEntite = ? ORDER BY IDAudit ASC',
            ['Produit', $idProduit],
        );
        self::assertCount(2, $lignesAudit, 'CREATION (via creerProduitJetable) puis SUPPRESSION.');
        self::assertSame('SUPPRESSION', $lignesAudit[1]['Action']);
        self::assertSame('SYMFONY', $lignesAudit[1]['Application'], 'CLAUDE.md règle 7 : signé SYMFONY.');

        $anciennesValeurs = json_decode((string) $lignesAudit[1]['AnciennesValeurs'], true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame($produit->getReference(), $anciennesValeurs['reference']);
        self::assertSame($produit->getCodeBarreProduit(), $anciennesValeurs['codeBarreProduit']);
    }

    /**
     * RG-REF-06 : un produit référencé par au moins un mouvement de stock ne
     * peut pas être supprimé — le message exact de la matrice des règles est
     * levé, et RIEN n'est écrit (le produit, sa ligne Stock et le mouvement
     * survivent tous, aucune entrée SUPPRESSION n'apparaît).
     */
    public function testUnProduitReferenceParUnMouvementNestPasSupprimeEtNecriRien(): void
    {
        $produit = $this->creerProduitJetable();
        $idProduit = $produit->getIdProduit();

        $this->gestionnaireStock->enregistrerMouvement(new DemandeMouvement(
            produit: $produit,
            sens: 'E',
            quantite: '10',
            typeMouvement: 'ENTREE',
            origine: 'MANUEL',
            application: 'SYMFONY',
            typeDocumentSource: 'TEST_UC_M2_02',
            saisiPar: 'testeur.uc-m2-02',
        ));

        try {
            $this->supprimerUseCase->execute($produit, 'testeur.uc-m2-02');
            self::fail('SuppressionProduitImpossibleException attendue.');
        } catch (SuppressionProduitImpossibleException $exception) {
            self::assertSame(
                'Ce produit est utilisé dans 1 document(s) : suppression impossible.',
                $exception->getMessage(),
            );
        }

        $ligneProduit = $this->connection->fetchAssociative('SELECT IDProduit FROM Produit WHERE IDProduit = ?', [$idProduit]);
        self::assertNotFalse($ligneProduit, 'Le produit ne doit PAS avoir été supprimé.');

        $ligneStock = $this->connection->fetchAssociative('SELECT IDStock FROM Stock WHERE IDProduit = ?', [$idProduit]);
        self::assertNotFalse($ligneStock, 'La ligne Stock ne doit PAS avoir été supprimée.');

        $comptesAudit = $this->connection->fetchOne(
            "SELECT COUNT(*) FROM AuditLog WHERE Entite = ? AND IDEntite = ? AND Action = 'SUPPRESSION'",
            ['Produit', $idProduit],
        );
        self::assertSame('0', (string) $comptesAudit, 'Aucune entrée SUPPRESSION ne doit avoir été écrite.');
    }

    /**
     * RG-REF-06 : une seule ligne de commande (`LigneCde`) référençant le
     * produit suffit à bloquer sa suppression — comptage isolé, les quatre
     * autres tables de référencement restent à zéro.
     */
    public function testUnProduitReferenceParUneLigneCdeNestPasSupprime(): void
    {
        $produit = $this->creerProduitJetable();

        $this->creerLigneCde($produit);

        try {
            $this->supprimerUseCase->execute($produit, 'testeur.uc-m2-02');
            self::fail('SuppressionProduitImpossibleException attendue.');
        } catch (SuppressionProduitImpossibleException $exception) {
            self::assertSame(
                'Ce produit est utilisé dans 1 document(s) : suppression impossible.',
                $exception->getMessage(),
            );
        }

        $ligneProduit = $this->connection->fetchAssociative('SELECT IDProduit FROM Produit WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertNotFalse($ligneProduit, 'Le produit ne doit PAS avoir été supprimé.');
    }

    /**
     * RG-REF-06 : une seule ligne de bon de livraison (`LigneBL`) référençant
     * le produit suffit à bloquer sa suppression — comptage isolé.
     */
    public function testUnProduitReferenceParUneLigneBLNestPasSupprime(): void
    {
        $produit = $this->creerProduitJetable();

        $this->creerLigneBL($produit);

        try {
            $this->supprimerUseCase->execute($produit, 'testeur.uc-m2-02');
            self::fail('SuppressionProduitImpossibleException attendue.');
        } catch (SuppressionProduitImpossibleException $exception) {
            self::assertSame(
                'Ce produit est utilisé dans 1 document(s) : suppression impossible.',
                $exception->getMessage(),
            );
        }

        $ligneProduit = $this->connection->fetchAssociative('SELECT IDProduit FROM Produit WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertNotFalse($ligneProduit, 'Le produit ne doit PAS avoir été supprimé.');
    }

    /**
     * RG-REF-06 : une seule ligne d'entrée de stock (`LigneEntreStock`)
     * référençant le produit suffit à bloquer sa suppression — comptage
     * isolé.
     */
    public function testUnProduitReferenceParUneLigneEntreStockNestPasSupprime(): void
    {
        $produit = $this->creerProduitJetable();

        $this->creerLigneEntreStock($produit);

        try {
            $this->supprimerUseCase->execute($produit, 'testeur.uc-m2-02');
            self::fail('SuppressionProduitImpossibleException attendue.');
        } catch (SuppressionProduitImpossibleException $exception) {
            self::assertSame(
                'Ce produit est utilisé dans 1 document(s) : suppression impossible.',
                $exception->getMessage(),
            );
        }

        $ligneProduit = $this->connection->fetchAssociative('SELECT IDProduit FROM Produit WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertNotFalse($ligneProduit, 'Le produit ne doit PAS avoir été supprimé.');
    }

    /**
     * RG-REF-06 : une seule ligne d'inventaire (`LigneInventaire`)
     * référençant le produit suffit à bloquer sa suppression — comptage
     * isolé.
     */
    public function testUnProduitReferenceParUneLigneInventaireNestPasSupprime(): void
    {
        $produit = $this->creerProduitJetable();

        $this->creerLigneInventaire($produit);

        try {
            $this->supprimerUseCase->execute($produit, 'testeur.uc-m2-02');
            self::fail('SuppressionProduitImpossibleException attendue.');
        } catch (SuppressionProduitImpossibleException $exception) {
            self::assertSame(
                'Ce produit est utilisé dans 1 document(s) : suppression impossible.',
                $exception->getMessage(),
            );
        }

        $ligneProduit = $this->connection->fetchAssociative('SELECT IDProduit FROM Produit WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertNotFalse($ligneProduit, 'Le produit ne doit PAS avoir été supprimé.');
    }

    /**
     * RG-REF-06 : le comptage additionne bien PLUSIEURS tables à la fois —
     * deux `LigneCde` distinctes plus un `MouvementStock` doivent produire
     * un total de 3 dans le message, pas un comptage isolé sur une seule
     * table.
     */
    public function testUnComptageCumuleSurPlusieursTablesProduitLeBonTotal(): void
    {
        $produit = $this->creerProduitJetable();

        $this->creerLigneCde($produit);
        $this->creerLigneCde($produit);
        $this->gestionnaireStock->enregistrerMouvement(new DemandeMouvement(
            produit: $produit,
            sens: 'E',
            quantite: '5',
            typeMouvement: 'ENTREE',
            origine: 'MANUEL',
            application: 'SYMFONY',
            typeDocumentSource: 'TEST_UC_M2_02',
            saisiPar: 'testeur.uc-m2-02',
        ));

        try {
            $this->supprimerUseCase->execute($produit, 'testeur.uc-m2-02');
            self::fail('SuppressionProduitImpossibleException attendue.');
        } catch (SuppressionProduitImpossibleException $exception) {
            self::assertSame(
                'Ce produit est utilisé dans 3 document(s) : suppression impossible.',
                $exception->getMessage(),
            );
        }
    }

    private function referenceJetable(): string
    {
        return sprintf('T3%s%02d', substr(uniqid(), -12), $this->compteurReferences++);
    }

    private function creerProduitJetable(): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: $this->referenceJetable(),
            libelle: 'Produit jetable UC-M2-02',
            description: null,
            idMagasin: $this->magasin->getIdMagasin(),
        );

        return $this->creerUseCase->execute(null, $commande, 'testeur.uc-m2-02')->produit;
    }

    /**
     * Crée une commande d'en-tête minimale (contrainte FK NOT NULL vers
     * Client) et une ligne de commande référençant le produit.
     */
    private function creerLigneCde(Produit $produit): LigneCde
    {
        $client = new Client();
        $client->setNom('Client jetable UC-M2-02');
        $this->entityManager->persist($client);

        $commande = new Commande();
        $commande->setClient($client);
        $commande->setSaisiPar('testeur.uc-m2-02');
        $commande->setSaisiLe(new \DateTimeImmutable());
        $commande->setModifiePar('testeur.uc-m2-02');
        $commande->setType('ALC');
        $commande->setIdMagasin($this->magasin->getIdMagasin());
        $this->entityManager->persist($commande);

        $ligne = new LigneCde();
        $ligne->setCommande($commande);
        $ligne->setProduit($produit);
        $ligne->setReference($produit->getReference());
        $ligne->setLibProd($produit->getLibelle());
        $ligne->setQuantite(1);
        $this->entityManager->persist($ligne);

        $this->entityManager->flush();

        return $ligne;
    }

    /**
     * Crée un bon de livraison d'en-tête minimal (contrainte FK NOT NULL
     * vers Commande) et une ligne de BL référençant le produit.
     */
    private function creerLigneBL(Produit $produit): LigneBL
    {
        $client = new Client();
        $client->setNom('Client jetable UC-M2-02');
        $this->entityManager->persist($client);

        $commande = new Commande();
        $commande->setClient($client);
        $commande->setSaisiPar('testeur.uc-m2-02');
        $commande->setSaisiLe(new \DateTimeImmutable());
        $commande->setModifiePar('testeur.uc-m2-02');
        $commande->setType('VD');
        $commande->setIdMagasin($this->magasin->getIdMagasin());
        $this->entityManager->persist($commande);

        $bonLivraison = new BonLivraison();
        $bonLivraison->setCommande($commande);
        $bonLivraison->setNumBonLivraison('T3-BL-'.substr(uniqid(), -12));
        $bonLivraison->setSaisiPar('testeur.uc-m2-02');
        $bonLivraison->setSaisiLe(new \DateTimeImmutable());
        $bonLivraison->setIdMagasin($this->magasin->getIdMagasin());
        $this->entityManager->persist($bonLivraison);

        $ligne = new LigneBL();
        $ligne->setBonLivraison($bonLivraison);
        $ligne->setProduit($produit);
        $ligne->setReference($produit->getReference());
        $ligne->setLibProd($produit->getLibelle());
        $ligne->setQuantite('1');
        $this->entityManager->persist($ligne);

        $this->entityManager->flush();

        return $ligne;
    }

    /**
     * Crée une entrée de stock d'en-tête minimale (`RefLivraison` unique,
     * non nulle) et une ligne d'entrée de stock référençant le produit.
     */
    private function creerLigneEntreStock(Produit $produit): LigneEntreStock
    {
        $entreeStock = new EntreeStock();
        $entreeStock->setRefLivraison('T3-ENT-'.substr(uniqid(), -12));
        $entreeStock->setSaisiPar('testeur.uc-m2-02');
        $entreeStock->setSaisiLe(new \DateTimeImmutable());
        $entreeStock->setIdMagasin($this->magasin->getIdMagasin());
        $this->entityManager->persist($entreeStock);

        $ligne = new LigneEntreStock();
        $ligne->setEntreeStock($entreeStock);
        $ligne->setProduit($produit);
        $ligne->setReference($produit->getReference());
        $ligne->setLibelle($produit->getLibelle());
        $ligne->setQuantite(1);
        $this->entityManager->persist($ligne);

        $this->entityManager->flush();

        return $ligne;
    }

    /**
     * Crée un inventaire d'en-tête minimal et une ligne d'inventaire
     * référençant le produit (même patron que `TransfererProduitsUseCaseTest`).
     */
    private function creerLigneInventaire(Produit $produit): LigneInventaire
    {
        $inventaire = new Inventaire();
        $inventaire->setNumInventaire('T3-INV-'.substr(uniqid(), -10));
        $inventaire->setMagasin($this->magasin);
        $inventaire->setStatut('EN_COURS');
        $inventaire->setDateInventaire(new \DateTimeImmutable());
        $inventaire->setSaisiPar('testeur.uc-m2-02');
        $inventaire->setSaisiLe(new \DateTimeImmutable());
        $this->entityManager->persist($inventaire);

        $ligne = new LigneInventaire();
        $ligne->setInventaire($inventaire);
        $ligne->setProduit($produit);
        $ligne->setReference($produit->getReference());
        $ligne->setLibelle($produit->getLibelle());
        $ligne->setQteTheorique('0');
        $this->entityManager->persist($ligne);

        $this->entityManager->flush();

        return $ligne;
    }
}
