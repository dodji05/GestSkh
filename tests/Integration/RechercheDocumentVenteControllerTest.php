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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * Tests d'intégration HTTP des 3 endpoints JSON de
 * `RechercheDocumentVenteController`, consommés par les contrôleurs
 * Stimulus des formulaires de saisie de vente dynamique (spec
 * docs/superpowers/specs/2026-08-23-formulaire-saisie-vente-dynamique-design.md).
 * Referme la dette « `rechercherClients()` — toujours ouvert » et
 * « `creerClientRapide()` — toujours ouvert » (priorité #2 du document de
 * dette de tests).
 *
 * Patron d'authentification et d'isolation suivi à l'identique de
 * `VenteDirecteControllerTest` : `disableReboot()`, transaction DBAL par
 * test avec rollback en tearDown().
 */
final class RechercheDocumentVenteControllerTest extends WebTestCase
{
    private const MOT_DE_PASSE = 'Provisoire-2026-Xk!';

    private KernelBrowser $client;

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private UserPasswordHasherInterface $passwordHasher;

    private CreerModifierProduitUseCase $creerProduitUseCase;

    private SaisirEntreeStockUseCase $saisirEntreeStockUseCase;

    private Magasin $magasin1;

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
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        $this->magasin1 = $magasin1;

        $fournisseur = new Fournisseur();
        $fournisseur->setNomFournisseur('Fournisseur HTTP RechercheDocVente '.substr(uniqid(), -8));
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
     * `rechercherClients()` : `q` de 2+ caractères correspondant à un client
     * existant renvoie 200 avec un tableau contenant `{idClient, nom}` de ce
     * client.
     */
    public function testRechercherClientsAvecDeuxCaracteresOuPlusTrouveLeClient(): void
    {
        $magasinier = $this->creerUtilisateurJetable('rdc-clients', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $client = $this->creerClientJetable('Client Recherche Dynamique '.substr(uniqid(), -8));

        $this->client->request('GET', '/api/vente/clients/recherche?q='.urlencode(substr($client->getNom(), 0, 10)));
        self::assertResponseIsSuccessful();

        $resultats = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($resultats);

        $trouve = null;
        foreach ($resultats as $ligne) {
            if ((int) $ligne['idClient'] === (int) $client->getIdClient()) {
                $trouve = $ligne;
                break;
            }
        }
        self::assertNotNull($trouve, 'Le client créé doit apparaître dans les résultats de recherche.');
        self::assertSame($client->getNom(), $trouve['nom']);
    }

    /**
     * `rechercherClients()` : un `q` d'1 seul caractère renvoie toujours un
     * tableau VIDE, même si un client correspondrait — comportement délégué
     * à `ClientRepository::rechercherParNom()`
     * (`src/Infrastructure/Repository/ClientRepository.php:52`), prouvé ici
     * via HTTP.
     */
    public function testRechercherClientsAvecUnSeulCaractereRenvoieUnTableauVide(): void
    {
        $magasinier = $this->creerUtilisateurJetable('rdc-clients-court', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $client = $this->creerClientJetable('Zzzabcdef Unique '.substr(uniqid(), -8));
        $premiereLettre = mb_substr($client->getNom(), 0, 1);

        $this->client->request('GET', '/api/vente/clients/recherche?q='.urlencode($premiereLettre));
        self::assertResponseIsSuccessful();

        $resultats = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([], $resultats, 'Un q d\'un seul caractère doit toujours renvoyer un tableau vide.');
    }

    /**
     * Un utilisateur non authentifié est refusé (redirection vers le
     * login), même patron et même assertion que
     * `VenteDirecteControllerTest::testUnUtilisateurNonAuthentifieEstRefuse()` :
     * `main` est le seul firewall applicatif (pas de firewall API dédié,
     * `security.yaml`), donc le comportement anonyme est identique sur
     * `/api/...`.
     */
    public function testUnUtilisateurNonAuthentifieEstRefuse(): void
    {
        $this->client->request('GET', '/api/vente/clients/recherche?q=ab');

        self::assertResponseRedirects();
    }

    /**
     * `rechercherProduits()` : `q` correspondant à un produit du magasin de
     * l'utilisateur renvoie 200 avec EXACTEMENT les 4 clés
     * `{idProduit, reference, libelle, quantiteStock}`.
     */
    public function testRechercherProduitsRenvoieLeFormatJsonExact(): void
    {
        $magasinier = $this->creerUtilisateurJetable('rdc-produits', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 7);

        $this->client->request('GET', '/api/vente/produits/recherche?q='.urlencode((string) $produit->getReference()));
        self::assertResponseIsSuccessful();

        $resultats = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($resultats);
        self::assertNotEmpty($resultats, 'Le produit créé doit apparaître dans les résultats de recherche.');

        $ligne = $resultats[0];
        self::assertSame(
            ['idProduit', 'reference', 'libelle', 'quantiteStock'],
            array_keys($ligne),
            'La réponse JSON doit exposer EXACTEMENT ces 4 clés, dans cet ordre.',
        );
        self::assertSame((string) $produit->getIdProduit(), (string) $ligne['idProduit']);
        self::assertSame($produit->getReference(), $ligne['reference']);
        self::assertSame($produit->getLibelle(), $ligne['libelle']);
        self::assertSame('7', (string) $ligne['quantiteStock']);
    }

    /**
     * `creerClientRapide()` : POST JSON valide (nom non vide, CSRF valide)
     * renvoie 201 avec `{idClient, nom}`, et le client existe réellement en
     * base.
     */
    public function testCreerClientRapideAvecUnNomValideCreeLeClient(): void
    {
        $magasinier = $this->creerUtilisateurJetable('rdc-creation-ok', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $nom = 'Client Création Rapide '.substr(uniqid(), -8);

        $this->client->request(
            'POST',
            '/api/vente/clients/creation-rapide',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode([
                'nom' => $nom,
                '_csrf_token' => $this->jetonCsrf(),
            ], JSON_THROW_ON_ERROR),
        );

        self::assertResponseStatusCodeSame(201);

        $corps = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['idClient', 'nom'], array_keys($corps));
        self::assertSame($nom, $corps['nom']);

        $ligne = $this->connection->fetchAssociative('SELECT * FROM Client WHERE IDClient = ?', [$corps['idClient']]);
        self::assertNotFalse($ligne, 'Le client créé via l\'endpoint doit réellement exister en base.');
        self::assertSame($nom, $ligne['Nom']);
    }

    /**
     * `creerClientRapide()` : POST JSON avec `nom` vide renvoie 422 avec
     * `{erreurs: [...]}` contenant le message exact de la contrainte
     * `Assert\NotBlank` de `CreerModifierTiersCommande::$nom`.
     */
    public function testCreerClientRapideAvecUnNomVideEstRefuseParLaValidation(): void
    {
        $magasinier = $this->creerUtilisateurJetable('rdc-creation-nom-vide', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $this->client->request(
            'POST',
            '/api/vente/clients/creation-rapide',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode([
                'nom' => '',
                '_csrf_token' => $this->jetonCsrf(),
            ], JSON_THROW_ON_ERROR),
        );

        self::assertResponseStatusCodeSame(422);

        $corps = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('erreurs', $corps);
        self::assertContains('Le nom est obligatoire.', $corps['erreurs']);
    }

    /**
     * `creerClientRapide()` : RG-REF-07, un nom quasi identique à un client
     * déjà existant renvoie 409 avec `{alerteSimilarite: "..."}`. Paire de
     * noms RÉELLE (pas devinée), reprise de
     * `CreerModifierClientUseCaseTest::testUneCreationAvecUnNomSimilaireEstRefuseeSansConfirmation()`
     * (« Établissements Kouassi et Frères » / « ... Frère », un seul
     * caractère de différence) — un suffixe jetable commun aux deux noms est
     * ajouté pour l'isolation entre exécutions de test, sans affecter le
     * taux de similarité (`similar_text()`, seuil 70 %).
     */
    public function testCreerClientRapideAvecUnNomSimilaireEstRefuseAvec409(): void
    {
        $magasinier = $this->creerUtilisateurJetable('rdc-creation-similarite', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $suffixe = substr(uniqid(), -8);
        $nomExistant = 'Établissements Kouassi et Frères '.$suffixe;
        $nomPropose = 'Établissements Kouassi et Frère '.$suffixe;

        $this->creerClientJetable($nomExistant);

        $this->client->request(
            'POST',
            '/api/vente/clients/creation-rapide',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode([
                'nom' => $nomPropose,
                '_csrf_token' => $this->jetonCsrf(),
            ], JSON_THROW_ON_ERROR),
        );

        self::assertResponseStatusCodeSame(409);

        $corps = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(
            sprintf('Un tiers au nom similaire existe déjà : %s. Créer quand même ?', $nomExistant),
            $corps['alerteSimilarite'],
        );

        $ligne = $this->connection->fetchAssociative('SELECT IDClient FROM Client WHERE Nom = ?', [$nomPropose]);
        self::assertFalse($ligne, 'Tant que la similarité n\'est pas confirmée, rien ne doit avoir été inséré.');
    }

    /**
     * `creerClientRapide()` : un jeton CSRF invalide/absent dans le corps
     * JSON est refusé avec un 403, même patron que les autres endpoints CSRF
     * du projet (`AccessDeniedException` levée explicitement par le
     * contrôleur).
     */
    public function testCreerClientRapideAvecUnJetonCsrfInvalideEstRefuse(): void
    {
        $magasinier = $this->creerUtilisateurJetable('rdc-creation-csrf', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $nom = 'Client CSRF Invalide '.substr(uniqid(), -8);

        $this->client->request(
            'POST',
            '/api/vente/clients/creation-rapide',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode([
                'nom' => $nom,
                '_csrf_token' => 'jeton-invalide',
            ], JSON_THROW_ON_ERROR),
        );

        self::assertResponseStatusCodeSame(403);

        $ligne = $this->connection->fetchAssociative('SELECT IDClient FROM Client WHERE Nom = ?', [$nom]);
        self::assertFalse($ligne, 'Un jeton CSRF invalide doit empêcher toute écriture.');
    }

    /**
     * `creerClientRapide()` : un corps JSON malformé est refusé avec un 400
     * propre (et non une 500 ou une exception non catchée remontant au
     * client de test). Priorité #5 du document de dette.
     */
    public function testUnCorpsJsonMalformeEstRefuseProprementPasUne500(): void
    {
        $utilisateur = $this->creerUtilisateurJetable('json-malforme', ['ROLE_MAGASINIER']);
        $this->client->loginUser($utilisateur);

        $this->client->request(
            'POST',
            '/api/vente/clients/creation-rapide',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            '{ceci n\'est pas du JSON valide',
        );

        self::assertResponseStatusCodeSame(400, 'Un corps JSON malformé doit produire un refus propre (400), pas une 500.');
    }

    /**
     * Même patron que `ImpressionProduitsControllerTest::jetonCsrf()` : ces
     * endpoints JSON n'ont pas de formulaire Twig dont extraire un jeton
     * `_csrf_token`, on le génère donc directement via le manager de
     * jetons, sur la session déjà authentifiée du client de test.
     */
    private function jetonCsrf(): string
    {
        $session = $this->client->getSession();
        self::assertNotNull($session, 'Session de test indisponible — une requête authentifiée préalable est requise.');

        /** @var RequestStack $requestStack */
        $requestStack = self::getContainer()->get('request_stack');
        $requeteFictive = Request::create('/');
        $requeteFictive->setSession($session);
        $requestStack->push($requeteFictive);

        try {
            $jeton = self::getContainer()->get(CsrfTokenManagerInterface::class)
                ->getToken('vente-creation-rapide-client')
                ->getValue();
        } finally {
            $requestStack->pop();
        }

        $session->save();

        return $jeton;
    }

    private function creerClientJetable(?string $nom = null): Client
    {
        $client = new Client();
        $client->setNom($nom ?? 'Client HTTP RechercheDocVente '.substr(uniqid(), -8));
        $this->entityManager->persist($client);
        $this->entityManager->flush();

        return $client;
    }

    private function creerProduitJetable(Magasin $magasin): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('T2RDV%s%02d', substr(uniqid(), -8), $this->compteur++),
            libelle: 'Produit HTTP RechercheDocVente',
            description: null,
            idMagasin: $magasin->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.t2-rdv')->produit;
    }

    private function approvisionnerJetable(Produit $produit, int $quantite): void
    {
        $commande = new SaisirEntreeStockCommande(
            idMagasin: (string) $produit->getMagasin()?->getIdMagasin(),
            idFournisseur: $this->fournisseur->getIdFournisseur(),
            refLivraison: 'APP-T2-RDV-'.substr(uniqid(), -8).'-'.$this->compteur++,
            dateAppro: new \DateTimeImmutable('2026-01-01'),
            lignes: [new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        $this->saisirEntreeStockUseCase->execute($commande, 'testeur.t2-rdv');
    }

    /**
     * @param list<string> $roles
     */
    private function creerUtilisateurJetable(string $prefixe, array $roles): User
    {
        $utilisateur = new User();
        $utilisateur->setEmail(sprintf('t2rdv.%s.%s@t.test', $prefixe, substr(uniqid(), -8)));
        $utilisateur->setRoles($roles);
        $utilisateur->setPassword($this->passwordHasher->hashPassword($utilisateur, self::MOT_DE_PASSE));
        $utilisateur->setFirstConnexion(false);

        $this->entityManager->persist($utilisateur);
        $this->entityManager->flush();

        self::assertNotNull($utilisateur->getId(), 'Précondition : l\'utilisateur jetable doit avoir été réellement persisté.');

        return $utilisateur;
    }
}
