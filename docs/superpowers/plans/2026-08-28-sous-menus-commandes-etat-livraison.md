# Sous-menus Commandes par état de livraison — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Réorganiser le menu "Bons de commande" (Cas 1 `ALC` uniquement) en 4 sous-menus filtrés par état de livraison (en cours / partiellement livrées / entièrement livrées / toutes), chacun avec un filtre de période sur la date de commande et les actions pertinentes à son état.

**Architecture:** Une nouvelle méthode de repository filtre par état de livraison + période + pagine en SQL ; un seul contrôleur paramétré dessert les 4 routes ; un seul template affiche les actions conditionnellement selon l'état de chaque ligne. Aucune nouvelle règle métier — réutilise `EtatCommandeCalculateur::etatLivraison()`, `ModifierCommandeUseCase`, `PreparerBonLivraisonUseCase`, `vente_recherche_detail` déjà existants.

**Tech Stack:** Symfony 8, Doctrine ORM, Twig, PHPUnit.

**Spec:** `docs/superpowers/specs/2026-08-28-sous-menus-commandes-par-etat-livraison-design.md`

## Global Constraints

- CLAUDE.md règle 1 : aucune colonne ajoutée, aucun changement de structure des tables legacy.
- CLAUDE.md règle 3 : aucune logique métier dans les contrôleurs — le filtre par état/date/pagination reste une lecture pure, déléguée au repository ; `etatLivraison()` reste dans `EtatCommandeCalculateur` (Domain\Service).
- Périmètre : Cas 1 (`ALC`) uniquement. Un SBC/VD ne doit jamais apparaître dans aucun des 4 écrans.
- Filtre date sur `dateCommande`, bornes incluses, mêmes règles que `RechercheVenteController::parseDateDebutDeJournee()`/`parseFinDeJournee()` (début de journée / fin de journée 23:59:59), tous les cas de dates optionnelles couverts (aucune, une seule, les deux).
- Pagination : même patron `?page=`/`TAILLE_PAGE`/`limite+1` que `CommandeController::liste()` (actuel, sera remplacé) et `RechercheVenteController::liste()`.
- Un seul bouton "Détails" par ligne (jamais deux boutons vers la même destination) — pointe vers `vente_recherche_detail`.
- L'ancien écran `commande_liste`/`liste-gestion.html.twig` reste fonctionnel (route intacte) mais disparaît du menu.
- Après CHAQUE tâche : `export PATH="/Applications/MAMP/bin/php/php8.4.17/bin:$PATH"` puis lancer les tests indiqués avant de commiter.

---

### Task 1 : `CommandeRepository::listerCandidatesEtatLivraisonVisiblesPar()`

**Files:**
- Modify: `src/Infrastructure/Repository/CommandeRepository.php`
- Test: `tests/Integration/CommandeRepositoryEtatLivraisonTest.php` (créer)

**Interfaces:**
- Produces: `CommandeRepository::listerCandidatesEtatLivraisonVisiblesPar(PerimetreMagasin $perimetre, ?\DateTimeImmutable $dateDebut, ?\DateTimeImmutable $dateFin, ?int $limite = null, ?int $offset = null): array` — retourne `list<Commande>`, type `ALC` uniquement, triées `dateCommande DESC, idCommande DESC`, filtrées par période si fournie. **Ne filtre PAS par état de livraison** — CLAUDE.md règle 3 (aucune logique métier dans les couches Infrastructure) : l'état est un CALCUL de `EtatCommandeCalculateur` (Domain\Service), le repository livre les candidates, l'appelant (Task 2) calcule l'état de chacune et filtre.

- [ ] **Step 1: Écrire le test qui échoue — filtre par état et par type**

Créer `tests/Integration/CommandeRepositoryEtatLivraisonTest.php` :

```php
<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerCommandeCommande;
use App\Application\Command\CreerModifierProduitCommande;
use App\Application\Command\LigneBonLivraisonCommande;
use App\Application\Command\LigneCommandeCommande;
use App\Application\Command\LigneEntreeStockCommande;
use App\Application\Command\LigneLivraisonSansBonCommandeCommande;
use App\Application\Command\SaisirEntreeStockCommande;
use App\Application\Command\ValiderBonLivraisonCommande;
use App\Application\Command\ValiderLivraisonSansBonCommandeCommande;
use App\Application\UseCase\CreerCommandeUseCase;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Application\UseCase\SaisirEntreeStockUseCase;
use App\Application\UseCase\ValiderBonLivraisonUseCase;
use App\Application\UseCase\ValiderLivraisonSansBonCommandeUseCase;
use App\Domain\Entity\Client;
use App\Domain\Entity\Commande;
use App\Domain\Entity\Fournisseur;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Service\EtatCommandeCalculateur;
use App\Domain\Service\PerimetreMagasin;
use App\Infrastructure\Repository\CommandeRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class CommandeRepositoryEtatLivraisonTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private CommandeRepository $commandeRepository;

    private EtatCommandeCalculateur $etatCommandeCalculateur;

    private CreerCommandeUseCase $creerCommandeUseCase;

    private CreerModifierProduitUseCase $creerProduitUseCase;

    private SaisirEntreeStockUseCase $saisirEntreeStockUseCase;

    private ValiderBonLivraisonUseCase $validerBonLivraisonUseCase;

    private ValiderLivraisonSansBonCommandeUseCase $validerLivraisonSansBonCommandeUseCase;

    private Magasin $magasin1;

    private Client $client;

    private Fournisseur $fournisseur;

    private int $compteur = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->commandeRepository = self::getContainer()->get(CommandeRepository::class);
        $this->etatCommandeCalculateur = self::getContainer()->get(EtatCommandeCalculateur::class);
        $this->creerCommandeUseCase = self::getContainer()->get(CreerCommandeUseCase::class);
        $this->creerProduitUseCase = self::getContainer()->get(CreerModifierProduitUseCase::class);
        $this->saisirEntreeStockUseCase = self::getContainer()->get(SaisirEntreeStockUseCase::class);
        $this->validerBonLivraisonUseCase = self::getContainer()->get(ValiderBonLivraisonUseCase::class);
        $this->validerLivraisonSansBonCommandeUseCase = self::getContainer()->get(ValiderLivraisonSansBonCommandeUseCase::class);

        $this->connection->beginTransaction();

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        $this->magasin1 = $magasin1;

        $client = new Client();
        $client->setNom('Client test état livraison '.substr(uniqid(), -8));
        $this->entityManager->persist($client);
        $this->entityManager->flush();
        $this->client = $client;

        $fournisseur = new Fournisseur();
        $fournisseur->setNomFournisseur('Fournisseur test état livraison '.substr(uniqid(), -8));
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

    public function testEtatNullRetourneLesTroisEtatsUniquementDesAlc(): void
    {
        $produit = $this->creerProduitJetable();
        $this->approvisionnerJetable($produit, 30);

        $commandeEnCours = $this->creerCommandeAlcJetable($produit, 10);
        $commandePartielle = $this->creerCommandeAlcJetable($produit, 10);
        $this->validerBLJetable($commandePartielle, $produit, 4);
        $commandeLivree = $this->creerCommandeAlcJetable($produit, 5);
        $this->validerBLJetable($commandeLivree, $produit, 5);

        // Une commande SBC (Cas 2) : ne doit JAMAIS apparaître, même avec état null.
        $this->creerLivraisonSansBcJetable($produit, 3);

        $perimetre = new PerimetreMagasin(estAdministrateur: true, idsMagasinsVisibles: []);
        $resultat = $this->commandeRepository->listerCandidatesEtatLivraisonVisiblesPar($perimetre, null, null);

        $idsAttendus = [
            $commandeEnCours->getIdCommande(),
            $commandePartielle->getIdCommande(),
            $commandeLivree->getIdCommande(),
        ];
        $idsObtenus = array_map(static fn (Commande $c): ?string => $c->getIdCommande(), $resultat);

        foreach ($idsAttendus as $idAttendu) {
            self::assertContains($idAttendu, $idsObtenus, 'Chaque commande ALC créée par ce test doit apparaître.');
        }

        $commandesSql = $this->connection->fetchAllAssociative(
            'SELECT type FROM Commande WHERE IDCommande IN (?)',
            [$idsObtenus],
            [\Doctrine\DBAL\ArrayParameterType::STRING],
        );
        foreach ($commandesSql as $ligne) {
            self::assertSame('ALC', $ligne['type'], 'Aucune commande non-ALC ne doit être retournée, quel que soit $etat.');
        }
    }

    public function testLetatDeChaqueCommandeCandidateEstCalculableParEtatCommandeCalculateur(): void
    {
        $produit = $this->creerProduitJetable();
        $this->approvisionnerJetable($produit, 30);

        $commandeEnCours = $this->creerCommandeAlcJetable($produit, 10);
        $commandePartielle = $this->creerCommandeAlcJetable($produit, 10);
        $this->validerBLJetable($commandePartielle, $produit, 4);

        $perimetre = new PerimetreMagasin(estAdministrateur: true, idsMagasinsVisibles: []);
        $resultat = $this->commandeRepository->listerCandidatesEtatLivraisonVisiblesPar($perimetre, null, null);

        $etatsParId = [];
        foreach ($resultat as $commande) {
            $etatsParId[(string) $commande->getIdCommande()] = $this->etatCommandeCalculateur->etatLivraison($commande);
        }

        self::assertSame('ENREGISTREE', $etatsParId[(string) $commandeEnCours->getIdCommande()] ?? null);
        self::assertSame('PARTIELLEMENT_LIVREE', $etatsParId[(string) $commandePartielle->getIdCommande()] ?? null);
    }

    public function testFiltreDateBornesIncluses(): void
    {
        $produit = $this->creerProduitJetable();

        $commandeAvant = $this->creerCommandeAlcJetableADate($produit, new \DateTimeImmutable('2020-01-01'));
        $commandeDansLaPeriode = $this->creerCommandeAlcJetableADate($produit, new \DateTimeImmutable('2020-06-15'));
        $commandeApres = $this->creerCommandeAlcJetableADate($produit, new \DateTimeImmutable('2020-12-31'));

        $perimetre = new PerimetreMagasin(estAdministrateur: true, idsMagasinsVisibles: []);
        $resultat = $this->commandeRepository->listerCandidatesEtatLivraisonVisiblesPar(
            $perimetre,
            new \DateTimeImmutable('2020-06-01 00:00:00'),
            new \DateTimeImmutable('2020-06-30 23:59:59'),
        );

        $idsObtenus = array_map(static fn (Commande $c): ?string => $c->getIdCommande(), $resultat);
        self::assertContains($commandeDansLaPeriode->getIdCommande(), $idsObtenus);
        self::assertNotContains($commandeAvant->getIdCommande(), $idsObtenus);
        self::assertNotContains($commandeApres->getIdCommande(), $idsObtenus);
    }

    public function testLimiteEtOffsetPaginentEtLeClientEstChargeEnEager(): void
    {
        $produit = $this->creerProduitJetable();
        $c1 = $this->creerCommandeAlcJetableADate($produit, new \DateTimeImmutable('2099-03-01'));
        $c2 = $this->creerCommandeAlcJetableADate($produit, new \DateTimeImmutable('2099-03-02'));

        $this->entityManager->clear();

        $perimetre = new PerimetreMagasin(estAdministrateur: true, idsMagasinsVisibles: []);
        $page1 = $this->commandeRepository->listerCandidatesEtatLivraisonVisiblesPar($perimetre, null, null, limite: 1, offset: 0);

        self::assertCount(1, $page1);
        self::assertSame($c2->getIdCommande(), $page1[0]->getIdCommande(), 'DESC : la plus récente (2099-03-02) en premier.');
        self::assertNotNull($page1[0]->getClient());
        self::assertSame($this->client->getNom(), $page1[0]->getClient()->getNom());
    }

    private function creerProduitJetable(): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('ETL%s%02d', substr(uniqid(), -8), $this->compteur++),
            libelle: 'Produit test état livraison',
            description: null,
            idMagasin: $this->magasin1->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.etat-livraison')->produit;
    }

    private function approvisionnerJetable(Produit $produit, int $quantite): void
    {
        $commande = new SaisirEntreeStockCommande(
            idMagasin: (string) $produit->getMagasin()?->getIdMagasin(),
            idFournisseur: $this->fournisseur->getIdFournisseur(),
            refLivraison: sprintf('APP%s%02d', substr(uniqid(), -8), $this->compteur++),
            dateAppro: new \DateTimeImmutable('2020-01-01'),
            lignes: [new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        $this->saisirEntreeStockUseCase->execute($commande, 'testeur.etat-livraison');
    }

    private function creerCommandeAlcJetable(Produit $produit, int $quantite): Commande
    {
        return $this->creerCommandeAlcJetableADate($produit, new \DateTimeImmutable('2020-06-15'), $quantite);
    }

    private function creerCommandeAlcJetableADate(Produit $produit, \DateTimeImmutable $date, int $quantite = 10): Commande
    {
        $commande = new CreerCommandeCommande(
            idClient: $this->client->getIdClient(),
            idMagasin: null,
            commun: false,
            dateCommande: $date,
            numeroBonCommande: sprintf('BC-ETL-%s%02d', substr(uniqid(), -8), $this->compteur++),
            lignes: [new LigneCommandeCommande(idProduit: (string) $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        return $this->creerCommandeUseCase->execute($commande, 'testeur.etat-livraison')->commande;
    }

    private function validerBLJetable(Commande $commande, Produit $produit, int $quantite): void
    {
        $donnees = new ValiderBonLivraisonCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2020-06-16'),
            idCommande: $commande->getIdCommande(),
            numBonLivraison: sprintf('BL-ETL-%s%02d', substr(uniqid(), -8), $this->compteur++),
            lignes: [new LigneBonLivraisonCommande(idProduit: (string) $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        $this->validerBonLivraisonUseCase->execute($commande, $donnees, 'testeur.etat-livraison');
    }

    private function creerLivraisonSansBcJetable(Produit $produit, int $quantite): void
    {
        $donnees = new ValiderLivraisonSansBonCommandeCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2020-06-15'),
            idClient: $this->client->getIdClient(),
            commun: false,
            numBonLivraison: sprintf('BL-SBC-ETL-%s%02d', substr(uniqid(), -8), $this->compteur++),
            lignes: [new LigneLivraisonSansBonCommandeCommande(idProduit: (string) $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        $this->validerLivraisonSansBonCommandeUseCase->execute($donnees, 'testeur.etat-livraison');
    }
}
```

- [ ] **Step 2: Vérifier l'échec**

Run:
```
export PATH="/Applications/MAMP/bin/php/php8.4.17/bin:$PATH"
bash /Applications/MAMP/bin/startMysql.sh
php -d memory_limit=1G bin/phpunit tests/Integration/CommandeRepositoryEtatLivraisonTest.php
```
Expected: FAIL — `Call to undefined method App\Infrastructure\Repository\CommandeRepository::listerCandidatesEtatLivraisonVisiblesPar()`

- [ ] **Step 3: Ajouter la méthode au repository**

Dans `src/Infrastructure/Repository/CommandeRepository.php`, après `listerToutesVisiblesPar()` (avant `estVisiblePar()`), ajouter :

```php

    /**
     * Sous-menus "Bons de commande" par état de livraison (Cas 1 `ALC`
     * uniquement — spec 2026-08-28-sous-menus-commandes-par-etat-livraison-design.md
     * §1). `$etat` : `null` = tous (« Toutes les commandes »),
     * `'ENREGISTREE'`/`'PARTIELLEMENT_LIVREE'`/`'TOTALEMENT_LIVREE'` sinon —
     * ce filtre est appliqué APRÈS le chargement de la page : l'état est un
     * CALCUL (`EtatCommandeCalculateur::etatLivraison()`), pas une colonne
     * filtrable en SQL. `$limite`/`$offset` bornent donc le nombre de
     * commandes ALC candidates chargées AVANT ce filtre — même limite connue
     * que `listerToutesVisiblesPar()`/`rechercherDocumentsVente()` pour un
     * non-administrateur sur un document `commun`.
     *
     * `EtatCommandeCalculateur` n'est PAS injecté ici (CLAUDE.md règle 3,
     * Domain\Service, pas Infrastructure\Repository) — c'est l'APPELANT
     * (`CommandeController`) qui calcule l'état de chaque commande retournée
     * et applique le filtre `$etat` s'il est fourni. Cette méthode ne fait
     * QUE charger/paginer/trier les commandes ALC candidates.
     *
     * @return list<Commande>
     */
    public function listerCandidatesEtatLivraisonVisiblesPar(
        PerimetreMagasin $perimetre,
        ?\DateTimeImmutable $dateDebut,
        ?\DateTimeImmutable $dateFin,
        ?int $limite = null,
        ?int $offset = null,
    ): array {
        if (!$perimetre->estAdministrateur && [] === $perimetre->idsMagasinsVisibles) {
            return [];
        }

        $qb = $this->createQueryBuilder('c')
            ->leftJoin('c.client', 'cl')
            ->addSelect('cl')
            ->andWhere('c.type = :type')
            ->setParameter('type', 'ALC')
            ->orderBy('c.dateCommande', 'DESC')
            ->addOrderBy('c.idCommande', 'DESC');

        if (null !== $dateDebut) {
            $qb->andWhere('c.dateCommande >= :dateDebut')
                ->setParameter('dateDebut', $dateDebut);
        }

        if (null !== $dateFin) {
            $qb->andWhere('c.dateCommande <= :dateFin')
                ->setParameter('dateFin', $dateFin);
        }

        if (null !== $limite) {
            $qb->setMaxResults($limite);
        }

        if (null !== $offset) {
            $qb->setFirstResult($offset);
        }

        /** @var list<Commande> $commandes */
        $commandes = $qb->getQuery()->getResult();

        return array_values(array_filter(
            $commandes,
            fn (Commande $commande): bool => $this->estVisiblePar($commande, $perimetre),
        ));
    }
```

- [ ] **Step 4: Relancer le test, vérifier qu'il passe**

Run: `php -d memory_limit=1G bin/phpunit tests/Integration/CommandeRepositoryEtatLivraisonTest.php`
Expected: PASS (4 tests)

- [ ] **Step 5: Commit**

```bash
git add src/Infrastructure/Repository/CommandeRepository.php tests/Integration/CommandeRepositoryEtatLivraisonTest.php
git commit -m "feat(vente): CommandeRepository — commandes ALC candidates pour les sous-menus par état de livraison"
```

---

### Task 2 : `CommandeController::listeParEtat()` + 4 routes

**Files:**
- Modify: `src/Controller/Vente/CommandeController.php`
- Test: `tests/Integration/CommandeListeParEtatControllerTest.php` (créer)

**Interfaces:**
- Consumes: `CommandeRepository::listerCandidatesEtatLivraisonVisiblesPar()` (Task 1), `EtatCommandeCalculateur::etatLivraison(Commande): string` (déjà existant).
- Produces: routes `commande_en_cours` (`/commandes/en-cours`), `commande_partielles` (`/commandes/partiellement-livrees`), `commande_livrees` (`/commandes/livrees`), `commande_toutes` (`/commandes/toutes`), toutes `GET`, permission `Permission::CONSULTER_DOCUMENTS_VENTE`.

- [ ] **Step 1: Écrire le test HTTP qui échoue**

Créer `tests/Integration/CommandeListeParEtatControllerTest.php` :

```php
<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerCommandeCommande;
use App\Application\Command\CreerModifierProduitCommande;
use App\Application\Command\LigneBonLivraisonCommande;
use App\Application\Command\LigneCommandeCommande;
use App\Application\Command\LigneEntreeStockCommande;
use App\Application\Command\SaisirEntreeStockCommande;
use App\Application\Command\ValiderBonLivraisonCommande;
use App\Application\UseCase\CreerCommandeUseCase;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Application\UseCase\SaisirEntreeStockUseCase;
use App\Application\UseCase\ValiderBonLivraisonUseCase;
use App\Domain\Entity\Client;
use App\Domain\Entity\Commande;
use App\Domain\Entity\Fournisseur;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class CommandeListeParEtatControllerTest extends WebTestCase
{
    private const MOT_DE_PASSE = 'Provisoire-2026-Xk!';

    private KernelBrowser $client;

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private UserPasswordHasherInterface $passwordHasher;

    private CreerCommandeUseCase $creerCommandeUseCase;

    private CreerModifierProduitUseCase $creerProduitUseCase;

    private SaisirEntreeStockUseCase $saisirEntreeStockUseCase;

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
        $this->creerCommandeUseCase = self::getContainer()->get(CreerCommandeUseCase::class);
        $this->creerProduitUseCase = self::getContainer()->get(CreerModifierProduitUseCase::class);
        $this->saisirEntreeStockUseCase = self::getContainer()->get(SaisirEntreeStockUseCase::class);
        $this->validerBonLivraisonUseCase = self::getContainer()->get(ValiderBonLivraisonUseCase::class);

        $this->connection->beginTransaction();

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        $this->magasin1 = $magasin1;

        $client = new Client();
        $client->setNom('Client HTTP état livraison '.substr(uniqid(), -8));
        $this->entityManager->persist($client);
        $this->entityManager->flush();
        $this->client_ = $client;

        $fournisseur = new Fournisseur();
        $fournisseur->setNomFournisseur('Fournisseur HTTP état livraison '.substr(uniqid(), -8));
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

    public function testLesQuatreRoutesSontAccessiblesAUnMagasinier(): void
    {
        $magasinier = $this->creerUtilisateurJetable('etl-acces', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        foreach (['/commandes/en-cours', '/commandes/partiellement-livrees', '/commandes/livrees', '/commandes/toutes'] as $chemin) {
            $this->client->request('GET', $chemin);
            self::assertResponseIsSuccessful(sprintf('%s doit être accessible à un magasinier.', $chemin));
        }
    }

    public function testCommandeEnCoursNAfficheQueLesCommandesSansLivraison(): void
    {
        $magasinier = $this->creerUtilisateurJetable('etl-encours', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $produit = $this->creerProduitJetable();
        $this->approvisionnerJetable($produit, 20);

        $commandeEnCours = $this->creerCommandeAlcJetable($produit, 10, 'BC-ETL-ENCOURS');
        $commandeLivree = $this->creerCommandeAlcJetable($produit, 5, 'BC-ETL-LIVREE');
        $this->validerBLJetable($commandeLivree, $produit, 5);

        $crawler = $this->client->request('GET', '/commandes/en-cours');
        self::assertResponseIsSuccessful();
        $texte = $crawler->text();

        self::assertStringContainsString('BC-ETL-ENCOURS', $texte);
        self::assertStringNotContainsString('BC-ETL-LIVREE', $texte);
    }

    public function testCommandePartiellementLivreeProposeCompleterLaLivraisonPasModifier(): void
    {
        $magasinier = $this->creerUtilisateurJetable('etl-partiel', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $produit = $this->creerProduitJetable();
        $this->approvisionnerJetable($produit, 20);

        $commande = $this->creerCommandeAlcJetable($produit, 10, 'BC-ETL-PARTIEL');
        $this->validerBLJetable($commande, $produit, 4);

        $crawler = $this->client->request('GET', '/commandes/partiellement-livrees');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('BC-ETL-PARTIEL', $crawler->text());

        self::assertGreaterThan(0, $crawler->selectLink('Compléter la livraison')->count(), 'Le lien "Compléter la livraison" doit être présent.');
        self::assertSame(0, $crawler->selectLink('Modifier')->count(), 'Aucun lien "Modifier" pour une commande partiellement livrée.');
    }

    public function testCommandeEntierementLivreeNeProposeNiCreerBlNiModifier(): void
    {
        $magasinier = $this->creerUtilisateurJetable('etl-livree', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $produit = $this->creerProduitJetable();
        $this->approvisionnerJetable($produit, 20);

        $commande = $this->creerCommandeAlcJetable($produit, 5, 'BC-ETL-COMPLETE');
        $this->validerBLJetable($commande, $produit, 5);

        $crawler = $this->client->request('GET', '/commandes/livrees');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('BC-ETL-COMPLETE', $crawler->text());

        self::assertSame(0, $crawler->selectLink('Créer un BL')->count());
        self::assertSame(0, $crawler->selectLink('Compléter la livraison')->count());
        self::assertSame(0, $crawler->selectLink('Modifier')->count());
    }

    public function testFiltreDateExclutLesCommandesHorsPeriode(): void
    {
        $magasinier = $this->creerUtilisateurJetable('etl-date', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $produit = $this->creerProduitJetable();

        $this->creerCommandeAlcJetableADate($produit, new \DateTimeImmutable('2019-01-01'), 'BC-ETL-HORS-PERIODE');
        $this->creerCommandeAlcJetableADate($produit, new \DateTimeImmutable('2020-06-15'), 'BC-ETL-DANS-PERIODE');

        $crawler = $this->client->request('GET', '/commandes/toutes?date_debut=2020-06-01&date_fin=2020-06-30');
        self::assertResponseIsSuccessful();
        $texte = $crawler->text();

        self::assertStringContainsString('BC-ETL-DANS-PERIODE', $texte);
        self::assertStringNotContainsString('BC-ETL-HORS-PERIODE', $texte);
    }

    private function creerProduitJetable(): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('ETLC%s%02d', substr(uniqid(), -8), $this->compteur++),
            libelle: 'Produit HTTP état livraison',
            description: null,
            idMagasin: $this->magasin1->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.etl-http')->produit;
    }

    private function approvisionnerJetable(Produit $produit, int $quantite): void
    {
        $commande = new SaisirEntreeStockCommande(
            idMagasin: (string) $produit->getMagasin()?->getIdMagasin(),
            idFournisseur: $this->fournisseur->getIdFournisseur(),
            refLivraison: sprintf('APPETL%s%02d', substr(uniqid(), -8), $this->compteur++),
            dateAppro: new \DateTimeImmutable('2020-01-01'),
            lignes: [new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        $this->saisirEntreeStockUseCase->execute($commande, 'testeur.etl-http');
    }

    private function creerCommandeAlcJetable(Produit $produit, int $quantite, string $numeroBonCommande): Commande
    {
        return $this->creerCommandeAlcJetableADate($produit, new \DateTimeImmutable('2020-06-15'), $numeroBonCommande, $quantite);
    }

    private function creerCommandeAlcJetableADate(Produit $produit, \DateTimeImmutable $date, string $numeroBonCommande, int $quantite = 10): Commande
    {
        $commande = new CreerCommandeCommande(
            idClient: $this->client_->getIdClient(),
            idMagasin: null,
            commun: false,
            dateCommande: $date,
            numeroBonCommande: $numeroBonCommande.'-'.substr(uniqid(), -6),
            lignes: [new LigneCommandeCommande(idProduit: (string) $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        return $this->creerCommandeUseCase->execute($commande, 'testeur.etl-http')->commande;
    }

    private function validerBLJetable(Commande $commande, Produit $produit, int $quantite): void
    {
        $donnees = new ValiderBonLivraisonCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2020-06-16'),
            idCommande: $commande->getIdCommande(),
            numBonLivraison: sprintf('BL-ETL-%s%02d', substr(uniqid(), -8), $this->compteur++),
            lignes: [new LigneBonLivraisonCommande(idProduit: (string) $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        $this->validerBonLivraisonUseCase->execute($commande, $donnees, 'testeur.etl-http');
    }

    /**
     * @param list<string> $roles
     */
    private function creerUtilisateurJetable(string $prefixe, array $roles): User
    {
        $utilisateur = new User();
        $utilisateur->setEmail(sprintf('etlhttp.%s.%s@t.test', $prefixe, substr(uniqid(), -8)));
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

Ces tests réfèrent un template (Task 3) qui n'existe pas encore — ils resteront rouges jusqu'à la fin de
la Task 3. Pour CETTE tâche, limite-toi à vérifier que les 4 routes existent et répondent (même avec un
rendu minimal/棒incomplet) : lance seulement `testLesQuatreRoutesSontAccessiblesAUnMagasinier` à la fin de
cette tâche, les autres seront vérifiés en Task 3.

- [ ] **Step 2: Vérifier l'échec**

Run: `php -d memory_limit=1G bin/phpunit tests/Integration/CommandeListeParEtatControllerTest.php --filter testLesQuatreRoutesSontAccessiblesAUnMagasinier`
Expected: FAIL (routes inexistantes → 404)

- [ ] **Step 3: Ajouter l'action au contrôleur**

Dans `src/Controller/Vente/CommandeController.php`, après `liste()` (avant `supprimer()`), ajouter les 4
routes + l'action, et les 2 méthodes privées de parsing de date (copiées de
`RechercheVenteController`, même patron déjà établi ailleurs dans ce projet — duplication assumée, pas de
service partagé introduit pour 2 lignes de logique) :

```php
    /**
     * Sous-menus "Bons de commande" par état de livraison (Cas 1 `ALC`
     * uniquement) — spec 2026-08-28-sous-menus-commandes-par-etat-livraison-design.md.
     * 4 routes distinctes vers la MÊME action, `$etat` fixé par la route
     * elle-même (jamais par un paramètre de requête utilisateur — pas de
     * confusion possible entre les 4 écrans).
     *
     * Pagination : même patron que `liste()`/`RechercheVenteController::liste()`
     * — `?page=`, `self::TAILLE_PAGE + 1` lignes demandées pour détecter une
     * page suivante sans `COUNT()` séparé. `etatLivraison()` reste borné à la
     * page chargée (même correctif N+1 que `liste()`).
     *
     * Filtre date (`?date_debut=&date_fin=`) : bornes incluses, même patron
     * que `RechercheVenteController::parseDateDebutDeJournee()`/`parseFinDeJournee()`.
     */
    #[Route('/commandes/en-cours', name: 'commande_en_cours', methods: ['GET'])]
    public function listeEnCours(Request $request, CommandeRepository $commandeRepository, EtatCommandeCalculateur $etatCommandeCalculateur, PerimetreMagasinResolver $perimetreMagasinResolver): Response
    {
        return $this->listeParEtat($request, $commandeRepository, $etatCommandeCalculateur, $perimetreMagasinResolver, 'ENREGISTREE', 'commande_en_cours');
    }

    #[Route('/commandes/partiellement-livrees', name: 'commande_partielles', methods: ['GET'])]
    public function listePartielles(Request $request, CommandeRepository $commandeRepository, EtatCommandeCalculateur $etatCommandeCalculateur, PerimetreMagasinResolver $perimetreMagasinResolver): Response
    {
        return $this->listeParEtat($request, $commandeRepository, $etatCommandeCalculateur, $perimetreMagasinResolver, 'PARTIELLEMENT_LIVREE', 'commande_partielles');
    }

    #[Route('/commandes/livrees', name: 'commande_livrees', methods: ['GET'])]
    public function listeLivrees(Request $request, CommandeRepository $commandeRepository, EtatCommandeCalculateur $etatCommandeCalculateur, PerimetreMagasinResolver $perimetreMagasinResolver): Response
    {
        return $this->listeParEtat($request, $commandeRepository, $etatCommandeCalculateur, $perimetreMagasinResolver, 'TOTALEMENT_LIVREE', 'commande_livrees');
    }

    #[Route('/commandes/toutes', name: 'commande_toutes', methods: ['GET'])]
    public function listeToutes(Request $request, CommandeRepository $commandeRepository, EtatCommandeCalculateur $etatCommandeCalculateur, PerimetreMagasinResolver $perimetreMagasinResolver): Response
    {
        return $this->listeParEtat($request, $commandeRepository, $etatCommandeCalculateur, $perimetreMagasinResolver, null, 'commande_toutes');
    }

    private function listeParEtat(
        Request $request,
        CommandeRepository $commandeRepository,
        EtatCommandeCalculateur $etatCommandeCalculateur,
        PerimetreMagasinResolver $perimetreMagasinResolver,
        ?string $etat,
        string $nomRoute,
    ): Response {
        $this->denyAccessUnlessGranted(Permission::CONSULTER_DOCUMENTS_VENTE);

        /** @var User $utilisateur */
        $utilisateur = $this->getUser();
        $perimetre = $perimetreMagasinResolver->pour($utilisateur);

        $filtreDateDebut = (string) $request->query->get('date_debut', '');
        $filtreDateFin = (string) $request->query->get('date_fin', '');
        $page = max(1, (int) $request->query->get('page', '1'));
        $offset = ($page - 1) * self::TAILLE_PAGE;

        $candidates = $commandeRepository->listerCandidatesEtatLivraisonVisiblesPar(
            $perimetre,
            $this->parseDateDebutDeJournee($filtreDateDebut),
            $this->parseFinDeJournee($filtreDateFin),
            limite: self::TAILLE_PAGE + 1,
            offset: $offset,
        );

        $pageSuivanteExiste = \count($candidates) > self::TAILLE_PAGE;
        if ($pageSuivanteExiste) {
            $candidates = \array_slice($candidates, 0, self::TAILLE_PAGE);
        }

        $lignesResultat = [];
        foreach ($candidates as $commande) {
            $etatCourant = $etatCommandeCalculateur->etatLivraison($commande);

            if (null !== $etat && $etatCourant !== $etat) {
                continue;
            }

            $lignesResultat[] = [
                'commande' => $commande,
                'etatLivraison' => $etatCourant,
            ];
        }

        return $this->render('vente/commandes/liste-par-etat.html.twig', [
            'lignesResultat' => $lignesResultat,
            'etatFiltre' => $etat,
            'nomRoute' => $nomRoute,
            'page' => $page,
            'pageSuivanteExiste' => $pageSuivanteExiste,
            'filtreDateDebut' => $filtreDateDebut,
            'filtreDateFin' => $filtreDateFin,
        ]);
    }

    /**
     * Même patron que `RechercheVenteController::parseDateDebutDeJournee()`.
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
     * Même patron que `RechercheVenteController::parseFinDeJournee()`.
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

**Limite connue, acceptée** (même famille que celle déjà documentée sur `listerToutesVisiblesPar()`) : le
filtre par état étant appliqué EN PHP après la pagination SQL, une page peut légitimement contenir moins
de `TAILLE_PAGE` lignes après filtrage sur un état précis (les 3 sous-menus filtrés) — pas de `COUNT()`
séparé pour compenser, cohérent avec le choix déjà fait ailleurs dans ce module.

Ajoute `private const TAILLE_PAGE = 50;` à la classe si elle n'existe pas déjà (elle existe déjà,
ajoutée par un lot précédent — vérifie avec `grep -n "TAILLE_PAGE" src/Controller/Vente/CommandeController.php`
avant d'en ajouter une seconde).

Ajoute les imports nécessaires en tête de fichier si absents : `use App\Domain\Service\EtatCommandeCalculateur;`.

- [ ] **Step 4: Créer un template minimal temporaire pour que les routes répondent**

Créer `templates/vente/commandes/liste-par-etat.html.twig` avec juste :

```twig
{% extends 'base.html.twig' %}
{% block title %}Bons de commande{% endblock %}
{% block body %}<p>Placeholder — complété en Task 3.</p>{% endblock %}
```

(Ce fichier sera intégralement réécrit en Task 3 — sert seulement à faire passer le test de Step 5 ici.)

- [ ] **Step 5: Relancer le test ciblé, vérifier qu'il passe**

Run: `php -d memory_limit=1G bin/phpunit tests/Integration/CommandeListeParEtatControllerTest.php --filter testLesQuatreRoutesSontAccessiblesAUnMagasinier`
Expected: PASS

- [ ] **Step 6: Commit**

```bash
git add src/Controller/Vente/CommandeController.php templates/vente/commandes/liste-par-etat.html.twig tests/Integration/CommandeListeParEtatControllerTest.php
git commit -m "feat(vente): 4 routes de sous-menus Bons de commande par état de livraison"
```

---

### Task 3 : Template `liste-par-etat.html.twig` (badges, actions conditionnelles) + menu

**Files:**
- Modify: `templates/vente/commandes/liste-par-etat.html.twig` (réécriture complète)
- Modify: `templates/_navigation.html.twig`
- Test: `tests/Integration/CommandeListeParEtatControllerTest.php` (les tests restants, déjà écrits en Task 2)

**Interfaces:**
- Consumes: `lignesResultat` (`list<array{commande: Commande, etatLivraison: string}>`), `etatFiltre` (`?string`), `nomRoute` (`string`), `page`/`pageSuivanteExiste`/`filtreDateDebut`/`filtreDateFin` — tous produits par `listeParEtat()` (Task 2).

- [ ] **Step 1: Réécrire le template**

Remplacer intégralement `templates/vente/commandes/liste-par-etat.html.twig` :

```twig
{% extends 'base.html.twig' %}

{% set titresParRoute = {
    commande_en_cours: 'Commandes en cours',
    commande_partielles: 'Commandes partiellement livrées',
    commande_livrees: 'Commandes entièrement livrées',
    commande_toutes: 'Toutes les commandes',
} %}

{% block title %}{{ titresParRoute[nomRoute] }}{% endblock %}

{#
    Sous-menus "Bons de commande" par état de livraison (Cas 1 ALC
    uniquement) — spec 2026-08-28-sous-menus-commandes-par-etat-livraison-design.md.
    Un seul template pour les 4 routes : `etatFiltre` (null pour "Toutes les
    commandes") pilote le badge de statut (affiché seulement si `etatFiltre`
    est null, puisque les 3 autres écrans sont déjà filtrés sur un seul
    état, l'afficher serait redondant) ; les actions par ligne sont pilotées
    par `ligne.etatLivraison` dans TOUS les cas (y compris sur "Toutes les
    commandes", où chaque ligne peut avoir un état différent).
#}

{% block body %}
    <h1>{{ titresParRoute[nomRoute] }}</h1>

    {% for type, messages in app.flashes %}
        {% for message in messages %}
            <div class="alert alert-{{ type == 'success' ? 'success' : (type == 'danger' ? 'danger' : 'info') }}">{{ message }}</div>
        {% endfor %}
    {% endfor %}

    <form method="get" class="row g-2 mb-3">
        <div class="col-auto">
            <label class="form-label" for="filtreDateDebut">Du</label>
            <input type="date" name="date_debut" id="filtreDateDebut" class="form-control" value="{{ filtreDateDebut }}">
        </div>
        <div class="col-auto">
            <label class="form-label" for="filtreDateFin">Au</label>
            <input type="date" name="date_fin" id="filtreDateFin" class="form-control" value="{{ filtreDateFin }}">
        </div>
        <div class="col-auto align-self-end">
            <button type="submit" class="btn btn-outline-primary">Filtrer</button>
            <a href="{{ path(nomRoute) }}" class="btn btn-outline-secondary">Réinitialiser</a>
        </div>
    </form>

    <table class="table">
        <thead>
            <tr>
                <th>N° de BC</th>
                <th>Date</th>
                <th>Client</th>
                {% if etatFiltre is null %}
                    <th>Statut</th>
                {% endif %}
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
            {% for ligneResultat in lignesResultat %}
                {% set commande = ligneResultat.commande %}
                {% set etat = ligneResultat.etatLivraison %}
                <tr>
                    <td>{{ commande.numeroBonCommande ?? '—' }}</td>
                    <td>{{ commande.dateCommande ? commande.dateCommande|date('d/m/Y') : '—' }}</td>
                    <td>{{ commande.client ? commande.client.nom : '—' }}</td>
                    {% if etatFiltre is null %}
                        <td>
                            {% if etat == 'ENREGISTREE' %}
                                <span class="badge bg-warning">Non livrée</span>
                            {% elseif etat == 'PARTIELLEMENT_LIVREE' %}
                                <span class="badge bg-info">Partiellement livrée</span>
                            {% else %}
                                <span class="badge bg-success">Entièrement livrée</span>
                            {% endif %}
                        </td>
                    {% endif %}
                    <td>
                        {% if is_granted('CONSULTER_DOCUMENTS_VENTE') %}
                            <a href="{{ path('vente_recherche_detail', { id: commande.idCommande }) }}" class="btn btn-sm btn-outline-secondary" title="Détails">
                                <i class="bi bi-eye"></i>
                            </a>
                        {% endif %}

                        {% if etat == 'ENREGISTREE' and is_granted('VALIDER_BL') %}
                            <a href="{{ path('bon_livraison_preparer', { id: commande.idCommande }) }}" class="btn btn-sm btn-outline-secondary" title="Créer un BL">
                                <i class="bi bi-truck"></i> Créer un BL
                            </a>
                        {% endif %}

                        {% if etat == 'PARTIELLEMENT_LIVREE' and is_granted('VALIDER_BL') %}
                            <a href="{{ path('bon_livraison_preparer', { id: commande.idCommande }) }}" class="btn btn-sm btn-outline-secondary" title="Compléter la livraison">
                                <i class="bi bi-truck"></i> Compléter la livraison
                            </a>
                        {% endif %}

                        {% if etat == 'ENREGISTREE' and is_granted('CREER_COMMANDE') %}
                            <a href="{{ path('commande_modifier', { id: commande.idCommande }) }}" class="btn btn-sm btn-outline-secondary" title="Modifier">
                                <i class="bi bi-pencil"></i> Modifier
                            </a>
                        {% endif %}
                    </td>
                </tr>
            {% else %}
                <tr>
                    <td colspan="{{ etatFiltre is null ? 5 : 4 }}">Aucun bon de commande.</td>
                </tr>
            {% endfor %}
        </tbody>
    </table>

    {# Pagination — même patron que templates/vente/recherche/liste.html.twig,
       en reportant le filtre date sur chaque lien. #}
    <nav>
        {% if page > 1 %}
            <a class="btn btn-link" href="{{ path(nomRoute, { date_debut: filtreDateDebut, date_fin: filtreDateFin, page: page - 1 }) }}">&laquo; Page précédente</a>
        {% endif %}

        <span>Page {{ page }}</span>

        {% if pageSuivanteExiste %}
            <a class="btn btn-link" href="{{ path(nomRoute, { date_debut: filtreDateDebut, date_fin: filtreDateFin, page: page + 1 }) }}">Page suivante &raquo;</a>
        {% endif %}
    </nav>
{% endblock %}
```

- [ ] **Step 2: Mettre à jour le menu**

Dans `templates/_navigation.html.twig`, remplacer le bloc :

```twig
        {% if is_granted('CONSULTER_DOCUMENTS_VENTE') %}
            <li class="nav-item">
                <a href="{{ path('commande_liste') }}" class="nav-link">
                    <i class="nav-icon bi bi-list-check"></i>
                    <p>Bons de commande</p>
                </a>
            </li>
        {% endif %}
```

par :

```twig
        {# Sous-menus par état de livraison (Cas 1 ALC uniquement, spec
           2026-08-28-sous-menus-commandes-par-etat-livraison-design.md) —
           remplace l'ancien lien unique vers commande_liste (ALC+SBC
           mélangés, toujours accessible par URL directe, simplement plus
           lié depuis le menu — la suppression d'un SBC, RG-VTE-12, reste
           hors périmètre de ce lot, signalée au porteur de projet). #}
        {% if is_granted('CONSULTER_DOCUMENTS_VENTE') %}
            <li class="nav-item has-treeview">
                <a href="#" class="nav-link">
                    <i class="nav-icon bi bi-list-check"></i>
                    <p>
                        Bons de commande
                        <i class="nav-arrow bi bi-chevron-right"></i>
                    </p>
                </a>
                <ul class="nav nav-treeview">
                    <li class="nav-item">
                        <a href="{{ path('commande_en_cours') }}" class="nav-link">
                            <i class="nav-icon bi bi-circle"></i>
                            <p>Commandes en cours</p>
                        </a>
                    </li>
                    <li class="nav-item">
                        <a href="{{ path('commande_partielles') }}" class="nav-link">
                            <i class="nav-icon bi bi-circle"></i>
                            <p>Commandes partiellement livrées</p>
                        </a>
                    </li>
                    <li class="nav-item">
                        <a href="{{ path('commande_livrees') }}" class="nav-link">
                            <i class="nav-icon bi bi-circle"></i>
                            <p>Commandes entièrement livrées</p>
                        </a>
                    </li>
                    <li class="nav-item">
                        <a href="{{ path('commande_toutes') }}" class="nav-link">
                            <i class="nav-icon bi bi-circle"></i>
                            <p>Toutes les commandes</p>
                        </a>
                    </li>
                </ul>
            </li>
        {% endif %}
```

- [ ] **Step 3: Lancer tous les tests HTTP de Task 2**

Run: `php -d memory_limit=1G bin/phpunit tests/Integration/CommandeListeParEtatControllerTest.php`
Expected: PASS (tous les tests, 5 au total)

Si `selectLink('Compléter la livraison')`/`selectLink('Modifier')` échouent à cause du texte exact du
lien (icône + texte peuvent produire un texte de lien différent de ce que Symfony's `selectLink()`
attend), inspecte le HTML réellement rendu (`$crawler->filter('a')->each(fn($n) => $n->text())`) et adapte
soit le test soit le `title`/texte du lien pour qu'ils correspondent — ne devine pas, observe.

- [ ] **Step 4: Commit**

```bash
git add templates/vente/commandes/liste-par-etat.html.twig templates/_navigation.html.twig tests/Integration/CommandeListeParEtatControllerTest.php
git commit -m "feat(vente): template + menu des sous-menus Bons de commande par état de livraison"
```

---

### Task 4 : Vérification finale

**Files:** aucun nouveau fichier — vérification uniquement.

- [ ] **Step 1: Lancer la suite complète du projet**

Run:
```
export PATH="/Applications/MAMP/bin/php/php8.4.17/bin:$PATH"
php -d memory_limit=1G bin/phpunit
```
Expected: OK, tous les tests verts (594 tests existants + tous ceux ajoutés par ce plan).

- [ ] **Step 2: Vérification manuelle (si un navigateur est disponible)**

Se connecter en magasinier, dérouler le sous-menu "Bons de commande", visiter les 4 écrans, vérifier
visuellement les badges et la présence/absence des boutons selon l'état. Si aucun outil de navigateur
n'est disponible dans l'environnement d'exécution, signaler explicitement ce point comme non couvert
dans le rapport final plutôt que de prétendre l'avoir fait.

- [ ] **Step 3: Commit final si des ajustements ont eu lieu**

```bash
git add -A
git status
```

Si des fichiers non commités restent (ajustements de la Step 3 précédente), commiter avec un message
clair (`fix(vente): ...` ou `test(vente): ...`).

---

## Fin de plan

Une fois les 4 tâches terminées et la suite complète verte : suivre `superpowers:finishing-a-development-branch`.
