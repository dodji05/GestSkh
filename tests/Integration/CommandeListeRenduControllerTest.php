<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerModifierProduitCommande;
use App\Application\Command\LigneEntreeStockCommande;
use App\Application\Command\SaisirEntreeStockCommande;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Application\UseCase\SaisirEntreeStockUseCase;
use App\Domain\Entity\Client;
use App\Domain\Entity\Fournisseur;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\RouterInterface;

/**
 * Tâche 3 (dette de tests vente dynamique, priorité #3) — rendu de
 * `CommandeController::liste()` (route `commande_liste`, `GET /commandes`,
 * template `templates/vente/commandes/liste-gestion.html.twig`).
 *
 * ============================================================================
 * MATRICE RÉELLE OBSERVÉE DANS LE TEMPLATE (lue en entier avant d'écrire un
 * seul test — ne PAS deviner depuis le nom du document de dette).
 * ============================================================================
 *
 * Pour chaque commande de la boucle `{% for commande in commandes %}`, avec
 * `etatLivraison = etatsLivraison[commande.idCommande] ?? null` (peuplé
 * UNIQUEMENT pour les commandes de type `ALC` — `null` pour tout `SBC`) et
 * `enAttenteRegularisation = commande.estEnAttenteDeRegularisation()` :
 *
 * | Bouton            | Condition EXACTE (twig, lignes 45-76)                                          |
 * |-------------------|----------------------------------------------------------------------------------|
 * | Générer le BL     | `type == 'ALC' AND etatLivraison != 'TOTALEMENT_LIVREE' AND is_granted(VALIDER_BL)` |
 * | Voir détails      | `is_granted(CONSULTER_DOCUMENTS_VENTE)` — AUCUNE condition de type/état.       |
 * | Modifier          | `type == 'ALC' AND etatLivraison == 'ENREGISTREE' AND is_granted(CREER_COMMANDE)`   |
 * | Régulariser       | `type == 'SBC' AND enAttenteRegularisation AND is_granted(REGULARISER_COMMANDE)`    |
 * | Supprimer         | `is_granted(SUPPRIMER_COMMANDE_SANS_BL)` — AUCUNE condition de type/état.      |
 *
 * Point notable (à ne pas rater) : le bouton **Supprimer** n'est gardé QUE par
 * la permission — il n'y a, DANS CE TEMPLATE, aucun test sur le type ou l'état
 * de la commande (contrairement à RG-VTE-12, qui interdit la suppression d'un
 * BC ayant une livraison — cette règle est appliquée par
 * `SupprimerCommandeUseCase` APRÈS le clic, jamais par ce template). Le bouton
 * Supprimer est donc attendu PRÉSENT sur les 5 lignes de la matrice ci-dessous,
 * dès lors que l'utilisateur a `SUPPRIMER_COMMANDE_SANS_BL`.
 *
 * Toutes les permissions ci-dessus sont vérifiées par `is_granted()` SANS
 * second argument (pas de `subject`) — ce sont des permissions globales par
 * rôle (`PermissionVoter::ROLES_PAR_PERMISSION`), pas des décisions par
 * commande. `ROLE_ADMIN` (hiérarchie `security.yaml` : `ROLE_ADMIN` ⊇
 * `ROLE_SECRETAIRE`, `ROLE_MAGASINIER`) obtient TOUJOURS les 5 permissions
 * utilisées ici — un utilisateur admin est donc utilisé pour toutes les
 * lignes de ce fichier, afin d'isoler l'axe type/état de la matrice (déjà
 * l'objet de cette tâche) de l'axe permission (couvert par ailleurs, ex.
 * `CommandeControllerTest::testUneSecretaireEstRefuseeAvec403()`).
 *
 * Matrice croisée type × état, boutons attendus (colonnes = Générer le BL /
 * Voir détails / Modifier / Régulariser / Supprimer) :
 *
 * | Cas                          | Générer BL | Voir détails | Modifier | Régulariser | Supprimer |
 * |-------------------------------|:---------:|:------------:|:--------:|:-----------:|:---------:|
 * | ALC non livré (ENREGISTREE)   |    OUI    |     OUI      |   OUI    |     NON     |    OUI    |
 * | ALC partiellement livré       |    OUI    |     OUI      |   NON    |     NON     |    OUI    |
 * | ALC totalement livré          |    NON    |     OUI      |   NON    |     NON     |    OUI    |
 * | SBC non régularisé            |    NON    |     OUI      |   NON    |     OUI     |    OUI    |
 * | SBC régularisé                |    NON    |     OUI      |   NON    |     NON     |    OUI    |
 *
 * ============================================================================
 *
 * Même patron d'authentification/isolation que `CommandeControllerTest` :
 * `disableReboot()` pour garder une seule connexion DBAL sur toute la
 * séquence de requêtes HTTP, transaction ouverte en `setUp()` et rollback en
 * `tearDown()`.
 */
final class CommandeListeRenduControllerTest extends WebTestCase
{
    private const MOT_DE_PASSE = 'Provisoire-2026-Xk!';

    private KernelBrowser $client;

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private UserPasswordHasherInterface $passwordHasher;

    private CreerModifierProduitUseCase $creerProduitUseCase;

    private SaisirEntreeStockUseCase $saisirEntreeStockUseCase;

    private RouterInterface $router;

    private Magasin $magasin1;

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
        $this->router = self::getContainer()->get('router');

        $this->connection->beginTransaction();

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        $this->magasin1 = $magasin1;
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    /**
     * Cas 1 : BC ALC non livré (`ENREGISTREE`) — Générer le BL, Voir
     * détails, Modifier et Supprimer présents ; Régulariser absent.
     */
    public function testBcAlcNonLivre(): void
    {
        $admin = $this->connecterAdmin();
        $client = $this->creerClientJetable();
        $produit = $this->creerProduitJetable();

        $idCommande = $this->creerCommandeAlc($client, $produit, 'BC-RENDU-ALC-NON-LIVRE', 10);

        $crawler = $this->client->request('GET', '/commandes');
        self::assertResponseIsSuccessful();

        $this->assertBoutonPresent($crawler, 'bon_livraison_preparer', $idCommande, 'Générer le BL doit être visible tant que le BC ALC n\'est pas totalement livré.');
        $this->assertBoutonPresent($crawler, 'vente_recherche_detail', $idCommande, 'Voir détails est toujours visible (CONSULTER_DOCUMENTS_VENTE, aucune condition de type/état).');
        $this->assertBoutonPresent($crawler, 'commande_modifier', $idCommande, 'Modifier doit être visible pour un BC ALC à l\'état ENREGISTREE.');
        $this->assertBoutonAbsent($crawler, 'regularisation_formulaire', $idCommande, 'Régulariser n\'a aucun sens sur un ALC.');
        $this->assertFormulaireSuppressionPresent($crawler, $idCommande);
    }

    /**
     * Cas 2 : BC ALC partiellement livré — Générer le BL et Voir détails
     * restent, Modifier disparaît (l'état n'est plus ENREGISTREE),
     * Régulariser absent, Supprimer reste (le template ne teste pas l'état).
     */
    public function testBcAlcPartiellementLivre(): void
    {
        $admin = $this->connecterAdmin();
        $client = $this->creerClientJetable();
        $produit = $this->creerProduitJetable();
        $this->approvisionnerJetable($produit, 20);

        $idCommande = $this->creerCommandeAlc($client, $produit, 'BC-RENDU-ALC-PARTIEL', 10);
        $this->validerBl($idCommande, $produit, 4, 'BL-RENDU-ALC-PARTIEL');

        $crawler = $this->client->request('GET', '/commandes');
        self::assertResponseIsSuccessful();

        $this->assertBoutonPresent($crawler, 'bon_livraison_preparer', $idCommande, 'Générer le BL doit rester visible : le BC n\'est que partiellement livré.');
        $this->assertBoutonPresent($crawler, 'vente_recherche_detail', $idCommande, 'Voir détails est toujours visible.');
        $this->assertBoutonAbsent($crawler, 'commande_modifier', $idCommande, 'Modifier doit disparaître dès que l\'état n\'est plus ENREGISTREE.');
        $this->assertBoutonAbsent($crawler, 'regularisation_formulaire', $idCommande, 'Régulariser n\'a aucun sens sur un ALC.');
        $this->assertFormulaireSuppressionPresent($crawler, $idCommande);
    }

    /**
     * Cas 3 : BC ALC totalement livré — Générer le BL disparaît (l'état
     * TOTALEMENT_LIVREE est explicitement exclu), Voir détails et Supprimer
     * restent, Modifier et Régulariser absents.
     */
    public function testBcAlcTotalementLivre(): void
    {
        $admin = $this->connecterAdmin();
        $client = $this->creerClientJetable();
        $produit = $this->creerProduitJetable();
        $this->approvisionnerJetable($produit, 20);

        $idCommande = $this->creerCommandeAlc($client, $produit, 'BC-RENDU-ALC-TOTAL', 6);
        $this->validerBl($idCommande, $produit, 6, 'BL-RENDU-ALC-TOTAL');

        $crawler = $this->client->request('GET', '/commandes');
        self::assertResponseIsSuccessful();

        $this->assertBoutonAbsent($crawler, 'bon_livraison_preparer', $idCommande, 'Générer le BL doit disparaître : le BC ALC est totalement livré.');
        $this->assertBoutonPresent($crawler, 'vente_recherche_detail', $idCommande, 'Voir détails est toujours visible.');
        $this->assertBoutonAbsent($crawler, 'commande_modifier', $idCommande, 'Modifier doit rester absent (état != ENREGISTREE).');
        $this->assertBoutonAbsent($crawler, 'regularisation_formulaire', $idCommande, 'Régulariser n\'a aucun sens sur un ALC.');
        $this->assertFormulaireSuppressionPresent($crawler, $idCommande);
    }

    /**
     * Cas 4 : BC SBC non régularisé (`estEnAttenteDeRegularisation() ===
     * true`) — Régulariser apparaît, Générer le BL et Modifier restent
     * absents (réservés au type ALC), Voir détails et Supprimer présents.
     */
    public function testBcSbcNonRegularise(): void
    {
        $admin = $this->connecterAdmin();
        $client = $this->creerClientJetable();
        $produit = $this->creerProduitJetable();
        $this->approvisionnerJetable($produit, 20);

        $idCommande = $this->creerSbc($client, $produit, 5, 'BL-RENDU-SBC-NON-REG');

        $crawler = $this->client->request('GET', '/commandes');
        self::assertResponseIsSuccessful();

        $this->assertBoutonAbsent($crawler, 'bon_livraison_preparer', $idCommande, 'Générer le BL est réservé au type ALC.');
        $this->assertBoutonPresent($crawler, 'vente_recherche_detail', $idCommande, 'Voir détails est toujours visible.');
        $this->assertBoutonAbsent($crawler, 'commande_modifier', $idCommande, 'Modifier est réservé au type ALC.');
        $this->assertBoutonPresent($crawler, 'regularisation_formulaire', $idCommande, 'Régulariser doit apparaître : SBC en attente de régularisation.');
        $this->assertFormulaireSuppressionPresent($crawler, $idCommande);
    }

    /**
     * Cas 5 : BC SBC déjà régularisé — Régulariser disparaît
     * (`estEnAttenteDeRegularisation()` redevient faux une fois
     * `EstRegularise=1`), tous les autres boutons suivent le même patron
     * que le cas 4 (Voir détails et Supprimer présents, Générer le BL et
     * Modifier absents).
     */
    public function testBcSbcRegularise(): void
    {
        $admin = $this->connecterAdmin();
        $client = $this->creerClientJetable();
        $produit = $this->creerProduitJetable();
        $this->approvisionnerJetable($produit, 20);

        $idCommande = $this->creerSbc($client, $produit, 5, 'BL-RENDU-SBC-REG');
        $this->regulariserCommande($idCommande, 'BC-CLIENT-RENDU-SBC-REG');

        $crawler = $this->client->request('GET', '/commandes');
        self::assertResponseIsSuccessful();

        $this->assertBoutonAbsent($crawler, 'bon_livraison_preparer', $idCommande, 'Générer le BL est réservé au type ALC.');
        $this->assertBoutonPresent($crawler, 'vente_recherche_detail', $idCommande, 'Voir détails est toujours visible.');
        $this->assertBoutonAbsent($crawler, 'commande_modifier', $idCommande, 'Modifier est réservé au type ALC.');
        $this->assertBoutonAbsent($crawler, 'regularisation_formulaire', $idCommande, 'Régulariser doit disparaître une fois le SBC régularisé.');
        $this->assertFormulaireSuppressionPresent($crawler, $idCommande);
    }

    // ------------------------------------------------------------------
    // Assertions précises — sélecteur CSS sur le href/action EXACT généré
    // par le routeur pour CETTE commande (id inclus), pas une correspondance
    // de texte libre qui pourrait matcher une autre ligne du tableau.
    // ------------------------------------------------------------------

    private function assertBoutonPresent(\Symfony\Component\DomCrawler\Crawler $crawler, string $nomRoute, string $idCommande, string $message): void
    {
        $href = $this->router->generate($nomRoute, ['id' => $idCommande]);
        self::assertCount(1, $crawler->filter(sprintf('a[href="%s"]', $href)), $message);
    }

    private function assertBoutonAbsent(\Symfony\Component\DomCrawler\Crawler $crawler, string $nomRoute, string $idCommande, string $message): void
    {
        $href = $this->router->generate($nomRoute, ['id' => $idCommande]);
        self::assertCount(0, $crawler->filter(sprintf('a[href="%s"]', $href)), $message);
    }

    private function assertFormulaireSuppressionPresent(\Symfony\Component\DomCrawler\Crawler $crawler, string $idCommande): void
    {
        $action = $this->router->generate('commande_supprimer', ['id' => $idCommande]);
        self::assertCount(
            1,
            $crawler->filter(sprintf('form[action="%s"] button.btn-outline-danger', $action)),
            'Supprimer doit être visible : le template ne le garde que par permission (SUPPRIMER_COMMANDE_SANS_BL), jamais par type/état.',
        );
    }

    // ------------------------------------------------------------------
    // Fixtures — mêmes helpers/patrons que `CommandeControllerTest` et
    // `BonLivraisonResumeControllerTest` (aucune nouvelle mécanique).
    // ------------------------------------------------------------------

    private function connecterAdmin(): User
    {
        $admin = $this->creerUtilisateurJetable('admin-rendu-liste', ['ROLE_ADMIN']);
        $this->client->loginUser($admin);

        return $admin;
    }

    private function creerClientJetable(): Client
    {
        $client = new Client();
        $client->setNom('Client Rendu Liste '.substr(uniqid(), -8));
        $this->entityManager->persist($client);
        $this->entityManager->flush();

        return $client;
    }

    private function creerProduitJetable(): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('T3RD%s%02d', substr(uniqid(), -9), $this->compteur++),
            libelle: 'Produit Rendu Liste',
            description: null,
            idMagasin: $this->magasin1->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.rendu-liste')->produit;
    }

    private function approvisionnerJetable(Produit $produit, int $quantite): void
    {
        $fournisseur = new Fournisseur();
        $fournisseur->setNomFournisseur('Fournisseur Rendu Liste '.substr(uniqid(), -8));
        $this->entityManager->persist($fournisseur);
        $this->entityManager->flush();

        $commande = new SaisirEntreeStockCommande(
            idMagasin: $this->magasin1->getIdMagasin(),
            idFournisseur: $fournisseur->getIdFournisseur(),
            refLivraison: 'APP-RENDU-'.substr(uniqid(), -8),
            dateAppro: new \DateTimeImmutable('2026-01-01'),
            lignes: [new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        $this->saisirEntreeStockUseCase->execute($commande, 'testeur.rendu-liste');
    }

    /**
     * Crée un BC Cas 1 (`ALC`) via `POST /commandes/nouveau`, retourne son
     * id. Même patron que `CommandeControllerTest::testUnMagasinierDuMagasin1PeutCreerUneCommandeSurSonMagasin()`.
     */
    private function creerCommandeAlc(Client $client, Produit $produit, string $numeroBc, int $quantite): string
    {
        $crawler = $this->client->request('GET', '/commandes/nouveau');
        self::assertResponseIsSuccessful();
        $csrfToken = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', '/commandes/nouveau', [
            'id_client' => $client->getIdClient(),
            'commun' => '0',
            'date_commande' => (new \DateTimeImmutable())->format('Y-m-d'),
            'numero_bon_commande' => $numeroBc,
            'lignes' => [0 => ['id_produit' => $produit->getIdProduit(), 'quantite' => (string) $quantite]],
            '_csrf_token' => $csrfToken,
        ]);
        self::assertResponseRedirects();

        return (string) $this->connection->fetchOne('SELECT IDCommande FROM Commande WHERE NuméroBonCommande = ?', [$numeroBc]);
    }

    /**
     * Valide un BL (total ou partiel selon `$quantiteLivree` vs la quantité
     * commandée) contre un BC ALC existant, via
     * `POST /commandes/{id}/preparer-bl` — même patron que
     * `CommandeControllerTest::testSupprimerUnBcAvecUneLivraisonEstRefuseAvecLeMessageExact()`.
     */
    private function validerBl(string $idCommande, Produit $produit, int $quantiteLivree, string $numBl): void
    {
        $crawlerPreparation = $this->client->request('GET', sprintf('/commandes/%s/preparer-bl', $idCommande));
        self::assertResponseIsSuccessful();
        $csrfTokenBl = $crawlerPreparation->filter('input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', sprintf('/commandes/%s/preparer-bl', $idCommande), [
            'num_bon_livraison' => $numBl,
            'date_livraison' => '2026-08-20',
            'lignes' => [0 => ['id_produit' => (string) $produit->getIdProduit(), 'quantite' => (string) $quantiteLivree]],
            '_csrf_token' => $csrfTokenBl,
        ]);
        self::assertResponseRedirects();
    }

    /**
     * Crée un BC Cas 2 (`SBC`) via `POST /livraison-sans-bc/nouveau` — le BC
     * est auto-généré par le use case (`EstRegularise=0`), même patron que
     * `BonLivraisonResumeControllerTest::testValiderUneLivraisonSansBcRedirigeVersLeResumeAvecLeBoutonNouveauVersLivraisonSansBc()`.
     * Retrouvé ensuite via `Commande.RefBonLivraison` (porte le numéro de BL
     * saisi, `ValiderLivraisonSansBonCommandeUseCase::execute()`).
     */
    private function creerSbc(Client $client, Produit $produit, int $quantite, string $numBl): string
    {
        $crawler = $this->client->request('GET', '/livraison-sans-bc/nouveau');
        self::assertResponseIsSuccessful();
        $csrfToken = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', '/livraison-sans-bc/nouveau', [
            'id_client' => $client->getIdClient(),
            'commun' => '0',
            'num_bon_livraison' => $numBl,
            'date_livraison' => '2026-08-20',
            'lignes' => [0 => ['id_produit' => (string) $produit->getIdProduit(), 'quantite' => (string) $quantite]],
            '_csrf_token' => $csrfToken,
        ]);
        self::assertResponseRedirects();

        $idCommande = (string) $this->connection->fetchOne('SELECT IDCommande FROM Commande WHERE RefBonLivraison = ? AND type = ?', [$numBl, 'SBC']);
        self::assertNotSame('', $idCommande, 'Précondition : le BC SBC auto-généré doit avoir été retrouvé.');

        return $idCommande;
    }

    /**
     * Régularise un BC SBC via `POST /regularisation/{id}` — même patron de
     * champs que `RegularisationController::regulariser()`.
     */
    private function regulariserCommande(string $idCommande, string $numeroBonCommandeReel): void
    {
        $crawler = $this->client->request('GET', sprintf('/regularisation/%s', $idCommande));
        self::assertResponseIsSuccessful();
        $csrfToken = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', sprintf('/regularisation/%s', $idCommande), [
            'numero_bon_commande' => $numeroBonCommandeReel,
            'date_regularisation' => '2026-08-21',
            '_csrf_token' => $csrfToken,
        ]);
        self::assertResponseRedirects();
    }

    /**
     * @param list<string> $roles
     */
    private function creerUtilisateurJetable(string $prefixe, array $roles): User
    {
        $utilisateur = new User();
        $utilisateur->setEmail(sprintf('t3.%s.%s@t.test', $prefixe, substr(uniqid(), -8)));
        $utilisateur->setRoles($roles);
        $utilisateur->setPassword($this->passwordHasher->hashPassword($utilisateur, self::MOT_DE_PASSE));
        $utilisateur->setFirstConnexion(false);
        $utilisateur->setMagasin($this->magasin1);

        $this->entityManager->persist($utilisateur);
        $this->entityManager->flush();

        self::assertNotNull($utilisateur->getId(), 'Précondition : l\'utilisateur jetable doit avoir été réellement persisté.');

        return $utilisateur;
    }
}
