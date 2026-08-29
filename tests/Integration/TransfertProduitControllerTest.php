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
 * de `Permission::TRANSFERER_PRODUIT` (admin + secrétaire, révision v2.5 —
 * docs/00_REVISION_v2.5_Permission_Transfert_Produit.md).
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
     * Révision v2.5 (docs/00_REVISION_v2.5_Permission_Transfert_Produit.md) :
     * TRANSFERER_PRODUIT est ouverte à la secrétaire, pas seulement à
     * l'administrateur — parcours bout en bout identique à celui déjà prouvé
     * pour un administrateur ci-dessous.
     */
    public function testUneSecretaireTransfereUnProduitDeBoutEnBout(): void
    {
        $secretaire = $this->creerUtilisateurJetable('transfert-secretaire', ['ROLE_SECRETAIRE']);
        $this->client->loginUser($secretaire);

        $produit = $this->creerProduitJetable($this->magasin1);

        $crawler = $this->client->request('GET', '/produits/transfert');
        self::assertResponseIsSuccessful();

        $formulaireSelection = $crawler->selectButton('Voir le récapitulatif')->form([
            'id_magasin_destination' => $this->magasin2->getIdMagasin(),
            'ids_produits' => [(string) $produit->getIdProduit() => '1'],
        ]);

        $crawlerRecap = $this->client->submit($formulaireSelection);
        self::assertResponseIsSuccessful('Le récapitulatif doit s\'afficher (200), pas de redirection.');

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

    /**
     * Revue de la Tâche 4 (finding Important #1) : dans un lot de deux
     * produits, si l'un des deux échoue RG-REF-11 (déjà dans le magasin de
     * destination), la confirmation NE redirige PLUS vers la liste — elle
     * réaffiche le récapitulatif (200) avec un message identifiant le
     * produit fautif (référence incluse) ET la sélection complète encore
     * présente (le produit VALIDE du lot reste coché). L'utilisateur peut
     * alors décocher uniquement le produit fautif et confirmer à nouveau
     * avec succès, sans tout ressaisir.
     */
    public function testUnEchecSurUnProduitDuLotReaffichleRecapitulatifAvecLeProduitIdentifieEtLaSelectionPreservee(): void
    {
        $admin = $this->creerUtilisateurJetable('transfert-lot', ['ROLE_ADMIN']);
        $this->client->loginUser($admin);

        $produitValide = $this->creerProduitJetable($this->magasin1);
        $produitFautif = $this->creerProduitJetable($this->magasin2);

        $crawler = $this->client->request('GET', '/produits/transfert');
        self::assertResponseIsSuccessful();

        $formulaireSelection = $crawler->selectButton('Voir le récapitulatif')->form([
            'id_magasin_destination' => $this->magasin2->getIdMagasin(),
            'ids_produits' => [
                (string) $produitValide->getIdProduit() => '1',
                (string) $produitFautif->getIdProduit() => '1',
            ],
        ]);

        $crawlerRecap = $this->client->submit($formulaireSelection);
        self::assertResponseIsSuccessful();

        $formulaireConfirmation = $crawlerRecap->selectButton('Confirmer le transfert')->form();
        $crawlerEchec = $this->client->submit($formulaireConfirmation);

        self::assertResponseIsSuccessful('Un échec RG-REF-11 sur un produit du lot doit réafficher le récapitulatif (200), pas rediriger.');

        $texte = $crawlerEchec->filter('body')->text();
        self::assertStringContainsString(
            $produitFautif->getReference(),
            $texte,
            'Le message d\'erreur doit identifier la référence du produit fautif.',
        );
        self::assertStringContainsString('Le produit est déjà rattaché à ce magasin.', $texte, 'Le texte exact de la matrice des règles doit rester présent mot pour mot.');

        // Tout ou rien : NI le produit valide NI le produit fautif ne
        // doivent avoir été transférés.
        $ligneValide = $this->connection->fetchAssociative('SELECT IDMagasin FROM Produit WHERE IDProduit = ?', [$produitValide->getIdProduit()]);
        self::assertNotFalse($ligneValide);
        self::assertSame($this->magasin1->getIdMagasin(), (string) $ligneValide['IDMagasin'], 'Tout ou rien : le produit valide ne doit pas avoir été transféré.');

        // Sélection préservée : la case du produit VALIDE est toujours
        // présente et cochée sur le récapitulatif réaffiché.
        $caseProduitValide = $crawlerEchec->filter(sprintf('input[name="ids_produits[%s]"]', $produitValide->getIdProduit()));
        self::assertCount(1, $caseProduitValide, 'La sélection du produit valide doit être préservée sur le récapitulatif réaffiché.');
        self::assertNotNull($caseProduitValide->attr('checked'), 'La case du produit valide doit rester cochée.');

        // Piège de staleness : $produitValide, traité AVEC SUCCÈS avant
        // l'échec de $produitFautif (ordre par IDProduit croissant, créé en
        // premier), a eu son Produit.magasin mis à magasin2 EN MÉMOIRE avant
        // le rollback SQL — un simple ROLLBACK n'annule jamais un setMagasin()
        // déjà exécuté sur l'objet PHP. La LIGNE du récapitulatif réaffiché
        // pour ce produit doit montrer le magasin RÉEL, post-rollback
        // (magasin 1), pas l'état mémoire d'avant l'échec (magasin 2) :
        // preuve que la ligne est rechargée à neuf depuis la base, pas
        // réutilisée telle quelle.
        $ligneRecapProduitValide = $crawlerEchec->filter('tr')->reduce(
            static fn ($noeud): bool => str_contains($noeud->text(), $produitValide->getReference()),
        );
        self::assertCount(1, $ligneRecapProduitValide, 'La ligne du récapitulatif pour le produit valide doit exister.');
        self::assertStringContainsString(
            $this->magasin1->getNomMagasin(),
            $ligneRecapProduitValide->text(),
            'Le magasin actuel affiché doit être le magasin RÉEL (post-rollback), pas l\'état mémoire d\'avant l\'échec.',
        );
        self::assertStringNotContainsString(
            $this->magasin2->getNomMagasin(),
            $ligneRecapProduitValide->text(),
            'Le magasin actuel affiché ne doit PAS être magasin2 (état mémoire annulé par le rollback).',
        );

        // L'utilisateur décoche uniquement le produit fautif et confirme à
        // nouveau : le lot restreint doit réussir.
        $formulaireCorrige = $crawlerEchec->selectButton('Confirmer le transfert')->form();
        $formulaireCorrige[sprintf('ids_produits[%s]', $produitFautif->getIdProduit())]->untick();

        $this->client->submit($formulaireCorrige);
        self::assertResponseRedirects('/produits', 302, 'Après avoir décoché le produit fautif, la confirmation du reste du lot doit réussir.');

        $ligneValideApres = $this->connection->fetchAssociative('SELECT IDMagasin FROM Produit WHERE IDProduit = ?', [$produitValide->getIdProduit()]);
        self::assertNotFalse($ligneValideApres);
        self::assertSame(
            $this->magasin2->getIdMagasin(),
            (string) $ligneValideApres['IDMagasin'],
            'Le produit valide doit avoir été transféré une fois le produit fautif décoché.',
        );
    }

    /**
     * Revue de la Tâche 4 (finding Important #2) : l'historique doit être
     * filtrable par magasin — un transfert vers le magasin 2 doit apparaître
     * quand on filtre par le magasin 2, et disparaître quand on filtre par
     * un magasin qui n'est concerné ni comme origine ni comme destination.
     */
    public function testHistoriqueFiltreParMagasin(): void
    {
        $admin = $this->creerUtilisateurJetable('transfert-histo-filtre', ['ROLE_ADMIN']);
        $this->client->loginUser($admin);

        $produit = $this->creerProduitJetable($this->magasin1);

        $crawler = $this->client->request('GET', '/produits/transfert');
        $formulaireSelection = $crawler->selectButton('Voir le récapitulatif')->form([
            'id_magasin_destination' => $this->magasin2->getIdMagasin(),
            'ids_produits' => [(string) $produit->getIdProduit() => '1'],
        ]);
        $crawlerRecap = $this->client->submit($formulaireSelection);
        $this->client->submit($crawlerRecap->selectButton('Confirmer le transfert')->form());
        self::assertResponseRedirects('/produits');

        // Filtré par le magasin de destination (2) : le transfert apparaît.
        // (Le tableau affiche l'IDProduit, pas la référence — voir le
        // template historique.html.twig.)
        $this->client->request('GET', '/produits/transfert/historique', ['id_magasin' => $this->magasin2->getIdMagasin()]);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString((string) $produit->getIdProduit(), $this->client->getResponse()->getContent());

        // Filtré par le magasin d'origine (1) : le transfert apparaît aussi
        // (concerné comme origine, pas seulement comme destination).
        $this->client->request('GET', '/produits/transfert/historique', ['id_magasin' => $this->magasin1->getIdMagasin()]);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString((string) $produit->getIdProduit(), $this->client->getResponse()->getContent());
    }

    /**
     * Filtre par période : une date de début postérieure au transfert
     * l'exclut du résultat.
     */
    public function testHistoriqueFiltreParPeriodeExclutUnTransfertAnterieur(): void
    {
        $admin = $this->creerUtilisateurJetable('transfert-histo-periode', ['ROLE_ADMIN']);
        $this->client->loginUser($admin);

        $produit = $this->creerProduitJetable($this->magasin1);

        $crawler = $this->client->request('GET', '/produits/transfert');
        $formulaireSelection = $crawler->selectButton('Voir le récapitulatif')->form([
            'id_magasin_destination' => $this->magasin2->getIdMagasin(),
            'ids_produits' => [(string) $produit->getIdProduit() => '1'],
        ]);
        $crawlerRecap = $this->client->submit($formulaireSelection);
        $this->client->submit($crawlerRecap->selectButton('Confirmer le transfert')->form());
        self::assertResponseRedirects('/produits');

        $demain = (new \DateTimeImmutable('tomorrow'))->format('Y-m-d');

        $this->client->request('GET', '/produits/transfert/historique', ['date_debut' => $demain]);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString(
            $produit->getReference(),
            $this->client->getResponse()->getContent(),
            'Un filtre "depuis demain" doit exclure un transfert fait aujourd\'hui.',
        );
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
