<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerModifierProduitCommande;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * UC-M2-06 — test HTTP léger de l'écran de rattrapage des codes-barres.
 * Premier consommateur RÉEL de `Permission::GENERER_CODES_BARRES` (admin
 * seul).
 *
 * Même patron d'isolation que `TransfertProduitControllerTest` :
 * `disableReboot()`, rollback DBAL en tearDown().
 *
 * Vérification exhaustive hors périmètre : Tâche 10.
 */
final class ProduitCodesBarresControllerTest extends WebTestCase
{
    private const MOT_DE_PASSE = 'Provisoire-2026-Xk!';

    private KernelBrowser $client;

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private UserPasswordHasherInterface $passwordHasher;

    private CreerModifierProduitUseCase $creerProduitUseCase;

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
     * La matrice réserve GENERER_CODES_BARRES à l'administrateur (SFD
     * UC-M2-06 : « Acteur : administrateur ») : un secrétaire — pourtant
     * autorisé à créer/modifier un produit — doit être refusé (403).
     */
    public function testUnSecretaireEstRefuseSurLEcranDeRattrapage(): void
    {
        $utilisateur = $this->creerUtilisateurJetable('cb-refus', ['ROLE_SECRETAIRE']);
        $this->client->loginUser($utilisateur);

        $this->client->request('GET', '/produits/codes-barres');

        self::assertResponseStatusCodeSame(403, 'GENERER_CODES_BARRES est réservée à l\'administrateur.');
    }

    /**
     * Parcours nominal de bout en bout via de vraies requêtes HTTP : un
     * administrateur voit un produit sans code-barre listé, le sélectionne
     * et le régénère — le produit se retrouve réellement avec un nouveau
     * code EAN-13 en base, avec son entrée d'audit.
     */
    public function testUnAdministrateurRegenereUnCodeBarreManquantDeBoutEnBout(): void
    {
        $admin = $this->creerUtilisateurJetable('cb-admin', ['ROLE_ADMIN']);
        $this->client->loginUser($admin);

        $produit = $this->creerProduitJetable();
        $produit->setCodeBarreProduit(null);
        $this->entityManager->flush();

        $crawler = $this->client->request('GET', '/produits/codes-barres');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString($produit->getReference(), $crawler->filter('body')->text());

        $formulaire = $crawler->selectButton('Générer les codes-barres sélectionnés')->form([
            'ids_produits' => [(string) $produit->getIdProduit() => '1'],
        ]);

        $this->client->submit($formulaire);
        self::assertResponseRedirects('/produits/codes-barres');

        $ligne = $this->connection->fetchAssociative(
            'SELECT code_barre_produit FROM Produit WHERE IDProduit = ?',
            [$produit->getIdProduit()],
        );
        self::assertNotFalse($ligne);
        self::assertMatchesRegularExpression(
            '/^2\d{12}$/',
            (string) $ligne['code_barre_produit'],
            'Le produit doit avoir reçu un code-barre EAN-13 interne réel.',
        );

        $lignesAudit = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Entite = ? AND IDEntite = ? ORDER BY IDAudit ASC',
            ['Produit', $produit->getIdProduit()],
        );
        self::assertSame('MODIFICATION', $lignesAudit[count($lignesAudit) - 1]['Action']);
        self::assertSame('Rattrapage code-barre', $lignesAudit[count($lignesAudit) - 1]['Motif']);

        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
    }

    /**
     * Révision v2.6 (docs/00_REVISION_v2.6_Regeneration_Codes_Barres_Doublons.md) :
     * le bouton « Tout régénérer » traite en un clic TOUS les candidats
     * affichés — ici un produit sans code ET les deux membres d'un groupe
     * en doublon — sans dépendre des cases à cocher soumises.
     */
    public function testUnAdministrateurUtiliseToutRegenererPourTraiterTousLesCandidats(): void
    {
        $admin = $this->creerUtilisateurJetable('cb-tout', ['ROLE_ADMIN']);
        $this->client->loginUser($admin);

        $sansCode = $this->creerProduitJetable();
        $sansCode->setCodeBarreProduit(null);

        $codePartage = '2000000000017';
        $doublon1 = $this->creerProduitJetable();
        $doublon1->setCodeBarreProduit($codePartage);
        $doublon1->setSaisiLe(new \DateTimeImmutable('-2 days'));
        $doublon2 = $this->creerProduitJetable();
        $doublon2->setCodeBarreProduit($codePartage);
        $doublon2->setSaisiLe(new \DateTimeImmutable('-1 days'));

        $this->entityManager->flush();

        $crawler = $this->client->request('GET', '/produits/codes-barres');
        self::assertResponseIsSuccessful();

        $formulaire = $crawler->selectButton('Tout régénérer')->form();
        $this->client->submit($formulaire);

        self::assertResponseRedirects('/produits/codes-barres');

        $ligneSansCode = $this->connection->fetchAssociative('SELECT code_barre_produit FROM Produit WHERE IDProduit = ?', [$sansCode->getIdProduit()]);
        $ligneDoublon1 = $this->connection->fetchAssociative('SELECT code_barre_produit FROM Produit WHERE IDProduit = ?', [$doublon1->getIdProduit()]);
        $ligneDoublon2 = $this->connection->fetchAssociative('SELECT code_barre_produit FROM Produit WHERE IDProduit = ?', [$doublon2->getIdProduit()]);

        self::assertMatchesRegularExpression('/^2\d{12}$/', (string) $ligneSansCode['code_barre_produit']);
        self::assertNotSame($codePartage, $ligneDoublon1['code_barre_produit'], 'Le premier membre du doublon doit avoir été régénéré.');
        self::assertNotSame($codePartage, $ligneDoublon2['code_barre_produit'], 'Le second membre du doublon doit avoir été régénéré.');
        self::assertNotSame(
            $ligneDoublon1['code_barre_produit'],
            $ligneDoublon2['code_barre_produit'],
            'Les deux membres du doublon doivent avoir reçu des codes distincts.',
        );
    }

    private function creerProduitJetable(): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('T5CTRL%s%02d', substr(uniqid(), -8), $this->compteur++),
            libelle: 'Produit jetable UC-M2-06 (contrôleur)',
            description: null,
            idMagasin: $this->magasin1->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.uc-m2-06-ctrl')->produit;
    }

    /**
     * @param list<string> $roles
     */
    private function creerUtilisateurJetable(string $prefixe, array $roles): User
    {
        $utilisateur = new User();
        $utilisateur->setEmail(sprintf('t5.%s.%s@t.test', $prefixe, substr(uniqid(), -8)));
        $utilisateur->setRoles($roles);
        $utilisateur->setPassword($this->passwordHasher->hashPassword($utilisateur, self::MOT_DE_PASSE));
        $utilisateur->setFirstConnexion(false);

        $this->entityManager->persist($utilisateur);
        $this->entityManager->flush();

        self::assertNotNull($utilisateur->getId(), 'Précondition : l\'utilisateur jetable doit avoir été réellement persisté.');

        return $utilisateur;
    }
}
