# Écran de gestion des bons de livraison — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Un écran centralisé listant tous les bons de livraison des 3 cas de vente (ALC/SBC/VD), avec
filtre par date de livraison et 4 actions par ligne (Détails, Mettre à jour la facture, Modifier,
Supprimer) — 3 de ces actions réutilisant des écrans déjà construits, la 4e (facture) portée par un
nouveau use case léger.

**Architecture:** Nouvelle méthode de listing sur `BonLivraisonRepository` (même patron de pagination/
cloisonnement/N+1 déjà établi sur `CommandeRepository`), un nouveau contrôleur d'action `liste()` +
`majFacture()` ajoutés à `BonLivraisonController` (classe existante), un nouveau use case léger
`MettreAJourFactureBonLivraisonUseCase` qui fait un `UPDATE` direct + une entrée `AuditLog` explicite
(PAS le mécanisme lourd de modification d'un BL validé — exception documentée dans le spec).

**Tech Stack:** Symfony 8, Doctrine ORM, Twig (AdminLTE 4), PHPUnit (tests d'intégration `KernelTestCase`/
`WebTestCase`).

**Spec:** `docs/superpowers/specs/2026-08-29-ecran-gestion-bons-livraison-design.md`

## Global Constraints

- CLAUDE.md règle 3 : aucune logique métier dans les contrôleurs — la garde « facture déjà renseignée »
  vit exclusivement dans `MettreAJourFactureBonLivraisonUseCase`, jamais vérifiée dans le contrôleur.
- CLAUDE.md règle 5 : une opération métier = une transaction Doctrine unique (`wrapInTransaction()`).
- CLAUDE.md règle 7 : toute écriture Symfony porte `Application = 'SYMFONY'`.
- `BonLivraison` N'IMPLÉMENTE PAS `Audited` (ne pas l'ajouter à cette entité dans ce plan) — l'entité a déjà
  des écritures étage-1 explicites ailleurs (`ModifierAnnulerBonLivraisonUseCase`), l'implémenter en plus
  doublerait l'audit sur ce mécanisme existant à chaque suppression/recréation.
- Aucune modification des routes/redirections/mécanismes existants de `bon_livraison_resume`/
  `bon_livraison_modifier`/`bon_livraison_annuler`.
- `Assert\Length(max: 50)` sur tout champ mappé à une colonne `VARCHAR(50)` (même patron déjà en place sur
  `numFacture`/`numProforma`/`numBonLivraison` dans les 3 DTO de validation existants).
- Traiter `null` ET chaîne vide/blanche (`'' === trim($valeur)`) comme « absent » partout où `NumFacture`
  est lu pour une décision (affichage du bouton, garde du use case).

---

## Task 1: `BonLivraisonRepository::listerTousVisiblesPar()`

**Files:**
- Modify: `src/Infrastructure/Repository/BonLivraisonRepository.php`
- Test: `tests/Integration/BonLivraisonRepositoryListeTest.php`

**Interfaces:**
- Consumes: `App\Domain\Service\PerimetreMagasin` (`estAdministrateur: bool`, `idsMagasinsVisibles: list<string>`,
  `peutVoirMagasin(string $idMagasin): bool` — déjà existant), `App\Infrastructure\Repository\LigneBLRepository`
  (déjà existant, méthode `trouverParBonLivraison(BonLivraison $bonLivraison): array` déjà existante).
- Produces: `BonLivraisonRepository::listerTousVisiblesPar(PerimetreMagasin $perimetre, ?\DateTimeImmutable $dateDebut, ?\DateTimeImmutable $dateFin, ?int $limite = null, ?int $offset = null): array` (retourne `list<BonLivraison>`, `commande`/`commande.client` déjà chargés en eager — pas de N+1 côté template).

- [ ] **Step 1: Ajouter la dépendance `LigneBLRepository` au constructeur**

Dans `src/Infrastructure/Repository/BonLivraisonRepository.php`, remplacer le constructeur existant :

```php
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, BonLivraison::class);
    }
```

par :

```php
    public function __construct(
        ManagerRegistry $registry,
        private readonly LigneBLRepository $ligneBLRepository,
    ) {
        parent::__construct($registry, BonLivraison::class);
    }
```

- [ ] **Step 2: Écrire le test de visibilité (créateur non-admin, magasin propre)**

Créer `tests/Integration/BonLivraisonRepositoryListeTest.php` :

```php
<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerCommandeCommande;
use App\Application\Command\CreerModifierProduitCommande;
use App\Application\Command\LigneBonLivraisonCommande;
use App\Application\Command\LigneCommandeCommande;
use App\Application\Command\LigneLivraisonSansBonCommandeCommande;
use App\Application\Command\ValiderBonLivraisonCommande;
use App\Application\Command\ValiderLivraisonSansBonCommandeCommande;
use App\Application\UseCase\CreerCommandeUseCase;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Application\UseCase\ValiderBonLivraisonUseCase;
use App\Application\UseCase\ValiderLivraisonSansBonCommandeUseCase;
use App\Domain\Entity\BonLivraison;
use App\Domain\Entity\Client;
use App\Domain\Entity\Commande;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Service\PerimetreMagasin;
use App\Infrastructure\Repository\BonLivraisonRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class BonLivraisonRepositoryListeTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private BonLivraisonRepository $bonLivraisonRepository;

    private CreerCommandeUseCase $creerCommandeUseCase;

    private CreerModifierProduitUseCase $creerProduitUseCase;

    private ValiderBonLivraisonUseCase $validerBonLivraisonUseCase;

    private ValiderLivraisonSansBonCommandeUseCase $validerLivraisonSansBonCommandeUseCase;

    private Magasin $magasin1;

    private Magasin $magasin2;

    private Client $client;

    private int $compteur = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->bonLivraisonRepository = self::getContainer()->get(BonLivraisonRepository::class);
        $this->creerCommandeUseCase = self::getContainer()->get(CreerCommandeUseCase::class);
        $this->creerProduitUseCase = self::getContainer()->get(CreerModifierProduitUseCase::class);
        $this->validerBonLivraisonUseCase = self::getContainer()->get(ValiderBonLivraisonUseCase::class);
        $this->validerLivraisonSansBonCommandeUseCase = self::getContainer()->get(ValiderLivraisonSansBonCommandeUseCase::class);

        $this->connection->beginTransaction();

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        $this->magasin1 = $magasin1;

        $magasin2 = $this->entityManager->getRepository(Magasin::class)->find('2');
        self::assertInstanceOf(Magasin::class, $magasin2, 'Précondition : le magasin 2 doit exister.');
        $this->magasin2 = $magasin2;

        $client = new Client();
        $client->setNom('Client test liste BL '.substr(uniqid(), -8));
        $this->entityManager->persist($client);
        $this->entityManager->flush();
        $this->client = $client;
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testUnBlDuMagasin1EstVisibleParUnMagasinierDuMagasin1MaisPasDuMagasin2(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $bl = $this->creerBlAlcJetable($produit, 5);

        $perimetreMagasin1 = new PerimetreMagasin(estAdministrateur: false, idsMagasinsVisibles: [$this->magasin1->getIdMagasin()]);
        $resultatMagasin1 = $this->bonLivraisonRepository->listerTousVisiblesPar($perimetreMagasin1, null, null);
        $idsMagasin1 = array_map(static fn (BonLivraison $b): ?string => $b->getIdBonLivraison(), $resultatMagasin1);
        self::assertContains($bl->getIdBonLivraison(), $idsMagasin1);

        $perimetreMagasin2 = new PerimetreMagasin(estAdministrateur: false, idsMagasinsVisibles: [$this->magasin2->getIdMagasin()]);
        $resultatMagasin2 = $this->bonLivraisonRepository->listerTousVisiblesPar($perimetreMagasin2, null, null);
        $idsMagasin2 = array_map(static fn (BonLivraison $b): ?string => $b->getIdBonLivraison(), $resultatMagasin2);
        self::assertNotContains($bl->getIdBonLivraison(), $idsMagasin2);
    }

    public function testUnAdministrateurVoitLesBlDesDeuxMagasins(): void
    {
        $produit1 = $this->creerProduitJetable($this->magasin1);
        $bl1 = $this->creerBlAlcJetable($produit1, 5);
        $produit2 = $this->creerProduitJetable($this->magasin2);
        $bl2 = $this->creerBlSbcJetable($produit2, 3);

        $perimetreAdmin = new PerimetreMagasin(estAdministrateur: true, idsMagasinsVisibles: []);
        $resultat = $this->bonLivraisonRepository->listerTousVisiblesPar($perimetreAdmin, null, null);
        $ids = array_map(static fn (BonLivraison $b): ?string => $b->getIdBonLivraison(), $resultat);

        self::assertContains($bl1->getIdBonLivraison(), $ids);
        self::assertContains($bl2->getIdBonLivraison(), $ids);
    }

    public function testFiltreDateBornesIncluses(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $blAvant = $this->creerBlAlcJetableADate($produit, new \DateTimeImmutable('2020-01-01'), 5);
        $blDansLaPeriode = $this->creerBlAlcJetableADate($produit, new \DateTimeImmutable('2020-06-15'), 5);
        $blApres = $this->creerBlAlcJetableADate($produit, new \DateTimeImmutable('2020-12-31'), 5);

        $perimetreAdmin = new PerimetreMagasin(estAdministrateur: true, idsMagasinsVisibles: []);
        $resultat = $this->bonLivraisonRepository->listerTousVisiblesPar(
            $perimetreAdmin,
            new \DateTimeImmutable('2020-06-01 00:00:00'),
            new \DateTimeImmutable('2020-06-30 23:59:59'),
        );

        $ids = array_map(static fn (BonLivraison $b): ?string => $b->getIdBonLivraison(), $resultat);
        self::assertContains($blDansLaPeriode->getIdBonLivraison(), $ids);
        self::assertNotContains($blAvant->getIdBonLivraison(), $ids);
        self::assertNotContains($blApres->getIdBonLivraison(), $ids);
    }

    public function testLimiteEtOffsetPaginentEtLeClientEstChargeEnEager(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $bl1 = $this->creerBlAlcJetableADate($produit, new \DateTimeImmutable('2099-03-01'), 5);
        $bl2 = $this->creerBlAlcJetableADate($produit, new \DateTimeImmutable('2099-03-02'), 5);

        $this->entityManager->clear();

        $perimetreAdmin = new PerimetreMagasin(estAdministrateur: true, idsMagasinsVisibles: []);
        $page1 = $this->bonLivraisonRepository->listerTousVisiblesPar($perimetreAdmin, null, null, limite: 1, offset: 0);

        self::assertCount(1, $page1);
        self::assertSame($bl2->getIdBonLivraison(), $page1[0]->getIdBonLivraison(), 'DESC : le plus récent (2099-03-02) en premier.');
        self::assertNotNull($page1[0]->getCommande());
        self::assertNotNull($page1[0]->getCommande()->getClient());
        self::assertSame($this->client->getNom(), $page1[0]->getCommande()->getClient()->getNom());
    }

    private function creerProduitJetable(Magasin $magasin): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('LBL%s%02d', substr(uniqid(), -8), $this->compteur++),
            libelle: 'Produit test liste BL',
            description: null,
            idMagasin: $magasin->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.liste-bl')->produit;
    }

    private function creerBlAlcJetable(Produit $produit, int $quantite): BonLivraison
    {
        return $this->creerBlAlcJetableADate($produit, new \DateTimeImmutable('2020-06-15'), $quantite);
    }

    private function creerBlAlcJetableADate(Produit $produit, \DateTimeImmutable $date, int $quantite): BonLivraison
    {
        $commandeCommande = new CreerCommandeCommande(
            idClient: $this->client->getIdClient(),
            idMagasin: null,
            commun: false,
            dateCommande: $date,
            numeroBonCommande: sprintf('BC-LBL-%s%02d', substr(uniqid(), -8), $this->compteur++),
            lignes: [new LigneCommandeCommande(idProduit: (string) $produit->getIdProduit(), quantite: (string) $quantite)],
        );
        $commande = $this->creerCommandeUseCase->execute($commandeCommande, 'testeur.liste-bl')->commande;

        $donnees = new ValiderBonLivraisonCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: $date,
            idCommande: $commande->getIdCommande(),
            numBonLivraison: sprintf('BL-LBL-%s%02d', substr(uniqid(), -8), $this->compteur++),
            lignes: [new LigneBonLivraisonCommande(idProduit: (string) $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        return $this->validerBonLivraisonUseCase->execute($commande, $donnees, 'testeur.liste-bl')->bonLivraison;
    }

    private function creerBlSbcJetable(Produit $produit, int $quantite): BonLivraison
    {
        $donnees = new ValiderLivraisonSansBonCommandeCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2020-06-15'),
            idClient: $this->client->getIdClient(),
            commun: false,
            numBonLivraison: sprintf('BL-SBC-LBL-%s%02d', substr(uniqid(), -8), $this->compteur++),
            lignes: [new LigneLivraisonSansBonCommandeCommande(idProduit: (string) $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        return $this->validerLivraisonSansBonCommandeUseCase->execute($donnees, 'testeur.liste-bl')->bonLivraison;
    }
}
```

- [ ] **Step 3: Vérifier que le test échoue (méthode absente)**

Run: `php -d memory_limit=1G bin/phpunit tests/Integration/BonLivraisonRepositoryListeTest.php`
Expected: FAIL — `Call to undefined method App\Infrastructure\Repository\BonLivraisonRepository::listerTousVisiblesPar()`

- [ ] **Step 4: Implémenter `listerTousVisiblesPar()` et sa méthode privée de visibilité**

Dans `src/Infrastructure/Repository/BonLivraisonRepository.php`, ajouter (après le constructeur) :

```php
    /**
     * Écran de gestion des bons de livraison (spec 2026-08-29-ecran-gestion-bons-livraison-design.md
     * §3) : tous les BL des 3 cas (ALC/SBC/VD), triés du plus récent au plus
     * ancien par date de livraison, visibles selon le périmètre magasin de
     * l'appelant.
     *
     * `leftJoin`/`addSelect` sur `commande`/`commande.client` (N+1, même
     * raisonnement que `CommandeRepository::listerToutesVisiblesPar()`) : le
     * tableau affiche `commande.numeroBonCommande` et `commande.client.nom`
     * sur CHAQUE ligne — sans ce join, chaque accès déclenche une requête de
     * chargement paresseux séparée par ligne affichée.
     *
     * Pagination : `$limite`/`$offset` appliqués AU NIVEAU SQL, AVANT le
     * filtrage PHP par périmètre — même patron que
     * `CommandeRepository::listerToutesVisiblesPar()`/
     * `listerCandidatesEtatLivraisonVisiblesPar()`.
     *
     * @return list<BonLivraison>
     */
    public function listerTousVisiblesPar(
        PerimetreMagasin $perimetre,
        ?\DateTimeImmutable $dateDebut,
        ?\DateTimeImmutable $dateFin,
        ?int $limite = null,
        ?int $offset = null,
    ): array {
        if (!$perimetre->estAdministrateur && [] === $perimetre->idsMagasinsVisibles) {
            return [];
        }

        $qb = $this->createQueryBuilder('b')
            ->leftJoin('b.commande', 'c')
            ->addSelect('c')
            ->leftJoin('c.client', 'cl')
            ->addSelect('cl')
            ->orderBy('b.dateLivraison', 'DESC')
            ->addOrderBy('b.idBonLivraison', 'DESC');

        if (null !== $dateDebut) {
            $qb->andWhere('b.dateLivraison >= :dateDebut')
                ->setParameter('dateDebut', $dateDebut);
        }

        if (null !== $dateFin) {
            $qb->andWhere('b.dateLivraison <= :dateFin')
                ->setParameter('dateFin', $dateFin);
        }

        if (null !== $limite) {
            $qb->setMaxResults($limite);
        }

        if (null !== $offset) {
            $qb->setFirstResult($offset);
        }

        /** @var list<BonLivraison> $bonsLivraison */
        $bonsLivraison = $qb->getQuery()->getResult();

        return array_values(array_filter(
            $bonsLivraison,
            fn (BonLivraison $bonLivraison): bool => $this->estVisiblePar($bonLivraison, $perimetre),
        ));
    }

    /**
     * Visibilité d'un BL par périmètre magasin — même logique que
     * `CommandeRepository::estVisiblePar()`, mais directement sur les champs
     * propres du BL (`IDMagasin`/`commun` déjà renseignés à la création,
     * copiés depuis la Commande — inutile de la retraverser). Le cas
     * `commun` ligne-à-ligne reprend le même filtrage déjà fait dans
     * `BonLivraisonController::annuler()` : visible si au moins une
     * `LigneBL` porte un produit du périmètre de l'appelant.
     */
    private function estVisiblePar(BonLivraison $bonLivraison, PerimetreMagasin $perimetre): bool
    {
        if ($perimetre->estAdministrateur) {
            return true;
        }

        if ($perimetre->peutVoirMagasin((string) $bonLivraison->getIdMagasin())) {
            return true;
        }

        if (true !== $bonLivraison->isCommun()) {
            return false;
        }

        foreach ($this->ligneBLRepository->trouverParBonLivraison($bonLivraison) as $ligne) {
            $magasin = $ligne->getProduit()?->getMagasin();

            if (null !== $magasin && $perimetre->peutVoirMagasin((string) $magasin->getIdMagasin())) {
                return true;
            }
        }

        return false;
    }
```

Ajouter en haut du fichier, dans le bloc `use` : `use App\Domain\Service\PerimetreMagasin;`.

- [ ] **Step 5: Run test to verify it passes**

Run: `php -d memory_limit=1G bin/phpunit tests/Integration/BonLivraisonRepositoryListeTest.php -v`
Expected: `OK (4 tests, ...)`

- [ ] **Step 6: Commit**

```bash
git add src/Infrastructure/Repository/BonLivraisonRepository.php tests/Integration/BonLivraisonRepositoryListeTest.php
git commit -m "feat(vente): BonLivraisonRepository::listerTousVisiblesPar() — liste des BL des 3 cas, cloisonnement + pagination + filtre date"
```

---

## Task 2: Écran de liste — `BonLivraisonController::liste()` + template + navigation

**Files:**
- Modify: `src/Controller/Vente/BonLivraisonController.php`
- Create: `templates/vente/bons-livraison/liste.html.twig`
- Modify: `templates/_navigation.html.twig`
- Test: `tests/Integration/BonLivraisonListeControllerTest.php`

**Interfaces:**
- Consumes: `BonLivraisonRepository::listerTousVisiblesPar()` (Task 1).
- Produces: route `bon_livraison_liste` (`GET /bons-livraison`), utilisée par Task 4 pour la redirection
  post-mise-à-jour de facture.

- [ ] **Step 1: Écrire le test HTTP (échec attendu, route absente)**

Créer `tests/Integration/BonLivraisonListeControllerTest.php` :

```php
<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerCommandeCommande;
use App\Application\Command\CreerModifierProduitCommande;
use App\Application\Command\LigneBonLivraisonCommande;
use App\Application\Command\LigneCommandeCommande;
use App\Application\Command\ValiderBonLivraisonCommande;
use App\Application\UseCase\CreerCommandeUseCase;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Application\UseCase\ValiderBonLivraisonUseCase;
use App\Domain\Entity\BonLivraison;
use App\Domain\Entity\Client;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class BonLivraisonListeControllerTest extends WebTestCase
{
    private const MOT_DE_PASSE = 'Provisoire-2026-Xk!';

    private KernelBrowser $client;

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private UserPasswordHasherInterface $passwordHasher;

    private Magasin $magasin1;

    private int $compteur = 0;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->passwordHasher = self::getContainer()->get(UserPasswordHasherInterface::class);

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

    public function testLaListeAfficheUnBlAvecSesColonnes(): void
    {
        $admin = $this->creerUtilisateurJetable('admin-liste-bl', ['ROLE_ADMIN']);
        $this->client->loginUser($admin);

        $client = $this->creerClientJetable();
        $produit = $this->creerProduitJetable();
        $bl = $this->creerBlAlcJetable($client, $produit, 5, 'FACT-TEST-01');

        $this->client->request('GET', '/bons-livraison');

        self::assertResponseIsSuccessful();
        $contenu = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString($bl->getNumBonLivraison(), $contenu);
        self::assertStringContainsString('FACT-TEST-01', $contenu);
        self::assertStringContainsString($client->getNom(), $contenu);
    }

    public function testLeBoutonMajFactureEstPresentSiFactureAbsenteEtAbsentSiRenseignee(): void
    {
        $admin = $this->creerUtilisateurJetable('admin-liste-bl-facture', ['ROLE_ADMIN']);
        $this->client->loginUser($admin);

        $client = $this->creerClientJetable();
        $produit = $this->creerProduitJetable();
        $blSansFacture = $this->creerBlAlcJetable($client, $produit, 5, null);
        $blAvecFacture = $this->creerBlAlcJetable($client, $produit, 5, 'FACT-DEJA-LA');

        $this->client->request('GET', '/bons-livraison');

        self::assertResponseIsSuccessful();
        $crawler = $this->client->getCrawler();

        $lienSansFacture = $crawler->filter(sprintf('a[href*="/bons-livraison/%s/facture"]', $blSansFacture->getIdBonLivraison()));
        self::assertGreaterThan(0, $lienSansFacture->count(), 'Le lien de mise à jour de facture doit exister quand NumFacture est absent.');

        $lienAvecFacture = $crawler->filter(sprintf('a[href*="/bons-livraison/%s/facture"]', $blAvecFacture->getIdBonLivraison()));
        self::assertCount(0, $lienAvecFacture, 'Aucun lien cliquable de mise à jour de facture quand NumFacture est déjà renseigné.');
    }

    public function testUnMagasinierAuthentifieAccedeALaListe(): void
    {
        $magasinier = $this->creerUtilisateurJetable('magasinier-liste-bl', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $this->client->request('GET', '/bons-livraison');

        self::assertResponseIsSuccessful();
    }

    private function creerClientJetable(): Client
    {
        $client = new Client();
        $client->setNom('Client test écran liste BL '.substr(uniqid(), -8));
        $this->entityManager->persist($client);
        $this->entityManager->flush();

        return $client;
    }

    private function creerProduitJetable(): Produit
    {
        $creerProduitUseCase = static::getContainer()->get(CreerModifierProduitUseCase::class);

        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('LSBL%s%02d', substr(uniqid(), -8), $this->compteur++),
            libelle: 'Produit test écran liste BL',
            description: null,
            idMagasin: $this->magasin1->getIdMagasin(),
        );

        return $creerProduitUseCase->execute(null, $commande, 'testeur.ecran-liste-bl')->produit;
    }

    private function creerBlAlcJetable(Client $client, Produit $produit, int $quantite, ?string $numFacture): BonLivraison
    {
        $creerCommandeUseCase = static::getContainer()->get(CreerCommandeUseCase::class);
        $validerBonLivraisonUseCase = static::getContainer()->get(ValiderBonLivraisonUseCase::class);

        $commandeCommande = new CreerCommandeCommande(
            idClient: $client->getIdClient(),
            idMagasin: null,
            commun: false,
            dateCommande: new \DateTimeImmutable('2020-06-15'),
            numeroBonCommande: sprintf('BC-LSBL-%s%02d', substr(uniqid(), -8), $this->compteur++),
            lignes: [new LigneCommandeCommande(idProduit: (string) $produit->getIdProduit(), quantite: (string) $quantite)],
        );
        $commande = $creerCommandeUseCase->execute($commandeCommande, 'testeur.ecran-liste-bl')->commande;

        $donnees = new ValiderBonLivraisonCommande(
            numFacture: $numFacture,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2020-06-16'),
            idCommande: $commande->getIdCommande(),
            numBonLivraison: sprintf('BL-LSBL-%s%02d', substr(uniqid(), -8), $this->compteur++),
            lignes: [new LigneBonLivraisonCommande(idProduit: (string) $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        return $validerBonLivraisonUseCase->execute($commande, $donnees, 'testeur.ecran-liste-bl')->bonLivraison;
    }

    private function creerUtilisateurJetable(string $prefixe, array $roles): User
    {
        $utilisateur = new User();
        $utilisateur->setEmail(sprintf('t.%s.%s@t.test', $prefixe, substr(uniqid(), -8)));
        $utilisateur->setRoles($roles);
        $utilisateur->setPassword($this->passwordHasher->hashPassword($utilisateur, self::MOT_DE_PASSE));
        $utilisateur->setFirstConnexion(false);

        $this->entityManager->persist($utilisateur);
        $this->entityManager->flush();

        self::assertNotNull($utilisateur->getId(), 'Précondition : l\'utilisateur jetable doit avoir été réellement persisté.');

        return $utilisateur;
    }
}
```

Ajouter dans le bloc `use` : `use App\Domain\Entity\User;`, `use Symfony\Bundle\FrameworkBundle\KernelBrowser;`,
`use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;` (même 3 imports que
`tests/Integration/CommandeControllerTest.php`, patron d'authentification COPIÉ EXACTEMENT depuis ce
fichier — `creerUtilisateurJetable()` y est déjà défini mot pour mot, ne pas réinventer).

- [ ] **Step 2: Run test to verify it fails**

Run: `php -d memory_limit=1G bin/phpunit tests/Integration/BonLivraisonListeControllerTest.php`
Expected: FAIL — 404 (route `bon_livraison_liste` inexistante).

- [ ] **Step 3: Implémenter `BonLivraisonController::liste()`**

Ajouter à `src/Controller/Vente/BonLivraisonController.php`, dans la classe (avant `preparer()` ou après
`extraireLignes()` — peu importe l'ordre) :

```php
    private const TAILLE_PAGE = 50;
```

(à ajouter juste après `final class BonLivraisonController extends AbstractController` `{`)

```php
    /**
     * Écran de gestion des bons de livraison (spec
     * 2026-08-29-ecran-gestion-bons-livraison-design.md §3) : liste
     * centralisée des BL des 3 cas de vente, filtre par date de livraison,
     * pagination — même patron que `CommandeController::liste()`/
     * `listeParEtat()`.
     */
    #[Route('/bons-livraison', name: 'bon_livraison_liste', methods: ['GET'])]
    public function liste(
        Request $request,
        BonLivraisonRepository $bonLivraisonRepository,
        PerimetreMagasinResolver $perimetreMagasinResolver,
    ): Response {
        $this->denyAccessUnlessGranted(Permission::CONSULTER_DOCUMENTS_VENTE);

        /** @var User $utilisateur */
        $utilisateur = $this->getUser();
        $perimetre = $perimetreMagasinResolver->pour($utilisateur);

        $filtreDateDebut = (string) $request->query->get('date_debut', '');
        $filtreDateFin = (string) $request->query->get('date_fin', '');
        $page = max(1, (int) $request->query->get('page', '1'));
        $offset = ($page - 1) * self::TAILLE_PAGE;

        $bonsLivraison = $bonLivraisonRepository->listerTousVisiblesPar(
            $perimetre,
            $this->parseDateDebutDeJournee($filtreDateDebut),
            $this->parseFinDeJournee($filtreDateFin),
            limite: self::TAILLE_PAGE + 1,
            offset: $offset,
        );

        $pageSuivanteExiste = \count($bonsLivraison) > self::TAILLE_PAGE;
        if ($pageSuivanteExiste) {
            $bonsLivraison = \array_slice($bonsLivraison, 0, self::TAILLE_PAGE);
        }

        // Bouton "Mettre à jour la facture" actif uniquement si NumFacture
        // absent — `null` ET chaîne vide/blanche traités identiquement
        // (spec §6, demande explicite du porteur de projet).
        $facturesAbsentes = [];
        foreach ($bonsLivraison as $bonLivraison) {
            $numFacture = $bonLivraison->getNumFacture();
            $facturesAbsentes[(string) $bonLivraison->getIdBonLivraison()] = null === $numFacture || '' === trim($numFacture);
        }

        return $this->render('vente/bons-livraison/liste.html.twig', [
            'bonsLivraison' => $bonsLivraison,
            'facturesAbsentes' => $facturesAbsentes,
            'page' => $page,
            'pageSuivanteExiste' => $pageSuivanteExiste,
            'filtreDateDebut' => $filtreDateDebut,
            'filtreDateFin' => $filtreDateFin,
        ]);
    }

    /**
     * Même patron que `CommandeController::parseDateDebutDeJournee()`.
     */
    private function parseDateDebutDeJournee(string $valeur): ?\DateTimeImmutable
    {
        if ('' === $valeur) {
            return null;
        }

        try {
            return new \DateTimeImmutable($valeur.' 00:00:00');
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * Même patron que `CommandeController::parseFinDeJournee()`.
     */
    private function parseFinDeJournee(string $valeur): ?\DateTimeImmutable
    {
        if ('' === $valeur) {
            return null;
        }

        try {
            return new \DateTimeImmutable($valeur.' 23:59:59');
        } catch (\Exception) {
            return null;
        }
    }
```

Ajouter en haut du fichier, dans le bloc `use` : `use App\Infrastructure\Repository\BonLivraisonRepository;`
(déjà présent — vérifier avant d'ajouter un doublon).

- [ ] **Step 4: Créer le template `templates/vente/bons-livraison/liste.html.twig`**

```twig
{% extends 'base.html.twig' %}

{% block title %}Bons de livraison{% endblock %}

{#
    Écran de gestion des bons de livraison (spec
    2026-08-29-ecran-gestion-bons-livraison-design.md) — les 3 cas de vente
    (ALC/SBC/VD) confondus. `facturesAbsentes[idBonLivraison]` (bool) pilote
    l'état actif/inactif du bouton "Mettre à jour la facture" — calculé
    côté contrôleur, jamais recalculé ici (null/vide déjà normalisés).
#}

{% block body %}
    <h1>Bons de livraison</h1>

    {% for type, messages in app.flashes %}
        {% for message in messages %}
            <div class="alert alert-{{ type == 'success' ? 'success' : (type == 'danger' ? 'danger' : 'info') }}">{{ message }}</div>
        {% endfor %}
    {% endfor %}

    <form method="get" class="row g-2 mb-3">
        <div class="col-auto">
            <label class="form-label" for="filtreDateDebut">Livré du</label>
            <input type="date" name="date_debut" id="filtreDateDebut" class="form-control" value="{{ filtreDateDebut }}">
        </div>
        <div class="col-auto">
            <label class="form-label" for="filtreDateFin">Au</label>
            <input type="date" name="date_fin" id="filtreDateFin" class="form-control" value="{{ filtreDateFin }}">
        </div>
        <div class="col-auto align-self-end">
            <button type="submit" class="btn btn-outline-primary">Filtrer</button>
            <a href="{{ path('bon_livraison_liste') }}" class="btn btn-outline-secondary">Réinitialiser</a>
        </div>
    </form>

    <table class="table">
        <thead>
            <tr>
                <th>Date de livraison</th>
                <th>N° bon de commande</th>
                <th>N° bon de livraison</th>
                <th>N° facture</th>
                <th>Client</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
            {% for bonLivraison in bonsLivraison %}
                <tr>
                    <td>{{ bonLivraison.dateLivraison ? bonLivraison.dateLivraison|date('d/m/Y') : '—' }}</td>
                    <td>{{ bonLivraison.commande.numeroBonCommande ?? '—' }}</td>
                    <td>{{ bonLivraison.numBonLivraison }}</td>
                    <td>{{ bonLivraison.numFacture ?: '—' }}</td>
                    <td>{{ bonLivraison.commande.client ? bonLivraison.commande.client.nom : '—' }}</td>
                    <td>
                        <a href="{{ path('bon_livraison_resume', { id: bonLivraison.idBonLivraison }) }}" class="btn btn-sm btn-outline-secondary" title="Détails">
                            <i class="bi bi-eye"></i>
                        </a>

                        {% if facturesAbsentes[bonLivraison.idBonLivraison] %}
                            <a href="{{ path('bon_livraison_maj_facture', { id: bonLivraison.idBonLivraison }) }}" class="btn btn-sm btn-outline-secondary" title="Mettre à jour la facture">
                                <i class="bi bi-receipt"></i>
                            </a>
                        {% else %}
                            <button class="btn btn-sm btn-outline-secondary" type="button" disabled title="Numéro de facture déjà renseigné">
                                <i class="bi bi-receipt"></i>
                            </button>
                        {% endif %}

                        {% if is_granted('MODIFIER_BL', bonLivraison) %}
                            <a href="{{ path('bon_livraison_modifier', { id: bonLivraison.idBonLivraison }) }}" class="btn btn-sm btn-outline-secondary" title="Modifier">
                                <i class="bi bi-pencil"></i>
                            </a>
                        {% endif %}

                        {% if is_granted('ANNULER_BL', bonLivraison) %}
                            <a href="{{ path('bon_livraison_annuler', { id: bonLivraison.idBonLivraison }) }}" class="btn btn-sm btn-outline-danger" title="Supprimer">
                                <i class="bi bi-trash"></i>
                            </a>
                        {% endif %}
                    </td>
                </tr>
            {% else %}
                <tr>
                    <td colspan="6">
                        {% if pageSuivanteExiste %}
                            Aucun bon de livraison sur cette page — essayez la page suivante.
                        {% else %}
                            Aucun bon de livraison.
                        {% endif %}
                    </td>
                </tr>
            {% endfor %}
        </tbody>
    </table>

    <nav>
        {% if page > 1 %}
            <a class="btn btn-link" href="{{ path('bon_livraison_liste', { date_debut: filtreDateDebut, date_fin: filtreDateFin, page: page - 1 }) }}">&laquo; Page précédente</a>
        {% endif %}

        <span>Page {{ page }}</span>

        {% if pageSuivanteExiste %}
            <a class="btn btn-link" href="{{ path('bon_livraison_liste', { date_debut: filtreDateDebut, date_fin: filtreDateFin, page: page + 1 }) }}">Page suivante &raquo;</a>
        {% endif %}
    </nav>
{% endblock %}
```

- [ ] **Step 5: Ajouter l'entrée de navigation**

Dans `templates/_navigation.html.twig`, juste après le bloc `{% if is_granted('CONSULTER_DOCUMENTS_VENTE') %}`
qui contient le sous-menu « Bons de commande » (celui avec `has-treeview`, routes `commande_en_cours`/
`commande_partielles`/`commande_livrees`/`commande_toutes`), ajouter avant la balise `{% endif %}` de ce
bloc-là un nouvel item de menu, au MÊME niveau que le `<li class="nav-item has-treeview">` (pas dans le
sous-menu) :

```twig
        {% if is_granted('CONSULTER_DOCUMENTS_VENTE') %}
            <li class="nav-item">
                <a href="{{ path('bon_livraison_liste') }}" class="nav-link">
                    <i class="nav-icon bi bi-receipt"></i>
                    <p>Bons de livraison</p>
                </a>
            </li>
        {% endif %}
```

à insérer immédiatement après le `</li>` qui ferme le `<li class="nav-item has-treeview">` du sous-menu
« Bons de commande » (donc entre ce sous-menu et le bloc `{% if is_granted('REGULARISER_COMMANDE') %}` qui
suit).

- [ ] **Step 6: Run test to verify it passes**

Run: `php -d memory_limit=1G bin/phpunit tests/Integration/BonLivraisonListeControllerTest.php -v`
Expected: `OK (3 tests, ...)`

- [ ] **Step 7: Lint Twig**

Run: `php bin/console lint:twig templates/vente/bons-livraison/liste.html.twig templates/_navigation.html.twig`
Expected: `[OK] All 2 Twig files contain valid syntax.`

- [ ] **Step 8: Commit**

```bash
git add src/Controller/Vente/BonLivraisonController.php templates/vente/bons-livraison/liste.html.twig templates/_navigation.html.twig tests/Integration/BonLivraisonListeControllerTest.php
git commit -m "feat(vente): écran de liste des bons de livraison (3 cas), filtre date, navigation"
```

---

## Task 3: `MettreAJourFactureBonLivraisonUseCase` (nouveau, léger)

**Files:**
- Create: `src/Domain/Exception/NumeroFactureDejaRenseigneException.php`
- Create: `src/Application/Command/MettreAJourFactureBonLivraisonCommande.php`
- Create: `src/Application/UseCase/MettreAJourFactureBonLivraisonUseCase.php`
- Test: `tests/Integration/MettreAJourFactureBonLivraisonUseCaseTest.php`

**Interfaces:**
- Consumes: `App\Infrastructure\Audit\AuditTrail::construire()` (existant), `App\Infrastructure\Audit\Action::MODIFICATION`
  (existant), `Doctrine\ORM\EntityManagerInterface::wrapInTransaction()` (existant).
- Produces: `MettreAJourFactureBonLivraisonUseCase::execute(BonLivraison $bonLivraison, string $numFacture, string $utilisateur): BonLivraison`
  (lève `NumeroFactureDejaRenseigneException` si `NumFacture` déjà renseigné) — consommé par Task 4.

- [ ] **Step 1: Créer l'exception**

`src/Domain/Exception/NumeroFactureDejaRenseigneException.php` :

```php
<?php

declare(strict_types=1);

namespace App\Domain\Exception;

/**
 * Garde-fou de `MettreAJourFactureBonLivraisonUseCase` (spec
 * 2026-08-29-ecran-gestion-bons-livraison-design.md §5.3) : un `NumFacture`
 * déjà renseigné (non `null` et non chaîne vide/blanche) ne peut plus être
 * modifié par cette action volontairement étroite — même patron structurel
 * que `CommandeDejaLivreeException`.
 *
 * Message NON issu de la matrice (docs/Lot2/07_Matrice_Regles_Metier.md) —
 * cette règle n'y figure pas encore, signalé au porteur de projet dans le
 * spec plutôt que tranché unilatéralement.
 */
final class NumeroFactureDejaRenseigneException extends \DomainException
{
    public static function pourBonLivraison(string $numBonLivraison): self
    {
        return new self(sprintf('Ce bon de livraison (%s) a déjà un numéro de facture renseigné.', $numBonLivraison));
    }
}
```

- [ ] **Step 2: Créer le DTO**

`src/Application/Command/MettreAJourFactureBonLivraisonCommande.php` :

```php
<?php

declare(strict_types=1);

namespace App\Application\Command;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * DTO de saisie de l'écran dédié "Mettre à jour la facture" (spec
 * 2026-08-29-ecran-gestion-bons-livraison-design.md §5.1). `Assert\NotBlank`
 * — contrairement à `numFacture` dans `ValiderBonLivraisonCommande`/
 * `ValiderVenteDirecteCommande`/`ValiderLivraisonSansBonCommandeCommande`
 * (champ optionnel parmi d'autres à la création) : ici la saisie EST le
 * numéro de facture, un envoi vide n'a pas de sens fonctionnel sur cet
 * écran étroit.
 *
 * `Assert\Length(max: 50)` : `BonLivraison.NumFacture` est `VARCHAR(50)`
 * (Dictionnaire A.3) — même patron que les 3 DTO cités ci-dessus.
 */
final class MettreAJourFactureBonLivraisonCommande
{
    public function __construct(
        #[Assert\NotBlank(message: 'Veuillez saisir un numéro de facture.')]
        #[Assert\Length(max: 50, maxMessage: 'Le numéro de facture ne peut pas dépasser {{ limit }} caractères.')]
        public readonly ?string $numFacture,
    ) {
    }
}
```

- [ ] **Step 3: Écrire le test du use case (échec attendu, classe absente)**

`tests/Integration/MettreAJourFactureBonLivraisonUseCaseTest.php` :

```php
<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerCommandeCommande;
use App\Application\Command\CreerModifierProduitCommande;
use App\Application\Command\LigneBonLivraisonCommande;
use App\Application\Command\LigneCommandeCommande;
use App\Application\Command\ValiderBonLivraisonCommande;
use App\Application\UseCase\CreerCommandeUseCase;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Application\UseCase\MettreAJourFactureBonLivraisonUseCase;
use App\Application\UseCase\ValiderBonLivraisonUseCase;
use App\Domain\Entity\AuditLog;
use App\Domain\Entity\BonLivraison;
use App\Domain\Entity\Client;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Exception\NumeroFactureDejaRenseigneException;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class MettreAJourFactureBonLivraisonUseCaseTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private MettreAJourFactureBonLivraisonUseCase $useCase;

    private Magasin $magasin1;

    private Client $client;

    private int $compteur = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->useCase = self::getContainer()->get(MettreAJourFactureBonLivraisonUseCase::class);

        $this->connection->beginTransaction();

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        $this->magasin1 = $magasin1;

        $client = new Client();
        $client->setNom('Client test maj facture '.substr(uniqid(), -8));
        $this->entityManager->persist($client);
        $this->entityManager->flush();
        $this->client = $client;
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testMetAJourLeNumeroDeFactureEtCreeUneSeuleEntreeAuditLog(): void
    {
        $bl = $this->creerBlSansFacture();
        $idBl = $bl->getIdBonLivraison();

        $comptageAvant = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM AuditLog WHERE Entite = ? AND IDEntite = ?', ['BonLivraison', $idBl]);

        $resultat = $this->useCase->execute($bl, 'FACT-2026-001', 'testeur.maj-facture');

        self::assertSame('FACT-2026-001', $resultat->getNumFacture());

        $this->entityManager->clear();
        $blEnBase = $this->entityManager->getRepository(BonLivraison::class)->find($idBl);
        self::assertInstanceOf(BonLivraison::class, $blEnBase);
        self::assertSame('FACT-2026-001', $blEnBase->getNumFacture());

        $comptageApres = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM AuditLog WHERE Entite = ? AND IDEntite = ?', ['BonLivraison', $idBl]);
        self::assertSame($comptageAvant + 1, $comptageApres, 'Exactement une entrée AuditLog par mise à jour — pas de double audit.');

        $entreeAudit = $this->entityManager->getRepository(AuditLog::class)->findOneBy(['entite' => 'BonLivraison', 'idEntite' => $idBl]);
        self::assertInstanceOf(AuditLog::class, $entreeAudit);
        self::assertSame('MODIFICATION', $entreeAudit->getAction());
        self::assertSame('SYMFONY', $entreeAudit->getApplication());
    }

    public function testRefuseSiLeNumeroDeFactureEstDejaRenseigne(): void
    {
        $bl = $this->creerBlAvecFacture('FACT-DEJA-LA');

        $this->expectException(NumeroFactureDejaRenseigneException::class);

        $this->useCase->execute($bl, 'FACT-NOUVELLE', 'testeur.maj-facture');
    }

    private function creerBlSansFacture(): BonLivraison
    {
        return $this->creerBl(null);
    }

    private function creerBlAvecFacture(string $numFacture): BonLivraison
    {
        return $this->creerBl($numFacture);
    }

    private function creerBl(?string $numFacture): BonLivraison
    {
        $creerProduitUseCase = self::getContainer()->get(CreerModifierProduitUseCase::class);
        $creerCommandeUseCase = self::getContainer()->get(CreerCommandeUseCase::class);
        $validerBonLivraisonUseCase = self::getContainer()->get(ValiderBonLivraisonUseCase::class);

        $produitCommande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('MJF%s%02d', substr(uniqid(), -8), $this->compteur++),
            libelle: 'Produit test maj facture',
            description: null,
            idMagasin: $this->magasin1->getIdMagasin(),
        );
        $produit = $creerProduitUseCase->execute(null, $produitCommande, 'testeur.maj-facture')->produit;

        $commandeCommande = new CreerCommandeCommande(
            idClient: $this->client->getIdClient(),
            idMagasin: null,
            commun: false,
            dateCommande: new \DateTimeImmutable('2020-06-15'),
            numeroBonCommande: sprintf('BC-MJF-%s%02d', substr(uniqid(), -8), $this->compteur++),
            lignes: [new LigneCommandeCommande(idProduit: (string) $produit->getIdProduit(), quantite: '5')],
        );
        $commande = $creerCommandeUseCase->execute($commandeCommande, 'testeur.maj-facture')->commande;

        $donnees = new ValiderBonLivraisonCommande(
            numFacture: $numFacture,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2020-06-16'),
            idCommande: $commande->getIdCommande(),
            numBonLivraison: sprintf('BL-MJF-%s%02d', substr(uniqid(), -8), $this->compteur++),
            lignes: [new LigneBonLivraisonCommande(idProduit: (string) $produit->getIdProduit(), quantite: '5')],
        );

        return $validerBonLivraisonUseCase->execute($commande, $donnees, 'testeur.maj-facture')->bonLivraison;
    }
}
```

**Note pour l'implémenteur** : vérifier les noms exacts des accesseurs `AuditLog` (`getAction()`,
`getApplication()`, `getEntite()`/`getIdEntite()` ou équivalents) dans `src/Domain/Entity/AuditLog.php`
avant d'écrire ces assertions — s'ils diffèrent de ceux utilisés ci-dessus, adapter le test à la classe
réelle, pas l'inverse.

- [ ] **Step 4: Run test to verify it fails**

Run: `php -d memory_limit=1G bin/phpunit tests/Integration/MettreAJourFactureBonLivraisonUseCaseTest.php`
Expected: FAIL — `MettreAJourFactureBonLivraisonUseCase` inexistant (erreur de service non trouvé dans le
conteneur, ou classe non définie).

- [ ] **Step 5: Implémenter le use case**

`src/Application/UseCase/MettreAJourFactureBonLivraisonUseCase.php` :

```php
<?php

declare(strict_types=1);

namespace App\Application\UseCase;

use App\Domain\Entity\BonLivraison;
use App\Domain\Exception\NumeroFactureDejaRenseigneException;
use App\Infrastructure\Audit\Action;
use App\Infrastructure\Audit\AuditTrail;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Mise à jour du numéro de facture d'un bon de livraison déjà validé (spec
 * 2026-08-29-ecran-gestion-bons-livraison-design.md §5.2) — EXCEPTION
 * CIBLÉE ET DOCUMENTÉE au mécanisme CLAUDE.md « Modification d'un BL validé »
 * (snapshot/restockage/suppression/recréation), du même type que les
 * exceptions déjà actées pour `user.IDMagasin`/`BonLivraison.NumProforma` :
 * `NumFacture` est un champ purement administratif, sans lien avec le stock
 * ni les quantités livrées — contrairement aux champs déjà couverts par le
 * mécanisme lourd. `UPDATE` direct, transaction unique (CLAUDE.md règle 5).
 *
 * `BonLivraison` N'IMPLÉMENTE PAS `Audited` : l'entité a déjà des écritures
 * étage-1 explicites ailleurs (`ModifierAnnulerBonLivraisonUseCase::supprimerAvecAudit()`,
 * `Action::SUPPRESSION`). L'implémenter en plus doublerait l'audit sur CE
 * mécanisme existant à chaque suppression/recréation — précédent inverse
 * documenté dans `ModifierMagasinierUseCase` (`Magasinier implements Audited`,
 * donc PAS d'appel manuel à `AuditTrail` — même règle appliquée dans l'autre
 * sens ici : `BonLivraison` n'implémente pas `Audited`, donc appel manuel
 * obligatoire).
 *
 * Garde métier (refus si `NumFacture` déjà renseigné) : vit ICI, jamais dans
 * le contrôleur (CLAUDE.md règle 3). `null` ET chaîne vide/blanche traités
 * identiquement comme « absent » (spec §6).
 *
 * Aucun verrou pessimiste : TOCTOU accepté, conséquence limitée à un
 * écrasement d'un numéro de facture par un autre acteur, pas un problème de
 * stock/cohérence (spec §6).
 */
final class MettreAJourFactureBonLivraisonUseCase
{
    /** CLAUDE.md règle 7 : toute écriture Symfony est signée SYMFONY. */
    private const APPLICATION = 'SYMFONY';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly AuditTrail $auditTrail,
    ) {
    }

    public function execute(BonLivraison $bonLivraison, string $numFacture, string $utilisateur): BonLivraison
    {
        return $this->entityManager->wrapInTransaction(function () use ($bonLivraison, $numFacture, $utilisateur): BonLivraison {
            $numFactureActuel = $bonLivraison->getNumFacture();

            if (null !== $numFactureActuel && '' !== trim($numFactureActuel)) {
                throw NumeroFactureDejaRenseigneException::pourBonLivraison((string) $bonLivraison->getNumBonLivraison());
            }

            $bonLivraison->setNumFacture($numFacture);

            $entree = $this->auditTrail->construire(
                action: Action::MODIFICATION,
                utilisateur: $utilisateur,
                application: self::APPLICATION,
                entite: 'BonLivraison',
                idEntite: $bonLivraison->getIdBonLivraison(),
                numDocument: $bonLivraison->getNumBonLivraison(),
                idMagasin: $bonLivraison->getIdMagasin(),
                motif: 'Mise à jour du numéro de facture',
                anciennesValeurs: ['numFacture' => $numFactureActuel],
                nouvellesValeurs: ['numFacture' => $numFacture],
            );

            $this->entityManager->persist($bonLivraison);
            $this->entityManager->persist($entree);
            $this->entityManager->flush();

            return $bonLivraison;
        });
    }
}
```

**Note pour l'implémenteur** : vérifier la signature exacte de `AuditTrail::construire()` dans
`src/Infrastructure/Audit/AuditTrail.php` avant d'écrire cet appel (ordre/nom des paramètres nommés) — le
fichier existe déjà dans le projet, ne pas deviner sa signature.

- [ ] **Step 6: Run test to verify it passes**

Run: `php -d memory_limit=1G bin/phpunit tests/Integration/MettreAJourFactureBonLivraisonUseCaseTest.php -v`
Expected: `OK (2 tests, ...)`

- [ ] **Step 7: Commit**

```bash
git add src/Domain/Exception/NumeroFactureDejaRenseigneException.php src/Application/Command/MettreAJourFactureBonLivraisonCommande.php src/Application/UseCase/MettreAJourFactureBonLivraisonUseCase.php tests/Integration/MettreAJourFactureBonLivraisonUseCaseTest.php
git commit -m "feat(vente): MettreAJourFactureBonLivraisonUseCase — update léger, hors mécanisme lourd de modification BL"
```

---

## Task 4: Écran de mise à jour de la facture — `BonLivraisonController::majFacture()` + template

**Files:**
- Modify: `src/Controller/Vente/BonLivraisonController.php`
- Create: `templates/vente/bons-livraison/maj-facture.html.twig`
- Test: `tests/Integration/BonLivraisonMajFactureControllerTest.php`

**Interfaces:**
- Consumes: `MettreAJourFactureBonLivraisonUseCase::execute()` (Task 3), route `bon_livraison_liste` (Task 2).
- Produces: route `bon_livraison_maj_facture` (`GET/POST /bons-livraison/{id}/facture`) — déjà référencée
  par le template de Task 2.

- [ ] **Step 1: Écrire le test HTTP (échec attendu, route absente)**

`tests/Integration/BonLivraisonMajFactureControllerTest.php` :

```php
<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerCommandeCommande;
use App\Application\Command\CreerModifierProduitCommande;
use App\Application\Command\LigneBonLivraisonCommande;
use App\Application\Command\LigneCommandeCommande;
use App\Application\Command\ValiderBonLivraisonCommande;
use App\Application\UseCase\CreerCommandeUseCase;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Application\UseCase\ValiderBonLivraisonUseCase;
use App\Domain\Entity\BonLivraison;
use App\Domain\Entity\Client;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class BonLivraisonMajFactureControllerTest extends WebTestCase
{
    private const MOT_DE_PASSE = 'Provisoire-2026-Xk!';

    private KernelBrowser $client;

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private UserPasswordHasherInterface $passwordHasher;

    private Magasin $magasin1;

    private int $compteur = 0;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $this->entityManager = static::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->passwordHasher = static::getContainer()->get(UserPasswordHasherInterface::class);

        $this->connection->beginTransaction();

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        $this->magasin1 = $magasin1;

        $admin = $this->creerUtilisateurJetable('admin-maj-facture', ['ROLE_ADMIN']);
        $this->client->loginUser($admin);
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testSoumettreUnNumeroDeFactureValideMetAJourEtRedirigeVersLaListe(): void
    {
        $client_ = $this->creerClientJetable();
        $produit = $this->creerProduitJetable();
        $bl = $this->creerBlSansFacture($client_, $produit);

        $crawler = $this->client->request('GET', sprintf('/bons-livraison/%s/facture', $bl->getIdBonLivraison()));
        self::assertResponseIsSuccessful();

        $token = $crawler->filter('input[name="_csrf_token"]')->attr('value');
        self::assertNotNull($token);

        $this->client->request('POST', sprintf('/bons-livraison/%s/facture', $bl->getIdBonLivraison()), [
            'num_facture' => 'FACT-HTTP-001',
            '_csrf_token' => $token,
        ]);

        self::assertResponseRedirects('/bons-livraison');

        $this->entityManager->clear();
        $blEnBase = $this->entityManager->getRepository(BonLivraison::class)->find($bl->getIdBonLivraison());
        self::assertInstanceOf(BonLivraison::class, $blEnBase);
        self::assertSame('FACT-HTTP-001', $blEnBase->getNumFacture());
    }

    public function testSoumettreUneValeurVideEstRefusee(): void
    {
        $client_ = $this->creerClientJetable();
        $produit = $this->creerProduitJetable();
        $bl = $this->creerBlSansFacture($client_, $produit);

        $crawler = $this->client->request('GET', sprintf('/bons-livraison/%s/facture', $bl->getIdBonLivraison()));
        $token = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', sprintf('/bons-livraison/%s/facture', $bl->getIdBonLivraison()), [
            'num_facture' => '',
            '_csrf_token' => $token,
        ]);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Veuillez saisir un numéro de facture.', (string) $this->client->getResponse()->getContent());
    }

    public function testUnBlAvecFactureDejaRenseigneeRedirigeAvecUnMessageDerreur(): void
    {
        $client_ = $this->creerClientJetable();
        $produit = $this->creerProduitJetable();
        $bl = $this->creerBlAvecFacture($client_, $produit, 'FACT-DEJA-PRESENTE');

        $this->client->request('GET', sprintf('/bons-livraison/%s/facture', $bl->getIdBonLivraison()));

        self::assertResponseRedirects('/bons-livraison');
    }

    private function creerClientJetable(): Client
    {
        $client = new Client();
        $client->setNom('Client test maj facture HTTP '.substr(uniqid(), -8));
        $this->entityManager->persist($client);
        $this->entityManager->flush();

        return $client;
    }

    private function creerProduitJetable(): Produit
    {
        $creerProduitUseCase = static::getContainer()->get(CreerModifierProduitUseCase::class);

        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('MFH%s%02d', substr(uniqid(), -8), $this->compteur++),
            libelle: 'Produit test maj facture HTTP',
            description: null,
            idMagasin: $this->magasin1->getIdMagasin(),
        );

        return $creerProduitUseCase->execute(null, $commande, 'testeur.maj-facture-http')->produit;
    }

    private function creerBlSansFacture(Client $client, Produit $produit): BonLivraison
    {
        return $this->creerBl($client, $produit, null);
    }

    private function creerBlAvecFacture(Client $client, Produit $produit, string $numFacture): BonLivraison
    {
        return $this->creerBl($client, $produit, $numFacture);
    }

    private function creerBl(Client $client, Produit $produit, ?string $numFacture): BonLivraison
    {
        $creerCommandeUseCase = static::getContainer()->get(CreerCommandeUseCase::class);
        $validerBonLivraisonUseCase = static::getContainer()->get(ValiderBonLivraisonUseCase::class);

        $commandeCommande = new CreerCommandeCommande(
            idClient: $client->getIdClient(),
            idMagasin: null,
            commun: false,
            dateCommande: new \DateTimeImmutable('2020-06-15'),
            numeroBonCommande: sprintf('BC-MFH-%s%02d', substr(uniqid(), -8), $this->compteur++),
            lignes: [new LigneCommandeCommande(idProduit: (string) $produit->getIdProduit(), quantite: '5')],
        );
        $commande = $creerCommandeUseCase->execute($commandeCommande, 'testeur.maj-facture-http')->commande;

        $donnees = new ValiderBonLivraisonCommande(
            numFacture: $numFacture,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2020-06-16'),
            idCommande: $commande->getIdCommande(),
            numBonLivraison: sprintf('BL-MFH-%s%02d', substr(uniqid(), -8), $this->compteur++),
            lignes: [new LigneBonLivraisonCommande(idProduit: (string) $produit->getIdProduit(), quantite: '5')],
        );

        return $validerBonLivraisonUseCase->execute($commande, $donnees, 'testeur.maj-facture-http')->bonLivraison;
    }

    private function creerUtilisateurJetable(string $prefixe, array $roles): User
    {
        $utilisateur = new User();
        $utilisateur->setEmail(sprintf('t.%s.%s@t.test', $prefixe, substr(uniqid(), -8)));
        $utilisateur->setRoles($roles);
        $utilisateur->setPassword($this->passwordHasher->hashPassword($utilisateur, self::MOT_DE_PASSE));
        $utilisateur->setFirstConnexion(false);

        $this->entityManager->persist($utilisateur);
        $this->entityManager->flush();

        self::assertNotNull($utilisateur->getId(), 'Précondition : l\'utilisateur jetable doit avoir été réellement persisté.');

        return $utilisateur;
    }
}
```

Même patron d'authentification que Task 2 (`creerUtilisateurJetable()`), copié depuis
`tests/Integration/CommandeControllerTest.php` — ne pas réinventer un autre mécanisme de connexion.

- [ ] **Step 2: Run test to verify it fails**

Run: `php -d memory_limit=1G bin/phpunit tests/Integration/BonLivraisonMajFactureControllerTest.php`
Expected: FAIL — 404 (route `bon_livraison_maj_facture` inexistante).

- [ ] **Step 3: Implémenter `BonLivraisonController::majFacture()`**

Ajouter à `src/Controller/Vente/BonLivraisonController.php` :

```php
    /**
     * Mise à jour du numéro de facture (spec
     * 2026-08-29-ecran-gestion-bons-livraison-design.md §5.4) — écran
     * dédié, un seul champ, AUCUNE autre information modifiable. Même ordre
     * résolution/cloisonnement/permission que `modifier()`/`annuler()`.
     *
     * La garde métier (refus si `NumFacture` déjà renseigné) N'EST PAS
     * dupliquée ici (CLAUDE.md règle 3) : ce contrôleur se contente de
     * catcher `NumeroFactureDejaRenseigneException` levée par le use case et
     * de la transformer en flash + redirection.
     */
    #[Route('/bons-livraison/{id}/facture', name: 'bon_livraison_maj_facture', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function majFacture(
        string $id,
        Request $request,
        BonLivraisonRepository $bonLivraisonRepository,
        CommandeRepository $commandeRepository,
        MettreAJourFactureBonLivraisonUseCase $useCase,
        ValidatorInterface $validator,
        PerimetreMagasinResolver $perimetreMagasinResolver,
    ): Response {
        $bonLivraison = $bonLivraisonRepository->find($id);

        if (!$bonLivraison instanceof BonLivraison) {
            throw $this->createNotFoundException('Bon de livraison introuvable.');
        }

        $commande = $bonLivraison->getCommande();

        if (!$commande instanceof Commande) {
            throw $this->createNotFoundException('Bon de livraison introuvable.');
        }

        /** @var User $utilisateur */
        $utilisateur = $this->getUser();
        $perimetre = $perimetreMagasinResolver->pour($utilisateur);

        if (!$commandeRepository->estVisiblePar($commande, $perimetre)) {
            throw $this->createNotFoundException('Bon de livraison introuvable.');
        }

        $this->denyAccessUnlessGranted(Permission::MODIFIER_BL, $bonLivraison);

        $erreurs = [];

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('bon-livraison-maj-facture-'.$id, (string) $request->request->get('_csrf_token'))) {
                throw $this->createAccessDeniedException('Jeton CSRF invalide.');
            }

            $donnees = new MettreAJourFactureBonLivraisonCommande(
                numFacture: $this->valeurOuNull($request, 'num_facture'),
            );

            $erreurs = $this->extraireMessages($validator->validate($donnees));

            if ([] === $erreurs) {
                try {
                    $useCase->execute($bonLivraison, (string) $donnees->numFacture, $utilisateur->getUserIdentifier());

                    $this->addFlash('success', 'Numéro de facture mis à jour.');

                    return $this->redirectToRoute('bon_livraison_liste');
                } catch (NumeroFactureDejaRenseigneException $exception) {
                    $this->addFlash('warning', $exception->getMessage());

                    return $this->redirectToRoute('bon_livraison_liste');
                }
            }
        }

        // Refus GET direct si la facture est déjà renseignée (le bouton est
        // déjà désactivé côté liste, mais un accès direct par URL doit être
        // refusé tout pareil — même garde que le use case, appliquée ici
        // uniquement pour éviter d'afficher un formulaire inutile ; la
        // garde AUTORITATIVE reste dans le use case, jamais dupliquée en
        // logique de refus ici).
        $numFactureActuel = $bonLivraison->getNumFacture();
        if ($request->isMethod('GET') && null !== $numFactureActuel && '' !== trim($numFactureActuel)) {
            $this->addFlash('warning', sprintf('Ce bon de livraison (%s) a déjà un numéro de facture renseigné.', $bonLivraison->getNumBonLivraison()));

            return $this->redirectToRoute('bon_livraison_liste');
        }

        return $this->render('vente/bons-livraison/maj-facture.html.twig', [
            'bonLivraison' => $bonLivraison,
            'erreurs' => $erreurs,
        ]);
    }
```

**Note pour l'implémenteur, à lire avant d'écrire ce Step** : le paragraphe GET ci-dessus VÉRIFIE l'état du
BL pour éviter d'afficher un formulaire inutile — ce n'est PAS une duplication de la garde métier (celle-ci
reste dans le use case, seule source de vérité pour le REFUS effectif d'une soumission). C'est un simple
confort d'affichage, à documenter comme tel dans le commentaire déjà écrit ci-dessus. Ne pas retirer l'appel
`$useCase->execute()`/le `catch` dans la branche POST au prétexte que ce contrôle GET existe déjà — la
requête POST peut arriver après que quelqu'un d'autre a renseigné la facture entre-temps (TOCTOU documenté
au spec §6).

Ajouter en haut du fichier, dans le bloc `use` :
```php
use App\Application\Command\MettreAJourFactureBonLivraisonCommande;
use App\Application\UseCase\MettreAJourFactureBonLivraisonUseCase;
use App\Domain\Exception\NumeroFactureDejaRenseigneException;
```

- [ ] **Step 4: Créer le template `templates/vente/bons-livraison/maj-facture.html.twig`**

```twig
{% extends 'base.html.twig' %}

{% block title %}Mettre à jour la facture — {{ bonLivraison.numBonLivraison }}{% endblock %}

{#
    Écran dédié, UN SEUL champ (spec 2026-08-29-ecran-gestion-bons-livraison-design.md §5.5) — aucune autre
    information du bon de livraison n'est modifiable depuis cet écran (demande explicite du porteur de
    projet).
#}

{% block body %}
    <h1>Mettre à jour la facture</h1>

    {% for type, messages in app.flashes %}
        {% for message in messages %}
            <div class="alert alert-{{ type == 'success' ? 'success' : (type == 'warning' ? 'warning' : 'info') }}">{{ message }}</div>
        {% endfor %}
    {% endfor %}

    {% if erreurs is not empty %}
        <div class="alert alert-danger">
            <ul>
                {% for erreur in erreurs %}
                    <li>{{ erreur }}</li>
                {% endfor %}
            </ul>
        </div>
    {% endif %}

    <p>
        N° de bon de livraison : <strong>{{ bonLivraison.numBonLivraison }}</strong><br>
        Commande n° {{ bonLivraison.commande.numeroBonCommande ?? '—' }}
        {% if bonLivraison.commande.client %} — Client : {{ bonLivraison.commande.client.nom }}{% endif %}
    </p>

    <form method="post">
        <input type="hidden" name="_csrf_token" value="{{ csrf_token('bon-livraison-maj-facture-' ~ bonLivraison.idBonLivraison) }}">

        <div class="mb-3">
            <label class="form-label" for="numFacture">Numéro de facture</label>
            <input type="text" name="num_facture" id="numFacture" class="form-control" maxlength="50" required>
        </div>

        <button class="btn btn-primary" type="submit">Enregistrer</button>
        <a href="{{ path('bon_livraison_liste') }}" class="btn btn-outline-secondary">Annuler</a>
    </form>
{% endblock %}
```

- [ ] **Step 5: Run test to verify it passes**

Run: `php -d memory_limit=1G bin/phpunit tests/Integration/BonLivraisonMajFactureControllerTest.php -v`
Expected: `OK (3 tests, ...)`

- [ ] **Step 6: Lint Twig**

Run: `php bin/console lint:twig templates/vente/bons-livraison/maj-facture.html.twig`
Expected: `[OK] All 1 Twig files contain valid syntax.`

- [ ] **Step 7: Commit**

```bash
git add src/Controller/Vente/BonLivraisonController.php templates/vente/bons-livraison/maj-facture.html.twig tests/Integration/BonLivraisonMajFactureControllerTest.php
git commit -m "feat(vente): écran de mise à jour du numéro de facture (bon_livraison_maj_facture)"
```

---

## Task 5: Vérification finale — suite complète + lints

**Files:** aucune modification, vérification uniquement.

- [ ] **Step 1: Lint container**

Run: `php bin/console lint:container`
Expected: `[OK] The container was linted successfully: all services are injected with values that are compatible with their type declarations.`

- [ ] **Step 2: Lint Twig complet**

Run: `php bin/console lint:twig templates`
Expected: `[OK] All X Twig files contain valid syntax.`

- [ ] **Step 3: Suite complète**

Run: `php -d memory_limit=1G bin/phpunit`
Expected: `OK (...)` — pas de régression sur les tests existants (`BonLivraisonControllerTest`,
`BonLivraisonResumeControllerTest`, `BonLivraisonModificationControllerTest`,
`ModifierAnnulerBonLivraisonUseCaseTest`, `CommandeControllerTest`, etc.). Si des erreurs
`SAVEPOINT ... does not exist` apparaissent en cascade, relancer les fichiers un par un (flakiness
préexistante et documentée, liée à une éventuelle session concurrente sur la même base — voir
`docs/superpowers/dette-tests-formulaire-vente-dynamique.md` et l'historique de session).

- [ ] **Step 4: Vérification manuelle rapide (facultative mais recommandée)**

Si un environnement de dev est disponible : se connecter avec un compte de chaque rôle
(magasinier/secrétaire/admin), visiter `/bons-livraison`, vérifier visuellement le filtre date, l'état du
bouton facture sur un BL avec et sans facture, et le lien de navigation.

- [ ] **Step 5: Passer à `superpowers:finishing-a-development-branch`**

Une fois la suite verte, utiliser ce skill pour décider de la suite (merge local / PR / garder en l'état) —
pas de commit supplémentaire à faire manuellement ici.
