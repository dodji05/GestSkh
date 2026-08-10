<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerModifierProduitCommande;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Infrastructure\Repository\StockRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Task 1 (module M8 — Éditions & Exports) : couverture minimale de
 * `StockRepository::trouverEtatStockPourMagasins()`, nouvelle méthode de
 * consultation NON verrouillée utilisée par UC-M8-02 (export) et UC-M8-03
 * (état de stock). La couverture HTTP complète des écrans viendra aux
 * Tâches 5/6 — ce fichier valide seulement le filtre périmètre et le tri.
 *
 * La ligne Stock (à zéro) de chaque produit jetable est créée par
 * `CreerModifierProduitUseCase` lui-même via `GestionnaireStock::initialiserStock()`
 * (RG-REF-05) — AR-03 (tests/Architecture/GestionnaireStockExclusivityTest.php)
 * interdit à ce fichier d'appeler `->setQuantiteEnStock()` directement, y
 * compris en fixture de test : on ne teste donc que le filtre périmètre/tri
 * sur les lignes Stock à zéro déjà créées par le chemin applicatif normal.
 *
 * ISOLATION — même patron que `SaisirEntreeStockUseCaseTest` : transaction
 * DBAL ouverte en setUp(), annulée en tearDown().
 */
final class StockRepositoryTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private StockRepository $stockRepository;

    private CreerModifierProduitUseCase $creerProduitUseCase;

    private Magasin $magasin1;

    private Magasin $magasin2;

    private int $compteur = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->stockRepository = self::getContainer()->get(StockRepository::class);
        $this->creerProduitUseCase = self::getContainer()->get(CreerModifierProduitUseCase::class);

        $this->connection->beginTransaction();

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        $magasin2 = $this->entityManager->getRepository(Magasin::class)->find('2');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        self::assertInstanceOf(Magasin::class, $magasin2, 'Précondition : le magasin 2 doit exister.');
        $this->magasin1 = $magasin1;
        $this->magasin2 = $magasin2;
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testMagasinsVisiblesVideRenvoieUnTableauVideSansRequeteInInvalide(): void
    {
        self::assertSame([], $this->stockRepository->trouverEtatStockPourMagasins([]));
    }

    public function testLeFiltrePerimetreNeRenvoieQueLesStocksDesMagasinsVisiblesTriesParReference(): void
    {
        $produitA = $this->creerProduitJetable($this->magasin1, 'Z');
        $produitB = $this->creerProduitJetable($this->magasin1, 'A');
        $produitAutreMagasin = $this->creerProduitJetable($this->magasin2, 'M');

        $resultat = $this->stockRepository->trouverEtatStockPourMagasins([$this->magasin1]);

        $referencesResultat = array_map(
            static fn ($stock) => $stock->getProduit()?->getReference(),
            $resultat,
        );

        self::assertContains($produitA->getReference(), $referencesResultat);
        self::assertContains($produitB->getReference(), $referencesResultat);
        self::assertNotContains(
            $produitAutreMagasin->getReference(),
            $referencesResultat,
            'Le filtre périmètre ne doit renvoyer que les stocks des magasins visibles.',
        );

        $positionA = array_search($produitA->getReference(), $referencesResultat, true);
        $positionB = array_search($produitB->getReference(), $referencesResultat, true);
        self::assertLessThan($positionA, $positionB, 'Tri croissant par référence produit (ORDER BY p.reference ASC).');
    }

    private function creerProduitJetable(Magasin $magasin, string $suffixeReference): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('T8S%s%s%02d', $suffixeReference, substr(uniqid('', true), -8), $this->compteur++),
            libelle: 'Produit jetable Task1-M8',
            description: null,
            idMagasin: $magasin->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.m8-task1')->produit;
    }
}
