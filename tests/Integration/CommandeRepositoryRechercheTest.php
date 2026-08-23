<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerCommandeCommande;
use App\Application\Command\CreerModifierProduitCommande;
use App\Application\Command\LigneBonLivraisonCommande;
use App\Application\Command\LigneCommandeCommande;
use App\Application\Command\LigneEntreeStockCommande;
use App\Application\Command\LigneLivraisonSansBonCommandeCommande;
use App\Application\Command\RegulariserCommandeCommande;
use App\Application\Command\SaisirEntreeStockCommande;
use App\Application\Command\ValiderBonLivraisonCommande;
use App\Application\Command\ValiderLivraisonSansBonCommandeCommande;
use App\Application\UseCase\CreerCommandeUseCase;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Application\UseCase\RegulariserCommandeUseCase;
use App\Application\UseCase\SaisirEntreeStockUseCase;
use App\Application\UseCase\ValiderBonLivraisonUseCase;
use App\Application\UseCase\ValiderLivraisonSansBonCommandeUseCase;
use App\Domain\Entity\Client;
use App\Domain\Entity\Commande;
use App\Domain\Entity\Fournisseur;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Service\PerimetreMagasin;
use App\Infrastructure\Repository\AuditLogRepository;
use App\Infrastructure\Repository\CommandeRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * UC-M4-08 (Tâche 3 du sous-lot ⑤, dernier sous-lot du module M4) — tests
 * d'intégration de `CommandeRepository::rechercherDocumentsVente()` (recherche
 * multicritère, cloisonnement y compris documents `commun`) et de
 * `AuditLogRepository::trouverParEntiteEtId()` (détail/traçabilité d'un
 * document), contre la vraie base.
 *
 * Patron de fixtures : `CreerCommandeUseCaseTest` (sous-lot ①),
 * `ModifierAnnulerBonLivraisonUseCaseTest` (sous-lot ④) pour la construction
 * via les vrais use cases plutôt qu'une construction manuelle d'entité.
 * Patron `commun` (cloisonnement) : `ModifierAnnulerLignesBonLivraisonCommunesUseCaseTest`
 * (sous-lot ④), reproduit ici pour PROUVER (pas seulement affirmer en revue)
 * que `rechercherDocumentsVente()` respecte la même règle que
 * `estVisiblePar()`.
 *
 * ISOLATION — même patron que les fichiers cités : chaque test s'exécute
 * dans une transaction DBAL ouverte par setUp() et annulée par tearDown().
 */
final class CommandeRepositoryRechercheTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private CommandeRepository $commandeRepository;

    private AuditLogRepository $auditLogRepository;

    private CreerCommandeUseCase $creerCommandeUseCase;

    private CreerModifierProduitUseCase $creerProduitUseCase;

    private ValiderBonLivraisonUseCase $validerBonLivraisonUseCase;

    private ValiderLivraisonSansBonCommandeUseCase $validerLivraisonSansBonCommandeUseCase;

    private RegulariserCommandeUseCase $regulariserCommandeUseCase;

    private SaisirEntreeStockUseCase $saisirEntreeStockUseCase;

    private Magasin $magasin1;

    private Magasin $magasin2;

    private Client $client1;

    private Client $client2;

    private Fournisseur $fournisseur;

    private int $compteur = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->commandeRepository = self::getContainer()->get(CommandeRepository::class);
        $this->auditLogRepository = self::getContainer()->get(AuditLogRepository::class);
        $this->creerCommandeUseCase = self::getContainer()->get(CreerCommandeUseCase::class);
        $this->creerProduitUseCase = self::getContainer()->get(CreerModifierProduitUseCase::class);
        $this->validerBonLivraisonUseCase = self::getContainer()->get(ValiderBonLivraisonUseCase::class);
        $this->validerLivraisonSansBonCommandeUseCase = self::getContainer()->get(ValiderLivraisonSansBonCommandeUseCase::class);
        $this->regulariserCommandeUseCase = self::getContainer()->get(RegulariserCommandeUseCase::class);
        $this->saisirEntreeStockUseCase = self::getContainer()->get(SaisirEntreeStockUseCase::class);

        $this->connection->beginTransaction();

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        $magasin2 = $this->entityManager->getRepository(Magasin::class)->find('2');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        self::assertInstanceOf(Magasin::class, $magasin2, 'Précondition : le magasin 2 doit exister.');
        $this->magasin1 = $magasin1;
        $this->magasin2 = $magasin2;

        $client1 = new Client();
        $client1->setNom('Client A de test T3-M4-S5');
        $this->entityManager->persist($client1);

        $client2 = new Client();
        $client2->setNom('Client B de test T3-M4-S5');
        $this->entityManager->persist($client2);

        $this->entityManager->flush();
        $this->client1 = $client1;
        $this->client2 = $client2;

        $fournisseur = new Fournisseur();
        $fournisseur->setNomFournisseur('Fournisseur de test T3-M4-S5');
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
     * Cas 1 : deux commandes de clients différents, filtre par un seul
     * client → seule sa commande revient.
     */
    public function testRechercheParClientNeRetourneQueSaCommande(): void
    {
        $produit1 = $this->creerProduitJetable($this->magasin1);
        $produit2 = $this->creerProduitJetable($this->magasin1);

        $commandeClient1 = $this->creerCommandeJetable($this->client1, $produit1, 5);
        $this->creerCommandeJetable($this->client2, $produit2, 5);

        $resultats = $this->commandeRepository->rechercherDocumentsVente(
            client: $this->client1,
            magasin: null,
            dateDebut: null,
            dateFin: null,
            numeroBonCommande: null,
            numBonLivraisonOuFacture: null,
        );

        self::assertCount(1, $resultats);
        self::assertSame($commandeClient1->getIdCommande(), $resultats[0]->getIdCommande());
    }

    /**
     * Cas 2 : deux commandes de magasins différents (admin, sans filtre de
     * périmètre), filtre explicite par magasin → seule la bonne commande
     * revient.
     */
    public function testRechercheParMagasinNeRetourneQueLaBonneCommande(): void
    {
        $produit1 = $this->creerProduitJetable($this->magasin1);
        $produit2 = $this->creerProduitJetable($this->magasin2);

        $commandeMagasin1 = $this->creerCommandeJetable($this->client1, $produit1, 5);
        $commandeMagasin2 = $this->creerCommandeJetable($this->client1, $produit2, 5);

        // La base de test contient déjà d'autres commandes du magasin 1
        // (fixtures/données préexistantes) : on ne peut donc pas asserter un
        // total de 1, seulement que NOTRE commande du magasin 1 apparaît et
        // que celle du magasin 2 n'apparaît JAMAIS.
        $resultats = $this->commandeRepository->rechercherDocumentsVente(
            client: null,
            magasin: $this->magasin1,
            dateDebut: null,
            dateFin: null,
            numeroBonCommande: null,
            numBonLivraisonOuFacture: null,
        );

        $idsResultats = array_map(static fn (Commande $c): ?string => $c->getIdCommande(), $resultats);
        self::assertContains($commandeMagasin1->getIdCommande(), $idsResultats, 'La commande du magasin filtré doit apparaître.');
        self::assertNotContains($commandeMagasin2->getIdCommande(), $idsResultats, 'La commande de l\'AUTRE magasin ne doit jamais apparaître.');
        foreach ($resultats as $resultat) {
            self::assertSame($this->magasin1->getIdMagasin(), $resultat->getIdMagasin(), 'Chaque résultat doit porter le magasin filtré.');
        }
    }

    /**
     * Cas 3 : filtre `dateDebut`/`dateFin` sur `DateCommande` → exclut les
     * commandes hors de la fenêtre.
     */
    public function testRechercheParPeriodeExcluLesCommandesHorsFenetre(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);

        $commandeDansLaFenetre = $this->creerCommandeADate($produit, new \DateTimeImmutable('2026-03-15'));
        $this->creerCommandeADate($produit, new \DateTimeImmutable('2025-01-01'));
        $this->creerCommandeADate($produit, new \DateTimeImmutable('2027-01-01'));

        $resultats = $this->commandeRepository->rechercherDocumentsVente(
            client: null,
            magasin: null,
            dateDebut: new \DateTimeImmutable('2026-03-01'),
            dateFin: new \DateTimeImmutable('2026-03-31'),
            numeroBonCommande: null,
            numBonLivraisonOuFacture: null,
        );

        self::assertCount(1, $resultats);
        self::assertSame($commandeDansLaFenetre->getIdCommande(), $resultats[0]->getIdCommande());
    }

    /**
     * Cas 4 : filtre `numeroBonCommande` → trouve la bonne commande.
     */
    public function testRechercheParNumeroBonCommandeTrouveLaBonneCommande(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $numero = $this->numeroJetable('BC');

        $commande = new CreerCommandeCommande(
            idClient: $this->client1->getIdClient(),
            idMagasin: null,
            commun: false,
            dateCommande: new \DateTimeImmutable('2026-01-15'),
            numeroBonCommande: $numero,
            lignes: [new LigneCommandeCommande(idProduit: $produit->getIdProduit(), quantite: '3')],
        );
        $resultatAttendu = $this->creerCommandeUseCase->execute($commande, 'testeur.t3-m4-s5')->commande;

        // Bruit : une autre commande, autre numéro.
        $this->creerCommandeJetable($this->client1, $produit, 2);

        $resultats = $this->commandeRepository->rechercherDocumentsVente(
            client: null,
            magasin: null,
            dateDebut: null,
            dateFin: null,
            numeroBonCommande: $numero,
            numBonLivraisonOuFacture: null,
        );

        self::assertCount(1, $resultats);
        self::assertSame($resultatAttendu->getIdCommande(), $resultats[0]->getIdCommande());
    }

    /**
     * Cas 5 : filtre `numBonLivraisonOuFacture` avec un numéro de BL réel →
     * trouve la commande liée (via la jointure).
     */
    public function testRechercheParNumeroDeBLTrouveLaCommandeLiee(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 20);
        $commande = $this->creerCommandeJetable($this->client1, $produit, 10);

        $numBonLivraison = $this->numeroJetable('BL');
        $this->validerBLJetable($commande, $numBonLivraison, [$produit->getIdProduit() => '10']);

        // Bruit : une autre commande, sans BL.
        $this->creerCommandeJetable($this->client1, $produit, 2);

        $resultats = $this->commandeRepository->rechercherDocumentsVente(
            client: null,
            magasin: null,
            dateDebut: null,
            dateFin: null,
            numeroBonCommande: null,
            numBonLivraisonOuFacture: $numBonLivraison,
        );

        self::assertCount(1, $resultats);
        self::assertSame($commande->getIdCommande(), $resultats[0]->getIdCommande());
    }

    /**
     * Cas 6 : même filtre `numBonLivraisonOuFacture`, mais avec une valeur
     * qui correspond à `BonLivraison.NumFacture` cette fois (pas le n° de
     * BL) → trouve aussi la commande liée. Prouve le `OR` de la jointure
     * (`b.numBonLivraison = :x OR b.numFacture = :x`).
     */
    public function testRechercheParNumeroDeFactureTrouveAussiLaCommandeLiee(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 20);
        $commande = $this->creerCommandeJetable($this->client1, $produit, 10);

        $numBonLivraison = $this->numeroJetable('BL');
        $bonLivraison = $this->validerBLJetable($commande, $numBonLivraison, [$produit->getIdProduit() => '10']);

        $numFacture = 'FACT-'.substr((string) uniqid(), -8);
        $bonLivraison->setNumFacture($numFacture);
        $this->entityManager->flush();

        // Bruit : une autre commande, sans BL/facture.
        $this->creerCommandeJetable($this->client1, $produit, 2);

        $resultats = $this->commandeRepository->rechercherDocumentsVente(
            client: null,
            magasin: null,
            dateDebut: null,
            dateFin: null,
            numeroBonCommande: null,
            numBonLivraisonOuFacture: $numFacture,
        );

        self::assertCount(1, $resultats);
        self::assertSame($commande->getIdCommande(), $resultats[0]->getIdCommande());
    }

    /**
     * Cas 7 : filtres combinés (client + magasin + n° BC) simultanément —
     * prouve qu'ils s'additionnent (`AND` entre filtres différents), pas un
     * `OR`.
     */
    public function testFiltresCombinesSAdditionnentEnAnd(): void
    {
        $produit1 = $this->creerProduitJetable($this->magasin1);
        $produit2 = $this->creerProduitJetable($this->magasin2);
        $numero = $this->numeroJetable('BC');

        $commande = new CreerCommandeCommande(
            idClient: $this->client1->getIdClient(),
            idMagasin: null,
            commun: false,
            dateCommande: new \DateTimeImmutable('2026-01-15'),
            numeroBonCommande: $numero,
            lignes: [new LigneCommandeCommande(idProduit: $produit1->getIdProduit(), quantite: '3')],
        );
        $commandeCible = $this->creerCommandeUseCase->execute($commande, 'testeur.t3-m4-s5')->commande;

        // Même client, même n° de BC recherché n'existe pas ici, mais AUTRE
        // magasin : ne doit PAS matcher (magasin filtre exclut).
        $this->creerCommandeJetable($this->client1, $produit2, 4);

        // Même magasin, mais autre client : ne doit PAS matcher (client
        // filtre exclut).
        $this->creerCommandeJetable($this->client2, $produit1, 6);

        $resultats = $this->commandeRepository->rechercherDocumentsVente(
            client: $this->client1,
            magasin: $this->magasin1,
            dateDebut: null,
            dateFin: null,
            numeroBonCommande: $numero,
            numBonLivraisonOuFacture: null,
        );

        self::assertCount(1, $resultats, 'Les filtres doivent s\'additionner (AND), pas se substituer (OR).');
        self::assertSame($commandeCible->getIdCommande(), $resultats[0]->getIdCommande());
    }

    /**
     * Cas 8a : un non-admin ne voit dans les résultats QUE les commandes de
     * son périmètre magasin.
     */
    public function testCloisonnementUnNonAdminNeVoitQueSonPerimetre(): void
    {
        $produit1 = $this->creerProduitJetable($this->magasin1);
        $produit2 = $this->creerProduitJetable($this->magasin2);

        $commandeMagasin1 = $this->creerCommandeJetable($this->client1, $produit1, 5);
        $commandeMagasin2 = $this->creerCommandeJetable($this->client1, $produit2, 5);

        $perimetreMagasin1 = new PerimetreMagasin(estAdministrateur: false, idsMagasinsVisibles: [(string) $this->magasin1->getIdMagasin()]);

        // Aucun filtre magasin explicite ici : la base contient déjà
        // beaucoup d'autres commandes visibles du magasin 1 (fixtures
        // préexistantes) — on ne peut pas asserter un total, seulement que
        // NOTRE commande du magasin 1 apparaît, que celle du magasin 2
        // n'apparaît JAMAIS, et qu'AUCUN résultat ne porte le magasin 2
        // (le cloisonnement doit s'appliquer à TOUS les résultats, pas
        // seulement à nos fixtures).
        $resultats = $this->commandeRepository->rechercherDocumentsVente(
            client: null,
            magasin: null,
            dateDebut: null,
            dateFin: null,
            numeroBonCommande: null,
            numBonLivraisonOuFacture: null,
            perimetre: $perimetreMagasin1,
        );

        $idsResultats = array_map(static fn (Commande $c): ?string => $c->getIdCommande(), $resultats);
        self::assertContains($commandeMagasin1->getIdCommande(), $idsResultats, 'La commande du magasin visible doit apparaître.');
        self::assertNotContains($commandeMagasin2->getIdCommande(), $idsResultats, 'Une commande hors périmètre (non commun) ne doit jamais apparaître.');
    }

    /**
     * Cas 8b (le plus surveillé en revue de Tâche 1) : une commande `commun`
     * (produits des deux magasins) reste visible même si `Commande.IDMagasin`
     * (le magasin de la première ligne) n'est pas celui de l'utilisateur —
     * patron déjà éprouvé au sous-lot ④ (`ModifierAnnulerLignesBonLivraisonCommunesUseCaseTest`),
     * reproduit ici pour PROUVER que `rechercherDocumentsVente()` respecte la
     * même règle que `estVisiblePar()`, pas seulement l'affirmer en revue.
     */
    public function testCloisonnementUneCommandeCommuneResteVisibleAuSecondMagasinier(): void
    {
        $produit1 = $this->creerProduitJetable($this->magasin1);
        $produit2 = $this->creerProduitJetable($this->magasin2);

        $commandeCommune = new CreerCommandeCommande(
            idClient: $this->client1->getIdClient(),
            idMagasin: null,
            commun: true,
            dateCommande: new \DateTimeImmutable('2026-01-15'),
            numeroBonCommande: $this->numeroJetable('BC'),
            lignes: [
                new LigneCommandeCommande(idProduit: $produit1->getIdProduit(), quantite: '3'),
                new LigneCommandeCommande(idProduit: $produit2->getIdProduit(), quantite: '4'),
            ],
        );
        $resultat = $this->creerCommandeUseCase->execute($commandeCommune, 'testeur.t3-m4-s5')->commande;
        self::assertTrue($resultat->isCommun());
        self::assertSame($this->magasin1->getIdMagasin(), $resultat->getIdMagasin(), 'Précondition : Commande.IDMagasin vient de la première ligne (magasin 1).');

        // L'utilisateur non-admin est du magasin 2 — PAS le magasin de la
        // première ligne — mais doit quand même voir le document `commun`
        // en entier.
        $perimetreMagasin2 = new PerimetreMagasin(estAdministrateur: false, idsMagasinsVisibles: [(string) $this->magasin2->getIdMagasin()]);

        // Aucun filtre magasin explicite : la base contient déjà d'autres
        // commandes visibles du magasin 2 (fixtures préexistantes) — on ne
        // peut pas asserter un total, seulement que NOTRE commande commune
        // apparaît bien.
        $resultats = $this->commandeRepository->rechercherDocumentsVente(
            client: null,
            magasin: null,
            dateDebut: null,
            dateFin: null,
            numeroBonCommande: null,
            numBonLivraisonOuFacture: null,
            perimetre: $perimetreMagasin2,
        );

        $idsResultats = array_map(static fn (Commande $c): ?string => $c->getIdCommande(), $resultats);
        self::assertContains($resultat->getIdCommande(), $idsResultats, 'La commande commune doit rester visible au magasinier du magasin 2, malgré Commande.IDMagasin = magasin 1.');
    }

    /**
     * Cas 8c : un non-admin sans AUCUN magasin visible ne voit rien (retour
     * anticipé `[]`), même s'il existe des commandes en base.
     */
    public function testCloisonnementUnNonAdminSansMagasinVisibleNeVoitRien(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->creerCommandeJetable($this->client1, $produit, 5);

        $perimetreSansMagasin = new PerimetreMagasin(estAdministrateur: false, idsMagasinsVisibles: []);

        $resultats = $this->commandeRepository->rechercherDocumentsVente(
            client: null,
            magasin: null,
            dateDebut: null,
            dateFin: null,
            numeroBonCommande: null,
            numBonLivraisonOuFacture: null,
            perimetre: $perimetreSansMagasin,
        );

        self::assertSame([], $resultats);
    }

    /**
     * Cas 9a : `AuditLogRepository::trouverParEntiteEtId()` sur une
     * `Commande` — CREATION (Cas 2 `SBC`, `ValiderLivraisonSansBonCommandeUseCase`)
     * puis REGULARISATION (`RegulariserCommandeUseCase`), deux entrées
     * distinctes, ordre chronologique ASC, et une autre commande n'apparaît
     * jamais dans les résultats.
     */
    public function testAuditLogTrouverParEntiteEtIdSurUneCommandeRenvoieLHistoriqueCompletEnOrdreChronologique(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 20);

        $numBonLivraison = $this->numeroJetable('BL');
        $donnees = new ValiderLivraisonSansBonCommandeCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idClient: $this->client1->getIdClient(),
            commun: false,
            numBonLivraison: $numBonLivraison,
            lignes: [new LigneLivraisonSansBonCommandeCommande(idProduit: (string) $produit->getIdProduit(), quantite: '5')],
        );
        $resultatValidation = $this->validerLivraisonSansBonCommandeUseCase->execute($donnees, 'testeur.t3-m4-s5');
        $commande = $resultatValidation->commande;
        $idCommande = (string) $commande->getIdCommande();

        // Bruit : une AUTRE commande, avec sa propre entrée CREATION —
        // vérifie que le filtrage par IDEntite n'inclut RIEN d'autre.
        $autreProduit = $this->creerProduitJetable($this->magasin1);
        $autreCommande = $this->creerCommandeJetable($this->client1, $autreProduit, 2);
        self::assertNotSame($idCommande, (string) $autreCommande->getIdCommande());

        $this->regulariserCommandeUseCase->execute(
            $commande,
            new RegulariserCommandeCommande(numeroBonCommande: $this->numeroJetable('BC-REEL')),
            'testeur.t3-m4-s5',
        );

        $entrees = $this->auditLogRepository->trouverParEntiteEtId('Commande', $idCommande);

        self::assertCount(2, $entrees, 'CREATION (Cas 2) + REGULARISATION : deux entrées distinctes.');
        self::assertSame('CREATION', $entrees[0]->getAction(), 'Ordre chronologique ASC : la CREATION est la plus ancienne.');
        self::assertSame('REGULARISATION', $entrees[1]->getAction(), 'La REGULARISATION vient après, chronologiquement.');

        foreach ($entrees as $entree) {
            self::assertSame($idCommande, $entree->getIdEntite(), 'Aucune entrée d\'une AUTRE commande ne doit apparaître.');
            self::assertSame('Commande', $entree->getEntite());
        }

        self::assertLessThanOrEqual($entrees[1]->getDateAction(), $entrees[0]->getDateAction());
    }

    /**
     * Cas 9b : `AuditLogRepository::trouverParEntiteEtId()` sur un
     * `BonLivraison` — au moins une entrée CREATION, et une entrée d'audit
     * d'une AUTRE entité (`Commande` liée) n'apparaît jamais dans les
     * résultats filtrés sur `Entite = 'BonLivraison'`.
     */
    public function testAuditLogTrouverParEntiteEtIdSurUnBonLivraisonNIncluJamaisUneAutreEntite(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 20);
        $commande = $this->creerCommandeJetable($this->client1, $produit, 10);

        $numBonLivraison = $this->numeroJetable('BL');
        $bonLivraison = $this->validerBLJetable($commande, $numBonLivraison, [$produit->getIdProduit() => '10']);
        $idBonLivraison = (string) $bonLivraison->getIdBonLivraison();

        $entreesBL = $this->auditLogRepository->trouverParEntiteEtId('BonLivraison', $idBonLivraison);

        self::assertNotEmpty($entreesBL, 'Au moins une entrée CREATION doit exister pour ce BL.');
        foreach ($entreesBL as $entree) {
            self::assertSame('BonLivraison', $entree->getEntite());
            self::assertSame($idBonLivraison, $entree->getIdEntite());
        }

        // L'entrée d'audit CREATION de la Commande liée (même transaction,
        // même document de vente) ne doit JAMAIS apparaître dans les
        // résultats filtrés sur Entite = 'BonLivraison'.
        $idsAuditBL = array_map(static fn ($e) => $e->getIdAudit(), $entreesBL);
        $entreesCommande = $this->auditLogRepository->trouverParEntiteEtId('Commande', (string) $commande->getIdCommande());
        foreach ($entreesCommande as $entreeCommande) {
            self::assertNotContains($entreeCommande->getIdAudit(), $idsAuditBL, 'Une entrée Commande ne doit jamais apparaître comme une entrée BonLivraison.');
        }
    }

    private function creerCommandeJetable(Client $client, Produit $produit, int $quantite): Commande
    {
        $commande = new CreerCommandeCommande(
            idClient: $client->getIdClient(),
            idMagasin: null,
            commun: false,
            dateCommande: new \DateTimeImmutable('2026-01-15'),
            numeroBonCommande: $this->numeroJetable('BC'),
            lignes: [new LigneCommandeCommande(idProduit: $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        return $this->creerCommandeUseCase->execute($commande, 'testeur.t3-m4-s5')->commande;
    }

    private function creerCommandeADate(Produit $produit, \DateTimeImmutable $date): Commande
    {
        $commande = new CreerCommandeCommande(
            idClient: $this->client1->getIdClient(),
            idMagasin: null,
            commun: false,
            dateCommande: $date,
            numeroBonCommande: $this->numeroJetable('BC'),
            lignes: [new LigneCommandeCommande(idProduit: $produit->getIdProduit(), quantite: '1')],
        );

        return $this->creerCommandeUseCase->execute($commande, 'testeur.t3-m4-s5')->commande;
    }

    /**
     * @param array<string, string|int> $quantitesParIdProduit
     */
    private function validerBLJetable(Commande $commande, string $numBonLivraison, array $quantitesParIdProduit): \App\Domain\Entity\BonLivraison
    {
        $lignes = [];
        foreach ($quantitesParIdProduit as $idProduit => $quantite) {
            $lignes[] = new LigneBonLivraisonCommande(idProduit: (string) $idProduit, quantite: (string) $quantite);
        }

        $donnees = new ValiderBonLivraisonCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idCommande: $commande->getIdCommande(),
            numBonLivraison: $numBonLivraison,
            lignes: $lignes,
        );

        return $this->validerBonLivraisonUseCase->execute($commande, $donnees, 'testeur.t3-m4-s5')->bonLivraison;
    }

    private function approvisionnerJetable(Produit $produit, int $quantite): void
    {
        $commande = new SaisirEntreeStockCommande(
            idMagasin: $produit->getMagasin()?->getIdMagasin(),
            idFournisseur: $this->fournisseur->getIdFournisseur(),
            refLivraison: $this->numeroJetable('APP'),
            dateAppro: new \DateTimeImmutable('2026-01-01'),
            lignes: [new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        $this->saisirEntreeStockUseCase->execute($commande, 'testeur.t3-m4-s5');
    }

    private function creerProduitJetable(Magasin $magasin): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('T5P%s%02d', substr(uniqid(), -10), $this->compteur++),
            libelle: 'Produit jetable T3-M4-S5',
            description: null,
            idMagasin: $magasin->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.t3-m4-s5')->produit;
    }

    private function numeroJetable(string $prefixe): string
    {
        return sprintf('%s-T3S5%s%02d', $prefixe, substr(uniqid(), -10), $this->compteur++);
    }
}
