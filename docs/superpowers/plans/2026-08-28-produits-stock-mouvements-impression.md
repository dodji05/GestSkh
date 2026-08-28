# Module Produits — consultation stock/mouvements + impression — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Faire évoluer le module Produits : liste paginée avec sélection multiple + impression PDF, fiche produit détaillée avec stock actuel/virtuel/totaux et 3 onglets (Mouvements/Entrées/Sorties).

**Architecture:** Réutilisation maximale de l'existant — aucune nouvelle règle métier, aucun nouveau champ en base. `MouvementStockRepository::historiqueParProduit()` (inchangée) alimente à elle seule totaux + 3 onglets de la fiche produit. `StockRepository::trouverQuantitesParProduits()` (batch, déjà existante) évite tout N+1 sur la colonne stock, liste comme impression. L'impression PDF réutilise le patron `Dompdf` déjà en place dans `ImpressionController` (module Éditions).

**Tech Stack:** Symfony 8, Doctrine ORM, Twig, Stimulus, dompdf, PHPUnit.

**Spec:** `docs/superpowers/specs/2026-08-28-produits-stock-mouvements-impression-design.md`

## Global Constraints

- CLAUDE.md règle 1 : aucune colonne ajoutée, aucun changement de structure des tables legacy — "stock virtuel" est un calcul d'affichage (`totalApprovisionné − totalSorti`), jamais stocké.
- CLAUDE.md règle 3 : aucune logique métier dans les contrôleurs — les calculs de totaux/répartition par sens restent de la simple agrégation d'affichage sur un résultat déjà chargé, pas une nouvelle règle RG-*.
- CLAUDE.md règle 4 : `GestionnaireStock` seul écrivain de `Stock`/`MouvementStock` — ce chantier est intégralement en LECTURE SEULE sur ces deux tables.
- **Ne jamais modifier `MouvementStockRepository::historiqueParProduit()`** ni son tri : elle est aussi consommée par `ControleurCoherenceStock` (M8), qui dépend de son ordre chronologique croissant pour vérifier la chaîne `StockAvant`/`StockAprès`. L'inversion pour l'affichage (plus récent d'abord) se fait par `array_reverse()` côté contrôleur, jamais dans le repository.
- N+1 : le stock affiché (liste et impression) est **toujours** chargé en batch via `StockRepository::trouverQuantitesParProduits()`, jamais une requête par produit. `Produit.magasin` est chargé en eager (`leftJoin`+`addSelect`) sur la liste paginée.
- Pagination : même patron `?page=`/taille fixe/`limite+1` déjà utilisé ailleurs dans ce projet.
- Sélection multiple : cases nommées `ids_produits[{IDProduit}]` — convention déjà établie (`ProduitController::extraireIdsProduits()`/`TransfertProduitController`), réutilisée telle quelle.
- Impression : PDF via `Dompdf`, même patron que `ImpressionController::nouveauDompdf()` — **aucun audit** sur cette impression de liste (décision actée en design, écart assumé par rapport aux 4 impressions de documents existantes, qui elles auditent).
- Après CHAQUE tâche : `export PATH="/Applications/MAMP/bin/php/php8.4.17/bin:$PATH"` puis lancer les tests indiqués avant de commiter.

---

### Task 1 : `ProduitRepository::listerVisiblesPar()` — pagination + eager-load magasin

**Files:**
- Modify: `src/Infrastructure/Repository/ProduitRepository.php`
- Test: `tests/Integration/ProduitRepositoryEtatStockTest.php` (créer)

**Interfaces:**
- Produces: `ProduitRepository::listerVisiblesPar(PerimetreMagasin $perimetre, ?int $limite = null, ?int $offset = null): array` — signature étendue (les 2 nouveaux paramètres sont optionnels, tous les appelants existants restent valides sans modification).

- [ ] **Step 1: Écrire le test qui échoue**

Créer `tests/Integration/ProduitRepositoryEtatStockTest.php` :

```php
<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerModifierProduitCommande;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Service\PerimetreMagasin;
use App\Infrastructure\Repository\ProduitRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ProduitRepositoryEtatStockTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private ProduitRepository $produitRepository;

    private CreerModifierProduitUseCase $creerProduitUseCase;

    private Magasin $magasin1;

    private int $compteur = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->produitRepository = self::getContainer()->get(ProduitRepository::class);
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

    public function testLimiteEtOffsetPaginent(): void
    {
        $references = [];
        for ($i = 0; $i < 3; ++$i) {
            $references[] = $this->creerProduitJetable()->getReference();
        }
        sort($references);

        $perimetre = new PerimetreMagasin(estAdministrateur: true, idsMagasinsVisibles: []);

        // Tri ASC par référence (comportement inchangé de la méthode) — sur
        // un jeu de données partagé avec le reste du projet, on vérifie
        // seulement que limite/offset renvoient bien des tranches distinctes
        // et non-chevauchantes de la MÊME taille demandée, pas des valeurs
        // absolues.
        $page1 = $this->produitRepository->listerVisiblesPar($perimetre, limite: 2, offset: 0);
        $page2 = $this->produitRepository->listerVisiblesPar($perimetre, limite: 2, offset: 2);

        self::assertCount(2, $page1);
        self::assertCount(2, $page2);

        $idsPage1 = array_map(static fn (Produit $p): ?string => $p->getIdProduit(), $page1);
        $idsPage2 = array_map(static fn (Produit $p): ?string => $p->getIdProduit(), $page2);
        self::assertEmpty(array_intersect($idsPage1, $idsPage2), 'Deux pages distinctes ne doivent jamais se recouper.');
    }

    public function testLeMagasinEstChargeEnEager(): void
    {
        $produit = $this->creerProduitJetable();

        $this->entityManager->clear();

        $perimetre = new PerimetreMagasin(estAdministrateur: true, idsMagasinsVisibles: []);
        $resultat = $this->produitRepository->listerVisiblesPar($perimetre, limite: 5000, offset: 0);

        $trouve = null;
        foreach ($resultat as $candidat) {
            if ($candidat->getIdProduit() === $produit->getIdProduit()) {
                $trouve = $candidat;
            }
        }

        self::assertNotNull($trouve);
        self::assertNotNull($trouve->getMagasin());
        self::assertSame($this->magasin1->getNomMagasin(), $trouve->getMagasin()->getNomMagasin());
    }

    public function testSansLimiteNiOffsetLeComportementExistantEstInchange(): void
    {
        $produit = $this->creerProduitJetable();

        $perimetre = new PerimetreMagasin(estAdministrateur: true, idsMagasinsVisibles: []);
        $resultat = $this->produitRepository->listerVisiblesPar($perimetre);

        $ids = array_map(static fn (Produit $p): ?string => $p->getIdProduit(), $resultat);
        self::assertContains($produit->getIdProduit(), $ids, 'Sans limite/offset, tous les produits visibles doivent toujours être retournés.');
    }

    private function creerProduitJetable(): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('ETS%s%02d', substr(uniqid(), -8), $this->compteur++),
            libelle: 'Produit test état stock',
            description: null,
            idMagasin: $this->magasin1->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.etat-stock')->produit;
    }
}
```

- [ ] **Step 2: Vérifier l'échec**

Run:
```
export PATH="/Applications/MAMP/bin/php/php8.4.17/bin:$PATH"
bash /Applications/MAMP/bin/startMysql.sh
php -d memory_limit=1G bin/phpunit tests/Integration/ProduitRepositoryEtatStockTest.php
```
Expected: FAIL — `Too few arguments to function ...listerVisiblesPar()` ou équivalent (signature actuelle n'accepte pas `limite`/`offset`).

- [ ] **Step 3: Modifier la méthode**

Dans `src/Infrastructure/Repository/ProduitRepository.php`, remplacer :

```php
    public function listerVisiblesPar(PerimetreMagasin $perimetre): array
    {
        if (!$perimetre->estAdministrateur && [] === $perimetre->idsMagasinsVisibles) {
            return [];
        }

        $qb = $this->createQueryBuilder('p')
            ->orderBy('p.reference', 'ASC');

        if (!$perimetre->estAdministrateur) {
            $qb->andWhere('p.magasin IN (:idsMagasinsVisibles)')
                ->setParameter('idsMagasinsVisibles', $perimetre->idsMagasinsVisibles);
        }

        return $qb->getQuery()->getResult();
    }
```

par :

```php
    /**
     * N+1 (demande du porteur de projet, 2026-08-28) : `templates/referentiel/produits/liste.html.twig`
     * affiche `produit.magasin.nomMagasin` sur CHAQUE ligne — sans ce
     * `leftJoin`/`addSelect`, chaque accès déclenchait une requête de
     * chargement paresseux séparée sur le proxy `Magasin` (une par produit
     * affiché). `leftJoin` (pas `join`) : `Produit.magasin` est nullable en
     * base (legacy), ne pas exclure un produit orphelin par erreur.
     *
     * Pagination (demande du porteur de projet, 2026-08-28) : `$limite`/
     * `$offset` optionnels, appliqués au niveau SQL — même patron déjà
     * établi ailleurs dans ce projet (`CommandeRepository::listerToutesVisiblesPar()`).
     * Rétro-compatible : tous les appels existants sans ces paramètres
     * gardent le comportement inchangé (liste complète).
     */
    public function listerVisiblesPar(
        PerimetreMagasin $perimetre,
        ?int $limite = null,
        ?int $offset = null,
    ): array {
        if (!$perimetre->estAdministrateur && [] === $perimetre->idsMagasinsVisibles) {
            return [];
        }

        $qb = $this->createQueryBuilder('p')
            ->leftJoin('p.magasin', 'm')
            ->addSelect('m')
            ->orderBy('p.reference', 'ASC');

        if (!$perimetre->estAdministrateur) {
            $qb->andWhere('p.magasin IN (:idsMagasinsVisibles)')
                ->setParameter('idsMagasinsVisibles', $perimetre->idsMagasinsVisibles);
        }

        if (null !== $limite) {
            $qb->setMaxResults($limite);
        }

        if (null !== $offset) {
            $qb->setFirstResult($offset);
        }

        return $qb->getQuery()->getResult();
    }
```

- [ ] **Step 4: Relancer le test, vérifier qu'il passe**

Run: `php -d memory_limit=1G bin/phpunit tests/Integration/ProduitRepositoryEtatStockTest.php`
Expected: PASS (3 tests)

- [ ] **Step 5: Vérifier la non-régression des appelants existants**

Run: `php -d memory_limit=1G bin/phpunit tests/Integration/ProduitControllerTest.php tests/Integration/CommandeRepositoryRechercheTest.php`

(Ce deuxième fichier ou tout autre test qui appelle `listerVisiblesPar()` sans les nouveaux paramètres — vérifie par `grep -rln "listerVisiblesPar" tests/` s'il y a d'autres fichiers à inclure ici.)

Expected: PASS, aucune régression.

- [ ] **Step 6: Commit**

```bash
git add src/Infrastructure/Repository/ProduitRepository.php tests/Integration/ProduitRepositoryEtatStockTest.php
git commit -m "feat(referentiel): ProduitRepository — pagination + eager-load magasin sur listerVisiblesPar()"
```

---

### Task 2 : Fiche produit — `ProduitController::fiche()` + template à onglets

**Files:**
- Modify: `src/Controller/Referentiel/ProduitController.php`
- Create: `templates/referentiel/produits/fiche.html.twig`
- Test: `tests/Integration/ProduitFicheControllerTest.php` (créer)

**Interfaces:**
- Consumes: `MouvementStockRepository::historiqueParProduit(Produit): list<MouvementStock>` (déjà existante, inchangée), `StockRepository::trouverParProduit(Produit): ?Stock` (déjà existante).
- Produces: route `produit_fiche` (GET `/produits/{id}/fiche`).

- [ ] **Step 1: Écrire le test qui échoue**

Créer `tests/Integration/ProduitFicheControllerTest.php` :

```php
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
use App\Application\UseCase\SaisirEntreeStockUseCase;
use App\Application\UseCase\ValiderBonLivraisonUseCase;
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
        self::assertStringContainsString('20', $texte, 'Total approvisionné doit apparaître.');
        self::assertStringContainsString('12', $texte, 'Total sorti doit apparaître.');
        self::assertStringContainsString('8', $texte, 'Stock virtuel (20-12=8) doit apparaître.');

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

    private function validerBLJetable(\App\Domain\Entity\Commande $commande, Produit $produit, string $numBl, int $quantite): void
    {
        $donnees = new ValiderBonLivraisonCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2020-06-02'),
            idCommande: $commande->getIdCommande(),
            numBonLivraison: $numBl,
            lignes: [new LigneBonLivraisonCommande(idProduit: (string) $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        $this->validerBonLivraisonUseCase->execute($commande, $donnees, 'testeur.fiche-produit');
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
```

- [ ] **Step 2: Vérifier l'échec**

Run: `php -d memory_limit=1G bin/phpunit tests/Integration/ProduitFicheControllerTest.php`
Expected: FAIL (404 — route inexistante).

- [ ] **Step 3: Ajouter l'action au contrôleur**

Dans `src/Controller/Referentiel/ProduitController.php`, ajouter les imports :

```php
use App\Domain\Entity\MouvementStock;
use App\Infrastructure\Repository\MouvementStockRepository;
use App\Infrastructure\Repository\StockRepository;
```

Puis ajouter, après `liste()` :

```php
    /**
     * Fiche détaillée d'un produit (demande du porteur de projet, 2026-08-28) :
     * stock actuel/virtuel + totaux approvisionné/sorti + 3 onglets
     * (Mouvements/Entrées/Sorties). UNE SEULE requête
     * (`MouvementStockRepository::historiqueParProduit()`, déjà existante,
     * INCHANGÉE — voir son docblock, consommée aussi par
     * `ControleurCoherenceStock` qui dépend de son tri ASC) alimente tout :
     * totaux et les 3 onglets en sont dérivés en PHP, sans requête
     * supplémentaire. Cloisonnement : même patron EXACT que `formulaire()`
     * ci-dessus (404 générique, jamais 403, si le produit est hors
     * périmètre).
     */
    #[Route('/produits/{id}/fiche', name: 'produit_fiche', methods: ['GET'])]
    public function fiche(
        string $id,
        ProduitRepository $produitRepository,
        MouvementStockRepository $mouvementStockRepository,
        StockRepository $stockRepository,
        PerimetreMagasinResolver $perimetreMagasinResolver,
    ): Response {
        $produit = $produitRepository->find($id);

        if (null === $produit) {
            throw $this->createNotFoundException(sprintf('Produit %s introuvable.', $id));
        }

        /** @var User $utilisateur */
        $utilisateur = $this->getUser();
        $perimetre = $perimetreMagasinResolver->pour($utilisateur);
        $idMagasinProduit = $produit->getMagasin()?->getIdMagasin();

        if (null === $idMagasinProduit || !$perimetre->peutVoirMagasin($idMagasinProduit)) {
            throw $this->createNotFoundException(sprintf('Produit %s introuvable.', $id));
        }

        $stock = $stockRepository->trouverParProduit($produit);
        $stockActuel = $stock?->getQuantiteEnStock() ?? '0';

        $mouvements = $mouvementStockRepository->historiqueParProduit($produit);

        $totalApprovisionne = 0;
        $totalSorti = 0;
        $entrees = [];
        $sorties = [];

        foreach ($mouvements as $mouvement) {
            $quantite = (int) $mouvement->getQuantite();

            if ('E' === $mouvement->getSens()) {
                $totalApprovisionne += $quantite;
                $entrees[] = $mouvement;
            } else {
                $totalSorti += $quantite;
                $sorties[] = $mouvement;
            }
        }

        return $this->render('referentiel/produits/fiche.html.twig', [
            'produit' => $produit,
            'stockActuel' => $stockActuel,
            'stockVirtuel' => $totalApprovisionne - $totalSorti,
            'totalApprovisionne' => $totalApprovisionne,
            'totalSorti' => $totalSorti,
            // Plus récent en premier (demande du porteur de projet) — inversé
            // ICI, jamais dans le repository partagé (voir docblock ci-dessus).
            'mouvements' => array_reverse($mouvements),
            'entrees' => array_reverse($entrees),
            'sorties' => array_reverse($sorties),
        ]);
    }
```

- [ ] **Step 4: Créer le template**

Créer `templates/referentiel/produits/fiche.html.twig` :

```twig
{% extends 'base.html.twig' %}

{% block title %}Fiche produit {{ produit.reference }}{% endblock %}

{% block body %}
    <h1>{{ produit.reference }} — {{ produit.libelle }}</h1>

    <p><a href="{{ path('produit_liste') }}">Retour à la liste des produits</a></p>

    <div class="row mb-4">
        <div class="col-md-3 col-6 mb-2">
            <div class="card"><div class="card-body">
                <div class="text-muted">Stock actuel</div>
                <div class="fs-4">{{ stockActuel }}</div>
            </div></div>
        </div>
        <div class="col-md-3 col-6 mb-2">
            <div class="card"><div class="card-body">
                <div class="text-muted">Stock virtuel</div>
                <div class="fs-4">{{ stockVirtuel }}</div>
            </div></div>
        </div>
        <div class="col-md-3 col-6 mb-2">
            <div class="card"><div class="card-body">
                <div class="text-muted">Total approvisionné</div>
                <div class="fs-4">{{ totalApprovisionne }}</div>
            </div></div>
        </div>
        <div class="col-md-3 col-6 mb-2">
            <div class="card"><div class="card-body">
                <div class="text-muted">Total sorti</div>
                <div class="fs-4">{{ totalSorti }}</div>
            </div></div>
        </div>
    </div>

    <ul class="nav nav-tabs" role="tablist">
        <li class="nav-item" role="presentation">
            <button class="nav-link active" data-bs-toggle="tab" data-bs-target="#onglet-mouvements" type="button" role="tab">Mouvements</button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link" data-bs-toggle="tab" data-bs-target="#onglet-entrees" type="button" role="tab">Entrées</button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link" data-bs-toggle="tab" data-bs-target="#onglet-sorties" type="button" role="tab">Sorties</button>
        </li>
    </ul>

    <div class="tab-content border border-top-0 p-3">
        <div class="tab-pane fade show active" id="onglet-mouvements" role="tabpanel">
            <table class="table">
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Type</th>
                        <th>Sens</th>
                        <th>Quantité</th>
                        <th>Document</th>
                    </tr>
                </thead>
                <tbody>
                    {% for mouvement in mouvements %}
                        <tr>
                            <td>{{ mouvement.saisiLe|date('d/m/Y H:i') }}</td>
                            <td>{{ mouvement.typeMouvement }}</td>
                            <td>{{ mouvement.sens == 'E' ? 'Entrée' : 'Sortie' }}</td>
                            <td>{{ mouvement.quantite }}</td>
                            <td>{{ mouvement.numDocumentSource ?? '—' }}</td>
                        </tr>
                    {% else %}
                        <tr><td colspan="5">Aucun mouvement.</td></tr>
                    {% endfor %}
                </tbody>
            </table>
        </div>

        <div class="tab-pane fade" id="onglet-entrees" role="tabpanel">
            <table class="table">
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Référence document</th>
                        <th>Quantité</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    {% for mouvement in entrees %}
                        <tr>
                            <td>{{ mouvement.saisiLe|date('d/m/Y H:i') }}</td>
                            <td>{{ mouvement.numDocumentSource ?? '—' }}</td>
                            <td>{{ mouvement.quantite }}</td>
                            <td>
                                {% if mouvement.typeDocumentSource == 'ENTREE_STOCK' and mouvement.idDocumentSource %}
                                    <a href="{{ path('entree_stock_afficher', { id: mouvement.idDocumentSource }) }}" class="btn btn-sm btn-outline-secondary">Détails</a>
                                {% endif %}
                            </td>
                        </tr>
                    {% else %}
                        <tr><td colspan="4">Aucune entrée.</td></tr>
                    {% endfor %}
                </tbody>
            </table>
        </div>

        <div class="tab-pane fade" id="onglet-sorties" role="tabpanel">
            <table class="table">
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Référence document</th>
                        <th>Quantité</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    {% for mouvement in sorties %}
                        <tr>
                            <td>{{ mouvement.saisiLe|date('d/m/Y H:i') }}</td>
                            <td>{{ mouvement.numDocumentSource ?? '—' }}</td>
                            <td>{{ mouvement.quantite }}</td>
                            <td>
                                {% if mouvement.typeDocumentSource == 'BON_LIVRAISON' and mouvement.idDocumentSource %}
                                    <a href="{{ path('bon_livraison_resume', { id: mouvement.idDocumentSource }) }}" class="btn btn-sm btn-outline-secondary">Détails</a>
                                {% endif %}
                            </td>
                        </tr>
                    {% else %}
                        <tr><td colspan="4">Aucune sortie.</td></tr>
                    {% endfor %}
                </tbody>
            </table>
        </div>
    </div>
{% endblock %}
```

- [ ] **Step 5: Relancer le test, vérifier qu'il passe**

Run: `php -d memory_limit=1G bin/phpunit tests/Integration/ProduitFicheControllerTest.php`
Expected: PASS (2 tests)

Si `data-bs-toggle`/`data-bs-target` ne fonctionnent pas visuellement en vrai navigateur (Bootstrap 5 JS pas chargé globalement dans `base.html.twig`), vérifie par `grep -rn "bootstrap" assets/` si le bundle JS Bootstrap est bien importé (déjà utilisé pour les modals `data-bs-toggle="modal"` dans `_modal_ajout_client.html.twig` — devrait fonctionner de la même façon, aucune configuration supplémentaire attendue).

- [ ] **Step 6: Commit**

```bash
git add src/Controller/Referentiel/ProduitController.php templates/referentiel/produits/fiche.html.twig tests/Integration/ProduitFicheControllerTest.php
git commit -m "feat(referentiel): fiche produit — stock actuel/virtuel, totaux, onglets Mouvements/Entrées/Sorties"
```

---

### Task 3 : Impression PDF d'une sélection de produits

**Files:**
- Modify: `src/Controller/Edition/ImpressionController.php`
- Create: `templates/edition/impression/produits.html.twig`
- Test: `tests/Integration/ImpressionProduitsControllerTest.php` (créer)

**Interfaces:**
- Consumes: `ProduitRepository::trouverParIdentifiants(list<string>): list<Produit>` (déjà existante), `StockRepository::trouverQuantitesParProduits(list<Produit>): array<string,string>` (déjà existante), `ImpressionController::nouveauDompdf(): Dompdf` (déjà existante, privée — accessible depuis la même classe).
- Produces: route `edition_imprimer_produits` (POST `/editions/produits/imprimer`).

- [ ] **Step 1: Écrire le test qui échoue**

Créer `tests/Integration/ImpressionProduitsControllerTest.php` :

```php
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

final class ImpressionProduitsControllerTest extends WebTestCase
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

    public function testImpressionAvecSelectionValideGenereUnPdf(): void
    {
        $magasinier = $this->creerUtilisateurJetable('impr-nominal', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $produit1 = $this->creerProduitJetable($this->magasin1);
        $produit2 = $this->creerProduitJetable($this->magasin1);

        $crawler = $this->client->request('GET', '/produits');
        self::assertResponseIsSuccessful();
        $csrfToken = $crawler->filter('input[name="_csrf_token"]')->first()->attr('value');

        $this->client->request('POST', '/editions/produits/imprimer', [
            'ids_produits' => [
                (string) $produit1->getIdProduit() => '1',
                (string) $produit2->getIdProduit() => '1',
            ],
            '_csrf_token' => $csrfToken,
        ]);

        self::assertResponseHeaderSame('Content-Type', 'application/pdf');
        $contenu = (string) $this->client->getResponse()->getContent();
        self::assertStringStartsWith('%PDF-', $contenu);
    }

    public function testImpressionSansSelectionRedirigeAvecMessage(): void
    {
        $magasinier = $this->creerUtilisateurJetable('impr-vide', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $crawler = $this->client->request('GET', '/produits');
        $csrfToken = $crawler->filter('input[name="_csrf_token"]')->first()->attr('value');

        $this->client->request('POST', '/editions/produits/imprimer', [
            '_csrf_token' => $csrfToken,
        ]);

        self::assertResponseRedirects('/produits');
    }

    public function testUnProduitHorsPerimetreEstSilencieusementExclu(): void
    {
        $magasinier = $this->creerUtilisateurJetable('impr-cloisonne', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $produitMagasin2 = $this->creerProduitJetable($this->magasin2);

        $crawler = $this->client->request('GET', '/produits');
        $csrfToken = $crawler->filter('input[name="_csrf_token"]')->first()->attr('value');

        // Un magasinier du magasin 1 ne peut sélectionner AUCUN produit du
        // magasin 2 — même en forgeant la requête, il n'a rien de valide à
        // imprimer, donc redirection (comme une sélection vide), jamais un
        // PDF contenant un produit hors périmètre.
        $this->client->request('POST', '/editions/produits/imprimer', [
            'ids_produits' => [(string) $produitMagasin2->getIdProduit() => '1'],
            '_csrf_token' => $csrfToken,
        ]);

        self::assertResponseRedirects('/produits');
    }

    private function creerProduitJetable(Magasin $magasin): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('IMPR%s%02d', substr(uniqid(), -8), $this->compteur++),
            libelle: 'Produit test impression',
            description: null,
            idMagasin: $magasin.getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.impression-produits')->produit;
    }

    /**
     * @param list<string> $roles
     */
    private function creerUtilisateurJetable(string $prefixe, array $roles): User
    {
        $utilisateur = new User();
        $utilisateur->setEmail(sprintf('imprp.%s.%s@t.test', $prefixe, substr(uniqid(), -8)));
        $utilisateur->setRoles($roles);
        $utilisateur->setPassword($this->passwordHasher->hashPassword($utilisateur, self::MOT_DE_PASSE));
        $utilisateur->setFirstConnexion(false);

        $this->entityManager->persist($utilisateur);
        $this->entityManager->flush();

        self::assertNotNull($utilisateur->getId());

        return $utilisateur;
    }
}
```

Corrige la coquille `$magasin.getIdMagasin()` → `$magasin->getIdMagasin()` en recopiant ce test (erreur de frappe dans ce brief, PHP n'a pas d'opérateur `.` d'accès de propriété — utilise toujours `->`).

- [ ] **Step 2: Vérifier l'échec**

Run: `php -d memory_limit=1G bin/phpunit tests/Integration/ImpressionProduitsControllerTest.php`
Expected: FAIL (404 — route inexistante).

- [ ] **Step 3: Ajouter l'action au contrôleur**

Dans `src/Controller/Edition/ImpressionController.php`, ajouter les imports :

```php
use App\Domain\Entity\Produit;
use App\Domain\Service\PerimetreMagasin;
use App\Infrastructure\Repository\ProduitRepository;
use App\Infrastructure\Repository\StockRepository;
use Symfony\Component\HttpFoundation\Request;
```

Puis ajouter, après `imprimerInventaire()` (fin de classe, avant l'accolade fermante) :

```php

    /**
     * Impression PDF d'une sélection libre de produits (demande du porteur
     * de projet, 2026-08-28) — DIFFÈRE des 4 impressions ci-dessus sur deux
     * points, tous deux assumés et documentés dans la spec de ce lot
     * (docs/superpowers/specs/2026-08-28-produits-stock-mouvements-impression-design.md
     * §3) :
     * - POST (pas GET) : la sélection vient du corps de la requête
     *   (`ids_produits`), pas d'un `{id}` unique dans l'URL.
     * - AUCUN audit `Action::IMPRESSION` : il n'y a pas de document source
     *   unique (`IDDocumentSource`) sur lequel l'accrocher, juste une
     *   sélection ad hoc de produits — écart délibéré par rapport au patron
     *   des 4 impressions de documents.
     *
     * Cloisonnement : jamais confiance aux IDs postés — chaque produit
     * résolu est revérifié contre le périmètre magasin de l'utilisateur ;
     * un produit hors périmètre est silencieusement exclu (jamais une
     * fuite d'information sur son existence).
     */
    #[Route('/editions/produits/imprimer', name: 'edition_imprimer_produits', methods: ['POST'])]
    public function imprimerProduits(
        Request $request,
        ProduitRepository $produitRepository,
        StockRepository $stockRepository,
        PerimetreMagasinResolver $perimetreMagasinResolver,
    ): Response {
        if (!$this->isCsrfTokenValid('produits-imprimer', (string) $request->request->get('_csrf_token'))) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }

        $ids = array_map(strval(...), array_keys($request->request->all('ids_produits')));

        if ([] === $ids) {
            $this->addFlash('warning', 'Sélectionnez au moins un produit avant d\'imprimer.');

            return $this->redirectToRoute('produit_liste');
        }

        $produitsCandidats = $produitRepository->trouverParIdentifiants($ids);

        /** @var User $utilisateur */
        $utilisateur = $this->getUser();
        $perimetre = $perimetreMagasinResolver->pour($utilisateur);

        $produits = array_values(array_filter(
            $produitsCandidats,
            static function (Produit $produit) use ($perimetre): bool {
                $idMagasin = $produit->getMagasin()?->getIdMagasin();

                return null !== $idMagasin && $perimetre->peutVoirMagasin($idMagasin);
            },
        ));

        if ([] === $produits) {
            $this->addFlash('warning', 'Aucun produit valide sélectionné.');

            return $this->redirectToRoute('produit_liste');
        }

        $stocks = $stockRepository->trouverQuantitesParProduits($produits);

        $dompdf = $this->nouveauDompdf();
        $dompdf->loadHtml($this->renderView('edition/impression/produits.html.twig', [
            'produits' => $produits,
            'stocks' => $stocks,
            'dateImpression' => new \DateTimeImmutable(),
        ]));
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        return new Response($dompdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="liste-produits.pdf"',
        ]);
    }
```

Ajoute aussi `use App\Domain\Entity\User;` s'il n'est pas déjà importé (déjà présent — vérifie avec `grep -n "use App.Domain.Entity.User" src/Controller/Edition/ImpressionController.php` avant d'en ajouter un doublon).

- [ ] **Step 4: Créer le template PDF**

Créer `templates/edition/impression/produits.html.twig` :

```twig
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <title>Liste des produits</title>
    <style>
        body { font-family: sans-serif; font-size: 12px; color: #222; }
        h1 { font-size: 18px; margin-bottom: 4px; }
        .en-tete { margin-bottom: 16px; font-size: 11px; color: #555; }
        table.lignes { width: 100%; border-collapse: collapse; margin-top: 12px; }
        table.lignes th, table.lignes td { border: 1px solid #999; padding: 4px 6px; text-align: left; }
        table.lignes th { background: #eee; }
    </style>
</head>
<body>
    <h1>Liste des produits</h1>

    <div class="en-tete">
        Imprimé le {{ dateImpression|date('d/m/Y H:i') }} — {{ produits|length }} produit(s)
    </div>

    <table class="lignes">
        <thead>
            <tr>
                <th>Référence</th>
                <th>Nom du produit</th>
                <th>Stock disponible</th>
            </tr>
        </thead>
        <tbody>
            {% for produit in produits %}
                <tr>
                    <td>{{ produit.reference }}</td>
                    <td>{{ produit.libelle }}</td>
                    <td>{{ stocks[produit.idProduit] ?? 0 }}</td>
                </tr>
            {% endfor %}
        </tbody>
    </table>
</body>
</html>
```

- [ ] **Step 5: Relancer le test, vérifier qu'il passe**

Run: `php -d memory_limit=1G bin/phpunit tests/Integration/ImpressionProduitsControllerTest.php`
Expected: PASS (3 tests)

- [ ] **Step 6: Commit**

```bash
git add src/Controller/Edition/ImpressionController.php templates/edition/impression/produits.html.twig tests/Integration/ImpressionProduitsControllerTest.php
git commit -m "feat(edition): impression PDF d'une sélection de produits (référence/nom/stock)"
```

---

### Task 4 : Liste produits — pagination, sélection multiple, intégration

**Files:**
- Modify: `src/Controller/Referentiel/ProduitController.php`
- Modify: `templates/referentiel/produits/liste.html.twig` (réécriture complète)
- Create: `assets/controllers/selection_multiple_controller.js`
- Test: `tests/Integration/ProduitControllerTest.php` (ajout de tests)

**Interfaces:**
- Consumes: `ProduitRepository::listerVisiblesPar()` (Task 1, paginée), `StockRepository::trouverQuantitesParProduits()` (déjà existante), routes `produit_fiche` (Task 2) et `edition_imprimer_produits` (Task 3).

- [ ] **Step 1: Écrire les tests qui échouent**

Ajouter à `tests/Integration/ProduitControllerTest.php` (vérifie d'abord les imports/fixtures déjà présents dans ce fichier par `grep -n "private function\|^use " tests/Integration/ProduitControllerTest.php` pour réutiliser exactement les mêmes helpers plutôt que d'en dupliquer) :

```php
    public function testLaListeAfficheLesCasesACocherEtLaColonneStock(): void
    {
        $utilisateur = $this->creerUtilisateurJetable('liste-checkbox', ['ROLE_MAGASINIER']);
        $magasin1 = $this->entityManager->getRepository(\App\Domain\Entity\Magasin::class)->find('1');
        self::assertInstanceOf(\App\Domain\Entity\Magasin::class, $magasin1);
        $utilisateur->setMagasin($magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($utilisateur);

        $crawler = $this->client->request('GET', '/produits');
        self::assertResponseIsSuccessful();

        self::assertGreaterThan(0, $crawler->filter('input[type="checkbox"][name^="ids_produits"]')->count(), 'Chaque ligne doit avoir une case à cocher nommée ids_produits[...].');
        self::assertGreaterThan(0, $crawler->filter('button:contains("Imprimer")')->count());
        self::assertSame('disabled', $crawler->filter('button:contains("Imprimer")')->attr('disabled'), 'Le bouton Imprimer doit être désactivé tant qu\'aucune sélection n\'est faite.');
        self::assertGreaterThan(0, $crawler->filter('a:contains("Détails")')->count(), 'Chaque ligne doit avoir un lien Détails vers la fiche produit.');
    }

    public function testLaListeEstPaginee(): void
    {
        $utilisateur = $this->creerUtilisateurJetable('liste-pagination', ['ROLE_ADMIN']);
        $this->client->loginUser($utilisateur);

        $crawler = $this->client->request('GET', '/produits');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Page 1', $crawler->text());

        $crawler2 = $this->client->request('GET', '/produits?page=2');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Page 2', $crawler2->text());
    }
```

(Adapte `creerUtilisateurJetable()` au nom EXACT de la méthode déjà présente dans ce fichier si elle diffère légèrement — ne duplique jamais un helper déjà existant sous un autre nom.)

- [ ] **Step 2: Vérifier l'échec**

Run: `php -d memory_limit=1G bin/phpunit tests/Integration/ProduitControllerTest.php --filter "testLaListeAfficheLesCasesACocherEtLaColonneStock|testLaListeEstPaginee"`
Expected: FAIL (pas de case à cocher / pas de pagination dans le rendu actuel).

- [ ] **Step 3: Modifier `liste()`**

Dans `src/Controller/Referentiel/ProduitController.php`, ajouter l'import `use Symfony\Component\HttpFoundation\Request;` s'il manque (déjà présent — vérifie avant d'ajouter un doublon), ajouter `use App\Infrastructure\Repository\StockRepository;` (peut déjà être ajouté par la Task 2 — vérifie avant doublon), et ajouter la constante de classe (juste après `final class ProduitController extends AbstractController {`) :

```php
    private const TAILLE_PAGE = 50;
```

Remplacer :

```php
    #[Route('/produits', name: 'produit_liste', methods: ['GET'])]
    public function liste(ProduitRepository $produitRepository, PerimetreMagasinResolver $perimetreMagasinResolver): Response
    {
        /** @var User $utilisateur */
        $utilisateur = $this->getUser();

        $perimetre = $perimetreMagasinResolver->pour($utilisateur);

        $produits = $produitRepository->listerVisiblesPar($perimetre);

        return $this->render('referentiel/produits/liste.html.twig', [
            'produits' => $produits,
        ]);
    }
```

par :

```php
    /**
     * Pagination (demande du porteur de projet, 2026-08-28) — même patron
     * que les autres listes déjà paginées de ce projet : `?page=`, taille
     * fixe, `self::TAILLE_PAGE + 1` lignes demandées pour détecter une page
     * suivante sans `COUNT()` séparé. Stock chargé en BATCH
     * (`StockRepository::trouverQuantitesParProduits()`, déjà existante) sur
     * les seuls produits de la page — jamais une requête par produit.
     */
    #[Route('/produits', name: 'produit_liste', methods: ['GET'])]
    public function liste(
        Request $request,
        ProduitRepository $produitRepository,
        StockRepository $stockRepository,
        PerimetreMagasinResolver $perimetreMagasinResolver,
    ): Response {
        /** @var User $utilisateur */
        $utilisateur = $this->getUser();

        $perimetre = $perimetreMagasinResolver->pour($utilisateur);

        $page = max(1, (int) $request->query->get('page', '1'));
        $offset = ($page - 1) * self::TAILLE_PAGE;

        $produits = $produitRepository->listerVisiblesPar($perimetre, limite: self::TAILLE_PAGE + 1, offset: $offset);

        $pageSuivanteExiste = count($produits) > self::TAILLE_PAGE;
        if ($pageSuivanteExiste) {
            $produits = array_slice($produits, 0, self::TAILLE_PAGE);
        }

        $stocks = $stockRepository->trouverQuantitesParProduits($produits);

        return $this->render('referentiel/produits/liste.html.twig', [
            'produits' => $produits,
            'stocks' => $stocks,
            'page' => $page,
            'pageSuivanteExiste' => $pageSuivanteExiste,
        ]);
    }
```

- [ ] **Step 4: Réécrire le template**

Remplacer intégralement `templates/referentiel/produits/liste.html.twig` :

```twig
{% extends 'base.html.twig' %}

{% block title %}Produits{% endblock %}

{% block body %}
    <h1>Produits</h1>

    {% for type, messages in app.flashes %}
        {% for message in messages %}
            <div class="alert alert-{{ type == 'success' ? 'success' : (type == 'warning' ? 'warning' : 'info') }}">{{ message }}</div>
        {% endfor %}
    {% endfor %}

    <p><a class="btn btn-primary" href="{{ path('produit_nouveau') }}">Nouveau produit</a></p>

    {% if is_granted('TRANSFERER_PRODUIT') %}
        <p>
            <a href="{{ path('produit_transfert_selection') }}">Transférer des produits</a>
            &middot;
            <a href="{{ path('produit_transfert_historique') }}">Historique des transferts</a>
        </p>
    {% endif %}

    {% if is_granted('GENERER_CODES_BARRES') %}
        <p>
            <a href="{{ path('produit_codes_barres') }}">Rattrapage des codes-barres manquants ou en doublon</a>
        </p>
    {% endif %}

    {# Sélection multiple + impression (demande du porteur de projet,
       2026-08-28) : les cases à cocher utilisent l'attribut HTML5 `form="..."`
       pour être associées au formulaire d'impression SANS être son
       descendant DOM direct — ce qui évite d'imbriquer ce formulaire dans le
       tableau, où chaque ligne porte déjà son PROPRE petit formulaire pour
       "Supprimer" (imbriquer des <form> est invalide en HTML). #}
    <div data-controller="selection-multiple">
        <form id="formulaireImpressionProduits" method="post" action="{{ path('edition_imprimer_produits') }}" target="_blank">
            <input type="hidden" name="_csrf_token" value="{{ csrf_token('produits-imprimer') }}">
        </form>

        <div class="mb-2">
            <button type="button" class="btn btn-sm btn-outline-secondary" data-action="selection-multiple#toutCocher">Tout sélectionner</button>
            <button type="button" class="btn btn-sm btn-outline-secondary" data-action="selection-multiple#toutDecocher">Tout désélectionner</button>
            <button type="submit" form="formulaireImpressionProduits" class="btn btn-primary" data-selection-multiple-target="boutonImprimer" disabled>Imprimer</button>
        </div>

        <table class="table">
            <thead>
                <tr>
                    <th><input type="checkbox" data-selection-multiple-target="caseGlobale" data-action="change->selection-multiple#basculerTout"></th>
                    <th>Référence</th>
                    <th>Libellé</th>
                    <th>Magasin</th>
                    <th>Code-barre</th>
                    <th>Stock disponible</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                {% for produit in produits %}
                    <tr>
                        <td>
                            <input type="checkbox" name="ids_produits[{{ produit.idProduit }}]" value="1"
                                   form="formulaireImpressionProduits"
                                   data-selection-multiple-target="caseLigne" data-action="change->selection-multiple#uneCaseChangee">
                        </td>
                        <td>{{ produit.reference }}</td>
                        <td>{{ produit.libelle }}</td>
                        <td>{{ produit.magasin ? produit.magasin.nomMagasin : '—' }}</td>
                        <td>{{ produit.codeBarreProduit ?? '—' }}</td>
                        <td>{{ stocks[produit.idProduit] ?? 0 }}</td>
                        <td>
                            <a href="{{ path('produit_fiche', { id: produit.idProduit }) }}" class="btn btn-sm btn-outline-secondary">Détails</a>
                            <a href="{{ path('produit_modifier', { id: produit.idProduit }) }}">Modifier</a>
                            {% if is_granted('SUPPRIMER_PRODUIT') %}
                                <form method="post" action="{{ path('produit_supprimer', { id: produit.idProduit }) }}" style="display:inline" onsubmit="return confirm('Supprimer ce produit ?');">
                                    <input type="hidden" name="_csrf_token" value="{{ csrf_token('supprimer-produit') }}">
                                    <button type="submit" class="btn btn-link">Supprimer</button>
                                </form>
                            {% endif %}
                        </td>
                    </tr>
                {% else %}
                    <tr>
                        <td colspan="7">Aucun produit.</td>
                    </tr>
                {% endfor %}
            </tbody>
        </table>
    </div>

    <nav>
        {% if page > 1 %}
            <a class="btn btn-link" href="{{ path('produit_liste', { page: page - 1 }) }}">&laquo; Page précédente</a>
        {% endif %}

        <span>Page {{ page }}</span>

        {% if pageSuivanteExiste %}
            <a class="btn btn-link" href="{{ path('produit_liste', { page: page + 1 }) }}">Page suivante &raquo;</a>
        {% endif %}
    </nav>
{% endblock %}
```

- [ ] **Step 5: Créer le contrôleur Stimulus**

Créer `assets/controllers/selection_multiple_controller.js` :

```js
import { Controller } from '@hotwired/stimulus';

/**
 * Sélection multiple générique (case d'en-tête "tout cocher"/"tout
 * décocher", activation du bouton "Imprimer" dès qu'au moins une case est
 * cochée) — réutilisable pour tout tableau à sélection multiple de ce
 * projet, pas seulement la liste des produits.
 */
export default class extends Controller {
    static targets = ['caseGlobale', 'caseLigne', 'boutonImprimer'];

    toutCocher() {
        this.caseLigneTargets.forEach((caseACocher) => {
            caseACocher.checked = true;
        });
        this.actualiserBoutonImprimer();
    }

    toutDecocher() {
        this.caseLigneTargets.forEach((caseACocher) => {
            caseACocher.checked = false;
        });
        this.actualiserBoutonImprimer();
    }

    basculerTout() {
        const coche = this.caseGlobaleTarget.checked;
        this.caseLigneTargets.forEach((caseACocher) => {
            caseACocher.checked = coche;
        });
        this.actualiserBoutonImprimer();
    }

    uneCaseChangee() {
        this.actualiserBoutonImprimer();
    }

    actualiserBoutonImprimer() {
        const auMoinsUneCoche = this.caseLigneTargets.some((caseACocher) => caseACocher.checked);
        this.boutonImprimerTarget.disabled = !auMoinsUneCoche;
    }
}
```

- [ ] **Step 6: Relancer les tests, vérifier qu'ils passent**

Run: `php -d memory_limit=1G bin/phpunit tests/Integration/ProduitControllerTest.php`
Expected: PASS (tous les tests, anciens + nouveaux).

Si `crawler.filter('button:contains(...)')`/`crawler.filter('a:contains(...)')` échoue (le sélecteur CSS `:contains()` n'est pas standard, dépend de la présence du composant Symfony CssSelector avec extension jQuery-like) — remplace par une recherche sur le texte brut de la page (`self::assertStringContainsString('Imprimer', $crawler->text())`) et une vérification d'attribut séparée sur le bouton trouvé autrement (ex. `$crawler->filter('button[type="submit"][form="formulaireImpressionProduits"]')`). Adapte sans deviner, observe le rendu réel.

- [ ] **Step 7: Commit**

```bash
git add src/Controller/Referentiel/ProduitController.php templates/referentiel/produits/liste.html.twig assets/controllers/selection_multiple_controller.js tests/Integration/ProduitControllerTest.php
git commit -m "feat(referentiel): liste produits — pagination, sélection multiple, lien vers la fiche et l'impression"
```

---

### Task 5 : Vérification finale

**Files:** aucun nouveau fichier — vérification uniquement.

- [ ] **Step 1: Lancer la suite complète du projet**

Run:
```
export PATH="/Applications/MAMP/bin/php/php8.4.17/bin:$PATH"
php -d memory_limit=1G bin/phpunit
```
Expected: OK, tous les tests verts.

- [ ] **Step 2: Vérification manuelle (si un navigateur est disponible)**

Se connecter, ouvrir `/produits`, cocher 2-3 produits, cliquer "Imprimer" (vérifier l'ouverture d'un PDF dans un nouvel onglet avec les bonnes lignes), ouvrir la fiche d'un produit via "Détails" (vérifier les 3 onglets cliquables et leur contenu, les liens "Détails" des onglets Entrées/Sorties). Si aucun outil de navigateur n'est disponible, signaler explicitement ce point comme non couvert dans le rapport final plutôt que de prétendre l'avoir fait.

- [ ] **Step 3: Commit final si des ajustements ont eu lieu**

```bash
git add -A
git status
```

Si des fichiers non commités restent (ajustements de la Step 6 de la Task 4), commiter avec un message clair.

---

## Fin de plan

Une fois les 5 tâches terminées et la suite complète verte : suivre `superpowers:finishing-a-development-branch`.
