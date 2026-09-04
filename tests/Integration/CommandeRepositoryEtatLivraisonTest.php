<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerCommandeCommande;
use App\Application\Command\CreerModifierProduitCommande;
use App\Application\Command\LigneBonLivraisonCommande;
use App\Application\Command\LigneCommandeCommande;
use App\Application\Command\LigneEntreeStockCommande;
use App\Application\Command\LigneLivraisonSansBonCommandeCommande;
use App\Application\Command\SaisirEntreeStockCommande;
use App\Application\Command\ValiderBonLivraisonCommande;
use App\Application\Command\ValiderLivraisonSansBonCommandeCommande;
use App\Application\UseCase\CreerCommandeUseCase;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Application\UseCase\SaisirEntreeStockUseCase;
use App\Application\UseCase\ValiderBonLivraisonUseCase;
use App\Application\UseCase\ValiderLivraisonSansBonCommandeUseCase;
use App\Domain\Entity\Client;
use App\Domain\Entity\Commande;
use App\Domain\Entity\Fournisseur;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Service\EtatCommandeCalculateur;
use App\Domain\Service\PerimetreMagasin;
use App\Infrastructure\Repository\CommandeRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class CommandeRepositoryEtatLivraisonTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private CommandeRepository $commandeRepository;

    private EtatCommandeCalculateur $etatCommandeCalculateur;

    private CreerCommandeUseCase $creerCommandeUseCase;

    private CreerModifierProduitUseCase $creerProduitUseCase;

    private SaisirEntreeStockUseCase $saisirEntreeStockUseCase;

    private ValiderBonLivraisonUseCase $validerBonLivraisonUseCase;

    private ValiderLivraisonSansBonCommandeUseCase $validerLivraisonSansBonCommandeUseCase;

    private Magasin $magasin1;

    private Client $client;

    private Fournisseur $fournisseur;

    private int $compteur = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->commandeRepository = self::getContainer()->get(CommandeRepository::class);
        $this->etatCommandeCalculateur = self::getContainer()->get(EtatCommandeCalculateur::class);
        $this->creerCommandeUseCase = self::getContainer()->get(CreerCommandeUseCase::class);
        $this->creerProduitUseCase = self::getContainer()->get(CreerModifierProduitUseCase::class);
        $this->saisirEntreeStockUseCase = self::getContainer()->get(SaisirEntreeStockUseCase::class);
        $this->validerBonLivraisonUseCase = self::getContainer()->get(ValiderBonLivraisonUseCase::class);
        $this->validerLivraisonSansBonCommandeUseCase = self::getContainer()->get(ValiderLivraisonSansBonCommandeUseCase::class);

        $this->connection->beginTransaction();

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        $this->magasin1 = $magasin1;

        $client = new Client();
        $client->setNom('Client test état livraison '.substr(uniqid(), -8));
        $this->entityManager->persist($client);
        $this->entityManager->flush();
        $this->client = $client;

        $fournisseur = new Fournisseur();
        $fournisseur->setNomFournisseur('Fournisseur test état livraison '.substr(uniqid(), -8));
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

    public function testEtatNullRetourneLesTroisEtatsUniquementDesAlc(): void
    {
        $produit = $this->creerProduitJetable();
        $this->approvisionnerJetable($produit, 30);

        $commandeEnCours = $this->creerCommandeAlcJetable($produit, 10);
        $commandePartielle = $this->creerCommandeAlcJetable($produit, 10);
        $this->validerBLJetable($commandePartielle, $produit, 4);
        $commandeLivree = $this->creerCommandeAlcJetable($produit, 5);
        $this->validerBLJetable($commandeLivree, $produit, 5);

        // Une commande SBC (Cas 2) : ne doit JAMAIS apparaître, même avec état null.
        $this->creerLivraisonSansBcJetable($produit, 3);

        $perimetre = new PerimetreMagasin(estAdministrateur: true, idsMagasinsVisibles: []);
        $resultat = $this->commandeRepository->listerCandidatesEtatLivraisonVisiblesPar($perimetre, null, null);

        $idsAttendus = [
            $commandeEnCours->getIdCommande(),
            $commandePartielle->getIdCommande(),
            $commandeLivree->getIdCommande(),
        ];
        $idsObtenus = array_map(static fn (Commande $c): ?string => $c->getIdCommande(), $resultat);

        foreach ($idsAttendus as $idAttendu) {
            self::assertContains($idAttendu, $idsObtenus, 'Chaque commande ALC créée par ce test doit apparaître.');
        }

        $commandesSql = $this->connection->fetchAllAssociative(
            'SELECT type FROM Commande WHERE IDCommande IN (?)',
            [$idsObtenus],
            [\Doctrine\DBAL\ArrayParameterType::STRING],
        );
        foreach ($commandesSql as $ligne) {
            self::assertSame('ALC', $ligne['type'], 'Aucune commande non-ALC ne doit être retournée, quel que soit $etat.');
        }
    }

    public function testLetatDeChaqueCommandeCandidateEstCalculableParEtatCommandeCalculateur(): void
    {
        $produit = $this->creerProduitJetable();
        $this->approvisionnerJetable($produit, 30);

        $commandeEnCours = $this->creerCommandeAlcJetable($produit, 10);
        $commandePartielle = $this->creerCommandeAlcJetable($produit, 10);
        $this->validerBLJetable($commandePartielle, $produit, 4);

        $perimetre = new PerimetreMagasin(estAdministrateur: true, idsMagasinsVisibles: []);
        $resultat = $this->commandeRepository->listerCandidatesEtatLivraisonVisiblesPar($perimetre, null, null);

        $etatsParId = [];
        foreach ($resultat as $commande) {
            $etatsParId[(string) $commande->getIdCommande()] = $this->etatCommandeCalculateur->etatLivraison($commande);
        }

        self::assertSame('ENREGISTREE', $etatsParId[(string) $commandeEnCours->getIdCommande()] ?? null);
        self::assertSame('PARTIELLEMENT_LIVREE', $etatsParId[(string) $commandePartielle->getIdCommande()] ?? null);
    }

    public function testFiltreDateBornesIncluses(): void
    {
        $produit = $this->creerProduitJetable();

        $commandeAvant = $this->creerCommandeAlcJetableADate($produit, new \DateTimeImmutable('2020-01-01'));
        $commandeDansLaPeriode = $this->creerCommandeAlcJetableADate($produit, new \DateTimeImmutable('2020-06-15'));
        $commandeApres = $this->creerCommandeAlcJetableADate($produit, new \DateTimeImmutable('2020-12-31'));

        $perimetre = new PerimetreMagasin(estAdministrateur: true, idsMagasinsVisibles: []);
        $resultat = $this->commandeRepository->listerCandidatesEtatLivraisonVisiblesPar(
            $perimetre,
            new \DateTimeImmutable('2020-06-01 00:00:00'),
            new \DateTimeImmutable('2020-06-30 23:59:59'),
        );

        $idsObtenus = array_map(static fn (Commande $c): ?string => $c->getIdCommande(), $resultat);
        self::assertContains($commandeDansLaPeriode->getIdCommande(), $idsObtenus);
        self::assertNotContains($commandeAvant->getIdCommande(), $idsObtenus);
        self::assertNotContains($commandeApres->getIdCommande(), $idsObtenus);
    }

    /**
     * CORRECTIF (04/09/2026, pagination numérotée) : `listerCandidatesEtatLivraisonVisiblesPar()`
     * ne pagine plus elle-même (`$limite`/`$offset` retirés — l'appelant a
     * besoin de TOUTES les candidates pour compter/paginer par état, voir
     * son docblock) — ce test vérifie désormais uniquement le tri DESC et le
     * chargement eager du client, la pagination étant testée côté contrôleur.
     */
    public function testTrieParDateDescendanteEtChargeLeClientEnEager(): void
    {
        $produit = $this->creerProduitJetable();
        $c1 = $this->creerCommandeAlcJetableADate($produit, new \DateTimeImmutable('2099-03-01'));
        $c2 = $this->creerCommandeAlcJetableADate($produit, new \DateTimeImmutable('2099-03-02'));

        $this->entityManager->clear();

        $perimetre = new PerimetreMagasin(estAdministrateur: true, idsMagasinsVisibles: []);
        $resultat = $this->commandeRepository->listerCandidatesEtatLivraisonVisiblesPar($perimetre, null, null);

        self::assertSame($c2->getIdCommande(), $resultat[0]->getIdCommande(), 'DESC : la plus récente (2099-03-02) en premier.');
        self::assertSame($c1->getIdCommande(), $resultat[1]->getIdCommande());
        self::assertNotNull($resultat[0]->getClient());
        self::assertSame($this->client->getNom(), $resultat[0]->getClient()->getNom());
    }

    private function creerProduitJetable(): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('ETL%s%02d', substr(uniqid(), -8), $this->compteur++),
            libelle: 'Produit test état livraison',
            description: null,
            idMagasin: $this->magasin1->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.etat-livraison')->produit;
    }

    private function approvisionnerJetable(Produit $produit, int $quantite): void
    {
        $commande = new SaisirEntreeStockCommande(
            idMagasin: (string) $produit->getMagasin()?->getIdMagasin(),
            idFournisseur: $this->fournisseur->getIdFournisseur(),
            refLivraison: sprintf('APP%s%02d', substr(uniqid(), -8), $this->compteur++),
            dateAppro: new \DateTimeImmutable('2020-01-01'),
            lignes: [new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        $this->saisirEntreeStockUseCase->execute($commande, 'testeur.etat-livraison');
    }

    private function creerCommandeAlcJetable(Produit $produit, int $quantite): Commande
    {
        return $this->creerCommandeAlcJetableADate($produit, new \DateTimeImmutable('2020-06-15'), $quantite);
    }

    private function creerCommandeAlcJetableADate(Produit $produit, \DateTimeImmutable $date, int $quantite = 10): Commande
    {
        $commande = new CreerCommandeCommande(
            idClient: $this->client->getIdClient(),
            idMagasin: null,
            commun: false,
            dateCommande: $date,
            numeroBonCommande: sprintf('BC-ETL-%s%02d', substr(uniqid(), -8), $this->compteur++),
            lignes: [new LigneCommandeCommande(idProduit: (string) $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        return $this->creerCommandeUseCase->execute($commande, 'testeur.etat-livraison')->commande;
    }

    private function validerBLJetable(Commande $commande, Produit $produit, int $quantite): void
    {
        $donnees = new ValiderBonLivraisonCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2020-06-16'),
            idCommande: $commande->getIdCommande(),
            numBonLivraison: sprintf('BL-ETL-%s%02d', substr(uniqid(), -8), $this->compteur++),
            lignes: [new LigneBonLivraisonCommande(idProduit: (string) $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        $this->validerBonLivraisonUseCase->execute($commande, $donnees, 'testeur.etat-livraison');
    }

    private function creerLivraisonSansBcJetable(Produit $produit, int $quantite): void
    {
        $donnees = new ValiderLivraisonSansBonCommandeCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2020-06-15'),
            idClient: $this->client->getIdClient(),
            commun: false,
            numBonLivraison: sprintf('BL-SBC-ETL-%s%02d', substr(uniqid(), -8), $this->compteur++),
            lignes: [new LigneLivraisonSansBonCommandeCommande(idProduit: (string) $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        $this->validerLivraisonSansBonCommandeUseCase->execute($donnees, 'testeur.etat-livraison');
    }
}
