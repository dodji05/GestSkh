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
        self::assertSame('20', trim($crawler->filter('#carte-total-approvisionne .fs-4')->text()), 'Total approvisionné doit valoir exactement 20.');
        self::assertSame('12', trim($crawler->filter('#carte-total-sorti .fs-4')->text()), 'Total sorti doit valoir exactement 12.');
        self::assertSame('8', trim($crawler->filter('#carte-stock-virtuel .fs-4')->text()), 'Stock virtuel (20-12=8) doit valoir exactement 8.');
        self::assertSame('8', trim($crawler->filter('#carte-stock-actuel .fs-4')->text()), 'Stock actuel doit valoir exactement 8.');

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
     * Demande du porteur de projet (2026-08-28) : le restockage dû à une
     * ANNULATION_LIVRAISON ne doit être ni visible (onglets
     * Mouvements/Entrées) ni comptabilisé dans les totaux
     * (approvisionné/stock virtuel) pour magasinier/secrétaire — même
     * patron que le masquage de la Piste d'audit
     * (`PerimetreMagasin::estAdministrateur`, pas de nouvelle permission).
     * L'administrateur, lui, voit tout sans restriction.
     */
    public function testLeRestockageParAnnulationLivraisonEstMasquePourMagasinierEtVisiblePourAdmin(): void
    {
        $produit = $this->creerProduitJetable();

        // 20 approvisionnés, 12 livrés puis le BL annulé (restockage de 12
        // via ANNULATION_LIVRAISON) : totaux ADMIN = 32 approvisionné / 12
        // sorti / stock virtuel 20 ; totaux MAGASINIER (filtrés) = 20
        // approvisionné / 12 sorti / stock virtuel 8.
        $this->approvisionnerJetable($produit, 15);
        $this->approvisionnerJetable($produit, 5);

        $commande = $this->creerCommandeAlcJetable($produit, 12);
        $numBl = $this->numeroJetable('BL');
        $bonLivraison = $this->validerBLJetable($commande, $produit, $numBl, 12);

        $this->modifierAnnulerBonLivraisonUseCase->execute($bonLivraison, null, 'testeur.fiche-produit');

        $magasinier = $this->creerUtilisateurJetable('annul-magasinier', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();

        $this->client->loginUser($magasinier);
        $crawlerMagasinier = $this->client->request('GET', sprintf('/produits/%s/fiche', $produit->getIdProduit()));
        self::assertResponseIsSuccessful();

        self::assertSame('20', trim($crawlerMagasinier->filter('#carte-total-approvisionne .fs-4')->text()), 'Magasinier : ANNULATION_LIVRAISON exclue du total approvisionné (20, pas 32).');
        self::assertSame('8', trim($crawlerMagasinier->filter('#carte-stock-virtuel .fs-4')->text()), 'Magasinier : stock virtuel recalculé sans ANNULATION_LIVRAISON (20-12=8).');
        self::assertStringNotContainsString('ANNULATION_LIVRAISON', $crawlerMagasinier->filter('#onglet-mouvements')->html(), 'Magasinier : aucune ligne ANNULATION_LIVRAISON dans l\'onglet Mouvements.');
        // L'onglet Entrées n'affiche pas la colonne Type (seulement Date/Référence
        // document/Quantité/Action) — on vérifie l'ABSENCE de la ligne de
        // restockage via son numéro de BL (NumDocumentSource, conservé après
        // suppression du BL — CLAUDE.md), pas via le texte "ANNULATION_LIVRAISON"
        // qui n'apparaît jamais dans cet onglet, même pour l'admin.
        self::assertStringNotContainsString($numBl, $crawlerMagasinier->filter('#onglet-entrees')->html(), 'Magasinier : aucune ligne de restockage (référence BL) dans l\'onglet Entrées.');

        $admin = $this->creerUtilisateurJetable('annul-admin', ['ROLE_ADMIN']);
        $this->entityManager->flush();

        $this->client->loginUser($admin);
        $crawlerAdmin = $this->client->request('GET', sprintf('/produits/%s/fiche', $produit->getIdProduit()));
        self::assertResponseIsSuccessful();

        self::assertSame('32', trim($crawlerAdmin->filter('#carte-total-approvisionne .fs-4')->text()), 'Admin : total approvisionné complet (20+12=32), ANNULATION_LIVRAISON incluse.');
        self::assertSame('20', trim($crawlerAdmin->filter('#carte-stock-virtuel .fs-4')->text()), 'Admin : stock virtuel complet (32-12=20).');
        self::assertStringContainsString('ANNULATION_LIVRAISON', $crawlerAdmin->filter('#onglet-mouvements')->html(), 'Admin : la ligne ANNULATION_LIVRAISON reste visible dans l\'onglet Mouvements.');
        self::assertStringContainsString($numBl, $crawlerAdmin->filter('#onglet-entrees')->html(), 'Admin : la ligne de restockage (référence BL) reste visible dans l\'onglet Entrées.');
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
