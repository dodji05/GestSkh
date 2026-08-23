<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerCommandeCommande;
use App\Application\Command\CreerInventaireCommande;
use App\Application\Command\CreerModifierProduitCommande;
use App\Application\Command\LigneBonLivraisonCommande;
use App\Application\Command\LigneCommandeCommande;
use App\Application\Command\LigneEntreeStockCommande;
use App\Application\Command\LigneVenteDirecteCommande;
use App\Application\Command\SaisirEntreeStockCommande;
use App\Application\Command\ValiderBonLivraisonCommande;
use App\Application\Command\ValiderVenteDirecteCommande;
use App\Application\UseCase\CreerCommandeUseCase;
use App\Application\UseCase\CreerInventaireUseCase;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Application\UseCase\ModifierAnnulerBonLivraisonUseCase;
use App\Application\UseCase\SaisirEntreeStockUseCase;
use App\Application\UseCase\ValiderBonLivraisonUseCase;
use App\Application\UseCase\ValiderInventaireUseCase;
use App\Application\UseCase\ValiderVenteDirecteUseCase;
use App\Domain\Entity\Client;
use App\Domain\Entity\Commande;
use App\Domain\Entity\EntreeStock;
use App\Domain\Entity\Fournisseur;
use App\Domain\Entity\Inventaire;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Module M8 (Éditions & Exports), Tâche 7 — non-régression légère et ciblée :
 * la Tâche 2 a ajouté des liens « Imprimer » sur TROIS écrans de détail
 * PRÉ-EXISTANTS (`templates/vente/recherche/detail.html.twig`,
 * `templates/approvisionnement/entrees/afficher.html.twig`,
 * `templates/inventaire/comptage.html.twig`), jamais vérifiés par une
 * requête HTTP réelle (`grep -rn "imprimer"` sur les trois suites de tests
 * de ces contrôleurs ne remonte rien).
 *
 * PAS un doublon des Tâches 5/6 : ce fichier ne teste NI les permissions, NI
 * le cloisonnement, NI l'audit des contrôleurs `Edition/*` eux-mêmes (déjà
 * couverts exhaustivement) — uniquement la PRÉSENCE/ABSENCE du lien HTML
 * dans le gabarit, selon l'état du document affiché.
 *
 * ISOLATION — même patron que `RechercheVenteControllerTest`/
 * `EntreeStockControllerTest`/`InventaireControllerTest` : `disableReboot()`
 * pour garder une seule connexion DBAL sur toute la séquence de requêtes, et
 * un rollback en tearDown().
 */
final class EditionBoutonsImpressionTest extends WebTestCase
{
    private const MOT_DE_PASSE = 'Provisoire-2026-Xk!';

    private KernelBrowser $client;

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private UserPasswordHasherInterface $passwordHasher;

    private CreerModifierProduitUseCase $creerProduitUseCase;

    private SaisirEntreeStockUseCase $saisirEntreeStockUseCase;

    private ValiderVenteDirecteUseCase $validerVenteDirecteUseCase;

    private CreerCommandeUseCase $creerCommandeUseCase;

    private ValiderBonLivraisonUseCase $validerBonLivraisonUseCase;

    private ModifierAnnulerBonLivraisonUseCase $modifierAnnulerBonLivraisonUseCase;

    private CreerInventaireUseCase $creerInventaireUseCase;

    private ValiderInventaireUseCase $validerInventaireUseCase;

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
        $this->validerVenteDirecteUseCase = self::getContainer()->get(ValiderVenteDirecteUseCase::class);
        $this->creerCommandeUseCase = self::getContainer()->get(CreerCommandeUseCase::class);
        $this->validerBonLivraisonUseCase = self::getContainer()->get(ValiderBonLivraisonUseCase::class);
        $this->modifierAnnulerBonLivraisonUseCase = self::getContainer()->get(ModifierAnnulerBonLivraisonUseCase::class);
        $this->creerInventaireUseCase = self::getContainer()->get(CreerInventaireUseCase::class);
        $this->validerInventaireUseCase = self::getContainer()->get(ValiderInventaireUseCase::class);

        $this->connection->beginTransaction();

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        $this->magasin1 = $magasin1;

        $fournisseur = new Fournisseur();
        $fournisseur->setNomFournisseur('Fournisseur HTTP T7 M8 '.substr(uniqid(), -8));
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
     * `vente/recherche/detail.html.twig` — un document de vente directe (Cas
     * 3, VD) réel a toujours un BL VIVANT : le lien d'impression du bon de
     * commande ET le lien d'impression de CE bon de livraison précis doivent
     * tous deux apparaître.
     */
    public function testLeDetailDeVenteAfficheLesLiensDImpressionPourUnBcEtUnBlVivants(): void
    {
        $secretaire = $this->creerUtilisateurJetable('t7-vd-liens', ['ROLE_SECRETAIRE']);
        $secretaire->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($secretaire);

        $client = $this->creerClientJetable();
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 10);
        $vente = $this->creerVenteDirecteJetable($client, $produit, 3);

        $commande = $vente->commande;
        $bonLivraison = $vente->bonLivraison;

        $crawler = $this->client->request('GET', '/ventes/recherche/'.$commande->getIdCommande());
        self::assertResponseIsSuccessful();

        $lienBc = $crawler->filter('a[href="'.$this->genererUrl('edition_imprimer_bon_commande', ['id' => $commande->getIdCommande()]).'"]');
        self::assertGreaterThan(0, $lienBc->count(), 'Le lien d\'impression du bon de commande doit apparaître.');

        $lienBl = $crawler->filter('a[href="'.$this->genererUrl('edition_imprimer_bon_livraison', ['id' => $bonLivraison->getIdBonLivraison()]).'"]');
        self::assertGreaterThan(0, $lienBl->count(), 'Le lien d\'impression du BL VIVANT précis doit apparaître.');
    }

    /**
     * `vente/recherche/detail.html.twig` — cas T14 (sous-lot ⑤, M4) : un BL
     * validé, ENTIÈREMENT annulé (`ModifierAnnulerBonLivraisonUseCase::execute()`
     * avec `nouvellesValeurs = null`, pas de recréation) ne laisse survivre
     * AUCUN `BonLivraison` pour la commande — la boucle
     * `{% if bonLivraison %}` du gabarit (Tâche 2) exclut donc tout lien
     * d'impression de BL pour cette entrée historique. Le lien d'impression
     * du BC, lui, reste présent (la commande, elle, survit toujours).
     */
    public function testLeDetailDeVenteNAffichePasDeLienDImpressionPourUnBlEntierementAnnule(): void
    {
        $secretaire = $this->creerUtilisateurJetable('t7-vd-bl-annule', ['ROLE_SECRETAIRE']);
        $secretaire->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($secretaire);

        $client = $this->creerClientJetable();
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 30);

        $commande = $this->creerCommandeAlcJetable($client, $produit, 20);
        $numBonLivraison = 'BL-T7-M8-ANN-'.substr(uniqid(), -8).'-'.$this->compteur++;
        $bonLivraisonOrigine = $this->validerBLJetable($commande, $numBonLivraison, [$produit->getIdProduit() => 15]);

        $this->modifierAnnulerBonLivraisonUseCase->execute($bonLivraisonOrigine, null, 'testeur.t7-m8');

        $bonsLivraisonRestants = $this->connection->fetchAllAssociative('SELECT * FROM BonLivraison WHERE IDCommande = ?', [$commande->getIdCommande()]);
        self::assertCount(0, $bonsLivraisonRestants, 'Précondition : aucun BL ne doit survivre après une annulation pure (T14).');

        $crawler = $this->client->request('GET', '/ventes/recherche/'.$commande->getIdCommande());
        self::assertResponseIsSuccessful();

        $lienBc = $crawler->filter('a[href="'.$this->genererUrl('edition_imprimer_bon_commande', ['id' => $commande->getIdCommande()]).'"]');
        self::assertGreaterThan(0, $lienBc->count(), 'Le lien d\'impression du bon de commande doit rester présent (la commande survit).');

        $lienImpressionBl = $crawler->filter('a[href*="/editions/bon-livraison/"]');
        self::assertSame(0, $lienImpressionBl->count(), 'Aucun lien d\'impression de BL ne doit apparaître : aucun BL vivant pour cette entrée historique (pas de document à imprimer).');
    }

    /**
     * `approvisionnement/entrees/afficher.html.twig` — présence du lien
     * d'impression sur l'écran de détail d'une entrée de stock.
     */
    public function testLeDetailDUneEntreeDeStockAfficheLeLienDImpression(): void
    {
        $magasinier = $this->creerUtilisateurJetable('t7-entree-lien', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $produit = $this->creerProduitJetable($this->magasin1);
        $entreeStock = $this->creerEntreeStockJetable($this->magasin1, $produit);

        $crawler = $this->client->request('GET', '/entrees-stock/'.$entreeStock->getIdEntreeStock());
        self::assertResponseIsSuccessful();

        $lien = $crawler->filter('a[href="'.$this->genererUrl('edition_imprimer_entree_stock', ['id' => $entreeStock->getIdEntreeStock()]).'"]');
        self::assertGreaterThan(0, $lien->count(), 'Le lien d\'impression de l\'entrée de stock doit apparaître.');
    }

    /**
     * `inventaire/comptage.html.twig` — un inventaire `EN_COURS` (branche
     * `{% if inventaire.statut == 'EN_COURS' %}` du gabarit) ne doit PAS
     * afficher le lien d'impression (condition côté template, Tâche 2).
     */
    public function testLeComptageDUnInventaireEnCoursNAffichePasLeLienDImpression(): void
    {
        $magasin = $this->creerMagasinJetable();
        $magasinier = $this->creerUtilisateurJetable('t7-inv-en-cours', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($magasin);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $inventaire = $this->creerInventaireJetable($magasin);
        self::assertSame('EN_COURS', $inventaire->getStatut(), 'Précondition : l\'inventaire jetable doit être EN_COURS.');

        $crawler = $this->client->request('GET', '/inventaires/'.$inventaire->getIdInventaire().'/comptage');
        self::assertResponseIsSuccessful();

        $lien = $crawler->filter('a[href="'.$this->genererUrl('edition_imprimer_inventaire', ['id' => $inventaire->getIdInventaire()]).'"]');
        self::assertSame(0, $lien->count(), 'Un inventaire EN_COURS ne doit PAS afficher le lien d\'impression.');
    }

    /**
     * `inventaire/comptage.html.twig` — un inventaire `VALIDE` (branche
     * `{% else %}` du gabarit) DOIT afficher le lien d'impression.
     *
     * Note (déjà remontée en revue de Tâche 5) : `ImpressionController::imprimerInventaire()`
     * n'a lui-même aucune vérification de statut côté contrôleur — ce test
     * porte UNIQUEMENT sur la présence du lien dans le gabarit, pas sur le
     * comportement du contrôleur si l'URL est appelée directement (déjà
     * couvert par la Tâche 5, pas dupliqué ici).
     */
    public function testLeComptageDUnInventaireValideAffocheLeLienDImpression(): void
    {
        $magasin = $this->creerMagasinJetable();
        $magasinier = $this->creerUtilisateurJetable('t7-inv-valide', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($magasin);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $inventaire = $this->creerInventaireJetable($magasin);
        $this->validerInventaireUseCase->execute($inventaire, 'testeur.t7-m8');
        self::assertSame('VALIDE', $inventaire->getStatut(), 'Précondition : l\'inventaire jetable doit être VALIDE après validation.');

        $crawler = $this->client->request('GET', '/inventaires/'.$inventaire->getIdInventaire().'/comptage');
        self::assertResponseIsSuccessful();

        $lien = $crawler->filter('a[href="'.$this->genererUrl('edition_imprimer_inventaire', ['id' => $inventaire->getIdInventaire()]).'"]');
        self::assertGreaterThan(0, $lien->count(), 'Un inventaire VALIDE doit afficher le lien d\'impression.');
    }

    /**
     * Génère l'URL absolue attendue pour une route — même routeur que celui
     * utilisé par Twig (`path()`), pour comparer exactement les attributs
     * `href` rendus.
     *
     * @param array<string, mixed> $parametres
     */
    private function genererUrl(string $route, array $parametres): string
    {
        return self::getContainer()->get('router')->generate($route, $parametres);
    }

    private function creerClientJetable(): Client
    {
        $client = new Client();
        $client->setNom('Client HTTP T7 M8 '.substr(uniqid(), -8));
        $this->entityManager->persist($client);
        $this->entityManager->flush();

        return $client;
    }

    private function creerMagasinJetable(): Magasin
    {
        $magasin = new Magasin();
        $magasin->setNomMagasin(sprintf('Magasin jetable T7-M8 %s', substr(uniqid(), -8)));
        $magasin->setEstActive(true);
        $this->entityManager->persist($magasin);
        $this->entityManager->flush();

        return $magasin;
    }

    private function creerProduitJetable(Magasin $magasin): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('T7M8%s%02d', substr(uniqid(), -8), $this->compteur++),
            libelle: 'Produit HTTP T7 M8',
            description: null,
            idMagasin: $magasin->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.t7-m8')->produit;
    }

    private function approvisionnerJetable(Produit $produit, int $quantite): void
    {
        $commande = new SaisirEntreeStockCommande(
            idMagasin: (string) $produit->getMagasin()?->getIdMagasin(),
            idFournisseur: $this->fournisseur->getIdFournisseur(),
            refLivraison: 'APP-T7-M8-'.substr(uniqid(), -8).'-'.$this->compteur++,
            dateAppro: new \DateTimeImmutable('2026-01-01'),
            lignes: [new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        $this->saisirEntreeStockUseCase->execute($commande, 'testeur.t7-m8');
    }

    private function creerEntreeStockJetable(Magasin $magasin, Produit $produit): EntreeStock
    {
        $commande = new SaisirEntreeStockCommande(
            idMagasin: $magasin->getIdMagasin(),
            idFournisseur: $this->fournisseur->getIdFournisseur(),
            refLivraison: 'T7M8ENT'.substr(uniqid(), -8).$this->compteur++,
            dateAppro: new \DateTimeImmutable('2026-02-01'),
            lignes: [new LigneEntreeStockCommande(idProduit: (string) $produit->getIdProduit(), quantite: '5')],
        );

        return $this->saisirEntreeStockUseCase->execute($commande, 'testeur.t7-m8')->entreeStock;
    }

    /**
     * Vente directe réelle (Cas 3, VD) — même patron que
     * `RechercheVenteControllerTest::creerVenteDirecteJetable()`.
     */
    private function creerVenteDirecteJetable(Client $client, Produit $produit, int $quantite): \App\Application\Result\ValiderVenteDirecteResultat
    {
        $numBonLivraison = 'BL-T7-M8-'.substr(uniqid(), -8).'-'.$this->compteur++;
        $donnees = new ValiderVenteDirecteCommande(
            numFacture: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idClient: $client->getIdClient(),
            commun: false,
            numBonLivraison: $numBonLivraison,
            lignes: [new LigneVenteDirecteCommande(idProduit: (string) $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        return $this->validerVenteDirecteUseCase->execute($donnees, 'testeur.t7-m8');
    }

    /**
     * Commande Cas 1 (`ALC`) réelle — même patron que
     * `RechercheVenteControllerTest::creerCommandeAlcJetable()`.
     */
    private function creerCommandeAlcJetable(Client $client, Produit $produit, int $quantite): Commande
    {
        $donnees = new CreerCommandeCommande(
            idClient: $client->getIdClient(),
            idMagasin: null,
            commun: false,
            dateCommande: new \DateTimeImmutable('2026-01-15'),
            numeroBonCommande: 'BC-T7-M8-'.substr(uniqid(), -8).'-'.$this->compteur++,
            lignes: [new LigneCommandeCommande(idProduit: $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        return $this->creerCommandeUseCase->execute($donnees, 'testeur.t7-m8')->commande;
    }

    /**
     * @param array<string, int> $quantitesParIdProduit
     */
    private function validerBLJetable(Commande $commande, string $numBonLivraison, array $quantitesParIdProduit): \App\Domain\Entity\BonLivraison
    {
        $lignes = [];
        foreach ($quantitesParIdProduit as $idProduit => $quantite) {
            $lignes[] = new LigneBonLivraisonCommande(idProduit: (string) $idProduit, quantite: (string) $quantite);
        }

        $donnees = new ValiderBonLivraisonCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idCommande: $commande->getIdCommande(),
            numBonLivraison: $numBonLivraison,
            lignes: $lignes,
        );

        return $this->validerBonLivraisonUseCase->execute($commande, $donnees, 'testeur.t7-m8')->bonLivraison;
    }

    private function creerInventaireJetable(Magasin $magasin): Inventaire
    {
        return $this->creerInventaireUseCase->execute(
            new CreerInventaireCommande(idMagasin: $magasin->getIdMagasin(), date: null, commentaire: null, lignes: []),
            'testeur.t7-m8',
        );
    }

    /**
     * @param list<string> $roles
     */
    private function creerUtilisateurJetable(string $prefixe, array $roles): User
    {
        $utilisateur = new User();
        $utilisateur->setEmail(sprintf('t7m8.%s.%s@t.test', $prefixe, substr(uniqid(), -8)));
        $utilisateur->setRoles($roles);
        $utilisateur->setPassword($this->passwordHasher->hashPassword($utilisateur, self::MOT_DE_PASSE));
        $utilisateur->setFirstConnexion(false);

        $this->entityManager->persist($utilisateur);
        $this->entityManager->flush();

        self::assertNotNull($utilisateur->getId(), 'Précondition : l\'utilisateur jetable doit avoir été réellement persisté.');

        return $utilisateur;
    }
}
