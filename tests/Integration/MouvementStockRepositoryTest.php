<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerModifierProduitCommande;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Service\DemandeMouvement;
use App\Domain\Service\GestionnaireStock;
use App\Infrastructure\Repository\MouvementStockRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Task 1 (module M8 — Éditions & Exports) : couverture minimale de
 * `MouvementStockRepository::rechercherParPeriode()`, nouvelle méthode de
 * lecture seule utilisée par UC-M8-02 (export) et UC-M8-03 (état de stock).
 * La couverture HTTP complète des écrans viendra aux Tâches 5/6 — ce fichier
 * valide seulement le filtre périmètre, le filtre date et le filtre produit.
 *
 * Les mouvements de test passent par `GestionnaireStock::enregistrerMouvement()`
 * — CLAUDE.md règle 4 / AR-03 (tests/Architecture/GestionnaireStockExclusivityTest.php)
 * interdisent de construire `new MouvementStock(...)` en dehors de
 * `GestionnaireStock`, y compris en fixture de test. `SaisiLe` est toujours
 * l'instant de l'appel (non paramétrable) : le filtre date est donc vérifié
 * par une fenêtre relative à « maintenant » plutôt qu'à des dates fixes du
 * passé.
 *
 * ISOLATION — même patron que `SaisirEntreeStockUseCaseTest` : transaction
 * DBAL ouverte en setUp(), annulée en tearDown().
 */
final class MouvementStockRepositoryTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private MouvementStockRepository $mouvementStockRepository;

    private GestionnaireStock $gestionnaireStock;

    private CreerModifierProduitUseCase $creerProduitUseCase;

    private Magasin $magasin1;

    private Magasin $magasin2;

    private int $compteur = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->mouvementStockRepository = self::getContainer()->get(MouvementStockRepository::class);
        $this->gestionnaireStock = self::getContainer()->get(GestionnaireStock::class);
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
        self::assertSame([], $this->mouvementStockRepository->rechercherParPeriode(null, null, []));
    }

    public function testLeFiltrePerimetreDateEtProduitCombinesRenvoientLesBonsMouvementsTriesParIdDesc(): void
    {
        $produit1 = $this->creerProduitJetable($this->magasin1);
        $produit2 = $this->creerProduitJetable($this->magasin1);
        $produitAutreMagasin = $this->creerProduitJetable($this->magasin2);

        $m1 = $this->creerMouvement($produit1);
        $m2 = $this->creerMouvement($produit1);
        // Même magasin, même fenêtre, mais produit2 (exclu par le filtre produit).
        $this->creerMouvement($produit2);
        // Magasin non visible (exclu par le filtre périmètre).
        $this->creerMouvement($produitAutreMagasin);

        $ilYAUneHeure = new \DateTimeImmutable('-1 hour');
        $dansUneHeure = new \DateTimeImmutable('+1 hour');

        $resultat = $this->mouvementStockRepository->rechercherParPeriode(
            $ilYAUneHeure,
            $dansUneHeure,
            [$this->magasin1],
            $produit1,
        );

        self::assertCount(2, $resultat);
        self::assertSame($m2->getIdMouvement(), $resultat[0]->getIdMouvement(), 'Le plus récent doit sortir en premier.');
        self::assertSame($m1->getIdMouvement(), $resultat[1]->getIdMouvement());

        // Fenêtre future exclusive : aucun mouvement ne peut y être « déjà » saisi.
        $resultatHorsFenetre = $this->mouvementStockRepository->rechercherParPeriode(
            $dansUneHeure,
            new \DateTimeImmutable('+2 hours'),
            [$this->magasin1],
        );
        self::assertSame([], $resultatHorsFenetre);
    }

    private function creerProduitJetable(Magasin $magasin): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('T8M%s%02d', substr(uniqid('', true), -8), $this->compteur++),
            libelle: 'Produit jetable Task1-M8',
            description: null,
            idMagasin: $magasin->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.m8-task1')->produit;
    }

    private function creerMouvement(Produit $produit): \App\Domain\Entity\MouvementStock
    {
        return $this->gestionnaireStock->enregistrerMouvement(new DemandeMouvement(
            produit: $produit,
            sens: 'E',
            quantite: '1',
            typeMouvement: 'AJUSTEMENT',
            origine: 'MANUEL',
            application: 'SYMFONY',
            typeDocumentSource: 'INVENTAIRE',
            saisiPar: 'testeur.m8-task1',
        ));
    }
}
