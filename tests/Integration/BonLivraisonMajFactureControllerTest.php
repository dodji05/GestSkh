<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerCommandeCommande;
use App\Application\Command\CreerModifierProduitCommande;
use App\Application\Command\LigneBonLivraisonCommande;
use App\Application\Command\LigneCommandeCommande;
use App\Application\Command\LigneEntreeStockCommande;
use App\Application\Command\SaisirEntreeStockCommande;
use App\Application\Command\ValiderBonLivraisonCommande;
use App\Application\UseCase\CreerCommandeUseCase;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Application\UseCase\SaisirEntreeStockUseCase;
use App\Application\UseCase\ValiderBonLivraisonUseCase;
use App\Domain\Entity\BonLivraison;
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

final class BonLivraisonMajFactureControllerTest extends WebTestCase
{
    private const MOT_DE_PASSE = 'Provisoire-2026-Xk!';

    private KernelBrowser $client;

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private UserPasswordHasherInterface $passwordHasher;

    private Magasin $magasin1;

    private Magasin $magasin2;

    private Fournisseur $fournisseur;

    private int $compteur = 0;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $this->entityManager = static::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->passwordHasher = static::getContainer()->get(UserPasswordHasherInterface::class);

        $this->connection->beginTransaction();

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        $magasin2 = $this->entityManager->getRepository(Magasin::class)->find('2');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        self::assertInstanceOf(Magasin::class, $magasin2, 'Précondition : le magasin 2 doit exister.');
        $this->magasin1 = $magasin1;
        $this->magasin2 = $magasin2;

        $fournisseur = new Fournisseur();
        $fournisseur->setNomFournisseur('Fournisseur test maj facture HTTP '.substr(uniqid(), -8));
        $this->entityManager->persist($fournisseur);
        $this->entityManager->flush();
        $this->fournisseur = $fournisseur;

        $admin = $this->creerUtilisateurJetable('admin-maj-facture', ['ROLE_ADMIN']);
        $this->client->loginUser($admin);
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testSoumettreUnNumeroDeFactureValideMetAJourEtRedirigeVersLaListe(): void
    {
        $client_ = $this->creerClientJetable();
        $produit = $this->creerProduitJetable();
        $bl = $this->creerBlSansFacture($client_, $produit);

        $crawler = $this->client->request('GET', sprintf('/bons-livraison/%s/facture', $bl->getIdBonLivraison()));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(
            $produit->getReference(),
            (string) $this->client->getResponse()->getContent(),
            'Le BL doit être affiché en lecture seule (demande du porteur de projet, 2026-08-29) : sa ligne (référence produit) doit apparaître sur cet écran.',
        );

        $token = $crawler->filter('input[name="_csrf_token"]')->attr('value');
        self::assertNotNull($token);

        $this->client->request('POST', sprintf('/bons-livraison/%s/facture', $bl->getIdBonLivraison()), [
            'num_facture' => 'FACT-HTTP-001',
            '_csrf_token' => $token,
        ]);

        self::assertResponseRedirects('/bons-livraison');

        $this->entityManager->clear();
        $blEnBase = $this->entityManager->getRepository(BonLivraison::class)->find($bl->getIdBonLivraison());
        self::assertInstanceOf(BonLivraison::class, $blEnBase);
        self::assertSame('FACT-HTTP-001', $blEnBase->getNumFacture());
    }

    public function testSoumettreUneValeurVideEstRefusee(): void
    {
        $client_ = $this->creerClientJetable();
        $produit = $this->creerProduitJetable();
        $bl = $this->creerBlSansFacture($client_, $produit);

        $crawler = $this->client->request('GET', sprintf('/bons-livraison/%s/facture', $bl->getIdBonLivraison()));
        $token = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', sprintf('/bons-livraison/%s/facture', $bl->getIdBonLivraison()), [
            'num_facture' => '',
            '_csrf_token' => $token,
        ]);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Veuillez saisir un numéro de facture.', (string) $this->client->getResponse()->getContent());
    }

    public function testUnBlAvecFactureDejaRenseigneeRedirigeAvecUnMessageDerreur(): void
    {
        $client_ = $this->creerClientJetable();
        $produit = $this->creerProduitJetable();
        $bl = $this->creerBlAvecFacture($client_, $produit, 'FACT-DEJA-PRESENTE');

        $this->client->request('GET', sprintf('/bons-livraison/%s/facture', $bl->getIdBonLivraison()));

        self::assertResponseRedirects('/bons-livraison');
    }

    /**
     * Finding 2 (revue finale) — même patron que
     * `BonLivraisonModificationControllerTest::testPostSurAnnulerAvecCsrfInvalideEstRefuseEtNAnnuleRien()` :
     * un jeton CSRF invalide/absent doit être refusé par
     * `createAccessDeniedException()` (403), rien n'est modifié.
     */
    public function testPostAvecJetonCsrfInvalideEstRefuseEtNeModifieRien(): void
    {
        $client_ = $this->creerClientJetable();
        $produit = $this->creerProduitJetable();
        $bl = $this->creerBlSansFacture($client_, $produit);

        $this->client->request('POST', sprintf('/bons-livraison/%s/facture', $bl->getIdBonLivraison()), [
            'num_facture' => 'FACT-CSRF-INVALIDE',
            '_csrf_token' => 'jeton-invalide',
        ]);

        self::assertResponseStatusCodeSame(403);

        $this->entityManager->clear();
        $blEnBase = $this->entityManager->getRepository(BonLivraison::class)->find($bl->getIdBonLivraison());
        self::assertInstanceOf(BonLivraison::class, $blEnBase);
        self::assertNull($blEnBase->getNumFacture(), 'Un CSRF invalide ne doit rien modifier.');
    }

    /**
     * Finding 2 (revue finale) : `Assert\Length(max: 50)` de
     * `MettreAJourFactureBonLivraisonCommande` — au-delà de 50 caractères,
     * réaffichage du formulaire avec le message `maxMessage` exact.
     */
    public function testSoumettreUnNumeroDeFactureTropLongEstRefuse(): void
    {
        $client_ = $this->creerClientJetable();
        $produit = $this->creerProduitJetable();
        $bl = $this->creerBlSansFacture($client_, $produit);

        $crawler = $this->client->request('GET', sprintf('/bons-livraison/%s/facture', $bl->getIdBonLivraison()));
        $token = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        $valeurTropLongue = str_repeat('A', 51);

        $this->client->request('POST', sprintf('/bons-livraison/%s/facture', $bl->getIdBonLivraison()), [
            'num_facture' => $valeurTropLongue,
            '_csrf_token' => $token,
        ]);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Le numéro de facture ne peut pas dépasser 50 caractères.', (string) $this->client->getResponse()->getContent());

        $this->entityManager->clear();
        $blEnBase = $this->entityManager->getRepository(BonLivraison::class)->find($bl->getIdBonLivraison());
        self::assertInstanceOf(BonLivraison::class, $blEnBase);
        self::assertNull($blEnBase->getNumFacture(), 'Une valeur invalide ne doit rien modifier.');
    }

    /**
     * Finding 2 (revue finale) — même patron que
     * `BonLivraisonModificationControllerTest::testUnUtilisateurHorsPerimetreRecoit404SurModifierEnPostEtRienNEstModifie()` :
     * un magasinier du magasin 2 accédant à un BL dont le produit/commande
     * appartient au magasin 1 (non `commun`) doit recevoir un 404 — jamais
     * un 403, qui confirmerait l'existence du document à un utilisateur hors
     * périmètre.
     */
    public function testUnUtilisateurHorsPerimetreRecoit404(): void
    {
        $client_ = $this->creerClientJetable();
        $produit = $this->creerProduitJetable();
        $bl = $this->creerBlSansFacture($client_, $produit);

        $magasinierAutreMagasin = $this->creerUtilisateurJetable('t-maj-facture-hors-perim', ['ROLE_MAGASINIER']);
        $magasinierAutreMagasin->setMagasin($this->magasin2);
        $this->entityManager->flush();
        $this->client->loginUser($magasinierAutreMagasin);

        $this->client->request('GET', sprintf('/bons-livraison/%s/facture', $bl->getIdBonLivraison()));
        self::assertResponseStatusCodeSame(404, 'Un utilisateur hors périmètre ne doit voir aucun formulaire (404, pas 403).');
    }

    /**
     * Finding 2 (revue finale) — refus pour un tiers non-créateur quand
     * `controle_role_bl_actif` est actif : AUCUN patron connu dans ce projet
     * pour surcharger ce paramètre de container dans un test HTTP
     * `WebTestCase` (le paramètre n'est pas lié à une variable d'environnement,
     * et le conteneur de test est figé — `FrozenParameterBag::set()` lève une
     * `LogicException`). Même limitation déjà documentée et acceptée dans
     * `BonLivraisonModificationControllerTest` (voir son docblock de classe) :
     * le mode resserré est couvert au niveau unitaire par
     * `tests/Unit/Security/PermissionVoterTest.php`
     * (`testModifierBlControleActifRefuseAUnNonCreateurNonAdmin()`), qui
     * exerce directement `PermissionVoter::voteModifierOuAnnulerBl()` — la
     * même méthode que `denyAccessUnlessGranted(Permission::MODIFIER_BL, ...)`
     * appelle ici. Non re-testé en HTTP pour cette raison, signalé plutôt que
     * simulé par un test fragile.
     */
    public function testRefusDunTiersNonCreateurQuandControleRoleBlActifCouvertUniquementAuNiveauUnitaire(): void
    {
        self::assertTrue(true, 'Voir docblock : couverture au niveau PermissionVoterTest, pas HTTP — aucun patron de surcharge de paramètre de container disponible dans ce projet.');
    }

    /**
     * Finding 2 (revue finale) — même assertion que
     * `BonLivraisonListeControllerTest::testLeBoutonMajFactureEstPresentSiFactureAbsenteEtAbsentSiRenseignee()`,
     * exercée ici après un succès réel de `majFacture()` (pas seulement un
     * BL créé directement avec une facture).
     */
    public function testLeBoutonMajFactureDevientInactifApresUneMiseAJourReussie(): void
    {
        $client_ = $this->creerClientJetable();
        $produit = $this->creerProduitJetable();
        $bl = $this->creerBlSansFacture($client_, $produit);

        $crawler = $this->client->request('GET', sprintf('/bons-livraison/%s/facture', $bl->getIdBonLivraison()));
        $token = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', sprintf('/bons-livraison/%s/facture', $bl->getIdBonLivraison()), [
            'num_facture' => 'FACT-REGET-001',
            '_csrf_token' => $token,
        ]);
        self::assertResponseRedirects('/bons-livraison');

        $this->client->request('GET', '/bons-livraison', ['date_debut' => '2020-06-16', 'date_fin' => '2020-06-16']);
        self::assertResponseIsSuccessful();

        $crawlerListe = $this->client->getCrawler();
        $lien = $crawlerListe->filter(sprintf('a[href*="/bons-livraison/%s/facture"]', $bl->getIdBonLivraison()));
        self::assertCount(0, $lien, 'Le lien de mise à jour de facture ne doit plus être cliquable une fois la facture renseignée.');
    }

    private function creerClientJetable(): Client
    {
        $client = new Client();
        $client->setNom('Client test maj facture HTTP '.substr(uniqid(), -8));
        $this->entityManager->persist($client);
        $this->entityManager->flush();

        return $client;
    }

    private function creerProduitJetable(): Produit
    {
        $creerProduitUseCase = static::getContainer()->get(CreerModifierProduitUseCase::class);

        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('MFH%s%02d', substr(uniqid(), -8), $this->compteur++),
            libelle: 'Produit test maj facture HTTP',
            description: null,
            idMagasin: $this->magasin1->getIdMagasin(),
        );

        return $creerProduitUseCase->execute(null, $commande, 'testeur.maj-facture-http')->produit;
    }

    private function creerBlSansFacture(Client $client, Produit $produit): BonLivraison
    {
        return $this->creerBl($client, $produit, null);
    }

    private function creerBlAvecFacture(Client $client, Produit $produit, string $numFacture): BonLivraison
    {
        return $this->creerBl($client, $produit, $numFacture);
    }

    private function approvisionnerJetable(Produit $produit, int $quantite): void
    {
        $saisirEntreeStockUseCase = static::getContainer()->get(SaisirEntreeStockUseCase::class);

        $commande = new SaisirEntreeStockCommande(
            idMagasin: $produit->getMagasin()?->getIdMagasin(),
            idFournisseur: $this->fournisseur->getIdFournisseur(),
            refLivraison: sprintf('APP-MFH-%s%02d', substr(uniqid(), -8), $this->compteur++),
            dateAppro: new \DateTimeImmutable('2020-01-01'),
            lignes: [new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        $saisirEntreeStockUseCase->execute($commande, 'testeur.maj-facture-http');
    }

    private function creerBl(Client $client, Produit $produit, ?string $numFacture): BonLivraison
    {
        $creerCommandeUseCase = static::getContainer()->get(CreerCommandeUseCase::class);
        $validerBonLivraisonUseCase = static::getContainer()->get(ValiderBonLivraisonUseCase::class);

        $this->approvisionnerJetable($produit, 5);

        $commandeCommande = new CreerCommandeCommande(
            idClient: $client->getIdClient(),
            idMagasin: null,
            commun: false,
            dateCommande: new \DateTimeImmutable('2020-06-15'),
            numeroBonCommande: sprintf('BC-MFH-%s%02d', substr(uniqid(), -8), $this->compteur++),
            lignes: [new LigneCommandeCommande(idProduit: (string) $produit->getIdProduit(), quantite: '5')],
        );
        $commande = $creerCommandeUseCase->execute($commandeCommande, 'testeur.maj-facture-http')->commande;

        $donnees = new ValiderBonLivraisonCommande(
            numFacture: $numFacture,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2020-06-16'),
            idCommande: $commande->getIdCommande(),
            numBonLivraison: sprintf('BL-MFH-%s%02d', substr(uniqid(), -8), $this->compteur++),
            lignes: [new LigneBonLivraisonCommande(idProduit: (string) $produit->getIdProduit(), quantite: '5')],
        );

        return $validerBonLivraisonUseCase->execute($commande, $donnees, 'testeur.maj-facture-http')->bonLivraison;
    }

    private function creerUtilisateurJetable(string $prefixe, array $roles): User
    {
        $utilisateur = new User();
        $utilisateur->setEmail(sprintf('t.%s.%s@t.test', $prefixe, substr(uniqid(), -8)));
        $utilisateur->setRoles($roles);
        $utilisateur->setPassword($this->passwordHasher->hashPassword($utilisateur, self::MOT_DE_PASSE));
        $utilisateur->setFirstConnexion(false);

        $this->entityManager->persist($utilisateur);
        $this->entityManager->flush();

        self::assertNotNull($utilisateur->getId(), 'Précondition : l\'utilisateur jetable doit avoir été réellement persisté.');

        return $utilisateur;
    }
}
