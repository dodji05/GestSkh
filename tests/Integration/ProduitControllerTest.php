<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Domain\Entity\Magasin;
use App\Domain\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * UC-M2-01 — test HTTP léger du premier contrôleur du module M2, et premier
 * consommateur RÉEL de `Permission::CREER_MODIFIER_PRODUIT` (M1, jusqu'ici
 * uniquement exercée par les tests unitaires de `PermissionVoter`, jamais
 * par une vraie requête).
 *
 * Contrairement à `SecurityFirewallTest`, `$client->loginUser()` est utilisé
 * ici délibérément : ce test ne vise pas à prouver l'authenticator ou le
 * throttling (déjà couverts), seulement le CÂBLAGE
 * `denyAccessUnlessGranted(Permission::CREER_MODIFIER_PRODUIT)` du
 * contrôleur et le parcours nominal de bout en bout.
 *
 * ISOLATION — même patron que `SecurityFirewallTest` : `disableReboot()`
 * pour garder une seule connexion DBAL sur toute la séquence de requêtes, et
 * un rollback en tearDown() (AuditLog est immuable, CLAUDE.md règle 6).
 *
 * Vérification exhaustive du formulaire (tous les cas d'erreur, tous les
 * rôles) hors périmètre : Tâche 9.
 */
final class ProduitControllerTest extends WebTestCase
{
    private const MOT_DE_PASSE = 'Provisoire-2026-Xk!';

    private KernelBrowser $client;

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private UserPasswordHasherInterface $passwordHasher;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->passwordHasher = self::getContainer()->get(UserPasswordHasherInterface::class);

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
     * La matrice des permissions (docs/Lot3/10_Securite.md §2) réserve
     * CREER_MODIFIER_PRODUIT au secrétaire et à l'administrateur : un
     * magasinier authentifié doit être refusé (403), pas seulement redirigé
     * vers /login (il EST authentifié — c'est bien une autorisation refusée,
     * pas une authentification manquante).
     */
    public function testUnMagasinierEstRefuseSurLeFormulaireDeCreation(): void
    {
        $utilisateur = $this->creerUtilisateurJetable('refus', ['ROLE_MAGASINIER']);
        $this->client->loginUser($utilisateur);

        $this->client->request('GET', '/produits/nouveau');

        self::assertResponseStatusCodeSame(403, 'RG-MAG : CREER_MODIFIER_PRODUIT est refusée à un simple magasinier.');
    }

    /**
     * Parcours nominal de bout en bout, via de vraies requêtes HTTP : un
     * secrétaire authentifié charge le formulaire, le soumet avec un jeton
     * CSRF réel (crawlé, pas forgé), et se retrouve redirigé vers la liste
     * avec le produit réellement inséré.
     */
    public function testUnSecretaireCreeUnProduitDeBoutEnBout(): void
    {
        $utilisateur = $this->creerUtilisateurJetable('creation', ['ROLE_SECRETAIRE']);
        $this->client->loginUser($utilisateur);

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');

        $crawler = $this->client->request('GET', '/produits/nouveau');
        self::assertResponseIsSuccessful();

        $reference = 'T2CTRL'.substr(uniqid(), -8);

        $formulaire = $crawler->selectButton('Enregistrer')->form([
            'reference' => $reference,
            'libelle' => 'Produit créé via HTTP',
            'description' => 'Créé par ProduitControllerTest',
            'id_magasin' => $magasin1->getIdMagasin(),
        ]);
        $this->client->submit($formulaire);

        self::assertResponseRedirects('/produits', 302, 'Une création réussie doit rediriger vers la liste.');

        $ligne = $this->connection->fetchAssociative(
            'SELECT IDProduit, code_barre_produit FROM Produit WHERE Référence = ?',
            [$reference],
        );
        self::assertNotFalse($ligne, 'Le produit doit avoir été réellement inséré en base.');
        self::assertMatchesRegularExpression('/^2\d{12}$/', (string) $ligne['code_barre_produit']);

        $ligneStock = $this->connection->fetchAssociative('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$ligne['IDProduit']]);
        self::assertNotFalse($ligneStock, 'RG-REF-05 : le stock doit avoir été initialisé.');
        self::assertSame('0', (string) $ligneStock['QtéEnStock']);
    }

    /**
     * UC-M2-02 — la matrice des permissions (docs/Lot3/10_Securite.md §2)
     * réserve SUPPRIMER_PRODUIT à l'administrateur : un secrétaire authentifié
     * (autorisé à créer/modifier) doit être refusé (403) sur la suppression.
     */
    public function testUnSecretaireEstRefuseSurLaSuppression(): void
    {
        $utilisateur = $this->creerUtilisateurJetable('suppr-refus', ['ROLE_SECRETAIRE']);
        $this->client->loginUser($utilisateur);

        $produit = $this->creerProduitViaFormulaire('suppr-refus');

        $this->client->request('POST', sprintf('/produits/%s/supprimer', $produit['IDProduit']), [
            '_csrf_token' => 'peu-importe',
        ]);

        self::assertResponseStatusCodeSame(403, 'RG-MAG : SUPPRIMER_PRODUIT est refusée à un secrétaire.');
    }

    /**
     * Parcours nominal de bout en bout : un administrateur supprime, via une
     * vraie requête HTTP avec un jeton CSRF réel, un produit qui n'est
     * référencé par aucun document ni mouvement.
     */
    public function testUnAdministrateurSupprimeUnProduitDeBoutEnBout(): void
    {
        $secretaire = $this->creerUtilisateurJetable('suppr-owner', ['ROLE_SECRETAIRE']);
        $this->client->loginUser($secretaire);
        $produit = $this->creerProduitViaFormulaire('suppr-ok');

        $admin = $this->creerUtilisateurJetable('suppr-admin', ['ROLE_ADMIN']);
        $this->client->loginUser($admin);

        // Pagination réelle (Tâche 4, M2) : le produit fraîchement créé
        // n'est pas forcément sur la page 1 (tri alphabétique par
        // référence, ProduitRepository::listerVisiblesPar()) — on parcourt
        // les pages jusqu'à le trouver plutôt que de supposer une liste non
        // paginée.
        $crawler = $this->trouverPageContenantLaReference($produit['Référence']);

        $formulaire = $crawler
            ->filter(sprintf('form[action="/produits/%s/supprimer"]', $produit['IDProduit']))
            ->form();
        $this->client->submit($formulaire);

        self::assertResponseRedirects('/produits', 302, 'Une suppression réussie doit rediriger vers la liste.');

        $ligne = $this->connection->fetchAssociative('SELECT IDProduit FROM Produit WHERE IDProduit = ?', [$produit['IDProduit']]);
        self::assertFalse($ligne, 'Le produit doit avoir été réellement supprimé.');
    }

    /**
     * Tâche 8 (M2) : premier test HTTP prouvant le câblage réel de
     * `PerimetreMagasinResolver` sur `ProduitController::liste()` — jusqu'ici
     * le resolver n'avait aucun consommateur. Deux produits créés dans deux
     * magasins distincts (1 et 2, tous deux garantis existants — voir les
     * autres suites du module M2) ; un magasinier RATTACHÉ AU MAGASIN 1 ne
     * doit voir QUE le produit du magasin 1 sur `/produits`.
     */
    public function testUnMagasinierNeVoitQueLesProduitsDeSonMagasin(): void
    {
        $secretaire = $this->creerUtilisateurJetable('t8-cloison-owner', ['ROLE_SECRETAIRE']);
        $this->client->loginUser($secretaire);
        $produitMagasin1 = $this->creerProduitViaFormulaireDansMagasin('t8-cloison-m1', '1');
        $produitMagasin2 = $this->creerProduitViaFormulaireDansMagasin('t8-cloison-m2', '2');

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');

        $magasinier = $this->creerUtilisateurJetable('t8-cloison-mag', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($magasin1);
        $this->entityManager->flush();

        $this->client->loginUser($magasinier);

        // Pagination réelle (Tâche 4, M2) : le magasin 1 seul compte
        // largement plus de `ProduitController::TAILLE_PAGE` (50) produits
        // en base de test — la référence créée ci-dessus peut donc être sur
        // n'importe quelle page. On agrège le texte de toutes les pages.
        $texte = $this->parcourirToutesLesPagesDeLaListe();
        self::assertStringContainsString($produitMagasin1['Référence'], $texte, 'Le magasinier doit voir le produit de son propre magasin.');
        self::assertStringNotContainsString($produitMagasin2['Référence'], $texte, 'Le magasinier ne doit JAMAIS voir un produit d\'un autre magasin (cloisonnement).');
    }

    /**
     * Contrepartie : un administrateur voit les deux produits, quel que soit
     * leur magasin — `PerimetreMagasin::$estAdministrateur` désactive tout
     * filtrage (RG-MAG-01/02).
     */
    public function testUnAdministrateurVoitLesProduitsDeTousLesMagasins(): void
    {
        $secretaire = $this->creerUtilisateurJetable('t8-adm-owner', ['ROLE_SECRETAIRE']);
        $this->client->loginUser($secretaire);
        $produitMagasin1 = $this->creerProduitViaFormulaireDansMagasin('t8-adm-m1', '1');
        $produitMagasin2 = $this->creerProduitViaFormulaireDansMagasin('t8-adm-m2', '2');

        $admin = $this->creerUtilisateurJetable('t8-adm', ['ROLE_ADMIN']);
        $this->client->loginUser($admin);

        // Pagination réelle (Tâche 4, M2) — voir le commentaire équivalent
        // dans testUnMagasinierNeVoitQueLesProduitsDeSonMagasin().
        $texte = $this->parcourirToutesLesPagesDeLaListe();
        self::assertStringContainsString($produitMagasin1['Référence'], $texte, 'Un administrateur doit voir les produits du magasin 1.');
        self::assertStringContainsString($produitMagasin2['Référence'], $texte, 'Un administrateur doit voir les produits du magasin 2.');
    }

    /**
     * Revue finale de branche M2 (finding Critical C-1) : reproduction
     * EXACTE du scénario du reviewer — POST `/produits/nouveau` avec une
     * référence déjà existante devait planter en `EntityManagerClosed` (500,
     * `wrapInTransaction()` ferme l'EntityManager sur toute exception, y
     * compris ce refus métier ATTENDU) car le contrôleur, dans son catch,
     * réutilise l'EntityManager (`$listerMagasins->execute()`) pour
     * réafficher le formulaire. Avant le fix de
     * `CreerModifierProduitUseCase::execute()` (transaction manuelle +
     * `clear()`), ce test échouait avec un 500 ; après, il doit obtenir un
     * 200 avec le message RG-REF-01 exact.
     */
    public function testUneReferenceDupliqueeReaffiche200AvecLeMessageAuLieuDeCrasher(): void
    {
        $utilisateur = $this->creerUtilisateurJetable('c1-dup', ['ROLE_SECRETAIRE']);
        $this->client->loginUser($utilisateur);

        $produitExistant = $this->creerProduitViaFormulaire('c1-dup-existant');

        $crawler = $this->client->request('GET', '/produits/nouveau');
        self::assertResponseIsSuccessful();

        $formulaire = $crawler->selectButton('Enregistrer')->form([
            'reference' => $produitExistant['Référence'],
            'libelle' => 'Produit avec référence dupliquée',
            'description' => null,
            'id_magasin' => '1',
        ]);
        $this->client->submit($formulaire);

        self::assertResponseIsSuccessful('C-1 : le formulaire doit être réaffiché avec un 200, pas un 500 EntityManagerClosed.');
        self::assertStringContainsString(
            'Cette référence existe déjà.',
            (string) $this->client->getResponse()->getContent(),
            'RG-REF-01 : message exact de la matrice des règles (CLAUDE.md règle 8).',
        );
    }

    /**
     * Revue finale de branche M2 (finding Important I-1) : `CREER_MODIFIER_PRODUIT`
     * est réservée au secrétaire et à l'administrateur (`PermissionVoter`) —
     * c'est donc un SECRÉTAIRE rattaché au magasin 1 (pas un magasinier, qui
     * n'a de toute façon pas accès à ce formulaire, voir
     * `testUnMagasinierEstRefuseSurLeFormulaireDeCreation`) qui accède
     * directement (URL directe, sans passer par le listing filtré) au
     * formulaire de modification d'un produit du magasin 2 — hors de son
     * périmètre. Doit obtenir un 404 (pas un 403, ne révèle pas l'existence
     * du produit), symétrique au traitement déjà en place pour un ID
     * inexistant.
     */
    public function testUnSecretaireHorsPerimetreEstRefuseSurLeFormulaireDeModification(): void
    {
        $secretaireProprietaire = $this->creerUtilisateurJetable('i1-owner', ['ROLE_SECRETAIRE']);
        $this->client->loginUser($secretaireProprietaire);
        $produitMagasin2 = $this->creerProduitViaFormulaireDansMagasin('i1-m2', '2');

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');

        $secretaireCloisonne = $this->creerUtilisateurJetable('i1-sec', ['ROLE_SECRETAIRE']);
        $secretaireCloisonne->setMagasin($magasin1);
        $this->entityManager->flush();

        $this->client->loginUser($secretaireCloisonne);

        $this->client->request('GET', sprintf('/produits/%s/modifier', $produitMagasin2['IDProduit']));

        self::assertResponseStatusCodeSame(404, 'I-1 : un produit hors périmètre magasin doit être invisible (404), même par URL directe.');
    }

    /**
     * Contrepartie : le même secrétaire cloisonné, sur un produit DE SON
     * magasin, accède normalement au formulaire de modification.
     */
    public function testUnSecretaireDansSonPerimetreAccedeAuFormulaireDeModification(): void
    {
        $secretaireProprietaire = $this->creerUtilisateurJetable('i1-ok-owner', ['ROLE_SECRETAIRE']);
        $this->client->loginUser($secretaireProprietaire);
        $produitMagasin1 = $this->creerProduitViaFormulaireDansMagasin('i1-ok-m1', '1');

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');

        $secretaireCloisonne = $this->creerUtilisateurJetable('i1-ok-sec', ['ROLE_SECRETAIRE']);
        $secretaireCloisonne->setMagasin($magasin1);
        $this->entityManager->flush();

        $this->client->loginUser($secretaireCloisonne);

        $this->client->request('GET', sprintf('/produits/%s/modifier', $produitMagasin1['IDProduit']));

        self::assertResponseIsSuccessful('Un produit DANS le périmètre magasin doit rester accessible.');
    }

    /**
     * @return array{IDProduit: string, Référence: string}
     */
    private function creerProduitViaFormulaireDansMagasin(string $prefixe, string $idMagasin): array
    {
        $magasin = $this->entityManager->getRepository(Magasin::class)->find($idMagasin);
        self::assertInstanceOf(Magasin::class, $magasin, sprintf('Précondition : le magasin %s doit exister.', $idMagasin));

        $crawler = $this->client->request('GET', '/produits/nouveau');
        $reference = sprintf('T8CTRL%s', substr(uniqid(), -8));

        $formulaire = $crawler->selectButton('Enregistrer')->form([
            'reference' => $reference,
            'libelle' => sprintf('Produit %s', $prefixe),
            'description' => 'Créé par ProduitControllerTest (Tâche 8)',
            'id_magasin' => $magasin->getIdMagasin(),
        ]);
        $this->client->submit($formulaire);

        $ligne = $this->connection->fetchAssociative(
            'SELECT IDProduit, Référence FROM Produit WHERE Référence = ?',
            [$reference],
        );
        self::assertNotFalse($ligne, 'Précondition : le produit jetable doit avoir été inséré.');

        /** @var array{IDProduit: string, Référence: string} $ligne */
        return $ligne;
    }

    /**
     * @return array{IDProduit: string, Référence: string}
     */
    private function creerProduitViaFormulaire(string $prefixe): array
    {
        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');

        $crawler = $this->client->request('GET', '/produits/nouveau');
        $reference = sprintf('T3CTRL%s', substr(uniqid(), -8));

        $formulaire = $crawler->selectButton('Enregistrer')->form([
            'reference' => $reference,
            'libelle' => sprintf('Produit %s', $prefixe),
            'description' => 'Créé par ProduitControllerTest',
            'id_magasin' => $magasin1->getIdMagasin(),
        ]);
        $this->client->submit($formulaire);

        $ligne = $this->connection->fetchAssociative(
            'SELECT IDProduit, Référence FROM Produit WHERE Référence = ?',
            [$reference],
        );
        self::assertNotFalse($ligne, 'Précondition : le produit jetable doit avoir été inséré.');

        /** @var array{IDProduit: string, Référence: string} $ligne */
        return $ligne;
    }

    /**
     * Pagination réelle (Tâche 4, M2, `ProduitController::TAILLE_PAGE`) :
     * agrège le texte rendu de TOUTES les pages de `/produits` pour
     * l'utilisateur actuellement connecté — nécessaire car le catalogue de
     * test contient largement plus de `TAILLE_PAGE` produits par magasin,
     * donc un produit fraîchement créé peut se trouver sur n'importe quelle
     * page (tri alphabétique par référence).
     */
    private function parcourirToutesLesPagesDeLaListe(): string
    {
        $texte = '';
        $page = 1;

        do {
            $crawler = $this->client->request('GET', '/produits', ['page' => $page]);
            self::assertResponseIsSuccessful();
            $texte .= ' '.$crawler->text();

            $pageSuivanteExiste = $crawler->filter('a:contains("Page suivante")')->count() > 0;
            ++$page;
        } while ($pageSuivanteExiste && $page < 100);

        return $texte;
    }

    /**
     * Même contexte que `parcourirToutesLesPagesDeLaListe()` ci-dessus, mais
     * retourne le Crawler de la page où la référence apparaît (pour pouvoir
     * y soumettre un formulaire, ex. suppression), au lieu d'agréger le
     * texte.
     */
    private function trouverPageContenantLaReference(string $reference): Crawler
    {
        $page = 1;

        do {
            $crawler = $this->client->request('GET', '/produits', ['page' => $page]);
            self::assertResponseIsSuccessful();

            if (str_contains($crawler->text(), $reference)) {
                return $crawler;
            }

            $pageSuivanteExiste = $crawler->filter('a:contains("Page suivante")')->count() > 0;
            ++$page;
        } while ($pageSuivanteExiste && $page < 100);

        self::fail(sprintf('Référence %s introuvable sur aucune page de /produits.', $reference));
    }

    /**
     * @param list<string> $roles
     */
    private function creerUtilisateurJetable(string $prefixe, array $roles): User
    {
        // Email volontairement COURT (et non le format habituel
        // `test.uc-xx…@example.test` des autres suites, trop long) :
        // Produit.SaisiPar est une colonne LEGACY figée en VARCHAR(40)
        // (docs/Lot1/02_Dictionnaire_Donnees.md A.7), contrairement à
        // MouvementStock/AuditLog.Utilisateur (VARCHAR(180), tables
        // nouvelles) — CreerModifierProduitUseCase y écrit l'identifiant
        // utilisateur (l'email) tel quel. Un email de test trop long y
        // provoquerait une troncature SQL réelle (1406 "Data too long"),
        // hors du périmètre de cette tâche à corriger (voir rapport de
        // Tâche 2 : limite préexistante, partagée par tous les documents
        // legacy à SaisiPar VARCHAR(40)).
        $utilisateur = new User();
        $utilisateur->setEmail(sprintf('t2.%s.%s@t.test', $prefixe, substr(uniqid(), -8)));
        $utilisateur->setRoles($roles);
        $utilisateur->setPassword($this->passwordHasher->hashPassword($utilisateur, self::MOT_DE_PASSE));
        $utilisateur->setFirstConnexion(false);

        $this->entityManager->persist($utilisateur);
        $this->entityManager->flush();

        self::assertNotNull($utilisateur->getId(), 'Précondition : l\'utilisateur jetable doit avoir été réellement persisté.');

        return $utilisateur;
    }

    public function testLaListeAfficheLesCasesACocherEtLaColonneStock(): void
    {
        $utilisateur = $this->creerUtilisateurJetable('liste-checkbox', ['ROLE_MAGASINIER']);
        $magasin1 = $this->entityManager->getRepository(\App\Domain\Entity\Magasin::class)->find('1');
        self::assertInstanceOf(\App\Domain\Entity\Magasin::class, $magasin1);
        $utilisateur->setMagasin($magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($utilisateur);

        $crawler = $this->client->request('GET', '/produits');
        self::assertResponseIsSuccessful();

        self::assertGreaterThan(0, $crawler->filter('input[type="checkbox"][name^="ids_produits"]')->count(), 'Chaque ligne doit avoir une case à cocher nommée ids_produits[...].');
        self::assertGreaterThan(0, $crawler->filter('button:contains("Imprimer")')->count());
        self::assertSame('disabled', $crawler->filter('button:contains("Imprimer")')->attr('disabled'), 'Le bouton Imprimer doit être désactivé tant qu\'aucune sélection n\'est faite.');
        self::assertGreaterThan(0, $crawler->filter('a.skh-icon-btn[title="Détails"]')->count(), 'Chaque ligne doit avoir un lien Détails (icône) vers la fiche produit.');
    }

    /**
     * Revue finale (Important #2c, spec §5) : aucun test ne couvrait la
     * colonne "Stock disponible" de la liste contre la vérité SQL. La
     * quantité connue est amenée par le chemin applicatif réel
     * (`SaisirEntreeStockUseCase` → `GestionnaireStock`, seul composant
     * autorisé à écrire dans `Stock`, CLAUDE.md règle 4 — un `UPDATE Stock`
     * direct dans ce fichier de test est d'ailleurs activement rejeté par
     * `GestionnaireStockExclusivityTest::testAr03AucuneEcritureBruteEnDehorsDesFichiersAutorises()`,
     * qui balaie aussi `tests/`), puis comparée à la valeur lue directement
     * via SQL (lecture seule, autorisée).
     */
    public function testLaColonneStockDeLaListeCorrespondALaVeriteSql(): void
    {
        $utilisateur = $this->creerUtilisateurJetable('liste-stock', ['ROLE_ADMIN']);
        $this->client->loginUser($utilisateur);

        $produit = $this->creerProduitViaFormulaireDansMagasin('liste-stock', '1');

        $fournisseur = new \App\Domain\Entity\Fournisseur();
        $fournisseur->setNomFournisseur('Fournisseur liste-stock '.substr(uniqid(), -8));
        $this->entityManager->persist($fournisseur);
        $this->entityManager->flush();

        $quantiteConnue = '37';
        /** @var \App\Application\UseCase\SaisirEntreeStockUseCase $saisirEntreeStockUseCase */
        $saisirEntreeStockUseCase = self::getContainer()->get(\App\Application\UseCase\SaisirEntreeStockUseCase::class);
        $commande = new \App\Application\Command\SaisirEntreeStockCommande(
            idMagasin: '1',
            idFournisseur: $fournisseur->getIdFournisseur(),
            refLivraison: 'LISTE-STOCK-'.substr(uniqid(), -8),
            dateAppro: new \DateTimeImmutable('2020-01-01'),
            lignes: [new \App\Application\Command\LigneEntreeStockCommande(idProduit: (string) $produit['IDProduit'], quantite: $quantiteConnue)],
        );
        $saisirEntreeStockUseCase->execute($commande, $utilisateur->getUserIdentifier());

        $ligneSql = $this->connection->fetchAssociative('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit['IDProduit']]);
        self::assertNotFalse($ligneSql, 'Précondition : la ligne Stock doit exister.');
        self::assertSame($quantiteConnue, (string) $ligneSql['QtéEnStock'], 'Précondition : la quantité connue doit avoir été réellement écrite via le chemin applicatif.');

        $crawler = $this->trouverPageContenantLaReference($produit['Référence']);

        $ligneTableau = $crawler->filter('tbody tr')->reduce(
            fn (Crawler $tr): bool => str_contains($tr->text(), $produit['Référence']),
        );
        self::assertGreaterThan(0, $ligneTableau->count(), 'La ligne du produit doit être présente dans le tableau.');

        $cellules = $ligneTableau->filter('td');
        // Colonnes après suppression de Magasin/Code-barre (item 4) :
        // 0=case à cocher, 1=Référence, 2=Libellé, 3=Stock disponible, 4=Action.
        $stockAffiche = trim($cellules->eq(3)->text());

        self::assertSame($quantiteConnue, $stockAffiche, 'La colonne "Stock disponible" doit correspondre exactement à la vérité SQL.');
    }

    public function testLaListeEstPaginee(): void
    {
        $utilisateur = $this->creerUtilisateurJetable('liste-pagination', ['ROLE_ADMIN']);
        $this->client->loginUser($utilisateur);

        $crawler = $this->client->request('GET', '/produits');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Page 1', $crawler->text());

        $crawler2 = $this->client->request('GET', '/produits?page=2');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Page 2', $crawler2->text());
    }

    /**
     * Recherche (04/09/2026, demande du porteur de projet) : à partir de 3
     * caractères, filtre référence/libellé — un produit hors résultat ne
     * doit plus apparaître, quelle que soit la page où il se trouverait
     * normalement dans la liste complète.
     */
    public function testLaRechercheAPartirDeTroisCaracteresFiltreLesResultats(): void
    {
        $utilisateur = $this->creerUtilisateurJetable('recherche-3c', ['ROLE_ADMIN']);
        $this->client->loginUser($utilisateur);

        $produit = $this->creerProduitViaFormulaire('recherche-3c');
        $reference = $produit['Référence'];

        $crawler = $this->client->request('GET', '/produits', ['q' => $reference]);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString($reference, $crawler->text());

        // Une sous-chaîne clairement absente de ce produit ne doit rien
        // retrounver (contrôle négatif — prouve que le filtre est appliqué,
        // pas juste ignoré).
        $crawlerAutre = $this->client->request('GET', '/produits', ['q' => 'INTROUVABLEXYZ']);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString($reference, $crawlerAutre->text());
    }

    /**
     * En dessous de 3 caractères, le filtre est IGNORÉ (pas de recherche
     * exécutée) — la liste complète reste affichée, pas un résultat vide.
     */
    public function testUneRechercheDeMoinsDeTroisCaracteresEstIgnoree(): void
    {
        $utilisateur = $this->creerUtilisateurJetable('recherche-2c', ['ROLE_ADMIN']);
        $this->client->loginUser($utilisateur);

        $produit = $this->creerProduitViaFormulaire('recherche-2c');

        // Deux caractères qui ne matchent PAS la référence jetable — si le
        // filtre était appliqué, ce produit disparaîtrait de la page 1.
        $crawler = $this->client->request('GET', '/produits', ['q' => 'zz']);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString(
            'Aucun produit',
            $crawler->text(),
            'Une recherche de moins de 3 caractères ne doit pas filtrer la liste.',
        );
    }
}
