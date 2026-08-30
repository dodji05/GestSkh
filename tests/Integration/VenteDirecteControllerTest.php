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

/**
 * UC-M4-02/03 (Tâche 4 du sous-lot ② du module M4) — test HTTP réel de
 * `VenteDirecteController::nouveau()`. `ValiderVenteDirecteUseCaseTest`
 * (Tâche 3) appelle le use case directement et ne peut donc pas prouver le
 * cloisonnement en écriture (défense en profondeur posée dans le
 * CONTRÔLEUR, pas dans le use case) ni les permissions réelles
 * (`PermissionVoter`) — même complémentarité que `CommandeControllerTest`
 * et `BonLivraisonControllerTest` (sous-lot ①) vis-à-vis de leurs use cases
 * respectifs.
 *
 * Patrons suivis à l'identique : `CommandeControllerTest` (structure
 * générale, cloisonnement) et `BonLivraisonControllerTest` (preuve
 * POSITIVE des trois rôles sur une permission `ROLE_MAGASINIER/
 * ROLE_SECRETAIRE/ROLE_ADMIN`, cf. `testUneSecretaireEtUnAdminPeuventAussiValiderUnBL()`).
 *
 * ISOLATION — même patron que les deux précédents : `disableReboot()` pour
 * garder une seule connexion DBAL sur toute la séquence de requêtes, et un
 * rollback en tearDown().
 */
final class VenteDirecteControllerTest extends WebTestCase
{
    private const MOT_DE_PASSE = 'Provisoire-2026-Xk!';

    private KernelBrowser $client;

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private UserPasswordHasherInterface $passwordHasher;

    private CreerModifierProduitUseCase $creerProduitUseCase;

    private SaisirEntreeStockUseCase $saisirEntreeStockUseCase;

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

        $this->connection->beginTransaction();

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        $magasin2 = $this->entityManager->getRepository(Magasin::class)->find('2');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        self::assertInstanceOf(Magasin::class, $magasin2, 'Précondition : le magasin 2 doit exister.');
        $this->magasin1 = $magasin1;
        $this->magasin2 = $magasin2;

        $fournisseur = new Fournisseur();
        $fournisseur->setNomFournisseur('Fournisseur HTTP T4 UC-M4-02/03 '.substr(uniqid(), -8));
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
     * Un utilisateur non authentifié est refusé (redirection vers le login),
     * même patron que `BonLivraisonControllerTest::testUnUtilisateurNonAuthentifieEstRefuseSurLeListing()` :
     * `VENTE_DIRECTE` étant accordée aux trois rôles de la matrice, il n'y a
     * pas de rôle authentifié « sans droits » à tester en négatif — la
     * preuve du refus passe par l'accès anonyme.
     */
    public function testUnUtilisateurNonAuthentifieEstRefuse(): void
    {
        $this->client->request('GET', '/vente-directe/nouveau');

        self::assertResponseRedirects();
    }

    /**
     * Permission `Permission::VENTE_DIRECTE` : accordée aux TROIS rôles de
     * la matrice (ROLE_MAGASINIER, ROLE_SECRETAIRE, ROLE_ADMIN). Preuve
     * POSITIVE (pas de 403) pour chacun, en GET (accès à l'écran) ET en POST
     * (parcours complet), même patron que
     * `BonLivraisonControllerTest::testUneSecretaireEtUnAdminPeuventAussiValiderUnBL()`.
     * L'administrateur n'est volontairement PAS rattaché à un magasin
     * (`setMagasin()`) : il voit tous les magasins via `PerimetreMagasinResolver`.
     */
    public function testLesTroisRolesDeLaMatricePeuventAccederEtSoumettre(): void
    {
        foreach ([['ROLE_MAGASINIER', 'magasinier'], ['ROLE_SECRETAIRE', 'secretaire'], ['ROLE_ADMIN', 'admin']] as [$role, $label]) {
            $utilisateur = $this->creerUtilisateurJetable('vente-directe-'.$label, [$role]);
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

            $client = $this->creerClientJetable();
            $produit = $this->creerProduitJetable($this->magasin1);
            $this->approvisionnerJetable($produit, 10);

            $crawler = $this->client->request('GET', '/vente-directe/nouveau');
            self::assertResponseIsSuccessful(sprintf('VENTE_DIRECTE doit être accessible en lecture pour %s (pas de 403).', $label));

            $numBonLivraison = 'BL-VD-ROLE-'.$label.'-'.substr(uniqid(), -8);
            $csrfToken = $crawler->filter('input[name="_csrf_token"]')->attr('value');

            $this->client->request('POST', '/vente-directe/nouveau', [
                'id_client' => $client->getIdClient(),
                'commun' => '0',
                'num_bon_livraison' => $numBonLivraison,
                'date_livraison' => '2026-02-15',
                'lignes' => [
                    0 => ['id_produit' => (string) $produit->getIdProduit(), 'quantite' => '4'],
                ],
                '_csrf_token' => $csrfToken,
            ]);

            self::assertTrue($this->client->getResponse()->isRedirect(), sprintf('VENTE_DIRECTE doit permettre à %s de soumettre une vente directe par POST (pas de 403).', $label));
            $location = $this->client->getResponse()->headers->get('Location');
            self::assertNotNull($location);
            self::assertStringContainsString('/resume', $location, sprintf('La soumission par %s doit rediriger vers l\'écran de résumé.', $label));

            $bonLivraison = $this->connection->fetchAssociative(
                'SELECT * FROM BonLivraison WHERE NumBonLivraison = ?',
                [$numBonLivraison],
            );
            self::assertNotFalse($bonLivraison, sprintf('Le BL soumis par %s doit avoir été inséré.', $label));
        }
    }

    /**
     * Cloisonnement (défense en profondeur posée dans le CONTRÔLEUR, même
     * patron que `CommandeControllerTest::testUnProduitHorsPerimetreEstRefuseMemeSansCommun()`) :
     * un magasinier rattaché au magasin 1 qui soumet, via une requête
     * forgée, un produit du magasin 2, SANS cocher `commun`, est refusé avec
     * un 403 — AVANT tout appel au use case. Rien n'est écrit.
     */
    public function testUnProduitHorsPerimetreEstRefuseMemeSansCommun(): void
    {
        $magasinier = $this->creerUtilisateurJetable('vd-perimetre', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $client = $this->creerClientJetable();
        $produitMagasin2 = $this->creerProduitJetable($this->magasin2);
        $this->approvisionnerJetable($produitMagasin2, 10);

        $crawler = $this->client->request('GET', '/vente-directe/nouveau');
        self::assertResponseIsSuccessful();

        $csrfToken = $crawler->filter('input[name="_csrf_token"]')->attr('value');
        $numBonLivraison = 'BL-VD-HORS-PERIMETRE-'.substr(uniqid(), -8);

        $this->client->request('POST', '/vente-directe/nouveau', [
            'id_client' => $client->getIdClient(),
            'commun' => '0',
            'num_bon_livraison' => $numBonLivraison,
            'lignes' => [
                0 => ['id_produit' => (string) $produitMagasin2->getIdProduit(), 'quantite' => '5'],
            ],
            '_csrf_token' => $csrfToken,
        ]);

        self::assertResponseStatusCodeSame(403, 'Un produit hors périmètre doit être refusé, indépendamment de RG-VTE-04.');

        $bonsLivraison = $this->connection->fetchAllAssociative(
            'SELECT IDBonLivraison FROM BonLivraison WHERE NumBonLivraison = ?',
            [$numBonLivraison],
        );
        self::assertCount(0, $bonsLivraison, 'Le cloisonnement refusé : rien ne doit avoir été écrit.');
    }

    /**
     * Même cloisonnement, mais avec `commun=1` : le contrôle en défense en
     * profondeur est LEVÉ pour un non-admin (RG-VTE-04, portée par le use
     * case, autorise déjà le mélange de magasins dans ce cas) — la MÊME
     * soumission avec des produits des deux magasins doit réussir (pas de
     * 403), même patron que
     * `CommandeControllerTest::testUneSecretaireNonAdminPeutCreerUnDocumentCommunAvecLesDeuxMagasins()`.
     */
    public function testUnMagasinierNonAdminPeutSoumettreUnDocumentCommunAvecLesDeuxMagasins(): void
    {
        $magasinier = $this->creerUtilisateurJetable('vd-commun', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $client = $this->creerClientJetable();
        $produitMagasin1 = $this->creerProduitJetable($this->magasin1);
        $produitMagasin2 = $this->creerProduitJetable($this->magasin2);
        $this->approvisionnerJetable($produitMagasin1, 10);
        $this->approvisionnerJetable($produitMagasin2, 10);

        $crawler = $this->client->request('GET', '/vente-directe/nouveau');
        self::assertResponseIsSuccessful();

        $csrfToken = $crawler->filter('input[name="_csrf_token"]')->attr('value');
        $numBonLivraison = 'BL-VD-COMMUN-'.substr(uniqid(), -8);

        $this->client->request('POST', '/vente-directe/nouveau', [
            'id_client' => $client->getIdClient(),
            'commun' => '1',
            'num_bon_livraison' => $numBonLivraison,
            'date_livraison' => '2026-02-15',
            'lignes' => [
                0 => ['id_produit' => (string) $produitMagasin1->getIdProduit(), 'quantite' => '3'],
                1 => ['id_produit' => (string) $produitMagasin2->getIdProduit(), 'quantite' => '4'],
            ],
            '_csrf_token' => $csrfToken,
        ]);

        self::assertTrue($this->client->getResponse()->isRedirect(), 'Un document commun avec des produits des deux magasins doit réussir (pas de 403).');
        $location = $this->client->getResponse()->headers->get('Location');
        self::assertNotNull($location);
        self::assertStringContainsString('/resume', $location, 'Un document commun réussi doit rediriger vers l\'écran de résumé.');

        $bonLivraison = $this->connection->fetchAssociative(
            'SELECT * FROM BonLivraison WHERE NumBonLivraison = ?',
            [$numBonLivraison],
        );
        self::assertNotFalse($bonLivraison, 'Le BL commun doit avoir été inséré.');
        self::assertSame(1, (int) $bonLivraison['commun'], 'Le flag Commun doit être persisté à 1.');

        $lignes = $this->connection->fetchAllAssociative(
            'SELECT IDProduit FROM LigneBL WHERE IDBonLivraison = ?',
            [$bonLivraison['IDBonLivraison']],
        );
        self::assertCount(2, $lignes, 'Les deux lignes (magasin 1 et magasin 2) doivent avoir été persistées.');
    }

    /**
     * Fix I-1 (revue finale whole-branch du sous-lot ②) — symétrique
     * NÉGATIF de `testUnMagasinierNonAdminPeutSoumettreUnDocumentCommunAvecLesDeuxMagasins()` :
     * un magasinier rattaché au magasin 1 qui soumet, `commun=1`, UNIQUEMENT
     * des produits du magasin 2 (aucune ligne dans son propre périmètre) est
     * refusé avec un 403 — le fait que `commun` soit coché ne lève PLUS
     * totalement le contrôle. Rien n'est écrit.
     */
    public function testUnMagasinierNonAdminEstRefuseSiCommunMaisAucuneLigneDansSonPerimetre(): void
    {
        $magasinier = $this->creerUtilisateurJetable('vd-commun-hors-perimetre', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $client = $this->creerClientJetable();
        $produitMagasin2A = $this->creerProduitJetable($this->magasin2);
        $produitMagasin2B = $this->creerProduitJetable($this->magasin2);
        $this->approvisionnerJetable($produitMagasin2A, 10);
        $this->approvisionnerJetable($produitMagasin2B, 10);

        $crawler = $this->client->request('GET', '/vente-directe/nouveau');
        self::assertResponseIsSuccessful();

        $csrfToken = $crawler->filter('input[name="_csrf_token"]')->attr('value');
        $numBonLivraison = 'BL-VD-COMMUN-HORS-PERIM-'.substr(uniqid(), -8);

        $this->client->request('POST', '/vente-directe/nouveau', [
            'id_client' => $client->getIdClient(),
            'commun' => '1',
            'num_bon_livraison' => $numBonLivraison,
            'lignes' => [
                0 => ['id_produit' => (string) $produitMagasin2A->getIdProduit(), 'quantite' => '3'],
                1 => ['id_produit' => (string) $produitMagasin2B->getIdProduit(), 'quantite' => '4'],
            ],
            '_csrf_token' => $csrfToken,
        ]);

        self::assertResponseStatusCodeSame(403, 'Même avec commun=1, un document sans AUCUNE ligne dans le périmètre de l\'utilisateur doit être refusé.');

        $bonsLivraison = $this->connection->fetchAllAssociative(
            'SELECT IDBonLivraison FROM BonLivraison WHERE NumBonLivraison = ?',
            [$numBonLivraison],
        );
        self::assertCount(0, $bonsLivraison, 'Le cloisonnement refusé : rien ne doit avoir été écrit.');
    }

    /**
     * E2 (décision #4 du brief Tâche 1) : lien de création de client à la
     * volée réellement présent dans le HTML rendu, pas seulement « la page
     * ne plante pas ».
     */
    public function testLeLienDeCreationDeClientALaVoleeEstPresent(): void
    {
        $magasinier = $this->creerUtilisateurJetable('vd-lien-client', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $crawler = $this->client->request('GET', '/vente-directe/nouveau');
        self::assertResponseIsSuccessful();

        $lien = $crawler->filter('a[href="/tiers/clients/nouveau"]');
        self::assertCount(1, $lien, 'Le lien de création de client à la volée (E2) doit être présent dans le formulaire.');
    }

    /**
     * Parcours nominal bout en bout : soumission HTTP complète (client
     * existant, une ligne, `numBonLivraison`) — la Commande (type VD,
     * régularisée) ET le BonLivraison sont réellement créés en base, et le
     * stock est réellement décrémenté. Assertions SQL directes, chemin HTTP
     * complet (extraction de requête, CSRF, redirection) sous test — pas une
     * assertion sur le use case directement (déjà fait en Tâche 3).
     */
    public function testUneSoumissionHttpNominaleCreeLeBcEtLeBlEtDecrementeLeStock(): void
    {
        $secretaire = $this->creerUtilisateurJetable('vd-nominal', ['ROLE_SECRETAIRE']);
        $secretaire->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($secretaire);

        $client = $this->creerClientJetable();
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 30);

        $crawler = $this->client->request('GET', '/vente-directe/nouveau');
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
            'La recherche de produits doit proposer les produits du magasin de la secrétaire.',
        );

        $numBonLivraison = 'BL-VD-NOMINAL-'.substr(uniqid(), -8);
        $numFactureSoumis = 'FACT-E2E-'.substr(uniqid(), -8);
        $aujourdhui = new \DateTimeImmutable();

        $this->client->request('POST', '/vente-directe/nouveau', [
            'id_client' => $client->getIdClient(),
            'commun' => '0',
            'num_bon_livraison' => $numBonLivraison,
            'date_livraison' => '2026-02-15',
            'num_facture' => $numFactureSoumis,
            'lignes' => [
                0 => ['id_produit' => (string) $produit->getIdProduit(), 'quantite' => '12'],
            ],
            '_csrf_token' => $csrfToken,
        ]);

        self::assertTrue($this->client->getResponse()->isRedirect(), 'La soumission nominale doit rediriger.');
        $location = $this->client->getResponse()->headers->get('Location');
        self::assertNotNull($location);
        self::assertStringContainsString('/resume', $location);

        $bonLivraison = $this->connection->fetchAssociative(
            'SELECT * FROM BonLivraison WHERE NumBonLivraison = ?',
            [$numBonLivraison],
        );
        self::assertNotFalse($bonLivraison, 'Le BonLivraison doit avoir été inséré.');
        self::assertSame($numFactureSoumis, $bonLivraison['NumFacture']);
        self::assertSame('2026-02-15', (string) $bonLivraison['DateLivraison'], 'La date de livraison SAISIE doit être persistée, pas la date système.');

        $commande = $this->connection->fetchAssociative(
            'SELECT * FROM Commande WHERE IDCommande = ?',
            [$bonLivraison['IDCommande']],
        );
        self::assertNotFalse($commande, 'La Commande (BC auto-généré) doit avoir été insérée.');
        self::assertSame('VD', $commande['type'], 'Type VD, jamais SLC (valeur historique morte).');
        self::assertSame(1, (int) $commande['EstRegularise'], 'RG-VTE-06 : le BC auto-généré est régularisé immédiatement.');
        self::assertNotNull($commande['DateDeRegularisation']);
        $numeroAttendu = sprintf('BC-%s-BL-%s', $aujourdhui->format('d/m/Y'), $numBonLivraison);
        self::assertSame($numeroAttendu, $commande['NuméroBonCommande'], 'Format du numéro provisoire BC-{d/m/Y}-BL-{numBL}.');

        $lignesBL = $this->connection->fetchAllAssociative(
            'SELECT * FROM LigneBL WHERE IDBonLivraison = ?',
            [$bonLivraison['IDBonLivraison']],
        );
        self::assertCount(1, $lignesBL);
        self::assertSame('12', (string) $lignesBL[0]['Quantité']);

        $stockApres = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame('18', (string) $stockApres, '30 en stock - 12 livrés = 18, décrémenté via le chemin HTTP complet.');

        $mouvements = $this->connection->fetchAllAssociative(
            'SELECT * FROM MouvementStock WHERE IDProduit = ? AND TypeDocumentSource = ?',
            [$produit->getIdProduit(), 'BON_LIVRAISON'],
        );
        self::assertCount(1, $mouvements);
        self::assertSame('LIVRAISON', $mouvements[0]['TypeMouvement']);
        self::assertSame('SYMFONY', $mouvements[0]['Application']);
    }

    /**
     * Fix I-2 (revue finale whole-branch du sous-lot ②) : un `numBonLivraison`
     * dépassant `ValiderVenteDirecteCommande::NUM_BON_LIVRAISON_LONGUEUR_MAX`
     * (33 — voir docblock du DTO) est refusé par la validation Symfony
     * (`Assert\Length`) AVANT tout appel au use case — pas de 500, pas de
     * troncature, rien n'est écrit. Le formulaire est simplement réaffiché
     * avec le message d'erreur, même patron que les autres refus de
     * validation de ce contrôleur.
     */
    public function testUnNumeroDeBonLivraisonTropLongEstRefuseParLaValidation(): void
    {
        $magasinier = $this->creerUtilisateurJetable('vd-numbl-trop-long', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $client = $this->creerClientJetable();
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 10);

        $crawler = $this->client->request('GET', '/vente-directe/nouveau');
        self::assertResponseIsSuccessful();

        $csrfToken = $crawler->filter('input[name="_csrf_token"]')->attr('value');
        // 34 caractères : un de plus que la borne (33) — `BC-{d/m/Y}-BL-{34
        // caractères}` ferait 51 caractères, un de trop pour
        // `Commande.NuméroBonCommande` VARCHAR(50).
        $numBonLivraisonTropLong = str_repeat('9', 34);

        $this->client->request('POST', '/vente-directe/nouveau', [
            'id_client' => $client->getIdClient(),
            'commun' => '0',
            'num_bon_livraison' => $numBonLivraisonTropLong,
            'lignes' => [
                0 => ['id_produit' => (string) $produit->getIdProduit(), 'quantite' => '2'],
            ],
            '_csrf_token' => $csrfToken,
        ]);

        self::assertResponseIsSuccessful('La validation doit réafficher le formulaire (pas de redirection), pas de 500.');

        $bonsLivraison = $this->connection->fetchAllAssociative(
            'SELECT IDBonLivraison FROM BonLivraison WHERE NumBonLivraison = ?',
            [$numBonLivraisonTropLong],
        );
        self::assertCount(0, $bonsLivraison, 'Un numéro de BL trop long refusé par la validation : rien ne doit avoir été écrit.');
    }

    /**
     * Dette de tests, priorité #7 : sur un rejet métier (ici
     * `StockInsuffisantException`, RG-VTE-21 — le produit soumis n'a reçu
     * AUCUN approvisionnement, la quantité demandée de 999 ne peut donc pas
     * être servie), le formulaire réaffiché doit conserver le tableau de
     * lignes ET le nom du client tels que saisis, même patron RG-VTE-10 déjà
     * corrigé sur `CommandeController::nouveau()`.
     */
    public function testUnRefusMetierEnPostPreserveLesLignesEtLeNomDuClient(): void
    {
        $secretaire = $this->creerUtilisateurJetable('vd-preserve-refus', ['ROLE_SECRETAIRE']);
        $secretaire->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($secretaire);

        $client = $this->creerClientJetable();
        $produit = $this->creerProduitJetable($this->magasin1);
        // PAS d'approvisionnement : la soumission doit être refusée (stock insuffisant),
        // c'est CE refus qui doit préserver la saisie.

        $crawler = $this->client->request('GET', '/vente-directe/nouveau');
        $csrfToken = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        $crawlerRefus = $this->client->request('POST', '/vente-directe/nouveau', [
            'id_client' => $client->getIdClient(),
            'commun' => '0',
            'num_bon_livraison' => 'BL-REFUS-'.substr(uniqid(), -8),
            'date_livraison' => '2026-02-15',
            'lignes' => [
                0 => ['id_produit' => (string) $produit->getIdProduit(), 'quantite' => '999'],
            ],
            '_csrf_token' => $csrfToken,
        ]);

        self::assertResponseIsSuccessful('Un refus métier doit réafficher le formulaire (200), pas rediriger.');
        $page = $this->client->getResponse()->getContent();

        self::assertGreaterThan(
            0,
            $crawlerRefus->filter(sprintf('tr[data-id-produit="%s"]', $produit->getIdProduit()))->count(),
            'Le tableau de lignes doit encore afficher une ligne pour le produit soumis après un refus (pas seulement sa référence dans le message d\'erreur).',
        );
        self::assertStringContainsString(
            $client->getNom(),
            (string) $page,
            'Le nom du client sélectionné doit encore être visible après un refus.',
        );
    }

    private function creerClientJetable(): Client
    {
        $client = new Client();
        $client->setNom('Client HTTP UC-M4-02/03 '.substr(uniqid(), -8));
        $this->entityManager->persist($client);
        $this->entityManager->flush();

        return $client;
    }

    private function creerProduitJetable(Magasin $magasin): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('T4VDH%s%02d', substr(uniqid(), -8), $this->compteur++),
            libelle: 'Produit HTTP UC-M4-02/03',
            description: null,
            idMagasin: $magasin->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.uc-m4-02-t4')->produit;
    }

    private function approvisionnerJetable(Produit $produit, int $quantite): void
    {
        $commande = new SaisirEntreeStockCommande(
            idMagasin: (string) $produit->getMagasin()?->getIdMagasin(),
            idFournisseur: $this->fournisseur->getIdFournisseur(),
            refLivraison: 'APP-T4-VD-'.substr(uniqid(), -8).'-'.$this->compteur++,
            dateAppro: new \DateTimeImmutable('2026-01-01'),
            lignes: [new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        $this->saisirEntreeStockUseCase->execute($commande, 'testeur.uc-m4-02-t4');
    }

    /**
     * @param list<string> $roles
     */
    private function creerUtilisateurJetable(string $prefixe, array $roles): User
    {
        $utilisateur = new User();
        $utilisateur->setEmail(sprintf('t4vd.%s.%s@t.test', $prefixe, substr(uniqid(), -8)));
        $utilisateur->setRoles($roles);
        $utilisateur->setPassword($this->passwordHasher->hashPassword($utilisateur, self::MOT_DE_PASSE));
        $utilisateur->setFirstConnexion(false);

        $this->entityManager->persist($utilisateur);
        $this->entityManager->flush();

        self::assertNotNull($utilisateur->getId(), 'Précondition : l\'utilisateur jetable doit avoir été réellement persisté.');

        return $utilisateur;
    }
}
