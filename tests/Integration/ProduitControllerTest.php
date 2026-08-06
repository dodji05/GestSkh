<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Domain\Entity\Magasin;
use App\Domain\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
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

        $crawler = $this->client->request('GET', '/produits');
        self::assertResponseIsSuccessful();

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

        $crawler = $this->client->request('GET', '/produits');
        self::assertResponseIsSuccessful();

        $texte = $crawler->text();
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

        $crawler = $this->client->request('GET', '/produits');
        self::assertResponseIsSuccessful();

        $texte = $crawler->text();
        self::assertStringContainsString($produitMagasin1['Référence'], $texte, 'Un administrateur doit voir les produits du magasin 1.');
        self::assertStringContainsString($produitMagasin2['Référence'], $texte, 'Un administrateur doit voir les produits du magasin 2.');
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
}
