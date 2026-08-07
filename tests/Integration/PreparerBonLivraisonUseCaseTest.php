<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerCommandeCommande;
use App\Application\Command\CreerModifierProduitCommande;
use App\Application\Command\LigneCommandeCommande;
use App\Application\UseCase\CreerCommandeUseCase;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Application\UseCase\PreparerBonLivraisonUseCase;
use App\Domain\Entity\BonLivraison;
use App\Domain\Entity\Client;
use App\Domain\Entity\LigneBL;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * UC-M4-01, étape 4 (Tâche 3 du sous-lot ① du module M4) — T10 :
 * `PreparerBonLivraisonUseCase::execute()`, contre la vraie base.
 *
 * Couvre : RG-VTE-24 (restant à livrer, agrégation par produit, exclusion
 * des couples soldés) et surtout la garantie centrale de T10 — AUCUNE
 * écriture en base, prouvée explicitement (pas seulement par absence de
 * `flush()` dans le code, mais en interrogeant réellement `BonLivraison`,
 * `LigneBL` et `MouvementStock` avant/après l'appel).
 *
 * ISOLATION — même patron que `CreerCommandeUseCaseTest` : transaction DBAL
 * ouverte en setUp(), annulée en tearDown().
 */
final class PreparerBonLivraisonUseCaseTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private PreparerBonLivraisonUseCase $useCase;

    private CreerCommandeUseCase $creerCommandeUseCase;

    private CreerModifierProduitUseCase $creerProduitUseCase;

    private Magasin $magasin1;

    private Client $client;

    private int $compteur = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->useCase = self::getContainer()->get(PreparerBonLivraisonUseCase::class);
        $this->creerCommandeUseCase = self::getContainer()->get(CreerCommandeUseCase::class);
        $this->creerProduitUseCase = self::getContainer()->get(CreerModifierProduitUseCase::class);

        $this->connection->beginTransaction();

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        $this->magasin1 = $magasin1;

        $client = new Client();
        $client->setNom('Client de test T10 (Tâche 3, M4)');
        $this->entityManager->persist($client);
        $this->entityManager->flush();
        $this->client = $client;
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    /**
     * Cas nominal : aucune livraison encore effectuée — `restantALivrer`
     * doit être égal à la quantité commandée.
     */
    public function testUneCommandeSansAucuneLivraisonProposeLaQuantiteCommandeeEnEntier(): void
    {
        $produit = $this->creerProduitJetable();
        $commande = $this->creerCommandeJetable([['produit' => $produit, 'quantite' => 12]]);

        $resultat = $this->useCase->execute($commande);

        self::assertCount(1, $resultat->lignes);
        $ligne = $resultat->lignes[0];
        self::assertSame($produit->getIdProduit(), $ligne->produit->getIdProduit());
        self::assertSame(12, $ligne->quantiteCommandee);
        self::assertSame(0, $ligne->quantiteDejaLivree);
        self::assertSame(12, $ligne->restantALivrer);
        self::assertFalse($resultat->estVide());
    }

    /**
     * RG-VTE-24 : une livraison PARTIELLE déjà effectuée réduit
     * `restantALivrer` d'autant — Σ livré < Σ commandé, la ligne reste
     * proposée avec le SOLDE, pas la quantité commandée d'origine.
     */
    public function testUneLivraisonPartielleReduitLeRestantALivrer(): void
    {
        $produit = $this->creerProduitJetable();
        $commande = $this->creerCommandeJetable([['produit' => $produit, 'quantite' => 20]]);

        $this->creerLigneBLJetable($commande, $produit, 8);

        $resultat = $this->useCase->execute($commande);

        self::assertCount(1, $resultat->lignes);
        $ligne = $resultat->lignes[0];
        self::assertSame(20, $ligne->quantiteCommandee);
        self::assertSame(8, $ligne->quantiteDejaLivree);
        self::assertSame(12, $ligne->restantALivrer);
    }

    /**
     * RG-VTE-24 : un couple (commande, produit) totalement soldé (Σ livré
     * >= Σ commandé) est EXCLU du résultat — pas renvoyé avec une valeur
     * nulle ou négative.
     */
    public function testUnProduitTotalementSoldeEstExclu(): void
    {
        $produit = $this->creerProduitJetable();
        $commande = $this->creerCommandeJetable([['produit' => $produit, 'quantite' => 10]]);

        $this->creerLigneBLJetable($commande, $produit, 10);

        $resultat = $this->useCase->execute($commande);

        self::assertCount(0, $resultat->lignes, 'Le produit totalement soldé ne doit plus être proposé.');
        self::assertTrue($resultat->estVide());
    }

    /**
     * Agrégation par produit (décision documentée dans le use case) :
     * plusieurs `LigneCde` du même produit sur une même commande sont
     * fusionnées en une seule ligne de résultat, pas dupliquées.
     */
    public function testPlusieursLignesDuMemeProduitSontAgregeesEnUneSeuleLigne(): void
    {
        $produit = $this->creerProduitJetable();
        $commande = $this->creerCommandeJetable([
            ['produit' => $produit, 'quantite' => 5],
        ]);

        // Deuxième ligne du MÊME produit, insérée directement (le use case
        // de création de commande ne permet pas de soumettre deux fois le
        // même produit dans un seul formulaire actuel, mais la persistance
        // legacy ne l'interdit pas structurellement — cf. docblock du use
        // case, "en théorie possible").
        $ligneSupplementaire = new \App\Domain\Entity\LigneCde();
        $ligneSupplementaire->setCommande($commande);
        $ligneSupplementaire->setProduit($produit);
        $ligneSupplementaire->setReference($produit->getReference());
        $ligneSupplementaire->setLibProd($produit->getLibelle());
        $ligneSupplementaire->setQuantite(3);
        $this->entityManager->persist($ligneSupplementaire);
        $this->entityManager->flush();

        $resultat = $this->useCase->execute($commande);

        self::assertCount(1, $resultat->lignes, 'Les deux LigneCde du même produit doivent être agrégées.');
        self::assertSame(8, $resultat->lignes[0]->restantALivrer, 'Le restant à livrer doit sommer les DEUX lignes de commande (5 + 3).');
    }

    /**
     * Garantie centrale de T10 : `execute()` ne produit AUCUNE écriture.
     * Vérifié explicitement en base — aucune ligne `BonLivraison`,
     * `LigneBL` ni `MouvementStock` n'apparaît après l'appel, pour ce
     * produit/cette commande qui n'en avaient aucune avant.
     */
    public function testExecuteNeProduitAucuneEcritureEnBase(): void
    {
        $produit = $this->creerProduitJetable();
        $commande = $this->creerCommandeJetable([['produit' => $produit, 'quantite' => 7]]);

        $compterBonLivraison = fn (): int => (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM BonLivraison WHERE IDCommande = ?',
            [$commande->getIdCommande()],
        );
        $compterLigneBL = fn (): int => (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM LigneBL WHERE IDProduit = ?',
            [$produit->getIdProduit()],
        );
        $compterMouvements = fn (): int => (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM MouvementStock WHERE IDProduit = ?',
            [$produit->getIdProduit()],
        );

        self::assertSame(0, $compterBonLivraison());
        self::assertSame(0, $compterLigneBL());
        self::assertSame(0, $compterMouvements());

        $this->useCase->execute($commande);

        self::assertSame(0, $compterBonLivraison(), 'T10 : aucun BonLivraison ne doit avoir été créé.');
        self::assertSame(0, $compterLigneBL(), 'T10 : aucune LigneBL ne doit avoir été créée.');
        self::assertSame(0, $compterMouvements(), 'T10 : aucun mouvement de stock ne doit avoir été généré.');

        $stock = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame('0', (string) $stock, 'T10 : le stock ne doit pas bouger.');
    }

    private function creerProduitJetable(): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('T4P10%s%02d', substr(uniqid(), -8), $this->compteur++),
            libelle: 'Produit jetable T10 (Tâche 3)',
            description: null,
            idMagasin: $this->magasin1->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.uc-m4-01-t3')->produit;
    }

    /**
     * @param list<array{produit: Produit, quantite: int}> $lignes
     */
    private function creerCommandeJetable(array $lignes): \App\Domain\Entity\Commande
    {
        $lignesCommande = [];
        foreach ($lignes as $ligne) {
            $lignesCommande[] = new LigneCommandeCommande(
                idProduit: (string) $ligne['produit']->getIdProduit(),
                quantite: (string) $ligne['quantite'],
            );
        }

        $commande = new CreerCommandeCommande(
            idClient: $this->client->getIdClient(),
            idMagasin: null,
            commun: false,
            dateCommande: new \DateTimeImmutable('2026-02-01'),
            numeroBonCommande: 'BC-T10-'.substr(uniqid(), -8),
            lignes: $lignesCommande,
        );

        return $this->creerCommandeUseCase->execute($commande, 'testeur.uc-m4-01-t3')->commande;
    }

    /**
     * Insère directement une `LigneBL` (rattachée à un `BonLivraison`
     * jetable) pour simuler une livraison déjà effectuée — persistance
     * directe de fixture, PAS via un use case métier (aucun n'existe encore
     * pour la validation d'un BL, c'est le mandat de la Tâche 4) et PAS via
     * `GestionnaireStock` (CLAUDE.md règle 4, seul composant autorisé à
     * écrire Stock/MouvementStock — hors de propos ici, ce test ne
     * mouvemente délibérément pas le stock, seulement les documents de
     * vente, pour isoler RG-VTE-24 du reste).
     */
    private function creerLigneBLJetable(\App\Domain\Entity\Commande $commande, Produit $produit, int $quantite): void
    {
        $bonLivraison = new BonLivraison();
        $bonLivraison->setCommande($commande);
        $bonLivraison->setNumBonLivraison('BL-T10-'.substr(uniqid(), -8));
        $bonLivraison->setIdMagasin($this->magasin1->getIdMagasin());
        $bonLivraison->setDateLivraison(new \DateTimeImmutable('2026-02-02'));
        $bonLivraison->setSaisiPar('testeur.uc-m4-01-t3');
        $bonLivraison->setSaisiLe(new \DateTimeImmutable());
        $bonLivraison->setModifiePar('testeur.uc-m4-01-t3');
        $bonLivraison->setModifieLe(new \DateTimeImmutable());
        $this->entityManager->persist($bonLivraison);

        $ligneBL = new LigneBL();
        $ligneBL->setBonLivraison($bonLivraison);
        $ligneBL->setProduit($produit);
        $ligneBL->setReference($produit->getReference());
        $ligneBL->setLibProd($produit->getLibelle());
        $ligneBL->setQuantite((string) $quantite);
        $this->entityManager->persist($ligneBL);

        $this->entityManager->flush();
    }
}
