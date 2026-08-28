<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerModifierProduitCommande;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Service\PerimetreMagasin;
use App\Infrastructure\Repository\ProduitRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ProduitRepositoryEtatStockTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private ProduitRepository $produitRepository;

    private CreerModifierProduitUseCase $creerProduitUseCase;

    private Magasin $magasin1;

    private int $compteur = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->produitRepository = self::getContainer()->get(ProduitRepository::class);
        $this->creerProduitUseCase = self::getContainer()->get(CreerModifierProduitUseCase::class);

        $this->connection->beginTransaction();

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        $this->magasin1 = $magasin1;
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testLimiteEtOffsetPaginent(): void
    {
        $references = [];
        for ($i = 0; $i < 3; ++$i) {
            $references[] = $this->creerProduitJetable()->getReference();
        }
        sort($references);

        $perimetre = new PerimetreMagasin(estAdministrateur: true, idsMagasinsVisibles: []);

        // Tri ASC par référence (comportement inchangé de la méthode) — sur
        // un jeu de données partagé avec le reste du projet, on vérifie
        // seulement que limite/offset renvoient bien des tranches distinctes
        // et non-chevauchantes de la MÊME taille demandée, pas des valeurs
        // absolues.
        $page1 = $this->produitRepository->listerVisiblesPar($perimetre, limite: 2, offset: 0);
        $page2 = $this->produitRepository->listerVisiblesPar($perimetre, limite: 2, offset: 2);

        self::assertCount(2, $page1);
        self::assertCount(2, $page2);

        $idsPage1 = array_map(static fn (Produit $p): ?string => $p->getIdProduit(), $page1);
        $idsPage2 = array_map(static fn (Produit $p): ?string => $p->getIdProduit(), $page2);
        self::assertEmpty(array_intersect($idsPage1, $idsPage2), 'Deux pages distinctes ne doivent jamais se recouper.');
    }

    public function testLeMagasinEstChargeEnEager(): void
    {
        $produit = $this->creerProduitJetable();

        $this->entityManager->clear();

        $perimetre = new PerimetreMagasin(estAdministrateur: true, idsMagasinsVisibles: []);
        $resultat = $this->produitRepository->listerVisiblesPar($perimetre, limite: 5000, offset: 0);

        $trouve = null;
        foreach ($resultat as $candidat) {
            if ($candidat->getIdProduit() === $produit->getIdProduit()) {
                $trouve = $candidat;
            }
        }

        self::assertNotNull($trouve);
        self::assertNotNull($trouve->getMagasin());
        self::assertSame($this->magasin1->getNomMagasin(), $trouve->getMagasin()->getNomMagasin());
    }

    public function testSansLimiteNiOffsetLeComportementExistantEstInchange(): void
    {
        $produit = $this->creerProduitJetable();

        $perimetre = new PerimetreMagasin(estAdministrateur: true, idsMagasinsVisibles: []);
        $resultat = $this->produitRepository->listerVisiblesPar($perimetre);

        $ids = array_map(static fn (Produit $p): ?string => $p->getIdProduit(), $resultat);
        self::assertContains($produit->getIdProduit(), $ids, 'Sans limite/offset, tous les produits visibles doivent toujours être retournés.');
    }

    private function creerProduitJetable(): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('ETS%s%02d', substr(uniqid(), -8), $this->compteur++),
            libelle: 'Produit test état stock',
            description: null,
            idMagasin: $this->magasin1->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.etat-stock')->produit;
    }
}
