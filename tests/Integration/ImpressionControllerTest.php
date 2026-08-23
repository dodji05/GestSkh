<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerCommandeCommande;
use App\Application\Command\CreerInventaireCommande;
use App\Application\Command\CreerModifierProduitCommande;
use App\Application\Command\LigneBonLivraisonCommande;
use App\Application\Command\LigneCommandeCommande;
use App\Application\Command\LigneEntreeStockCommande;
use App\Application\Command\SaisirEntreeStockCommande;
use App\Application\Command\ValiderBonLivraisonCommande;
use App\Application\UseCase\CreerCommandeUseCase;
use App\Application\UseCase\CreerInventaireUseCase;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Application\UseCase\SaisirEntreeStockUseCase;
use App\Application\UseCase\ValiderBonLivraisonUseCase;
use App\Application\UseCase\ValiderInventaireUseCase;
use App\Domain\Entity\BonLivraison;
use App\Domain\Entity\Client;
use App\Domain\Entity\Commande;
use App\Domain\Entity\EntreeStock;
use App\Domain\Entity\Fournisseur;
use App\Domain\Entity\Inventaire;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Tâche 5 (M8) — test HTTP réel d'`ImpressionController` (Tâche 2) : impression
 * PDF des 4 documents métier (BC, BL, entrée de stock, inventaire).
 *
 * Ce contrôleur ne réimplémente aucune règle métier (CLAUDE.md règle 3) — la
 * couverture porte donc uniquement sur HTTP/format de sortie/audit/
 * cloisonnement, pas sur les RG-* déjà exhaustivement couvertes au niveau des
 * use cases sous-jacents.
 *
 * Patron exact : `InventaireControllerTest` (M6, Tâche 7) — `WebTestCase`,
 * `disableReboot()`, transaction englobante `beginTransaction()`/`rollBack()`
 * en `setUp()`/`tearDown()`, helper `creerUtilisateurJetable()`,
 * `$this->client->loginUser()`, vérification SQL directe, patron IDOR
 * 404-jamais-403 sur accès direct par id hors périmètre. Fixtures de
 * documents validés construites via les use cases applicatifs déjà existants
 * (`BonLivraisonControllerTest`, `EntreeStockControllerTest`,
 * `ValiderAnnulerInventaireUseCaseTest`) — jamais de construction directe
 * d'entité (`new BonLivraison(...)`), qui casserait
 * `GestionnaireStockExclusivityTest`.
 */
final class ImpressionControllerTest extends WebTestCase
{
    private const MOT_DE_PASSE = 'Provisoire-2026-Xk!';

    private KernelBrowser $client;

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private UserPasswordHasherInterface $passwordHasher;

    private CreerModifierProduitUseCase $creerProduitUseCase;

    private CreerCommandeUseCase $creerCommandeUseCase;

    private ValiderBonLivraisonUseCase $validerBonLivraisonUseCase;

    private SaisirEntreeStockUseCase $saisirEntreeStockUseCase;

    private CreerInventaireUseCase $creerInventaireUseCase;

    private ValiderInventaireUseCase $validerInventaireUseCase;

    private Fournisseur $fournisseur;

    private int $compteur = 0;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->passwordHasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        $this->creerProduitUseCase = self::getContainer()->get(CreerModifierProduitUseCase::class);
        $this->creerCommandeUseCase = self::getContainer()->get(CreerCommandeUseCase::class);
        $this->validerBonLivraisonUseCase = self::getContainer()->get(ValiderBonLivraisonUseCase::class);
        $this->saisirEntreeStockUseCase = self::getContainer()->get(SaisirEntreeStockUseCase::class);
        $this->creerInventaireUseCase = self::getContainer()->get(CreerInventaireUseCase::class);
        $this->validerInventaireUseCase = self::getContainer()->get(ValiderInventaireUseCase::class);

        $this->connection->beginTransaction();

        $fournisseur = new Fournisseur();
        $fournisseur->setNomFournisseur('Fournisseur jetable T5-Impression '.substr(uniqid(), -10));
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

    // ------------------------------------------------------------------
    // Impression nominale des 4 types de documents + audit IMPRESSION
    // ------------------------------------------------------------------

    public function testImprimerUnBonDeCommandeRenvoieUnPdfEtJournaliseUneImpression(): void
    {
        $magasin = $this->creerMagasinJetable();
        $produit = $this->creerProduitJetable($magasin);
        $commande = $this->creerCommandeJetable($produit, 5, 'BC-T5-IMP-'.substr(uniqid(), -8));

        $magasinier = $this->creerUtilisateurJetable('t5-imp-bc', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($magasin);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $this->client->request('GET', sprintf('/editions/bon-commande/%s/imprimer', $commande->getIdCommande()));

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');
        $contenu = (string) $this->client->getResponse()->getContent();
        self::assertStringStartsWith('%PDF-', $contenu);

        $audits = $this->connection->fetchAllAssociative(
            "SELECT * FROM AuditLog WHERE Action = 'IMPRESSION' AND Entite = 'Commande' AND IDEntite = ?",
            [$commande->getIdCommande()],
        );
        self::assertCount(1, $audits, 'Une impression réussie doit journaliser exactement une entrée IMPRESSION.');
        self::assertSame($magasinier->getUserIdentifier(), $audits[0]['Utilisateur']);
        self::assertSame($commande->getNumeroBonCommande(), $audits[0]['NumDocument']);
    }

    public function testImprimerUnBonDeLivraisonRenvoieUnPdfEtJournaliseUneImpression(): void
    {
        $magasin = $this->creerMagasinJetable();
        $produit = $this->creerProduitJetable($magasin);
        $this->approvisionnerJetable($magasin, $produit, 10);
        $commande = $this->creerCommandeJetable($produit, 5, 'BC-T5-IMP-BL-'.substr(uniqid(), -8));
        $bonLivraison = $this->validerBonLivraisonJetable($commande, $produit, '5');

        $magasinier = $this->creerUtilisateurJetable('t5-imp-bl', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($magasin);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $this->client->request('GET', sprintf('/editions/bon-livraison/%s/imprimer', $bonLivraison->getIdBonLivraison()));

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');
        $contenu = (string) $this->client->getResponse()->getContent();
        self::assertStringStartsWith('%PDF-', $contenu);

        $audits = $this->connection->fetchAllAssociative(
            "SELECT * FROM AuditLog WHERE Action = 'IMPRESSION' AND Entite = 'BonLivraison' AND IDEntite = ?",
            [$bonLivraison->getIdBonLivraison()],
        );
        self::assertCount(1, $audits);
        self::assertSame($bonLivraison->getNumBonLivraison(), $audits[0]['NumDocument']);
    }

    public function testImprimerUneEntreeDeStockRenvoieUnPdfEtJournaliseUneImpression(): void
    {
        $magasin = $this->creerMagasinJetable();
        $produit = $this->creerProduitJetable($magasin);
        $entreeStock = $this->creerEntreeStockJetable($magasin, $produit);

        $magasinier = $this->creerUtilisateurJetable('t5-imp-es', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($magasin);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $this->client->request('GET', sprintf('/editions/entree-stock/%s/imprimer', $entreeStock->getIdEntreeStock()));

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');
        $contenu = (string) $this->client->getResponse()->getContent();
        self::assertStringStartsWith('%PDF-', $contenu);

        $audits = $this->connection->fetchAllAssociative(
            "SELECT * FROM AuditLog WHERE Action = 'IMPRESSION' AND Entite = 'EntreeStock' AND IDEntite = ?",
            [$entreeStock->getIdEntreeStock()],
        );
        self::assertCount(1, $audits);
        self::assertSame($entreeStock->getRefLivraison(), $audits[0]['NumDocument']);
    }

    public function testImprimerUnInventaireValideRenvoieUnPdfEtJournaliseUneImpression(): void
    {
        $magasin = $this->creerMagasinJetable();
        $inventaire = $this->creerInventaireValideJetable($magasin);

        $magasinier = $this->creerUtilisateurJetable('t5-imp-inv', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($magasin);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $this->client->request('GET', sprintf('/editions/inventaire/%s/imprimer', $inventaire->getIdInventaire()));

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');
        $contenu = (string) $this->client->getResponse()->getContent();
        self::assertStringStartsWith('%PDF-', $contenu);

        $audits = $this->connection->fetchAllAssociative(
            "SELECT * FROM AuditLog WHERE Action = 'IMPRESSION' AND Entite = 'Inventaire' AND IDEntite = ?",
            [$inventaire->getIdInventaire()],
        );
        self::assertCount(1, $audits);
    }

    /**
     * Comportement RÉEL du contrôleur (brief §"cas à couvrir", point sur
     * `imprimerInventaire()`) : `InventaireController` lui-même n'impose
     * aucune restriction de statut côté bouton OU contrôleur — vérifié en
     * lisant `ImpressionController::imprimerInventaire()` (Tâche 2), qui ne
     * teste QUE le cloisonnement par magasin, jamais `getStatut()`. Un
     * inventaire encore `EN_COURS` (pas de bouton Imprimer dans l'écran de
     * détail, mais rien n'empêche un accès direct par URL) doit donc lui
     * aussi s'imprimer avec succès — écart documenté par rapport à une
     * éventuelle attente implicite du brief, testé tel quel plutôt que
     * supposé.
     */
    public function testImprimerUnInventaireEnCoursReussitAussiCarLeControleurNeVerifiePasLeStatut(): void
    {
        $magasin = $this->creerMagasinJetable();
        $inventaire = $this->creerInventaireUseCase->execute(
            new CreerInventaireCommande(idMagasin: $magasin->getIdMagasin(), date: null, commentaire: null, lignes: []),
            'testeur.t5-imp-fixture',
        );
        self::assertSame('EN_COURS', $inventaire->getStatut(), 'Précondition : l\'inventaire jetable ne doit pas être validé.');

        $magasinier = $this->creerUtilisateurJetable('t5-imp-inv-encours', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($magasin);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $this->client->request('GET', sprintf('/editions/inventaire/%s/imprimer', $inventaire->getIdInventaire()));

        self::assertResponseIsSuccessful('Le contrôleur ne vérifie pas le statut — seul le cloisonnement par magasin est appliqué.');
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');
    }

    // ------------------------------------------------------------------
    // Cloisonnement (IDOR — 404, jamais 403)
    // ------------------------------------------------------------------

    public function testUnMagasinierNePeutPasImprimerUnDocumentDunAutreMagasin(): void
    {
        $magasinA = $this->creerMagasinJetable();
        $magasinB = $this->creerMagasinJetable();

        $produitB = $this->creerProduitJetable($magasinB);
        $this->approvisionnerJetable($magasinB, $produitB, 10);
        $commandeB = $this->creerCommandeJetable($produitB, 5, 'BC-T5-IDOR-'.substr(uniqid(), -8));
        $bonLivraisonB = $this->validerBonLivraisonJetable($commandeB, $produitB, '5');
        $entreeStockB = $this->creerEntreeStockJetable($magasinB, $produitB);
        $inventaireB = $this->creerInventaireValideJetable($magasinB);

        $magasinier = $this->creerUtilisateurJetable('t5-idor', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($magasinA);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $this->client->request('GET', sprintf('/editions/bon-commande/%s/imprimer', $commandeB->getIdCommande()));
        self::assertResponseStatusCodeSame(404, 'imprimerBonCommande() : un BC hors périmètre doit renvoyer 404, pas 403.');

        $this->client->request('GET', sprintf('/editions/bon-livraison/%s/imprimer', $bonLivraisonB->getIdBonLivraison()));
        self::assertResponseStatusCodeSame(404, 'imprimerBonLivraison() : un BL hors périmètre doit renvoyer 404, pas 403.');

        $this->client->request('GET', sprintf('/editions/entree-stock/%s/imprimer', $entreeStockB->getIdEntreeStock()));
        self::assertResponseStatusCodeSame(404, 'imprimerEntreeStock() : une entrée de stock hors périmètre doit renvoyer 404, pas 403.');

        $this->client->request('GET', sprintf('/editions/inventaire/%s/imprimer', $inventaireB->getIdInventaire()));
        self::assertResponseStatusCodeSame(404, 'imprimerInventaire() : un inventaire hors périmètre doit renvoyer 404, pas 403.');

        // Aucune de ces tentatives refusées ne doit avoir journalisé
        // d'impression.
        $nombreAudits = (int) $this->connection->fetchOne("SELECT COUNT(*) FROM AuditLog WHERE Action = 'IMPRESSION' AND Utilisateur = ?", [$magasinier->getUserIdentifier()]);
        self::assertSame(0, $nombreAudits, 'Aucun accès refusé (404) ne doit journaliser une impression.');
    }

    // ------------------------------------------------------------------
    // Ronde de correction 1 (revue finale) : aucun UPDATE parasite
    // ------------------------------------------------------------------

    /**
     * Preuve empirique (patron du reviewer, brief section « Vérification du
     * correctif ») : `Com_update` (statut de session MySQL) ne doit pas
     * progresser entre juste avant et juste après l'appel HTTP — même
     * mécanisme/root cause que `ExportControllerTest::testExporterStockSansFiltreMagasinNemetAucunUpdate()`
     * (`StockRepository::trouverEtatStockPourMagasins()`, Tâche 5
     * fix-round-1) : un `flush()` d'audit calculant un changeset sur des
     * entités juste chargées en lecture (document + lignes) émettait un
     * `UPDATE` no-op sur chacune d'elles avant `AuditWriter::markReadOnly()`.
     * Cas mesuré et confirmé par la revue finale : `imprimerBonLivraison()`
     * (1 `BonLivraison` + N `LigneBL`).
     */
    public function testImprimerUnBonDeLivraisonNemetAucunUpdateParasite(): void
    {
        $magasin = $this->creerMagasinJetable();
        $produit = $this->creerProduitJetable($magasin);
        $this->approvisionnerJetable($magasin, $produit, 10);
        $commande = $this->creerCommandeJetable($produit, 5, 'BC-T5FIX-BL-'.substr(uniqid(), -8));
        $bonLivraison = $this->validerBonLivraisonJetable($commande, $produit, '5');

        $magasinier = $this->creerUtilisateurJetable('t5fix-imp-bl', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($magasin);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $comUpdateAvant = $this->lireComUpdate();

        $this->client->request('GET', sprintf('/editions/bon-livraison/%s/imprimer', $bonLivraison->getIdBonLivraison()));

        self::assertResponseIsSuccessful();

        $comUpdateApres = $this->lireComUpdate();

        self::assertSame(
            $comUpdateAvant,
            $comUpdateApres,
            'Aucun UPDATE ne doit être émis par imprimerBonLivraison() : le chargement en lecture seule du BonLivraison/de la Commande/des LigneBL ne doit jamais déclencher de flush() écrivant (AuditWriter::markReadOnly()).',
        );
    }

    public function testImprimerUnBonDeCommandeNemetAucunUpdateParasite(): void
    {
        $magasin = $this->creerMagasinJetable();
        $produit = $this->creerProduitJetable($magasin);
        $commande = $this->creerCommandeJetable($produit, 5, 'BC-T5FIX-BC-'.substr(uniqid(), -8));

        $magasinier = $this->creerUtilisateurJetable('t5fix-imp-bc', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($magasin);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $comUpdateAvant = $this->lireComUpdate();

        $this->client->request('GET', sprintf('/editions/bon-commande/%s/imprimer', $commande->getIdCommande()));

        self::assertResponseIsSuccessful();

        $comUpdateApres = $this->lireComUpdate();

        self::assertSame($comUpdateAvant, $comUpdateApres, 'Aucun UPDATE ne doit être émis par imprimerBonCommande().');
    }

    public function testImprimerUneEntreeDeStockNemetAucunUpdateParasite(): void
    {
        $magasin = $this->creerMagasinJetable();
        $produit = $this->creerProduitJetable($magasin);
        $entreeStock = $this->creerEntreeStockJetable($magasin, $produit);

        $magasinier = $this->creerUtilisateurJetable('t5fix-imp-es', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($magasin);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $comUpdateAvant = $this->lireComUpdate();

        $this->client->request('GET', sprintf('/editions/entree-stock/%s/imprimer', $entreeStock->getIdEntreeStock()));

        self::assertResponseIsSuccessful();

        $comUpdateApres = $this->lireComUpdate();

        self::assertSame($comUpdateAvant, $comUpdateApres, 'Aucun UPDATE ne doit être émis par imprimerEntreeStock().');
    }

    public function testImprimerUnInventaireNemetAucunUpdateParasite(): void
    {
        $magasin = $this->creerMagasinJetable();
        $inventaire = $this->creerInventaireValideJetable($magasin);

        $magasinier = $this->creerUtilisateurJetable('t5fix-imp-inv', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($magasin);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $comUpdateAvant = $this->lireComUpdate();

        $this->client->request('GET', sprintf('/editions/inventaire/%s/imprimer', $inventaire->getIdInventaire()));

        self::assertResponseIsSuccessful();

        $comUpdateApres = $this->lireComUpdate();

        self::assertSame($comUpdateAvant, $comUpdateApres, 'Aucun UPDATE ne doit être émis par imprimerInventaire().');
    }

    /**
     * `SHOW SESSION STATUS LIKE 'Com_update'` — patron réutilisé du
     * reviewer (brief), déjà repris tel quel dans `ExportControllerTest`.
     */
    private function lireComUpdate(): int
    {
        $ligne = $this->connection->fetchAssociative("SHOW SESSION STATUS LIKE 'Com_update'");
        self::assertIsArray($ligne, 'SHOW SESSION STATUS LIKE \'Com_update\' doit renvoyer une ligne.');

        return (int) $ligne['Value'];
    }

    // ------------------------------------------------------------------
    // Document inexistant → 404
    // ------------------------------------------------------------------

    public function testImprimerUnDocumentInexistantRenvoie404PourLesQuatreTypes(): void
    {
        $magasin = $this->creerMagasinJetable();
        $magasinier = $this->creerUtilisateurJetable('t5-404', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($magasin);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $idInexistant = '999999999';

        $this->client->request('GET', '/editions/bon-commande/'.$idInexistant.'/imprimer');
        self::assertResponseStatusCodeSame(404);

        $this->client->request('GET', '/editions/bon-livraison/'.$idInexistant.'/imprimer');
        self::assertResponseStatusCodeSame(404);

        $this->client->request('GET', '/editions/entree-stock/'.$idInexistant.'/imprimer');
        self::assertResponseStatusCodeSame(404);

        $this->client->request('GET', '/editions/inventaire/'.$idInexistant.'/imprimer');
        self::assertResponseStatusCodeSame(404);
    }

    // ------------------------------------------------------------------
    // Fixtures
    // ------------------------------------------------------------------

    private function creerMagasinJetable(): Magasin
    {
        $magasin = new Magasin();
        $magasin->setNomMagasin(sprintf('Magasin jetable T5-Impression %s', substr(uniqid(), -8)));
        $magasin->setEstActive(true);
        $this->entityManager->persist($magasin);
        $this->entityManager->flush();

        return $magasin;
    }

    private function creerProduitJetable(Magasin $magasin): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('T5IMP%s%02d', substr(uniqid(), -8), $this->compteur++),
            libelle: 'Produit jetable T5-Impression',
            description: null,
            idMagasin: $magasin->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.t5-imp-fixture')->produit;
    }

    private function creerCommandeJetable(Produit $produit, int $quantite, string $numeroBonCommande): Commande
    {
        $client = new Client();
        $client->setNom('Client jetable T5-Impression '.substr(uniqid(), -8));
        $this->entityManager->persist($client);
        $this->entityManager->flush();

        $commande = new CreerCommandeCommande(
            idClient: $client->getIdClient(),
            idMagasin: null,
            commun: false,
            dateCommande: new \DateTimeImmutable('2026-02-01'),
            numeroBonCommande: $numeroBonCommande,
            lignes: [new LigneCommandeCommande(idProduit: (string) $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        return $this->creerCommandeUseCase->execute($commande, 'testeur.t5-imp-fixture')->commande;
    }

    private function validerBonLivraisonJetable(Commande $commande, Produit $produit, string $quantite): BonLivraison
    {
        $donnees = new ValiderBonLivraisonCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idCommande: $commande->getIdCommande(),
            numBonLivraison: 'BL-T5-IMP-'.substr(uniqid(), -8),
            lignes: [new LigneBonLivraisonCommande(idProduit: (string) $produit->getIdProduit(), quantite: $quantite)],
        );

        return $this->validerBonLivraisonUseCase->execute($commande, $donnees, 'testeur.t5-imp-fixture')->bonLivraison;
    }

    private function approvisionnerJetable(Magasin $magasin, Produit $produit, int $quantite): void
    {
        $this->saisirEntreeStockUseCase->execute(
            new SaisirEntreeStockCommande(
                idMagasin: $magasin->getIdMagasin(),
                idFournisseur: $this->fournisseur->getIdFournisseur(),
                refLivraison: 'APP-T5-IMP-'.substr(uniqid(), -8),
                dateAppro: new \DateTimeImmutable('2026-01-01'),
                lignes: [new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: (string) $quantite)],
            ),
            'testeur.t5-imp-fixture',
        );
    }

    private function creerEntreeStockJetable(Magasin $magasin, Produit $produit): EntreeStock
    {
        $commande = new SaisirEntreeStockCommande(
            idMagasin: $magasin->getIdMagasin(),
            idFournisseur: $this->fournisseur->getIdFournisseur(),
            refLivraison: 'T5IMPES'.substr(uniqid(), -10),
            dateAppro: new \DateTimeImmutable('2026-02-01'),
            lignes: [new LigneEntreeStockCommande(idProduit: (string) $produit->getIdProduit(), quantite: '5')],
        );

        return $this->saisirEntreeStockUseCase->execute($commande, 'testeur.t5-imp-fixture')->entreeStock;
    }

    private function creerInventaireValideJetable(Magasin $magasin): Inventaire
    {
        $inventaire = $this->creerInventaireUseCase->execute(
            new CreerInventaireCommande(idMagasin: $magasin->getIdMagasin(), date: null, commentaire: null, lignes: []),
            'testeur.t5-imp-fixture',
        );

        $this->validerInventaireUseCase->execute($inventaire, 'testeur.t5-imp-fixture');

        return $inventaire;
    }

    /**
     * @param list<string> $roles
     */
    private function creerUtilisateurJetable(string $prefixe, array $roles): User
    {
        $utilisateur = new User();
        $utilisateur->setEmail(sprintf('t5imp.%s.%s@t.test', $prefixe, substr(uniqid(), -8)));
        $utilisateur->setRoles($roles);
        $utilisateur->setPassword($this->passwordHasher->hashPassword($utilisateur, self::MOT_DE_PASSE));
        $utilisateur->setFirstConnexion(false);

        $this->entityManager->persist($utilisateur);
        $this->entityManager->flush();

        self::assertNotNull($utilisateur->getId(), 'Précondition : l\'utilisateur jetable doit avoir été réellement persisté.');

        return $utilisateur;
    }
}
