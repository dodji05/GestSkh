<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerCommandeCommande;
use App\Application\Command\CreerModifierProduitCommande;
use App\Application\Command\LigneCommandeCommande;
use App\Application\UseCase\CreerCommandeUseCase;
use App\Application\UseCase\CreerModifierProduitUseCase;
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
 * Test E2E (HTTP réel, `WebTestCase`) du cloisonnement par magasin —
 * couvre les scénarios discutés avec le porteur de projet (04/09/2026),
 * en complément des tests déjà existants ciblés par écran
 * (`RechercheVenteControllerTest`, `BonLivraisonControllerTest`,
 * `CreerCommandeUseCaseTest`, `ModifierAnnulerLignesBonLivraisonCommunesUseCaseTest`...).
 * Ce fichier ne duplique pas ces tests — il couvre les zones non encore
 * exercées par un vrai appel HTTP : accès direct hors périmètre sur
 * `bon_livraison_resume`/`commande_modifier`, endpoint de recherche produit
 * (cloisonné) vs client (PAS cloisonné), refus du transfert de produit pour
 * un magasinier, et l'état transitoire "magasinier sans magasin assigné".
 *
 * ISOLATION — même patron que le reste de la suite : `disableReboot()`,
 * transaction DBAL en `setUp()`, rollback en `tearDown()`.
 */
final class PerimetreMagasinE2ETest extends WebTestCase
{
    private const MOT_DE_PASSE = 'Provisoire-2026-Xk!';

    private KernelBrowser $client;

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private UserPasswordHasherInterface $passwordHasher;

    private CreerModifierProduitUseCase $creerProduitUseCase;

    private CreerCommandeUseCase $creerCommandeUseCase;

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

    // -------------------------------------------------------------------
    // 1) Visibilité de base — accès direct à la fiche produit
    //    (pas un scan de la liste paginée : la base de test partage des
    //    centaines de produits préexistants, la liste seule ne prouve rien
    //    de fiable sans re-tester la pagination elle-même).
    // -------------------------------------------------------------------

    public function testLaFicheDunProduitDunAutreMagasinRenvoie404PourUnMagasinier(): void
    {
        $magasinier = $this->creerUtilisateurJetable('perim-liste', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();

        $produitMagasin1 = $this->creerProduitJetable($this->magasin1, 'M1-VISIBLE');
        $produitMagasin2 = $this->creerProduitJetable($this->magasin2, 'M2-INVISIBLE');

        $this->client->loginUser($magasinier);

        $this->client->request('GET', '/produits/'.$produitMagasin1->getIdProduit().'/fiche');
        self::assertResponseIsSuccessful('La fiche d\'un produit du propre magasin doit rester accessible.');

        $this->client->request('GET', '/produits/'.$produitMagasin2->getIdProduit().'/fiche');
        self::assertResponseStatusCodeSame(404, 'La fiche d\'un produit d\'un autre magasin doit renvoyer 404.');
    }

    // -------------------------------------------------------------------
    // 2) Endpoint de recherche produit — cloisonné CÔTÉ SERVEUR
    //    (pas seulement caché dans l'UI de l'autocomplete)
    // -------------------------------------------------------------------

    public function testLendpointDeRechercheProduitNeRenvoieJamaisUnProduitHorsPerimetre(): void
    {
        $magasinier = $this->creerUtilisateurJetable('perim-api-produit', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $prefixeCommun = 'PERIMAPI'.substr(uniqid(), -6);
        $this->creerProduitJetable($this->magasin1, $prefixeCommun.'-M1');
        $produitMagasin2 = $this->creerProduitJetable($this->magasin2, $prefixeCommun.'-M2');

        $this->client->request('GET', '/api/vente/produits/recherche?q='.$prefixeCommun);
        self::assertResponseIsSuccessful();

        $resultats = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($resultats);

        $referencesRenvoyees = array_column($resultats, 'reference');
        self::assertNotContains(
            $produitMagasin2->getReference(),
            $referencesRenvoyees,
            'Le filtrage par périmètre doit être appliqué côté serveur, pas seulement masqué dans l\'UI.',
        );
    }

    // -------------------------------------------------------------------
    // 3) Recherche CLIENT — volontairement PAS cloisonnée (contrôle négatif)
    // -------------------------------------------------------------------

    public function testLendpointDeRechercheClientNestPasCloisonneParMagasin(): void
    {
        $magasinier = $this->creerUtilisateurJetable('perim-api-client', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $client = new Client();
        $nomClient = 'ClientPerimApi'.substr(uniqid(), -8);
        $client->setNom($nomClient);
        $this->entityManager->persist($client);
        $this->entityManager->flush();

        $this->client->request('GET', '/api/vente/clients/recherche?q='.$nomClient);
        self::assertResponseIsSuccessful();

        $resultats = json_decode((string) $this->client->getResponse()->getContent(), true);
        $nomsRenvoyes = array_column($resultats, 'nom');

        self::assertContains(
            $nomClient,
            $nomsRenvoyes,
            'Les clients ne sont PAS rattachés à un magasin — aucun cloisonnement ne doit s\'appliquer ici.',
        );
    }

    // -------------------------------------------------------------------
    // 4) Accès direct par URL (IDOR) — bon_livraison_resume, commande_modifier
    //    (vente_recherche_detail déjà couvert par RechercheVenteControllerTest)
    // -------------------------------------------------------------------

    public function testAccesDirectAUnBonDeLivraisonHorsPerimetreRenvoie404(): void
    {
        // Créés/persistés AVANT toute requête HTTP : une requête traversant
        // le kernel peut faire un entityManager->clear() interne (use case),
        // détachant les entités déjà chargées dans ce test — les entités
        // dont on a besoin APRÈS coup doivent donc être créées avant.
        $magasinier1 = $this->creerUtilisateurJetable('perim-bl-m1', ['ROLE_MAGASINIER']);
        $magasinier1->setMagasin($this->magasin1);
        $admin = $this->creerUtilisateurJetable('perim-bl-admin', ['ROLE_ADMIN']);
        $this->entityManager->flush();

        $produitMagasin2 = $this->creerProduitJetable($this->magasin2, 'PERIMBL-M2');
        $this->approvisionnerJetable($produitMagasin2, 20);
        $commandeMagasin2 = $this->creerCommandeJetable($produitMagasin2, 5, 'BC-PERIM-BL-M2');
        $idCommandeMagasin2 = $commandeMagasin2->getIdCommande();
        $idProduitMagasin2 = $produitMagasin2->getIdProduit();

        $this->client->loginUser($admin);
        $crawlerPreparer = $this->client->request('GET', '/commandes/'.$idCommandeMagasin2.'/preparer-bl');
        $tokenBl = $crawlerPreparer->filter('input[name="_csrf_token"]')->attr('value');
        $this->client->request('POST', '/commandes/'.$idCommandeMagasin2.'/preparer-bl', [
            'num_bon_livraison' => 'PERIM-BL-'.substr(uniqid(), -8),
            'date_livraison' => '2026-02-01',
            'lignes' => [0 => ['id_produit' => (string) $idProduitMagasin2, 'quantite' => '5']],
            '_csrf_token' => $tokenBl,
        ]);

        $idBonLivraison = (int) $this->connection->fetchOne(
            'SELECT IDBonLivraison FROM BonLivraison WHERE IDCommande = ?',
            [$idCommandeMagasin2],
        );
        self::assertGreaterThan(0, $idBonLivraison, 'Précondition : le BL doit avoir été créé pour ce test.');

        $this->client->loginUser($magasinier1);
        $this->client->request('GET', '/bons-livraison/'.$idBonLivraison.'/resume');

        self::assertResponseStatusCodeSame(404, 'Un BL hors périmètre doit renvoyer 404, pas une simple absence dans une liste.');
    }

    public function testAccesDirectAUneCommandeHorsPerimetrePourModificationRenvoie404(): void
    {
        $produitMagasin2 = $this->creerProduitJetable($this->magasin2, 'PERIMMOD-M2');
        $commandeMagasin2 = $this->creerCommandeJetable($produitMagasin2, 5, 'BC-PERIM-MOD-M2');

        $magasinier1 = $this->creerUtilisateurJetable('perim-mod-m1', ['ROLE_MAGASINIER']);
        $magasinier1->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier1);

        $this->client->request('GET', '/commandes/'.$commandeMagasin2->getIdCommande().'/modifier');

        self::assertResponseStatusCodeSame(404, 'Une commande hors périmètre doit renvoyer 404 à la modification, pas juste être absente des listes.');
    }

    // -------------------------------------------------------------------
    // 5) RG-VTE-04 — ligne d'un autre magasin refusée sans "commun"
    //    (contournement direct du POST, sans passer par l'autocomplete)
    // -------------------------------------------------------------------

    /**
     * Défense à DEUX niveaux constatée : un magasinier qui soumet (par
     * contournement de l'autocomplete) l'ID d'un produit HORS de son
     * périmètre se fait refuser au niveau accès (403, "Produit hors
     * périmètre.") — AVANT même la logique métier RG-VTE-04 ("commun"),
     * qui elle ne s'applique qu'à un admin capable de référencer des
     * produits de plusieurs magasins à la fois (déjà couverte par
     * `CreerCommandeUseCaseTest::testUneLigneDUnAutreMagasinEstRefuseeSansCommun()`
     * au niveau use case). Ce test-ci prouve la couche la plus stricte, pas
     * un doublon de celle déjà testée.
     */
    public function testUneLigneDunAutreMagasinSoumiseParContournementEstRefuseeParLaccesAvantMemeRgVte04(): void
    {
        $magasinier = $this->creerUtilisateurJetable('perim-rgvte04', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();

        $produitMagasin1 = $this->creerProduitJetable($this->magasin1, 'PERIMMIX-M1');
        $produitMagasin2 = $this->creerProduitJetable($this->magasin2, 'PERIMMIX-M2');

        $this->client->loginUser($magasinier);
        $crawler = $this->client->request('GET', '/commandes/nouveau');
        $token = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', '/commandes/nouveau', [
            'id_client' => '',
            'date_commande' => '2026-02-01',
            'lignes' => [
                0 => ['id_produit' => (string) $produitMagasin1->getIdProduit(), 'quantite' => '2'],
                1 => ['id_produit' => (string) $produitMagasin2->getIdProduit(), 'quantite' => '3'],
            ],
            '_csrf_token' => $token,
        ]);

        self::assertResponseStatusCodeSame(403, 'Un magasinier ne peut même pas référencer un produit hors périmètre, même en contournant l\'autocomplete.');
        $commandesEcrites = $this->connection->fetchAllAssociative(
            "SELECT IDCommande FROM Commande WHERE IDClient IS NULL AND DateCommande = '2026-02-01'",
        );
        self::assertCount(0, $commandesEcrites, 'RG-VTE-04 : aucune commande ne doit être créée quand une ligne hors périmètre est soumise sans "commun".');
    }

    // -------------------------------------------------------------------
    // 6) Document "commun" — visible en entier par les deux magasiniers
    // -------------------------------------------------------------------

    public function testUnDocumentCommunEstVisibleParLesDeuxMagasiniers(): void
    {
        $produitMagasin1 = $this->creerProduitJetable($this->magasin1, 'PERIMCOMMUN-M1');
        $produitMagasin2 = $this->creerProduitJetable($this->magasin2, 'PERIMCOMMUN-M2');
        $commandeCommune = $this->creerCommandeCommuneJetable($produitMagasin1, $produitMagasin2, 'BC-PERIM-COMMUN');

        $magasinier1 = $this->creerUtilisateurJetable('perim-commun-m1', ['ROLE_MAGASINIER']);
        $magasinier1->setMagasin($this->magasin1);
        $magasinier2 = $this->creerUtilisateurJetable('perim-commun-m2', ['ROLE_MAGASINIER']);
        $magasinier2->setMagasin($this->magasin2);
        $this->entityManager->flush();

        foreach ([$magasinier1, $magasinier2] as $magasinier) {
            $this->client->loginUser($magasinier);
            $this->client->request('GET', '/ventes/recherche/'.$commandeCommune->getIdCommande());
            self::assertResponseIsSuccessful(sprintf(
                'Un document commun doit être visible EN ENTIER par les deux magasiniers (échec pour %s).',
                $magasinier->getUserIdentifier(),
            ));
        }
    }

    // -------------------------------------------------------------------
    // 7) Transfert de produit — refusé pour un magasinier
    // -------------------------------------------------------------------

    public function testUnMagasinierEstRefuseSurLaSelectionDeTransfertDeProduit(): void
    {
        $magasinier = $this->creerUtilisateurJetable('perim-transfert', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $this->client->request('GET', '/produits/transfert');

        self::assertResponseStatusCodeSame(403, 'Permission::TRANSFERER_PRODUIT est réservée à ROLE_SECRETAIRE/ROLE_ADMIN — un magasinier doit être refusé.');
    }

    // -------------------------------------------------------------------
    // 8) Magasinier SANS magasin assigné (état transitoire) — ne doit rien
    //    voir, jamais planter (complète PerimetreMagasinResolverTest, qui
    //    teste le DTO directement, pas le comportement HTTP bout en bout).
    // -------------------------------------------------------------------

    public function testUnMagasinierSansMagasinAssigneNeVoitAucuneCommandeSansPlanter(): void
    {
        $magasinierSansMagasin = $this->creerUtilisateurJetable('perim-sans-magasin', ['ROLE_MAGASINIER']);
        // Volontairement AUCUN setMagasin() — état transitoire.
        $this->client->loginUser($magasinierSansMagasin);

        $this->client->request('GET', '/commandes/toutes');

        self::assertResponseIsSuccessful('Un magasinier sans magasin assigné doit voir une liste vide, jamais une erreur 500.');
        self::assertStringContainsString('Aucun bon de commande.', (string) $this->client->getResponse()->getContent());
    }

    // -------------------------------------------------------------------
    // Fabriques jetables — même patron que BonLivraisonControllerTest/
    // CommandeListeParEtatControllerTest.
    // -------------------------------------------------------------------

    private function creerProduitJetable(Magasin $magasin, string $prefixeReference): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('%s%02d', substr($prefixeReference, 0, 15), $this->compteur++),
            libelle: 'Produit périmètre E2E',
            description: null,
            idMagasin: $magasin->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.perimetre-e2e')->produit;
    }

    private function approvisionnerJetable(Produit $produit, int $quantite): void
    {
        $fournisseur = new Fournisseur();
        $fournisseur->setNomFournisseur('Fournisseur périmètre E2E '.substr(uniqid(), -8));
        $this->entityManager->persist($fournisseur);
        $this->entityManager->flush();

        $commande = new \App\Application\Command\SaisirEntreeStockCommande(
            idMagasin: (string) $produit->getMagasin()?->getIdMagasin(),
            idFournisseur: $fournisseur->getIdFournisseur(),
            refLivraison: 'APP-PERIM-E2E-'.substr(uniqid(), -8),
            dateAppro: new \DateTimeImmutable('2026-01-01'),
            lignes: [new \App\Application\Command\LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        self::getContainer()->get(\App\Application\UseCase\SaisirEntreeStockUseCase::class)
            ->execute($commande, 'testeur.perimetre-e2e');
    }

    private function creerCommandeJetable(Produit $produit, int $quantite, string $numeroBonCommande): Commande
    {
        $client = new Client();
        $client->setNom('Client périmètre E2E '.substr(uniqid(), -8));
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

        return $this->creerCommandeUseCase->execute($commande, 'testeur.perimetre-e2e')->commande;
    }

    private function creerCommandeCommuneJetable(Produit $produitMagasin1, Produit $produitMagasin2, string $numeroBonCommande): Commande
    {
        $client = new Client();
        $client->setNom('Client périmètre E2E commun '.substr(uniqid(), -8));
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

        return $this->creerCommandeUseCase->execute($commande, 'testeur.perimetre-e2e')->commande;
    }

    /**
     * @param list<string> $roles
     */
    private function creerUtilisateurJetable(string $prefixe, array $roles): User
    {
        $utilisateur = new User();
        $utilisateur->setEmail(sprintf('perim-e2e.%s.%s@t.test', $prefixe, substr(uniqid(), -8)));
        $utilisateur->setRoles($roles);
        $utilisateur->setPassword($this->passwordHasher->hashPassword($utilisateur, self::MOT_DE_PASSE));
        $utilisateur->setFirstConnexion(false);

        $this->entityManager->persist($utilisateur);
        $this->entityManager->flush();

        self::assertNotNull($utilisateur->getId(), 'Précondition : l\'utilisateur jetable doit avoir été réellement persisté.');

        return $utilisateur;
    }
}
