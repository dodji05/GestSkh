<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerModifierProduitCommande;
use App\Application\Command\LigneEntreeStockCommande;
use App\Application\Command\SaisirEntreeStockCommande;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Application\UseCase\SaisirEntreeStockUseCase;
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
 * Tâche 5 (M8) — test HTTP réel d'`ExportController` (Tâche 3) : export CSV
 * (état de stock, mouvements de stock).
 *
 * Ce contrôleur ne réimplémente aucune règle métier (CLAUDE.md règle 3) — la
 * couverture porte donc uniquement sur HTTP/permissions (`EXPORTER_DONNEES`,
 * `ROLE_ADMIN` seul)/cloisonnement/format de sortie CSV/audit.
 *
 * Patron exact : `InventaireControllerTest`/`ImpressionControllerTest` —
 * `WebTestCase`, `disableReboot()`, transaction englobante
 * `beginTransaction()`/`rollBack()` en `setUp()`/`tearDown()`, helper
 * `creerUtilisateurJetable()`, vérification SQL directe. Fixtures construites
 * via les use cases applicatifs déjà existants (`SaisirEntreeStockUseCase`),
 * jamais de construction directe d'entité.
 *
 * Décodage CSV : `str_getcsv()` ligne par ligne sur le corps de la réponse.
 * `ExportController` renvoie une `StreamedResponse` — `getContent()` renvoie
 * TOUJOURS `false` sur ce type de réponse (vérifié réellement en exécutant le
 * test, pas supposé) : le corps réel n'est obtenu qu'en appelant
 * `sendContent()` et en capturant la sortie via un tampon (cf.
 * `capturerCorpsStreame()` ci-dessous) — jamais un simple
 * `assertStringContainsString` fragile sur le corps brut. Le premier octet du
 * flux est le BOM UTF-8 (`\xEF\xBB\xBF`, `ecrireEnTeteBom()` du contrôleur) :
 * `ltrim()` de ce préfixe avant le découpage en lignes (cf. `decoderCsv()`
 * ci-dessous).
 */
final class ExportControllerTest extends WebTestCase
{
    private const MOT_DE_PASSE = 'Provisoire-2026-Xk!';

    private const BOM_UTF8 = "\xEF\xBB\xBF";

    private KernelBrowser $client;

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private UserPasswordHasherInterface $passwordHasher;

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
        $this->creerProduitUseCase = self::getContainer()->get(CreerModifierProduitUseCase::class);
        $this->saisirEntreeStockUseCase = self::getContainer()->get(SaisirEntreeStockUseCase::class);

        $this->connection->beginTransaction();

        $fournisseur = new Fournisseur();
        $fournisseur->setNomFournisseur('Fournisseur jetable T5-Export '.substr(uniqid(), -10));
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
    // Permission EXPORTER_DONNEES (ROLE_ADMIN seul)
    // ------------------------------------------------------------------

    public function testUnMagasinierEtUneSecretaireSontRefusesSurLesDeuxExports(): void
    {
        foreach ([['ROLE_MAGASINIER', 'magasinier'], ['ROLE_SECRETAIRE', 'secretaire']] as [$role, $label]) {
            $utilisateur = $this->creerUtilisateurJetable('t5-403-'.$label, [$role]);
            $this->client->loginUser($utilisateur);

            $this->client->request('GET', '/editions/export/stock');
            self::assertResponseStatusCodeSame(403, sprintf('exporterStock() doit refuser un %s (EXPORTER_DONNEES est réservée à ROLE_ADMIN).', $label));

            $this->client->request('GET', '/editions/export/mouvements');
            self::assertResponseStatusCodeSame(403, sprintf('exporterMouvements() doit refuser un %s.', $label));
        }
    }

    // ------------------------------------------------------------------
    // Export nominal (admin) : format CSV + contenu + audit EXPORT
    // ------------------------------------------------------------------

    public function testExporterStockRenvoieUnCsvAvecLesLignesAttenduesEtJournaliseUnExport(): void
    {
        $magasin = $this->creerMagasinJetable();
        $produit = $this->creerProduitJetable($magasin);
        $this->approvisionnerJetable($magasin, $produit, 42);

        $admin = $this->creerUtilisateurJetable('t5-export-stock', ['ROLE_ADMIN']);
        $this->client->loginUser($admin);

        $this->client->request('GET', '/editions/export/stock');

        self::assertResponseIsSuccessful();
        self::assertStringStartsWith('text/csv', (string) $this->client->getResponse()->headers->get('Content-Type'));
        self::assertStringContainsString('attachment', (string) $this->client->getResponse()->headers->get('Content-Disposition'));

        $lignes = $this->decoderCsv($this->capturerCorpsStreame());
        self::assertSame(['Référence', 'Libellé', 'Magasin', 'Quantité en stock'], $lignes[0]);

        $ligneProduit = null;
        foreach (\array_slice($lignes, 1) as $ligne) {
            if ($ligne[0] === $produit->getReference()) {
                $ligneProduit = $ligne;
                break;
            }
        }
        self::assertNotNull($ligneProduit, 'La ligne du produit jetable doit être présente dans l\'export.');
        self::assertSame($produit->getLibelle(), $ligneProduit[1]);
        self::assertSame($magasin->getNomMagasin(), $ligneProduit[2]);
        self::assertSame('42', $ligneProduit[3]);

        $audits = $this->connection->fetchAllAssociative("SELECT * FROM AuditLog WHERE Action = 'EXPORT' AND Entite = 'Stock' AND Utilisateur = ?", [$admin->getUserIdentifier()]);
        self::assertCount(1, $audits);
        $nouvellesValeurs = json_decode((string) $audits[0]['NouvellesValeurs'], true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('etat_stock', $nouvellesValeurs['export']);
        self::assertIsInt($nouvellesValeurs['nombre_lignes']);
        self::assertGreaterThanOrEqual(1, $nouvellesValeurs['nombre_lignes']);
    }

    public function testExporterMouvementsRenvoieUnCsvAvecLesLignesAttenduesEtJournaliseUnExport(): void
    {
        $magasin = $this->creerMagasinJetable();
        $produit = $this->creerProduitJetable($magasin);
        $this->approvisionnerJetable($magasin, $produit, 15);

        $admin = $this->creerUtilisateurJetable('t5-export-mvt', ['ROLE_ADMIN']);
        $this->client->loginUser($admin);

        // Filtré sur le magasin jetable : la base de test contient déjà un
        // volume important de `MouvementStock` réels (cohabitation WinDev,
        // CLAUDE.md règle 7) — un export SANS filtre balaierait toute la
        // table, ce qui est à la fois lent et hors du périmètre de ce test
        // (couverture HTTP/format/audit, pas un test de charge). Le filtre
        // combinable lui-même est couvert séparément ci-dessous
        // (`testUnFiltreMagasinSurExporterMouvementsExclutBienLesMouvementsDunAutreMagasin`).
        $this->client->request('GET', '/editions/export/mouvements', ['id_magasin' => $magasin->getIdMagasin()]);

        self::assertResponseIsSuccessful();
        self::assertStringStartsWith('text/csv', (string) $this->client->getResponse()->headers->get('Content-Type'));
        self::assertStringContainsString('attachment', (string) $this->client->getResponse()->headers->get('Content-Disposition'));

        $lignes = $this->decoderCsv($this->capturerCorpsStreame());
        self::assertSame(['Date', 'Type', 'Sens', 'Quantité', 'Produit', 'Magasin', 'Document source'], $lignes[0]);

        $ligneMouvement = null;
        foreach (\array_slice($lignes, 1) as $ligne) {
            if (str_contains($ligne[4], (string) $produit->getReference())) {
                $ligneMouvement = $ligne;
                break;
            }
        }
        self::assertNotNull($ligneMouvement, 'Le mouvement d\'approvisionnement du produit jetable doit être présent dans l\'export.');
        self::assertSame('E', $ligneMouvement[2]);
        self::assertSame('15', $ligneMouvement[3]);
        self::assertSame($magasin->getNomMagasin(), $ligneMouvement[5]);

        $audits = $this->connection->fetchAllAssociative("SELECT * FROM AuditLog WHERE Action = 'EXPORT' AND Entite = 'MouvementStock' AND Utilisateur = ?", [$admin->getUserIdentifier()]);
        self::assertCount(1, $audits);
        $nouvellesValeurs = json_decode((string) $audits[0]['NouvellesValeurs'], true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('mouvements_stock', $nouvellesValeurs['export']);
        self::assertIsInt($nouvellesValeurs['nombre_lignes']);
        self::assertGreaterThanOrEqual(1, $nouvellesValeurs['nombre_lignes']);
    }

    // ------------------------------------------------------------------
    // Filtres combinables sur exporterMouvements() — cloisonnement par magasin
    // ------------------------------------------------------------------

    public function testUnFiltreMagasinSurExporterMouvementsExclutBienLesMouvementsDunAutreMagasin(): void
    {
        $magasinA = $this->creerMagasinJetable();
        $magasinB = $this->creerMagasinJetable();

        $produitA = $this->creerProduitJetable($magasinA);
        $produitB = $this->creerProduitJetable($magasinB);
        $this->approvisionnerJetable($magasinA, $produitA, 7);
        $this->approvisionnerJetable($magasinB, $produitB, 9);

        $admin = $this->creerUtilisateurJetable('t5-export-filtre', ['ROLE_ADMIN']);
        $this->client->loginUser($admin);

        $this->client->request('GET', '/editions/export/mouvements', ['id_magasin' => $magasinA->getIdMagasin()]);
        self::assertResponseIsSuccessful();

        $lignes = $this->decoderCsv($this->capturerCorpsStreame());
        $referencesExportees = array_map(static fn (array $ligne): string => $ligne[4], \array_slice($lignes, 1));

        $contientProduitA = array_filter($referencesExportees, static fn (string $ref): bool => str_contains($ref, (string) $produitA->getReference()));
        $contientProduitB = array_filter($referencesExportees, static fn (string $ref): bool => str_contains($ref, (string) $produitB->getReference()));

        self::assertNotEmpty($contientProduitA, 'Le mouvement du magasin filtré doit être présent.');
        self::assertEmpty($contientProduitB, 'Le filtre id_magasin doit exclure les mouvements de l\'autre magasin.');
    }

    /**
     * Comportement RÉEL du contrôleur (brief, point 5 : vérifié Tâche 3) :
     * un `id_magasin` explicitement hors périmètre (ici : un identifiant
     * inexistant, situation la plus simple à produire pour un administrateur
     * dont le périmètre couvre déjà tous les magasins existants) déclenche
     * `createNotFoundException()` — 404, jamais un export silencieusement
     * vide ni un 403.
     */
    public function testUnIdMagasinHorsPerimetreRenvoie404SurLesDeuxExports(): void
    {
        $admin = $this->creerUtilisateurJetable('t5-export-404', ['ROLE_ADMIN']);
        $this->client->loginUser($admin);

        $idMagasinInexistant = '999999999';

        $this->client->request('GET', '/editions/export/stock', ['id_magasin' => $idMagasinInexistant]);
        self::assertResponseStatusCodeSame(404, 'exporterStock() : un id_magasin inexistant doit renvoyer 404 (createNotFoundException()).');

        $this->client->request('GET', '/editions/export/mouvements', ['id_magasin' => $idMagasinInexistant]);
        self::assertResponseStatusCodeSame(404, 'exporterMouvements() : un id_magasin inexistant doit renvoyer 404.');
    }

    // ------------------------------------------------------------------
    // Ronde de correction urgente (revue Tâche 5) — défaut d'hydratation
    // `bigint` (Doctrine ORM 3.6, cf. docblocks de
    // `StockRepository::trouverEtatStockPourMagasins()` et
    // `MouvementStockRepository::rechercherParPeriode()`)
    // ------------------------------------------------------------------

    /**
     * Cas volontairement SANS filtre `id_magasin` restrictif — le cas qui
     * aurait échoué AVANT le correctif `markReadOnly()` : un admin sans
     * filtre balaie tout le périmètre visible (potentiellement toute la
     * base, y compris les lignes `MouvementStock` de cohabitation WinDev
     * préexistantes, CLAUDE.md règle 7), exactement le scénario où
     * `ExportController::exporterMouvements()` charge des `MouvementStock`
     * PUIS journalise via `AuditWriter::enregistrer()` → `flush()` dans la
     * même requête. `MouvementStock` n'ayant que des grants SELECT/INSERT
     * (immuabilité, CLAUDE.md règle 6), ce `flush()` levait une exception
     * DBAL avant le correctif dès qu'au moins une ligne préexistante était
     * chargée — c'est précisément le test que
     * `testExporterMouvementsRenvoieUnCsvAvecLesLignesAttenduesEtJournaliseUnExport()`
     * ci-dessus contourne en filtrant systématiquement sur un magasin
     * jetable fraîchement créé (donc sans mouvement préexistant à charger
     * en confondant les causes). Preuve supplémentaire, patron du reviewer
     * (brief, section « Vérification du correctif ») : `Com_update` (statut
     * de session MySQL) ne doit pas progresser entre juste avant et juste
     * après l'appel HTTP — aucun `UPDATE` no-op sur `MouvementStock`/`Stock`.
     */
    public function testExporterMouvementsSansFiltreMagasinNeLeveAucuneExceptionEtNemetAucunUpdate(): void
    {
        $magasin = $this->creerMagasinJetable();
        $produit = $this->creerProduitJetable($magasin);
        $this->approvisionnerJetable($magasin, $produit, 11);

        $admin = $this->creerUtilisateurJetable('t3fix-export-mvt-sans-filtre', ['ROLE_ADMIN']);
        $this->client->loginUser($admin);

        $comUpdateAvant = $this->lireComUpdate();

        // Sans id_magasin : l'admin balaie l'ENSEMBLE de son périmètre
        // (tous les magasins), y compris les mouvements préexistants de la
        // base de test — c'est exactement l'usage « exporter tous les
        // mouvements » décrit comme cassé par le brief.
        $this->client->request('GET', '/editions/export/mouvements');

        self::assertResponseIsSuccessful('exporterMouvements() sans filtre magasin ne doit lever aucune exception DBAL (flush() no-op sur MouvementStock corrigé par markReadOnly()).');

        $corps = $this->capturerCorpsStreame();
        $lignes = $this->decoderCsv($corps);
        self::assertSame(['Date', 'Type', 'Sens', 'Quantité', 'Produit', 'Magasin', 'Document source'], $lignes[0]);
        self::assertGreaterThan(1, \count($lignes), 'Au moins une ligne de mouvement doit avoir été chargée (précondition du test de non-régression).');

        $comUpdateApres = $this->lireComUpdate();

        self::assertSame(
            $comUpdateAvant,
            $comUpdateApres,
            'Aucun UPDATE ne doit être émis par exporterMouvements() : le chargement en lecture seule de MouvementStock ne doit jamais déclencher de flush() écrivant (markReadOnly()).',
        );

        $audits = $this->connection->fetchAllAssociative("SELECT * FROM AuditLog WHERE Action = 'EXPORT' AND Entite = 'MouvementStock' AND Utilisateur = ?", [$admin->getUserIdentifier()]);
        self::assertCount(1, $audits, 'AuditWriter::enregistrer() doit tout de même avoir écrit sa propre ligne EXPORT (flush() réussi, seulement débarrassé de ses UPDATE no-op).');
    }

    /**
     * Pendant du test ci-dessus pour `exporterStock()` : `Stock` a des
     * grants MySQL complets (contrairement à `MouvementStock`), donc le
     * défaut ne s'y manifestait PAS par une exception mais par des `UPDATE`
     * no-op silencieux sur CHAQUE ligne `Stock` de la base à chaque export
     * — violation active de CLAUDE.md règle 4. Preuve par `Com_update`.
     */
    public function testExporterStockSansFiltreMagasinNemetAucunUpdate(): void
    {
        $magasin = $this->creerMagasinJetable();
        $produit = $this->creerProduitJetable($magasin);
        $this->approvisionnerJetable($magasin, $produit, 23);

        $admin = $this->creerUtilisateurJetable('t3fix-export-stock-sans-filtre', ['ROLE_ADMIN']);
        $this->client->loginUser($admin);

        $comUpdateAvant = $this->lireComUpdate();

        $this->client->request('GET', '/editions/export/stock');

        self::assertResponseIsSuccessful();

        $lignes = $this->decoderCsv($this->capturerCorpsStreame());
        self::assertGreaterThan(1, \count($lignes), 'Au moins une ligne de stock doit avoir été chargée (précondition du test de non-régression).');

        $comUpdateApres = $this->lireComUpdate();

        self::assertSame(
            $comUpdateAvant,
            $comUpdateApres,
            'Aucun UPDATE ne doit être émis par exporterStock() : GestionnaireStock est le SEUL composant autorisé à écrire dans Stock (CLAUDE.md règle 4) — markReadOnly() doit empêcher tout UPDATE no-op au flush() d\'audit.',
        );
    }

    /**
     * `SHOW SESSION STATUS LIKE 'Com_update'` — patron réutilisé du
     * reviewer (brief) pour confirmer empiriquement l'absence d'`UPDATE`
     * émis par la session courante, sans dépendre d'une exception DBAL
     * (qui ne se manifeste que pour `MouvementStock`, pas pour `Stock`).
     */
    private function lireComUpdate(): int
    {
        $ligne = $this->connection->fetchAssociative("SHOW SESSION STATUS LIKE 'Com_update'");
        self::assertIsArray($ligne, 'SHOW SESSION STATUS LIKE \'Com_update\' doit renvoyer une ligne.');

        return (int) $ligne['Value'];
    }

    // ------------------------------------------------------------------
    // Décodage CSV (BOM UTF-8 + str_getcsv, séparateur ';')
    // ------------------------------------------------------------------

    /**
     * `ExportController` renvoie une `StreamedResponse` : `$client->getResponse()`
     * renvoie l'objet HttpFoundation D'ORIGINE, dont `getContent()` renvoie
     * TOUJOURS `false` sur ce type de réponse (le corps n'est produit qu'au
     * moment de l'appel de `sendContent()`, jamais matérialisé en mémoire par
     * Symfony) — vérifié réellement en exécutant le test plutôt que supposé.
     * `AbstractBrowser::doRequest()` a cependant DÉJÀ appelé `sendContent()`
     * une fois en interne, dans `HttpKernelBrowser::filterResponse()`, pour
     * capturer le flux dans la réponse BrowserKit « interne » (utilisée pour
     * peupler le crawler) — un second appel manuel à `sendContent()` serait
     * un no-op (`StreamedResponse::$streamed` déjà à `true`). Le corps réel
     * s'obtient donc via `getInternalResponse()->getContent()`, jamais via
     * `getResponse()->getContent()`.
     */
    private function capturerCorpsStreame(): string
    {
        return (string) $this->client->getInternalResponse()->getContent();
    }

    /**
     * @return list<list<string>>
     */
    private function decoderCsv(string $corps): array
    {
        self::assertStringStartsWith(self::BOM_UTF8, $corps, 'Le corps du CSV doit commencer par le BOM UTF-8 (ecrireEnTeteBom()).');
        $corpsSansBom = substr($corps, \strlen(self::BOM_UTF8));

        $lignes = [];
        foreach (preg_split('/\r\n|\n|\r/', rtrim($corpsSansBom)) as $ligneBrute) {
            if ('' === $ligneBrute) {
                continue;
            }
            $ligne = str_getcsv($ligneBrute, ';', '"', '\\');
            self::assertIsArray($ligne);
            /** @var list<string> $ligne */
            $lignes[] = $ligne;
        }

        return $lignes;
    }

    // ------------------------------------------------------------------
    // Fixtures
    // ------------------------------------------------------------------

    private function creerMagasinJetable(): Magasin
    {
        $magasin = new Magasin();
        $magasin->setNomMagasin(sprintf('Magasin jetable T5-Export %s', substr(uniqid(), -8)));
        $magasin->setEstActive(true);
        $this->entityManager->persist($magasin);
        $this->entityManager->flush();

        return $magasin;
    }

    private function creerProduitJetable(Magasin $magasin): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('T5EXP%s%02d', substr(uniqid(), -8), $this->compteur++),
            libelle: 'Produit jetable T5-Export',
            description: null,
            idMagasin: $magasin->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.t5-export-fixture')->produit;
    }

    private function approvisionnerJetable(Magasin $magasin, Produit $produit, int $quantite): void
    {
        $this->saisirEntreeStockUseCase->execute(
            new SaisirEntreeStockCommande(
                idMagasin: $magasin->getIdMagasin(),
                idFournisseur: $this->fournisseur->getIdFournisseur(),
                refLivraison: 'APP-T5-EXP-'.substr(uniqid(), -8),
                dateAppro: new \DateTimeImmutable('2026-01-01'),
                lignes: [new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: (string) $quantite)],
            ),
            'testeur.t5-export-fixture',
        );
    }

    /**
     * @param list<string> $roles
     */
    private function creerUtilisateurJetable(string $prefixe, array $roles): User
    {
        $utilisateur = new User();
        $utilisateur->setEmail(sprintf('t5exp.%s.%s@t.test', $prefixe, substr(uniqid(), -8)));
        $utilisateur->setRoles($roles);
        $utilisateur->setPassword($this->passwordHasher->hashPassword($utilisateur, self::MOT_DE_PASSE));
        $utilisateur->setFirstConnexion(false);

        $this->entityManager->persist($utilisateur);
        $this->entityManager->flush();

        self::assertNotNull($utilisateur->getId(), 'Précondition : l\'utilisateur jetable doit avoir été réellement persisté.');

        return $utilisateur;
    }
}
