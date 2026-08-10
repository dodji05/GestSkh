<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerInventaireCommande;
use App\Application\Command\CreerModifierProduitCommande;
use App\Application\Command\LigneComptageCommande;
use App\Application\Command\LigneEntreeStockCommande;
use App\Application\Command\LigneInventaireCommande;
use App\Application\Command\SaisirComptageCommande;
use App\Application\Command\SaisirEntreeStockCommande;
use App\Application\UseCase\AnnulerInventaireUseCase;
use App\Application\UseCase\CreerInventaireUseCase;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Application\UseCase\SaisirComptageUseCase;
use App\Application\UseCase\SaisirEntreeStockUseCase;
use App\Application\UseCase\ValiderInventaireUseCase;
use App\Domain\Entity\Fournisseur;
use App\Domain\Entity\Inventaire;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Exception\CommentaireObligatoireException;
use App\Domain\Exception\InventaireNonEnCoursException;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * UC-M6-03/04 (Tâche 3 du plan M6) — smoke test minimal, contre la vraie
 * base. Couverture exhaustive : Task 6 (RG-INV-06 recalcul sous verrou avec
 * mouvement intercalaire, écarts +/- dans le même inventaire, etc.). Patron
 * de fixtures : `CreerInventaireUseCaseTest` (Tâche 2).
 */
final class ValiderAnnulerInventaireUseCaseTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private CreerInventaireUseCase $creerInventaireUseCase;

    private SaisirComptageUseCase $saisirComptageUseCase;

    private ValiderInventaireUseCase $validerInventaireUseCase;

    private AnnulerInventaireUseCase $annulerInventaireUseCase;

    private CreerModifierProduitUseCase $creerProduitUseCase;

    private SaisirEntreeStockUseCase $saisirEntreeStockUseCase;

    private Fournisseur $fournisseur;

    private int $compteur = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->creerInventaireUseCase = self::getContainer()->get(CreerInventaireUseCase::class);
        $this->saisirComptageUseCase = self::getContainer()->get(SaisirComptageUseCase::class);
        $this->validerInventaireUseCase = self::getContainer()->get(ValiderInventaireUseCase::class);
        $this->annulerInventaireUseCase = self::getContainer()->get(AnnulerInventaireUseCase::class);
        $this->creerProduitUseCase = self::getContainer()->get(CreerModifierProduitUseCase::class);
        $this->saisirEntreeStockUseCase = self::getContainer()->get(SaisirEntreeStockUseCase::class);

        $this->connection->beginTransaction();

        $fournisseur = new Fournisseur();
        $fournisseur->setNomFournisseur('Fournisseur de test UC-M6-03/04');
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
     * Cas nominal : deux produits, un écart positif (avec commentaire), un
     * écart nul — la validation ajuste le stock UNIQUEMENT sur le produit en
     * écart, met à jour Écart sur les deux lignes, passe l'inventaire à
     * VALIDE, et journalise VALIDATION + INVENTAIRE_VALIDATION en plus du
     * MOUVEMENT_STOCK automatique.
     */
    public function testValidationNominaleAjusteLeStockEtJournaliseDeuxAudits(): void
    {
        $magasin = $this->creerMagasinJetable();
        $produitEnEcart = $this->creerProduitAvecStock($magasin, '10');
        $produitSansEcart = $this->creerProduitAvecStock($magasin, '5');

        $inventaire = $this->creerInventaireUseCase->execute(
            new CreerInventaireCommande(
                idMagasin: $magasin->getIdMagasin(),
                date: null,
                commentaire: null,
                lignes: [
                    new LigneInventaireCommande(idProduit: $produitEnEcart->getIdProduit()),
                    new LigneInventaireCommande(idProduit: $produitSansEcart->getIdProduit()),
                ],
            ),
            'testeur.uc-m6-03',
        );

        [$ligneEnEcart, $ligneSansEcart] = $this->lignesTrieesParProduit($inventaire, [$produitEnEcart, $produitSansEcart]);

        $this->saisirComptageUseCase->execute(
            $inventaire,
            new SaisirComptageCommande(lignes: [
                new LigneComptageCommande(idLigneInventaire: (string) $ligneEnEcart['IDLigneInventaire'], quantiteComptee: '13', commentaire: 'Casse constatée'),
                new LigneComptageCommande(idLigneInventaire: (string) $ligneSansEcart['IDLigneInventaire'], quantiteComptee: '5', commentaire: null),
            ]),
            'testeur.uc-m6-03',
        );

        $inventaireRecharge = $this->entityManager->getRepository(Inventaire::class)->find($inventaire->getIdInventaire());
        self::assertInstanceOf(Inventaire::class, $inventaireRecharge);

        $this->validerInventaireUseCase->execute($inventaireRecharge, 'testeur.uc-m6-03');

        self::assertSame('VALIDE', $inventaireRecharge->getStatut());
        self::assertSame('testeur.uc-m6-03', $inventaireRecharge->getValidePar());
        self::assertNotNull($inventaireRecharge->getValideLe());

        $stockEnEcart = $this->connection->fetchOne(
            'SELECT QtéEnStock FROM Stock WHERE IDProduit = ?',
            [$produitEnEcart->getIdProduit()],
        );
        self::assertSame('13', (string) $stockEnEcart);

        $stockSansEcart = $this->connection->fetchOne(
            'SELECT QtéEnStock FROM Stock WHERE IDProduit = ?',
            [$produitSansEcart->getIdProduit()],
        );
        self::assertSame('5', (string) $stockSansEcart);

        $lignesApres = $this->connection->fetchAllAssociative(
            'SELECT IDProduit, Écart FROM LigneInventaire WHERE IDInventaire = ?',
            [$inventaire->getIdInventaire()],
        );
        $ecartsParProduit = [];
        foreach ($lignesApres as $ligne) {
            $ecartsParProduit[(string) $ligne['IDProduit']] = null === $ligne['Écart'] ? null : (string) $ligne['Écart'];
        }
        self::assertSame('3', $ecartsParProduit[$produitEnEcart->getIdProduit()]);
        self::assertSame('0', $ecartsParProduit[$produitSansEcart->getIdProduit()]);

        $mouvements = $this->connection->fetchAllAssociative(
            'SELECT * FROM MouvementStock WHERE TypeDocumentSource = ? AND IDDocumentSource = ?',
            ['INVENTAIRE', $inventaire->getIdInventaire()],
        );
        self::assertCount(1, $mouvements, 'Un seul mouvement : uniquement le produit en écart.');
        self::assertSame('AJUSTEMENT_INVENTAIRE', $mouvements[0]['TypeMouvement']);
        self::assertSame('E', $mouvements[0]['Sens']);
        self::assertSame('3', (string) $mouvements[0]['Quantité']);

        $audits = $this->connection->fetchAllAssociative(
            'SELECT Action FROM AuditLog WHERE Entite = ? AND IDEntite = ? ORDER BY IDAudit ASC',
            ['Inventaire', $inventaire->getIdInventaire()],
        );
        $actions = array_map(static fn (array $ligne): string => (string) $ligne['Action'], $audits);
        // CREATION (création) puis VALIDATION + INVENTAIRE_VALIDATION (validation) — MODIFICATION du comptage
        // est journalisée sur la même entité elle aussi.
        self::assertContains('VALIDATION', $actions);
        self::assertContains('INVENTAIRE_VALIDATION', $actions);
    }

    /**
     * RG-INV-07 : un écart sans commentaire refuse la validation dans son
     * ensemble — AUCUNE écriture, y compris sur la ligne sans écart traitée
     * dans le même lot.
     */
    public function testUnEcartSansCommentaireRefuseToutEtNEcritRien(): void
    {
        $magasin = $this->creerMagasinJetable();
        $produit = $this->creerProduitAvecStock($magasin, '10');

        $inventaire = $this->creerInventaireUseCase->execute(
            new CreerInventaireCommande(
                idMagasin: $magasin->getIdMagasin(),
                date: null,
                commentaire: null,
                lignes: [new LigneInventaireCommande(idProduit: $produit->getIdProduit())],
            ),
            'testeur.uc-m6-03',
        );

        $ligne = $this->connection->fetchAssociative(
            'SELECT IDLigneInventaire FROM LigneInventaire WHERE IDInventaire = ?',
            [$inventaire->getIdInventaire()],
        );
        self::assertNotFalse($ligne);

        $this->saisirComptageUseCase->execute(
            $inventaire,
            new SaisirComptageCommande(lignes: [
                new LigneComptageCommande(idLigneInventaire: (string) $ligne['IDLigneInventaire'], quantiteComptee: '13', commentaire: null),
            ]),
            'testeur.uc-m6-03',
        );

        $inventaireRecharge = $this->entityManager->getRepository(Inventaire::class)->find($inventaire->getIdInventaire());
        self::assertInstanceOf(Inventaire::class, $inventaireRecharge);

        try {
            $this->validerInventaireUseCase->execute($inventaireRecharge, 'testeur.uc-m6-03');
            self::fail('CommentaireObligatoireException attendue.');
        } catch (CommentaireObligatoireException $exception) {
            self::assertSame(
                sprintf('Ligne %s : un commentaire est obligatoire pour justifier l\'écart de %s.', $produit->getReference(), '+3'),
                $exception->getMessage(),
            );
        }

        self::assertSame('EN_COURS', $this->connection->fetchOne('SELECT Statut FROM Inventaire WHERE IDInventaire = ?', [$inventaire->getIdInventaire()]));

        $stock = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame('10', (string) $stock, 'Le stock ne doit pas avoir bougé.');

        $mouvements = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM MouvementStock WHERE TypeDocumentSource = ? AND IDDocumentSource = ?',
            ['INVENTAIRE', $inventaire->getIdInventaire()],
        );
        self::assertSame(0, $mouvements);
    }

    /**
     * RG-INV-10 : un inventaire déjà VALIDE (ou déjà ANNULE) ne peut plus
     * être validé ni annulé.
     */
    public function testUnInventaireDejaValideNePeutPasEtreReValideNiAnnule(): void
    {
        $magasin = $this->creerMagasinJetable();

        $inventaire = $this->creerInventaireUseCase->execute(
            new CreerInventaireCommande(idMagasin: $magasin->getIdMagasin(), date: null, commentaire: null, lignes: []),
            'testeur.uc-m6-03',
        );

        $this->validerInventaireUseCase->execute($inventaire, 'testeur.uc-m6-03');

        try {
            $this->validerInventaireUseCase->execute($inventaire, 'testeur.uc-m6-03');
            self::fail('InventaireNonEnCoursException attendue (revalidation).');
        } catch (InventaireNonEnCoursException $exception) {
            self::assertSame('Un inventaire validé ne peut pas être modifié.', $exception->getMessage());
        }

        try {
            $this->annulerInventaireUseCase->execute($inventaire, 'testeur.uc-m6-03');
            self::fail('InventaireNonEnCoursException attendue (annulation après validation).');
        } catch (InventaireNonEnCoursException $exception) {
            self::assertSame('Un inventaire validé ne peut pas être modifié.', $exception->getMessage());
        }
    }

    /**
     * Annulation nominale : statut ANNULE, lignes conservées, aucun
     * mouvement de stock, audit ANNULATION. Une seconde annulation est
     * refusée (RG-INV-11).
     */
    public function testAnnulationNominaleConserveLesLignesEtNImpacteJamaisLeStock(): void
    {
        $magasin = $this->creerMagasinJetable();
        $produit = $this->creerProduitAvecStock($magasin, '7');

        $inventaire = $this->creerInventaireUseCase->execute(
            new CreerInventaireCommande(
                idMagasin: $magasin->getIdMagasin(),
                date: null,
                commentaire: null,
                lignes: [new LigneInventaireCommande(idProduit: $produit->getIdProduit())],
            ),
            'testeur.uc-m6-03',
        );

        $this->annulerInventaireUseCase->execute($inventaire, 'testeur.uc-m6-04');

        self::assertSame('ANNULE', $inventaire->getStatut());

        $nombreLignes = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM LigneInventaire WHERE IDInventaire = ?',
            [$inventaire->getIdInventaire()],
        );
        self::assertSame(1, $nombreLignes, 'Les lignes sont conservées, pas supprimées.');

        $stock = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame('7', (string) $stock);

        $audits = $this->connection->fetchAllAssociative(
            'SELECT Action FROM AuditLog WHERE Entite = ? AND IDEntite = ? ORDER BY IDAudit ASC',
            ['Inventaire', $inventaire->getIdInventaire()],
        );
        $actions = array_map(static fn (array $ligne): string => (string) $ligne['Action'], $audits);
        self::assertContains('ANNULATION', $actions);

        try {
            $this->annulerInventaireUseCase->execute($inventaire, 'testeur.uc-m6-04');
            self::fail('InventaireNonEnCoursException attendue (ré-annulation).');
        } catch (InventaireNonEnCoursException $exception) {
            self::assertSame('Un inventaire validé ne peut pas être modifié.', $exception->getMessage());
        }
    }

    /**
     * Écart NÉGATIF : un produit compté à une quantité INFÉRIEURE au stock
     * réel. `Sens = 'S'` sur le mouvement, `QtéEnStock` diminue, `Écart` est
     * stocké comme un entier signé simple (`(string) $ecart`, cf.
     * `ValiderInventaireUseCase::executeCoeur()` BOUCLE 2) — pas de colonne
     * de sens séparée pour `LigneInventaire.Écart`.
     */
    public function testUnEcartNegatifDiminueLeStockEtEstStockeAvecUnSigneMoins(): void
    {
        $magasin = $this->creerMagasinJetable();
        $produit = $this->creerProduitAvecStock($magasin, '10');

        $inventaire = $this->creerInventaireUseCase->execute(
            new CreerInventaireCommande(
                idMagasin: $magasin->getIdMagasin(),
                date: null,
                commentaire: null,
                lignes: [new LigneInventaireCommande(idProduit: $produit->getIdProduit())],
            ),
            'testeur.uc-m6-06',
        );

        $ligne = $this->connection->fetchAssociative(
            'SELECT IDLigneInventaire FROM LigneInventaire WHERE IDInventaire = ?',
            [$inventaire->getIdInventaire()],
        );
        self::assertNotFalse($ligne);

        $this->saisirComptageUseCase->execute(
            $inventaire,
            new SaisirComptageCommande(lignes: [
                new LigneComptageCommande(idLigneInventaire: (string) $ligne['IDLigneInventaire'], quantiteComptee: '6', commentaire: 'Vol constaté'),
            ]),
            'testeur.uc-m6-06',
        );

        $inventaireRecharge = $this->entityManager->getRepository(Inventaire::class)->find($inventaire->getIdInventaire());
        self::assertInstanceOf(Inventaire::class, $inventaireRecharge);

        $this->validerInventaireUseCase->execute($inventaireRecharge, 'testeur.uc-m6-06');

        self::assertSame('VALIDE', $inventaireRecharge->getStatut());

        $stock = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame('6', (string) $stock);

        $ecart = $this->connection->fetchOne(
            'SELECT Écart FROM LigneInventaire WHERE IDInventaire = ? AND IDProduit = ?',
            [$inventaire->getIdInventaire(), $produit->getIdProduit()],
        );
        self::assertSame('-4', (string) $ecart);

        $mouvements = $this->connection->fetchAllAssociative(
            'SELECT * FROM MouvementStock WHERE TypeDocumentSource = ? AND IDDocumentSource = ?',
            ['INVENTAIRE', $inventaire->getIdInventaire()],
        );
        self::assertCount(1, $mouvements);
        self::assertSame('AJUSTEMENT_INVENTAIRE', $mouvements[0]['TypeMouvement']);
        self::assertSame('S', $mouvements[0]['Sens']);
        self::assertSame('4', (string) $mouvements[0]['Quantité']);
    }

    /**
     * Écarts POSITIF et NÉGATIF dans le MÊME inventaire, un seul appel
     * `execute()` : RG-INV-09 exige un unique lot passé à
     * `GestionnaireStock::enregistrerMouvements()` — vérifie que les DEUX
     * mouvements atterrissent bien dans le même lot (même transaction), avec
     * leurs sens respectifs.
     */
    public function testEcartsPositifEtNegatifDansLeMemeInventaireProduisentLesDeuxMouvementsDansLeMemeLot(): void
    {
        $magasin = $this->creerMagasinJetable();
        $produitEnHausse = $this->creerProduitAvecStock($magasin, '10');
        $produitEnBaisse = $this->creerProduitAvecStock($magasin, '10');

        $inventaire = $this->creerInventaireUseCase->execute(
            new CreerInventaireCommande(
                idMagasin: $magasin->getIdMagasin(),
                date: null,
                commentaire: null,
                lignes: [
                    new LigneInventaireCommande(idProduit: $produitEnHausse->getIdProduit()),
                    new LigneInventaireCommande(idProduit: $produitEnBaisse->getIdProduit()),
                ],
            ),
            'testeur.uc-m6-06',
        );

        [$ligneEnHausse, $ligneEnBaisse] = $this->lignesTrieesParProduit($inventaire, [$produitEnHausse, $produitEnBaisse]);

        $this->saisirComptageUseCase->execute(
            $inventaire,
            new SaisirComptageCommande(lignes: [
                new LigneComptageCommande(idLigneInventaire: (string) $ligneEnHausse['IDLigneInventaire'], quantiteComptee: '14', commentaire: 'Réception non enregistrée'),
                new LigneComptageCommande(idLigneInventaire: (string) $ligneEnBaisse['IDLigneInventaire'], quantiteComptee: '2', commentaire: 'Casse'),
            ]),
            'testeur.uc-m6-06',
        );

        $inventaireRecharge = $this->entityManager->getRepository(Inventaire::class)->find($inventaire->getIdInventaire());
        self::assertInstanceOf(Inventaire::class, $inventaireRecharge);

        $this->validerInventaireUseCase->execute($inventaireRecharge, 'testeur.uc-m6-06');

        $mouvements = $this->connection->fetchAllAssociative(
            'SELECT * FROM MouvementStock WHERE TypeDocumentSource = ? AND IDDocumentSource = ? ORDER BY IDProduit ASC',
            ['INVENTAIRE', $inventaire->getIdInventaire()],
        );
        self::assertCount(2, $mouvements, 'Les deux mouvements doivent être écrits dans le même lot.');

        $mouvementsParProduit = [];
        foreach ($mouvements as $mouvement) {
            $mouvementsParProduit[(string) $mouvement['IDProduit']] = $mouvement;
        }

        self::assertSame('E', $mouvementsParProduit[$produitEnHausse->getIdProduit()]['Sens']);
        self::assertSame('4', (string) $mouvementsParProduit[$produitEnHausse->getIdProduit()]['Quantité']);

        self::assertSame('S', $mouvementsParProduit[$produitEnBaisse->getIdProduit()]['Sens']);
        self::assertSame('8', (string) $mouvementsParProduit[$produitEnBaisse->getIdProduit()]['Quantité']);
    }

    /**
     * RG-INV-06 — LE CAS LE PLUS CRITIQUE DU MODULE : un mouvement de stock
     * intercalaire survient APRÈS le comptage mais AVANT la validation. La
     * validation doit calculer l'écart contre la quantité en stock ACTUELLE
     * (relue sous verrou à la validation), PAS contre `QtéThéorique` figée à
     * la création de l'inventaire.
     *
     * Stock initial 10 (= QtéThéorique figée à la création). Comptage à 15.
     * Entrée de stock intercalaire de +3 (mécanisme légitime existant,
     * `SaisirEntreeStockUseCase`) : le stock réel passe à 13 AVANT la
     * validation. Écart attendu à la validation : 15 - 13 = 2 (PAS 15 - 10 =
     * 5, qui serait le résultat d'un recalcul erroné contre QtéThéorique).
     */
    public function testRgInv06RecalculeLEcartSousVerrouContreLeStockActuelMalgreUnMouvementIntercalaire(): void
    {
        $magasin = $this->creerMagasinJetable();
        $produit = $this->creerProduitAvecStock($magasin, '10');

        $inventaire = $this->creerInventaireUseCase->execute(
            new CreerInventaireCommande(
                idMagasin: $magasin->getIdMagasin(),
                date: null,
                commentaire: null,
                lignes: [new LigneInventaireCommande(idProduit: $produit->getIdProduit())],
            ),
            'testeur.uc-m6-06',
        );

        // QtéThéorique est figée à 10 à la création — on la vérifie
        // explicitement pour que le test documente bien la valeur qu'un
        // recalcul erroné utiliserait à tort.
        $qteTheorique = $this->connection->fetchOne(
            'SELECT QtéThéorique FROM LigneInventaire WHERE IDInventaire = ? AND IDProduit = ?',
            [$inventaire->getIdInventaire(), $produit->getIdProduit()],
        );
        self::assertSame('10', (string) $qteTheorique);

        $ligne = $this->connection->fetchAssociative(
            'SELECT IDLigneInventaire FROM LigneInventaire WHERE IDInventaire = ?',
            [$inventaire->getIdInventaire()],
        );
        self::assertNotFalse($ligne);

        $this->saisirComptageUseCase->execute(
            $inventaire,
            new SaisirComptageCommande(lignes: [
                new LigneComptageCommande(idLigneInventaire: (string) $ligne['IDLigneInventaire'], quantiteComptee: '15', commentaire: 'Comptage physique'),
            ]),
            'testeur.uc-m6-06',
        );

        // Mouvement de stock intercalaire, APRÈS le comptage, AVANT la
        // validation : le stock réel passe de 10 à 13.
        $this->saisirEntreeStockUseCase->execute(
            new SaisirEntreeStockCommande(
                idMagasin: $magasin->getIdMagasin(),
                idFournisseur: $this->fournisseur->getIdFournisseur(),
                refLivraison: sprintf('T6IC%s', substr(uniqid(), -10)),
                dateAppro: new \DateTimeImmutable('2026-01-11'),
                lignes: [new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: '3')],
            ),
            'testeur.uc-m6-06',
        );

        $stockAvantValidation = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame('13', (string) $stockAvantValidation, 'Le mouvement intercalaire doit avoir porté le stock réel à 13.');

        $inventaireRecharge = $this->entityManager->getRepository(Inventaire::class)->find($inventaire->getIdInventaire());
        self::assertInstanceOf(Inventaire::class, $inventaireRecharge);

        $this->validerInventaireUseCase->execute($inventaireRecharge, 'testeur.uc-m6-06');

        self::assertSame('VALIDE', $inventaireRecharge->getStatut());

        $ecart = $this->connection->fetchOne(
            'SELECT Écart FROM LigneInventaire WHERE IDInventaire = ? AND IDProduit = ?',
            [$inventaire->getIdInventaire(), $produit->getIdProduit()],
        );
        self::assertSame('2', (string) $ecart, 'Écart attendu : 15 - 13 = 2 (stock ACTUEL), pas 15 - 10 = 5 (QtéThéorique figée).');

        // T-1 : QtéThéorique est réécrite à la validation avec la valeur
        // relue sous verrou (13), plus la valeur figée à la création (10) —
        // docs/Lot1/02_Dictionnaire_Donnees.md et 03_Etats_Documents.md T32.
        $qteTheoriqueApresValidation = $this->connection->fetchOne(
            'SELECT QtéThéorique FROM LigneInventaire WHERE IDInventaire = ? AND IDProduit = ?',
            [$inventaire->getIdInventaire(), $produit->getIdProduit()],
        );
        self::assertSame('13', (string) $qteTheoriqueApresValidation, 'QtéThéorique doit être réécrite à la validation avec la quantité en stock relue sous verrou (13), pas rester figée à 10.');

        $stockApresValidation = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame('15', (string) $stockApresValidation, 'Le stock final doit correspondre au comptage : 13 + 2 = 15.');

        $mouvements = $this->connection->fetchAllAssociative(
            'SELECT * FROM MouvementStock WHERE TypeDocumentSource = ? AND IDDocumentSource = ?',
            ['INVENTAIRE', $inventaire->getIdInventaire()],
        );
        self::assertCount(1, $mouvements);
        self::assertSame('AJUSTEMENT_INVENTAIRE', $mouvements[0]['TypeMouvement']);
        self::assertSame('E', $mouvements[0]['Sens']);
        self::assertSame('2', (string) $mouvements[0]['Quantité'], 'Le mouvement doit correspondre à l\'écart contre le stock ACTUEL (2), pas contre QtéThéorique (5).');
    }

    /**
     * RG-INV-08 : les lignes non comptées (`QtéComptée` restée `NULL`) sont
     * ignorées à la validation — aucun mouvement généré pour leur produit,
     * `Écart` reste `NULL`, et la validation réussit malgré tout (le statut
     * passe bien à `VALIDE`).
     */
    public function testRgInv08LesLignesNonCompteesSontIgnoreesALaValidation(): void
    {
        $magasin = $this->creerMagasinJetable();
        $produitCompte = $this->creerProduitAvecStock($magasin, '10');
        $produitNonCompte = $this->creerProduitAvecStock($magasin, '5');

        $inventaire = $this->creerInventaireUseCase->execute(
            new CreerInventaireCommande(
                idMagasin: $magasin->getIdMagasin(),
                date: null,
                commentaire: null,
                lignes: [
                    new LigneInventaireCommande(idProduit: $produitCompte->getIdProduit()),
                    new LigneInventaireCommande(idProduit: $produitNonCompte->getIdProduit()),
                ],
            ),
            'testeur.uc-m6-06',
        );

        [$ligneCompte] = $this->lignesTrieesParProduit($inventaire, [$produitCompte, $produitNonCompte]);

        // Seule la ligne du produit compté est soumise — l'autre reste
        // QtéComptée = NULL.
        $this->saisirComptageUseCase->execute(
            $inventaire,
            new SaisirComptageCommande(lignes: [
                new LigneComptageCommande(idLigneInventaire: (string) $ligneCompte['IDLigneInventaire'], quantiteComptee: '13', commentaire: 'Casse constatée'),
            ]),
            'testeur.uc-m6-06',
        );

        $inventaireRecharge = $this->entityManager->getRepository(Inventaire::class)->find($inventaire->getIdInventaire());
        self::assertInstanceOf(Inventaire::class, $inventaireRecharge);

        $this->validerInventaireUseCase->execute($inventaireRecharge, 'testeur.uc-m6-06');

        self::assertSame('VALIDE', $inventaireRecharge->getStatut(), 'La validation réussit malgré la ligne non comptée.');

        $ecartNonCompte = $this->connection->fetchOne(
            'SELECT Écart FROM LigneInventaire WHERE IDInventaire = ? AND IDProduit = ?',
            [$inventaire->getIdInventaire(), $produitNonCompte->getIdProduit()],
        );
        self::assertNull($ecartNonCompte, 'Écart doit rester NULL, non recalculé, pour la ligne non comptée.');

        $stockNonCompte = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produitNonCompte->getIdProduit()]);
        self::assertSame('5', (string) $stockNonCompte, 'Le stock du produit non compté ne doit pas bouger.');

        $mouvementsNonCompte = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM MouvementStock WHERE TypeDocumentSource = ? AND IDDocumentSource = ? AND IDProduit = ?',
            ['INVENTAIRE', $inventaire->getIdInventaire(), $produitNonCompte->getIdProduit()],
        );
        self::assertSame(0, $mouvementsNonCompte, 'Aucun mouvement pour le produit jamais compté.');

        $mouvements = $this->connection->fetchAllAssociative(
            'SELECT * FROM MouvementStock WHERE TypeDocumentSource = ? AND IDDocumentSource = ?',
            ['INVENTAIRE', $inventaire->getIdInventaire()],
        );
        self::assertCount(1, $mouvements, 'Un seul mouvement : uniquement le produit compté.');
        self::assertSame($produitCompte->getIdProduit(), (string) $mouvements[0]['IDProduit']);
    }

    /**
     * Ré-annulation d'un inventaire DÉJÀ ANNULÉ (RG-INV-10/11) : distinct du
     * cas « déjà VALIDE » déjà couvert par
     * `testUnInventaireDejaValideNePeutPasEtreReValideNiAnnule()` — ici
     * l'inventaire transite par ANNULE, pas par VALIDE, et on vérifie les
     * DEUX tentatives de sortie (annuler à nouveau, et valider) depuis cet
     * état terminal.
     */
    public function testUnInventaireDejaAnnuleNePeutPasEtreReAnnuleNiValide(): void
    {
        $magasin = $this->creerMagasinJetable();

        $inventaire = $this->creerInventaireUseCase->execute(
            new CreerInventaireCommande(idMagasin: $magasin->getIdMagasin(), date: null, commentaire: null, lignes: []),
            'testeur.uc-m6-06',
        );

        $this->annulerInventaireUseCase->execute($inventaire, 'testeur.uc-m6-06');

        self::assertSame('ANNULE', $inventaire->getStatut());

        try {
            $this->annulerInventaireUseCase->execute($inventaire, 'testeur.uc-m6-06');
            self::fail('InventaireNonEnCoursException attendue (ré-annulation d\'un inventaire déjà ANNULE).');
        } catch (InventaireNonEnCoursException $exception) {
            self::assertSame('Un inventaire validé ne peut pas être modifié.', $exception->getMessage());
        }

        try {
            $this->validerInventaireUseCase->execute($inventaire, 'testeur.uc-m6-06');
            self::fail('InventaireNonEnCoursException attendue (validation d\'un inventaire déjà ANNULE).');
        } catch (InventaireNonEnCoursException $exception) {
            self::assertSame('Un inventaire validé ne peut pas être modifié.', $exception->getMessage());
        }

        self::assertSame('ANNULE', $inventaire->getStatut(), 'Le statut ne doit pas avoir bougé après les deux tentatives refusées.');
    }

    private function creerMagasinJetable(): Magasin
    {
        $magasin = new Magasin();
        $magasin->setNomMagasin(sprintf('Magasin jetable UC-M6-03/04 %s', substr(uniqid(), -8)));
        $magasin->setEstActive(true);
        $this->entityManager->persist($magasin);
        $this->entityManager->flush();

        return $magasin;
    }

    private function creerProduitAvecStock(Magasin $magasin, string $quantite): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('T6P%s%02d', substr(uniqid(), -10), $this->compteur++),
            libelle: 'Produit jetable UC-M6-03/04',
            description: null,
            idMagasin: $magasin->getIdMagasin(),
        );

        $produit = $this->creerProduitUseCase->execute(null, $commande, 'testeur.uc-m6-03')->produit;

        $this->saisirEntreeStockUseCase->execute(
            new SaisirEntreeStockCommande(
                idMagasin: $magasin->getIdMagasin(),
                idFournisseur: $this->fournisseur->getIdFournisseur(),
                refLivraison: sprintf('T6%s', substr(uniqid(), -12)),
                dateAppro: new \DateTimeImmutable('2026-01-10'),
                lignes: [new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: $quantite)],
            ),
            'testeur.uc-m6-03',
        );

        return $produit;
    }

    /**
     * @param list<Produit> $produitsDansLOrdre
     *
     * @return list<array<string, mixed>>
     */
    private function lignesTrieesParProduit(Inventaire $inventaire, array $produitsDansLOrdre): array
    {
        $lignes = $this->connection->fetchAllAssociative(
            'SELECT * FROM LigneInventaire WHERE IDInventaire = ?',
            [$inventaire->getIdInventaire()],
        );

        $lignesParProduit = [];
        foreach ($lignes as $ligne) {
            $lignesParProduit[(string) $ligne['IDProduit']] = $ligne;
        }

        return array_map(
            static fn (Produit $produit): array => $lignesParProduit[(string) $produit->getIdProduit()],
            $produitsDansLOrdre,
        );
    }
}
