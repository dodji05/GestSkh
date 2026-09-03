<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerCommandeCommande;
use App\Application\Command\CreerModifierProduitCommande;
use App\Application\Command\LigneCommandeCommande;
use App\Application\Command\LigneEntreeStockCommande;
use App\Application\Command\SaisirEntreeStockCommande;
use App\Application\UseCase\CreerCommandeUseCase;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Application\UseCase\SaisirEntreeStockUseCase;
use App\Domain\Entity\Client;
use App\Domain\Entity\Commande;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * UC-M4-01, étape 4 (Tâche 3 du sous-lot ① du module M4) — test HTTP réel de
 * `CommandeController::listerLivrables()` et `BonLivraisonController::preparer()`.
 *
 * Complémentaire de `PreparerBonLivraisonUseCaseTest` (Intégration, use case
 * appelé directement) : celui-ci ne peut pas prouver les permissions
 * réelles (`PermissionVoter`) ni le cloisonnement par accès direct (404 hors
 * périmètre) — même complémentarité que `CommandeControllerTest` vis-à-vis
 * de `CreerCommandeUseCaseTest`.
 *
 * ISOLATION — même patron : `disableReboot()`, transaction DBAL en setUp(),
 * rollback en tearDown().
 */
final class BonLivraisonControllerTest extends WebTestCase
{
    private const MOT_DE_PASSE = 'Provisoire-2026-Xk!';

    private KernelBrowser $client;

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private UserPasswordHasherInterface $passwordHasher;

    private CreerModifierProduitUseCase $creerProduitUseCase;

    private CreerCommandeUseCase $creerCommandeUseCase;

    private SaisirEntreeStockUseCase $saisirEntreeStockUseCase;

    private Magasin $magasin1;

    private Magasin $magasin2;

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
        $this->saisirEntreeStockUseCase = self::getContainer()->get(SaisirEntreeStockUseCase::class);

        $this->connection->beginTransaction();

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        $magasin2 = $this->entityManager->getRepository(Magasin::class)->find('2');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        self::assertInstanceOf(Magasin::class, $magasin2, 'Précondition : le magasin 2 doit exister.');
        $this->magasin1 = $magasin1;
        $this->magasin2 = $magasin2;
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    /**
     * Permission `Permission::VALIDER_BL` (magasinier + secrétaire + admin) :
     * un rôle qui n'a AUCUN des trois (client anonyme rejeté avant même
     * cette vérification, donc testé via un rôle authentifié mais dépourvu
     * de la permission) — pas de rôle « sans droits » dans la matrice
     * actuelle, donc ce test prouve plutôt le succès pour un magasinier
     * (rôle titulaire) et laisse la preuve du refus au test d'accès anonyme.
     */
    public function testUnUtilisateurNonAuthentifieEstRefuseSurLeListing(): void
    {
        $this->client->request('GET', '/commandes/livrables');

        self::assertResponseRedirects();
    }

    /**
     * Un magasinier (titulaire de `VALIDER_BL`) voit le listing des
     * commandes non soldées de SON magasin.
     */
    public function testUnMagasinierVoitLesCommandesNonSoldeesDeSonMagasin(): void
    {
        $magasinier = $this->creerUtilisateurJetable('magasinier-listing', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $produit = $this->creerProduitJetable($this->magasin1);
        $commande = $this->creerCommandeJetable($produit, 9, 'BC-LISTING-'.substr(uniqid(), -8));

        $crawler = $this->client->request('GET', '/commandes/livrables');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(
            (string) $commande->getNumeroBonCommande(),
            $crawler->filter('table')->text(),
        );
    }

    /**
     * Cloisonnement (accès direct par ID) : un magasinier du magasin 1 ne
     * peut pas ouvrir la préparation d'un BL pour une commande du magasin
     * 2 — `createNotFoundException()` (404), pas un 403.
     */
    public function testUneCommandeHorsPerimetreDonne404SurLaPreparation(): void
    {
        $magasinier = $this->creerUtilisateurJetable('magasinier-hors-perimetre', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $produitMagasin2 = $this->creerProduitJetable($this->magasin2);
        $commandeMagasin2 = $this->creerCommandeJetable($produitMagasin2, 5, 'BC-HORS-PERIMETRE-'.substr(uniqid(), -8));

        $this->client->request('GET', sprintf('/commandes/%s/preparer-bl', $commandeMagasin2->getIdCommande()));

        self::assertResponseStatusCodeSame(404);
    }

    /**
     * Cas nominal : un magasinier du magasin 1 ouvre la préparation d'un BL
     * pour une commande de son propre magasin — la ligne calculée
     * (restant à livrer) apparaît, rien n'est écrit.
     */
    public function testLaPreparationAfficheLeRestantALivrerPourUneCommandeDuMemeMagasin(): void
    {
        $magasinier = $this->creerUtilisateurJetable('magasinier-preparation', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $produit = $this->creerProduitJetable($this->magasin1);
        $commande = $this->creerCommandeJetable($produit, 15, 'BC-PREPARATION-'.substr(uniqid(), -8));

        $crawler = $this->client->request('GET', sprintf('/commandes/%s/preparer-bl', $commande->getIdCommande()));

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('15', $crawler->filter('table')->text());

        $bonsLivraison = $this->connection->fetchAllAssociative(
            'SELECT IDBonLivraison FROM BonLivraison WHERE IDCommande = ?',
            [$commande->getIdCommande()],
        );
        self::assertCount(0, $bonsLivraison, 'T10 : la préparation ne doit rien écrire.');
    }

    /**
     * Fix Critical (round 1, revue de Tâche 3) : une commande `commun = true`
     * (au moins une ligne du magasin 1, au moins une ligne du magasin 2)
     * doit rester visible EN ENTIER par les deux magasiniers concernés — ni
     * au listing, ni à l'accès direct par ID (`preparer-bl`), pas seulement
     * par le magasinier du magasin déterminé par la première ligne
     * (`Commande.IDMagasin`). Avant le fix, `CommandeRepository` filtrait au
     * niveau SQL sur `IDMagasin` et cachait la commande au second magasinier
     * — bug confirmé, la Tâche 2 crée réellement ce genre de commandes.
     */
    public function testUneCommandeCommuneEstVisibleAuListingParLesDeuxMagasiniersConcernes(): void
    {
        $produitMagasin1 = $this->creerProduitJetable($this->magasin1);
        $produitMagasin2 = $this->creerProduitJetable($this->magasin2);
        $numeroBonCommande = 'BC-COMMUN-LISTING-'.substr(uniqid(), -8);
        $commande = $this->creerCommandeCommuneJetable($produitMagasin1, $produitMagasin2, $numeroBonCommande);

        $magasinierMagasin1 = $this->creerUtilisateurJetable('magasinier-commun-listing-m1', ['ROLE_MAGASINIER']);
        $magasinierMagasin1->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinierMagasin1);

        $crawler = $this->client->request('GET', '/commandes/livrables');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(
            (string) $commande->getNumeroBonCommande(),
            $crawler->filter('table')->text(),
            'Le magasinier du magasin 1 doit voir la commande commune au listing.',
        );

        $magasinierMagasin2 = $this->creerUtilisateurJetable('magasinier-commun-listing-m2', ['ROLE_MAGASINIER']);
        $magasinierMagasin2->setMagasin($this->magasin2);
        $this->entityManager->flush();
        $this->client->loginUser($magasinierMagasin2);

        $crawler = $this->client->request('GET', '/commandes/livrables');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(
            (string) $commande->getNumeroBonCommande(),
            $crawler->filter('table')->text(),
            'Le magasinier du magasin 2 doit AUSSI voir la commande commune au listing.',
        );
    }

    /**
     * Même fix, pour l'accès direct par ID (`preparer-bl`) : les deux
     * magasiniers doivent pouvoir ouvrir l'écran de préparation (200), pas
     * de 404, sur une commande `commun = true` qui les concerne.
     */
    public function testUneCommandeCommuneEstAccessibleEnPreparationParLesDeuxMagasiniersConcernes(): void
    {
        $produitMagasin1 = $this->creerProduitJetable($this->magasin1);
        $produitMagasin2 = $this->creerProduitJetable($this->magasin2);
        $numeroBonCommande = 'BC-COMMUN-PREP-'.substr(uniqid(), -8);
        $commande = $this->creerCommandeCommuneJetable($produitMagasin1, $produitMagasin2, $numeroBonCommande);

        $magasinierMagasin1 = $this->creerUtilisateurJetable('magasinier-commun-prep-m1', ['ROLE_MAGASINIER']);
        $magasinierMagasin1->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinierMagasin1);

        $this->client->request('GET', sprintf('/commandes/%s/preparer-bl', $commande->getIdCommande()));
        self::assertResponseIsSuccessful('Le magasinier du magasin 1 doit pouvoir ouvrir la préparation de la commande commune.');

        $magasinierMagasin2 = $this->creerUtilisateurJetable('magasinier-commun-prep-m2', ['ROLE_MAGASINIER']);
        $magasinierMagasin2->setMagasin($this->magasin2);
        $this->entityManager->flush();
        $this->client->loginUser($magasinierMagasin2);

        $this->client->request('GET', sprintf('/commandes/%s/preparer-bl', $commande->getIdCommande()));
        self::assertResponseIsSuccessful('Le magasinier du magasin 2 doit AUSSI pouvoir ouvrir la préparation de la commande commune.');
    }

    /**
     * Test HTTP de bout en bout de la Tâche 4 — validation (POST) sur la
     * MÊME route que la préparation (GET), décision documentée dans le
     * docblock de `BonLivraisonController`. Preuve que la permission, le
     * jeton CSRF et le câblage réel (use case + `GestionnaireStock`) sont
     * correctement branchés — complémentaire de
     * `ValiderBonLivraisonUseCaseTest` (use case appelé directement, sans
     * HTTP/CSRF/permission réels).
     */
    public function testUnMagasinierValideUnBLParPostEtLeStockDecremente(): void
    {
        $magasinier = $this->creerUtilisateurJetable('magasinier-validation', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 30);
        $commande = $this->creerCommandeJetable($produit, 20, 'BC-VALIDATION-'.substr(uniqid(), -8));

        $crawler = $this->client->request('GET', sprintf('/commandes/%s/preparer-bl', $commande->getIdCommande()));
        self::assertResponseIsSuccessful();

        $numBonLivraison = 'BL-VALIDATION-'.substr(uniqid(), -8);
        $csrfToken = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', sprintf('/commandes/%s/preparer-bl', $commande->getIdCommande()), [
            'num_bon_livraison' => $numBonLivraison,
            'date_livraison' => '2026-02-15',
            'lignes' => [
                0 => ['id_produit' => (string) $produit->getIdProduit(), 'quantite' => '20'],
            ],
            '_csrf_token' => $csrfToken,
        ]);

        self::assertTrue($this->client->getResponse()->isRedirect(), 'La validation doit rediriger.');
        $location = $this->client->getResponse()->headers->get('Location');
        self::assertNotNull($location);
        self::assertStringContainsString('/resume', $location);

        $stockApres = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame('10', (string) $stockApres, '30 en stock - 20 livrés = 10.');

        $bonsLivraison = $this->connection->fetchAllAssociative(
            'SELECT * FROM BonLivraison WHERE IDCommande = ?',
            [$commande->getIdCommande()],
        );
        self::assertCount(1, $bonsLivraison);
        self::assertSame($numBonLivraison, $bonsLivraison[0]['NumBonLivraison']);

        $commandeApres = $this->connection->fetchAssociative('SELECT RefBonLivraison FROM Commande WHERE IDCommande = ?', [$commande->getIdCommande()]);
        self::assertNotFalse($commandeApres);
        self::assertSame($numBonLivraison, $commandeApres['RefBonLivraison'], 'RefBonLivraison doit être mis à jour avec le numéro du BL validé (RG-VTE-27), vérifié en HTTP.');
    }

    /**
     * Tâche 7 (brief) : `VALIDER_BL` est accessible aux TROIS rôles de la
     * matrice — le seul test HTTP existant (`testUnMagasinierValideUnBLParPostEtLeStockDecremente`)
     * ne prouve le succès que pour un magasinier. Ce test vérifie
     * POSITIVEMENT (pas de 403) qu'une secrétaire et un administrateur
     * peuvent, chacun, ouvrir la préparation ET valider un BL par POST.
     * L'administrateur n'est volontairement PAS rattaché à un magasin
     * (`setMagasin()`) : il voit les deux magasins via `PerimetreMagasinResolver`
     * (cf. `PerimetreMagasinResolverTest`), pas par rattachement direct.
     */
    public function testUneSecretaireEtUnAdminPeuventAussiValiderUnBL(): void
    {
        foreach ([['ROLE_SECRETAIRE', 'secretaire'], ['ROLE_ADMIN', 'admin']] as [$role, $label]) {
            $utilisateur = $this->creerUtilisateurJetable('valider-bl-'.$label, [$role]);
            if ('ROLE_ADMIN' !== $role) {
                $utilisateur->setMagasin($this->magasin1);
                $this->entityManager->flush();
            }
            $this->client->loginUser($utilisateur);

            $produit = $this->creerProduitJetable($this->magasin1);
            $this->approvisionnerJetable($produit, 10);
            $commande = $this->creerCommandeJetable($produit, 6, 'BC-VALIDER-BL-'.$label.'-'.substr(uniqid(), -8));

            $crawler = $this->client->request('GET', sprintf('/commandes/%s/preparer-bl', $commande->getIdCommande()));
            self::assertResponseIsSuccessful(sprintf('VALIDER_BL doit être accessible en lecture pour %s (pas de 403).', $label));

            $numBonLivraison = 'BL-VALIDER-'.$label.'-'.substr(uniqid(), -8);
            $csrfToken = $crawler->filter('input[name="_csrf_token"]')->attr('value');

            $this->client->request('POST', sprintf('/commandes/%s/preparer-bl', $commande->getIdCommande()), [
                'num_bon_livraison' => $numBonLivraison,
                'date_livraison' => '2026-02-15',
                'lignes' => [
                    0 => ['id_produit' => (string) $produit->getIdProduit(), 'quantite' => '6'],
                ],
                '_csrf_token' => $csrfToken,
            ]);

            self::assertTrue($this->client->getResponse()->isRedirect(), sprintf('VALIDER_BL doit permettre à %s de valider un BL par POST (pas de 403).', $label));
            $location = $this->client->getResponse()->headers->get('Location');
            self::assertNotNull($location);
            self::assertStringContainsString('/resume', $location, sprintf('La validation par %s doit rediriger vers l\'écran de résumé.', $label));

            $bonLivraison = $this->connection->fetchAssociative(
                'SELECT * FROM BonLivraison WHERE IDCommande = ? AND NumBonLivraison = ?',
                [$commande->getIdCommande(), $numBonLivraison],
            );
            self::assertNotFalse($bonLivraison, sprintf('Le BL validé par %s doit avoir été inséré.', $label));
        }
    }

    /**
     * Tâche 7 (brief) : deuxième livraison partielle sur la même commande,
     * en conditions HTTP réelles (permission + CSRF + use case + stock),
     * dans la MÊME session — complémentaire de `ValiderBonLivraisonUseCaseTest`
     * qui prouve déjà ce scénario au niveau use case, mais pas en HTTP.
     * Vérifie aussi `RefBonLivraison` (RG-VTE-27) : il doit refléter le
     * DERNIER BL émis, pas le premier.
     */
    public function testUneDeuxiemeLivraisonPartielleSurLaMemeCommandeEnHTTP(): void
    {
        $magasinier = $this->creerUtilisateurJetable('magasinier-partielle-http', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 30);
        $commande = $this->creerCommandeJetable($produit, 20, 'BC-PARTIELLE-HTTP-'.substr(uniqid(), -8));

        // Première livraison partielle : 12 sur 20.
        $crawler1 = $this->client->request('GET', sprintf('/commandes/%s/preparer-bl', $commande->getIdCommande()));
        self::assertResponseIsSuccessful();
        $csrf1 = $crawler1->filter('input[name="_csrf_token"]')->attr('value');
        $numBL1 = 'BL-PARTIELLE-1-'.substr(uniqid(), -8);

        $this->client->request('POST', sprintf('/commandes/%s/preparer-bl', $commande->getIdCommande()), [
            'num_bon_livraison' => $numBL1,
            'date_livraison' => '2026-02-15',
            'lignes' => [
                0 => ['id_produit' => (string) $produit->getIdProduit(), 'quantite' => '12'],
            ],
            '_csrf_token' => $csrf1,
        ]);
        self::assertTrue($this->client->getResponse()->isRedirect(), 'La première livraison partielle doit rediriger.');
        $location1 = $this->client->getResponse()->headers->get('Location');
        self::assertNotNull($location1);
        self::assertStringContainsString('/resume', $location1);

        // Deuxième livraison, dans la MÊME session HTTP, sur le reste à livrer (8).
        $crawler2 = $this->client->request('GET', sprintf('/commandes/%s/preparer-bl', $commande->getIdCommande()));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('8', $crawler2->filter('table')->text(), 'Le restant à livrer doit être 8 après la première livraison partielle.');
        $csrf2 = $crawler2->filter('input[name="_csrf_token"]')->attr('value');
        $numBL2 = 'BL-PARTIELLE-2-'.substr(uniqid(), -8);

        $this->client->request('POST', sprintf('/commandes/%s/preparer-bl', $commande->getIdCommande()), [
            'num_bon_livraison' => $numBL2,
            'date_livraison' => '2026-02-15',
            'lignes' => [
                0 => ['id_produit' => (string) $produit->getIdProduit(), 'quantite' => '8'],
            ],
            '_csrf_token' => $csrf2,
        ]);
        self::assertTrue($this->client->getResponse()->isRedirect(), 'La deuxième livraison partielle doit rediriger.');
        $location2 = $this->client->getResponse()->headers->get('Location');
        self::assertNotNull($location2);
        self::assertStringContainsString('/resume', $location2);

        $stockApres = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame('10', (string) $stockApres, '30 en stock - 12 - 8 livrés = 10.');

        $bonsLivraison = $this->connection->fetchAllAssociative(
            'SELECT NumBonLivraison FROM BonLivraison WHERE IDCommande = ? ORDER BY NumBonLivraison',
            [$commande->getIdCommande()],
        );
        self::assertCount(2, $bonsLivraison, 'Deux BL distincts doivent avoir été créés pour la même commande.');

        $commandeApres = $this->connection->fetchAssociative('SELECT * FROM Commande WHERE IDCommande = ?', [$commande->getIdCommande()]);
        self::assertNotFalse($commandeApres);
        self::assertSame($numBL2, $commandeApres['RefBonLivraison'], 'RefBonLivraison doit refléter le DERNIER BL émis (RG-VTE-27), pas le premier.');
    }

    /**
     * Tâche 7 (brief) : parcours nominal COMPLET de bout en bout, en une
     * seule séquence de requêtes HTTP — création du BC (magasinier,
     * `CREER_COMMANDE`, révision v2.2) → préparation du BL (secrétaire,
     * `VALIDER_BL`) → validation par POST → stock décrémenté (lecture SQL
     * directe) → `RefBonLivraison` mis à jour. Deux rôles différents à
     * chaque étape, volontairement : prouve que le workflow ne dépend pas
     * du même utilisateur de bout en bout. Chaque étape est déjà couverte
     * isolément (ici ou dans `CommandeControllerTest`), mais aucun test
     * existant n'enchaîne les trois dans la même séquence HTTP.
     */
    public function testParcoursNominalCompletDeLaCreationDuBCALaValidationDuBL(): void
    {
        $magasinierBc = $this->creerUtilisateurJetable('magasinier-e2e-bc', ['ROLE_MAGASINIER']);
        $magasinierBc->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinierBc);

        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 25);

        $client = new Client();
        $client->setNom('Client E2E HTTP '.substr(uniqid(), -8));
        $this->entityManager->persist($client);
        $this->entityManager->flush();

        $crawlerBc = $this->client->request('GET', '/commandes/nouveau');
        self::assertResponseIsSuccessful();
        $csrfTokenBc = $crawlerBc->filter('input[name="_csrf_token"]')->attr('value');
        $numeroBonCommande = 'BC-E2E-HTTP-'.substr(uniqid(), -8);

        $this->client->request('POST', '/commandes/nouveau', [
            'id_client' => $client->getIdClient(),
            'commun' => '0',
            'date_commande' => '2026-02-10',
            'numero_bon_commande' => $numeroBonCommande,
            'lignes' => [
                0 => ['id_produit' => $produit->getIdProduit(), 'quantite' => '18'],
            ],
            '_csrf_token' => $csrfTokenBc,
        ]);
        self::assertResponseRedirects();
        self::assertMatchesRegularExpression(
            '#^/commandes/\d+/confirmation$#',
            (string) $this->client->getResponse()->headers->get('Location'),
        );

        $commandeRow = $this->connection->fetchAssociative(
            'SELECT IDCommande FROM Commande WHERE NuméroBonCommande = ?',
            [$numeroBonCommande],
        );
        self::assertNotFalse($commandeRow, 'Le BC doit avoir été créé via HTTP.');
        $idCommande = (string) $commandeRow['IDCommande'];

        // Étape suivante : une secrétaire du même magasin prépare puis valide
        // le BL (VALIDER_BL reste magasinier + secrétaire + admin, inchangé
        // par la révision v2.2). `$this->magasin1` a été chargé en setUp()
        // avant toute requête HTTP ; après deux requêtes déjà effectuées
        // ci-dessus, la référence en mémoire peut être détachée de l'identity
        // map — on la recharge donc explicitement avant de l'associer.
        $secretaireBl = $this->creerUtilisateurJetable('secretaire-e2e-bl', ['ROLE_SECRETAIRE']);
        $magasin1Recharge = $this->entityManager->getRepository(Magasin::class)->find($this->magasin1->getIdMagasin());
        self::assertInstanceOf(Magasin::class, $magasin1Recharge);
        $secretaireBl->setMagasin($magasin1Recharge);
        $this->entityManager->flush();
        $this->client->loginUser($secretaireBl);

        $crawlerPreparation = $this->client->request('GET', sprintf('/commandes/%s/preparer-bl', $idCommande));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('18', $crawlerPreparation->filter('table')->text());

        $numBonLivraison = 'BL-E2E-HTTP-'.substr(uniqid(), -8);
        $numFactureSoumis = 'FACT-E2E-'.substr(uniqid(), -8);
        $numProformaSoumis = 'PRO-E2E-'.substr(uniqid(), -8);
        $csrfTokenBl = $crawlerPreparation->filter('input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', sprintf('/commandes/%s/preparer-bl', $idCommande), [
            'num_bon_livraison' => $numBonLivraison,
            'date_livraison' => '2026-02-15',
            'num_facture' => $numFactureSoumis,
            'num_proforma' => $numProformaSoumis,
            'lignes' => [
                0 => ['id_produit' => (string) $produit->getIdProduit(), 'quantite' => '18'],
            ],
            '_csrf_token' => $csrfTokenBl,
        ]);
        self::assertTrue($this->client->getResponse()->isRedirect(), 'La validation doit rediriger.');
        $location = $this->client->getResponse()->headers->get('Location');
        self::assertNotNull($location);
        self::assertStringContainsString('/resume', $location);

        $stockApres = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame('7', (string) $stockApres, '25 en stock - 18 livrés = 7.');

        $commandeApres = $this->connection->fetchAssociative('SELECT * FROM Commande WHERE IDCommande = ?', [$idCommande]);
        self::assertNotFalse($commandeApres);
        self::assertSame($numBonLivraison, $commandeApres['RefBonLivraison'], 'RefBonLivraison doit être mis à jour avec le numéro du BL validé.');

        $bonLivraisonEnBase = $this->connection->fetchAssociative('SELECT * FROM BonLivraison WHERE NumBonLivraison = ?', [$numBonLivraison]);
        self::assertNotFalse($bonLivraisonEnBase);
        self::assertSame($numFactureSoumis, $bonLivraisonEnBase['NumFacture']);
        self::assertSame($numProformaSoumis, $bonLivraisonEnBase['NumFactureProfomat']);
        self::assertSame('2026-02-15', (string) $bonLivraisonEnBase['DateLivraison'], 'La date de livraison SAISIE doit être persistée, pas la date système.');
    }

    /**
     * Finding Important (revue de Tâche 4) : le chemin « refus métier en
     * POST → réaffichage du formulaire dans la MÊME requête » — la raison
     * même du choix de route GET+POST fusionnée — n'était exercé par AUCUN
     * test HTTP. `ValiderBonLivraisonUseCase` fait `entityManager->clear()`
     * sur l'exception métier attendue (RG-VTE-22 ici), détachant la
     * `Commande` chargée en tout début de méthode ; le contrôleur
     * la RECHARGE avant de ré-appeler `PreparerBonLivraisonUseCase::execute()`
     * pour réafficher l'écran (voir le correctif dans `preparer()`).
     *
     * Ce test prouve la réponse RÉELLE : 200 avec le formulaire et le
     * message RG-VTE-22 exact, PAS un 500 ni une exception non attrapée —
     * en soumettant un `NumBonLivraison` déjà utilisé par un AUTRE
     * BonLivraison.
     */
    public function testUnRefusMetierEnPostReaffichePeuLeFormulaireSansErreur500(): void
    {
        $magasinier = $this->creerUtilisateurJetable('magasinier-refus-metier', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        // Un premier BL, déjà validé, avec un numéro qui sera réutilisé.
        $produitDejaLivre = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produitDejaLivre, 10);
        $commandeDejaLivree = $this->creerCommandeJetable($produitDejaLivre, 10, 'BC-REFUS-EXISTANT-'.substr(uniqid(), -8));

        $numBonLivraisonDejaPris = 'BL-REFUS-DUP-'.substr(uniqid(), -8);
        $crawlerPremier = $this->client->request('GET', sprintf('/commandes/%s/preparer-bl', $commandeDejaLivree->getIdCommande()));
        self::assertResponseIsSuccessful();
        $csrfTokenPremier = $crawlerPremier->filter('input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', sprintf('/commandes/%s/preparer-bl', $commandeDejaLivree->getIdCommande()), [
            'num_bon_livraison' => $numBonLivraisonDejaPris,
            'date_livraison' => '2026-02-15',
            'lignes' => [
                0 => ['id_produit' => (string) $produitDejaLivre->getIdProduit(), 'quantite' => '10'],
            ],
            '_csrf_token' => $csrfTokenPremier,
        ]);
        self::assertTrue($this->client->getResponse()->isRedirect(), 'La validation du premier BL doit rediriger.');
        $locationPremier = $this->client->getResponse()->headers->get('Location');
        self::assertNotNull($locationPremier);
        self::assertStringContainsString('/resume', $locationPremier);

        // Seconde commande, distincte, sur laquelle on tente de réutiliser
        // le MÊME numéro de BL (RG-VTE-22).
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 30);
        $commande = $this->creerCommandeJetable($produit, 20, 'BC-REFUS-METIER-'.substr(uniqid(), -8));

        $crawler = $this->client->request('GET', sprintf('/commandes/%s/preparer-bl', $commande->getIdCommande()));
        self::assertResponseIsSuccessful();
        $csrfToken = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        $crawlerPost = $this->client->request('POST', sprintf('/commandes/%s/preparer-bl', $commande->getIdCommande()), [
            'num_bon_livraison' => $numBonLivraisonDejaPris,
            'date_livraison' => '2026-02-15',
            'lignes' => [
                0 => ['id_produit' => (string) $produit->getIdProduit(), 'quantite' => '5'],
            ],
            '_csrf_token' => $csrfToken,
        ]);

        // Le cœur du finding : pas de 500, le formulaire est réaffiché avec
        // le message exact RG-VTE-22 — la preuve que la Commande rechargée
        // après le clear() de ValiderBonLivraisonUseCase fonctionne
        // correctement avec PreparerBonLivraisonUseCase.
        self::assertResponseIsSuccessful('Un refus métier en POST doit réafficher le formulaire (200), jamais un 500.');
        self::assertStringContainsString(
            'Ce numéro de bon de livraison existe déjà.',
            $crawlerPost->filter('body')->text(),
            'Le message RG-VTE-22 exact doit apparaître sur le formulaire réaffiché.',
        );

        // Rien n'a été écrit pour la seconde commande : aucun second
        // BonLivraison, le stock du second produit n'a pas bougé.
        $bonsLivraisonSeconde = $this->connection->fetchAllAssociative(
            'SELECT * FROM BonLivraison WHERE IDCommande = ?',
            [$commande->getIdCommande()],
        );
        self::assertCount(0, $bonsLivraisonSeconde, 'RG-VTE-22 : aucun BonLivraison ne doit avoir été créé pour la seconde commande.');

        $stockSecondProduit = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame('30', (string) $stockSecondProduit, 'Le stock du second produit ne doit pas avoir bougé.');
    }

    private function approvisionnerJetable(Produit $produit, int $quantite): void
    {
        $fournisseur = new \App\Domain\Entity\Fournisseur();
        $fournisseur->setNomFournisseur('Fournisseur HTTP T4 '.substr(uniqid(), -8));
        $this->entityManager->persist($fournisseur);
        $this->entityManager->flush();

        $commande = new SaisirEntreeStockCommande(
            idMagasin: $this->magasin1->getIdMagasin(),
            idFournisseur: $fournisseur->getIdFournisseur(),
            refLivraison: 'APP-HTTP-T4-'.substr(uniqid(), -8),
            dateAppro: new \DateTimeImmutable('2026-01-01'),
            lignes: [new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        $this->saisirEntreeStockUseCase->execute($commande, 'testeur.uc-m4-01-t4-http');
    }

    private function creerProduitJetable(Magasin $magasin): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('T4BLC%s%02d', substr(uniqid(), -8), $this->compteur++),
            libelle: 'Produit HTTP T10 (Tâche 3)',
            description: null,
            idMagasin: $magasin->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.uc-m4-01-t3')->produit;
    }

    private function creerCommandeJetable(Produit $produit, int $quantite, string $numeroBonCommande): Commande
    {
        $client = new Client();
        $client->setNom('Client HTTP T10 '.substr(uniqid(), -8));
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

        return $this->creerCommandeUseCase->execute($commande, 'testeur.uc-m4-01-t3')->commande;
    }

    /**
     * Commande `commun = true` (patron `CreerCommandeUseCaseTest::testUneLigneDUnAutreMagasinEstAcceptéeAvecCommun()`) :
     * une ligne du magasin 1, une ligne du magasin 2.
     */
    private function creerCommandeCommuneJetable(Produit $produitMagasin1, Produit $produitMagasin2, string $numeroBonCommande): Commande
    {
        $client = new Client();
        $client->setNom('Client HTTP T10 Commun '.substr(uniqid(), -8));
        $this->entityManager->persist($client);
        $this->entityManager->flush();

        $commande = new CreerCommandeCommande(
            idClient: $client->getIdClient(),
            idMagasin: null,
            commun: true,
            dateCommande: new \DateTimeImmutable('2026-02-01'),
            numeroBonCommande: $numeroBonCommande,
            lignes: [
                new LigneCommandeCommande(idProduit: (string) $produitMagasin1->getIdProduit(), quantite: '3'),
                new LigneCommandeCommande(idProduit: (string) $produitMagasin2->getIdProduit(), quantite: '4'),
            ],
        );

        return $this->creerCommandeUseCase->execute($commande, 'testeur.uc-m4-01-t3')->commande;
    }

    /**
     * @param list<string> $roles
     */
    private function creerUtilisateurJetable(string $prefixe, array $roles): User
    {
        $utilisateur = new User();
        $utilisateur->setEmail(sprintf('t4bl.%s.%s@t.test', $prefixe, substr(uniqid(), -8)));
        $utilisateur->setRoles($roles);
        $utilisateur->setPassword($this->passwordHasher->hashPassword($utilisateur, self::MOT_DE_PASSE));
        $utilisateur->setFirstConnexion(false);

        $this->entityManager->persist($utilisateur);
        $this->entityManager->flush();

        self::assertNotNull($utilisateur->getId(), 'Précondition : l\'utilisateur jetable doit avoir été réellement persisté.');

        return $utilisateur;
    }
}
