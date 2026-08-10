<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerInventaireCommande;
use App\Application\Command\CreerModifierProduitCommande;
use App\Application\Command\LigneEntreeStockCommande;
use App\Application\Command\SaisirEntreeStockCommande;
use App\Application\UseCase\CreerInventaireUseCase;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Application\UseCase\SaisirEntreeStockUseCase;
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
 * Tâche 7 (M6) — test HTTP réel du contrôleur `InventaireController` (Tâche
 * 4), via de VRAIES requêtes (`WebTestCase`/`KernelBrowser`) : la couverture
 * métier fine (RG-INV-05 à -09) est déjà exhaustive au niveau use case
 * (Tâches 2/3/6, `CreerInventaireUseCaseTest`, `SaisirComptageUseCaseTest`,
 * `ValiderAnnulerInventaireUseCaseTest`) — ce fichier teste UNIQUEMENT la
 * couche HTTP : permissions via `PermissionVoter` réellement appliquées sur
 * une requête, cloisonnement par magasin (IDOR 404, sélecteur restreint,
 * POST forgé), et le câblage réel requête → DTO → use case → écriture.
 *
 * Patron exact : `EntreeStockControllerTest` (M3, désigné par le brief) —
 * `disableReboot()` (une seule connexion DBAL sur toute la séquence de
 * requêtes HTTP), transaction englobante `beginTransaction()`/`rollBack()`
 * en `setUp()`/`tearDown()` (CLAUDE.md règle 6 : `AuditLog`/`MouvementStock`
 * immuables, donc rollback plutôt que suppression), helper
 * `creerUtilisateurJetable()`, `$this->client->loginUser()`, formulaires
 * soumis via `$crawler->filter('form')->last()->form([...])` puis
 * `$this->client->submit($formulaire)`, jetons CSRF réels crawlés (jamais
 * fabriqués à la main, sauf dans le patron IDOR où le jeton n'a de toute
 * façon aucune importance puisque le contrôle de périmètre est placé AVANT
 * la vérification CSRF).
 */
final class InventaireControllerTest extends WebTestCase
{
    private const MOT_DE_PASSE = 'Provisoire-2026-Xk!';

    private KernelBrowser $client;

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private UserPasswordHasherInterface $passwordHasher;

    private CreerInventaireUseCase $creerInventaireUseCase;

    private CreerModifierProduitUseCase $creerProduitUseCase;

    private SaisirEntreeStockUseCase $saisirEntreeStockUseCase;

    private Fournisseur $fournisseur;

    private int $compteur = 0;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->passwordHasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        $this->creerInventaireUseCase = self::getContainer()->get(CreerInventaireUseCase::class);
        $this->creerProduitUseCase = self::getContainer()->get(CreerModifierProduitUseCase::class);
        $this->saisirEntreeStockUseCase = self::getContainer()->get(SaisirEntreeStockUseCase::class);

        $this->connection->beginTransaction();

        $fournisseur = new Fournisseur();
        $fournisseur->setNomFournisseur('Fournisseur jetable T7 '.substr(uniqid(), -10));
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
    // Permissions (CREER_SAISIR_INVENTAIRE / VALIDER_INVENTAIRE / ANNULER_INVENTAIRE)
    // ------------------------------------------------------------------

    /**
     * `PermissionVoter` réserve les trois permissions du module à
     * magasinier/admin — un magasinier et un administrateur doivent tous
     * deux accéder au formulaire de création ET à la liste (permission
     * commune aux deux actions, brief §1).
     */
    public function testUnMagasinierEtUnAdminAccedentAuFormulaireDeCreationEtALaListe(): void
    {
        $magasinier = $this->creerUtilisateurJetable('t7-perm-mag', ['ROLE_MAGASINIER']);
        $this->client->loginUser($magasinier);

        $this->client->request('GET', '/inventaires/nouveau');
        self::assertResponseIsSuccessful('CREER_SAISIR_INVENTAIRE doit autoriser un magasinier sur le formulaire de création.');

        $this->client->request('GET', '/inventaires');
        self::assertResponseIsSuccessful('CREER_SAISIR_INVENTAIRE doit autoriser un magasinier sur la liste.');

        $admin = $this->creerUtilisateurJetable('t7-perm-admin', ['ROLE_ADMIN']);
        $this->client->loginUser($admin);

        $this->client->request('GET', '/inventaires/nouveau');
        self::assertResponseIsSuccessful('CREER_SAISIR_INVENTAIRE doit autoriser un administrateur sur le formulaire de création.');

        $this->client->request('GET', '/inventaires');
        self::assertResponseIsSuccessful('CREER_SAISIR_INVENTAIRE doit autoriser un administrateur sur la liste.');
    }

    /**
     * Un rôle non prévu par la matrice (secrétaire, comme dans
     * `EntreeStockControllerTest`) doit être refusé sur le formulaire de
     * création — 403, pas une redirection silencieuse.
     */
    public function testUnSecretaireEstRefuseSurLeFormulaireDeCreationDInventaire(): void
    {
        $secretaire = $this->creerUtilisateurJetable('t7-403-creer', ['ROLE_SECRETAIRE']);
        $this->client->loginUser($secretaire);

        $this->client->request('GET', '/inventaires/nouveau');

        self::assertResponseStatusCodeSame(403, 'CREER_SAISIR_INVENTAIRE est réservée à magasinier/admin.');
    }

    /**
     * Les trois actions d'écriture significatives (`comptage`, `valider`,
     * `annuler`) doivent, elles aussi, refuser un secrétaire — même sur un
     * inventaire qui existe réellement (la permission est vérifiée AVANT
     * toute résolution/cloisonnement, cf. `InventaireController`).
     */
    public function testUnSecretaireEstRefuseSurComptageValiderEtAnnulerUnInventaire(): void
    {
        $magasin = $this->creerMagasinJetable();
        $inventaire = $this->creerInventaireJetable($magasin);

        $secretaire = $this->creerUtilisateurJetable('t7-403-actions', ['ROLE_SECRETAIRE']);
        $this->client->loginUser($secretaire);

        $this->client->request('GET', '/inventaires/'.$inventaire->getIdInventaire().'/comptage');
        self::assertResponseStatusCodeSame(403, 'CREER_SAISIR_INVENTAIRE (comptage) est refusée à un secrétaire.');

        $this->client->request('GET', '/inventaires/'.$inventaire->getIdInventaire().'/valider');
        self::assertResponseStatusCodeSame(403, 'VALIDER_INVENTAIRE est refusée à un secrétaire.');
        // RG-INV-12 : message EXACT (CLAUDE.md règle 8), pas seulement le
        // code de statut.
        self::assertStringContainsString(
            "Vous n'êtes pas autorisé à valider un inventaire.",
            (string) $this->client->getResponse()->getContent(),
            'RG-INV-12 exige le message exact de la matrice des règles métier.',
        );

        $this->client->request('GET', '/inventaires/'.$inventaire->getIdInventaire().'/annuler');
        self::assertResponseStatusCodeSame(403, 'ANNULER_INVENTAIRE est refusée à un secrétaire.');
    }

    // ------------------------------------------------------------------
    // Cloisonnement
    // ------------------------------------------------------------------

    /**
     * Le sélecteur restreint du gabarit n'empêche qu'une sélection via
     * l'UI — un magasinier du magasin A qui forge directement un POST avec
     * `id_magasin` du magasin B ne doit PAS pouvoir y faire créer
     * l'inventaire : refus 403, et surtout AUCUNE écriture en base. Même
     * patron que `EntreeStockControllerTest::testUnMagasinierNePeutPasForgerUnPostPourCreerUneEntreeDansUnAutreMagasin`.
     */
    public function testUnMagasinierNePeutPasForgerUnPostPourCreerUnInventaireDansUnAutreMagasin(): void
    {
        $magasinA = $this->creerMagasinJetable();
        $magasinB = $this->creerMagasinJetable();

        $magasinier = $this->creerUtilisateurJetable('t7-idor-creer', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($magasinA);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        // Crawle une page réellement accessible (sans magasin sélectionné,
        // le jeton CSRF de création n'est pas spécifique à un magasin) pour
        // obtenir un jeton valide, puis forge le POST à la main.
        $crawler = $this->client->request('GET', '/inventaires/nouveau');
        self::assertResponseIsSuccessful();
        $jetonCsrf = (string) $crawler->filter('input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', '/inventaires/nouveau', [
            '_csrf_token' => $jetonCsrf,
            'id_magasin' => $magasinB->getIdMagasin(),
            'tout_le_magasin' => '1',
        ]);

        self::assertResponseStatusCodeSame(403, 'Un id_magasin hors périmètre doit être refusé (403), pas silencieusement accepté.');

        $nombreInventaires = $this->connection->fetchOne(
            'SELECT COUNT(*) FROM Inventaire WHERE IDMagasin = ?',
            [$magasinB->getIdMagasin()],
        );
        self::assertSame(0, (int) $nombreInventaires, 'Aucun inventaire ne doit avoir été créé pour le magasin hors périmètre.');
    }

    /**
     * Accès direct par `id` (IDOR) : un magasinier du magasin A ne doit PAS
     * pouvoir accéder à `comptage`/`valider`/`annuler` d'un inventaire du
     * magasin B, même en devinant/énumérant son `id` — 404, JAMAIS 403 (qui
     * confirmerait l'existence de l'inventaire). Même patron que
     * `EntreeStockControllerTest::testUnMagasinierNePeutPasAccederAUneEntreeDunAutreMagasin`.
     */
    public function testUnMagasinierNePeutPasAccederAUnInventaireDunAutreMagasin(): void
    {
        $magasinA = $this->creerMagasinJetable();
        $magasinB = $this->creerMagasinJetable();

        $inventaireMagasinB = $this->creerInventaireJetable($magasinB);

        $magasinier = $this->creerUtilisateurJetable('t7-idor-acces', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($magasinA);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $this->client->request('GET', '/inventaires/'.$inventaireMagasinB->getIdInventaire().'/comptage');
        self::assertResponseStatusCodeSame(404, 'comptage() : un inventaire hors périmètre doit renvoyer 404, pas 403.');

        $this->client->request('GET', '/inventaires/'.$inventaireMagasinB->getIdInventaire().'/valider');
        self::assertResponseStatusCodeSame(404, 'valider() (GET) : un inventaire hors périmètre doit renvoyer 404, pas 403.');

        // Le contrôle de périmètre est volontairement placé AVANT la
        // vérification CSRF (cf. docblock de `InventaireController`) : même
        // sans jeton valide, la réponse doit rester 404, pas 403.
        $this->client->request(
            'POST',
            '/inventaires/'.$inventaireMagasinB->getIdInventaire().'/annuler',
            ['_csrf_token' => 'peu-importe'],
        );
        self::assertResponseStatusCodeSame(404, 'annuler() : un inventaire hors périmètre doit renvoyer 404, pas 403.');
    }

    /**
     * Le sélecteur de magasin du formulaire de création ne doit lister QUE
     * le magasin de l'utilisateur connecté.
     */
    public function testUnMagasinierNeVoitQueSonMagasinDansLeSelecteurDuFormulaireDeCreation(): void
    {
        $magasinA = $this->creerMagasinJetable();
        $magasinB = $this->creerMagasinJetable();

        $magasinier = $this->creerUtilisateurJetable('t7-selecteur', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($magasinA);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $crawler = $this->client->request('GET', '/inventaires/nouveau');
        self::assertResponseIsSuccessful();

        $selecteur = $crawler->filter('#selectMagasinChoix');
        self::assertStringContainsString(
            (string) $magasinA->getNomMagasin(),
            $selecteur->text(),
            'Le magasin de l\'utilisateur doit rester sélectionnable.',
        );
        self::assertStringNotContainsString(
            (string) $magasinB->getNomMagasin(),
            $selecteur->text(),
            'Un magasin hors périmètre ne doit même pas apparaître dans le sélecteur.',
        );
    }

    // ------------------------------------------------------------------
    // Parcours nominal bout en bout HTTP
    // ------------------------------------------------------------------

    /**
     * LE test qui prouve que le contrôleur relie correctement la chaîne
     * HTTP → DTO → use case → écriture réelle : un magasinier authentifié
     * crée un inventaire (POST réel, CSRF crawlé), saisit un comptage avec
     * un écart (POST réel), valide (POST réel) — vérifié par SQL DIRECT que
     * `Stock.QtéEnStock` a réellement changé, qu'un `MouvementStock`
     * `AJUSTEMENT_INVENTAIRE` existe, et que l'inventaire est bien `VALIDE`
     * en base.
     */
    public function testUnMagasinierRealiseLeParcoursCompletDeCreationComptageEtValidationDUnInventaire(): void
    {
        $magasin = $this->creerMagasinJetable();
        $magasinier = $this->creerUtilisateurJetable('t7-e2e', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($magasin);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        // Stock initial 10 sur un unique produit du magasin jetable — le
        // mode « tout le magasin » (case cochée par défaut sur le
        // formulaire de création) capturera exactement cette ligne.
        $produit = $this->creerProduitAvecStock($magasin, '10');

        $crawlerCreation = $this->client->request('GET', '/inventaires/nouveau', ['id_magasin' => $magasin->getIdMagasin()]);
        self::assertResponseIsSuccessful();

        $formulaireCreation = $crawlerCreation->filter('form')->last()->form([
            'date_inventaire' => '2026-03-01',
            'commentaire' => 'Inventaire E2E T7',
        ]);
        $this->client->submit($formulaireCreation);

        self::assertResponseRedirects(null, 302, 'La création réussie doit rediriger vers l\'écran de comptage.');
        $location = (string) $this->client->getResponse()->headers->get('Location');
        self::assertMatchesRegularExpression('#^/inventaires/\d+/comptage$#', $location);
        preg_match('#^/inventaires/(\d+)/comptage$#', $location, $matches);
        $idInventaire = $matches[1];

        $inventaireEnBase = $this->connection->fetchAssociative('SELECT * FROM Inventaire WHERE IDInventaire = ?', [$idInventaire]);
        self::assertNotFalse($inventaireEnBase, 'L\'inventaire doit avoir été réellement inséré — preuve que le contrôleur a bien appelé le use case.');
        self::assertSame('EN_COURS', $inventaireEnBase['Statut']);
        self::assertSame($magasin->getIdMagasin(), (string) $inventaireEnBase['IDMagasin']);

        // --- Comptage, avec un écart ---
        $crawlerComptage = $this->client->request('GET', '/inventaires/'.$idInventaire.'/comptage');
        self::assertResponseIsSuccessful();

        $formulaireComptage = $crawlerComptage->filter('form')->last()->form([
            'lignes[0][quantite_comptee]' => '13',
            'lignes[0][commentaire]' => 'Écart constaté au comptage (T7 E2E)',
        ]);
        $this->client->submit($formulaireComptage);
        self::assertResponseRedirects('/inventaires/'.$idInventaire.'/comptage');

        $ligneApresComptage = $this->connection->fetchAssociative(
            'SELECT QtéComptée FROM LigneInventaire WHERE IDInventaire = ? AND IDProduit = ?',
            [$idInventaire, $produit->getIdProduit()],
        );
        self::assertNotFalse($ligneApresComptage);
        self::assertSame('13', (string) $ligneApresComptage['QtéComptée']);

        // Le stock ne doit pas encore avoir bougé au stade du comptage
        // (RG-INV-09 : l'ajustement n'a lieu qu'à la validation).
        $stockAvantValidation = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame('10', (string) $stockAvantValidation);

        // --- Validation ---
        $crawlerValidation = $this->client->request('GET', '/inventaires/'.$idInventaire.'/valider');
        self::assertResponseIsSuccessful();

        $formulaireValidation = $crawlerValidation->filter('form')->last()->form();
        $this->client->submit($formulaireValidation);
        self::assertResponseRedirects('/inventaires');

        $stockApresValidation = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame('13', (string) $stockApresValidation, 'GestionnaireStock doit avoir réellement fait bouger le stock — preuve du câblage requête → DTO → use case → écriture.');

        $mouvements = $this->connection->fetchAllAssociative(
            'SELECT * FROM MouvementStock WHERE TypeDocumentSource = ? AND IDDocumentSource = ?',
            ['INVENTAIRE', $idInventaire],
        );
        self::assertCount(1, $mouvements);
        self::assertSame('AJUSTEMENT_INVENTAIRE', $mouvements[0]['TypeMouvement']);
        self::assertSame('E', $mouvements[0]['Sens']);
        self::assertSame('3', (string) $mouvements[0]['Quantité']);

        $statutFinal = $this->connection->fetchOne('SELECT Statut FROM Inventaire WHERE IDInventaire = ?', [$idInventaire]);
        self::assertSame('VALIDE', (string) $statutFinal);
    }

    // ------------------------------------------------------------------
    // Écran d'annulation (confirmation GET, exécution POST)
    // ------------------------------------------------------------------

    /**
     * GET sur la route d'annulation affiche l'écran de confirmation SANS
     * rien écrire — vérifié par SQL que le statut n'a pas changé après le
     * GET.
     */
    public function testEcranDAnnulationAfficheLaConfirmationSansRienEcrire(): void
    {
        $magasin = $this->creerMagasinJetable();
        $inventaire = $this->creerInventaireJetable($magasin);

        $magasinier = $this->creerUtilisateurJetable('t7-annul-get', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($magasin);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $crawler = $this->client->request('GET', '/inventaires/'.$inventaire->getIdInventaire().'/annuler');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('irréversible', $crawler->filter('body')->text(), 'L\'écran de confirmation doit avertir explicitement de l\'irréversibilité.');

        $statutApresGet = $this->connection->fetchOne('SELECT Statut FROM Inventaire WHERE IDInventaire = ?', [$inventaire->getIdInventaire()]);
        self::assertSame('EN_COURS', (string) $statutApresGet, 'Un GET sur l\'écran de confirmation ne doit rien écrire.');
    }

    /**
     * POST avec CSRF valide exécute réellement l'annulation — statut →
     * `ANNULE` en base.
     */
    public function testAnnulerExecuteReellementLAnnulationEnPost(): void
    {
        $magasin = $this->creerMagasinJetable();
        $inventaire = $this->creerInventaireJetable($magasin);

        $magasinier = $this->creerUtilisateurJetable('t7-annul-post', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($magasin);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $crawler = $this->client->request('GET', '/inventaires/'.$inventaire->getIdInventaire().'/annuler');
        self::assertResponseIsSuccessful();

        $formulaire = $crawler->filter('form')->last()->form();
        $this->client->submit($formulaire);

        self::assertResponseRedirects('/inventaires');

        $statutApresPost = $this->connection->fetchOne('SELECT Statut FROM Inventaire WHERE IDInventaire = ?', [$inventaire->getIdInventaire()]);
        self::assertSame('ANNULE', (string) $statutApresPost, 'Le POST doit avoir réellement exécuté l\'annulation.');
    }

    // ------------------------------------------------------------------
    // Fixtures
    // ------------------------------------------------------------------

    private function creerMagasinJetable(): Magasin
    {
        $magasin = new Magasin();
        $magasin->setNomMagasin(sprintf('Magasin jetable T7-Inventaire %s', substr(uniqid(), -8)));
        $magasin->setEstActive(true);
        $this->entityManager->persist($magasin);
        $this->entityManager->flush();

        return $magasin;
    }

    private function creerInventaireJetable(Magasin $magasin): Inventaire
    {
        return $this->creerInventaireUseCase->execute(
            new CreerInventaireCommande(idMagasin: $magasin->getIdMagasin(), date: null, commentaire: null, lignes: []),
            'testeur.t7-fixture',
        );
    }

    private function creerProduitJetable(Magasin $magasin): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('T7P%s%02d', substr(uniqid(), -10), $this->compteur++),
            libelle: 'Produit jetable InventaireControllerTest',
            description: null,
            idMagasin: $magasin->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.t7-http')->produit;
    }

    private function creerProduitAvecStock(Magasin $magasin, string $quantite): Produit
    {
        $produit = $this->creerProduitJetable($magasin);

        $this->saisirEntreeStockUseCase->execute(
            new SaisirEntreeStockCommande(
                idMagasin: $magasin->getIdMagasin(),
                idFournisseur: $this->fournisseur->getIdFournisseur(),
                refLivraison: sprintf('T7%s', substr(uniqid(), -12)),
                dateAppro: new \DateTimeImmutable('2026-01-10'),
                lignes: [new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: $quantite)],
            ),
            'testeur.t7-http',
        );

        return $produit;
    }

    /**
     * @param list<string> $roles
     */
    private function creerUtilisateurJetable(string $prefixe, array $roles): User
    {
        $utilisateur = new User();
        $utilisateur->setEmail(sprintf('t7.%s.%s@t.test', $prefixe, substr(uniqid(), -8)));
        $utilisateur->setRoles($roles);
        $utilisateur->setPassword($this->passwordHasher->hashPassword($utilisateur, self::MOT_DE_PASSE));
        $utilisateur->setFirstConnexion(false);

        $this->entityManager->persist($utilisateur);
        $this->entityManager->flush();

        self::assertNotNull($utilisateur->getId(), 'Précondition : l\'utilisateur jetable doit avoir été réellement persisté.');

        return $utilisateur;
    }
}
