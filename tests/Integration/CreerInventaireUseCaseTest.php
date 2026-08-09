<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerInventaireCommande;
use App\Application\Command\CreerModifierProduitCommande;
use App\Application\Command\LigneEntreeStockCommande;
use App\Application\Command\LigneInventaireCommande;
use App\Application\Command\SaisirEntreeStockCommande;
use App\Application\UseCase\CreerInventaireUseCase;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Application\UseCase\SaisirEntreeStockUseCase;
use App\Domain\Entity\Fournisseur;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Exception\InventaireEnCoursException;
use App\Domain\Exception\MagasinObligatoireException;
use App\Domain\Exception\ProduitDejaDansInventaireException;
use App\Domain\Exception\ProduitMagasinIncompatibleException;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * UC-M6-01 (Tâche 2 du plan M6) — création d'un inventaire, contre la vraie
 * base et la vraie table `AuditLog`. Patron de fixtures et d'isolation
 * transactionnelle : `SaisirEntreeStockUseCaseTest` (M3).
 *
 * Un magasin JETABLE (pas `magasin1`/`magasin2` réels, qui portent
 * respectivement 368/906 produits en base de test) est utilisé pour les cas
 * « tout le magasin » : la liste de produits attendue reste petite et
 * prévisible. `magasin1`/`magasin2` réels ne servent qu'aux cas nécessitant
 * DEUX magasins distincts déjà connus (RG-INV-04).
 */
final class CreerInventaireUseCaseTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private CreerInventaireUseCase $useCase;

    private CreerModifierProduitUseCase $creerProduitUseCase;

    private SaisirEntreeStockUseCase $saisirEntreeStockUseCase;

    private Magasin $magasin1;

    private Magasin $magasin2;

    private Fournisseur $fournisseur;

    private int $compteur = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->useCase = self::getContainer()->get(CreerInventaireUseCase::class);
        $this->creerProduitUseCase = self::getContainer()->get(CreerModifierProduitUseCase::class);
        $this->saisirEntreeStockUseCase = self::getContainer()->get(SaisirEntreeStockUseCase::class);

        $this->connection->beginTransaction();

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        $magasin2 = $this->entityManager->getRepository(Magasin::class)->find('2');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        self::assertInstanceOf(Magasin::class, $magasin2, 'Précondition : le magasin 2 doit exister.');
        $this->magasin1 = $magasin1;
        $this->magasin2 = $magasin2;

        $fournisseur = new Fournisseur();
        $fournisseur->setNomFournisseur('Fournisseur de test UC-M6-01');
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
     * Mode sélection (RG-INV-01) : l'en-tête et les deux lignes choisies
     * sont enregistrées, `QtéThéorique` figée à 0 (aucun mouvement de stock
     * pour ces produits jetables), `Référence`/`Libellé` copiés, numéro au
     * format `INV-{IDMagasin}-{année}-{séquence}`, une entrée d'audit
     * CREATION.
     */
    public function testUneCreationEnModeSelectionEnregistreLEnTeteEtLesLignesChoisies(): void
    {
        $magasin = $this->creerMagasinJetable();
        $produit1 = $this->creerProduitJetable($magasin);
        $produit2 = $this->creerProduitJetable($magasin);

        $commande = new CreerInventaireCommande(
            idMagasin: $magasin->getIdMagasin(),
            date: new \DateTimeImmutable('2026-02-01'),
            commentaire: 'Comptage annuel',
            lignes: [
                new LigneInventaireCommande(idProduit: $produit1->getIdProduit()),
                new LigneInventaireCommande(idProduit: $produit2->getIdProduit()),
            ],
        );

        $inventaire = $this->useCase->execute($commande, 'testeur.uc-m6-01');

        self::assertNotNull($inventaire->getIdInventaire());
        self::assertMatchesRegularExpression(
            sprintf('/^INV-%s-2026-\d{4}$/', preg_quote((string) $magasin->getIdMagasin(), '/')),
            (string) $inventaire->getNumInventaire(),
        );
        self::assertSame('EN_COURS', $inventaire->getStatut());
        self::assertSame('2026-02-01', $inventaire->getDateInventaire()?->format('Y-m-d'));
        self::assertSame('Comptage annuel', $inventaire->getCommentaire());
        self::assertSame('testeur.uc-m6-01', $inventaire->getSaisiPar());
        self::assertNotNull($inventaire->getSaisiLe());

        $lignes = $this->connection->fetchAllAssociative(
            'SELECT * FROM LigneInventaire WHERE IDInventaire = ? ORDER BY IDLigneInventaire ASC',
            [$inventaire->getIdInventaire()],
        );
        self::assertCount(2, $lignes);
        self::assertSame($produit1->getIdProduit(), (string) $lignes[0]['IDProduit']);
        self::assertSame($produit1->getReference(), $lignes[0]['Référence']);
        self::assertSame($produit1->getLibelle(), $lignes[0]['Libellé']);
        self::assertSame('0', (string) $lignes[0]['QtéThéorique'], 'Aucun mouvement de stock pour ce produit jetable.');
        self::assertNull($lignes[0]['QtéComptée']);

        $audits = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Entite = ? AND IDEntite = ?',
            ['Inventaire', $inventaire->getIdInventaire()],
        );
        self::assertCount(1, $audits);
        self::assertSame('CREATION', $audits[0]['Action']);
        self::assertSame('SYMFONY', $audits[0]['Application']);
    }

    /**
     * Mode « tout le magasin » (lignes vides/absentes) : une ligne par
     * produit du magasin, aucun autre.
     */
    public function testUneCreationSansLignesPeupleToutLeMagasin(): void
    {
        $magasin = $this->creerMagasinJetable();
        $produit1 = $this->creerProduitJetable($magasin);
        $produit2 = $this->creerProduitJetable($magasin);
        $produit3 = $this->creerProduitJetable($magasin);

        $commande = new CreerInventaireCommande(
            idMagasin: $magasin->getIdMagasin(),
            date: null,
            commentaire: null,
            lignes: [],
        );

        $inventaire = $this->useCase->execute($commande, 'testeur.uc-m6-01');

        $lignes = $this->connection->fetchAllAssociative(
            'SELECT IDProduit FROM LigneInventaire WHERE IDInventaire = ?',
            [$inventaire->getIdInventaire()],
        );
        self::assertCount(3, $lignes);
        $idsProduits = array_map(static fn (array $ligne): string => (string) $ligne['IDProduit'], $lignes);
        sort($idsProduits);
        $attendus = [$produit1->getIdProduit(), $produit2->getIdProduit(), $produit3->getIdProduit()];
        sort($attendus);
        self::assertSame($attendus, $idsProduits);

        // Absence de $commande->date : DateInventaire = aujourd'hui.
        self::assertSame((new \DateTimeImmutable())->format('Y-m-d'), $inventaire->getDateInventaire()?->format('Y-m-d'));
    }

    /**
     * `QtéThéorique` reflète le vrai `Stock.QtéEnStock` au moment de la
     * création — lecture SIMPLE, sans verrou (brief Tâche 2), pas
     * systématiquement 0.
     */
    public function testQteTheoriqueRefleteLeStockReelAuMomentDeLaCreation(): void
    {
        $magasin = $this->creerMagasinJetable();
        $produit = $this->creerProduitJetable($magasin);

        $this->saisirEntreeStockUseCase->execute(
            new SaisirEntreeStockCommande(
                idMagasin: $magasin->getIdMagasin(),
                idFournisseur: $this->fournisseur->getIdFournisseur(),
                refLivraison: sprintf('T6%s', substr(uniqid(), -12)),
                dateAppro: new \DateTimeImmutable('2026-01-10'),
                lignes: [new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: '42')],
            ),
            'testeur.uc-m6-01',
        );

        $commande = new CreerInventaireCommande(
            idMagasin: $magasin->getIdMagasin(),
            date: null,
            commentaire: null,
            lignes: [new LigneInventaireCommande(idProduit: $produit->getIdProduit())],
        );

        $inventaire = $this->useCase->execute($commande, 'testeur.uc-m6-01');

        $ligne = $this->connection->fetchAssociative(
            'SELECT QtéThéorique FROM LigneInventaire WHERE IDInventaire = ?',
            [$inventaire->getIdInventaire()],
        );
        self::assertNotFalse($ligne);
        self::assertSame('42', (string) $ligne['QtéThéorique']);
    }

    /**
     * RG-INV-02 : un second inventaire EN_COURS pour le même magasin est
     * refusé, message exact interpolant le numéro de l'inventaire déjà en
     * cours, rien n'est écrit pour la seconde tentative.
     */
    public function testUnSecondInventaireEnCoursPourLeMemeMagasinEstRefuse(): void
    {
        $magasin = $this->creerMagasinJetable();

        $premier = $this->useCase->execute(
            new CreerInventaireCommande(idMagasin: $magasin->getIdMagasin(), date: null, commentaire: null, lignes: []),
            'testeur.uc-m6-01',
        );

        try {
            $this->useCase->execute(
                new CreerInventaireCommande(idMagasin: $magasin->getIdMagasin(), date: null, commentaire: null, lignes: []),
                'testeur.uc-m6-01',
            );
            self::fail('InventaireEnCoursException attendue.');
        } catch (InventaireEnCoursException $exception) {
            self::assertSame(
                sprintf('Un inventaire est déjà en cours pour ce magasin (%s).', $premier->getNumInventaire()),
                $exception->getMessage(),
            );
        }

        $nombreInventaires = $this->connection->fetchOne(
            'SELECT COUNT(*) FROM Inventaire WHERE IDMagasin = ?',
            [$magasin->getIdMagasin()],
        );
        self::assertSame(1, (int) $nombreInventaires, 'La seconde tentative ne doit avoir rien inséré.');
    }

    /**
     * RG-INV-04 : un produit d'un AUTRE magasin soumis en mode sélection est
     * refusé, message exact (nom du magasin de l'inventaire), rien n'est
     * écrit.
     */
    public function testUnProduitDUnAutreMagasinEnModeSelectionEstRefuse(): void
    {
        $produitAutreMagasin = $this->creerProduitJetable($this->magasin2);

        $commande = new CreerInventaireCommande(
            idMagasin: $this->magasin1->getIdMagasin(),
            date: null,
            commentaire: null,
            lignes: [new LigneInventaireCommande(idProduit: $produitAutreMagasin->getIdProduit())],
        );

        try {
            $this->useCase->execute($commande, 'testeur.uc-m6-01');
            self::fail('ProduitMagasinIncompatibleException attendue.');
        } catch (ProduitMagasinIncompatibleException $exception) {
            self::assertSame(
                sprintf('Ce produit appartient au magasin %s.', $this->magasin1->getNomMagasin()),
                $exception->getMessage(),
            );
        }

        $nombreInventaires = $this->connection->fetchOne(
            'SELECT COUNT(*) FROM Inventaire WHERE IDMagasin = ?',
            [$this->magasin1->getIdMagasin()],
        );
        self::assertSame(0, (int) $nombreInventaires);
    }

    /**
     * RG-INV-03 : le même idProduit soumis deux fois en mode sélection est
     * refusé (défense contre un formulaire soumis en double), rien n'est
     * écrit.
     */
    public function testLeMemeProduitSoumisDeuxFoisEnModeSelectionEstRefuse(): void
    {
        $magasin = $this->creerMagasinJetable();
        $produit = $this->creerProduitJetable($magasin);

        $commande = new CreerInventaireCommande(
            idMagasin: $magasin->getIdMagasin(),
            date: null,
            commentaire: null,
            lignes: [
                new LigneInventaireCommande(idProduit: $produit->getIdProduit()),
                new LigneInventaireCommande(idProduit: $produit->getIdProduit()),
            ],
        );

        try {
            $this->useCase->execute($commande, 'testeur.uc-m6-01');
            self::fail('ProduitDejaDansInventaireException attendue.');
        } catch (ProduitDejaDansInventaireException $exception) {
            self::assertSame('Ce produit figure déjà dans l\'inventaire.', $exception->getMessage());
        }

        $nombreInventaires = $this->connection->fetchOne(
            'SELECT COUNT(*) FROM Inventaire WHERE IDMagasin = ?',
            [$magasin->getIdMagasin()],
        );
        self::assertSame(0, (int) $nombreInventaires);
    }

    /**
     * RG-INV-01 : magasin manquant, message réutilisé de
     * `MagasinObligatoireException::pourEntreeStock()` (docblock de
     * `CreerInventaireCommande`), rien n'est écrit.
     */
    public function testUneCreationSansMagasinEstRefusee(): void
    {
        $commande = new CreerInventaireCommande(idMagasin: null, date: null, commentaire: null, lignes: []);

        try {
            $this->useCase->execute($commande, 'testeur.uc-m6-01');
            self::fail('MagasinObligatoireException attendue.');
        } catch (MagasinObligatoireException $exception) {
            self::assertSame('Veuillez sélectionner un magasin.', $exception->getMessage());
        }

        $nombreInventaires = $this->connection->fetchOne('SELECT COUNT(*) FROM Inventaire');
        self::assertSame(0, (int) $nombreInventaires);
    }

    private function creerMagasinJetable(): Magasin
    {
        $magasin = new Magasin();
        $magasin->setNomMagasin(sprintf('Magasin jetable UC-M6-01 %s', substr(uniqid(), -8)));
        $magasin->setEstActive(true);
        $this->entityManager->persist($magasin);
        $this->entityManager->flush();

        return $magasin;
    }

    private function creerProduitJetable(Magasin $magasin): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('T6P%s%02d', substr(uniqid(), -10), $this->compteur++),
            libelle: 'Produit jetable UC-M6-01',
            description: null,
            idMagasin: $magasin->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.uc-m6-01')->produit;
    }
}
