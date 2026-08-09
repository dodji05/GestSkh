<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Domain\Entity\BonLivraison;
use App\Domain\Entity\Client;
use App\Domain\Entity\Commande;
use App\Domain\Entity\LigneBL;
use App\Domain\Entity\LigneCde;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Infrastructure\Repository\LigneBLRepository;
use App\Infrastructure\Repository\LigneCdeRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Task 1 (M4, sous-lot ①) — les deux agrégations `quantiteCommandeeParProduit()`
 * / `quantiteLivreeParProduit()` sont réutilisées à la fois par RG-VTE-20
 * (validation du BL, Tâche 3) et par `PreparerBonLivraisonUseCase` (calcul du
 * restant à livrer) : un DQL faux ici se propagerait silencieusement partout.
 * `quantiteLivreeParProduit()` en particulier joint `LigneBL.bonLivraison.commande`
 * (Dictionnaire A.4 : aucun lien direct `LigneBL` → `LigneCde`/`Commande`) —
 * assez non trivial pour justifier une preuve directe contre la vraie base
 * plutôt qu'une confiance aveugle dans le DQL (brief Tâche 1 : « à ta
 * discrétion »).
 *
 * Même isolation transactionnelle que `GestionnaireStockTest` (M3/M5) :
 * chaque test tourne dans une transaction DBAL ouverte par setUp() et annulée
 * par tearDown() — les entités créées ici (Client, Commande, LigneCde,
 * BonLivraison, LigneBL) ne laissent donc aucun résidu.
 */
final class AgregationLignesVenteRepositoryTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private LigneCdeRepository $ligneCdeRepository;
    private LigneBLRepository $ligneBLRepository;
    private int $compteurReferences = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->ligneCdeRepository = self::getContainer()->get(LigneCdeRepository::class);
        $this->ligneBLRepository = self::getContainer()->get(LigneBLRepository::class);

        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    /**
     * Aucune ligne pour le couple (commande, produit) : les deux méthodes
     * doivent renvoyer `0`, jamais `null` (contrat documenté sur les deux
     * méthodes — l'appelant fait de l'arithmétique directe sur le résultat).
     */
    public function testRenvoieZeroSansAucuneLigne(): void
    {
        $magasin = $this->trouverMagasin();
        $produit = $this->creerProduitJetable($magasin);
        $client = $this->creerClientJetable();
        $commande = $this->creerCommande($client, $magasin);

        self::assertSame(0, $this->ligneCdeRepository->quantiteCommandeeParProduit($commande, $produit));
        self::assertSame(0, $this->ligneBLRepository->quantiteLivreeParProduit($commande, $produit));
    }

    /**
     * Deux lignes de commande sur le même produit (même couple IDCommande/
     * IDProduit) : `quantiteCommandeeParProduit()` doit les sommer, pas se
     * limiter à la première.
     */
    public function testSommeLesLignesDeCommandeDuMemeProduit(): void
    {
        $magasin = $this->trouverMagasin();
        $produit = $this->creerProduitJetable($magasin);
        $client = $this->creerClientJetable();
        $commande = $this->creerCommande($client, $magasin);

        $this->creerLigneCde($commande, $produit, 7);
        $this->creerLigneCde($commande, $produit, 3);

        self::assertSame(10, $this->ligneCdeRepository->quantiteCommandeeParProduit($commande, $produit));
    }

    /**
     * `LigneBL` n'a aucun lien direct vers `Commande` (Dictionnaire A.4) : la
     * jointure `LigneBL.bonLivraison.commande` doit correctement remonter
     * jusqu'à la commande, à travers deux BL distincts rattachés à la même
     * commande — preuve que la somme traverse bien tous les BL, pas
     * seulement le dernier.
     */
    public function testSommeLesLignesLivreesATraversPlusieursBonsDeLivraison(): void
    {
        $magasin = $this->trouverMagasin();
        $produit = $this->creerProduitJetable($magasin);
        $client = $this->creerClientJetable();
        $commande = $this->creerCommande($client, $magasin);

        $bl1 = $this->creerBonLivraison($commande, $magasin);
        $this->creerLigneBL($bl1, $produit, '4');

        $bl2 = $this->creerBonLivraison($commande, $magasin);
        $this->creerLigneBL($bl2, $produit, '5');

        self::assertSame(9, $this->ligneBLRepository->quantiteLivreeParProduit($commande, $produit));
    }

    /**
     * Une ligne de commande/BL sur un AUTRE produit ne doit pas contaminer le
     * total du produit interrogé — preuve que le filtre `l.produit = :produit`
     * est bien appliqué, pas juste le filtre sur la commande.
     */
    public function testIgnoreLesLignesDunAutreProduit(): void
    {
        $magasin = $this->trouverMagasin();
        $produitCible = $this->creerProduitJetable($magasin);
        $autreProduit = $this->creerProduitJetable($magasin);
        $client = $this->creerClientJetable();
        $commande = $this->creerCommande($client, $magasin);

        $this->creerLigneCde($commande, $produitCible, 6);
        $this->creerLigneCde($commande, $autreProduit, 99);

        $bl = $this->creerBonLivraison($commande, $magasin);
        $this->creerLigneBL($bl, $produitCible, '2');
        $this->creerLigneBL($bl, $autreProduit, '99');

        self::assertSame(6, $this->ligneCdeRepository->quantiteCommandeeParProduit($commande, $produitCible));
        self::assertSame(2, $this->ligneBLRepository->quantiteLivreeParProduit($commande, $produitCible));
    }

    /**
     * `trouverParBonLivraison()` (Tâche 1, sous-lot ④) doit renvoyer toutes
     * les lignes du BL interrogé et aucune ligne d'un autre BL de la même
     * commande — preuve que le filtre porte bien sur `l.bonLivraison`, pas
     * sur la commande via une jointure implicite.
     */
    public function testTrouveLesLignesDuBonLivraisonSansContaminationDunAutreBL(): void
    {
        $magasin = $this->trouverMagasin();
        $produit = $this->creerProduitJetable($magasin);
        $autreProduit = $this->creerProduitJetable($magasin);
        $client = $this->creerClientJetable();
        $commande = $this->creerCommande($client, $magasin);

        $bl1 = $this->creerBonLivraison($commande, $magasin);
        $ligne1 = $this->creerLigneBL($bl1, $produit, '4');
        $ligne2 = $this->creerLigneBL($bl1, $autreProduit, '6');

        $bl2 = $this->creerBonLivraison($commande, $magasin);
        $this->creerLigneBL($bl2, $produit, '99');

        $lignes = $this->ligneBLRepository->trouverParBonLivraison($bl1);

        self::assertCount(2, $lignes);
        $ids = array_map(static fn (LigneBL $l): ?string => $l->getIdLigneBonLivraison(), $lignes);
        self::assertContains($ligne1->getIdLigneBonLivraison(), $ids);
        self::assertContains($ligne2->getIdLigneBonLivraison(), $ids);
    }

    /**
     * Aucune ligne pour ce BL : `trouverParBonLivraison()` doit renvoyer un
     * tableau vide, jamais `null` (même contrat que `trouverParEntree()`).
     */
    public function testTrouveParBonLivraisonRenvoieTableauVideSansLigne(): void
    {
        $magasin = $this->trouverMagasin();
        $client = $this->creerClientJetable();
        $commande = $this->creerCommande($client, $magasin);
        $bl = $this->creerBonLivraison($commande, $magasin);

        self::assertSame([], $this->ligneBLRepository->trouverParBonLivraison($bl));
    }

    private function trouverMagasin(): Magasin
    {
        $magasin = $this->entityManager->getRepository(Magasin::class)->find('1');
        self::assertInstanceOf(Magasin::class, $magasin, 'Précondition : le magasin 1 doit exister.');

        return $magasin;
    }

    private function creerProduitJetable(Magasin $magasin): Produit
    {
        $reference = sprintf('T4%s%02d', substr(uniqid(), -12), $this->compteurReferences++);

        $produit = new Produit();
        $produit->setReference($reference);
        $produit->setLibelle('Produit jetable M4 — '.$reference);
        $produit->setMagasin($magasin);
        $produit->setSaisiPar('tests');

        $this->entityManager->persist($produit);
        $this->entityManager->flush();

        return $produit;
    }

    private function creerClientJetable(): Client
    {
        $client = new Client();
        $client->setNom('Client jetable M4 — '.uniqid());
        $client->setSaisiPar('tests');

        $this->entityManager->persist($client);
        $this->entityManager->flush();

        return $client;
    }

    private function creerCommande(Client $client, Magasin $magasin): Commande
    {
        $commande = new Commande();
        $commande->setClient($client);
        $commande->setIdMagasin($magasin->getIdMagasin());
        $commande->setSaisiPar('tests');
        $commande->setModifiePar('tests');
        $commande->setSaisiLe(new \DateTimeImmutable());
        $commande->setType('ALC');

        $this->entityManager->persist($commande);
        $this->entityManager->flush();

        return $commande;
    }

    private function creerLigneCde(Commande $commande, Produit $produit, int $quantite): LigneCde
    {
        $ligne = new LigneCde();
        $ligne->setCommande($commande);
        $ligne->setProduit($produit);
        $ligne->setReference($produit->getReference());
        $ligne->setQuantite($quantite);

        $this->entityManager->persist($ligne);
        $this->entityManager->flush();

        return $ligne;
    }

    private function creerBonLivraison(Commande $commande, Magasin $magasin): BonLivraison
    {
        $bl = new BonLivraison();
        $bl->setCommande($commande);
        $bl->setNumBonLivraison('T4-BL-'.uniqid());
        $bl->setIdMagasin($magasin->getIdMagasin());
        $bl->setSaisiPar('tests');
        $bl->setSaisiLe(new \DateTimeImmutable());

        $this->entityManager->persist($bl);
        $this->entityManager->flush();

        return $bl;
    }

    private function creerLigneBL(BonLivraison $bonLivraison, Produit $produit, string $quantite): LigneBL
    {
        $ligne = new LigneBL();
        $ligne->setBonLivraison($bonLivraison);
        $ligne->setProduit($produit);
        $ligne->setReference($produit->getReference());
        $ligne->setQuantite($quantite);

        $this->entityManager->persist($ligne);
        $this->entityManager->flush();

        return $ligne;
    }
}
