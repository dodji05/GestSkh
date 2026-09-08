<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerModifierProduitCommande;
use App\Application\Command\LigneBonLivraisonCommande;
use App\Application\Command\LigneCommandeCommande;
use App\Application\Command\LigneEntreeStockCommande;
use App\Application\Command\CreerCommandeCommande;
use App\Application\Command\SaisirEntreeStockCommande;
use App\Application\Command\ValiderBonLivraisonCommande;
use App\Application\UseCase\CreerCommandeUseCase;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Application\UseCase\ModifierAnnulerBonLivraisonUseCase;
use App\Application\UseCase\ModifierAnnulerEntreeStockUseCase;
use App\Application\UseCase\SaisirEntreeStockUseCase;
use App\Application\UseCase\ValiderBonLivraisonUseCase;
use App\Domain\Entity\BonLivraison;
use App\Domain\Entity\EntreeStock;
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

final class ProduitFicheControllerTest extends WebTestCase
{
    private const MOT_DE_PASSE = 'Provisoire-2026-Xk!';

    private KernelBrowser $client;

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private UserPasswordHasherInterface $passwordHasher;

    private CreerModifierProduitUseCase $creerProduitUseCase;

    private SaisirEntreeStockUseCase $saisirEntreeStockUseCase;

    private CreerCommandeUseCase $creerCommandeUseCase;

    private ValiderBonLivraisonUseCase $validerBonLivraisonUseCase;

    private ModifierAnnulerBonLivraisonUseCase $modifierAnnulerBonLivraisonUseCase;

    private ModifierAnnulerEntreeStockUseCase $modifierAnnulerEntreeStockUseCase;

    private Magasin $magasin1;

    private Client $client_;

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
        $this->creerCommandeUseCase = self::getContainer()->get(CreerCommandeUseCase::class);
        $this->validerBonLivraisonUseCase = self::getContainer()->get(ValiderBonLivraisonUseCase::class);
        $this->modifierAnnulerBonLivraisonUseCase = self::getContainer()->get(ModifierAnnulerBonLivraisonUseCase::class);
        $this->modifierAnnulerEntreeStockUseCase = self::getContainer()->get(ModifierAnnulerEntreeStockUseCase::class);

        $this->connection->beginTransaction();

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        $this->magasin1 = $magasin1;

        $client = new Client();
        $client->setNom('Client HTTP fiche produit '.substr(uniqid(), -8));
        $this->entityManager->persist($client);
        $this->entityManager->flush();
        $this->client_ = $client;

        $fournisseur = new Fournisseur();
        $fournisseur->setNomFournisseur('Fournisseur HTTP fiche produit '.substr(uniqid(), -8));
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

    public function testLaFicheAfficheLesTotauxCorrectsEtLes3Onglets(): void
    {
        $magasinier = $this->creerUtilisateurJetable('fiche-nominal', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $produit = $this->creerProduitJetable();

        // 20 approvisionnés (2 entrées de stock), 12 livrés (1 BC + 1 BL
        // partiel) → stock réel après GestionnaireStock = 8, stock virtuel
        // = 20 - 12 = 8 (coïncide ici car aucun ajustement d'inventaire).
        $numAppro1 = $this->approvisionnerJetable($produit, 15);
        $numAppro2 = $this->approvisionnerJetable($produit, 5);

        $commande = $this->creerCommandeAlcJetable($produit, 12);
        $numBl = $this->numeroJetable('BL');
        $this->validerBLJetable($commande, $produit, $numBl, 12);

        $auditSql = $this->connection->fetchAllAssociative(
            'SELECT Sens, Quantité FROM MouvementStock WHERE IDProduit = ? ORDER BY IDMouvement',
            [$produit->getIdProduit()],
        );
        $totalESql = 0;
        $totalSSql = 0;
        foreach ($auditSql as $ligne) {
            if ('E' === $ligne['Sens']) {
                $totalESql += (int) $ligne['Quantité'];
            } else {
                $totalSSql += (int) $ligne['Quantité'];
            }
        }
        self::assertSame(20, $totalESql, 'Précondition : 15 + 5 = 20 approvisionnés.');
        self::assertSame(12, $totalSSql, 'Précondition : 12 livrés.');

        $crawler = $this->client->request('GET', sprintf('/produits/%s/fiche', $produit->getIdProduit()));
        self::assertResponseIsSuccessful();
        $texte = $crawler->text();

        self::assertStringContainsString($produit->getReference(), $texte);

        // Revue finale (Important #2b) : assertions scopées aux cartes de
        // stat elles-mêmes (id ajoutés au template), pas au texte de toute
        // la page — trop faible, ces chiffres peuvent apparaître ailleurs
        // (dates, références, pagination).
        self::assertSame('20', trim($crawler->filter('#carte-total-approvisionne .skh-stat-card__valeur')->text()), 'Total approvisionné doit valoir exactement 20.');
        self::assertSame('12', trim($crawler->filter('#carte-total-sorti .skh-stat-card__valeur')->text()), 'Total sorti doit valoir exactement 12.');
        self::assertSame('8', trim($crawler->filter('#carte-stock-virtuel .skh-stat-card__valeur')->text()), 'Stock virtuel (20-12=8) doit valoir exactement 8.');
        self::assertSame('8', trim($crawler->filter('#carte-stock-actuel .skh-stat-card__valeur')->text()), 'Stock actuel doit valoir exactement 8.');

        // Les 3 onglets existent dans le DOM (même si seul le premier est
        // visible par défaut côté CSS/JS — non testable en WebTestCase).
        self::assertGreaterThan(0, $crawler->filter('#onglet-mouvements')->count());
        self::assertGreaterThan(0, $crawler->filter('#onglet-entrees')->count());
        self::assertGreaterThan(0, $crawler->filter('#onglet-sorties')->count());

        // Lien "Détails" de l'onglet Entrées pointe vers l'écran d'entrée de stock existant.
        self::assertStringContainsString('/entrees-stock/', $crawler->filter('#onglet-entrees')->html());

        // Lien "Détails" de l'onglet Sorties pointe vers l'écran de résumé du BL existant.
        self::assertStringContainsString('/bons-livraison/', $crawler->filter('#onglet-sorties')->html());
        self::assertStringContainsString('/resume', $crawler->filter('#onglet-sorties')->html());
    }

    /**
     * Révision du porteur de projet (2026-08-28) : source basculée de
     * `MouvementStock` vers `LigneBL`/`BonLivraison` — un BL modifié
     * plusieurs fois est physiquement supprimé puis recréé (CLAUDE.md,
     * mécanisme snapshot/annulation/recréation), donc `LigneBL` ne contient
     * JAMAIS la version révolue. Une seule ligne (la version en vigueur)
     * apparaît dans Sorties, identique pour TOUS les rôles (plus de
     * distinction magasinier/admin — le problème n'existe plus à la
     * source).
     */
    public function testSeuleLaVersionActuelleDunBlModifieEstVisiblePourTousLesRoles(): void
    {
        $produit = $this->creerProduitJetable();

        $this->approvisionnerJetable($produit, 20);

        $commande = $this->creerCommandeAlcJetable($produit, 12);
        $numBl = $this->numeroJetable('BL');
        $bonLivraison = $this->validerBLJetable($commande, $produit, $numBl, 12);

        $nouvellesValeurs = new ValiderBonLivraisonCommande(
            idCommande: $commande->getIdCommande(),
            numBonLivraison: $numBl,
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2020-06-03'),
            lignes: [new LigneBonLivraisonCommande(idProduit: (string) $produit->getIdProduit(), quantite: '6')],
        );
        $this->modifierAnnulerBonLivraisonUseCase->execute($bonLivraison, $nouvellesValeurs, 'testeur.fiche-produit');

        foreach (['ROLE_MAGASINIER', 'ROLE_ADMIN'] as $role) {
            $utilisateur = $this->creerUtilisateurJetable('dedup-'.strtolower($role), [$role]);
            $utilisateur->setMagasin($this->magasin1);
            $this->entityManager->flush();

            $this->client->loginUser($utilisateur);
            $crawler = $this->client->request('GET', sprintf('/produits/%s/fiche', $produit->getIdProduit()));
            self::assertResponseIsSuccessful();

            self::assertSame('20', trim($crawler->filter('#carte-total-approvisionne .skh-stat-card__valeur')->text()), "$role : total approvisionné inchangé (20).");
            self::assertSame('14', trim($crawler->filter('#carte-stock-virtuel .skh-stat-card__valeur')->text()), "$role : stock virtuel = 20 - 6 (version en vigueur) = 14.");
            self::assertCount(1, $crawler->filter('#onglet-sorties tbody tr'), "$role : une seule ligne dans Sorties (LigneBL ne garde que l'état actuel).");
            self::assertStringContainsString('6', trim($crawler->filter('#onglet-sorties tbody tr')->text()), "$role : la ligne visible porte la quantité en vigueur (6).");
        }
    }

    /**
     * Symétrique côté entrées de stock (demande du porteur de projet,
     * 2026-08-28) — même raisonnement : `LigneEntreStock`/`EntréeStock` ne
     * gardent jamais la version révolue d'une entrée modifiée.
     */
    public function testSeuleLaVersionActuelleDuneEntreeModifieeEstVisiblePourTousLesRoles(): void
    {
        $produit = $this->creerProduitJetable();
        $ref = $this->numeroJetable('APP');

        $entree = $this->approvisionnerJetableEtRetournerEntree($produit, 15, $ref);

        $nouvellesValeurs = new SaisirEntreeStockCommande(
            idMagasin: (string) $produit->getMagasin()?->getIdMagasin(),
            idFournisseur: $this->fournisseur->getIdFournisseur(),
            refLivraison: $ref,
            dateAppro: new \DateTimeImmutable('2020-01-02'),
            lignes: [new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: '20')],
        );
        $this->modifierAnnulerEntreeStockUseCase->execute($entree, $nouvellesValeurs, 'testeur.fiche-produit');

        foreach (['ROLE_MAGASINIER', 'ROLE_ADMIN'] as $role) {
            $utilisateur = $this->creerUtilisateurJetable('dedup-entree-'.strtolower($role), [$role]);
            $utilisateur->setMagasin($this->magasin1);
            $this->entityManager->flush();

            $this->client->loginUser($utilisateur);
            $crawler = $this->client->request('GET', sprintf('/produits/%s/fiche', $produit->getIdProduit()));
            self::assertResponseIsSuccessful();

            self::assertSame('20', trim($crawler->filter('#carte-total-approvisionne .skh-stat-card__valeur')->text()), "$role : total approvisionné = version en vigueur seulement (20, pas 15+20=35).");
            self::assertSame('0', trim($crawler->filter('#carte-total-sorti .skh-stat-card__valeur')->text()), "$role : aucune \"sortie\" fantôme (0) — LigneBL n'a rien pour ce produit.");
            self::assertCount(1, $crawler->filter('#onglet-entrees tbody tr'), "$role : une seule ligne dans Entrées pour cette entrée modifiée.");
        }
    }

    /**
     * Spec §5 : la colonne stock de la liste (et, transitivement, les
     * totaux de la fiche) doivent correspondre à une vérité terrain SQL —
     * ici directement sur `LigneEntreStock`/`LigneBL`, la nouvelle source.
     */
    public function testLesTotauxCorrespondentALaVeriteTerrainSqlSurLesTablesLegacy(): void
    {
        $produit = $this->creerProduitJetable();

        $this->approvisionnerJetable($produit, 15);
        $this->approvisionnerJetable($produit, 5);

        $commande = $this->creerCommandeAlcJetable($produit, 12);
        $this->validerBLJetable($commande, $produit, $this->numeroJetable('BL'), 12);

        $totalApprovisionneSql = (int) $this->connection->fetchOne(
            'SELECT COALESCE(SUM(Quantité), 0) FROM LigneEntreStock WHERE IDProduit = ?',
            [$produit->getIdProduit()],
        );
        $totalSortiSql = (int) $this->connection->fetchOne(
            'SELECT COALESCE(SUM(Quantité), 0) FROM LigneBL WHERE IDProduit = ?',
            [$produit->getIdProduit()],
        );
        self::assertSame(20, $totalApprovisionneSql, 'Précondition : vérité terrain SQL sur LigneEntreStock.');
        self::assertSame(12, $totalSortiSql, 'Précondition : vérité terrain SQL sur LigneBL.');

        $magasinier = $this->creerUtilisateurJetable('verite-sql', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $crawler = $this->client->request('GET', sprintf('/produits/%s/fiche', $produit->getIdProduit()));
        self::assertResponseIsSuccessful();

        self::assertSame((string) $totalApprovisionneSql, trim($crawler->filter('#carte-total-approvisionne .skh-stat-card__valeur')->text()));
        self::assertSame((string) $totalSortiSql, trim($crawler->filter('#carte-total-sorti .skh-stat-card__valeur')->text()));
    }

    public function testUnProduitHorsPerimetreDonne404(): void
    {
        $magasin2 = $this->entityManager->getRepository(Magasin::class)->find('2');
        self::assertInstanceOf(Magasin::class, $magasin2);

        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('FICHEHP%s', substr(uniqid(), -8)),
            libelle: 'Produit hors périmètre',
            description: null,
            idMagasin: $magasin2->getIdMagasin(),
        );
        $produitMagasin2 = $this->creerProduitUseCase->execute(null, $commande, 'testeur.fiche-produit')->produit;

        $magasinier = $this->creerUtilisateurJetable('fiche-hors-perim', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $this->client->request('GET', sprintf('/produits/%s/fiche', $produitMagasin2->getIdProduit()));
        self::assertResponseStatusCodeSame(404, 'Un produit hors périmètre ne doit jamais être accessible par URL directe.');
    }

    private function creerProduitJetable(): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('FICHE%s%02d', substr(uniqid(), -8), $this->compteur++),
            libelle: 'Produit test fiche',
            description: null,
            idMagasin: $this->magasin1->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.fiche-produit')->produit;
    }

    private function approvisionnerJetable(Produit $produit, int $quantite): string
    {
        $ref = $this->numeroJetable('APP');
        $commande = new SaisirEntreeStockCommande(
            idMagasin: (string) $produit->getMagasin()?->getIdMagasin(),
            idFournisseur: $this->fournisseur->getIdFournisseur(),
            refLivraison: $ref,
            dateAppro: new \DateTimeImmutable('2020-01-01'),
            lignes: [new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        $this->saisirEntreeStockUseCase->execute($commande, 'testeur.fiche-produit');

        return $ref;
    }

    private function approvisionnerJetableEtRetournerEntree(Produit $produit, int $quantite, string $ref): EntreeStock
    {
        $commande = new SaisirEntreeStockCommande(
            idMagasin: (string) $produit->getMagasin()?->getIdMagasin(),
            idFournisseur: $this->fournisseur->getIdFournisseur(),
            refLivraison: $ref,
            dateAppro: new \DateTimeImmutable('2020-01-01'),
            lignes: [new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        return $this->saisirEntreeStockUseCase->execute($commande, 'testeur.fiche-produit')->entreeStock;
    }

    private function creerCommandeAlcJetable(Produit $produit, int $quantite): \App\Domain\Entity\Commande
    {
        $commande = new CreerCommandeCommande(
            idClient: $this->client_->getIdClient(),
            idMagasin: null,
            commun: false,
            dateCommande: new \DateTimeImmutable('2020-06-01'),
            numeroBonCommande: $this->numeroJetable('BC'),
            lignes: [new LigneCommandeCommande(idProduit: (string) $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        return $this->creerCommandeUseCase->execute($commande, 'testeur.fiche-produit')->commande;
    }

    private function validerBLJetable(\App\Domain\Entity\Commande $commande, Produit $produit, string $numBl, int $quantite): BonLivraison
    {
        $donnees = new ValiderBonLivraisonCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2020-06-02'),
            idCommande: $commande->getIdCommande(),
            numBonLivraison: $numBl,
            lignes: [new LigneBonLivraisonCommande(idProduit: (string) $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        return $this->validerBonLivraisonUseCase->execute($commande, $donnees, 'testeur.fiche-produit')->bonLivraison;
    }

    /**
     * @param list<string> $roles
     */
    private function creerUtilisateurJetable(string $prefixe, array $roles): User
    {
        $utilisateur = new User();
        $utilisateur->setEmail(sprintf('fichep.%s.%s@t.test', $prefixe, substr(uniqid(), -8)));
        $utilisateur->setRoles($roles);
        $utilisateur->setPassword($this->passwordHasher->hashPassword($utilisateur, self::MOT_DE_PASSE));
        $utilisateur->setFirstConnexion(false);

        $this->entityManager->persist($utilisateur);
        $this->entityManager->flush();

        self::assertNotNull($utilisateur->getId());

        return $utilisateur;
    }

    private function numeroJetable(string $prefixe): string
    {
        return sprintf('%s-FP%s%02d', $prefixe, substr(uniqid(), -10), $this->compteur++);
    }
}
