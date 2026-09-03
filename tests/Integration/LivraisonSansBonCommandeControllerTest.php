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
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * UC-M4-02/03 (Tâche 6 du sous-lot ③ du module M4) — test HTTP réel de
 * `LivraisonSansBonCommandeController::nouveau()`. `ValiderLivraisonSansBonCommandeUseCaseTest`
 * appelle le use case directement et ne peut donc pas prouver le
 * cloisonnement en écriture (défense en profondeur posée dans le
 * CONTRÔLEUR, pas dans le use case) ni les permissions réelles
 * (`PermissionVoter`).
 *
 * Patron suivi à l'identique : `VenteDirecteControllerTest` (sous-lot ②,
 * déjà mergé dans `main`) — client HTTP Symfony, authentification par
 * rôle, CSRF réel extrait du formulaire GET, assertions HTTP + SQL
 * directes.
 *
 * ISOLATION — même patron : `disableReboot()` pour garder une seule
 * connexion DBAL sur toute la séquence de requêtes, et un rollback en
 * tearDown().
 */
final class LivraisonSansBonCommandeControllerTest extends WebTestCase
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
        $fournisseur->setNomFournisseur('Fournisseur HTTP T6 UC-M4-02/03 '.substr(uniqid(), -8));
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
     * login), même patron que `VenteDirecteControllerTest::testUnUtilisateurNonAuthentifieEstRefuse()`.
     */
    public function testUnUtilisateurNonAuthentifieEstRefuse(): void
    {
        $this->client->request('GET', '/livraison-sans-bc/nouveau');

        self::assertResponseRedirects();
    }

    /**
     * Permission `Permission::LIVRAISON_SANS_BC` : accordée aux TROIS rôles
     * de la matrice (ROLE_MAGASINIER, ROLE_SECRETAIRE, ROLE_ADMIN). Preuve
     * POSITIVE (pas de 403) pour chacun, en GET (accès à l'écran) ET en POST
     * (parcours complet).
     */
    public function testLesTroisRolesDeLaMatricePeuventAccederEtSoumettre(): void
    {
        foreach ([['ROLE_MAGASINIER', 'magasinier'], ['ROLE_SECRETAIRE', 'secretaire'], ['ROLE_ADMIN', 'admin']] as [$role, $label]) {
            $utilisateur = $this->creerUtilisateurJetable('livraison-sans-bc-'.$label, [$role]);
            if ('ROLE_ADMIN' !== $role) {
                $magasin1 = $this->entityManager->find(Magasin::class, $this->magasin1->getIdMagasin());
                self::assertInstanceOf(Magasin::class, $magasin1);
                $utilisateur->setMagasin($magasin1);
                $this->entityManager->flush();
            }
            $this->client->loginUser($utilisateur);

            $client = $this->creerClientJetable();
            $produit = $this->creerProduitJetable($this->magasin1);
            $this->approvisionnerJetable($produit, 10);

            $crawler = $this->client->request('GET', '/livraison-sans-bc/nouveau');
            self::assertResponseIsSuccessful(sprintf('LIVRAISON_SANS_BC doit être accessible en lecture pour %s (pas de 403).', $label));

            $numBonLivraison = 'BL-SBC-ROLE-'.$label.'-'.substr(uniqid(), -8);
            $csrfToken = $crawler->filter('input[name="_csrf_token"]')->attr('value');

            $this->client->request('POST', '/livraison-sans-bc/nouveau', [
                'id_client' => $client->getIdClient(),
                'commun' => '0',
                'num_bon_livraison' => $numBonLivraison,
                'date_livraison' => '2026-02-15',
                'lignes' => [
                    0 => ['id_produit' => (string) $produit->getIdProduit(), 'quantite' => '4'],
                ],
                '_csrf_token' => $csrfToken,
            ]);

            self::assertTrue($this->client->getResponse()->isRedirect(), sprintf('LIVRAISON_SANS_BC doit permettre à %s de soumettre par POST (pas de 403).', $label));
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
     * Cloisonnement (défense en profondeur posée dans le CONTRÔLEUR) : un
     * magasinier rattaché au magasin 1 qui soumet, via une requête forgée,
     * un produit du magasin 2, SANS cocher `commun`, est refusé avec un 403
     * — AVANT tout appel au use case. Rien n'est écrit.
     */
    public function testUnProduitHorsPerimetreEstRefuseMemeSansCommun(): void
    {
        $magasinier = $this->creerUtilisateurJetable('sbc-perimetre', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $client = $this->creerClientJetable();
        $produitMagasin2 = $this->creerProduitJetable($this->magasin2);
        $this->approvisionnerJetable($produitMagasin2, 10);

        $crawler = $this->client->request('GET', '/livraison-sans-bc/nouveau');
        self::assertResponseIsSuccessful();

        $csrfToken = $crawler->filter('input[name="_csrf_token"]')->attr('value');
        $numBonLivraison = 'BL-SBC-HORS-PERIMETRE-'.substr(uniqid(), -8);

        $this->client->request('POST', '/livraison-sans-bc/nouveau', [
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
     * Même cloisonnement, mais avec `commun=1` et AU MOINS une ligne dans le
     * périmètre de l'utilisateur : le contrôle en défense en profondeur est
     * LEVÉ pour un non-admin (RG-VTE-04, portée par le use case, autorise
     * déjà le mélange de magasins dans ce cas) — la soumission avec des
     * produits des deux magasins doit réussir (pas de 403).
     */
    public function testUnMagasinierNonAdminPeutSoumettreUnDocumentCommunAvecLesDeuxMagasins(): void
    {
        $magasinier = $this->creerUtilisateurJetable('sbc-commun', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $client = $this->creerClientJetable();
        $produitMagasin1 = $this->creerProduitJetable($this->magasin1);
        $produitMagasin2 = $this->creerProduitJetable($this->magasin2);
        $this->approvisionnerJetable($produitMagasin1, 10);
        $this->approvisionnerJetable($produitMagasin2, 10);

        $crawler = $this->client->request('GET', '/livraison-sans-bc/nouveau');
        self::assertResponseIsSuccessful();

        $csrfToken = $crawler->filter('input[name="_csrf_token"]')->attr('value');
        $numBonLivraison = 'BL-SBC-COMMUN-'.substr(uniqid(), -8);

        $this->client->request('POST', '/livraison-sans-bc/nouveau', [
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

        self::assertTrue($this->client->getResponse()->isRedirect(), 'Un document commun avec au moins une ligne dans le périmètre doit réussir (pas de 403).');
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
     * Fix I-1 (reproduit ici, Tâche 2 du sous-lot ③) — symétrique NÉGATIF de
     * `testUnMagasinierNonAdminPeutSoumettreUnDocumentCommunAvecLesDeuxMagasins()` :
     * un magasinier rattaché au magasin 1 qui soumet, `commun=1`,
     * UNIQUEMENT des produits du magasin 2 (aucune ligne dans son propre
     * périmètre) est refusé avec un 403 — le fait que `commun` soit coché ne
     * lève PLUS totalement le contrôle. Rien n'est écrit.
     */
    public function testUnMagasinierNonAdminEstRefuseSiCommunMaisAucuneLigneDansSonPerimetre(): void
    {
        $magasinier = $this->creerUtilisateurJetable('sbc-commun-hors-perimetre', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $client = $this->creerClientJetable();
        $produitMagasin2A = $this->creerProduitJetable($this->magasin2);
        $produitMagasin2B = $this->creerProduitJetable($this->magasin2);
        $this->approvisionnerJetable($produitMagasin2A, 10);
        $this->approvisionnerJetable($produitMagasin2B, 10);

        $crawler = $this->client->request('GET', '/livraison-sans-bc/nouveau');
        self::assertResponseIsSuccessful();

        $csrfToken = $crawler->filter('input[name="_csrf_token"]')->attr('value');
        $numBonLivraison = 'BL-SBC-COMMUN-HORS-PERIM-'.substr(uniqid(), -8);

        $this->client->request('POST', '/livraison-sans-bc/nouveau', [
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
     * Lien de création de client à la volée réellement présent dans le HTML
     * rendu.
     */
    public function testLeLienDeCreationDeClientALaVoleeEstPresent(): void
    {
        $magasinier = $this->creerUtilisateurJetable('sbc-lien-client', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $crawler = $this->client->request('GET', '/livraison-sans-bc/nouveau');
        self::assertResponseIsSuccessful();

        $lien = $crawler->filter('a[href="/tiers/clients/nouveau"]');
        self::assertCount(1, $lien, 'Le lien de création de client à la volée doit être présent dans le formulaire.');
    }

    /**
     * Parcours nominal bout en bout : soumission HTTP complète (client
     * existant, une ligne, `numBonLivraison`) — la Commande (type SBC, non
     * régularisée) ET le BonLivraison sont réellement créés en base, et le
     * stock est réellement décrémenté. Assertions SQL directes, chemin HTTP
     * complet (extraction de requête, CSRF, redirection) sous test.
     */
    public function testUneSoumissionHttpNominaleCreeLeBcEtLeBlEtDecrementeLeStock(): void
    {
        $secretaire = $this->creerUtilisateurJetable('sbc-nominal', ['ROLE_SECRETAIRE']);
        $secretaire->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($secretaire);

        $client = $this->creerClientJetable();
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 30);

        $crawler = $this->client->request('GET', '/livraison-sans-bc/nouveau');
        self::assertResponseIsSuccessful();

        $csrfToken = $crawler->filter('input[name="_csrf_token"]')->attr('value');
        $numBonLivraison = 'BL-SBC-NOMINAL-'.substr(uniqid(), -8);
        $numFactureSoumis = 'FACT-E2E-'.substr(uniqid(), -8);
        $numProformaSoumis = 'PRO-E2E-'.substr(uniqid(), -8);
        $aujourdhui = new \DateTimeImmutable();

        $this->client->request('POST', '/livraison-sans-bc/nouveau', [
            'id_client' => $client->getIdClient(),
            'commun' => '0',
            'num_bon_livraison' => $numBonLivraison,
            'date_livraison' => '2026-02-15',
            'num_facture' => $numFactureSoumis,
            'num_proforma' => $numProformaSoumis,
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
        self::assertSame($numProformaSoumis, $bonLivraison['NumFactureProfomat']);
        self::assertSame('2026-02-15', (string) $bonLivraison['DateLivraison'], 'La date de livraison SAISIE doit être persistée, pas la date système.');

        $commande = $this->connection->fetchAssociative(
            'SELECT * FROM Commande WHERE IDCommande = ?',
            [$bonLivraison['IDCommande']],
        );
        self::assertNotFalse($commande, 'La Commande (BC auto-généré) doit avoir été insérée.');
        self::assertSame('SBC', $commande['type'], 'Type SBC, Cas 2.');
        self::assertSame(0, (int) $commande['EstRegularise'], 'Le BC auto-généré du Cas 2 n\'est PAS régularisé immédiatement (contrairement au Cas 3).');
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

        // La commande apparaît dans la liste « à régulariser » — testé plus
        // en détail dans `RegularisationControllerTest`, ici uniquement une
        // vérification directe que le listing la retrouve.
        $enAttente = $this->connection->fetchAllAssociative(
            'SELECT IDCommande FROM Commande WHERE Esttraite = 1 AND EstCompleted = 0 AND EstRegularise = 0 AND type = ? AND IDCommande = ?',
            ['SBC', $bonLivraison['IDCommande']],
        );
        self::assertCount(1, $enAttente, 'Le BC généré doit apparaître dans les critères SQL de la liste "à régulariser".');
    }

    /**
     * Dette de tests, priorité #7 : sur un rejet métier (ici
     * `StockInsuffisantException`, RG-VTE-21 — le produit soumis n'a reçu
     * AUCUN approvisionnement, la quantité demandée de 999 ne peut donc pas
     * être servie), le formulaire réaffiché doit conserver le tableau de
     * lignes ET le nom du client tels que saisis, même patron RG-VTE-10 déjà
     * corrigé sur `CommandeController::nouveau()`/`VenteDirecteController::nouveau()`.
     */
    public function testUnRefusMetierEnPostPreserveLesLignesEtLeNomDuClient(): void
    {
        $secretaire = $this->creerUtilisateurJetable('sbc-preserve-refus', ['ROLE_SECRETAIRE']);
        $secretaire->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($secretaire);

        $client = $this->creerClientJetable();
        $produit = $this->creerProduitJetable($this->magasin1);
        // PAS d'approvisionnement : la soumission doit être refusée (stock insuffisant),
        // c'est CE refus qui doit préserver la saisie.

        $crawler = $this->client->request('GET', '/livraison-sans-bc/nouveau');
        $csrfToken = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        $crawlerRefus = $this->client->request('POST', '/livraison-sans-bc/nouveau', [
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
        $client->setNom('Client HTTP UC-M4-02/03 T6 '.substr(uniqid(), -8));
        $this->entityManager->persist($client);
        $this->entityManager->flush();

        return $client;
    }

    private function creerProduitJetable(Magasin $magasin): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('T6SBC%s%02d', substr(uniqid(), -8), $this->compteur++),
            libelle: 'Produit HTTP UC-M4-02/03 T6',
            description: null,
            idMagasin: $magasin->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.uc-m4-02-t6')->produit;
    }

    private function approvisionnerJetable(Produit $produit, int $quantite): void
    {
        $commande = new SaisirEntreeStockCommande(
            idMagasin: (string) $produit->getMagasin()?->getIdMagasin(),
            idFournisseur: $this->fournisseur->getIdFournisseur(),
            refLivraison: 'APP-T6-SBC-'.substr(uniqid(), -8).'-'.$this->compteur++,
            dateAppro: new \DateTimeImmutable('2026-01-01'),
            lignes: [new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        $this->saisirEntreeStockUseCase->execute($commande, 'testeur.uc-m4-02-t6');
    }

    /**
     * @param list<string> $roles
     */
    private function creerUtilisateurJetable(string $prefixe, array $roles): User
    {
        $utilisateur = new User();
        $utilisateur->setEmail(sprintf('t6sbc.%s.%s@t.test', $prefixe, substr(uniqid(), -8)));
        $utilisateur->setRoles($roles);
        $utilisateur->setPassword($this->passwordHasher->hashPassword($utilisateur, self::MOT_DE_PASSE));
        $utilisateur->setFirstConnexion(false);

        $this->entityManager->persist($utilisateur);
        $this->entityManager->flush();

        self::assertNotNull($utilisateur->getId(), 'Précondition : l\'utilisateur jetable doit avoir été réellement persisté.');

        return $utilisateur;
    }
}
