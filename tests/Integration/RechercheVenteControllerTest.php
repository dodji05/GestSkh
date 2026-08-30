<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerCommandeCommande;
use App\Application\Command\CreerModifierProduitCommande;
use App\Application\Command\LigneBonLivraisonCommande;
use App\Application\Command\LigneCommandeCommande;
use App\Application\Command\LigneEntreeStockCommande;
use App\Application\Command\LigneVenteDirecteCommande;
use App\Application\Command\SaisirEntreeStockCommande;
use App\Application\Command\ValiderBonLivraisonCommande;
use App\Application\Command\ValiderVenteDirecteCommande;
use App\Application\UseCase\CreerCommandeUseCase;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Application\UseCase\ModifierAnnulerBonLivraisonUseCase;
use App\Application\UseCase\SaisirEntreeStockUseCase;
use App\Application\UseCase\ValiderBonLivraisonUseCase;
use App\Application\UseCase\ValiderVenteDirecteUseCase;
use App\Domain\Entity\Client;
use App\Domain\Entity\Commande;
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
 * UC-M4-08 (Tâche 4 du sous-lot ⑤ du module M4) — test HTTP réel de
 * `RechercheVenteController::liste()`/`detail()`. Écran de LECTURE SEULE
 * strict : pas de CSRF à extraire (aucune soumission POST), plus simple sur
 * ce point précis que les patrons précédents (`RegularisationControllerTest`,
 * `BonLivraisonModificationControllerTest`) dont il reprend par ailleurs la
 * structure générale (client HTTP Symfony, authentification par rôle,
 * assertions HTTP + SQL directes).
 *
 * Fixtures : un document de vente réel est obtenu en appelant réellement
 * `ValiderVenteDirecteUseCase::execute()` (Cas 3, VD — toujours totalement
 * livré ET régularisé immédiatement dès sa création, ce qui donne un couple
 * d'états distincts pratique pour vérifier que les deux axes d'affichage ne
 * sont jamais fusionnés : axeLivraison=TOTALEMENT_LIVREE,
 * axeRegularisation=REGULARISEE).
 *
 * ISOLATION — même patron que les tests précédents de ce module :
 * `disableReboot()` pour garder une seule connexion DBAL sur toute la
 * séquence de requêtes, et un rollback en tearDown().
 */
final class RechercheVenteControllerTest extends WebTestCase
{
    private const MOT_DE_PASSE = 'Provisoire-2026-Xk!';

    private KernelBrowser $client;

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private UserPasswordHasherInterface $passwordHasher;

    private CreerModifierProduitUseCase $creerProduitUseCase;

    private SaisirEntreeStockUseCase $saisirEntreeStockUseCase;

    private ValiderVenteDirecteUseCase $validerVenteDirecteUseCase;

    private CreerCommandeUseCase $creerCommandeUseCase;

    private ValiderBonLivraisonUseCase $validerBonLivraisonUseCase;

    private ModifierAnnulerBonLivraisonUseCase $modifierAnnulerBonLivraisonUseCase;

    private Magasin $magasin1;

    private Magasin $magasin2;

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
        $this->validerVenteDirecteUseCase = self::getContainer()->get(ValiderVenteDirecteUseCase::class);
        $this->creerCommandeUseCase = self::getContainer()->get(CreerCommandeUseCase::class);
        $this->validerBonLivraisonUseCase = self::getContainer()->get(ValiderBonLivraisonUseCase::class);
        $this->modifierAnnulerBonLivraisonUseCase = self::getContainer()->get(ModifierAnnulerBonLivraisonUseCase::class);

        $this->connection->beginTransaction();

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        $magasin2 = $this->entityManager->getRepository(Magasin::class)->find('2');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        self::assertInstanceOf(Magasin::class, $magasin2, 'Précondition : le magasin 2 doit exister.');
        $this->magasin1 = $magasin1;
        $this->magasin2 = $magasin2;

        $fournisseur = new Fournisseur();
        $fournisseur->setNomFournisseur('Fournisseur HTTP T4 UC-M4-08 '.substr(uniqid(), -8));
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

    /**
     * Un utilisateur non authentifié est refusé (redirection vers le
     * login).
     */
    public function testUnUtilisateurNonAuthentifieEstRefuse(): void
    {
        $this->client->request('GET', '/ventes/recherche');

        self::assertResponseRedirects();
    }

    /**
     * Permission `Permission::CONSULTER_DOCUMENTS_VENTE` : accordée aux
     * TROIS rôles de la matrice (ROLE_MAGASINIER, ROLE_SECRETAIRE,
     * ROLE_ADMIN). Preuve POSITIVE (pas de 403) sur le listing pour chacun.
     */
    public function testLesTroisRolesDeLaMatricePeuventAccederAuListing(): void
    {
        foreach ([['ROLE_MAGASINIER', 'magasinier'], ['ROLE_SECRETAIRE', 'secretaire'], ['ROLE_ADMIN', 'admin']] as [$role, $label]) {
            $utilisateur = $this->creerUtilisateurJetable('recherche-role-'.$label, [$role]);
            if ('ROLE_ADMIN' !== $role) {
                // Un précédent tour de boucle a pu détacher `$this->magasin1`
                // (entité chargée en setUp) de l'EntityManager courant — on
                // le recharge systématiquement pour éviter un
                // `ORMInvalidArgumentException` (entité "nouvelle" à tort).
                $magasin1 = $this->entityManager->find(Magasin::class, $this->magasin1->getIdMagasin());
                self::assertInstanceOf(Magasin::class, $magasin1);
                $utilisateur->setMagasin($magasin1);
                $this->entityManager->flush();
            }
            $this->client->loginUser($utilisateur);

            $this->client->request('GET', '/ventes/recherche');
            self::assertResponseIsSuccessful(sprintf('CONSULTER_DOCUMENTS_VENTE doit être accessible en lecture (listing) pour %s (pas de 403).', $label));
        }
    }

    /**
     * Cloisonnement de la recherche (`liste()`) : un non-admin (magasinier
     * du magasin 1) ne voit, dans les résultats HTML rendus, QUE ses propres
     * documents — un document du magasin 2 n'apparaît pas.
     */
    public function testLaRechercheEstCloisonneePourUnNonAdmin(): void
    {
        $magasinier = $this->creerUtilisateurJetable('recherche-cloisonnee', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $client = $this->creerClientJetable();
        $produitMagasin1 = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produitMagasin1, 10);
        $venteMagasin1 = $this->creerVenteDirecteJetable($client, $produitMagasin1, 2);

        $produitMagasin2 = $this->creerProduitJetable($this->magasin2);
        $this->approvisionnerJetable($produitMagasin2, 10);
        $venteMagasin2 = $this->creerVenteDirecteJetable($client, $produitMagasin2, 3);

        $crawler = $this->client->request('GET', '/ventes/recherche');
        self::assertResponseIsSuccessful();

        $texte = $crawler->filter('table')->text();
        self::assertStringContainsString(
            (string) $venteMagasin1->commande->getNumeroBonCommande(),
            $texte,
            'Le document du magasin du magasinier doit apparaître dans les résultats.',
        );
        self::assertStringNotContainsString(
            (string) $venteMagasin2->commande->getNumeroBonCommande(),
            $texte,
            'Le document hors périmètre ne doit PAS apparaître dans les résultats.',
        );
    }

    /**
     * Cloisonnement de l'accès direct au détail par ID (`detail()`) : un
     * non-admin qui accède directement (via l'URL) à une commande hors de
     * son périmètre reçoit un 404 (jamais 403, qui confirmerait l'existence
     * de la commande — docblock du contrôleur).
     */
    public function testLAccesDirectAuDetailParIdEstCloisonnePourUnNonAdmin(): void
    {
        $magasinier = $this->creerUtilisateurJetable('recherche-detail-cloisonne', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $client = $this->creerClientJetable();
        $produitMagasin2 = $this->creerProduitJetable($this->magasin2);
        $this->approvisionnerJetable($produitMagasin2, 10);
        $venteMagasin2 = $this->creerVenteDirecteJetable($client, $produitMagasin2, 3);

        $this->client->request('GET', '/ventes/recherche/'.$venteMagasin2->commande->getIdCommande());

        self::assertResponseStatusCodeSame(404, 'Une commande hors périmètre doit renvoyer 404, pas 403.');
    }

    /**
     * Piste d'audit réservée à l'administrateur (demande du porteur de
     * projet, 2026-08-27) — `Permission::CONSULTER_AUDIT` est ROLE_ADMIN
     * seul (`PermissionVoter::ROLES_PAR_PERMISSION`), désormais utilisée
     * pour gater la section « Piste d'audit » du détail d'un document de
     * vente : un magasinier/une secrétaire (qui ont pourtant accès à
     * l'écran de détail via `CONSULTER_DOCUMENTS_VENTE`) ne doivent PLUS
     * voir cette section ni son contenu, contrairement à l'administrateur.
     */
    public function testLaPisteDauditEstMasqueePourUnMagasinierEtUneSecretaireMaisVisiblePourLAdmin(): void
    {
        // Les 3 utilisateurs jetables sont créés (et flush()és) AVANT toute
        // activité qui écrit dans AuditLog — un `flush()` ultérieur sur
        // cette même EntityManager recalcule le changeset de TOUTES les
        // entités déjà managées, `AuditLog` inclus, ce qui déclenche un
        // UPDATE refusé (immuable en base, CLAUDE.md règle 6) si des
        // entités AuditLog sont déjà en identity map à ce moment-là.
        $secretaire = $this->creerUtilisateurJetable('recherche-audit-setup', ['ROLE_SECRETAIRE']);
        $secretaire->setMagasin($this->magasin1);
        $magasinier = $this->creerUtilisateurJetable('recherche-audit-nonadmin-magasinier', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $autreSecretaire = $this->creerUtilisateurJetable('recherche-audit-nonadmin-secretaire', ['ROLE_SECRETAIRE']);
        $autreSecretaire->setMagasin($this->magasin1);
        $admin = $this->creerUtilisateurJetable('recherche-audit-admin', ['ROLE_ADMIN']);
        $this->entityManager->flush();

        $this->client->loginUser($secretaire);

        $client = $this->creerClientJetable();
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 10);
        $vente = $this->creerVenteDirecteJetable($client, $produit, 3);
        $idCommande = $vente->commande->getIdCommande();

        $auditSql = $this->connection->fetchAllAssociative(
            "SELECT * FROM AuditLog WHERE Entite = 'Commande' AND IDEntite = ?",
            [(string) $idCommande],
        );
        self::assertCount(1, $auditSql, 'Précondition : au moins une entrée d\'audit doit exister sur cette commande.');

        foreach ([[$magasinier, 'magasinier'], [$autreSecretaire, 'secretaire']] as [$nonAdmin, $label]) {
            $this->client->loginUser($nonAdmin);

            $crawler = $this->client->request('GET', '/ventes/recherche/'.$idCommande);
            self::assertResponseIsSuccessful();
            self::assertStringNotContainsString('Piste d\'audit', $crawler->text(), sprintf('Un %s ne doit pas voir le titre de la section audit.', $label));
            self::assertSame(0, $crawler->filter('h2:contains("Piste d\'audit")')->count(), sprintf('Un %s ne doit pas voir la section audit dans le DOM.', $label));
        }

        $this->client->loginUser($admin);

        $crawlerAdmin = $this->client->request('GET', '/ventes/recherche/'.$idCommande);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Piste d\'audit', $crawlerAdmin->text(), 'L\'administrateur doit voir la section audit.');
        self::assertStringContainsString((string) $auditSql[0]['Utilisateur'], $crawlerAdmin->text(), 'Le contenu réel de l\'audit doit être affiché à l\'administrateur.');
    }

    /**
     * Demande du porteur de projet (2026-08-30) : Magasin/Type/État —
     * livraison/État — régularisation/Date de régularisation et la section
     * "Mouvements de stock" sont réservés à l'administrateur, même
     * permission que la Piste d'audit (`CONSULTER_AUDIT`). Le contrôleur
     * n'exécute même plus les requêtes `MouvementStock` pour un rôle non
     * admin (piège N+1 signalé par le porteur de projet, voir le docblock
     * de `RechercheVenteController::detail()`) — non testé directement ici
     * (pas d'infrastructure de comptage de requêtes dans ce fichier), mais
     * ce test couvre le résultat visible : rien de cette section n'apparaît
     * pour magasinier/secrétaire.
     */
    public function testLesChampsSensiblesEtLesMouvementsSontMasquesPourUnMagasinierEtUneSecretaireMaisVisiblesPourLAdmin(): void
    {
        $magasinier = $this->creerUtilisateurJetable('recherche-champs-magasinier', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $secretaire = $this->creerUtilisateurJetable('recherche-champs-secretaire', ['ROLE_SECRETAIRE']);
        $secretaire->setMagasin($this->magasin1);
        $admin = $this->creerUtilisateurJetable('recherche-champs-admin', ['ROLE_ADMIN']);
        $this->entityManager->flush();

        $this->client->loginUser($magasinier);

        $client = $this->creerClientJetable();
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 10);
        $vente = $this->creerVenteDirecteJetable($client, $produit, 3);
        $idCommande = $vente->commande->getIdCommande();

        foreach ([[$magasinier, 'magasinier'], [$secretaire, 'secretaire']] as [$nonAdmin, $label]) {
            $this->client->loginUser($nonAdmin);

            $crawler = $this->client->request('GET', '/ventes/recherche/'.$idCommande);
            self::assertResponseIsSuccessful();
            $texte = $crawler->text();

            self::assertStringNotContainsString('État — livraison', $texte, sprintf('Un %s ne doit pas voir le libellé "État — livraison".', $label));
            self::assertStringNotContainsString('État — régularisation', $texte, sprintf('Un %s ne doit pas voir le libellé "État — régularisation".', $label));
            self::assertStringNotContainsString('Date de régularisation', $texte, sprintf('Un %s ne doit pas voir le libellé "Date de régularisation".', $label));
            self::assertStringNotContainsString('Mouvements de stock', $texte, sprintf('Un %s ne doit pas voir la section Mouvements de stock.', $label));

            self::assertSame(0, $crawler->filter('.skh-summary__label:contains("Magasin")')->count(), sprintf('Un %s ne doit pas voir le champ Magasin.', $label));
            self::assertSame(0, $crawler->filter('.skh-summary__label:contains("Type")')->count(), sprintf('Un %s ne doit pas voir le champ Type.', $label));
        }

        $this->client->loginUser($admin);

        $crawlerAdmin = $this->client->request('GET', '/ventes/recherche/'.$idCommande);
        self::assertResponseIsSuccessful();
        $texteAdmin = $crawlerAdmin->text();

        self::assertStringContainsString('État — livraison', $texteAdmin, 'L\'administrateur doit voir "État — livraison".');
        self::assertStringContainsString('État — régularisation', $texteAdmin, 'L\'administrateur doit voir "État — régularisation".');
        self::assertStringContainsString('Mouvements de stock', $texteAdmin, 'L\'administrateur doit voir la section Mouvements de stock.');
        self::assertGreaterThan(0, $crawlerAdmin->filter('.skh-summary__label:contains("Magasin")')->count(), 'L\'administrateur doit voir le champ Magasin.');
    }

    /**
     * Parcours nominal bout en bout : un document de vente directe (Cas 3,
     * VD) réel est créé via `ValiderVenteDirecteUseCase::execute()` —
     *   1. `GET /ventes/recherche` avec un filtre (n° de BC) qui doit le
     *      trouver → le résultat HTML contient le bon numéro de BC ET les
     *      DEUX axes d'état corrects, affichés distinctement
     *      (`TOTALEMENT_LIVREE` et `REGULARISEE`, jamais fusionnés) ;
     *   2. `GET /ventes/recherche/{id}` sur ce document → le HTML contient
     *      les lignes de commande, le BL lié et ses lignes, au moins un
     *      mouvement de stock, au moins une entrée d'audit — comparés à la
     *      VÉRITÉ TERRAIN en SQL direct (mêmes valeurs).
     */
    public function testLeParcoursNominalDeRechercheEtDeDetailReproduitLaVeriteTerrainSql(): void
    {
        // ROLE_ADMIN (pas SECRETAIRE) : la piste d'audit assertée plus bas
        // est désormais réservée à l'administrateur (demande du porteur de
        // projet, 2026-08-27, `Permission::CONSULTER_AUDIT`) — voir
        // testLaPisteDauditEstMasqueePourUnNonAdministrateur() pour la
        // preuve du masquage côté non-admin.
        $admin = $this->creerUtilisateurJetable('recherche-nominal', ['ROLE_ADMIN']);
        $this->client->loginUser($admin);

        $client = $this->creerClientJetable();
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 30);
        $vente = $this->creerVenteDirecteJetable($client, $produit, 7);

        $commande = $vente->commande;
        $bonLivraison = $vente->bonLivraison;
        $numeroBonCommande = (string) $commande->getNumeroBonCommande();

        // --- (1) Recherche, filtrée par le numéro de BC auto-généré. ---
        $crawlerListe = $this->client->request('GET', '/ventes/recherche', [
            'numero_bon_commande' => $numeroBonCommande,
        ]);
        self::assertResponseIsSuccessful();

        $texteListe = $crawlerListe->filter('table')->text();
        self::assertStringContainsString($numeroBonCommande, $texteListe, 'Le résultat filtré doit contenir le numéro de BC du document créé.');
        self::assertStringContainsString('TOTALEMENT_LIVREE', $texteListe, 'Axe LIVRAISON attendu pour une vente directe (toujours totalement livrée dès sa création).');
        self::assertStringContainsString('REGULARISEE', $texteListe, 'Axe RÉGULARISATION attendu pour une vente directe (auto-régularisée immédiatement).');

        // Les deux axes sont bien affichés séparément (pas fusionnés en une
        // seule case/valeur) : recherche des deux libellés distincts, chacun
        // dans sa propre colonne du tableau.
        $ligneResultat = $crawlerListe->filter('table tbody tr')->first();
        $cellules = $ligneResultat->filter('td');
        self::assertGreaterThanOrEqual(7, $cellules->count(), 'La ligne de résultat doit comporter au moins les 7 colonnes attendues (BC, date, client, magasin, type, livraison, régularisation).');
        self::assertSame('TOTALEMENT_LIVREE', trim($cellules->eq(5)->text()), 'Colonne "Livraison" : valeur exacte, distincte de la colonne régularisation.');
        self::assertSame('REGULARISEE', trim($cellules->eq(6)->text()), 'Colonne "Régularisation" : valeur exacte, distincte de la colonne livraison.');

        // --- Vérité terrain SQL, préparée avant la comparaison au détail. ---
        $ligneCdeSql = $this->connection->fetchAllAssociative(
            'SELECT * FROM LigneCde WHERE IDCommande = ?',
            [$commande->getIdCommande()],
        );
        self::assertCount(1, $ligneCdeSql);

        $ligneBLSql = $this->connection->fetchAllAssociative(
            'SELECT * FROM LigneBL WHERE IDBonLivraison = ?',
            [$bonLivraison->getIdBonLivraison()],
        );
        self::assertCount(1, $ligneBLSql);

        $mouvementsSql = $this->connection->fetchAllAssociative(
            'SELECT * FROM MouvementStock WHERE TypeDocumentSource = ? AND IDDocumentSource = ?',
            ['BON_LIVRAISON', $bonLivraison->getIdBonLivraison()],
        );
        self::assertCount(1, $mouvementsSql, 'Précondition : un mouvement LIVRAISON attendu pour cette ligne de BL.');

        $auditCommandeSql = $this->connection->fetchAllAssociative(
            "SELECT * FROM AuditLog WHERE Entite = 'Commande' AND IDEntite = ?",
            [(string) $commande->getIdCommande()],
        );
        $auditBLSql = $this->connection->fetchAllAssociative(
            "SELECT * FROM AuditLog WHERE Entite = 'BonLivraison' AND IDEntite = ?",
            [(string) $bonLivraison->getIdBonLivraison()],
        );
        self::assertCount(1, $auditCommandeSql, 'Précondition : un audit CREATION attendu sur la Commande.');
        self::assertCount(1, $auditBLSql, 'Précondition : un audit CREATION attendu sur le BonLivraison.');

        // --- (2) Détail du document, comparé à la vérité terrain SQL. ---
        $crawlerDetail = $this->client->request('GET', '/ventes/recherche/'.$commande->getIdCommande());
        self::assertResponseIsSuccessful();
        $texteDetail = $crawlerDetail->text();

        self::assertStringContainsString($numeroBonCommande, $texteDetail);
        self::assertStringContainsString('TOTALEMENT_LIVREE', $texteDetail);
        self::assertStringContainsString('REGULARISEE', $texteDetail);

        // Ligne de commande : référence produit + quantité, comparées au SQL.
        self::assertStringContainsString((string) $produit->getReference(), $texteDetail, 'La ligne de commande doit afficher la référence du produit.');
        self::assertStringContainsString((string) $ligneCdeSql[0]['Quantité'], $texteDetail, 'La quantité de la ligne de commande doit correspondre à la vérité terrain SQL.');

        // BL lié et ses lignes.
        self::assertStringContainsString((string) $bonLivraison->getNumBonLivraison(), $texteDetail, 'Le numéro du BL lié doit être affiché.');
        self::assertStringContainsString((string) $ligneBLSql[0]['Quantité'], $texteDetail, 'La quantité de la ligne de BL doit correspondre à la vérité terrain SQL.');

        // Au moins un mouvement de stock, valeurs comparées au SQL — le
        // template n'affiche pas `TypeMouvement`, seulement `Sens`/
        // `Quantité`/`StockAvant`/`StockApres`.
        self::assertSame('S', (string) $mouvementsSql[0]['Sens'], 'Précondition : le mouvement de livraison doit être en sortie (Sens=S).');
        self::assertStringContainsString((string) $mouvementsSql[0]['StockAvant'], $texteDetail, 'StockAvant du mouvement doit correspondre à la vérité terrain SQL.');
        self::assertStringContainsString((string) $mouvementsSql[0]['StockAprès'], $texteDetail, 'StockAprès du mouvement doit correspondre à la vérité terrain SQL.');

        // Au moins une entrée d'audit — les deux CREATION (Commande + BL)
        // sont fusionnées chronologiquement dans la même piste. Les
        // libellés de l'enum `Action` (`CREATION`) sont affichés tels
        // quels par le template (`{{ auditLog.action }}`).
        self::assertStringContainsString('CREATION', $texteDetail, 'Au moins une entrée d\'audit CREATION doit apparaître dans la piste fusionnée.');
        self::assertStringContainsString((string) $auditCommandeSql[0]['Utilisateur'], $texteDetail, 'L\'utilisateur ayant saisi doit correspondre à la vérité terrain SQL.');
    }

    /**
     * Trou de couverture identifié en revue de la Tâche 4 : le contrôleur
     * documente explicitement (`RechercheVenteController::detail()`,
     * lignes 131-134/176-189/200) qu'une commande Cas 1 (`ALC`) peut avoir
     * PLUSIEURS `BonLivraison` liés, gérés par une boucle
     * `foreach ($bonsLivraison as $bonLivraison)` ET par une fusion
     * chronologique multi-source de la piste d'audit (`usort` regroupant les
     * audits de la Commande ET de TOUS les BL liés) — aucun test HTTP de ce
     * sous-lot n'exerçait ce cas (seul le mono-BL, VD, l'était).
     *
     * Patron : une `Commande` Cas 1 (`ALC`) est créée via
     * `CreerCommandeUseCase` avec une quantité commandée suffisante pour
     * deux livraisons partielles successives, chacune validée via
     * `ValiderBonLivraisonUseCase` sur la MÊME commande — même patron de
     * fixtures que `CommandeRepositoryRechercheTest::creerCommandeJetable()`/
     * `validerBLJetable()`. Le détail HTTP est ensuite comparé à la vérité
     * terrain SQL : deux `BonLivraison` liés, les DEUX numéros de BL
     * distincts affichés dans le HTML, et la piste d'audit affichée
     * contenant bien des entrées provenant des DEUX BL (pas seulement du
     * premier) — même patron de comparaison HTML-vs-SQL que le test nominal
     * ci-dessus.
     */
    public function testLeDetailAffichePlusieursBonsDeLivraisonEtLeurPisteDauditFusionnee(): void
    {
        // ROLE_ADMIN (pas SECRETAIRE) : la piste d'audit assertée plus bas
        // est désormais réservée à l'administrateur (demande du porteur de
        // projet, 2026-08-27, `Permission::CONSULTER_AUDIT`).
        $admin = $this->creerUtilisateurJetable('recherche-multi-bl', ['ROLE_ADMIN']);
        $this->client->loginUser($admin);

        $client = $this->creerClientJetable();
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 30);

        // Commande Cas 1 (ALC) : quantité commandée = 10, suffisante pour
        // deux livraisons partielles successives (4 puis 6).
        $commande = $this->creerCommandeAlcJetable($client, $produit, 10);

        $numeroBonLivraison1 = 'BL-T4-RCH-MULTI-1-'.substr(uniqid(), -8).'-'.$this->compteur++;
        $numeroBonLivraison2 = 'BL-T4-RCH-MULTI-2-'.substr(uniqid(), -8).'-'.$this->compteur++;
        $bonLivraison1 = $this->validerBLJetable($commande, $numeroBonLivraison1, [$produit->getIdProduit() => 4]);
        $bonLivraison2 = $this->validerBLJetable($commande, $numeroBonLivraison2, [$produit->getIdProduit() => 6]);

        // --- Vérité terrain SQL : deux BonLivraison liés à la commande. ---
        $bonsLivraisonSql = $this->connection->fetchAllAssociative(
            'SELECT * FROM BonLivraison WHERE IDCommande = ? ORDER BY IDBonLivraison ASC',
            [$commande->getIdCommande()],
        );
        self::assertCount(2, $bonsLivraisonSql, 'Précondition : deux BonLivraison doivent être liés à la commande Cas 1.');

        $auditCommandeSql = $this->connection->fetchAllAssociative(
            "SELECT * FROM AuditLog WHERE Entite = 'Commande' AND IDEntite = ?",
            [(string) $commande->getIdCommande()],
        );
        $auditBL1Sql = $this->connection->fetchAllAssociative(
            "SELECT * FROM AuditLog WHERE Entite = 'BonLivraison' AND IDEntite = ?",
            [(string) $bonLivraison1->getIdBonLivraison()],
        );
        $auditBL2Sql = $this->connection->fetchAllAssociative(
            "SELECT * FROM AuditLog WHERE Entite = 'BonLivraison' AND IDEntite = ?",
            [(string) $bonLivraison2->getIdBonLivraison()],
        );
        self::assertCount(1, $auditCommandeSql, 'Précondition : un audit CREATION attendu sur la Commande.');
        self::assertCount(1, $auditBL1Sql, 'Précondition : un audit CREATION attendu sur le premier BL.');
        self::assertCount(1, $auditBL2Sql, 'Précondition : un audit CREATION attendu sur le second BL.');

        // --- Détail HTTP, comparé à la vérité terrain SQL. ---
        $crawlerDetail = $this->client->request('GET', '/ventes/recherche/'.$commande->getIdCommande());
        self::assertResponseIsSuccessful();
        $texteDetail = $crawlerDetail->text();

        // Les DEUX numéros de BL distincts doivent apparaître (boucle
        // `{% for blAvecDetails in blsAvecDetails %}`, pas seulement le
        // premier tour).
        self::assertStringContainsString($numeroBonLivraison1, $texteDetail, 'Le numéro du PREMIER BL lié doit être affiché.');
        self::assertStringContainsString($numeroBonLivraison2, $texteDetail, 'Le numéro du SECOND BL lié doit être affiché.');

        // La piste d'audit fusionnée doit contenir une entrée CREATION pour
        // la Commande ET pour CHACUN des deux BL (3 au total) — preuve de la
        // fusion chronologique multi-source (`usort` sur les audits de la
        // Commande + de TOUS les BL liés), pas d'un simple `foreach` qui
        // n'afficherait que le dernier BL traité.
        self::assertSame(3, substr_count($texteDetail, 'CREATION'), 'La piste d\'audit fusionnée doit contenir 3 entrées CREATION : Commande + PREMIER BL + SECOND BL.');

        // Les horodatages exacts des deux audits BL, distincts en base,
        // doivent chacun être retrouvés dans le rendu — preuve que les DEUX
        // sous-listes (pas seulement celle du premier BL) ont bien été
        // concaténées puis triées avant affichage.
        $dateAuditBL1 = (new \DateTimeImmutable((string) $auditBL1Sql[0]['DateAction']))->format('d/m/Y H:i:s');
        $dateAuditBL2 = (new \DateTimeImmutable((string) $auditBL2Sql[0]['DateAction']))->format('d/m/Y H:i:s');
        self::assertStringContainsString($dateAuditBL1, $texteDetail, 'L\'horodatage de l\'audit du PREMIER BL doit apparaître dans la piste fusionnée.');
        self::assertStringContainsString($dateAuditBL2, $texteDetail, 'L\'horodatage de l\'audit du SECOND BL doit apparaître dans la piste fusionnée.');
    }

    /**
     * Fix C-1 (revue finale whole-branch, sous-lot ⑤) — scénario central du
     * finding : un BL validé est ensuite MODIFIÉ
     * (`ModifierAnnulerBonLivraisonUseCase`, sous-lot ④, T13) — l'ancien
     * `BonLivraison` est supprimé PHYSIQUEMENT et un NOUVEAU est recréé avec
     * un NOUVEL `IDBonLivraison` (même `NumBonLivraison`, RG-VTE-30).
     *
     * AVANT ce fix, `detail()` ne cherchait les mouvements/audit que par
     * `IDBonLivraison` ACTUEL : le mouvement `ANNULATION_LIVRAISON` (restockage
     * de l'ancienne livraison) et l'audit `SUPPRESSION` (snapshot de l'ancien
     * document, motif « Modification BL validé — recréation ») — tous deux
     * rattachés à l'ANCIEN `IDBonLivraison`, disparu — n'apparaissaient donc
     * JAMAIS dans le détail. Preuve que la reconstitution par NUMÉRO
     * fonctionne : ces deux traces, qui n'existent QUE si la recherche par
     * `NumDocumentSource`/`NumDocument` a bien été fusionnée avec la
     * recherche par ID, doivent apparaître dans le HTML rendu.
     */
    public function testLeDetailReconstitueLHistoriqueDunBonDeLivraisonModifie(): void
    {
        // ROLE_ADMIN (pas SECRETAIRE) : la piste d'audit assertée plus bas
        // (SUPPRESSION, motif) est désormais réservée à l'administrateur
        // (demande du porteur de projet, 2026-08-27,
        // `Permission::CONSULTER_AUDIT`).
        $admin = $this->creerUtilisateurJetable('recherche-bl-modifie', ['ROLE_ADMIN']);
        $this->client->loginUser($admin);

        $client = $this->creerClientJetable();
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 30);

        $commande = $this->creerCommandeAlcJetable($client, $produit, 20);

        $numBonLivraison = 'BL-T5-RCH-MOD-'.substr(uniqid(), -8).'-'.$this->compteur++;
        $bonLivraisonOrigine = $this->validerBLJetable($commande, $numBonLivraison, [$produit->getIdProduit() => 15]);
        $ancienIdBonLivraison = $bonLivraisonOrigine->getIdBonLivraison();

        $nouvellesValeurs = new ValiderBonLivraisonCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idCommande: $commande->getIdCommande(),
            numBonLivraison: $numBonLivraison,
            lignes: [new LigneBonLivraisonCommande(idProduit: (string) $produit->getIdProduit(), quantite: '8')],
        );
        $resultatModification = $this->modifierAnnulerBonLivraisonUseCase->execute($bonLivraisonOrigine, $nouvellesValeurs, 'testeur.uc-m4-08-t5');
        $nouveauBonLivraison = $resultatModification->nouveauBonLivraison;
        self::assertNotNull($nouveauBonLivraison, 'Précondition : la recréation (T13) doit avoir eu lieu.');
        $nouvelIdBonLivraison = $nouveauBonLivraison->getIdBonLivraison();
        self::assertNotSame($ancienIdBonLivraison, $nouvelIdBonLivraison, 'Précondition : le nouveau BL doit porter un IDENTIFIANT différent (pas un UPDATE).');

        // --- Vérité terrain SQL : les traces de l'ANCIENNE incarnation. ---
        $ancienBlEnBaseEncore = $this->connection->fetchAssociative('SELECT IDBonLivraison FROM BonLivraison WHERE IDBonLivraison = ?', [$ancienIdBonLivraison]);
        self::assertFalse($ancienBlEnBaseEncore, 'Précondition : l\'ancien BL doit avoir été physiquement supprimé.');

        $mouvementAnnulationSql = $this->connection->fetchAllAssociative(
            'SELECT * FROM MouvementStock WHERE TypeMouvement = ? AND IDDocumentSource = ? AND NumDocumentSource = ?',
            ['ANNULATION_LIVRAISON', $ancienIdBonLivraison, $numBonLivraison],
        );
        self::assertCount(1, $mouvementAnnulationSql, 'Précondition : un mouvement ANNULATION_LIVRAISON, rattaché à l\'ANCIEN IDBonLivraison, doit exister.');

        $auditSuppressionSql = $this->connection->fetchAllAssociative(
            "SELECT * FROM AuditLog WHERE Entite = 'BonLivraison' AND IDEntite = ? AND Action = 'SUPPRESSION'",
            [(string) $ancienIdBonLivraison],
        );
        self::assertCount(1, $auditSuppressionSql, 'Précondition : un audit SUPPRESSION, rattaché à l\'ANCIEN IDBonLivraison, doit exister.');
        self::assertSame('Modification BL validé — recréation', $auditSuppressionSql[0]['Motif']);

        // --- Détail HTTP : reconstitution par NUMÉRO, pas seulement par ID actuel. ---
        $crawlerDetail = $this->client->request('GET', '/ventes/recherche/'.$commande->getIdCommande());
        self::assertResponseIsSuccessful();
        $texteDetail = $crawlerDetail->text();

        self::assertStringContainsString('ANNULATION_LIVRAISON', $texteDetail, 'Le mouvement de restockage de l\'ANCIENNE incarnation du BL doit apparaître (colonne Type, fix m-5).');
        self::assertStringContainsString('SUPPRESSION', $texteDetail, 'L\'audit SUPPRESSION de l\'ANCIENNE incarnation du BL doit apparaître.');
        self::assertStringContainsString('Modification BL validé — recréation', $texteDetail, 'Le motif exact de l\'audit SUPPRESSION doit être affiché.');

        // Les mouvements des DEUX incarnations (ancienne ANNULATION_LIVRAISON
        // + nouvelle LIVRAISON) doivent apparaître, rattachés au MÊME numéro
        // de BL affiché une seule fois (le BL survivant).
        self::assertStringContainsString($numBonLivraison, $texteDetail);
        self::assertStringContainsString('LIVRAISON', $texteDetail);
    }

    /**
     * Fix C-1 (revue finale whole-branch, sous-lot ⑤) — cas T14 : un BL
     * validé est ANNULÉ PUREMENT (pas de recréation, `$nouvellesValeurs =
     * null`). Aucun `BonLivraison` ne survit pour cette commande : la boucle
     * `foreach ($bonsLivraison as ...)` de `detail()` ne peut rien itérer.
     *
     * Preuve que le secours par `AuditLogRepository::trouverNumerosBonLivraisonSupprimesPourCommande()`
     * (requête sur `AuditLog.AnciennesValeurs`) retrouve l'audit SUPPRESSION
     * malgré l'absence totale de document survivant — `Commande.RefBonLivraison`
     * (suggestion initiale du brief de revue) est ici VÉRIFIÉ `null` après
     * l'annulation (fix I-4, sous-lot ④ : il ne conserve le numéro du BL
     * annulé QUE s'il en reste un autre plus ancien ; ici c'était le SEUL
     * BL de la commande, donc `RefBonLivraison` est remis à `null` — la
     * preuve même que ce champ était insuffisant pour ce cas précis, cf.
     * docblock de la méthode du repository).
     */
    public function testLeDetailReconstitueLHistoriqueDunBonDeLivraisonEntierementAnnule(): void
    {
        // ROLE_ADMIN (pas SECRETAIRE) : la piste d'audit assertée plus bas
        // (SUPPRESSION, motif) est désormais réservée à l'administrateur
        // (demande du porteur de projet, 2026-08-27,
        // `Permission::CONSULTER_AUDIT`).
        $admin = $this->creerUtilisateurJetable('recherche-bl-annule', ['ROLE_ADMIN']);
        $this->client->loginUser($admin);

        $client = $this->creerClientJetable();
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 30);

        $commande = $this->creerCommandeAlcJetable($client, $produit, 20);

        $numBonLivraison = 'BL-T5-RCH-ANN-'.substr(uniqid(), -8).'-'.$this->compteur++;
        $bonLivraisonOrigine = $this->validerBLJetable($commande, $numBonLivraison, [$produit->getIdProduit() => 15]);

        $this->modifierAnnulerBonLivraisonUseCase->execute($bonLivraisonOrigine, null, 'testeur.uc-m4-08-t5');

        // --- Vérité terrain SQL. ---
        $bonsLivraisonRestants = $this->connection->fetchAllAssociative('SELECT * FROM BonLivraison WHERE IDCommande = ?', [$commande->getIdCommande()]);
        self::assertCount(0, $bonsLivraisonRestants, 'Précondition : aucun BL ne doit survivre après une annulation pure (T14).');

        // Preuve que RefBonLivraison, la piste suggérée par le brief de
        // revue, est bien insuffisante ici (fix I-4, sous-lot ④) : c'est
        // PARCE QUE ce champ est nul que la solution retenue s'appuie sur
        // AuditLog.AnciennesValeurs à la place.
        $commandeEnBase = $this->connection->fetchAssociative('SELECT RefBonLivraison FROM Commande WHERE IDCommande = ?', [$commande->getIdCommande()]);
        self::assertNull($commandeEnBase['RefBonLivraison'], 'Précondition (fix I-4, sous-lot ④) : RefBonLivraison est remis à null, seul BL de la commande annulé — la reconstitution NE PEUT PAS s\'appuyer sur ce champ ici.');

        $auditSuppressionSql = $this->connection->fetchAllAssociative(
            "SELECT * FROM AuditLog WHERE Entite = 'BonLivraison' AND NumDocument = ? AND Action = 'SUPPRESSION'",
            [$numBonLivraison],
        );
        self::assertCount(1, $auditSuppressionSql, 'Précondition : un audit SUPPRESSION doit exister pour ce numéro de BL.');

        // --- Détail HTTP. ---
        $crawlerDetail = $this->client->request('GET', '/ventes/recherche/'.$commande->getIdCommande());
        self::assertResponseIsSuccessful();
        $texteDetail = $crawlerDetail->text();

        self::assertStringContainsString($numBonLivraison, $texteDetail, 'Le numéro du BL entièrement annulé doit apparaître (reconstitué via AuditLog.AnciennesValeurs, PAS RefBonLivraison qui est null).');
        self::assertStringContainsString('SUPPRESSION', $texteDetail, 'L\'audit SUPPRESSION du BL entièrement annulé doit apparaître malgré l\'absence de document survivant.');
        self::assertStringContainsString('Annulation BL validé', $texteDetail, 'Le motif exact de l\'audit SUPPRESSION (T14) doit être affiché.');
        self::assertStringContainsString('ANNULATION_LIVRAISON', $texteDetail, 'Le mouvement de restockage doit apparaître malgré l\'absence de document survivant.');
    }

    private function creerClientJetable(): Client
    {
        $client = new Client();
        $client->setNom('Client HTTP UC-M4-08 T4 '.substr(uniqid(), -8));
        $this->entityManager->persist($client);
        $this->entityManager->flush();

        return $client;
    }

    private function creerProduitJetable(Magasin $magasin): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('T4RCH%s%02d', substr(uniqid(), -8), $this->compteur++),
            libelle: 'Produit HTTP UC-M4-08 T4',
            description: null,
            idMagasin: $magasin->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.uc-m4-08-t4')->produit;
    }

    private function approvisionnerJetable(Produit $produit, int $quantite): void
    {
        $commande = new SaisirEntreeStockCommande(
            idMagasin: (string) $produit->getMagasin()?->getIdMagasin(),
            idFournisseur: $this->fournisseur->getIdFournisseur(),
            refLivraison: 'APP-T4-RCH-'.substr(uniqid(), -8).'-'.$this->compteur++,
            dateAppro: new \DateTimeImmutable('2026-01-01'),
            lignes: [new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        $this->saisirEntreeStockUseCase->execute($commande, 'testeur.uc-m4-08-t4');
    }

    /**
     * Vente directe réelle (Cas 3, VD) — patron imposé par le brief :
     * appelle directement `ValiderVenteDirecteUseCase::execute()` plutôt que
     * de construire les entités à la main. Toujours TOTALEMENT_LIVREE
     * (les lignes de BC sont recopiées des lignes livrées) ET REGULARISEE
     * (RG-VTE-06), dès sa création.
     */
    private function creerVenteDirecteJetable(Client $client, Produit $produit, int $quantite): \App\Application\Result\ValiderVenteDirecteResultat
    {
        $numBonLivraison = 'BL-T4-RCH-'.substr(uniqid(), -8).'-'.$this->compteur++;
        $donnees = new ValiderVenteDirecteCommande(
            numFacture: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idClient: $client->getIdClient(),
            commun: false,
            numBonLivraison: $numBonLivraison,
            lignes: [new LigneVenteDirecteCommande(idProduit: (string) $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        return $this->validerVenteDirecteUseCase->execute($donnees, 'testeur.uc-m4-08-t4');
    }

    /**
     * Commande Cas 1 (`ALC`) réelle, via `CreerCommandeUseCase::execute()` —
     * même patron que `CommandeRepositoryRechercheTest::creerCommandeJetable()`.
     * Contrairement à `creerVenteDirecteJetable()` (Cas 3, VD, un seul BL
     * toujours totalement livré dès la création), une commande `ALC` accepte
     * des livraisons multiples ultérieures via `validerBLJetable()`.
     */
    private function creerCommandeAlcJetable(Client $client, Produit $produit, int $quantite): Commande
    {
        $donnees = new CreerCommandeCommande(
            idClient: $client->getIdClient(),
            idMagasin: null,
            commun: false,
            dateCommande: new \DateTimeImmutable('2026-01-15'),
            numeroBonCommande: 'BC-T4-RCH-'.substr(uniqid(), -8).'-'.$this->compteur++,
            lignes: [new LigneCommandeCommande(idProduit: $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        return $this->creerCommandeUseCase->execute($donnees, 'testeur.uc-m4-08-t4')->commande;
    }

    /**
     * Livraison partielle d'une commande Cas 1 (`ALC`) déjà créée, via
     * `ValiderBonLivraisonUseCase::execute()` — même patron que
     * `CommandeRepositoryRechercheTest::validerBLJetable()`. Appelable
     * plusieurs fois sur la MÊME commande pour reproduire le cas multi-BL.
     *
     * @param array<string, int> $quantitesParIdProduit
     */
    private function validerBLJetable(Commande $commande, string $numBonLivraison, array $quantitesParIdProduit): \App\Domain\Entity\BonLivraison
    {
        $lignes = [];
        foreach ($quantitesParIdProduit as $idProduit => $quantite) {
            $lignes[] = new LigneBonLivraisonCommande(idProduit: (string) $idProduit, quantite: (string) $quantite);
        }

        $donnees = new ValiderBonLivraisonCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idCommande: $commande->getIdCommande(),
            numBonLivraison: $numBonLivraison,
            lignes: $lignes,
        );

        return $this->validerBonLivraisonUseCase->execute($commande, $donnees, 'testeur.uc-m4-08-t4')->bonLivraison;
    }

    /**
     * @param list<string> $roles
     */
    private function creerUtilisateurJetable(string $prefixe, array $roles): User
    {
        $utilisateur = new User();
        $utilisateur->setEmail(sprintf('t4rch.%s.%s@t.test', $prefixe, substr(uniqid(), -8)));
        $utilisateur->setRoles($roles);
        $utilisateur->setPassword($this->passwordHasher->hashPassword($utilisateur, self::MOT_DE_PASSE));
        $utilisateur->setFirstConnexion(false);

        $this->entityManager->persist($utilisateur);
        $this->entityManager->flush();

        self::assertNotNull($utilisateur->getId(), 'Précondition : l\'utilisateur jetable doit avoir été réellement persisté.');

        return $utilisateur;
    }
}
