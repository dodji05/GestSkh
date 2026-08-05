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
 * UC-M2-05 — test HTTP léger du parcours de transfert (sélection →
 * récapitulatif → confirmation) et de l'historique. Premier consommateur RÉEL
 * de `Permission::TRANSFERER_PRODUIT` (admin seul, décision #1).
 *
 * Même patron d'isolation que `ProduitControllerTest` : `disableReboot()`,
 * rollback DBAL en tearDown().
 *
 * Vérification exhaustive hors périmètre : Tâche 10.
 */
final class TransfertProduitControllerTest extends WebTestCase
{
    private const MOT_DE_PASSE = 'Provisoire-2026-Xk!';

    private KernelBrowser $client;

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private UserPasswordHasherInterface $passwordHasher;

    private CreerModifierProduitUseCase $creerProduitUseCase;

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

    /**
     * La matrice des permissions réserve TRANSFERER_PRODUIT à
     * l'administrateur (décision #1) : un secrétaire authentifié — pourtant
     * autorisé à créer/modifier un produit — doit être refusé (403) sur
     * l'écran de sélection du transfert.
     */
    public function testUnSecretaireEstRefuseSurLaSelectionDuTransfert(): void
    {
        $utilisateur = $this->creerUtilisateurJetable('transfert-refus', ['ROLE_SECRETAIRE']);
        $this->client->loginUser($utilisateur);

        $this->client->request('GET', '/produits/transfert');

        self::assertResponseStatusCodeSame(403, 'TRANSFERER_PRODUIT est réservée à l\'administrateur.');
    }

    /**
     * Idem pour l'historique : écran dédié à cette fonctionnalité, protégé
     * par la même permission.
     */
    public function testUnMagasinierEstRefuseSurLHistorique(): void
    {
        $utilisateur = $this->creerUtilisateurJetable('transfert-histo-refus', ['ROLE_MAGASINIER']);
        $this->client->loginUser($utilisateur);

        $this->client->request('GET', '/produits/transfert/historique');

        self::assertResponseStatusCodeSame(403);
    }

    /**
     * Parcours nominal de bout en bout, via de vraies requêtes HTTP : un
     * administrateur sélectionne un produit du magasin 1, obtient le
     * récapitulatif, le confirme avec un jeton CSRF réel, et le produit se
     * retrouve réellement transféré vers le magasin 2 en base.
     */
    public function testUnAdministrateurTransfereUnProduitDeBoutEnBout(): void
    {
        $admin = $this->creerUtilisateurJetable('transfert-admin', ['ROLE_ADMIN']);
        $this->client->loginUser($admin);

        $produit = $this->creerProduitJetable($this->magasin1);

        $crawler = $this->client->request('GET', '/produits/transfert');
        self::assertResponseIsSuccessful();

        $formulaireSelection = $crawler->selectButton('Voir le récapitulatif')->form([
            'id_magasin_destination' => $this->magasin2->getIdMagasin(),
            'ids_produits' => [(string) $produit->getIdProduit() => '1'],
        ]);

        $crawlerRecap = $this->client->submit($formulaireSelection);
        self::assertResponseIsSuccessful('Le récapitulatif doit s\'afficher (200), pas de redirection.');
        self::assertStringContainsString($produit->getReference(), $crawlerRecap->filter('body')->text());

        $formulaireConfirmation = $crawlerRecap->selectButton('Confirmer le transfert')->form();
        $this->client->submit($formulaireConfirmation);

        self::assertResponseRedirects('/produits', 302, 'Une confirmation réussie doit rediriger vers la liste.');

        $ligne = $this->connection->fetchAssociative('SELECT IDMagasin FROM Produit WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertNotFalse($ligne);
        self::assertSame(
            $this->magasin2->getIdMagasin(),
            (string) $ligne['IDMagasin'],
            'Le produit doit avoir été réellement transféré vers le magasin 2.',
        );

        $lignesAudit = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Entite = ? AND IDEntite = ? ORDER BY IDAudit ASC',
            ['Produit', $produit->getIdProduit()],
        );
        self::assertCount(2, $lignesAudit, 'CREATION puis MODIFICATION (transfert).');
        self::assertSame('Transfert de produit', $lignesAudit[1]['Motif']);

        // L'écran d'historique doit maintenant lister ce transfert.
        $this->client->request('GET', '/produits/transfert/historique');
        self::assertResponseIsSuccessful();
    }

    private function creerProduitJetable(Magasin $magasin): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('T4CTRL%s%02d', substr(uniqid(), -8), $this->compteur++),
            libelle: 'Produit jetable UC-M2-05 (contrôleur)',
            description: null,
            idMagasin: $magasin->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.uc-m2-05-ctrl')->produit;
    }

    /**
     * @param list<string> $roles
     */
    private function creerUtilisateurJetable(string $prefixe, array $roles): User
    {
        $utilisateur = new User();
        $utilisateur->setEmail(sprintf('t4.%s.%s@t.test', $prefixe, substr(uniqid(), -8)));
        $utilisateur->setRoles($roles);
        $utilisateur->setPassword($this->passwordHasher->hashPassword($utilisateur, self::MOT_DE_PASSE));
        $utilisateur->setFirstConnexion(false);

        $this->entityManager->persist($utilisateur);
        $this->entityManager->flush();

        self::assertNotNull($utilisateur->getId(), 'Précondition : l\'utilisateur jetable doit avoir été réellement persisté.');

        return $utilisateur;
    }
}
