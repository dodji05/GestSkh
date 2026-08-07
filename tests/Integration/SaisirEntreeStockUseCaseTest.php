<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerModifierProduitCommande;
use App\Application\Command\LigneEntreeStockCommande;
use App\Application\Command\SaisirEntreeStockCommande;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Application\UseCase\SaisirEntreeStockUseCase;
use App\Domain\Entity\Fournisseur;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Exception\MagasinObligatoireException;
use App\Domain\Exception\ProduitMagasinIncompatibleException;
use App\Domain\Exception\RefLivraisonDejaUtiliseeException;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * UC-M3-01 (docs/Lot2/05_SFD, Tâche 2 du plan M3) — saisie d'une entrée de
 * stock, contre la vraie base, le vrai `GestionnaireStock` et la vraie table
 * `AuditLog`. Premier flux complet du projet où saisir un document métier
 * fait réellement bouger le stock.
 *
 * ISOLATION — même patron que `CreerModifierProduitUseCaseTest` : chaque test
 * s'exécute dans une transaction DBAL ouverte par setUp() et annulée par
 * tearDown(). `EntreeStock`, `LigneEntreStock`, `Stock`, `MouvementStock` et
 * `AuditLog` sont tous écrits par ce use case dans une seule transaction
 * Doctrine ; le rollback DBAL de tearDown() les annule ensemble.
 *
 * Couverture exhaustive de la matrice RG-APP hors périmètre (Tâche 5 dédiée) :
 * ce fichier prouve seulement le cas nominal, RG-APP-02/03/05 et
 * l'agrégation automatique des lignes (décision #3).
 */
final class SaisirEntreeStockUseCaseTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private SaisirEntreeStockUseCase $useCase;

    private CreerModifierProduitUseCase $creerProduitUseCase;

    private Magasin $magasin1;

    private Magasin $magasin2;

    private Fournisseur $fournisseur;

    private int $compteur = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->useCase = self::getContainer()->get(SaisirEntreeStockUseCase::class);
        $this->creerProduitUseCase = self::getContainer()->get(CreerModifierProduitUseCase::class);

        $this->connection->beginTransaction();

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        $magasin2 = $this->entityManager->getRepository(Magasin::class)->find('2');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        self::assertInstanceOf(Magasin::class, $magasin2, 'Précondition : le magasin 2 doit exister.');
        $this->magasin1 = $magasin1;
        $this->magasin2 = $magasin2;

        $fournisseur = new Fournisseur();
        $fournisseur->setNomFournisseur('Fournisseur de test UC-M3-01');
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
     * Cas nominal : l'entrée et sa ligne sont enregistrées, le stock du
     * produit augmente de la quantité saisie, un mouvement APPROVISIONNEMENT
     * (sens E) est écrit, et deux entrées d'audit distinctes sont produites
     * (CREATION sur EntreeStock, MOUVEMENT_STOCK sur le mouvement).
     */
    public function testUneSaisieNominaleEnregistreLEntreeLaLigneEtLeMouvementDeStock(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);

        $stockAvant = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame('0', (string) $stockAvant);

        $commande = new SaisirEntreeStockCommande(
            idMagasin: $this->magasin1->getIdMagasin(),
            idFournisseur: $this->fournisseur->getIdFournisseur(),
            refLivraison: $this->refLivraisonJetable(),
            dateAppro: new \DateTimeImmutable('2026-01-15'),
            lignes: [new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: '25')],
        );

        $resultat = $this->useCase->execute($commande, 'testeur.uc-m3-01');

        self::assertNotNull($resultat->entreeStock->getIdEntreeStock());
        self::assertSame($commande->refLivraison, $resultat->entreeStock->getRefLivraison());
        self::assertSame($this->magasin1->getIdMagasin(), $resultat->entreeStock->getIdMagasin());

        $ligne = $this->connection->fetchAssociative(
            'SELECT * FROM LigneEntreStock WHERE `IDEntréeStock` = ?',
            [$resultat->entreeStock->getIdEntreeStock()],
        );
        self::assertNotFalse($ligne, 'La ligne doit avoir été insérée.');
        self::assertSame('25', (string) $ligne['Quantité']);
        self::assertSame($produit->getReference(), $ligne['Référence'], 'Référence figée au moment de la saisie.');
        self::assertSame($produit->getLibelle(), $ligne['Libellé'], 'Libellé figé au moment de la saisie.');

        $stockApres = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame('25', (string) $stockApres);

        $mouvements = $this->connection->fetchAllAssociative(
            'SELECT * FROM MouvementStock WHERE IDProduit = ? AND TypeDocumentSource = ?',
            [$produit->getIdProduit(), 'ENTREE_STOCK'],
        );
        self::assertCount(1, $mouvements);
        self::assertSame('E', $mouvements[0]['Sens']);
        self::assertSame('APPROVISIONNEMENT', $mouvements[0]['TypeMouvement']);
        self::assertSame('25', (string) $mouvements[0]['Quantité']);
        self::assertSame('SYMFONY', $mouvements[0]['Application'], 'CLAUDE.md règle 7 : signé SYMFONY.');
        self::assertSame($commande->refLivraison, $mouvements[0]['NumDocumentSource']);

        $auditsEntree = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Entite = ? AND IDEntite = ?',
            ['EntreeStock', $resultat->entreeStock->getIdEntreeStock()],
        );
        self::assertCount(1, $auditsEntree, 'Exactement une entrée CREATION doit être produite sur EntreeStock.');
        self::assertSame('CREATION', $auditsEntree[0]['Action']);
        self::assertSame('SYMFONY', $auditsEntree[0]['Application']);

        $auditsMouvement = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Entite = ? AND Action = ?',
            ['MouvementStock', 'MOUVEMENT_STOCK'],
        );
        self::assertNotEmpty($auditsMouvement, 'GestionnaireStock doit journaliser MOUVEMENT_STOCK automatiquement.');
    }

    /**
     * RG-APP-02 : magasin manquant, message exact, aucune écriture.
     */
    public function testUneSaisieSansMagasinEstRefusee(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);

        $commande = new SaisirEntreeStockCommande(
            idMagasin: null,
            idFournisseur: $this->fournisseur->getIdFournisseur(),
            refLivraison: $this->refLivraisonJetable(),
            dateAppro: new \DateTimeImmutable('2026-01-15'),
            lignes: [new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: '5')],
        );

        try {
            $this->useCase->execute($commande, 'testeur.uc-m3-01');
            self::fail('MagasinObligatoireException attendue.');
        } catch (MagasinObligatoireException $exception) {
            self::assertSame('Veuillez sélectionner un magasin.', $exception->getMessage());
        }

        $entree = $this->connection->fetchAssociative(
            'SELECT `IDEntréeStock` FROM `EntréeStock` WHERE RefLivraison = ?',
            [$commande->refLivraison],
        );
        self::assertFalse($entree, 'Aucune entrée ne doit avoir été insérée.');
    }

    /**
     * RG-APP-03 : une référence de livraison déjà utilisée est refusée,
     * message exact, aucune nouvelle écriture.
     */
    public function testUneRefLivraisonDejaUtiliseeEstRefusee(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $refLivraison = $this->refLivraisonJetable();

        $premiere = new SaisirEntreeStockCommande(
            idMagasin: $this->magasin1->getIdMagasin(),
            idFournisseur: $this->fournisseur->getIdFournisseur(),
            refLivraison: $refLivraison,
            dateAppro: new \DateTimeImmutable('2026-01-15'),
            lignes: [new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: '3')],
        );
        $this->useCase->execute($premiere, 'testeur.uc-m3-01');

        $seconde = new SaisirEntreeStockCommande(
            idMagasin: $this->magasin1->getIdMagasin(),
            idFournisseur: $this->fournisseur->getIdFournisseur(),
            refLivraison: $refLivraison,
            dateAppro: new \DateTimeImmutable('2026-01-16'),
            lignes: [new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: '7')],
        );

        try {
            $this->useCase->execute($seconde, 'testeur.uc-m3-01');
            self::fail('RefLivraisonDejaUtiliseeException attendue.');
        } catch (RefLivraisonDejaUtiliseeException $exception) {
            self::assertSame('Cette référence de livraison existe déjà.', $exception->getMessage());
        }

        $entrees = $this->connection->fetchAllAssociative(
            'SELECT `IDEntréeStock` FROM `EntréeStock` WHERE RefLivraison = ?',
            [$refLivraison],
        );
        self::assertCount(1, $entrees, 'La seconde saisie ne doit avoir rien inséré.');
    }

    /**
     * RG-APP-05 : un produit du MAUVAIS magasin est refusé, message exact
     * (nom du magasin de l'entrée), et rien n'est écrit — ni l'entrée, ni la
     * ligne, ni le mouvement (tout ou rien, CLAUDE.md règle 5).
     */
    public function testUnProduitDUnAutreMagasinEstRefuse(): void
    {
        $produitMagasin2 = $this->creerProduitJetable($this->magasin2);
        $refLivraison = $this->refLivraisonJetable();

        $commande = new SaisirEntreeStockCommande(
            idMagasin: $this->magasin1->getIdMagasin(),
            idFournisseur: $this->fournisseur->getIdFournisseur(),
            refLivraison: $refLivraison,
            dateAppro: new \DateTimeImmutable('2026-01-15'),
            lignes: [new LigneEntreeStockCommande(idProduit: $produitMagasin2->getIdProduit(), quantite: '10')],
        );

        try {
            $this->useCase->execute($commande, 'testeur.uc-m3-01');
            self::fail('ProduitMagasinIncompatibleException attendue.');
        } catch (ProduitMagasinIncompatibleException $exception) {
            self::assertSame(
                sprintf('Ce produit appartient au magasin %s.', $this->magasin1->getNomMagasin()),
                $exception->getMessage(),
            );
        }

        $entree = $this->connection->fetchAssociative(
            'SELECT `IDEntréeStock` FROM `EntréeStock` WHERE RefLivraison = ?',
            [$refLivraison],
        );
        self::assertFalse($entree, 'RG-APP-05 refusée : rien ne doit avoir été inséré (tout ou rien).');

        $stock = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produitMagasin2->getIdProduit()]);
        self::assertSame('0', (string) $stock, 'Le stock du produit ne doit pas avoir bougé.');
    }

    /**
     * Décision #3 : deux lignes portant le même idProduit sont agrégées
     * (quantités sommées) AVANT toute validation — une seule LigneEntreStock
     * et un seul mouvement de stock, portant la quantité totale.
     */
    public function testDeuxLignesDuMemeProduitSontAgregeesEnUneSeuleLigneEtUnSeulMouvement(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);

        $commande = new SaisirEntreeStockCommande(
            idMagasin: $this->magasin1->getIdMagasin(),
            idFournisseur: $this->fournisseur->getIdFournisseur(),
            refLivraison: $this->refLivraisonJetable(),
            dateAppro: new \DateTimeImmutable('2026-01-15'),
            lignes: [
                new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: '4'),
                new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: '6'),
            ],
        );

        $resultat = $this->useCase->execute($commande, 'testeur.uc-m3-01');

        $lignes = $this->connection->fetchAllAssociative(
            'SELECT * FROM LigneEntreStock WHERE `IDEntréeStock` = ?',
            [$resultat->entreeStock->getIdEntreeStock()],
        );
        self::assertCount(1, $lignes, 'Décision #3 : une seule ligne agrégée doit être insérée.');
        self::assertSame('10', (string) $lignes[0]['Quantité'], 'La quantité doit être la somme (4 + 6).');

        $mouvements = $this->connection->fetchAllAssociative(
            'SELECT * FROM MouvementStock WHERE IDProduit = ? AND TypeDocumentSource = ?',
            [$produit->getIdProduit(), 'ENTREE_STOCK'],
        );
        self::assertCount(1, $mouvements, 'Un seul mouvement doit être écrit pour le produit agrégé.');
        self::assertSame('10', (string) $mouvements[0]['Quantité']);

        $stock = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame('10', (string) $stock);
    }

    private function refLivraisonJetable(): string
    {
        return sprintf('T3%s%02d', substr(uniqid(), -12), $this->compteur++);
    }

    private function creerProduitJetable(Magasin $magasin): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('T3P%s%02d', substr(uniqid(), -10), $this->compteur++),
            libelle: 'Produit jetable UC-M3-01',
            description: null,
            idMagasin: $magasin->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.uc-m3-01')->produit;
    }
}
