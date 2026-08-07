<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerModifierProduitCommande;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Domain\Entity\Fournisseur;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * UC-M3-01 — test HTTP réel du contrôleur (Tâche 2, round de fix du finding
 * Critical de revue) : `SaisirEntreeStockUseCaseTest` (Intégration) appelle
 * `SaisirEntreeStockUseCase::execute()` directement et ne pouvait donc PAS
 * détecter un bug de lecture de requête HTTP dans le contrôleur —
 * exactement le défaut trouvé en revue (`EntreeStockController` lisait
 * `id_magasin` via `$request->request` même sur le GET de rechargement du
 * magasin, où Symfony ne peuple que `$request->query`).
 *
 * ISOLATION — même patron que `ProduitControllerTest` : `disableReboot()`
 * pour garder une seule connexion DBAL sur toute la séquence de requêtes, et
 * un rollback en tearDown() (AuditLog/MouvementStock immuables, CLAUDE.md
 * règle 6).
 */
final class EntreeStockControllerTest extends WebTestCase
{
    private const MOT_DE_PASSE = 'Provisoire-2026-Xk!';

    private KernelBrowser $client;

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private UserPasswordHasherInterface $passwordHasher;

    private CreerModifierProduitUseCase $creerProduitUseCase;

    private int $compteur = 0;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->passwordHasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        $this->creerProduitUseCase = self::getContainer()->get(CreerModifierProduitUseCase::class);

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
     * Reproduit EXACTEMENT le scénario du reviewer : GET
     * `/entrees-stock/nouveau?id_magasin={X}` (le rechargement déclenché par
     * l'auto-submit `onchange` du sélecteur de magasin, `method="get"`) doit
     * afficher UNIQUEMENT les produits du magasin choisi. Avant le fix, le
     * contrôleur lisait `$request->request->get('id_magasin')` — toujours
     * `null` sur un GET — et la liste de produits restait donc TOUJOURS
     * vide, quel que soit le magasin choisi dans l'URL.
     */
    public function testLeRechargementGetDuMagasinFiltreLaListeDeProduits(): void
    {
        $magasinier = $this->creerUtilisateurJetable('get-filtre', ['ROLE_MAGASINIER']);
        $this->client->loginUser($magasinier);

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        $magasin2 = $this->entityManager->getRepository(Magasin::class)->find('2');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        self::assertInstanceOf(Magasin::class, $magasin2, 'Précondition : le magasin 2 doit exister.');

        $produitMagasin1 = $this->creerProduitJetable($magasin1);
        $produitMagasin2 = $this->creerProduitJetable($magasin2);

        $crawler = $this->client->request('GET', '/entrees-stock/nouveau', ['id_magasin' => $magasin1->getIdMagasin()]);
        self::assertResponseIsSuccessful();

        self::assertStringContainsString(
            (string) $produitMagasin1->getReference(),
            $crawler->filter('form')->last()->text(),
            'Le produit du magasin sélectionné (via la query string du GET) doit apparaître dans le sélecteur.',
        );
        self::assertStringNotContainsString(
            (string) $produitMagasin2->getReference(),
            $crawler->filter('form')->last()->text(),
            'RG-APP-05 : un produit d\'un AUTRE magasin ne doit jamais apparaître dans le sélecteur.',
        );

        // Le champ caché du formulaire de SOUMISSION (POST) doit porter la
        // même valeur que celle choisie sur le GET — c'est précisément ce
        // champ qui, avant le fix, restait vide et faisait échouer toute
        // soumission sur RG-APP-02.
        $champCache = $crawler->filter('form')->last()->filter('input[name="id_magasin"]');
        self::assertSame($magasin1->getIdMagasin(), $champCache->attr('value'));
    }

    /**
     * Parcours nominal de bout en bout, via de VRAIES requêtes HTTP : un
     * magasinier authentifié recharge la liste de produits de son magasin
     * (GET avec query string), puis soumet le formulaire (POST, jeton CSRF
     * réel crawlé) — l'entrée, sa ligne et le mouvement de stock doivent
     * être réellement enregistrés. Ce test aurait échoué sur RG-APP-02 avant
     * le fix : le champ caché `id_magasin` du formulaire de soumission
     * partait vide.
     */
    public function testUnMagasinierSaisitUneEntreeDeStockDeBoutEnBout(): void
    {
        $magasinier = $this->creerUtilisateurJetable('bout-en-bout', ['ROLE_MAGASINIER']);
        $this->client->loginUser($magasinier);

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');

        $produit = $this->creerProduitJetable($magasin1);

        $fournisseur = new Fournisseur();
        $fournisseur->setNomFournisseur('Fournisseur HTTP UC-M3-01');
        $this->entityManager->persist($fournisseur);
        $this->entityManager->flush();

        $crawler = $this->client->request('GET', '/entrees-stock/nouveau', ['id_magasin' => $magasin1->getIdMagasin()]);
        self::assertResponseIsSuccessful();

        $refLivraison = 'T2HTTP'.substr(uniqid(), -10);

        $formulaire = $crawler->filter('form')->last()->form([
            'id_fournisseur' => $fournisseur->getIdFournisseur(),
            'ref_livraison' => $refLivraison,
            'date_appro' => '2026-01-20',
            'lignes[0][id_produit]' => $produit->getIdProduit(),
            'lignes[0][quantite]' => '12',
        ]);
        $this->client->submit($formulaire);

        self::assertResponseRedirects('/entrees-stock/nouveau', 302, 'Une saisie réussie doit rediriger sur le même formulaire.');

        $entree = $this->connection->fetchAssociative(
            'SELECT `IDEntréeStock`, IDMagasin FROM `EntréeStock` WHERE RefLivraison = ?',
            [$refLivraison],
        );
        self::assertNotFalse($entree, 'L\'entrée doit avoir été réellement insérée — preuve que id_magasin a bien été capté par le contrôleur.');
        self::assertSame($magasin1->getIdMagasin(), (string) $entree['IDMagasin']);

        $stock = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame('12', (string) $stock, 'GestionnaireStock doit avoir réellement fait bouger le stock.');
    }

    private function creerProduitJetable(Magasin $magasin): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('T2CTL%s%02d', substr(uniqid(), -10), $this->compteur++),
            libelle: 'Produit jetable EntreeStockControllerTest',
            description: null,
            idMagasin: $magasin->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.uc-m3-01-http')->produit;
    }

    /**
     * @param list<string> $roles
     */
    private function creerUtilisateurJetable(string $prefixe, array $roles): User
    {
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
