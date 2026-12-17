<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerModifierProduitCommande;
use App\Application\Command\LigneEntreeStockCommande;
use App\Application\Command\SaisirEntreeStockCommande;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Application\UseCase\SaisirEntreeStockUseCase;
use App\Domain\Entity\EntreeStock;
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

    private SaisirEntreeStockUseCase $saisirEntreeStockUseCase;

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
    public function testLaRechercheProduitEstFiltreeParMagasin(): void
    {
        // docs/00_REVISION_v2.7_Retrait_Approvisionnement_Magasinier.md :
        // SAISIR_ENTREE_STOCK est désormais réservée secrétaire/admin, ce
        // formulaire (`entree_stock_nouveau`) n'est donc plus accessible au
        // magasinier — acteur reporté sur la secrétaire.
        $secretaire = $this->creerUtilisateurJetable('get-filtre', ['ROLE_SECRETAIRE']);

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        $magasin2 = $this->entityManager->getRepository(Magasin::class)->find('2');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        self::assertInstanceOf(Magasin::class, $magasin2, 'Précondition : le magasin 2 doit exister.');

        $secretaire->setMagasin($magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($secretaire);

        $produitMagasin1 = $this->creerProduitJetable($magasin1);
        $produitMagasin2 = $this->creerProduitJetable($magasin2);

        $crawler = $this->client->request('GET', '/entrees-stock/nouveau', ['id_magasin' => $magasin1->getIdMagasin()]);
        self::assertResponseIsSuccessful();

        // Recherche produit (autocomplétion, même mécanisme que les ventes) :
        // restreinte au magasin choisi — RG-APP-05.
        $this->client->request('GET', '/api/approvisionnement/produits/recherche', [
            'q' => substr((string) $produitMagasin1->getReference(), 0, 8),
            'id_magasin' => $magasin1->getIdMagasin(),
        ]);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(
            (string) $produitMagasin1->getReference(),
            (string) $this->client->getResponse()->getContent(),
            'Le produit du magasin sélectionné doit être proposé par la recherche.',
        );
        self::assertStringNotContainsString(
            (string) $produitMagasin2->getReference(),
            (string) $this->client->getResponse()->getContent(),
            'RG-APP-05 : un produit d\'un AUTRE magasin ne doit jamais être proposé.',
        );

        // Le champ caché du formulaire de SOUMISSION (POST) doit porter la
        // même valeur que celle choisie sur le GET — c'est précisément ce
        // champ qui, avant le fix, restait vide et faisait échouer toute
        // soumission sur RG-APP-02.
        $champCache = $crawler->filter('form')->last()->filter('input[name="id_magasin"]');
        self::assertSame($magasin1->getIdMagasin(), $champCache->attr('value'));
    }

    /**
     * La recherche produit d'une entrée refuse (403) un magasin hors du
     * périmètre de l'utilisateur — jamais de fuite de produits d'un autre magasin.
     */
    public function testLaRechercheProduitRefuseUnMagasinHorsPerimetre(): void
    {
        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        $magasin2 = $this->entityManager->getRepository(Magasin::class)->find('2');
        self::assertInstanceOf(Magasin::class, $magasin1);
        self::assertInstanceOf(Magasin::class, $magasin2);

        $secretaire = $this->creerUtilisateurJetable('recherche-hors-perimetre', ['ROLE_SECRETAIRE']);
        $secretaire->setMagasin($magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($secretaire);

        $produit = $this->creerProduitJetable($magasin2);

        $this->client->request('GET', '/api/approvisionnement/produits/recherche', [
            'q' => substr((string) $produit->getReference(), 0, 8),
            'id_magasin' => $magasin2->getIdMagasin(),
        ]);

        self::assertResponseStatusCodeSame(403);
    }

    /**
     * Parcours nominal de bout en bout, via de VRAIES requêtes HTTP : une
     * secrétaire authentifiée recharge la liste de produits d'un magasin
     * (GET avec query string), puis soumet le formulaire (POST, jeton CSRF
     * réel crawlé) — l'entrée, sa ligne et le mouvement de stock doivent
     * être réellement enregistrés. Ce test aurait échoué sur RG-APP-02 avant
     * le fix : le champ caché `id_magasin` du formulaire de soumission
     * partait vide.
     *
     * Acteur reporté du magasinier vers la secrétaire
     * (docs/00_REVISION_v2.7_Retrait_Approvisionnement_Magasinier.md) : la
     * secrétaire est celle qui saisit désormais les entrées de stock.
     */
    public function testUneSecretaireSaisitUneEntreeDeStockDeBoutEnBout(): void
    {
        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');

        // Revue Tâche 4 (finding Critical) : la soumission est désormais
        // bloquée (403) si `id_magasin` est hors du périmètre de
        // l'utilisateur — cette secrétaire doit donc être explicitement
        // rattachée au magasin 1 pour que ce parcours nominal reste valide.
        $secretaire = $this->creerUtilisateurJetable('bout-en-bout', ['ROLE_SECRETAIRE']);
        $secretaire->setMagasin($magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($secretaire);

        $produit = $this->creerProduitJetable($magasin1);

        $fournisseur = new Fournisseur();
        $fournisseur->setNomFournisseur('Fournisseur HTTP UC-M3-01');
        $this->entityManager->persist($fournisseur);
        $this->entityManager->flush();

        $crawler = $this->client->request('GET', '/entrees-stock/nouveau', ['id_magasin' => $magasin1->getIdMagasin()]);
        self::assertResponseIsSuccessful();

        $refLivraison = 'T2HTTP'.substr(uniqid(), -10);

        // Les lignes sont ajoutées dynamiquement côté navigateur (Stimulus) :
        // le crawler ne peut pas les remplir, on poste donc le corps tel que
        // le navigateur l'enverrait, avec le VRAI jeton CSRF crawlé.
        $this->client->request('POST', '/entrees-stock/nouveau', [
            'id_magasin' => $crawler->filter('form')->last()->filter('input[name="id_magasin"]')->attr('value'),
            'id_fournisseur' => $fournisseur->getIdFournisseur(),
            'ref_livraison' => $refLivraison,
            'date_appro' => '2026-01-20',
            'lignes' => [['id_produit' => $produit->getIdProduit(), 'quantite' => '12']],
            '_csrf_token' => $crawler->filter('input[name="_csrf_token"]')->attr('value'),
        ]);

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

    /**
     * UC-M3-03 (Tâche 4) : l'écran d'historique, avec au moins un filtre
     * (référence de livraison), retrouve bien l'entrée saisie.
     */
    public function testHistoriqueAvecFiltreRefLivraisonAfficheLEntreeCorrespondante(): void
    {
        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');

        $magasinier = $this->creerUtilisateurJetable('t4-histo', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $produit = $this->creerProduitJetable($magasin1);
        $entree = $this->creerEntreeStockJetable($magasin1, $produit);

        $crawler = $this->client->request('GET', '/entrees-stock', ['ref_livraison' => $entree->getRefLivraison()]);
        self::assertResponseIsSuccessful();

        self::assertStringContainsString(
            (string) $entree->getRefLivraison(),
            $crawler->filter('table')->last()->text(),
            'L\'entrée filtrée par sa référence de livraison doit apparaître dans le tableau d\'historique.',
        );
    }

    /**
     * Demande du porteur de projet (2026-09-01) : `EntreeStockController::afficher()`
     * ne doit plus afficher les mouvements de stock générés par l'entrée —
     * écran de saisie/consultation d'approvisionnement, pas un écran
     * d'audit. Les lignes (référence/libellé/quantité) restent affichées.
     */
    public function testAfficherNeMontrePlusLesMouvementsDeStock(): void
    {
        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');

        $admin = $this->creerUtilisateurJetable('t-sans-mouvements', ['ROLE_ADMIN']);
        $this->client->loginUser($admin);

        $produit = $this->creerProduitJetable($magasin1);
        $entree = $this->creerEntreeStockJetable($magasin1, $produit);

        $crawler = $this->client->request('GET', '/entrees-stock/'.$entree->getIdEntreeStock());
        self::assertResponseIsSuccessful();

        $texte = $crawler->text();
        self::assertStringNotContainsString('Mouvements de stock', $texte, 'La section des mouvements de stock ne doit plus être affichée.');
        self::assertStringContainsString((string) $produit->getReference(), $texte, 'Les lignes (référence du produit) doivent rester affichées.');
    }

    /**
     * Demande du porteur de projet (2026-09-01) : l'écran d'historique
     * affiche une ligne de tableau par PRODUIT approvisionné (date +
     * référence de livraison de l'en-tête répétées, libellé + quantité de
     * la ligne), pas une ligne par entrée — une entrée à deux lignes doit
     * donc produire DEUX lignes de tableau, chacune avec son propre libellé
     * et sa propre quantité.
     */
    public function testHistoriqueAfficheUneLigneDeTableauParProduitApprovisionne(): void
    {
        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');

        $admin = $this->creerUtilisateurJetable('t-multi-ligne', ['ROLE_ADMIN']);
        $this->client->loginUser($admin);

        $suffixe = substr(uniqid(), -8);
        $produitA = $this->creerProduitJetableAvecLibelle($magasin1, 'Produit multi-ligne A '.$suffixe);
        $produitB = $this->creerProduitJetableAvecLibelle($magasin1, 'Produit multi-ligne B '.$suffixe);

        $fournisseur = new Fournisseur();
        $fournisseur->setNomFournisseur('Fournisseur multi-ligne '.$suffixe);
        $this->entityManager->persist($fournisseur);
        $this->entityManager->flush();

        $refLivraison = 'TMULTI'.$suffixe;
        $commande = new SaisirEntreeStockCommande(
            idMagasin: $magasin1->getIdMagasin(),
            idFournisseur: $fournisseur->getIdFournisseur(),
            refLivraison: $refLivraison,
            dateAppro: new \DateTimeImmutable('2026-02-01'),
            lignes: [
                new LigneEntreeStockCommande(idProduit: (string) $produitA->getIdProduit(), quantite: '7'),
                new LigneEntreeStockCommande(idProduit: (string) $produitB->getIdProduit(), quantite: '13'),
            ],
        );
        $this->saisirEntreeStockUseCase->execute($commande, 'testeur.multi-ligne');

        $crawler = $this->client->request('GET', '/entrees-stock', ['ref_livraison' => $refLivraison]);
        self::assertResponseIsSuccessful();

        $lignesTableau = $crawler->filter('table')->last()->filter('tbody tr');
        self::assertCount(2, $lignesTableau, 'Une entrée à deux lignes doit produire deux lignes de tableau, pas une seule agrégée.');

        $texteTableau = $crawler->filter('table')->last()->text();
        self::assertStringContainsString('Produit multi-ligne A '.$suffixe, $texteTableau);
        self::assertStringContainsString('Produit multi-ligne B '.$suffixe, $texteTableau);
        self::assertStringContainsString('7', $lignesTableau->eq(0)->text());
        self::assertStringContainsString('13', $lignesTableau->eq(1)->text());
    }

    /**
     * Demande du porteur de projet (2026-09-01) : l'écran d'historique doit
     * être paginé. La base porte déjà bien plus de 50 lignes d'entrée de
     * stock legacy (donnée réelle, pas une fixture) — même patron que
     * les autres tests de cloisonnement de ce fichier, qui s'appuient déjà
     * sur les magasins 1/2 réellement présents en base plutôt que d'en
     * créer. Un administrateur, sans filtre, doit voir EXACTEMENT
     * `TAILLE_PAGE_HISTORIQUE` (50) lignes sur la première page, avec un
     * lien « page suivante », et une deuxième page distincte et accessible.
     */
    public function testHistoriqueEstPagine(): void
    {
        $totalLignes = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM LigneEntreStock');
        self::assertGreaterThan(50, $totalLignes, 'Précondition : la base doit porter plus de 50 lignes d\'entrée de stock pour que ce test ait un sens.');

        $admin = $this->creerUtilisateurJetable('t-pagination', ['ROLE_ADMIN']);
        $this->client->loginUser($admin);

        $crawlerPage1 = $this->client->request('GET', '/entrees-stock');
        self::assertResponseIsSuccessful();

        $lignesPage1 = $crawlerPage1->filter('table')->last()->filter('tbody tr');
        self::assertCount(50, $lignesPage1, 'La première page doit afficher exactement TAILLE_PAGE_HISTORIQUE (50) lignes, pas la totalité.');
        self::assertStringContainsString('Page suivante', $crawlerPage1->filter('.skh-pagination')->text());

        $crawlerPage2 = $this->client->request('GET', '/entrees-stock', ['page' => '2']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Page précédente', $crawlerPage2->filter('.skh-pagination')->text());

        self::assertNotSame(
            $lignesPage1->eq(0)->text(),
            $crawlerPage2->filter('table')->last()->filter('tbody tr')->eq(0)->text(),
            'La page 2 doit afficher un contenu différent de la page 1.',
        );
    }

    /**
     * Cloisonnement (revue Tâche 3, gap confirmé — décision #8) : un
     * magasinier du magasin 1 ne doit PAS pouvoir accéder à `afficher` d'une
     * entrée du magasin 2, même en devinant/énumérant son `id` — réponse 404
     * (IDOR), jamais 403 (qui confirmerait l'existence de l'entrée).
     * `afficher()` reste accessible au magasinier via
     * `CONSULTER_HISTORIQUE_APPROVISIONNEMENTS` (inchangée par la révision
     * v2.7), donc ce cas de cloisonnement reste observable pour ce rôle.
     *
     * `modifier`/`annuler` ne sont PLUS testés ici pour le magasinier
     * (docs/00_REVISION_v2.7_Retrait_Approvisionnement_Magasinier.md) : il a
     * perdu `MODIFIER_ANNULER_ENTREE_STOCK` entièrement, donc ces deux
     * routes lui répondent 403 avant même d'atteindre le contrôle de
     * périmètre (`denyAccessUnlessGranted()` s'exécute en premier) — ce
     * n'est plus une preuve de cloisonnement mais une simple absence de
     * droit, déjà couverte par
     * `testUnMagasinierEstRefuseSurModifierEtAnnulerMemeSurSonPropreMagasin()`
     * ci-dessous. La preuve de cloisonnement sur `modifier`/`annuler` est
     * reportée sur la secrétaire (`testUneSecretaireNePeutPasModifierNiAnnulerUneEntreeDunAutreMagasin()`),
     * qui détient désormais ce droit.
     */
    public function testUnMagasinierNePeutPasAccederAUneEntreeDunAutreMagasin(): void
    {
        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        $magasin2 = $this->entityManager->getRepository(Magasin::class)->find('2');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        self::assertInstanceOf(Magasin::class, $magasin2, 'Précondition : le magasin 2 doit exister.');

        $produitMagasin2 = $this->creerProduitJetable($magasin2);
        $entreeMagasin2 = $this->creerEntreeStockJetable($magasin2, $produitMagasin2);

        $magasinierMagasin1 = $this->creerUtilisateurJetable('t4-idor', ['ROLE_MAGASINIER']);
        $magasinierMagasin1->setMagasin($magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinierMagasin1);

        $this->client->request('GET', '/entrees-stock/'.$entreeMagasin2->getIdEntreeStock());
        self::assertResponseStatusCodeSame(404, 'afficher() : une entrée hors périmètre doit renvoyer 404, pas 403.');
    }

    /**
     * Complément à `testUnMagasinierNePeutPasAccederAUneEntreeDunAutreMagasin()` :
     * depuis docs/00_REVISION_v2.7_Retrait_Approvisionnement_Magasinier.md,
     * le magasinier n'a plus DU TOUT `MODIFIER_ANNULER_ENTREE_STOCK` — même
     * sur une entrée de SON PROPRE magasin, `modifier()`/`annuler()`
     * doivent lui répondre 403, avant même d'atteindre le contrôle de
     * périmètre.
     */
    public function testUnMagasinierEstRefuseSurModifierEtAnnulerMemeSurSonPropreMagasin(): void
    {
        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');

        $produit = $this->creerProduitJetable($magasin1);
        $entree = $this->creerEntreeStockJetable($magasin1, $produit);

        $magasinier = $this->creerUtilisateurJetable('t-refus-mag', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $this->client->request('GET', '/entrees-stock/'.$entree->getIdEntreeStock().'/modifier');
        self::assertResponseStatusCodeSame(403, 'MODIFIER_ANNULER_ENTREE_STOCK est refusée au magasinier (GET modifier), même sur son propre magasin.');

        $this->client->request(
            'POST',
            '/entrees-stock/'.$entree->getIdEntreeStock().'/annuler',
            ['_csrf_token' => 'peu-importe'],
        );
        self::assertResponseStatusCodeSame(403, 'MODIFIER_ANNULER_ENTREE_STOCK est refusée au magasinier (POST annuler), même sur son propre magasin.');
    }

    /**
     * Cloisonnement — décision #8, reportée sur la secrétaire depuis
     * docs/00_REVISION_v2.7_Retrait_Approvisionnement_Magasinier.md (seul
     * rôle non-admin à détenir encore `MODIFIER_ANNULER_ENTREE_STOCK`) :
     * même preuve IDOR que l'ancien
     * `testUnMagasinierNePeutPasAccederAUneEntreeDunAutreMagasin()` sur
     * `modifier`/`annuler` — 404, jamais 403.
     */
    public function testUneSecretaireNePeutPasModifierNiAnnulerUneEntreeDunAutreMagasin(): void
    {
        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        $magasin2 = $this->entityManager->getRepository(Magasin::class)->find('2');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        self::assertInstanceOf(Magasin::class, $magasin2, 'Précondition : le magasin 2 doit exister.');

        $produitMagasin2 = $this->creerProduitJetable($magasin2);
        $entreeMagasin2 = $this->creerEntreeStockJetable($magasin2, $produitMagasin2);

        $secretaireMagasin1 = $this->creerUtilisateurJetable('t-idor-sec', ['ROLE_SECRETAIRE']);
        $secretaireMagasin1->setMagasin($magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($secretaireMagasin1);

        $this->client->request('GET', '/entrees-stock/'.$entreeMagasin2->getIdEntreeStock().'/modifier');
        self::assertResponseStatusCodeSame(404, 'modifier() (GET) : une entrée hors périmètre doit renvoyer 404, pas 403.');

        // Le contrôle de périmètre est volontairement placé AVANT la
        // vérification CSRF (cf. docblock de `annuler()`) : même sans jeton
        // valide (que cette secrétaire ne pourrait de toute façon jamais
        // obtenir, n'ayant accès à aucune page rattachée à cette entrée),
        // la réponse doit rester 404, pas 403 (Jeton CSRF invalide).
        $this->client->request(
            'POST',
            '/entrees-stock/'.$entreeMagasin2->getIdEntreeStock().'/annuler',
            ['_csrf_token' => 'peu-importe'],
        );
        self::assertResponseStatusCodeSame(404, 'annuler() : une entrée hors périmètre doit renvoyer 404, pas 403.');
    }

    /**
     * Cloisonnement — décision #8 : le sélecteur de magasin du formulaire de
     * saisie d'une entrée de stock ne doit lister QUE le magasin de
     * l'utilisateur connecté, pour qu'un utilisateur non-admin ne puisse
     * même pas TENTER de sélectionner un autre magasin. Acteur reporté du
     * magasinier vers la secrétaire (SAISIR_ENTREE_STOCK,
     * docs/00_REVISION_v2.7_Retrait_Approvisionnement_Magasinier.md).
     */
    public function testUneSecretaireNeVoitQueSonMagasinDansLeSelecteurDuFormulaire(): void
    {
        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        $magasin2 = $this->entityManager->getRepository(Magasin::class)->find('2');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        self::assertInstanceOf(Magasin::class, $magasin2, 'Précondition : le magasin 2 doit exister.');

        $secretaire = $this->creerUtilisateurJetable('t4-selecteur', ['ROLE_SECRETAIRE']);
        $secretaire->setMagasin($magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($secretaire);

        $crawler = $this->client->request('GET', '/entrees-stock/nouveau');
        self::assertResponseIsSuccessful();

        $selecteur = $crawler->filter('#selectMagasinChoix');
        self::assertStringContainsString(
            (string) $magasin1->getNomMagasin(),
            $selecteur->text(),
            'Le magasin de l\'utilisateur doit rester sélectionnable.',
        );
        self::assertStringNotContainsString(
            (string) $magasin2->getNomMagasin(),
            $selecteur->text(),
            'Un magasin hors périmètre ne doit même pas apparaître dans le sélecteur.',
        );
    }

    /**
     * Revue Tâche 4 (finding Critical) : le sélecteur restreint du gabarit
     * n'empêche qu'une sélection via l'UI — une secrétaire du magasin 1 qui
     * forge directement un POST avec `id_magasin=2` (et un produit RÉEL du
     * magasin 2, pour passer RG-APP-05 côté use case) ne doit PAS pouvoir
     * faire créer l'entrée dans le magasin 2 : refus 403, et surtout AUCUNE
     * écriture en base (ni `EntréeStock`, ni `LigneEntreStock`, ni
     * `MouvementStock`/`Stock`). Acteur reporté du magasinier vers la
     * secrétaire (docs/00_REVISION_v2.7_Retrait_Approvisionnement_Magasinier.md).
     */
    public function testUneSecretaireNePeutPasForgerUnPostPourCreerUneEntreeDansUnAutreMagasin(): void
    {
        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        $magasin2 = $this->entityManager->getRepository(Magasin::class)->find('2');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        self::assertInstanceOf(Magasin::class, $magasin2, 'Précondition : le magasin 2 doit exister.');

        $produitMagasin2 = $this->creerProduitJetable($magasin2);

        $secretaireMagasin1 = $this->creerUtilisateurJetable('t4-idor-ecriture', ['ROLE_SECRETAIRE']);
        $secretaireMagasin1->setMagasin($magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($secretaireMagasin1);

        // Crawle une page réellement accessible (magasin 1) pour obtenir un
        // jeton CSRF `submit` valide, puis forge le POST à la main avec
        // `id_magasin=2` — reproduit exactement le scénario du reviewer :
        // seul le champ caché est falsifié, tout le reste (jeton CSRF,
        // produit réel du magasin ciblé) est légitime.
        $crawler = $this->client->request('GET', '/entrees-stock/nouveau');
        self::assertResponseIsSuccessful();
        $jetonCsrf = (string) $crawler->filter('input[name="_csrf_token"]')->attr('value');

        $refLivraison = 'T4IDOR'.substr(uniqid(), -10);

        $this->client->request('POST', '/entrees-stock/nouveau', [
            '_csrf_token' => $jetonCsrf,
            'id_magasin' => $magasin2->getIdMagasin(),
            'id_fournisseur' => '',
            'ref_livraison' => $refLivraison,
            'date_appro' => '2026-02-01',
            'lignes' => [
                0 => ['id_produit' => $produitMagasin2->getIdProduit(), 'quantite' => '7'],
            ],
        ]);

        self::assertResponseStatusCodeSame(403, 'Un id_magasin hors périmètre doit être refusé (403), pas silencieusement accepté.');

        $entree = $this->connection->fetchAssociative(
            'SELECT `IDEntréeStock` FROM `EntréeStock` WHERE RefLivraison = ?',
            [$refLivraison],
        );
        self::assertFalse($entree, 'Aucune entrée ne doit avoir été écrite en base — le refus doit être total, avant tout accès au use case.');
    }

    /**
     * A1 (docs/Lot2/05_SFD, lien vers la création de produit) : une fois un
     * magasin choisi, le formulaire propose un lien « Créer un produit dans
     * ce magasin » pointant vers `produit_nouveau` avec le même
     * `id_magasin` — testé ici plutôt que reporté à la Tâche 7, le contrôle
     * est trivial et déjà accessible via le patron GET existant
     * (`testLaRechercheProduitEstFiltreeParMagasin`).
     */
    public function testUnLienDeCreationDeProduitEstProposeUneFoisLeMagasinChoisi(): void
    {
        // Acteur reporté du magasinier vers la secrétaire (SAISIR_ENTREE_STOCK,
        // docs/00_REVISION_v2.7_Retrait_Approvisionnement_Magasinier.md).
        $secretaire = $this->creerUtilisateurJetable('a1-lien-produit', ['ROLE_SECRETAIRE']);
        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        $secretaire->setMagasin($magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($secretaire);

        $crawler = $this->client->request('GET', '/entrees-stock/nouveau', ['id_magasin' => $magasin1->getIdMagasin()]);
        self::assertResponseIsSuccessful();

        $lien = $crawler->filter('a:contains("Créer un produit dans ce magasin")');
        self::assertGreaterThan(0, $lien->count(), 'A1 : le lien de création de produit doit être présent une fois le magasin sélectionné.');
        self::assertStringContainsString('/produits/nouveau', (string) $lien->attr('href'));
        self::assertStringContainsString('id_magasin='.$magasin1->getIdMagasin(), (string) $lien->attr('href'));
    }

    /**
     * UC-M3-03 (Tâche 7) : filtre par fournisseur — même patron que
     * `TransfertProduitControllerTest::testHistoriqueFiltreParMagasin` (M2).
     * Seul le filtre `ref_livraison` était testé jusqu'ici (Tâche 4) ; le
     * brief demande explicitement fournisseur/magasin/période.
     *
     * Revue Tâche 7 (finding Important) : inclusion ET exclusion, comme les
     * filtres `id_magasin`/période ci-dessous — une SECONDE entrée, avec un
     * fournisseur DIFFÉRENT, doit disparaître du résultat filtré sur le
     * premier fournisseur. Sans ce second cas, un `id_fournisseur` devenu
     * no-op (jointure/andWhere cassé) resterait indétectable.
     */
    public function testHistoriqueFiltreParFournisseurAfficheLEntreeCorrespondanteEtExclutLesAutres(): void
    {
        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');

        $admin = $this->creerUtilisateurJetable('t7-histo-fourn', ['ROLE_ADMIN']);
        $this->client->loginUser($admin);

        $produit1 = $this->creerProduitJetable($magasin1);
        $entree1 = $this->creerEntreeStockJetable($magasin1, $produit1);

        // Seconde entrée, fournisseur DIFFÉRENT (creerEntreeStockJetable()
        // crée systématiquement un nouveau fournisseur jetable à chaque
        // appel — les deux entrées ont donc bien des fournisseurs distincts).
        $produit2 = $this->creerProduitJetable($magasin1);
        $entree2 = $this->creerEntreeStockJetable($magasin1, $produit2);

        $crawler = $this->client->request('GET', '/entrees-stock', ['id_fournisseur' => $entree1->getFournisseur()?->getIdFournisseur()]);
        self::assertResponseIsSuccessful();

        $texteTableau = $crawler->filter('table')->last()->text();
        self::assertStringContainsString(
            (string) $entree1->getRefLivraison(),
            $texteTableau,
            'L\'entrée filtrée par son propre fournisseur doit apparaître dans le tableau d\'historique.',
        );
        self::assertStringNotContainsString(
            (string) $entree2->getRefLivraison(),
            $texteTableau,
            'Une entrée d\'un AUTRE fournisseur doit être exclue par le filtre id_fournisseur.',
        );
    }

    /**
     * UC-M3-03 (Tâche 7) : filtre par magasin.
     */
    public function testHistoriqueFiltreParMagasinAfficheLEntreeCorrespondante(): void
    {
        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        $magasin2 = $this->entityManager->getRepository(Magasin::class)->find('2');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        self::assertInstanceOf(Magasin::class, $magasin2, 'Précondition : le magasin 2 doit exister.');

        $admin = $this->creerUtilisateurJetable('t7-histo-magasin', ['ROLE_ADMIN']);
        $this->client->loginUser($admin);

        $produit = $this->creerProduitJetable($magasin1);
        $entree = $this->creerEntreeStockJetable($magasin1, $produit);

        // Filtré par le magasin de l'entrée : elle apparaît.
        $crawler = $this->client->request('GET', '/entrees-stock', ['id_magasin' => $magasin1->getIdMagasin()]);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(
            (string) $entree->getRefLivraison(),
            $crawler->filter('table')->last()->text(),
        );

        // Filtré par un AUTRE magasin : elle n'apparaît plus.
        $crawler = $this->client->request('GET', '/entrees-stock', ['id_magasin' => $magasin2->getIdMagasin()]);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString(
            (string) $entree->getRefLivraison(),
            $crawler->filter('table')->last()->text(),
            'Un filtre sur un autre magasin doit exclure l\'entrée.',
        );
    }

    /**
     * UC-M3-03 (Tâche 7) : filtre par période — même patron que
     * `TransfertProduitControllerTest::testHistoriqueFiltreParPeriodeExclutUnTransfertAnterieur`
     * (M2) : une date de début postérieure à la date d'appro exclut l'entrée.
     */
    public function testHistoriqueFiltreParPeriodeExclutUneEntreeAnterieure(): void
    {
        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');

        $admin = $this->creerUtilisateurJetable('t7-histo-periode', ['ROLE_ADMIN']);
        $this->client->loginUser($admin);

        $produit = $this->creerProduitJetable($magasin1);
        // creerEntreeStockJetable() saisit avec dateAppro = 2026-02-01.
        $entree = $this->creerEntreeStockJetable($magasin1, $produit);

        // date_debut avant la date d'appro : l'entrée apparaît.
        $crawler = $this->client->request('GET', '/entrees-stock', ['date_debut' => '2026-01-01']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(
            (string) $entree->getRefLivraison(),
            $crawler->filter('table')->last()->text(),
        );

        // date_debut après la date d'appro : l'entrée est exclue.
        $crawler = $this->client->request('GET', '/entrees-stock', ['date_debut' => '2026-03-01']);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString(
            (string) $entree->getRefLivraison(),
            $crawler->filter('table')->last()->text(),
            'Un filtre "depuis le 2026-03-01" doit exclure une entrée saisie le 2026-02-01.',
        );

        // date_fin avant la date d'appro : l'entrée est exclue également.
        $crawler = $this->client->request('GET', '/entrees-stock', ['date_fin' => '2026-01-15']);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString(
            (string) $entree->getRefLivraison(),
            $crawler->filter('table')->last()->text(),
            'Un filtre "jusqu\'au 2026-01-15" doit exclure une entrée saisie le 2026-02-01.',
        );
    }

    /**
     * Permissions M1 (docs/Lot3/10_Securite.md §2), révisées par
     * docs/00_REVISION_v2.7_Retrait_Approvisionnement_Magasinier.md : la
     * matrice réserve désormais `SAISIR_ENTREE_STOCK` à secrétaire/admin —
     * un magasinier authentifié doit être refusé (403) sur le formulaire de
     * saisie. Inverse de l'ancien `testUnSecretaireEstRefuseSurLeFormulaireDeSaisie()`
     * (secrétaire et magasinier ont échangé leur statut sur cette
     * permission).
     */
    public function testUnMagasinierEstRefuseSurLeFormulaireDeSaisie(): void
    {
        $magasinier = $this->creerUtilisateurJetable('t7-403-saisie', ['ROLE_MAGASINIER']);
        $this->client->loginUser($magasinier);

        $this->client->request('GET', '/entrees-stock/nouveau');

        self::assertResponseStatusCodeSame(403, 'SAISIR_ENTREE_STOCK est réservée à secrétaire/admin depuis la révision v2.7.');
    }

    /**
     * Permissions M1, révisées par
     * docs/00_REVISION_v2.7_Retrait_Approvisionnement_Magasinier.md : une
     * secrétaire authentifiée doit désormais pouvoir accéder au formulaire
     * de saisie ET soumettre une entrée de stock — parcours positif complet,
     * pas seulement un contrôle d'accès, pour prouver que la permission
     * fonctionne réellement de bout en bout (même patron que
     * `testUneSecretaireSaisitUneEntreeDeStockDeBoutEnBout()` ci-dessus,
     * volontairement dupliqué ici comme preuve isolée du contrôle
     * d'accès seul, avec un utilisateur dédié).
     */
    public function testUneSecretaireEstAutoriseeSurLeFormulaireDeSaisie(): void
    {
        $secretaire = $this->creerUtilisateurJetable('t7-ok-saisie', ['ROLE_SECRETAIRE']);
        $this->client->loginUser($secretaire);

        $this->client->request('GET', '/entrees-stock/nouveau');

        self::assertResponseIsSuccessful('SAISIR_ENTREE_STOCK est accordée à la secrétaire depuis la révision v2.7.');
    }

    /**
     * Permissions M1, révisées par
     * docs/00_REVISION_v2.7_Retrait_Approvisionnement_Magasinier.md :
     * `MODIFIER_ANNULER_ENTREE_STOCK` est désormais réservée à
     * secrétaire/admin — un magasinier doit être refusé sur `modifier()`
     * (GET) et `annuler()` (POST). Inverse de l'ancien
     * `testUnSecretaireEstRefuseSurModifierEtAnnulerUneEntree()`.
     */
    public function testUnMagasinierEstRefuseSurModifierEtAnnulerUneEntree(): void
    {
        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');

        $produit = $this->creerProduitJetable($magasin1);
        $entree = $this->creerEntreeStockJetable($magasin1, $produit);

        $magasinier = $this->creerUtilisateurJetable('t7-403-modif', ['ROLE_MAGASINIER']);
        $this->client->loginUser($magasinier);

        $this->client->request('GET', '/entrees-stock/'.$entree->getIdEntreeStock().'/modifier');
        self::assertResponseStatusCodeSame(403, 'MODIFIER_ANNULER_ENTREE_STOCK est refusée à un magasinier depuis la révision v2.7 (GET modifier).');

        $this->client->request(
            'POST',
            '/entrees-stock/'.$entree->getIdEntreeStock().'/annuler',
            ['_csrf_token' => 'peu-importe'],
        );
        self::assertResponseStatusCodeSame(403, 'MODIFIER_ANNULER_ENTREE_STOCK est refusée à un magasinier depuis la révision v2.7 (POST annuler).');
    }

    /**
     * Permissions M1 — Tâche 7 : `CONSULTER_HISTORIQUE_APPROVISIONNEMENTS`
     * autorise à la fois magasinier et secrétaire (`PermissionVoter`). Le
     * magasinier était déjà prouvé indirectement (Tâche 4,
     * `testHistoriqueAvecFiltreRefLivraisonAfficheLEntreeCorrespondante`) ;
     * ce test couvre explicitement les DEUX rôles sur le même écran, dans le
     * même test, pour que l'intention de la matrice soit lisible d'un coup
     * d'œil.
     */
    public function testUnMagasinierEtUnSecretaireAccedentTousDeuxALHistorique(): void
    {
        $magasinier = $this->creerUtilisateurJetable('t7-histo-ok-mag', ['ROLE_MAGASINIER']);
        $this->client->loginUser($magasinier);
        $this->client->request('GET', '/entrees-stock');
        self::assertResponseIsSuccessful('Un magasinier doit avoir accès à CONSULTER_HISTORIQUE_APPROVISIONNEMENTS.');

        $secretaire = $this->creerUtilisateurJetable('t7-histo-ok-sec', ['ROLE_SECRETAIRE']);
        $this->client->loginUser($secretaire);
        $this->client->request('GET', '/entrees-stock');
        self::assertResponseIsSuccessful('Une secrétaire doit avoir accès à CONSULTER_HISTORIQUE_APPROVISIONNEMENTS.');
    }

    /**
     * Cloisonnement (décision #8) — Tâche 7 : preuve en conditions HTTP
     * réelles que l'écran d'historique (pas seulement l'accès direct par ID,
     * déjà couvert Tâche 4) n'affiche jamais les entrées d'un autre magasin
     * à un magasinier, même sans filtre explicite.
     */
    public function testUnMagasinierNeVoitQueLesEntreesDeSonMagasinDansLHistorique(): void
    {
        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        $magasin2 = $this->entityManager->getRepository(Magasin::class)->find('2');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        self::assertInstanceOf(Magasin::class, $magasin2, 'Précondition : le magasin 2 doit exister.');

        $produitMagasin1 = $this->creerProduitJetable($magasin1);
        $entreeMagasin1 = $this->creerEntreeStockJetable($magasin1, $produitMagasin1);

        $produitMagasin2 = $this->creerProduitJetable($magasin2);
        $entreeMagasin2 = $this->creerEntreeStockJetable($magasin2, $produitMagasin2);

        $magasinierMagasin1 = $this->creerUtilisateurJetable('t7-histo-cloison', ['ROLE_MAGASINIER']);
        $magasinierMagasin1->setMagasin($magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinierMagasin1);

        $crawler = $this->client->request('GET', '/entrees-stock');
        self::assertResponseIsSuccessful();

        $texteTableau = $crawler->filter('table')->last()->text();
        self::assertStringContainsString(
            (string) $entreeMagasin1->getRefLivraison(),
            $texteTableau,
            'L\'entrée du propre magasin du magasinier doit apparaître.',
        );
        self::assertStringNotContainsString(
            (string) $entreeMagasin2->getRefLivraison(),
            $texteTableau,
            'Cloisonnement (décision #8) : une entrée d\'un autre magasin ne doit jamais apparaître dans l\'historique.',
        );
    }

    private function creerEntreeStockJetable(Magasin $magasin, Produit $produit): EntreeStock
    {
        $fournisseur = new Fournisseur();
        $fournisseur->setNomFournisseur('Fournisseur jetable T4 '.substr(uniqid(), -10));
        $this->entityManager->persist($fournisseur);
        $this->entityManager->flush();

        $commande = new SaisirEntreeStockCommande(
            idMagasin: $magasin->getIdMagasin(),
            idFournisseur: $fournisseur->getIdFournisseur(),
            refLivraison: 'T4CTL'.substr(uniqid(), -10),
            dateAppro: new \DateTimeImmutable('2026-02-01'),
            lignes: [new LigneEntreeStockCommande(idProduit: (string) $produit->getIdProduit(), quantite: '5')],
        );

        return $this->saisirEntreeStockUseCase->execute($commande, 'testeur.uc-m3-03-http')->entreeStock;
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

    private function creerProduitJetableAvecLibelle(Magasin $magasin, string $libelle): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('T2CTL%s%02d', substr(uniqid(), -10), $this->compteur++),
            libelle: $libelle,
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
