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
 * Tâche 6 (M8) — test HTTP réel d'`EtatStockController` (Tâche 4) : état de
 * stock courant, mouvements d'une période, rapport de cohérence. Ce
 * contrôleur ne réimplémente aucune règle métier (CLAUDE.md règle 3) — la
 * couverture porte donc sur HTTP/permissions/cloisonnement/filtres/rendu.
 *
 * Patron exact : `ExportControllerTest` (Tâche 5, fix ultérieur) — mêmes
 * filtres période/magasin/produit, mêmes repositories sous-jacents
 * (`StockRepository::trouverEtatStockPourMagasins()` /
 * `MouvementStockRepository::rechercherParPeriode()`), déjà protégés par le
 * correctif `markReadOnly()` (Tâche 5, ronde de correction urgente) — ce
 * fichier n'a PAS besoin de reproduire un contournement pour ce défaut.
 *
 * `WebTestCase`, `disableReboot()`, transaction englobante
 * `beginTransaction()`/`rollBack()` en `setUp()`/`tearDown()` (CLAUDE.md
 * règle 6 : `MouvementStock`/`AuditLog` immuables, donc rollback plutôt que
 * suppression), helper `creerUtilisateurJetable()`, `$this->client->loginUser()`.
 *
 * Anomalie de cohérence injectée (`testRapportCoherenceAffichePersonn...`
 * ci-dessous) : patron IS-11 de `ControleurCoherenceStockTest` (M5), mais
 * réduit au SEUL volet SOLDE_DIVERGENT — c'est le seul des quatre types
 * d'anomalie dont la corruption ne nécessite PAS de connexion `root` : elle
 * porte sur `Stock.QtéEnStock`, table sur laquelle `skh_app` a des grants
 * MySQL complets (contrairement à `MouvementStock`, restreint en
 * UPDATE/DELETE, cf. `ExportControllerTest`/`ControleurCoherenceStockTest`).
 * Une corruption `MouvementStock` obligerait à reproduire toute la mécanique
 * à deux connexions d'`ControleurCoherenceStockTest::ouvrirContexteRoot()`,
 * incompatible avec une transaction de test unique portée par le
 * `KernelBrowser` HTTP (cette dernière tournant sur la connexion `skh_app`
 * du conteneur) — hors de portée de ce fichier, dont l'objectif (brief,
 * section Contraintes) est de prouver que l'ÉCRAN affiche correctement un
 * résultat non vide, pas de retester la détection elle-même (déjà exhaustive
 * au niveau service, IS-10/IS-11).
 *
 * `entityManager->clear()` après l'injection SQL brute : même piège que
 * `ControleurCoherenceStockTest` (docblocks IS-11) — sans lui, `verifier()`
 * relirait l'objet `Stock` resté en mémoire depuis le flush() de
 * l'approvisionnement plutôt que la ligne réellement corrompue. Sans danger
 * pour le reste de la requête HTTP : `$this->client->loginUser()` place
 * directement l'objet `User` dans le token de sécurité (pas une requête
 * Doctrine), qui reste valide même détaché après `clear()`.
 */
final class EtatStockControllerTest extends WebTestCase
{
    private const MOT_DE_PASSE = 'Provisoire-2026-Xk!';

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
        $fournisseur->setNomFournisseur('Fournisseur jetable T6-EtatStock '.substr(uniqid(), -10));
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
    // etatStock() — accessible aux 3 rôles sans permission dédiée
    // ------------------------------------------------------------------

    public function testEtatStockAccessibleAuxTroisRolesSansPermissionDediee(): void
    {
        foreach ([['ROLE_MAGASINIER', 'magasinier'], ['ROLE_SECRETAIRE', 'secretaire'], ['ROLE_ADMIN', 'admin']] as [$role, $label]) {
            $utilisateur = $this->creerUtilisateurJetable('t6-etat-role-'.$label, [$role]);
            $this->client->loginUser($utilisateur);

            $this->client->request('GET', '/editions/etats/stock');
            self::assertResponseIsSuccessful(sprintf('etatStock() doit être accessible à un %s (aucune permission dédiée).', $label));
        }
    }

    public function testEtatStockEstCloisonneParMagasinPourUnMagasinier(): void
    {
        $magasinA = $this->creerMagasinJetable();
        $magasinB = $this->creerMagasinJetable();

        $produitA = $this->creerProduitJetable($magasinA);
        $produitB = $this->creerProduitJetable($magasinB);
        $this->approvisionnerJetable($magasinA, $produitA, 5);
        $this->approvisionnerJetable($magasinB, $produitB, 9);

        $magasinier = $this->creerUtilisateurJetable('t6-etat-cloison', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($magasinA);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $crawler = $this->client->request('GET', '/editions/etats/stock');
        self::assertResponseIsSuccessful();

        $contenu = $crawler->filter('table')->text();
        self::assertStringContainsString((string) $produitA->getReference(), $contenu, 'Le produit du magasin de l\'utilisateur doit apparaître.');
        self::assertStringNotContainsString((string) $produitB->getReference(), $contenu, 'Le produit d\'un AUTRE magasin ne doit jamais apparaître (cloisonnement).');
    }

    /**
     * Comportement RÉEL du contrôleur (vérifié dans le code,
     * `resoudreMagasinsFiltres()`) : un `id_magasin` explicitement hors
     * périmètre (identifiant inexistant, le cas le plus simple à produire
     * pour un administrateur dont le périmètre couvre déjà tous les
     * magasins existants) déclenche `createNotFoundException()` — même
     * patron que `ExportController`, jamais un 403 ni un résultat
     * silencieusement vide (IDOR : pas de confirmation d'existence).
     */
    public function testEtatStockAvecUnIdMagasinHorsPerimetreRenvoie404(): void
    {
        $admin = $this->creerUtilisateurJetable('t6-etat-404', ['ROLE_ADMIN']);
        $this->client->loginUser($admin);

        $this->client->request('GET', '/editions/etats/stock', ['id_magasin' => '999999999']);
        self::assertResponseStatusCodeSame(404, 'etatStock() : un id_magasin inexistant doit renvoyer 404 (createNotFoundException()).');
    }

    // ------------------------------------------------------------------
    // mouvementsPeriode() — accessible aux 3 rôles, filtres combinables
    // ------------------------------------------------------------------

    public function testMouvementsPeriodeAccessibleAuxTroisRolesSansPermissionDediee(): void
    {
        foreach ([['ROLE_MAGASINIER', 'magasinier'], ['ROLE_SECRETAIRE', 'secretaire'], ['ROLE_ADMIN', 'admin']] as [$role, $label]) {
            $utilisateur = $this->creerUtilisateurJetable('t6-mvt-role-'.$label, [$role]);
            $this->client->loginUser($utilisateur);

            $this->client->request('GET', '/editions/etats/mouvements');
            self::assertResponseIsSuccessful(sprintf('mouvementsPeriode() doit être accessible à un %s (aucune permission dédiée).', $label));
        }
    }

    public function testMouvementsPeriodeEstCloisonneParMagasinPourUnMagasinier(): void
    {
        $magasinA = $this->creerMagasinJetable();
        $magasinB = $this->creerMagasinJetable();

        $produitA = $this->creerProduitJetable($magasinA);
        $produitB = $this->creerProduitJetable($magasinB);
        $this->approvisionnerJetable($magasinA, $produitA, 5);
        $this->approvisionnerJetable($magasinB, $produitB, 9);

        $magasinier = $this->creerUtilisateurJetable('t6-mvt-cloison', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($magasinA);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $crawler = $this->client->request('GET', '/editions/etats/mouvements');
        self::assertResponseIsSuccessful();

        $contenu = $crawler->filter('table')->text();
        self::assertStringContainsString((string) $produitA->getReference(), $contenu, 'Le mouvement du magasin de l\'utilisateur doit apparaître.');
        self::assertStringNotContainsString((string) $produitB->getReference(), $contenu, 'Le mouvement d\'un AUTRE magasin ne doit jamais apparaître (cloisonnement).');
    }

    public function testUnFiltreMagasinSurMouvementsPeriodeExclutBienLesMouvementsDunAutreMagasin(): void
    {
        $magasinA = $this->creerMagasinJetable();
        $magasinB = $this->creerMagasinJetable();

        $produitA = $this->creerProduitJetable($magasinA);
        $produitB = $this->creerProduitJetable($magasinB);
        $this->approvisionnerJetable($magasinA, $produitA, 7);
        $this->approvisionnerJetable($magasinB, $produitB, 9);

        $admin = $this->creerUtilisateurJetable('t6-mvt-filtre-magasin', ['ROLE_ADMIN']);
        $this->client->loginUser($admin);

        $crawler = $this->client->request('GET', '/editions/etats/mouvements', ['id_magasin' => $magasinA->getIdMagasin()]);
        self::assertResponseIsSuccessful();

        $contenu = $crawler->filter('table')->text();
        self::assertStringContainsString((string) $produitA->getReference(), $contenu, 'Le mouvement du magasin filtré doit être présent.');
        self::assertStringNotContainsString((string) $produitB->getReference(), $contenu, 'Le filtre id_magasin doit exclure les mouvements de l\'autre magasin.');
    }

    public function testUnFiltreProduitSurMouvementsPeriodeExclutBienLesMouvementsDunAutreProduit(): void
    {
        $magasin = $this->creerMagasinJetable();
        $produitCible = $this->creerProduitJetable($magasin);
        $produitAutre = $this->creerProduitJetable($magasin);
        $this->approvisionnerJetable($magasin, $produitCible, 3);
        $this->approvisionnerJetable($magasin, $produitAutre, 4);

        $admin = $this->creerUtilisateurJetable('t6-mvt-filtre-produit', ['ROLE_ADMIN']);
        $this->client->loginUser($admin);

        $crawler = $this->client->request('GET', '/editions/etats/mouvements', ['id_produit' => $produitCible->getIdProduit()]);
        self::assertResponseIsSuccessful();

        $contenu = $crawler->filter('table')->text();
        self::assertStringContainsString((string) $produitCible->getReference(), $contenu, 'Le mouvement du produit filtré doit être présent.');
        self::assertStringNotContainsString((string) $produitAutre->getReference(), $contenu, 'Le filtre id_produit doit exclure les mouvements des autres produits.');
    }

    /**
     * `MouvementStock.SaisiLe` (`GestionnaireStock`/`SaisirEntreeStockUseCase`,
     * vérifié dans le code) est TOUJOURS l'horodatage réel de l'écriture
     * (`new \DateTimeImmutable()`), jamais la date d'approvisionnement
     * saisie par le formulaire (`dateAppro`, qui alimente un champ distinct
     * du document d'entrée de stock) — le filtre période de
     * `mouvementsPeriode()` porte donc sur l'instant de test, pas sur une
     * date métier arbitraire. La fenêtre exclue est prise loin dans le
     * passé (an 2000) plutôt que relative à « demain », pour rester valide
     * quelle que soit l'heure d'exécution du test.
     */
    public function testUnFiltrePeriodeSurMouvementsPeriodeExclutBienLesMouvementsHorsPeriode(): void
    {
        $magasin = $this->creerMagasinJetable();
        $produit = $this->creerProduitJetable($magasin);
        $this->approvisionnerJetable($magasin, $produit, 6);

        $admin = $this->creerUtilisateurJetable('t6-mvt-filtre-periode', ['ROLE_ADMIN']);
        $this->client->loginUser($admin);

        // Filtre restreint à une fenêtre qui EXCLUT le mouvement (saisi à
        // l'instant du test, donc bien après l'an 2000).
        $crawlerHorsPeriode = $this->client->request('GET', '/editions/etats/mouvements', [
            'id_magasin' => $magasin->getIdMagasin(),
            'date_debut' => '2000-01-01',
            'date_fin' => '2000-01-02',
        ]);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString(
            (string) $produit->getReference(),
            $crawlerHorsPeriode->filter('table')->text(),
            'Un mouvement hors de la période filtrée ne doit pas apparaître.',
        );

        // Même magasin, fenêtre qui INCLUT l'instant présent — précondition
        // que le filtre fonctionne bien dans le sens positif également.
        $crawlerDansPeriode = $this->client->request('GET', '/editions/etats/mouvements', [
            'id_magasin' => $magasin->getIdMagasin(),
            'date_debut' => (new \DateTimeImmutable('-1 day'))->format('Y-m-d'),
            'date_fin' => (new \DateTimeImmutable('+1 day'))->format('Y-m-d'),
        ]);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(
            (string) $produit->getReference(),
            $crawlerDansPeriode->filter('table')->text(),
            'Précondition : le mouvement DOIT apparaître quand la période le couvre (sinon le test ci-dessus ne prouve rien).',
        );
    }

    // ------------------------------------------------------------------
    // rapportCoherence() — réservé ROLE_ADMIN (LANCER_CONTROLE_COHERENCE)
    // ------------------------------------------------------------------

    public function testRapportCoherenceEstRefuseAUnMagasinierEtAUneSecretaire(): void
    {
        foreach ([['ROLE_MAGASINIER', 'magasinier'], ['ROLE_SECRETAIRE', 'secretaire']] as [$role, $label]) {
            $utilisateur = $this->creerUtilisateurJetable('t6-coh-403-'.$label, [$role]);
            $this->client->loginUser($utilisateur);

            $this->client->request('GET', '/editions/etats/coherence');
            self::assertResponseStatusCodeSame(403, sprintf('rapportCoherence() doit refuser un %s (LANCER_CONTROLE_COHERENCE est réservée à ROLE_ADMIN).', $label));
        }
    }

    public function testRapportCoherenceEstAccessibleAUnAdmin(): void
    {
        $admin = $this->creerUtilisateurJetable('t6-coh-admin', ['ROLE_ADMIN']);
        $this->client->loginUser($admin);

        $this->client->request('GET', '/editions/etats/coherence');
        self::assertResponseIsSuccessful('rapportCoherence() doit être accessible à un admin.');
    }

    /**
     * Cas « aucun écart détecté » : sur une base dont la cohérence est saine
     * (précondition partagée avec IS-10 de `ControleurCoherenceStockTest`,
     * qui vérifie exactement cela sur l'ensemble de la base), l'écran doit
     * afficher le message clair de succès plutôt que le tableau d'anomalies.
     */
    public function testRapportCoherenceAfficheAucunEcartDetecteSurUneBaseSaine(): void
    {
        $magasin = $this->creerMagasinJetable();
        $produit = $this->creerProduitJetable($magasin);
        $this->approvisionnerJetable($magasin, $produit, 4);

        $admin = $this->creerUtilisateurJetable('t6-coh-sain', ['ROLE_ADMIN']);
        $this->client->loginUser($admin);

        $crawler = $this->client->request('GET', '/editions/etats/coherence');
        self::assertResponseIsSuccessful();

        self::assertStringContainsString('Aucun écart détecté', $crawler->filter('.alert-success')->text());
        self::assertCount(0, $crawler->filter('table'), 'Sur une base saine, aucun tableau d\'anomalies ne doit être rendu.');
    }

    /**
     * Cas avec une anomalie RÉELLEMENT injectée en base (patron IS-11,
     * `ControleurCoherenceStockTest`, volet SOLDE_DIVERGENT — cf. docblock de
     * classe pour la justification du choix de ce type précis). Preuve
     * bout en bout, pas seulement une confiance dans la revue de Tâche 4 :
     * l'écran doit afficher le type et le détail de l'anomalie, sans lever
     * d'erreur Doctrine sur une entité potentiellement détachée après la
     * purge périodique de `ControleurCoherenceStock::verifier()`.
     */
    public function testRapportCoherenceAfficheUneAnomalieSoldeDivergentReellementInjecteeEnBase(): void
    {
        $magasin = $this->creerMagasinJetable();
        $produit = $this->creerProduitJetable($magasin);
        $this->approvisionnerJetable($magasin, $produit, 8);

        // Injection SQL brute (PAS via l'ORM, qui refléchirait les
        // invariants) : Stock.QtéEnStock, seule table des quatre types
        // d'anomalie sur laquelle skh_app a des grants MySQL complets.
        $this->connection->executeStatement(
            'UPDATE Stock SET `QtéEnStock` = `QtéEnStock` + 1 WHERE IDProduit = ?',
            [$produit->getIdProduit()],
        );

        // Purge la carte d'identité Doctrine : sans cela, verifier()
        // relirait l'objet Stock resté en mémoire depuis le flush()
        // de l'approvisionnement plutôt que la ligne réellement corrompue
        // (même piège que ControleurCoherenceStockTest, docblocks IS-11).
        $this->entityManager->clear();

        $admin = $this->creerUtilisateurJetable('t6-coh-anomalie', ['ROLE_ADMIN']);
        $this->client->loginUser($admin);

        $crawler = $this->client->request('GET', '/editions/etats/coherence');
        self::assertResponseIsSuccessful('L\'écran doit rendre 200 même avec une anomalie détectée, sans erreur Doctrine sur une entité détachée.');

        self::assertCount(1, $crawler->filter('.alert-danger'), 'Le bandeau d\'alerte danger doit être rendu quand au moins une anomalie est détectée.');

        $texteTableau = $crawler->filter('table')->text();
        self::assertStringContainsString('SOLDE_DIVERGENT', $texteTableau, 'Le type de l\'anomalie doit apparaître dans le tableau.');
        self::assertStringContainsString((string) $produit->getIdProduit(), $texteTableau, 'Le produit désigné par l\'anomalie doit apparaître (idProduit, champ simple déjà hydraté).');
        self::assertStringContainsString((string) $produit->getReference(), $texteTableau, 'La référence du produit doit apparaître (champ simple déjà hydraté).');
    }

    // ------------------------------------------------------------------
    // Fixtures
    // ------------------------------------------------------------------

    private function creerMagasinJetable(): Magasin
    {
        $magasin = new Magasin();
        $magasin->setNomMagasin(sprintf('Magasin jetable T6-EtatStock %s', substr(uniqid(), -8)));
        $magasin->setEstActive(true);
        $this->entityManager->persist($magasin);
        $this->entityManager->flush();

        return $magasin;
    }

    private function creerProduitJetable(Magasin $magasin): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('T6ETS%s%02d', substr(uniqid(), -8), $this->compteur++),
            libelle: 'Produit jetable T6-EtatStock',
            description: null,
            idMagasin: $magasin->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.t6-etatstock-fixture')->produit;
    }

    private function approvisionnerJetable(Magasin $magasin, Produit $produit, int $quantite): void
    {
        $this->saisirEntreeStockUseCase->execute(
            new SaisirEntreeStockCommande(
                idMagasin: $magasin->getIdMagasin(),
                idFournisseur: $this->fournisseur->getIdFournisseur(),
                refLivraison: 'APP-T6-ETS-'.substr(uniqid(), -8),
                dateAppro: new \DateTimeImmutable('2026-01-01'),
                lignes: [new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: (string) $quantite)],
            ),
            'testeur.t6-etatstock-fixture',
        );
    }

    /**
     * @param list<string> $roles
     */
    private function creerUtilisateurJetable(string $prefixe, array $roles): User
    {
        $utilisateur = new User();
        $utilisateur->setEmail(sprintf('t6ets.%s.%s@t.test', $prefixe, substr(uniqid(), -8)));
        $utilisateur->setRoles($roles);
        $utilisateur->setPassword($this->passwordHasher->hashPassword($utilisateur, self::MOT_DE_PASSE));
        $utilisateur->setFirstConnexion(false);

        $this->entityManager->persist($utilisateur);
        $this->entityManager->flush();

        self::assertNotNull($utilisateur->getId(), 'Précondition : l\'utilisateur jetable doit avoir été réellement persisté.');

        return $utilisateur;
    }
}
