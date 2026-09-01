<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerCommandeCommande;
use App\Application\Command\CreerModifierProduitCommande;
use App\Application\Command\LigneCommandeCommande;
use App\Application\UseCase\CreerCommandeUseCase;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Domain\Entity\Client;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Exception\ClientObligatoireException;
use App\Domain\Exception\LigneRequiseException;
use App\Domain\Exception\ProduitMagasinIncompatibleException;
use App\Domain\Exception\QuantiteInvalideException;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * UC-M4-01, étapes 1-3 (Tâche 2 du sous-lot ① du module M4) — création d'un
 * bon de commande `ALC`, contre la vraie base et la vraie table `AuditLog`.
 *
 * ISOLATION — même patron que `SaisirEntreeStockUseCaseTest` (M3) : chaque
 * test s'exécute dans une transaction DBAL ouverte par setUp() et annulée
 * par tearDown().
 *
 * Couverture de base uniquement (cas nominal, RG-VTE-01/02/04, aucun
 * mouvement de stock) — la Tâche 5 dédiée approfondit la matrice RG-VTE.
 */
final class CreerCommandeUseCaseTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private CreerCommandeUseCase $useCase;

    private CreerModifierProduitUseCase $creerProduitUseCase;

    private Magasin $magasin1;

    private Magasin $magasin2;

    private Client $client;

    private int $compteur = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->useCase = self::getContainer()->get(CreerCommandeUseCase::class);
        $this->creerProduitUseCase = self::getContainer()->get(CreerModifierProduitUseCase::class);

        $this->connection->beginTransaction();

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        $magasin2 = $this->entityManager->getRepository(Magasin::class)->find('2');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        self::assertInstanceOf(Magasin::class, $magasin2, 'Précondition : le magasin 2 doit exister.');
        $this->magasin1 = $magasin1;
        $this->magasin2 = $magasin2;

        $client = new Client();
        $client->setNom('Client de test UC-M4-01');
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
     * Cas nominal : le magasin du document est dérivé du produit de la
     * PREMIÈRE ligne (décision #1bis), la commande et sa ligne sont
     * enregistrées, et AUCUN mouvement de stock n'est généré (invariant
     * CLAUDE.md — une commande ne modifie jamais le stock).
     */
    public function testUneCreationNominaleEnregistreLaCommandeEtSaLigneSansMouvementDeStock(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);

        $stockAvant = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame('0', (string) $stockAvant);

        $commande = new CreerCommandeCommande(
            idClient: $this->client->getIdClient(),
            idMagasin: null,
            commun: false,
            dateCommande: new \DateTimeImmutable('2026-01-15'),
            numeroBonCommande: 'BC-CLIENT-'.substr(uniqid(), -8),
            lignes: [new LigneCommandeCommande(idProduit: $produit->getIdProduit(), quantite: '25')],
        );

        $resultat = $this->useCase->execute($commande, 'testeur.uc-m4-01');

        self::assertNotNull($resultat->commande->getIdCommande());
        self::assertSame('ALC', $resultat->commande->getType());
        self::assertSame($this->magasin1->getIdMagasin(), $resultat->commande->getIdMagasin(), 'Décision #1bis : magasin dérivé du produit de la première ligne.');
        self::assertFalse($resultat->commande->isEstTraitee());
        self::assertFalse($resultat->commande->isEstCompleted());
        self::assertFalse($resultat->commande->isEstRegularise());

        $ligne = $this->connection->fetchAssociative(
            'SELECT * FROM LigneCde WHERE IDCommande = ?',
            [$resultat->commande->getIdCommande()],
        );
        self::assertNotFalse($ligne, 'La ligne doit avoir été insérée.');
        self::assertSame('25', (string) $ligne['Quantité']);
        self::assertSame($produit->getReference(), $ligne['Référence'], 'Référence figée au moment de la saisie.');
        self::assertSame($produit->getLibelle(), $ligne['LibProd'], 'Libellé figé au moment de la saisie.');

        // Invariant CLAUDE.md : une commande ne modifie JAMAIS le stock.
        $stockApres = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame('0', (string) $stockApres, 'Une commande ne doit jamais faire bouger le stock.');

        $mouvements = $this->connection->fetchAllAssociative(
            'SELECT * FROM MouvementStock WHERE IDProduit = ?',
            [$produit->getIdProduit()],
        );
        self::assertCount(0, $mouvements, 'Aucun mouvement de stock ne doit être généré par une commande.');

        $auditsCommande = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Entite = ? AND IDEntite = ?',
            ['Commande', $resultat->commande->getIdCommande()],
        );
        self::assertCount(1, $auditsCommande, 'Exactement une entrée CREATION doit être produite sur Commande.');
        self::assertSame('CREATION', $auditsCommande[0]['Action']);
        self::assertSame('SYMFONY', $auditsCommande[0]['Application']);
    }

    /**
     * Correctif (revue Tâche 2, finding Important) : SFD UC-M4-01, étape 1
     * — la date et le numéro de bon de commande sont des SAISIES de
     * l'utilisateur (celui du client), pas des valeurs auto-générées par le
     * système. Ce test prouve que ce sont bien les valeurs SOUMISES qui
     * sont persistées — une date délibérément éloignée d'aujourd'hui (pour
     * ne laisser aucune ambiguïté avec `new \DateTimeImmutable()`, la date
     * système), et un numéro fixe et vérifiable.
     */
    public function testLaDateEtLeNumeroDeBonDeCommandeSoumisSontPersistesTelsQuels(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $numeroBonCommande = 'BC-CLIENT-'.substr(uniqid(), -10);

        $commande = new CreerCommandeCommande(
            idClient: $this->client->getIdClient(),
            idMagasin: null,
            commun: false,
            dateCommande: new \DateTimeImmutable('2020-03-02'),
            numeroBonCommande: $numeroBonCommande,
            lignes: [new LigneCommandeCommande(idProduit: $produit->getIdProduit(), quantite: '2')],
        );

        $resultat = $this->useCase->execute($commande, 'testeur.uc-m4-01');

        self::assertSame('2020-03-02', $resultat->commande->getDateCommande()?->format('Y-m-d'), 'La date persistée doit être celle SOUMISE, pas la date système.');
        self::assertSame($numeroBonCommande, $resultat->commande->getNumeroBonCommande(), 'Le numéro persisté doit être celui SOUMIS.');

        $ligneEnBase = $this->connection->fetchAssociative(
            'SELECT DateCommande, `NuméroBonCommande` FROM Commande WHERE IDCommande = ?',
            [$resultat->commande->getIdCommande()],
        );
        self::assertNotFalse($ligneEnBase);
        self::assertSame('2020-03-02', substr((string) $ligneEnBase['DateCommande'], 0, 10), 'DateCommande en base doit être la date soumise, pas aujourd\'hui.');
        self::assertSame($numeroBonCommande, $ligneEnBase['NuméroBonCommande']);
        self::assertNotSame((new \DateTimeImmutable())->format('Y-m-d'), $ligneEnBase['DateCommande'], 'Ne doit pas être la date système du jour de l\'exécution du test.');
    }

    /**
     * RG-VTE-01 : client manquant, message exact, aucune écriture.
     */
    public function testUneCreationSansClientEstRefusee(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);

        $commande = new CreerCommandeCommande(
            idClient: null,
            idMagasin: null,
            commun: false,
            dateCommande: new \DateTimeImmutable('2026-01-15'),
            numeroBonCommande: 'BC-CLIENT-'.substr(uniqid(), -8),
            lignes: [new LigneCommandeCommande(idProduit: $produit->getIdProduit(), quantite: '5')],
        );

        try {
            $this->useCase->execute($commande, 'testeur.uc-m4-01');
            self::fail('ClientObligatoireException attendue.');
        } catch (ClientObligatoireException $exception) {
            self::assertSame('Veuillez sélectionner un client.', $exception->getMessage());
        }

        $auditsCommande = $this->connection->fetchAllAssociative(
            "SELECT * FROM AuditLog WHERE Entite = 'Commande' AND Utilisateur = 'testeur.uc-m4-01'",
        );
        self::assertCount(0, $auditsCommande, 'RG-VTE-01 refusée : aucune écriture d\'audit ne doit avoir été produite.');
    }

    /**
     * RG-VTE-01 : aucune ligne, message exact, aucune écriture.
     */
    public function testUneCreationSansAucuneLigneEstRefusee(): void
    {
        $commande = new CreerCommandeCommande(
            idClient: $this->client->getIdClient(),
            idMagasin: null,
            commun: false,
            dateCommande: new \DateTimeImmutable('2026-01-15'),
            numeroBonCommande: 'BC-CLIENT-'.substr(uniqid(), -8),
            lignes: [],
        );

        try {
            $this->useCase->execute($commande, 'testeur.uc-m4-01');
            self::fail('LigneRequiseException attendue.');
        } catch (LigneRequiseException $exception) {
            self::assertSame('Le bon de commande doit comporter au moins une ligne.', $exception->getMessage());
        }

        $commandes = $this->connection->fetchAllAssociative(
            'SELECT IDCommande FROM Commande WHERE IDClient = ?',
            [$this->client->getIdClient()],
        );
        self::assertCount(0, $commandes, 'RG-VTE-01 refusée : aucune commande ne doit avoir été insérée.');
    }

    /**
     * RG-VTE-02 : une quantité nulle sur une ligne est refusée, message
     * exact, aucune écriture.
     */
    public function testUneQuantiteNulleEstRefusee(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);

        $commande = new CreerCommandeCommande(
            idClient: $this->client->getIdClient(),
            idMagasin: null,
            commun: false,
            dateCommande: new \DateTimeImmutable('2026-01-15'),
            numeroBonCommande: 'BC-CLIENT-'.substr(uniqid(), -8),
            lignes: [new LigneCommandeCommande(idProduit: $produit->getIdProduit(), quantite: '0')],
        );

        try {
            $this->useCase->execute($commande, 'testeur.uc-m4-01');
            self::fail('QuantiteInvalideException attendue.');
        } catch (QuantiteInvalideException $exception) {
            self::assertSame('La quantité commandée doit être supérieure à zéro.', $exception->getMessage());
        }

        $commandes = $this->connection->fetchAllAssociative(
            'SELECT IDCommande FROM Commande WHERE IDClient = ?',
            [$this->client->getIdClient()],
        );
        self::assertCount(0, $commandes, 'RG-VTE-02 refusée : aucune commande ne doit avoir été insérée.');
    }

    /**
     * RG-VTE-04 : une ligne APRÈS la première portant un produit d'un AUTRE
     * magasin que celui déterminé par la première ligne est refusée
     * (`commun` non coché), message exact, rien n'est écrit (tout ou rien).
     */
    public function testUneLigneDUnAutreMagasinEstRefuseeSansCommun(): void
    {
        $produitMagasin1 = $this->creerProduitJetable($this->magasin1);
        $produitMagasin2 = $this->creerProduitJetable($this->magasin2);

        $commande = new CreerCommandeCommande(
            idClient: $this->client->getIdClient(),
            idMagasin: null,
            commun: false,
            dateCommande: new \DateTimeImmutable('2026-01-15'),
            numeroBonCommande: 'BC-CLIENT-'.substr(uniqid(), -8),
            lignes: [
                new LigneCommandeCommande(idProduit: $produitMagasin1->getIdProduit(), quantite: '3'),
                new LigneCommandeCommande(idProduit: $produitMagasin2->getIdProduit(), quantite: '4'),
            ],
        );

        try {
            $this->useCase->execute($commande, 'testeur.uc-m4-01');
            self::fail('ProduitMagasinIncompatibleException attendue.');
        } catch (ProduitMagasinIncompatibleException $exception) {
            self::assertSame(
                sprintf('Ce produit appartient au magasin %s. Cochez "document commun" pour mélanger les magasins.', $this->magasin1->getNomMagasin()),
                $exception->getMessage(),
            );
        }

        $commandes = $this->connection->fetchAllAssociative(
            'SELECT IDCommande FROM Commande WHERE IDClient = ?',
            [$this->client->getIdClient()],
        );
        self::assertCount(0, $commandes, 'RG-VTE-04 refusée : rien ne doit avoir été inséré (tout ou rien).');
    }

    /**
     * RG-VTE-04 (négatif) : `commun` coché autorise une ligne d'un AUTRE
     * magasin que celui déterminé par la première ligne.
     */
    public function testUneLigneDUnAutreMagasinEstAcceptéeAvecCommun(): void
    {
        $produitMagasin1 = $this->creerProduitJetable($this->magasin1);
        $produitMagasin2 = $this->creerProduitJetable($this->magasin2);

        $commande = new CreerCommandeCommande(
            idClient: $this->client->getIdClient(),
            idMagasin: null,
            commun: true,
            dateCommande: new \DateTimeImmutable('2026-01-15'),
            numeroBonCommande: 'BC-CLIENT-'.substr(uniqid(), -8),
            lignes: [
                new LigneCommandeCommande(idProduit: $produitMagasin1->getIdProduit(), quantite: '3'),
                new LigneCommandeCommande(idProduit: $produitMagasin2->getIdProduit(), quantite: '4'),
            ],
        );

        $resultat = $this->useCase->execute($commande, 'testeur.uc-m4-01');

        self::assertTrue($resultat->commande->isCommun());
        self::assertSame($this->magasin1->getIdMagasin(), $resultat->commande->getIdMagasin(), 'Le magasin du document reste celui de la première ligne, même avec commun coché.');

        $lignes = $this->connection->fetchAllAssociative(
            'SELECT * FROM LigneCde WHERE IDCommande = ?',
            [$resultat->commande->getIdCommande()],
        );
        self::assertCount(2, $lignes, 'Les deux lignes, de magasins différents, doivent être enregistrées.');
    }

    /**
     * T1 — `docs/Lot1/03_Etats_Documents.md` §1.1 : l'état `ENREGISTREE`
     * d'une commande est défini comme « Ligne Commande + LigneCde présentes ;
     * aucun BL rattaché ». Ce n'est PAS (encore) une méthode calculée
     * exposée par le code (aucun `EtatCommandeCalculateur::estEnregistree()`
     * ni équivalent à ce stade — `EtatCommandeCalculateur` ne porte que
     * `commandesNonSoldeesVisiblesPar()`, cf. Domain/Service/EtatCommandeCalculateur.php).
     * Ce test vérifie donc directement, en base, les deux conditions de la
     * définition documentaire à l'issue d'une création : la commande et sa
     * ligne existent, et aucun `BonLivraison` ne référence cette commande.
     */
    public function testUneCommandeFraichementCreeeEstDansLEtatEnregistree(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);

        $commande = new CreerCommandeCommande(
            idClient: $this->client->getIdClient(),
            idMagasin: null,
            commun: false,
            dateCommande: new \DateTimeImmutable('2026-01-15'),
            numeroBonCommande: 'BC-CLIENT-'.substr(uniqid(), -8),
            lignes: [new LigneCommandeCommande(idProduit: $produit->getIdProduit(), quantite: '7')],
        );

        $resultat = $this->useCase->execute($commande, 'testeur.uc-m4-01');
        $idCommande = $resultat->commande->getIdCommande();

        $commandeEnBase = $this->connection->fetchAssociative(
            'SELECT IDCommande FROM Commande WHERE IDCommande = ?',
            [$idCommande],
        );
        self::assertNotFalse($commandeEnBase, 'T1 : la Commande doit être présente.');

        $lignesEnBase = $this->connection->fetchAllAssociative(
            'SELECT * FROM LigneCde WHERE IDCommande = ?',
            [$idCommande],
        );
        self::assertCount(1, $lignesEnBase, 'T1 : la LigneCde doit être présente.');

        $blRattaches = $this->connection->fetchAllAssociative(
            'SELECT * FROM BonLivraison WHERE IDCommande = ?',
            [$idCommande],
        );
        self::assertCount(0, $blRattaches, 'T1 : aucun BL ne doit être rattaché à une commande fraîchement créée (état ENREGISTREE).');
    }

    /**
     * Renforce la vérification "aucun mouvement de stock" du cas nominal en
     * l'étendant à l'audit : aucune entrée `MOUVEMENT_STOCK` ne doit jamais
     * être produite par une création de commande (RT1/RT3 — une commande ne
     * modifie jamais le stock, et `GestionnaireStock` est seul à écrire les
     * mouvements). Recherche large (par utilisateur de test), pas seulement
     * sur l'entité `Commande`, pour couvrir aussi une éventuelle entrée
     * `MouvementStock`/`Produit` orpheline.
     */
    public function testUneCreationDeCommandeNeProduitJamaisDAuditMouvementDeStock(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);

        $commande = new CreerCommandeCommande(
            idClient: $this->client->getIdClient(),
            idMagasin: null,
            commun: false,
            dateCommande: new \DateTimeImmutable('2026-01-15'),
            numeroBonCommande: 'BC-CLIENT-'.substr(uniqid(), -8),
            lignes: [new LigneCommandeCommande(idProduit: $produit->getIdProduit(), quantite: '9')],
        );

        $this->useCase->execute($commande, 'testeur.uc-m4-01');

        $auditsMouvement = $this->connection->fetchAllAssociative(
            "SELECT * FROM AuditLog WHERE Utilisateur = ? AND Action = 'MOUVEMENT_STOCK'",
            ['testeur.uc-m4-01'],
        );
        self::assertCount(0, $auditsMouvement, 'RT1/RT3 : une création de commande ne doit jamais produire d\'audit MOUVEMENT_STOCK.');
    }

    /**
     * Révision docs/superpowers/specs/2026-08-22-confirmation-bl-et-modification-bc-design.md
     * §4 : le numéro de bon de commande devient facultatif — un champ vide
     * est auto-généré par `GenerateurNumeroBonCommandeCas1` au format
     * `BC-{IDMagasin}-{année}-{mois}-{séquence}`.
     */
    public function testUnNumeroDeBonDeCommandeVideEstAutoGenere(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);

        $commande = new CreerCommandeCommande(
            idClient: $this->client->getIdClient(),
            idMagasin: null,
            commun: false,
            dateCommande: new \DateTimeImmutable('2026-08-14'),
            numeroBonCommande: null,
            lignes: [new LigneCommandeCommande(idProduit: $produit->getIdProduit(), quantite: '3')],
        );

        $resultat = $this->useCase->execute($commande, 'testeur.numero-auto');

        // Le numéro auto-généré est basé sur la date SYSTÈME au moment de
        // l'exécution (`GenerateurNumeroBonCommandeCas1::generer($idMagasin, $maintenant)`,
        // appelé avec "maintenant" par `CreerCommandeUseCase`, jamais avec
        // `dateCommande` ci-dessus, qui reste une date métier antidatable) —
        // regex année/mois calculée dynamiquement pour ne pas casser au
        // changement de mois.
        $anneeMoisAttendu = (new \DateTimeImmutable())->format('Y-m');
        self::assertMatchesRegularExpression(
            '/^BC-'.preg_quote($this->magasin1->getIdMagasin(), '/').'-'.$anneeMoisAttendu.'-\d{4}$/',
            (string) $resultat->commande->getNumeroBonCommande(),
        );
    }

    /**
     * Un numéro fourni par le client n'est jamais écrasé par
     * l'auto-génération.
     */
    public function testUnNumeroDeBonDeCommandeFourniNEstJamaisEcrase(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);

        $commande = new CreerCommandeCommande(
            idClient: $this->client->getIdClient(),
            idMagasin: null,
            commun: false,
            dateCommande: new \DateTimeImmutable('2026-08-14'),
            numeroBonCommande: 'BC-CLIENT-FOURNI-123',
            lignes: [new LigneCommandeCommande(idProduit: $produit->getIdProduit(), quantite: '2')],
        );

        $resultat = $this->useCase->execute($commande, 'testeur.numero-fourni');

        self::assertSame('BC-CLIENT-FOURNI-123', $resultat->commande->getNumeroBonCommande());
    }

    /**
     * Deux commandes sans numéro, au même magasin et au même mois,
     * incrémentent la séquence — les deux numéros générés sont distincts.
     */
    public function testDeuxCommandesSansNumeroAuMemeMoisIncrementeLaSequence(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);

        $creerCommande = fn () => new CreerCommandeCommande(
            idClient: $this->client->getIdClient(),
            idMagasin: null,
            commun: false,
            dateCommande: new \DateTimeImmutable('2026-08-14'),
            numeroBonCommande: null,
            lignes: [new LigneCommandeCommande(idProduit: $produit->getIdProduit(), quantite: '1')],
        );

        $premiere = $this->useCase->execute($creerCommande(), 'testeur.sequence');
        $seconde = $this->useCase->execute($creerCommande(), 'testeur.sequence');

        self::assertNotSame($premiere->commande->getNumeroBonCommande(), $seconde->commande->getNumeroBonCommande());
    }

    private function creerProduitJetable(Magasin $magasin): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('T4P%s%02d', substr(uniqid(), -10), $this->compteur++),
            libelle: 'Produit jetable UC-M4-01',
            description: null,
            idMagasin: $magasin->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.uc-m4-01')->produit;
    }
}
