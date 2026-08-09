<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerModifierProduitCommande;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Domain\Entity\Inventaire;
use App\Domain\Entity\LigneInventaire;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Service\GenerateurNumeroInventaire;
use App\Infrastructure\Repository\InventaireRepository;
use App\Infrastructure\Repository\LigneInventaireRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Tâche 1 (M6, fondations) — tests d'intégration contre la vraie base pour :
 * - `InventaireRepository::existeEnCoursPour()` (RG-INV-02)
 * - `InventaireRepository::compterPourMagasinEtAnnee()` (support du générateur)
 * - `LigneInventaireRepository::trouverParInventaire()` (patron `LigneBLRepository`, M4)
 * - `GenerateurNumeroInventaire` câblé sur le vrai repository (au-delà du
 *   test unitaire avec repository mocké) : preuve que la séquence
 *   s'incrémente réellement après persistance.
 *
 * Patron de fixtures et isolation transactionnelle : `CommandeRepositoryRechercheTest`
 * (M4, sous-lot ⑤) — chaque test s'exécute dans une transaction DBAL ouverte
 * par setUp() et annulée par tearDown(), aucune entité créée ici ne persiste
 * réellement en base au-delà du test.
 *
 * Aucun use case de création d'inventaire n'existe encore à ce stade
 * (Tâche 1 = fondations pures, avant les use cases des tâches suivantes) :
 * les entités `Inventaire`/`LigneInventaire` sont donc construites et
 * persistées manuellement ici, contrairement au patron habituel
 * (construction via un vrai use case) — c'est le seul choix possible tant
 * que le use case de création n'existe pas.
 */
final class InventaireRepositoryTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private InventaireRepository $inventaireRepository;

    private LigneInventaireRepository $ligneInventaireRepository;

    private CreerModifierProduitUseCase $creerProduitUseCase;

    private Magasin $magasin1;

    private Magasin $magasin2;

    private int $compteur = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->inventaireRepository = self::getContainer()->get(InventaireRepository::class);
        $this->ligneInventaireRepository = self::getContainer()->get(LigneInventaireRepository::class);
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

    public function testExisteEnCoursPourEstFauxSansInventaireEnCours(): void
    {
        self::assertFalse($this->inventaireRepository->existeEnCoursPour($this->magasin1));
    }

    public function testExisteEnCoursPourEstVraiApresCreationDUnInventaireEnCours(): void
    {
        $this->creerInventaireJetable($this->magasin1, 'EN_COURS');

        self::assertTrue($this->inventaireRepository->existeEnCoursPour($this->magasin1));
    }

    public function testExisteEnCoursPourNeVoitPasUnInventaireValideOuAnnule(): void
    {
        $this->creerInventaireJetable($this->magasin1, 'VALIDE');
        $this->creerInventaireJetable($this->magasin1, 'ANNULE');

        self::assertFalse($this->inventaireRepository->existeEnCoursPour($this->magasin1));
    }

    public function testExisteEnCoursPourEstCloisonneParMagasin(): void
    {
        $this->creerInventaireJetable($this->magasin1, 'EN_COURS');

        self::assertFalse($this->inventaireRepository->existeEnCoursPour($this->magasin2));
    }

    public function testCompterPourMagasinEtAnneeCompteTousLesStatuts(): void
    {
        $anneeReference = 2031;
        self::assertSame(
            0,
            $this->inventaireRepository->compterPourMagasinEtAnnee($this->magasin1, $anneeReference),
            'Précondition : aucun inventaire ne doit déjà exister pour cette année de test dédiée.',
        );

        $this->creerInventaireJetable($this->magasin1, 'EN_COURS', $anneeReference);
        $this->creerInventaireJetable($this->magasin1, 'VALIDE', $anneeReference);
        $this->creerInventaireJetable($this->magasin1, 'ANNULE', $anneeReference);

        self::assertSame(
            3,
            $this->inventaireRepository->compterPourMagasinEtAnnee($this->magasin1, $anneeReference),
        );
    }

    public function testCompterPourMagasinEtAnneeEstCloisonneParMagasinEtAnnee(): void
    {
        $anneeReference = 2032;
        $this->creerInventaireJetable($this->magasin1, 'EN_COURS', $anneeReference);
        $this->creerInventaireJetable($this->magasin2, 'EN_COURS', $anneeReference);
        $this->creerInventaireJetable($this->magasin1, 'EN_COURS', $anneeReference - 1);

        self::assertSame(1, $this->inventaireRepository->compterPourMagasinEtAnnee($this->magasin1, $anneeReference));
    }

    public function testGenerateurNumeroInventaireIncrementeLaSequenceEntreDeuxAppelsReels(): void
    {
        $anneeReference = 2033;
        $generateur = new GenerateurNumeroInventaire($this->inventaireRepository);

        $premierNumero = $generateur->generer($this->magasin1, new \DateTimeImmutable(sprintf('%d-06-01', $anneeReference)));
        self::assertSame(sprintf('INV-%s-%d-0001', $this->magasin1->getIdMagasin(), $anneeReference), $premierNumero);

        $this->creerInventaireJetable($this->magasin1, 'EN_COURS', $anneeReference);

        $secondNumero = $generateur->generer($this->magasin1, new \DateTimeImmutable(sprintf('%d-06-02', $anneeReference)));
        self::assertSame(sprintf('INV-%s-%d-0002', $this->magasin1->getIdMagasin(), $anneeReference), $secondNumero);
    }

    public function testTrouverParInventaireRetourneUniquementLesLignesDeLInventaireDonne(): void
    {
        $inventaire1 = $this->creerInventaireJetable($this->magasin1, 'EN_COURS');
        $inventaire2 = $this->creerInventaireJetable($this->magasin1, 'EN_COURS');

        $produit1 = $this->creerProduitJetable($this->magasin1);
        $produit2 = $this->creerProduitJetable($this->magasin1);
        $produit3 = $this->creerProduitJetable($this->magasin1);

        $ligne1 = $this->creerLigneInventaireJetable($inventaire1, $produit1);
        $ligne2 = $this->creerLigneInventaireJetable($inventaire1, $produit2);
        $this->creerLigneInventaireJetable($inventaire2, $produit3);

        $resultats = $this->ligneInventaireRepository->trouverParInventaire($inventaire1);

        self::assertCount(2, $resultats);
        $idsResultats = array_map(static fn (LigneInventaire $l): ?string => $l->getIdLigneInventaire(), $resultats);
        self::assertContains($ligne1->getIdLigneInventaire(), $idsResultats);
        self::assertContains($ligne2->getIdLigneInventaire(), $idsResultats);
    }

    public function testTrouverParInventaireRetourneUnTableauVideSansLigne(): void
    {
        $inventaire = $this->creerInventaireJetable($this->magasin1, 'EN_COURS');

        self::assertSame([], $this->ligneInventaireRepository->trouverParInventaire($inventaire));
    }

    private function creerInventaireJetable(Magasin $magasin, string $statut, ?int $annee = null): Inventaire
    {
        $date = null !== $annee
            ? new \DateTimeImmutable(sprintf('%d-01-15', $annee))
            : new \DateTimeImmutable('today');

        $inventaire = new Inventaire();
        $inventaire->setNumInventaire($this->numeroJetable());
        $inventaire->setMagasin($magasin);
        $inventaire->setStatut($statut);
        $inventaire->setDateInventaire($date);
        $inventaire->setSaisiPar('testeur.t1-m6');
        $inventaire->setSaisiLe($date);

        $this->entityManager->persist($inventaire);
        $this->entityManager->flush();

        return $inventaire;
    }

    private function creerLigneInventaireJetable(Inventaire $inventaire, Produit $produit): LigneInventaire
    {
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

    private function creerProduitJetable(Magasin $magasin): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('T1P%s%02d', substr(uniqid(), -10), $this->compteur++),
            libelle: 'Produit jetable T1-M6',
            description: null,
            idMagasin: $magasin->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.t1-m6')->produit;
    }

    private function numeroJetable(): string
    {
        return sprintf('INVTEST-%s%02d', substr(uniqid(), -10), $this->compteur++);
    }
}
