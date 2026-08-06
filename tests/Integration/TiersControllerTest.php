<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Domain\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * UC-M2-03 — test HTTP léger du contrôleur `TiersController` : câblage de
 * `Permission::GERER_TIERS` (secrétaire + admin), parcours nominal de
 * création d'un client et d'un fournisseur, et le flux d'alerte non
 * bloquante RG-REF-07 (soumission initiale refusée → case « confirmer
 * malgré la similarité » cochée → seconde soumission acceptée).
 *
 * Même patron d'isolation que `ProduitControllerTest`/`TransfertProduitControllerTest` :
 * `disableReboot()`, rollback DBAL en tearDown().
 *
 * Vérification exhaustive hors périmètre : Tâche 11.
 */
final class TiersControllerTest extends WebTestCase
{
    private const MOT_DE_PASSE = 'Provisoire-2026-Xk!';

    private KernelBrowser $client;

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private UserPasswordHasherInterface $passwordHasher;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->passwordHasher = self::getContainer()->get(UserPasswordHasherInterface::class);

        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testUnMagasinierEstRefuseSurLaListeDesTiers(): void
    {
        $utilisateur = $this->creerUtilisateurJetable('tiers-refus', ['ROLE_MAGASINIER']);
        $this->client->loginUser($utilisateur);

        $this->client->request('GET', '/tiers');

        self::assertResponseStatusCodeSame(403, 'GERER_TIERS est réservée au secrétaire et à l\'administrateur.');
    }

    public function testUnSecretaireCreeUnClientDeBoutEnBout(): void
    {
        $secretaire = $this->creerUtilisateurJetable('tiers-client', ['ROLE_SECRETAIRE']);
        $this->client->loginUser($secretaire);

        $crawler = $this->client->request('GET', '/tiers/clients/nouveau');
        self::assertResponseIsSuccessful();

        $nom = 'Client HTTP '.substr(uniqid(), -8);

        $formulaire = $crawler->selectButton('Enregistrer')->form([
            'nom' => $nom,
            'numero_ifu' => '1122334455',
            'telephone' => '0102030405',
            'email' => 'client-http@exemple.test',
            'code_client' => 'CL-HTTP',
        ]);

        $this->client->submit($formulaire);

        self::assertResponseRedirects('/tiers', 302, 'Une création réussie doit rediriger vers la liste.');

        $ligne = $this->connection->fetchAssociative('SELECT * FROM Client WHERE Nom = ?', [$nom]);
        self::assertNotFalse($ligne, 'Le client doit avoir été réellement inséré.');
        self::assertSame('CL-HTTP', $ligne['Codeclient']);

        $lignesAudit = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Entite = ? AND IDEntite = ?',
            ['Client', $ligne['IDClient']],
        );
        self::assertCount(1, $lignesAudit);
        self::assertSame('CREATION', $lignesAudit[0]['Action']);
    }

    public function testUnSecretaireCreeUnFournisseurDeBoutEnBout(): void
    {
        $secretaire = $this->creerUtilisateurJetable('tiers-fournisseur', ['ROLE_SECRETAIRE']);
        $this->client->loginUser($secretaire);

        $crawler = $this->client->request('GET', '/tiers/fournisseurs/nouveau');
        self::assertResponseIsSuccessful();

        $nom = 'Fournisseur HTTP '.substr(uniqid(), -8);

        $formulaire = $crawler->selectButton('Enregistrer')->form([
            'nom' => $nom,
            'numero_ifu' => '5544332211',
            'telephone' => '0708091011',
            'observations' => 'Observation saisie via HTTP.',
        ]);

        $this->client->submit($formulaire);

        self::assertResponseRedirects('/tiers', 302);

        $ligne = $this->connection->fetchAssociative('SELECT * FROM Fournisseur WHERE NomFourniseur = ?', [$nom]);
        self::assertNotFalse($ligne, 'Le fournisseur doit avoir été réellement inséré.');
        self::assertSame('Observation saisie via HTTP.', $ligne['Observations']);
    }

    /**
     * RG-REF-07 de bout en bout : une première soumission dont le nom est
     * similaire à un client déjà existant est REFUSÉE (le formulaire est
     * réaffiché, 200, avec le message exact de la matrice des règles et une
     * case à cocher « confirmer malgré la similarité »). Cocher cette case
     * et soumettre à nouveau enregistre normalement.
     */
    public function testLAlerteDeSimilariteEstNonBloquanteDeBoutEnBout(): void
    {
        $secretaire = $this->creerUtilisateurJetable('tiers-similarite', ['ROLE_SECRETAIRE']);
        $this->client->loginUser($secretaire);

        $suffixe = substr(uniqid(), -8);
        $nomExistant = 'Grande Quincaillerie du Littoral '.$suffixe;

        $crawlerCreation = $this->client->request('GET', '/tiers/clients/nouveau');
        $formulaireInitial = $crawlerCreation->selectButton('Enregistrer')->form(['nom' => $nomExistant]);
        $this->client->submit($formulaireInitial);
        self::assertResponseRedirects('/tiers');

        // Nom quasiment identique (un seul caractère de différence) : doit
        // déclencher RG-REF-07 à la première soumission.
        $nomSimilaire = 'Grande Quincaillerie du Littora '.$suffixe;

        $crawlerNouveau = $this->client->request('GET', '/tiers/clients/nouveau');
        $formulaireSimilaire = $crawlerNouveau->selectButton('Enregistrer')->form(['nom' => $nomSimilaire]);
        $crawlerAlerte = $this->client->submit($formulaireSimilaire);

        self::assertResponseIsSuccessful('Le formulaire doit être réaffiché (200), pas une redirection.');
        self::assertStringContainsString(
            sprintf('Un tiers au nom similaire existe déjà : %s. Créer quand même ?', $nomExistant),
            $crawlerAlerte->filter('body')->text(),
            'Le message exact de la matrice des règles (RG-REF-07) doit apparaître.',
        );

        $ligneAvantConfirmation = $this->connection->fetchAssociative('SELECT IDClient FROM Client WHERE Nom = ?', [$nomSimilaire]);
        self::assertFalse($ligneAvantConfirmation, 'Rien ne doit être inséré tant que la similarité n\'est pas confirmée.');

        $formulaireConfirmation = $crawlerAlerte->selectButton('Enregistrer')->form();
        $formulaireConfirmation['confirmer_malgre_similarite']->tick();
        $this->client->submit($formulaireConfirmation);

        self::assertResponseRedirects('/tiers', 302, 'La seconde soumission, confirmée, doit enregistrer normalement.');

        $ligneApresConfirmation = $this->connection->fetchAssociative('SELECT IDClient FROM Client WHERE Nom = ?', [$nomSimilaire]);
        self::assertNotFalse($ligneApresConfirmation, 'Le client doit avoir été inséré après confirmation malgré la similarité.');
    }

    /**
     * RG-REF-07 de bout en bout, côté FOURNISSEUR cette fois : le test
     * `testLAlerteDeSimilariteEstNonBloquanteDeBoutEnBout()` ci-dessus ne
     * prouve le flux non bloquant en conditions HTTP réelles que pour un
     * client. Le use case fournisseur a le même comportement
     * (`CreerModifierFournisseurUseCaseTest`), mais jamais via une vraie
     * soumission du formulaire `/tiers/fournisseurs/nouveau`. La colonne
     * réelle est `Fournisseur.NomFourniseur` (faute d'orthographe figée,
     * cf. CLAUDE.md), le champ de formulaire reste `nom`.
     */
    public function testLAlerteDeSimilariteEstNonBloquanteDeBoutEnBoutPourUnFournisseur(): void
    {
        $secretaire = $this->creerUtilisateurJetable('tiers-similarite-fournisseur', ['ROLE_SECRETAIRE']);
        $this->client->loginUser($secretaire);

        $suffixe = substr(uniqid(), -8);
        $nomExistant = 'Menuiserie Générale du Port '.$suffixe;

        $crawlerCreation = $this->client->request('GET', '/tiers/fournisseurs/nouveau');
        $formulaireInitial = $crawlerCreation->selectButton('Enregistrer')->form(['nom' => $nomExistant]);
        $this->client->submit($formulaireInitial);
        self::assertResponseRedirects('/tiers');

        // Nom quasiment identique (un seul caractère de différence) : doit
        // déclencher RG-REF-07 à la première soumission.
        $nomSimilaire = 'Menuiserie Générale du Por '.$suffixe;

        $crawlerNouveau = $this->client->request('GET', '/tiers/fournisseurs/nouveau');
        $formulaireSimilaire = $crawlerNouveau->selectButton('Enregistrer')->form(['nom' => $nomSimilaire]);
        $crawlerAlerte = $this->client->submit($formulaireSimilaire);

        self::assertResponseIsSuccessful('Le formulaire doit être réaffiché (200), pas une redirection.');
        self::assertStringContainsString(
            sprintf('Un tiers au nom similaire existe déjà : %s. Créer quand même ?', $nomExistant),
            $crawlerAlerte->filter('body')->text(),
            'Le message exact de la matrice des règles (RG-REF-07) doit apparaître, identique côté fournisseur.',
        );

        $ligneAvantConfirmation = $this->connection->fetchAssociative('SELECT IDFournisseur FROM Fournisseur WHERE NomFourniseur = ?', [$nomSimilaire]);
        self::assertFalse($ligneAvantConfirmation, 'Rien ne doit être inséré tant que la similarité n\'est pas confirmée.');

        $formulaireConfirmation = $crawlerAlerte->selectButton('Enregistrer')->form();
        $formulaireConfirmation['confirmer_malgre_similarite']->tick();
        $this->client->submit($formulaireConfirmation);

        self::assertResponseRedirects('/tiers', 302, 'La seconde soumission, confirmée, doit enregistrer normalement.');

        $ligneApresConfirmation = $this->connection->fetchAssociative('SELECT IDFournisseur FROM Fournisseur WHERE NomFourniseur = ?', [$nomSimilaire]);
        self::assertNotFalse($ligneApresConfirmation, 'Le fournisseur doit avoir été inséré après confirmation malgré la similarité.');
    }

    /**
     * @param list<string> $roles
     */
    private function creerUtilisateurJetable(string $prefixe, array $roles): User
    {
        $utilisateur = new User();
        $utilisateur->setEmail(sprintf('t6.%s.%s@t.test', $prefixe, substr(uniqid(), -8)));
        $utilisateur->setRoles($roles);
        $utilisateur->setPassword($this->passwordHasher->hashPassword($utilisateur, self::MOT_DE_PASSE));
        $utilisateur->setFirstConnexion(false);

        $this->entityManager->persist($utilisateur);
        $this->entityManager->flush();

        self::assertNotNull($utilisateur->getId(), 'Précondition : l\'utilisateur jetable doit avoir été réellement persisté.');

        return $utilisateur;
    }
}
