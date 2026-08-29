<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerModifierProduitCommande;
use App\Application\Command\LigneEntreeStockCommande;
use App\Application\Command\SaisirEntreeStockCommande;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Application\UseCase\SaisirEntreeStockUseCase;
use App\Domain\Entity\Client;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Entity\User;
use App\Infrastructure\Repository\AuditLogRepository;
use App\Infrastructure\Repository\CommandeRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * UC-M4-01, étapes 1-3 (Tâche 2) — test HTTP réel de `CommandeController::nouveau()`.
 * `CreerCommandeUseCaseTest` (Intégration) appelle le use case directement
 * et ne peut donc pas prouver le cloisonnement en écriture (décision #4,
 * appliqué dans le CONTRÔLEUR, pas dans le use case) ni les permissions
 * réelles (`PermissionVoter`) — même complémentarité que
 * `EntreeStockControllerTest` vis-à-vis de `SaisirEntreeStockUseCaseTest`
 * (M3).
 *
 * Rôle habilité à créer un bon de commande (Cas 1) : révisé en v2.2
 * (docs/00_REVISION_v2.2_Permission_Creation_Commande.md) — c'est le
 * magasinier, pas la secrétaire (qui garde `REGULARISER_COMMANDE`).
 *
 * ISOLATION — même patron que `EntreeStockControllerTest` : `disableReboot()`
 * pour garder une seule connexion DBAL sur toute la séquence de requêtes, et
 * un rollback en tearDown().
 */
final class CommandeControllerTest extends WebTestCase
{
    private const MOT_DE_PASSE = 'Provisoire-2026-Xk!';

    private KernelBrowser $client;

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private UserPasswordHasherInterface $passwordHasher;

    private CreerModifierProduitUseCase $creerProduitUseCase;

    private SaisirEntreeStockUseCase $saisirEntreeStockUseCase;

    private CommandeRepository $commandeRepository;

    private AuditLogRepository $auditLogRepository;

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
        $this->saisirEntreeStockUseCase = self::getContainer()->get(SaisirEntreeStockUseCase::class);
        $this->commandeRepository = self::getContainer()->get(CommandeRepository::class);
        $this->auditLogRepository = self::getContainer()->get(AuditLogRepository::class);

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
     * Permission `Permission::CREER_COMMANDE` (magasinier + admin, révision
     * v2.2) : une secrétaire n'a plus ce droit, refus réel (403) prouvé via
     * HTTP, pas seulement via `PermissionVoter` en isolation.
     */
    public function testUneSecretaireEstRefuseeAvec403(): void
    {
        $secretaire = $this->creerUtilisateurJetable('secretaire', ['ROLE_SECRETAIRE']);
        $this->client->loginUser($secretaire);

        $this->client->request('GET', '/commandes/nouveau');

        self::assertResponseStatusCodeSame(403);
    }

    /**
     * Demande du porteur de projet (2026-08-29) : bouton "Ajouter une
     * commande" sur l'écran "Toutes les commandes" (`commande_toutes`,
     * seule des 4 vues `listeParEtat()` à avoir `etatFiltre === null`),
     * pointant vers le formulaire de saisie réel (`commande_nouveau`).
     * Gaté sur `CREER_COMMANDE` (magasinier/admin, pas secrétaire — révision
     * v2.2, voir le docblock de classe) — même patron que "Nouveau produit"
     * sur `produit_liste`.
     */
    public function testLeBoutonAjouterUneCommandeEstVisibleSurToutesLesCommandesPourUnMagasinier(): void
    {
        $magasinier = $this->creerUtilisateurJetable('magasinier-bouton-ajout', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $crawler = $this->client->request('GET', '/commandes/toutes');
        self::assertResponseIsSuccessful();

        $bouton = $crawler->filter('a:contains("Ajouter une commande")');
        self::assertGreaterThan(0, $bouton->count(), 'Le bouton "Ajouter une commande" doit être présent sur "Toutes les commandes".');
        self::assertSame('/commandes/nouveau', $bouton->attr('href'), 'Le bouton doit pointer vers le formulaire réel de saisie de commande.');
    }

    /**
     * Le bouton est absent sur les 3 autres vues filtrées par état
     * (`etatFiltre` non null) — pas nécessaire d'y dupliquer l'action de
     * création, chacune est déjà un sous-ensemble de "Toutes les commandes".
     */
    public function testLeBoutonAjouterUneCommandeEstAbsentSurUneVueFiltreeParEtat(): void
    {
        $magasinier = $this->creerUtilisateurJetable('magasinier-bouton-absent', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $crawler = $this->client->request('GET', '/commandes/en-cours');
        self::assertResponseIsSuccessful();

        self::assertSame(0, $crawler->filter('a:contains("Ajouter une commande")')->count(), 'Le bouton ne doit apparaître que sur "Toutes les commandes".');
    }

    /**
     * Cloisonnement par permission (révision v2.2) : une secrétaire voit
     * "Toutes les commandes" (`CONSULTER_DOCUMENTS_VENTE`) mais n'a pas
     * `CREER_COMMANDE` — le bouton ne doit pas apparaître pour elle, même si
     * la route `commande_nouveau` existe et est visitable par d'autres rôles.
     */
    public function testLeBoutonAjouterUneCommandeEstAbsentPourUneSecretaire(): void
    {
        $secretaire = $this->creerUtilisateurJetable('secretaire-bouton-absent', ['ROLE_SECRETAIRE']);
        $secretaire->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($secretaire);

        $crawler = $this->client->request('GET', '/commandes/toutes');
        self::assertResponseIsSuccessful();

        self::assertSame(0, $crawler->filter('a:contains("Ajouter une commande")')->count(), 'Une secrétaire n\'a pas CREER_COMMANDE : le bouton ne doit pas apparaître.');
    }

    /**
     * Cloisonnement (décision #4, défense en profondeur posée dans le
     * CONTRÔLEUR) : un magasinier rattaché au magasin 1 qui soumet, via
     * une requête forgée, un produit du magasin 2 (que `commun` soit coché
     * ou non) est refusé avec un 403 — AVANT tout appel au use case, donc
     * avant même la vérification RG-VTE-04. Rien n'est écrit.
     */
    public function testUnProduitHorsPerimetreEstRefuseMemeSansCommun(): void
    {
        $magasinier = $this->creerUtilisateurJetable('magasinier-perimetre', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $client = $this->creerClientJetable();
        $produitMagasin2 = $this->creerProduitJetable($this->magasin2);

        $crawler = $this->client->request('GET', '/commandes/nouveau');
        self::assertResponseIsSuccessful();

        $csrfToken = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', '/commandes/nouveau', [
            'id_client' => $client->getIdClient(),
            'commun' => '0',
            'date_commande' => '2026-01-20',
            'numero_bon_commande' => 'BC-CLIENT-PERIMETRE',
            'lignes' => [
                0 => ['id_produit' => $produitMagasin2->getIdProduit(), 'quantite' => '5'],
            ],
            '_csrf_token' => $csrfToken,
        ]);

        self::assertResponseStatusCodeSame(403, 'Un produit hors périmètre doit être refusé, indépendamment de RG-VTE-04.');

        $commandes = $this->connection->fetchAllAssociative(
            'SELECT IDCommande FROM Commande WHERE IDClient = ?',
            [$client->getIdClient()],
        );
        self::assertCount(0, $commandes, 'Le cloisonnement refusé : rien ne doit avoir été écrit.');
    }

    /**
     * Cas nominal bout en bout : un magasinier du magasin 1 crée un bon de
     * commande sur un produit de son propre magasin — la commande est
     * enregistrée, le magasin du document est dérivé de ce produit (décision
     * #1bis), aucun mouvement de stock n'est généré.
     */
    public function testUnMagasinierDuMagasin1PeutCreerUneCommandeSurSonMagasin(): void
    {
        $magasinier = $this->creerUtilisateurJetable('magasinier-nominal', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $client = $this->creerClientJetable();
        $produit = $this->creerProduitJetable($this->magasin1);

        $crawler = $this->client->request('GET', '/commandes/nouveau');
        self::assertResponseIsSuccessful();

        $csrfToken = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        // Architecture dynamique (recherche AJAX) : aucun produit n'est plus
        // pré-rendu dans le HTML d'un formulaire vierge — le cloisonnement se
        // vérifie désormais via l'endpoint JSON consommé par l'autocomplete
        // Stimulus, avec la même session authentifiée.
        $this->client->request('GET', '/api/vente/produits/recherche?q='.urlencode((string) $produit->getReference()));
        self::assertResponseIsSuccessful();
        $resultatsRecherche = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertContains(
            (string) $produit->getReference(),
            array_column($resultatsRecherche, 'reference'),
            'La recherche de produits doit proposer les produits du magasin du magasinier.',
        );

        $this->client->request('POST', '/commandes/nouveau', [
            'id_client' => $client->getIdClient(),
            'commun' => '0',
            'date_commande' => '2026-01-20',
            'numero_bon_commande' => 'BC-CLIENT-HTTP-NOMINAL',
            'lignes' => [
                0 => ['id_produit' => $produit->getIdProduit(), 'quantite' => '7'],
            ],
            '_csrf_token' => $csrfToken,
        ]);

        self::assertResponseRedirects();
        self::assertMatchesRegularExpression(
            '#^/commandes/\d+/confirmation$#',
            (string) $this->client->getResponse()->headers->get('Location'),
        );

        $commande = $this->connection->fetchAssociative(
            'SELECT * FROM Commande WHERE IDClient = ?',
            [$client->getIdClient()],
        );
        self::assertNotFalse($commande, 'La commande doit avoir été insérée.');
        self::assertSame('ALC', $commande['type']);
        self::assertSame($this->magasin1->getIdMagasin(), (string) $commande['IDMagasin']);
        // Correctif (revue Tâche 2, finding Important) : la date et le
        // numéro SOUMIS via le formulaire HTTP doivent être ceux persistés.
        self::assertSame('2026-01-20', substr((string) $commande['DateCommande'], 0, 10));
        self::assertSame('BC-CLIENT-HTTP-NOMINAL', $commande['NuméroBonCommande']);

        $stock = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame('0', (string) $stock, 'Une commande ne doit jamais faire bouger le stock.');
    }

    /**
     * Correctif (revue Tâche 2, finding Important) : `dateCommande`/
     * `numeroBonCommande` portent `Assert\NotBlank` — un POST sans ces deux
     * champs réaffiche le formulaire avec les messages dédiés, rien n'est
     * écrit.
     */
    public function testUneSoumissionSansDateEstRefusee(): void
    {
        $magasinier = $this->creerUtilisateurJetable('magasinier-sans-date', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $client = $this->creerClientJetable();
        $produit = $this->creerProduitJetable($this->magasin1);

        $crawler = $this->client->request('GET', '/commandes/nouveau');
        self::assertResponseIsSuccessful();

        $csrfToken = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        $crawler = $this->client->request('POST', '/commandes/nouveau', [
            'id_client' => $client->getIdClient(),
            'commun' => '0',
            'date_commande' => '',
            'numero_bon_commande' => '',
            'lignes' => [
                0 => ['id_produit' => $produit->getIdProduit(), 'quantite' => '7'],
            ],
            '_csrf_token' => $csrfToken,
        ]);

        self::assertResponseIsSuccessful('Le formulaire doit être réaffiché (200), pas de redirection.');
        self::assertStringContainsString('Veuillez indiquer la date de la commande.', $crawler->filter('.skh-errors')->text());

        $commandes = $this->connection->fetchAllAssociative(
            'SELECT IDCommande FROM Commande WHERE IDClient = ?',
            [$client->getIdClient()],
        );
        self::assertCount(0, $commandes, 'Rien ne doit avoir été écrit.');
    }

    /**
     * Fix I-1 (revue finale sous-lot ①, Important tranché) : un magasinier
     * non-admin rattaché au magasin 1 qui coche `commun` DOIT pouvoir créer
     * un document `commun` avec des lignes des DEUX magasins — le
     * cloisonnement (défense en profondeur) doit être levé dans ce cas
     * précis, cohérent avec RG-VTE-04 (use case) qui l'autorise déjà.
     * Preuve HTTP réelle : succès (redirection), pas 403, et les deux
     * lignes sont bien persistées.
     */
    public function testUnMagasinierNonAdminPeutCreerUnDocumentCommunAvecLesDeuxMagasins(): void
    {
        $magasinier = $this->creerUtilisateurJetable('magasinier-commun', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $client = $this->creerClientJetable();
        $produitMagasin1 = $this->creerProduitJetable($this->magasin1);
        $produitMagasin2 = $this->creerProduitJetable($this->magasin2);

        $crawler = $this->client->request('GET', '/commandes/nouveau');
        self::assertResponseIsSuccessful();

        $csrfToken = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', '/commandes/nouveau', [
            'id_client' => $client->getIdClient(),
            'commun' => '1',
            'date_commande' => '2026-01-20',
            'numero_bon_commande' => 'BC-CLIENT-COMMUN',
            'lignes' => [
                0 => ['id_produit' => $produitMagasin1->getIdProduit(), 'quantite' => '3'],
                1 => ['id_produit' => $produitMagasin2->getIdProduit(), 'quantite' => '4'],
            ],
            '_csrf_token' => $csrfToken,
        ]);

        self::assertResponseRedirects();
        self::assertMatchesRegularExpression(
            '#^/commandes/\d+/confirmation$#',
            (string) $this->client->getResponse()->headers->get('Location'),
            'Un document commun avec des produits des deux magasins doit réussir (pas de 403).',
        );

        $commande = $this->connection->fetchAssociative(
            'SELECT * FROM Commande WHERE IDClient = ?',
            [$client->getIdClient()],
        );
        self::assertNotFalse($commande, 'La commande commune doit avoir été insérée.');
        self::assertSame(1, (int) $commande['commun'], 'Le flag Commun doit être persisté à 1.');

        $lignes = $this->connection->fetchAllAssociative(
            'SELECT IDProduit FROM LigneCde WHERE IDCommande = ?',
            [$commande['IDCommande']],
        );
        self::assertCount(2, $lignes, 'Les deux lignes (magasin 1 et magasin 2) doivent avoir été persistées.');
    }

    /**
     * Fix I-2 (revue finale sous-lot ①, Important), ADAPTÉ (revue finale de
     * branche, décision du porteur de projet) : la case à cocher « commun »
     * a été RETIRÉE des 3 formulaires de vente — ce test ne peut donc plus
     * vérifier qu'elle reste cochée après un refus en POST (elle n'existe
     * plus dans le DOM). `commun` reste néanmoins un champ que le
     * contrôleur sait lire (toujours `false` en pratique désormais, la
     * requête ne le soumettant plus) : ce test vérifie seulement qu'un
     * refus RG-VTE-01 continue de réafficher normalement le formulaire
     * (200, pas de redirection), sans planter sur la valeur de `commun`.
     */
    public function testUnRefusEnPostReaffricheNormalementLeFormulaire(): void
    {
        $magasinier = $this->creerUtilisateurJetable('magasinier-refus-commun', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $produitMagasin1 = $this->creerProduitJetable($this->magasin1);

        $crawler = $this->client->request('GET', '/commandes/nouveau');
        self::assertResponseIsSuccessful();

        self::assertCount(
            0,
            $crawler->filter('#checkboxCommun'),
            'La case « commun » a été retirée du formulaire (décision du porteur de projet).',
        );

        $csrfToken = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        // RG-VTE-01 : pas de client sélectionné → refus, formulaire réaffiché.
        $this->client->request('POST', '/commandes/nouveau', [
            'id_client' => '',
            'date_commande' => '2026-01-20',
            'numero_bon_commande' => 'BC-CLIENT-REFUS-COMMUN',
            'lignes' => [
                0 => ['id_produit' => $produitMagasin1->getIdProduit(), 'quantite' => '3'],
            ],
            '_csrf_token' => $csrfToken,
        ]);

        self::assertResponseIsSuccessful('Le formulaire doit être réaffiché (200), pas de redirection.');
    }

    /**
     * RG-VTE-12 (Tâche 4) — un BC `ALC` sans aucun BL rattaché peut être
     * supprimé par une secrétaire (`Permission::SUPPRIMER_COMMANDE_SANS_BL`,
     * matrice v2.2) : suppression physique de la commande ET création d'un
     * `AuditLog` de suppression (`SupprimerCommandeUseCase::execute()`).
     */
    public function testSupprimerUnBcSansLivraisonReussitEtAuditeLaSuppression(): void
    {
        $magasinier = $this->creerUtilisateurJetable('magasinier-suppr-ok', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $client = $this->creerClientJetable();
        $produit = $this->creerProduitJetable($this->magasin1);

        $crawlerBc = $this->client->request('GET', '/commandes/nouveau');
        $csrfTokenCreation = $crawlerBc->filter('input[name="_csrf_token"]')->attr('value');
        $this->client->request('POST', '/commandes/nouveau', [
            'id_client' => $client->getIdClient(),
            'commun' => '0',
            'date_commande' => '2026-08-14',
            'numero_bon_commande' => 'BC-A-SUPPRIMER-OK',
            'lignes' => [0 => ['id_produit' => $produit->getIdProduit(), 'quantite' => '5']],
            '_csrf_token' => $csrfTokenCreation,
        ]);
        $idCommande = (string) $this->connection->fetchOne('SELECT IDCommande FROM Commande WHERE NuméroBonCommande = ?', ['BC-A-SUPPRIMER-OK']);

        // Re-fetch (comme `testModifierEstRefuseeHorsPerimetre`) : les
        // requêtes HTTP précédentes ont détaché `$this->magasin1` de
        // l'EntityManager (ResetListener de Symfony).
        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        self::assertInstanceOf(Magasin::class, $magasin1);

        $secretaire = $this->creerUtilisateurJetable('secretaire-suppr-ok', ['ROLE_SECRETAIRE']);
        $secretaire->setMagasin($magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($secretaire);

        $crawlerListe = $this->client->request('GET', '/commandes');
        self::assertResponseIsSuccessful();
        $csrfTokenSuppression = $crawlerListe->filter(
            sprintf('form[action="/commandes/%s/supprimer"] input[name="_csrf_token"]', $idCommande)
        )->attr('value');

        $this->client->request('POST', sprintf('/commandes/%s/supprimer', $idCommande), [
            '_csrf_token' => $csrfTokenSuppression,
        ]);

        self::assertResponseRedirects('/commandes');

        $commandeEnBase = $this->commandeRepository->find($idCommande);
        self::assertNull($commandeEnBase, 'La commande doit être physiquement supprimée.');

        $audit = $this->auditLogRepository->findOneBy([
            'entite' => 'Commande',
            'idEntite' => $idCommande,
            'action' => 'SUPPRESSION',
        ]);
        self::assertNotNull($audit, 'Un AuditLog de suppression doit avoir été créé.');
    }

    /**
     * RG-VTE-12 (Tâche 4) — un BC avec au moins un BL rattaché ne peut PAS
     * être supprimé : `SupprimerCommandeUseCase` lève
     * `CommandeADesLivraisonsException` (message exact de la matrice,
     * CLAUDE.md règle 8), la commande reste en base, rien n'est audité.
     */
    public function testSupprimerUnBcAvecUneLivraisonEstRefuseAvecLeMessageExact(): void
    {
        $magasinier = $this->creerUtilisateurJetable('magasinier-suppr-refus', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $client = $this->creerClientJetable();
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 20);

        $crawlerBc = $this->client->request('GET', '/commandes/nouveau');
        $csrfTokenCreation = $crawlerBc->filter('input[name="_csrf_token"]')->attr('value');
        $this->client->request('POST', '/commandes/nouveau', [
            'id_client' => $client->getIdClient(),
            'commun' => '0',
            'date_commande' => '2026-08-14',
            'numero_bon_commande' => 'BC-A-SUPPRIMER-REFUS',
            'lignes' => [0 => ['id_produit' => $produit->getIdProduit(), 'quantite' => '5']],
            '_csrf_token' => $csrfTokenCreation,
        ]);
        $idCommande = (string) $this->connection->fetchOne('SELECT IDCommande FROM Commande WHERE NuméroBonCommande = ?', ['BC-A-SUPPRIMER-REFUS']);

        $crawlerPreparation = $this->client->request('GET', sprintf('/commandes/%s/preparer-bl', $idCommande));
        $csrfTokenBl = $crawlerPreparation->filter('input[name="_csrf_token"]')->attr('value');
        $this->client->request('POST', sprintf('/commandes/%s/preparer-bl', $idCommande), [
            'num_bon_livraison' => 'BL-A-SUPPRIMER-REFUS',
            'date_livraison' => '2026-02-15',
            'lignes' => [0 => ['id_produit' => (string) $produit->getIdProduit(), 'quantite' => '5']],
            '_csrf_token' => $csrfTokenBl,
        ]);

        // Re-fetch (comme `testModifierEstRefuseeHorsPerimetre`) : les
        // requêtes HTTP précédentes ont détaché `$this->magasin1` de
        // l'EntityManager (ResetListener de Symfony).
        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        self::assertInstanceOf(Magasin::class, $magasin1);

        $secretaire = $this->creerUtilisateurJetable('secretaire-suppr-refus', ['ROLE_SECRETAIRE']);
        $secretaire->setMagasin($magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($secretaire);

        $crawlerListe = $this->client->request('GET', '/commandes');
        self::assertResponseIsSuccessful();
        $csrfTokenSuppression = $crawlerListe->filter(
            sprintf('form[action="/commandes/%s/supprimer"] input[name="_csrf_token"]', $idCommande)
        )->attr('value');

        $this->client->request('POST', sprintf('/commandes/%s/supprimer', $idCommande), [
            '_csrf_token' => $csrfTokenSuppression,
        ]);

        self::assertResponseRedirects('/commandes');
        $crawlerApresSuppression = $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-danger', 'Ce bon de commande a 1 livraison(s). Annulez-les d\'abord.');

        $commandeEnBase = $this->commandeRepository->find($idCommande);
        self::assertNotNull($commandeEnBase, 'La commande ne doit PAS être supprimée.');

        $audit = $this->auditLogRepository->findOneBy([
            'entite' => 'Commande',
            'idEntite' => $idCommande,
            'action' => 'SUPPRESSION',
        ]);
        self::assertNull($audit, 'Aucun AuditLog de suppression ne doit avoir été créé si le refus a eu lieu.');
    }

    private function creerClientJetable(): Client
    {
        $client = new Client();
        $client->setNom('Client HTTP UC-M4-01 '.substr(uniqid(), -8));
        $this->entityManager->persist($client);
        $this->entityManager->flush();

        return $client;
    }

    private function creerProduitJetable(Magasin $magasin): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('T4HP%s%02d', substr(uniqid(), -9), $this->compteur++),
            libelle: 'Produit HTTP UC-M4-01',
            description: null,
            idMagasin: $magasin->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.uc-m4-01')->produit;
    }

    private function approvisionnerJetable(Produit $produit, int $quantite): void
    {
        $fournisseur = new \App\Domain\Entity\Fournisseur();
        $fournisseur->setNomFournisseur('Fournisseur T7 '.substr(uniqid(), -8));
        $this->entityManager->persist($fournisseur);
        $this->entityManager->flush();

        $commande = new SaisirEntreeStockCommande(
            idMagasin: $this->magasin1->getIdMagasin(),
            idFournisseur: $fournisseur->getIdFournisseur(),
            refLivraison: 'APP-T7-'.substr(uniqid(), -8),
            dateAppro: new \DateTimeImmutable('2026-01-01'),
            lignes: [new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        $this->saisirEntreeStockUseCase->execute($commande, 'testeur.t7-confirmation');
    }

    /**
     * @param list<string> $roles
     */
    private function creerUtilisateurJetable(string $prefixe, array $roles): User
    {
        $utilisateur = new User();
        $utilisateur->setEmail(sprintf('t4.%s.%s@t.test', $prefixe, substr(uniqid(), -8)));
        $utilisateur->setRoles($roles);
        $utilisateur->setPassword($this->passwordHasher->hashPassword($utilisateur, self::MOT_DE_PASSE));
        $utilisateur->setFirstConnexion(false);

        $this->entityManager->persist($utilisateur);
        $this->entityManager->flush();

        self::assertNotNull($utilisateur->getId(), 'Précondition : l\'utilisateur jetable doit avoir été réellement persisté.');

        return $utilisateur;
    }

    public function testLecranDeConfirmationAffichesLesTroisActions(): void
    {
        $magasinier = $this->creerUtilisateurJetable('magasinier-confirmation', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $client = $this->creerClientJetable();
        $produit = $this->creerProduitJetable($this->magasin1);

        $crawlerBc = $this->client->request('GET', '/commandes/nouveau');
        $csrfToken = $crawlerBc->filter('input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', '/commandes/nouveau', [
            'id_client' => $client->getIdClient(),
            'commun' => '0',
            'date_commande' => '2026-08-14',
            'numero_bon_commande' => 'BC-CONFIRMATION-ECRAN',
            'lignes' => [0 => ['id_produit' => $produit->getIdProduit(), 'quantite' => '5']],
            '_csrf_token' => $csrfToken,
        ]);

        $idCommande = $this->connection->fetchOne('SELECT IDCommande FROM Commande WHERE NuméroBonCommande = ?', ['BC-CONFIRMATION-ECRAN']);

        $crawlerConfirmation = $this->client->request('GET', sprintf('/commandes/%s/confirmation', $idCommande));

        self::assertResponseIsSuccessful();

        // Scopé à `main` (contenu de la page) : la barre de navigation
        // latérale (`_navigation.html.twig`, incluse par `base.html.twig`
        // hors de `<main>`) porte elle aussi un lien vers `commande_nouveau`
        // — sans ce scope, le sélecteur brut trouve les DEUX liens.
        $contenu = $crawlerConfirmation->filter('main');
        $router = self::getContainer()->get('router');
        self::assertCount(1, $contenu->filter(sprintf('a[href="%s"]', $router->generate('bon_livraison_preparer', ['id' => $idCommande]))));
        self::assertCount(1, $contenu->filter(sprintf('a[href="%s"]', $router->generate('commande_nouveau'))));
        self::assertCount(1, $contenu->filter(sprintf('a[href="%s"]', $router->generate('commande_modifier', ['id' => $idCommande]))));
    }

    public function testLecranDeConfirmationRedirigeVersLaListeSiUnBlExisteDeja(): void
    {
        $magasinier = $this->creerUtilisateurJetable('magasinier-confirmation-livree', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $client = $this->creerClientJetable();
        $produit = $this->creerProduitJetable($this->magasin1);

        $this->approvisionnerJetable($produit, 20);

        $crawlerBc = $this->client->request('GET', '/commandes/nouveau');
        $csrfToken = $crawlerBc->filter('input[name="_csrf_token"]')->attr('value');
        $this->client->request('POST', '/commandes/nouveau', [
            'id_client' => $client->getIdClient(),
            'commun' => '0',
            'date_commande' => '2026-08-14',
            'numero_bon_commande' => 'BC-DEJA-LIVREE-CTRL',
            'lignes' => [0 => ['id_produit' => $produit->getIdProduit(), 'quantite' => '5']],
            '_csrf_token' => $csrfToken,
        ]);
        $idCommande = $this->connection->fetchOne('SELECT IDCommande FROM Commande WHERE NuméroBonCommande = ?', ['BC-DEJA-LIVREE-CTRL']);

        $crawlerPreparation = $this->client->request('GET', sprintf('/commandes/%s/preparer-bl', $idCommande));
        $csrfTokenBl = $crawlerPreparation->filter('input[name="_csrf_token"]')->attr('value');
        $this->client->request('POST', sprintf('/commandes/%s/preparer-bl', $idCommande), [
            'num_bon_livraison' => 'BL-DEJA-LIVREE-CTRL',
            'date_livraison' => '2026-02-15',
            'lignes' => [0 => ['id_produit' => (string) $produit->getIdProduit(), 'quantite' => '5']],
            '_csrf_token' => $csrfTokenBl,
        ]);
        $this->client->request('GET', sprintf('/commandes/%s/confirmation', $idCommande));

        self::assertResponseRedirects('/commandes/livrables');
    }

    public function testLecranDeConfirmationEstRefuseHorsPerimetre(): void
    {
        $magasinierM2 = $this->creerUtilisateurJetable('magasinier-confirmation-hp', ['ROLE_MAGASINIER']);
        $magasinierM2->setMagasin($this->magasin2);
        $this->entityManager->flush();

        $client = $this->creerClientJetable();
        $produit = $this->creerProduitJetable($this->magasin1);

        $magasinierM1 = $this->creerUtilisateurJetable('magasinier-confirmation-m1', ['ROLE_MAGASINIER']);
        $magasinierM1->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinierM1);

        $crawlerBc = $this->client->request('GET', '/commandes/nouveau');
        $csrfToken = $crawlerBc->filter('input[name="_csrf_token"]')->attr('value');
        $this->client->request('POST', '/commandes/nouveau', [
            'id_client' => $client->getIdClient(),
            'commun' => '0',
            'date_commande' => '2026-08-14',
            'numero_bon_commande' => 'BC-HORS-PERIMETRE-CONF',
            'lignes' => [0 => ['id_produit' => $produit->getIdProduit(), 'quantite' => '5']],
            '_csrf_token' => $csrfToken,
        ]);
        $idCommande = $this->connection->fetchOne('SELECT IDCommande FROM Commande WHERE NuméroBonCommande = ?', ['BC-HORS-PERIMETRE-CONF']);

        $this->client->loginUser($magasinierM2);
        $this->client->request('GET', sprintf('/commandes/%s/confirmation', $idCommande));

        self::assertResponseStatusCodeSame(404);
    }

    public function testModifierPreremplitLeFormulaireAvecLesValeursActuelles(): void
    {
        $magasinier = $this->creerUtilisateurJetable('magasinier-modifier-get', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $client = $this->creerClientJetable();
        $produit = $this->creerProduitJetable($this->magasin1);

        $crawlerBc = $this->client->request('GET', '/commandes/nouveau');
        $csrfToken = $crawlerBc->filter('input[name="_csrf_token"]')->attr('value');
        $this->client->request('POST', '/commandes/nouveau', [
            'id_client' => $client->getIdClient(),
            'commun' => '0',
            'date_commande' => '2026-08-14',
            'numero_bon_commande' => 'BC-A-MODIFIER-GET',
            'lignes' => [0 => ['id_produit' => $produit->getIdProduit(), 'quantite' => '6']],
            '_csrf_token' => $csrfToken,
        ]);
        $idCommande = $this->connection->fetchOne('SELECT IDCommande FROM Commande WHERE NuméroBonCommande = ?', ['BC-A-MODIFIER-GET']);

        $crawlerModifier = $this->client->request('GET', sprintf('/commandes/%s/modifier', $idCommande));

        self::assertResponseIsSuccessful();
        self::assertSame('BC-A-MODIFIER-GET', $crawlerModifier->filter('#inputNumeroBonCommande')->attr('value'));
        self::assertSame('2026-08-14', $crawlerModifier->filter('#inputDateCommande')->attr('value'));
    }

    public function testModifierEnregistreLesNouvellesValeursEtRedirigeVersLaConfirmation(): void
    {
        $magasinier = $this->creerUtilisateurJetable('magasinier-modifier-post', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $client = $this->creerClientJetable();
        $produitInitial = $this->creerProduitJetable($this->magasin1);
        $produitRemplacant = $this->creerProduitJetable($this->magasin1);

        $crawlerBc = $this->client->request('GET', '/commandes/nouveau');
        $csrfToken = $crawlerBc->filter('input[name="_csrf_token"]')->attr('value');
        $this->client->request('POST', '/commandes/nouveau', [
            'id_client' => $client->getIdClient(),
            'commun' => '0',
            'date_commande' => '2026-08-14',
            'numero_bon_commande' => 'BC-A-MODIFIER-POST',
            'lignes' => [0 => ['id_produit' => $produitInitial->getIdProduit(), 'quantite' => '6']],
            '_csrf_token' => $csrfToken,
        ]);
        $idCommande = $this->connection->fetchOne('SELECT IDCommande FROM Commande WHERE NuméroBonCommande = ?', ['BC-A-MODIFIER-POST']);

        $crawlerModifier = $this->client->request('GET', sprintf('/commandes/%s/modifier', $idCommande));
        $csrfTokenModifier = $crawlerModifier->filter('input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', sprintf('/commandes/%s/modifier', $idCommande), [
            'id_client' => $client->getIdClient(),
            'commun' => '0',
            'date_commande' => '2026-08-20',
            'numero_bon_commande' => 'BC-MODIFIEE-POST',
            'lignes' => [0 => ['id_produit' => $produitRemplacant->getIdProduit(), 'quantite' => '11']],
            '_csrf_token' => $csrfTokenModifier,
        ]);

        self::assertResponseRedirects(sprintf('/commandes/%s/confirmation', $idCommande));

        $commandeApres = $this->connection->fetchAssociative('SELECT * FROM Commande WHERE IDCommande = ?', [$idCommande]);
        self::assertSame('BC-MODIFIEE-POST', $commandeApres['NuméroBonCommande']);
        self::assertSame('2026-08-20', substr((string) $commandeApres['DateCommande'], 0, 10));

        $lignes = $this->connection->fetchAllAssociative('SELECT IDProduit FROM LigneCde WHERE IDCommande = ?', [$idCommande]);
        self::assertCount(1, $lignes);
        self::assertSame($produitRemplacant->getIdProduit(), (string) $lignes[0]['IDProduit']);
    }

    public function testModifierEstRefuseeSiUnBonDeLivraisonExisteDeja(): void
    {
        $magasinier = $this->creerUtilisateurJetable('magasinier-modifier-refus', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $client = $this->creerClientJetable();
        $produit = $this->creerProduitJetable($this->magasin1);
        // `GestionnaireStock` est le SEUL composant autorisé à écrire dans
        // `Stock` (CLAUDE.md règle 4, imposé aussi par
        // `GestionnaireStockExclusivityTest::testAr03...`) — `approvisionnerJetable()`
        // (helper déjà existant dans cette classe) passe par
        // `SaisirEntreeStockUseCase`, jamais par une écriture SQL brute.
        $this->approvisionnerJetable($produit, 20);

        $crawlerBc = $this->client->request('GET', '/commandes/nouveau');
        $csrfToken = $crawlerBc->filter('input[name="_csrf_token"]')->attr('value');
        $this->client->request('POST', '/commandes/nouveau', [
            'id_client' => $client->getIdClient(),
            'commun' => '0',
            'date_commande' => '2026-08-14',
            'numero_bon_commande' => 'BC-MODIF-REFUS-CTRL',
            'lignes' => [0 => ['id_produit' => $produit->getIdProduit(), 'quantite' => '5']],
            '_csrf_token' => $csrfToken,
        ]);
        $idCommande = $this->connection->fetchOne('SELECT IDCommande FROM Commande WHERE NuméroBonCommande = ?', ['BC-MODIF-REFUS-CTRL']);

        $crawlerPreparation = $this->client->request('GET', sprintf('/commandes/%s/preparer-bl', $idCommande));
        $csrfTokenBl = $crawlerPreparation->filter('input[name="_csrf_token"]')->attr('value');
        $this->client->request('POST', sprintf('/commandes/%s/preparer-bl', $idCommande), [
            'num_bon_livraison' => 'BL-MODIF-REFUS-CTRL',
            'date_livraison' => '2026-02-15',
            'lignes' => [0 => ['id_produit' => (string) $produit->getIdProduit(), 'quantite' => '5']],
            '_csrf_token' => $csrfTokenBl,
        ]);

        $crawlerModifier = $this->client->request('GET', sprintf('/commandes/%s/modifier', $idCommande));
        $csrfTokenModifier = $crawlerModifier->filter('input[name="_csrf_token"]')->attr('value');

        $crawlerModifier = $this->client->request('POST', sprintf('/commandes/%s/modifier', $idCommande), [
            'id_client' => $client->getIdClient(),
            'commun' => '0',
            'date_commande' => '2026-08-14',
            'numero_bon_commande' => 'BC-TENTATIVE-REFUS',
            'lignes' => [0 => ['id_produit' => $produit->getIdProduit(), 'quantite' => '3']],
            '_csrf_token' => $csrfTokenModifier,
        ]);

        self::assertResponseIsSuccessful('Le formulaire doit être réaffiché (200) avec un message d\'erreur, pas une redirection.');
        self::assertStringContainsString('déjà été livrée', $crawlerModifier->filter('body')->text());
    }

    public function testModifierEstRefuseeHorsPerimetre(): void
    {
        $magasinierM1 = $this->creerUtilisateurJetable('magasinier-modifier-hp-m1', ['ROLE_MAGASINIER']);
        $magasinierM1->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinierM1);

        $client = $this->creerClientJetable();
        $produit = $this->creerProduitJetable($this->magasin1);
        $crawlerBc = $this->client->request('GET', '/commandes/nouveau');
        $csrfToken = $crawlerBc->filter('input[name="_csrf_token"]')->attr('value');
        $this->client->request('POST', '/commandes/nouveau', [
            'id_client' => $client->getIdClient(),
            'commun' => '0',
            'date_commande' => '2026-08-14',
            'numero_bon_commande' => 'BC-MODIF-HP',
            'lignes' => [0 => ['id_produit' => $produit->getIdProduit(), 'quantite' => '5']],
            '_csrf_token' => $csrfToken,
        ]);
        $idCommande = $this->connection->fetchOne('SELECT IDCommande FROM Commande WHERE NuméroBonCommande = ?', ['BC-MODIF-HP']);

        // Re-fetch (plutôt que réutiliser `$this->magasin2` directement) :
        // ce point du test vient APRÈS deux requêtes HTTP sur `$this->client`
        // (`disableReboot()` garde le même kernel, mais l'EntityManager
        // partagé y est tout de même remis à zéro par le `ResetListener` de
        // Symfony à la fin de chaque requête — `$this->magasin2`, chargé
        // dans `setUp()` avant toute requête, s'y retrouve détaché).
        $magasin2 = $this->entityManager->getRepository(Magasin::class)->find('2');
        self::assertInstanceOf(Magasin::class, $magasin2);

        $magasinierM2 = $this->creerUtilisateurJetable('magasinier-modifier-hp-m2', ['ROLE_MAGASINIER']);
        $magasinierM2->setMagasin($magasin2);
        $this->entityManager->flush();
        $this->client->loginUser($magasinierM2);

        $this->client->request('GET', sprintf('/commandes/%s/modifier', $idCommande));

        self::assertResponseStatusCodeSame(404);
    }

    /**
     * I-3 (revue finale sous-lot ①) : un POST refusé (client manquant) doit
     * réafficher les LIGNES telles que SOUMISES, pas rechargées depuis la
     * base — avant le fix, l'en-tête gardait la saisie mais les lignes
     * revenaient silencieusement à l'état enregistré.
     */
    public function testModifierReaffricheLesLignesSoumisesApresUnRefus(): void
    {
        $magasinier = $this->creerUtilisateurJetable('magasinier-modifier-i3', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $client = $this->creerClientJetable();
        $produitInitial = $this->creerProduitJetable($this->magasin1);
        $produitSoumis = $this->creerProduitJetable($this->magasin1);

        $crawlerBc = $this->client->request('GET', '/commandes/nouveau');
        $csrfToken = $crawlerBc->filter('input[name="_csrf_token"]')->attr('value');
        $this->client->request('POST', '/commandes/nouveau', [
            'id_client' => $client->getIdClient(),
            'commun' => '0',
            'date_commande' => '2026-08-14',
            'numero_bon_commande' => 'BC-I3-REAFFICHAGE',
            'lignes' => [0 => ['id_produit' => $produitInitial->getIdProduit(), 'quantite' => '6']],
            '_csrf_token' => $csrfToken,
        ]);
        $idCommande = $this->connection->fetchOne('SELECT IDCommande FROM Commande WHERE NuméroBonCommande = ?', ['BC-I3-REAFFICHAGE']);

        $crawlerModifier = $this->client->request('GET', sprintf('/commandes/%s/modifier', $idCommande));
        $csrfTokenModifier = $crawlerModifier->filter('input[name="_csrf_token"]')->attr('value');

        // Client vidé (refus RG-VTE-01) + ligne changée pour un nouveau
        // produit : le POST doit être refusé (200, formulaire réaffiché),
        // et la ligne réaffichée doit porter le NOUVEAU produit soumis, pas
        // l'ancien resté en base.
        $crawlerRefus = $this->client->request('POST', sprintf('/commandes/%s/modifier', $idCommande), [
            'id_client' => '',
            'commun' => '0',
            'date_commande' => '2026-08-20',
            'numero_bon_commande' => 'BC-I3-TENTATIVE',
            'lignes' => [0 => ['id_produit' => $produitSoumis->getIdProduit(), 'quantite' => '11']],
            '_csrf_token' => $csrfTokenModifier,
        ]);

        self::assertResponseIsSuccessful('Le formulaire doit être réaffiché (200) avec un message d\'erreur, pas une redirection.');

        // Architecture dynamique : plus de `<select>`, la ligne réaffichée est
        // un `<tr data-id-produit="...">` portant un input caché
        // `lignes[0][id_produit]` (voir templates/vente/_tableau_lignes_produits.html.twig).
        self::assertCount(
            1,
            $crawlerRefus->filter(sprintf('tr[data-id-produit="%s"]', $produitSoumis->getIdProduit())),
            'La ligne du tableau doit porter le data-id-produit du produit SOUMIS, pas celui resté en base.',
        );
        self::assertSame(
            $produitSoumis->getIdProduit(),
            $crawlerRefus->filter('input[name="lignes[0][id_produit]"]')->attr('value'),
            'La ligne réaffichée doit porter le produit SOUMIS, pas celui resté en base.',
        );
        self::assertSame('11', $crawlerRefus->filter('input[name="lignes[0][quantite]"]')->attr('value'));
    }

    /**
     * RG-VTE-10 (L2/N2, revue finale de branche) : réplication du parcours
     * de confirmation de `RegularisationController::regulariser()` à la
     * CRÉATION d'un BC. Un second BC avec le même numéro pour le MÊME
     * client doit être refusé une première fois (200, formulaire réaffiché,
     * `alerteDoublon` — pas une comparaison de chaîne sur `erreurs`, voir
     * `CommandeController::nouveau()`), en conservant le tableau de lignes
     * ET le nom du client déjà saisis ; une resoumission avec
     * `confirmer_malgre_doublon=1` doit ensuite réussir (302).
     */
    public function testDoublonDeNumeroDeBcRefuseSansConfirmationPuisAccepteAvecConfirmation(): void
    {
        $magasinier = $this->creerUtilisateurJetable('magasinier-doublon-bc', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $client = $this->creerClientJetable();
        $produitPremierBc = $this->creerProduitJetable($this->magasin1);
        $produitSecondBc = $this->creerProduitJetable($this->magasin1);

        // Premier BC, numéro explicite — enregistré normalement.
        $crawlerInitial = $this->client->request('GET', '/commandes/nouveau');
        $csrfTokenInitial = $crawlerInitial->filter('input[name="_csrf_token"]')->attr('value');
        $this->client->request('POST', '/commandes/nouveau', [
            'id_client' => $client->getIdClient(),
            'commun' => '0',
            'date_commande' => '2026-08-21',
            'numero_bon_commande' => 'BC-DOUBLON-CLIENT',
            'lignes' => [0 => ['id_produit' => $produitPremierBc->getIdProduit(), 'quantite' => '3']],
            '_csrf_token' => $csrfTokenInitial,
        ]);
        self::assertResponseRedirects(null, 302, 'Le premier BC doit être enregistré sans alerte (numéro inédit pour ce client).');

        // Second BC, MÊME numéro, MÊME client, sans confirmation : refusé,
        // formulaire réaffiché en 200 — Turbo Drive ne doit pas avaler cette
        // réponse (data-turbo="false" sur le formulaire).
        $crawlerFormulaire = $this->client->request('GET', '/commandes/nouveau');
        $csrfTokenSecond = $crawlerFormulaire->filter('input[name="_csrf_token"]')->attr('value');
        $crawlerRefus = $this->client->request('POST', '/commandes/nouveau', [
            'id_client' => $client->getIdClient(),
            'commun' => '0',
            'date_commande' => '2026-08-22',
            'numero_bon_commande' => 'BC-DOUBLON-CLIENT',
            'lignes' => [0 => ['id_produit' => $produitSecondBc->getIdProduit(), 'quantite' => '7']],
            '_csrf_token' => $csrfTokenSecond,
        ]);

        self::assertResponseIsSuccessful('RG-VTE-10 : la page doit VRAIMENT se réafficher (200), pas une redirection Turbo cassée.');
        self::assertStringContainsString(
            'Ce numéro existe déjà pour ce client. Continuer ?',
            (string) $crawlerRefus->filter('.skh-errors')->text(),
            'Le message RG-VTE-10 doit être affiché dans le bloc d\'erreurs normal.',
        );
        self::assertCount(
            1,
            $crawlerRefus->filter('input[name="confirmer_malgre_doublon"]'),
            'La case de confirmation doit apparaître (`alerteDoublon`), conditionnée sur un booléen dédié.',
        );
        // Tableau de lignes ET nom du client préservés au réaffichage (N2).
        self::assertSame(
            $produitSecondBc->getIdProduit(),
            $crawlerRefus->filter('input[name="lignes[0][id_produit]"]')->attr('value'),
            'La ligne soumise doit rester affichée après le refus RG-VTE-10.',
        );
        self::assertSame(
            $client->getNom(),
            $crawlerRefus->filter('#rechercheClient')->attr('value'),
            'Le nom du client doit rester visible dans le champ de recherche après le refus RG-VTE-10.',
        );

        // Resoumission avec confirmation : doit réussir (302).
        $csrfTokenConfirmation = $crawlerRefus->filter('input[name="_csrf_token"]')->attr('value');
        $this->client->request('POST', '/commandes/nouveau', [
            'id_client' => $client->getIdClient(),
            'commun' => '0',
            'date_commande' => '2026-08-22',
            'numero_bon_commande' => 'BC-DOUBLON-CLIENT',
            'confirmer_malgre_doublon' => '1',
            'lignes' => [0 => ['id_produit' => $produitSecondBc->getIdProduit(), 'quantite' => '7']],
            '_csrf_token' => $csrfTokenConfirmation,
        ]);

        self::assertResponseRedirects(null, 302, 'Une confirmation explicite doit contourner RG-VTE-10 et enregistrer le second BC.');

        $nombreDeCommandes = $this->connection->fetchOne(
            'SELECT COUNT(*) FROM Commande WHERE NuméroBonCommande = ? AND IDClient = ?',
            ['BC-DOUBLON-CLIENT', $client->getIdClient()],
        );
        self::assertSame(2, (int) $nombreDeCommandes, 'Les deux BC (numéro identique, client identique) doivent bien exister en base.');
    }
}
