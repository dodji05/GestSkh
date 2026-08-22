# Confirmation de livraison immédiate + modification du BC (Cas 1) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Après l'enregistrement d'un bon de commande (Cas 1, `ALC`), proposer d'enchaîner directement sur la préparation du bon de livraison, ajouter une fonctionnalité de modification du BC tant qu'aucune livraison n'a eu lieu, et rendre le numéro de BC facultatif (auto-généré si vide).

**Architecture:** Trois ajouts server-rendered, sans JS supplémentaire : un nouvel écran de confirmation (`GET /commandes/{id}/confirmation`) inséré dans le flux après la création, une nouvelle route de modification (`GET|POST /commandes/{id}/modifier`) réutilisant le template de création, et un service de génération de numéro (même patron que `GenerateurNumeroInventaire`) invoqué depuis les deux use cases (création et modification) quand le champ est vide.

**Tech Stack:** Symfony 8, Doctrine ORM, PHPUnit (KernelTestCase/WebTestCase), Twig.

## Global Constraints

- CLAUDE.md règle 3 : aucune logique métier dans les contrôleurs — génération du numéro, validation RG-VTE, garde d'état (commande déjà livrée) : tout dans les use cases/services Domain, jamais dans `CommandeController`.
- CLAUDE.md règle 4 : ni `CreerCommandeUseCase` ni `ModifierCommandeUseCase` n'appellent `GestionnaireStock` — une commande ne touche jamais le stock.
- CLAUDE.md règle 5 : toute écriture est une transaction Doctrine unique (déjà le patron de `CreerCommandeUseCase::execute()` — transaction manuelle `beginTransaction()`/`commit()`/`rollBack()`, jamais `wrapInTransaction()`).
- CLAUDE.md règle 7 : toute écriture Symfony porte `Application = 'SYMFONY'`.
- AR-01/AR-02 (`tests/Architecture/ArchitectureRulesTest.php`) : les fichiers `src/Controller/*.php` ne doivent contenir NULLE PART le texte littéral `EntityManagerInterface` ni `->flush(` — même dans un commentaire. Ne jamais écrire ces chaînes dans `CommandeController.php`.
- Suite complète (`php -d memory_limit=1G bin/phpunit`) doit rester verte après chaque tâche — lancer de manière SYNCHRONE (aucune notification d'arrière-plan dans cet environnement), jamais deux `phpunit` en parallèle contre la même base.
- Format du numéro auto-généré (Cas 1) : `BC-{IDMagasin}-{année}-{mois sur 2 chiffres}-{séquence sur 4 chiffres}`, remise à zéro chaque MOIS par magasin. Exemple : `BC-1-2026-08-0001`.
- Spec complète : `docs/superpowers/specs/2026-08-22-confirmation-bl-et-modification-bc-design.md`.

---

## Task 1: `GenerateurNumeroBonCommandeCas1` — service de numérotation

**Files:**
- Create: `src/Domain/Service/GenerateurNumeroBonCommandeCas1.php`
- Create: `tests/Unit/Domain/Service/GenerateurNumeroBonCommandeCas1Test.php`

**Interfaces:**
- Produces: `GenerateurNumeroBonCommandeCas1::generer(string $idMagasin, \DateTimeImmutable $date): string`, dépend de `CommandeRepository::compterPourMagasinEtMois(string $idMagasin, int $annee, int $mois): int` (méthode PAS ENCORE créée — ce test mocke `CommandeRepository`, Task 2 crée la vraie méthode).

- [ ] **Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Service;

use App\Domain\Service\GenerateurNumeroBonCommandeCas1;
use App\Infrastructure\Repository\CommandeRepository;
use PHPUnit\Framework\TestCase;

/**
 * Révision v2.2 bis (docs/superpowers/specs/2026-08-22-confirmation-bl-et-modification-bc-design.md,
 * §4) : format `BC-{IDMagasin}-{année}-{mois}-{séquence}`, séquence sur 4
 * chiffres zero-paddée, remise à zéro CHAQUE MOIS (pas chaque année, à la
 * différence de `GenerateurNumeroInventaire`) — décision explicite du
 * porteur de projet. `CommandeRepository` est mocké ici, même patron que
 * `GenerateurNumeroInventaireTest` (service NON pur, dépendance base pour la
 * séquence).
 */
final class GenerateurNumeroBonCommandeCas1Test extends TestCase
{
    public function testAssembleLeNumeroAuFormatAttenduPourLaPremiereSequence(): void
    {
        $repository = $this->createMock(CommandeRepository::class);
        $repository->expects(self::once())
            ->method('compterPourMagasinEtMois')
            ->with('1', 2026, 8)
            ->willReturn(0);

        $generateur = new GenerateurNumeroBonCommandeCas1($repository);
        $numero = $generateur->generer('1', new \DateTimeImmutable('2026-08-14'));

        self::assertSame('BC-1-2026-08-0001', $numero);
    }

    public function testIncrementeLaSequenceAPartirDuCompteurExistant(): void
    {
        $repository = $this->createMock(CommandeRepository::class);
        $repository->expects(self::once())
            ->method('compterPourMagasinEtMois')
            ->with('2', 2026, 1)
            ->willReturn(41);

        $generateur = new GenerateurNumeroBonCommandeCas1($repository);
        $numero = $generateur->generer('2', new \DateTimeImmutable('2026-01-05'));

        self::assertSame('BC-2-2026-01-0042', $numero);
    }

    public function testZeroPaddeLaSequenceSurQuatreChiffresEtLeMoisSurDeuxChiffres(): void
    {
        $repository = $this->createMock(CommandeRepository::class);
        $repository->expects(self::once())
            ->method('compterPourMagasinEtMois')
            ->willReturn(8);

        $generateur = new GenerateurNumeroBonCommandeCas1($repository);
        $numero = $generateur->generer('1', new \DateTimeImmutable('2026-03-01'));

        self::assertSame('BC-1-2026-03-0009', $numero);
    }

    /**
     * La séquence dépend du MOIS passé dans `$date` — deux mois différents,
     * même magasin, deux comptages indépendants (contrairement à
     * `GenerateurNumeroInventaire` qui remet à zéro par ANNÉE).
     */
    public function testUnNouveauMoisRepartAUnSiLeCompteurRetourneZero(): void
    {
        $repository = $this->createMock(CommandeRepository::class);
        $repository->expects(self::once())
            ->method('compterPourMagasinEtMois')
            ->with('3', 2026, 9)
            ->willReturn(0);

        $generateur = new GenerateurNumeroBonCommandeCas1($repository);
        $numero = $generateur->generer('3', new \DateTimeImmutable('2026-09-01'));

        self::assertSame('BC-3-2026-09-0001', $numero);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `export PATH="/Applications/MAMP/bin/php/php8.4.17/bin:$PATH" && php -d memory_limit=1G bin/phpunit tests/Unit/Domain/Service/GenerateurNumeroBonCommandeCas1Test.php`
Expected: FAIL — `Class "App\Domain\Service\GenerateurNumeroBonCommandeCas1" not found`.

- [ ] **Step 3: Write minimal implementation**

```php
<?php

declare(strict_types=1);

namespace App\Domain\Service;

use App\Infrastructure\Repository\CommandeRepository;

/**
 * Cas 1 (`ALC`) : numéro de BC auto-généré quand l'utilisateur laisse le
 * champ vide (docs/superpowers/specs/2026-08-22-confirmation-bl-et-modification-bc-design.md,
 * §4 — décision explicite du porteur de projet, aucun format legacy WinDev
 * n'existe pour ce cas contrairement à `GenerateurNumeroBonCommandeAuto`
 * des Cas 2/3, qui encapsule un numéro de BL déjà connu).
 *
 * Format : `BC-{IDMagasin}-{année}-{mois}-{séquence}`, ex. `BC-1-2026-08-0001`.
 * Séquence sur 4 chiffres zero-paddée, remise à zéro CHAQUE MOIS par
 * magasin — divergence assumée avec `GenerateurNumeroInventaire` (remise à
 * zéro annuelle), décision explicite du porteur de projet.
 *
 * Pas de verrou anti-collision (même choix assumé que
 * `GenerateurNumeroInventaire`) : `NuméroBonCommande` ne porte aucune
 * contrainte `UNIQUE` en base (Dictionnaire A.1, confirmé par le docblock de
 * `GenerateurNumeroBonCommandeAuto`) — une course concurrentielle rarissime
 * resterait sans conséquence bloquante.
 */
final class GenerateurNumeroBonCommandeCas1
{
    private const CHIFFRES_SEQUENCE = 4;

    public function __construct(
        private readonly CommandeRepository $commandeRepository,
    ) {
    }

    public function generer(string $idMagasin, \DateTimeImmutable $date): string
    {
        $annee = (int) $date->format('Y');
        $mois = (int) $date->format('n');
        $sequence = $this->commandeRepository->compterPourMagasinEtMois($idMagasin, $annee, $mois) + 1;

        return sprintf(
            'BC-%s-%d-%s-%s',
            $idMagasin,
            $annee,
            str_pad((string) $mois, 2, '0', STR_PAD_LEFT),
            str_pad((string) $sequence, self::CHIFFRES_SEQUENCE, '0', STR_PAD_LEFT),
        );
    }
}
```

- [ ] **Step 4: Run test to verify it passes**

Run: `export PATH="/Applications/MAMP/bin/php/php8.4.17/bin:$PATH" && php -d memory_limit=1G bin/phpunit tests/Unit/Domain/Service/GenerateurNumeroBonCommandeCas1Test.php`
Expected: PASS — 4 tests, la classe `CommandeRepository` doit exister pour que `createMock()` fonctionne (elle existe déjà, seule la méthode `compterPourMagasinEtMois` n'existe pas encore — `createMock()` sur une classe réelle avec une méthode mockée qui n'existe pas encore ÉCHOUERA : voir Step 2bis ci-dessous).

- [ ] **Step 2bis (avant Step 4) : ajouter une déclaration minimale de la méthode sur `CommandeRepository`**

`createMock(CommandeRepository::class)` inspecte les méthodes RÉELLEMENT déclarées sur la classe pour construire le double — `compterPourMagasinEtMois` doit donc exister (même un corps vide qui lève une exception) AVANT que ce test puisse passer. Task 2 lui donnera son implémentation réelle et son propre test d'intégration ; ajoute ici uniquement la signature pour débloquer ce test unitaire :

Modifier `src/Infrastructure/Repository/CommandeRepository.php`, ajouter à la fin de la classe (juste avant l'accolade fermante) :

```php
    /**
     * Cas 1 (`ALC`) : nombre de commandes déjà enregistrées pour ce magasin
     * sur ce mois — alimente `GenerateurNumeroBonCommandeCas1` (Task 1).
     * Implémentation réelle en Task 2 de ce plan ; ce corps est un
     * placeholder temporaire uniquement pour que `createMock()` reconnaisse
     * la méthode dans le test unitaire du générateur.
     */
    public function compterPourMagasinEtMois(string $idMagasin, int $annee, int $mois): int
    {
        throw new \LogicException('Implémentée en Task 2 de docs/superpowers/plans/2026-08-22-confirmation-bl-et-modification-bc.md.');
    }
```

Maintenant relance Step 4 — le mock intercepte l'appel avant que ce corps ne s'exécute, donc le test passe.

- [ ] **Step 5: Commit**

```bash
git add src/Domain/Service/GenerateurNumeroBonCommandeCas1.php tests/Unit/Domain/Service/GenerateurNumeroBonCommandeCas1Test.php src/Infrastructure/Repository/CommandeRepository.php
git commit -m "feat(vente): GenerateurNumeroBonCommandeCas1 — numéro de BC auto-généré (Cas 1)"
```

---

## Task 2: `CommandeRepository::compterPourMagasinEtMois()` — implémentation réelle

**Files:**
- Modify: `src/Infrastructure/Repository/CommandeRepository.php` (remplace le placeholder de Task 1)
- Create: `tests/Integration/CommandeRepositoryCompterTest.php`

**Interfaces:**
- Consumes: `Commande` (entité existante, colonnes `IDMagasin` string, `SaisiLe` datetime), `Client` (pour créer une commande de test).
- Produces: `CommandeRepository::compterPourMagasinEtMois(string $idMagasin, int $annee, int $mois): int` (signature déjà posée en Task 1, corps remplacé ici).

- [ ] **Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Domain\Entity\Client;
use App\Domain\Entity\Commande;
use App\Infrastructure\Repository\CommandeRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Task 2 (docs/superpowers/plans/2026-08-22-confirmation-bl-et-modification-bc.md) —
 * `CommandeRepository::compterPourMagasinEtMois()`, alimente
 * `GenerateurNumeroBonCommandeCas1` (Task 1). Compte par MOIS (pas par
 * année, à la différence de `InventaireRepository::compterPourMagasinEtAnnee()`),
 * filtré sur `SaisiLe` (date réelle d'enregistrement), pas `DateCommande`
 * (saisie utilisateur, potentiellement antidatée).
 *
 * ISOLATION — même patron que les autres tests de repository de ce module :
 * transaction DBAL ouverte en setUp(), annulée en tearDown().
 */
final class CommandeRepositoryCompterTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private CommandeRepository $commandeRepository;

    private Client $client;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->commandeRepository = self::getContainer()->get(CommandeRepository::class);

        $this->connection->beginTransaction();

        $client = new Client();
        $client->setNom('Client de test compterPourMagasinEtMois');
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

    public function testRetourneZeroQuandAucuneCommandeNExistePourCeMagasinEtCeMois(): void
    {
        $compte = $this->commandeRepository->compterPourMagasinEtMois('1', 2019, 6);

        self::assertSame(0, $compte);
    }

    public function testCompteUniquementLesCommandesDuMagasinEtDuMoisDemandes(): void
    {
        $this->creerCommandeJetable('1', new \DateTimeImmutable('2026-08-05 10:00:00'));
        $this->creerCommandeJetable('1', new \DateTimeImmutable('2026-08-20 10:00:00'));
        // Autre magasin, même mois : ne doit pas être compté.
        $this->creerCommandeJetable('2', new \DateTimeImmutable('2026-08-10 10:00:00'));
        // Même magasin, mois suivant : ne doit pas être compté.
        $this->creerCommandeJetable('1', new \DateTimeImmutable('2026-09-01 10:00:00'));

        $compte = $this->commandeRepository->compterPourMagasinEtMois('1', 2026, 8);

        self::assertSame(2, $compte);
    }

    private function creerCommandeJetable(string $idMagasin, \DateTimeImmutable $saisiLe): void
    {
        $commande = new Commande();
        $commande->setType('ALC');
        $commande->setClient($this->client);
        $commande->setIdMagasin($idMagasin);
        $commande->setDateCommande($saisiLe);
        $commande->setNumeroBonCommande('BC-TEST-'.substr(uniqid(), -8));
        $commande->setSaisiPar('testeur.compter');
        $commande->setSaisiLe($saisiLe);
        $commande->setModifiePar('testeur.compter');
        $commande->setModifieLe($saisiLe);
        $commande->setEstTraitee(false);
        $commande->setEstCompleted(false);
        $commande->setEstRegularise(false);

        $this->entityManager->persist($commande);
        $this->entityManager->flush();
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `export PATH="/Applications/MAMP/bin/php/php8.4.17/bin:$PATH" && php -d memory_limit=1G bin/phpunit tests/Integration/CommandeRepositoryCompterTest.php`
Expected: FAIL — `LogicException: Implémentée en Task 2...` (le placeholder de Task 1 est appelé pour de vrai ici, pas mocké).

- [ ] **Step 3: Write minimal implementation**

Dans `src/Infrastructure/Repository/CommandeRepository.php`, remplace le corps placeholder ajouté en Task 1 :

```php
    /**
     * Cas 1 (`ALC`) : nombre de commandes déjà enregistrées pour ce magasin
     * sur ce mois — alimente `GenerateurNumeroBonCommandeCas1` (séquence du
     * numéro auto-généré). Filtre sur `SaisiLe` (date réelle
     * d'enregistrement), PAS `DateCommande` (saisie utilisateur,
     * potentiellement antidatée) — même choix que `SaisiLe` utilisé partout
     * ailleurs pour l'horodatage technique (`InventaireRepository::compterPourMagasinEtAnnee()`
     * utilise le même champ sur `Inventaire`).
     */
    public function compterPourMagasinEtMois(string $idMagasin, int $annee, int $mois): int
    {
        $debut = new \DateTimeImmutable(sprintf('%d-%02d-01 00:00:00', $annee, $mois));
        $fin = $debut->modify('+1 month');

        return (int) $this->createQueryBuilder('c')
            ->select('COUNT(c.idCommande)')
            ->andWhere('c.idMagasin = :idMagasin')
            ->andWhere('c.saisiLe >= :debut')
            ->andWhere('c.saisiLe < :fin')
            ->setParameter('idMagasin', $idMagasin)
            ->setParameter('debut', $debut)
            ->setParameter('fin', $fin)
            ->getQuery()
            ->getSingleScalarResult();
    }
```

- [ ] **Step 4: Run test to verify it passes**

Run: `export PATH="/Applications/MAMP/bin/php/php8.4.17/bin:$PATH" && php -d memory_limit=1G bin/phpunit tests/Integration/CommandeRepositoryCompterTest.php tests/Unit/Domain/Service/GenerateurNumeroBonCommandeCas1Test.php`
Expected: PASS — les deux fichiers de test (le test unitaire de Task 1 continue de passer, il ne touche jamais la vraie implémentation grâce au mock).

- [ ] **Step 5: Commit**

```bash
git add src/Infrastructure/Repository/CommandeRepository.php tests/Integration/CommandeRepositoryCompterTest.php
git commit -m "feat(vente): CommandeRepository::compterPourMagasinEtMois() — implémentation réelle"
```

---

## Task 3: Numéro de BC facultatif — auto-génération dans `CreerCommandeUseCase`

**Files:**
- Modify: `src/Application/Command/CreerCommandeCommande.php`
- Modify: `src/Application/UseCase/CreerCommandeUseCase.php`
- Modify: `tests/Integration/CreerCommandeUseCaseTest.php` (ajoute les nouveaux tests, ne touche pas aux existants)

**Interfaces:**
- Consumes: `GenerateurNumeroBonCommandeCas1::generer(string $idMagasin, \DateTimeImmutable $date): string` (Task 1).
- Produces: `CreerCommandeCommande::$numeroBonCommande` devient sans `Assert\NotBlank` (toujours `?string`, nullable).

- [ ] **Step 1: Write the failing test**

Ajouter à `tests/Integration/CreerCommandeUseCaseTest.php` (le fichier existe déjà, avec `setUp()`/`tearDown()`/`$this->magasin1`/`$this->client`/`$this->useCase` déjà en place — voir le fichier réel avant d'ajouter, ne pas dupliquer `setUp()`) :

```php
    public function testUnNumeroDeBonDeCommandeVideEstAutoGenere(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);

        $commande = new CreerCommandeCommande(
            idClient: $this->client->getIdClient(),
            idMagasin: null,
            commun: false,
            dateCommande: new \DateTimeImmutable('2026-08-14'),
            numeroBonCommande: null,
            lignes: [new LigneCommandeCommande(idProduit: $produit->getIdProduit(), quantite: '3')],
        );

        $resultat = $this->useCase->execute($commande, 'testeur.numero-auto');

        self::assertMatchesRegularExpression(
            '/^BC-'.preg_quote($this->magasin1->getIdMagasin(), '/').'-2026-08-\d{4}$/',
            (string) $resultat->commande->getNumeroBonCommande(),
        );
    }

    public function testUnNumeroDeBonDeCommandeFourniNEstJamaisEcrase(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);

        $commande = new CreerCommandeCommande(
            idClient: $this->client->getIdClient(),
            idMagasin: null,
            commun: false,
            dateCommande: new \DateTimeImmutable('2026-08-14'),
            numeroBonCommande: 'BC-CLIENT-FOURNI-123',
            lignes: [new LigneCommandeCommande(idProduit: $produit->getIdProduit(), quantite: '2')],
        );

        $resultat = $this->useCase->execute($commande, 'testeur.numero-fourni');

        self::assertSame('BC-CLIENT-FOURNI-123', $resultat->commande->getNumeroBonCommande());
    }

    public function testDeuxCommandesSansNumeroAuMemeMoisIncrementeLaSequence(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);

        $creerCommande = fn () => new CreerCommandeCommande(
            idClient: $this->client->getIdClient(),
            idMagasin: null,
            commun: false,
            dateCommande: new \DateTimeImmutable('2026-08-14'),
            numeroBonCommande: null,
            lignes: [new LigneCommandeCommande(idProduit: $produit->getIdProduit(), quantite: '1')],
        );

        $premiere = $this->useCase->execute($creerCommande(), 'testeur.sequence');
        $seconde = $this->useCase->execute($creerCommande(), 'testeur.sequence');

        self::assertNotSame($premiere->commande->getNumeroBonCommande(), $seconde->commande->getNumeroBonCommande());
    }

    private function creerProduitJetable(Magasin $magasin): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('T4NUM%s', substr(uniqid(), -10)),
            libelle: 'Produit numéro auto',
            description: null,
            idMagasin: $magasin->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.numero-auto')->produit;
    }
```

Si `creerProduitJetable()` existe déjà dans ce fichier avec un corps équivalent, NE PAS le dupliquer — vérifie d'abord le fichier réel et ajoute seulement les 3 méthodes de test si le helper existe déjà.

- [ ] **Step 2: Run test to verify it fails**

Run: `export PATH="/Applications/MAMP/bin/php/php8.4.17/bin:$PATH" && php -d memory_limit=1G bin/phpunit tests/Integration/CreerCommandeUseCaseTest.php --filter testUnNumeroDeBonDeCommandeVideEstAutoGenere`
Expected: FAIL — soit une erreur de validation (`Assert\NotBlank` encore présente sur le DTO empêche même de construire un `CreerCommandeCommande` valide... en fait `Assert\NotBlank` ne bloque rien à la CONSTRUCTION du DTO, seulement à la validation Symfony plus tard — ce test appelle `$this->useCase->execute()` directement, sans passer par le `ValidatorInterface` du contrôleur. Le test échoue donc parce que `getNumeroBonCommande()` retourne `null` (jamais généré) au lieu de matcher le format attendu.

- [ ] **Step 3: Write minimal implementation**

Dans `src/Application/Command/CreerCommandeCommande.php`, retirer la contrainte `Assert\NotBlank` sur `numeroBonCommande` (le champ reste `?string`, juste sans contrainte) :

```php
    public function __construct(
        public readonly ?string $idClient,
        public readonly ?string $idMagasin,
        public readonly ?bool $commun,
        #[Assert\NotBlank(message: 'Veuillez indiquer la date de la commande.')]
        public readonly ?\DateTimeImmutable $dateCommande,
        public readonly ?string $numeroBonCommande,
        public readonly array $lignes,
    ) {
    }
```

Mettre à jour le docblock de la classe : remplacer le paragraphe qui commence par `` `numeroBonCommande` (même finding, même round de fix) `` par :

```
 * `numeroBonCommande` (révision docs/superpowers/specs/2026-08-22-confirmation-bl-et-modification-bc-design.md,
 * §4) : DEVENU FACULTATIF — décision explicite du porteur de projet. Si
 * vide au moment de l'enregistrement, `CreerCommandeUseCase` génère un
 * numéro via `GenerateurNumeroBonCommandeCas1` (format
 * `BC-{IDMagasin}-{année}-{mois}-{séquence}`). Un numéro fourni n'est
 * jamais écrasé. Ancienne contrainte `Assert\NotBlank` retirée avec cette
 * révision.
```

Dans `src/Application/UseCase/CreerCommandeUseCase.php` :

1. Ajouter l'import et la dépendance :

```php
use App\Domain\Service\GenerateurNumeroBonCommandeCas1;
```

```php
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ClientRepository $clientRepository,
        private readonly ProduitRepository $produitRepository,
        private readonly AuditTrail $auditTrail,
        private readonly GenerateurNumeroBonCommandeCas1 $generateurNumero,
    ) {
    }
```

2. Juste après la résolution du magasin (après le bloc `if (!$magasin instanceof Magasin) { ... }`, avant `$identifiantLegacy = ...`), ajouter :

```php
        // Révision docs/superpowers/specs/2026-08-22-confirmation-bl-et-modification-bc-design.md
        // §4 : numéro facultatif, auto-généré si vide. Un numéro fourni
        // n'est JAMAIS écrasé.
        $numeroBonCommande = $commande->numeroBonCommande;
        if (null === $numeroBonCommande || '' === $numeroBonCommande) {
            $numeroBonCommande = $this->generateurNumero->generer($magasin->getIdMagasin() ?? '0', $maintenant);
        }
```

(placer cette insertion APRÈS la ligne `$maintenant = new \DateTimeImmutable();` puisque `$maintenant` est utilisé ici)

3. Remplacer la ligne existante :

```php
        $commandeEntite->setNumeroBonCommande($commande->numeroBonCommande);
```

par :

```php
        $commandeEntite->setNumeroBonCommande($numeroBonCommande);
```

- [ ] **Step 4: Run test to verify it passes**

Run: `export PATH="/Applications/MAMP/bin/php/php8.4.17/bin:$PATH" && php -d memory_limit=1G bin/phpunit tests/Integration/CreerCommandeUseCaseTest.php`
Expected: PASS — tous les tests de ce fichier, y compris les 3 nouveaux et tous les tests déjà existants (le cas nominal existant fournit déjà un numéro explicite, donc son comportement est inchangé).

- [ ] **Step 5: Commit**

```bash
git add src/Application/Command/CreerCommandeCommande.php src/Application/UseCase/CreerCommandeUseCase.php tests/Integration/CreerCommandeUseCaseTest.php
git commit -m "feat(vente): numéro de BC facultatif — auto-généré si vide à la création"
```

---

## Task 4: `CommandeDejaLivreeException`

**Files:**
- Create: `src/Domain/Exception/CommandeDejaLivreeException.php`

**Interfaces:**
- Produces: `CommandeDejaLivreeException::pourModification(): self` (extends `\DomainException`), sera levée par `ModifierCommandeUseCase` (Task 6).

Ce garde-fou n'a pas de test dédié isolé (patron `AnnulationEntreeImpossibleException`, testé uniquement via son use case appelant) — sa couverture arrive avec Task 6.

- [ ] **Step 1: Write the file**

```php
<?php

declare(strict_types=1);

namespace App\Domain\Exception;

/**
 * Garde-fou de `ModifierCommandeUseCase` (docs/superpowers/specs/2026-08-22-confirmation-bl-et-modification-bc-design.md,
 * §3) : un bon de commande n'est modifiable que tant qu'AUCUN bon de
 * livraison n'y est associé (`EtatCommandeCalculateur::etatLivraison() ===
 * 'ENREGISTREE'`). Une commande seule ne touche jamais le stock (CLAUDE.md,
 * invariants du stock) — dès qu'un BL existe, même partiel, la modifier
 * romprait la cohérence entre les lignes de commande et les mouvements déjà
 * générés. Même patron structurel que `AnnulationEntreeImpossibleException`
 * (M3) : levée par le use case AVANT toute écriture, jamais une contrainte
 * `Assert` côté DTO.
 */
final class CommandeDejaLivreeException extends \DomainException
{
    public static function pourModification(): self
    {
        return new self('Cette commande a déjà été livrée, elle ne peut plus être modifiée.');
    }
}
```

- [ ] **Step 2: Commit**

```bash
git add src/Domain/Exception/CommandeDejaLivreeException.php
git commit -m "feat(vente): CommandeDejaLivreeException — garde-fou de modification du BC"
```

---

## Task 5: `ModifierCommandeCommande` DTO + `ModifierCommandeResultat`

**Files:**
- Create: `src/Application/Command/ModifierCommandeCommande.php`
- Create: `src/Application/Result/ModifierCommandeResultat.php`

**Interfaces:**
- Produces: `ModifierCommandeCommande` (mêmes champs que `CreerCommandeCommande` + `idCommande` obligatoire), `ModifierCommandeResultat->commande: Commande`.

- [ ] **Step 1: Write the files**

```php
<?php

declare(strict_types=1);

namespace App\Application\Command;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * DTO de saisie du formulaire de modification d'un bon de commande (Cas 1,
 * `ALC`) — docs/superpowers/specs/2026-08-22-confirmation-bl-et-modification-bc-design.md,
 * §3. Mêmes champs que `CreerCommandeCommande`, plus `idCommande` (la
 * commande à modifier, chargée par le contrôleur AVANT construction de ce
 * DTO — même patron que `ModifierAnnulerEntreeStockUseCase::execute()` qui
 * reçoit l'entité déjà chargée en premier argument).
 *
 * `numeroBonCommande` : FACULTATIF, même décision que `CreerCommandeCommande`
 * (révision docs/superpowers/specs/2026-08-22-confirmation-bl-et-modification-bc-design.md,
 * §4) — un champ vidé lors d'une modification est régénéré, pas refusé.
 */
final class ModifierCommandeCommande
{
    /**
     * @param list<LigneCommandeCommande> $lignes
     */
    public function __construct(
        public readonly string $idCommande,
        public readonly ?string $idClient,
        public readonly ?bool $commun,
        #[Assert\NotBlank(message: 'Veuillez indiquer la date de la commande.')]
        public readonly ?\DateTimeImmutable $dateCommande,
        public readonly ?string $numeroBonCommande,
        public readonly array $lignes,
    ) {
    }
}
```

```php
<?php

declare(strict_types=1);

namespace App\Application\Result;

use App\Domain\Entity\Commande;

/**
 * Résultat de `ModifierCommandeUseCase::execute()` — même patron que
 * `CreerCommandeResultat` : la commande MISE À JOUR (même IDCommande, pas
 * une nouvelle entité — contrairement à `ModifierAnnulerEntreeStockResultat`
 * qui recrée une nouvelle entrée, une commande sans BL ne touche jamais le
 * stock donc une simple mise à jour en place suffit).
 */
final class ModifierCommandeResultat
{
    public function __construct(
        public readonly Commande $commande,
    ) {
    }
}
```

- [ ] **Step 2: Commit**

```bash
git add src/Application/Command/ModifierCommandeCommande.php src/Application/Result/ModifierCommandeResultat.php
git commit -m "feat(vente): DTO et résultat de ModifierCommandeUseCase"
```

---

## Task 6: `ModifierCommandeUseCase`

**Files:**
- Create: `src/Application/UseCase/ModifierCommandeUseCase.php`
- Create: `tests/Integration/ModifierCommandeUseCaseTest.php`

**Interfaces:**
- Consumes: `ModifierCommandeCommande` (Task 5), `ModifierCommandeResultat` (Task 5), `CommandeDejaLivreeException::pourModification()` (Task 4), `GenerateurNumeroBonCommandeCas1::generer()` (Task 1), `EtatCommandeCalculateur::etatLivraison(Commande): string` (existant), les mêmes exceptions RG-VTE que `CreerCommandeUseCase` (`ClientObligatoireException`, `LigneRequiseException`, `QuantiteInvalideException`, `ProduitMagasinIncompatibleException`).
- Produces: `ModifierCommandeUseCase::execute(Commande $commande, ModifierCommandeCommande $donnees, string $utilisateur): ModifierCommandeResultat`.

- [ ] **Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerCommandeCommande;
use App\Application\Command\CreerModifierProduitCommande;
use App\Application\Command\LigneBonLivraisonCommande;
use App\Application\Command\LigneCommandeCommande;
use App\Application\Command\ModifierCommandeCommande;
use App\Application\Command\ValiderBonLivraisonCommande;
use App\Application\UseCase\CreerCommandeUseCase;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Application\UseCase\ModifierCommandeUseCase;
use App\Application\UseCase\ValiderBonLivraisonUseCase;
use App\Domain\Entity\Client;
use App\Domain\Entity\Commande;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Exception\CommandeDejaLivreeException;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Task 6 (docs/superpowers/plans/2026-08-22-confirmation-bl-et-modification-bc.md) —
 * `ModifierCommandeUseCase` : modification intégrale d'un BC tant qu'aucun
 * BL n'y est associé. Pas de mécanisme snapshot/annulation/recréation
 * (contrairement à un BL validé) : une commande seule ne touche jamais le
 * stock, une simple mise à jour en place suffit
 * (docs/superpowers/specs/2026-08-22-confirmation-bl-et-modification-bc-design.md, §3).
 *
 * ISOLATION — même patron que `CreerCommandeUseCaseTest`.
 */
final class ModifierCommandeUseCaseTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private ModifierCommandeUseCase $useCase;

    private CreerCommandeUseCase $creerCommandeUseCase;

    private CreerModifierProduitUseCase $creerProduitUseCase;

    private ValiderBonLivraisonUseCase $validerBonLivraisonUseCase;

    private Magasin $magasin1;

    private Client $client;

    private int $compteur = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->useCase = self::getContainer()->get(ModifierCommandeUseCase::class);
        $this->creerCommandeUseCase = self::getContainer()->get(CreerCommandeUseCase::class);
        $this->creerProduitUseCase = self::getContainer()->get(CreerModifierProduitUseCase::class);
        $this->validerBonLivraisonUseCase = self::getContainer()->get(ValiderBonLivraisonUseCase::class);

        $this->connection->beginTransaction();

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        $this->magasin1 = $magasin1;

        $client = new Client();
        $client->setNom('Client de test ModifierCommandeUseCase');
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

    public function testModifieTousLesChampsEtRemplaceIntegralementLesLignes(): void
    {
        $produitA = $this->creerProduitJetable();
        $produitB = $this->creerProduitJetable();

        $commande = $this->creerCommandeUseCase->execute(
            new CreerCommandeCommande(
                idClient: $this->client->getIdClient(),
                idMagasin: null,
                commun: false,
                dateCommande: new \DateTimeImmutable('2026-08-01'),
                numeroBonCommande: 'BC-ORIGINAL',
                lignes: [new LigneCommandeCommande(idProduit: $produitA->getIdProduit(), quantite: '5')],
            ),
            'testeur.modif-nominal',
        )->commande;

        $autreClient = new Client();
        $autreClient->setNom('Autre client');
        $this->entityManager->persist($autreClient);
        $this->entityManager->flush();

        $resultat = $this->useCase->execute(
            $commande,
            new ModifierCommandeCommande(
                idCommande: (string) $commande->getIdCommande(),
                idClient: $autreClient->getIdClient(),
                commun: false,
                dateCommande: new \DateTimeImmutable('2026-08-10'),
                numeroBonCommande: 'BC-MODIFIE',
                lignes: [new LigneCommandeCommande(idProduit: $produitB->getIdProduit(), quantite: '9')],
            ),
            'testeur.modif-nominal',
        );

        self::assertSame($commande->getIdCommande(), $resultat->commande->getIdCommande(), 'Même commande mise à jour, pas une nouvelle.');
        self::assertSame($autreClient->getIdClient(), $resultat->commande->getClient()?->getIdClient());
        self::assertSame('BC-MODIFIE', $resultat->commande->getNumeroBonCommande());
        self::assertSame('2026-08-10', $resultat->commande->getDateCommande()?->format('Y-m-d'));

        $auditModification = $this->connection->fetchAssociative(
            'SELECT * FROM AuditLog WHERE Entite = ? AND IDEntite = ? AND Action = ? ORDER BY DateAction DESC LIMIT 1',
            ['Commande', $commande->getIdCommande(), 'MODIFICATION'],
        );
        self::assertNotFalse($auditModification, 'Une entrée AuditLog MODIFICATION doit avoir été écrite.');
        self::assertSame('SYMFONY', $auditModification['Application']);
        self::assertSame('BC-MODIFIE', $auditModification['NumDocument']);

        $lignes = $this->connection->fetchAllAssociative(
            'SELECT IDProduit, Quantité FROM LigneCde WHERE IDCommande = ?',
            [$commande->getIdCommande()],
        );
        self::assertCount(1, $lignes, 'Les anciennes lignes doivent avoir été remplacées, pas cumulées.');
        self::assertSame($produitB->getIdProduit(), (string) $lignes[0]['IDProduit']);
        self::assertSame(9, (int) $lignes[0]['Quantité']);
    }

    public function testUnNumeroVideALaModificationEstRegenere(): void
    {
        $produit = $this->creerProduitJetable();

        $commande = $this->creerCommandeUseCase->execute(
            new CreerCommandeCommande(
                idClient: $this->client->getIdClient(),
                idMagasin: null,
                commun: false,
                dateCommande: new \DateTimeImmutable('2026-08-01'),
                numeroBonCommande: 'BC-A-REMPLACER',
                lignes: [new LigneCommandeCommande(idProduit: $produit->getIdProduit(), quantite: '4')],
            ),
            'testeur.modif-numero-vide',
        )->commande;

        $resultat = $this->useCase->execute(
            $commande,
            new ModifierCommandeCommande(
                idCommande: (string) $commande->getIdCommande(),
                idClient: $this->client->getIdClient(),
                commun: false,
                dateCommande: new \DateTimeImmutable('2026-08-01'),
                numeroBonCommande: null,
                lignes: [new LigneCommandeCommande(idProduit: $produit->getIdProduit(), quantite: '4')],
            ),
            'testeur.modif-numero-vide',
        );

        self::assertMatchesRegularExpression('/^BC-1-2026-08-\d{4}$/', (string) $resultat->commande->getNumeroBonCommande());
    }

    public function testRefuseLaModificationSiUnBonDeLivraisonExisteDeja(): void
    {
        $produit = $this->creerProduitJetable();
        $this->approvisionnerJetable($produit, 20);

        $commande = $this->creerCommandeUseCase->execute(
            new CreerCommandeCommande(
                idClient: $this->client->getIdClient(),
                idMagasin: null,
                commun: false,
                dateCommande: new \DateTimeImmutable('2026-08-01'),
                numeroBonCommande: 'BC-DEJA-LIVRE',
                lignes: [new LigneCommandeCommande(idProduit: $produit->getIdProduit(), quantite: '10')],
            ),
            'testeur.modif-refus',
        )->commande;

        $this->validerBonLivraisonUseCase->execute(
            $commande,
            new ValiderBonLivraisonCommande(
                idCommande: (string) $commande->getIdCommande(),
                numBonLivraison: 'BL-MODIF-REFUS-'.substr(uniqid(), -8),
                lignes: [new LigneBonLivraisonCommande(idProduit: $produit->getIdProduit(), quantite: '10')],
            ),
            'testeur.modif-refus',
        );

        $this->expectException(CommandeDejaLivreeException::class);

        $this->useCase->execute(
            $commande,
            new ModifierCommandeCommande(
                idCommande: (string) $commande->getIdCommande(),
                idClient: $this->client->getIdClient(),
                commun: false,
                dateCommande: new \DateTimeImmutable('2026-08-01'),
                numeroBonCommande: 'BC-TENTATIVE-MODIF',
                lignes: [new LigneCommandeCommande(idProduit: $produit->getIdProduit(), quantite: '3')],
            ),
            'testeur.modif-refus',
        );
    }

    private function creerProduitJetable(): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('T4MOD%s%02d', substr(uniqid(), -9), $this->compteur++),
            libelle: 'Produit modification BC',
            description: null,
            idMagasin: $this->magasin1->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.modif-produit')->produit;
    }

    private function approvisionnerJetable(Produit $produit, int $quantite): void
    {
        $this->connection->executeStatement(
            'INSERT INTO Stock (IDProduit, `QtéEnStock`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `QtéEnStock` = `QtéEnStock` + VALUES(`QtéEnStock`)',
            [$produit->getIdProduit(), $quantite],
        );
    }
}
```

Signatures déjà vérifiées contre le code réel : `ValiderBonLivraisonCommande(idCommande: ?string, numBonLivraison: ?string, lignes: list<LigneBonLivraisonCommande>)`, `LigneBonLivraisonCommande(idProduit: string, quantite: string)`, `ValiderBonLivraisonUseCase::execute(Commande $commande, ValiderBonLivraisonCommande $donnees, string $utilisateur): ValiderBonLivraisonResultat`.

- [ ] **Step 2: Run test to verify it fails**

Run: `export PATH="/Applications/MAMP/bin/php/php8.4.17/bin:$PATH" && php -d memory_limit=1G bin/phpunit tests/Integration/ModifierCommandeUseCaseTest.php`
Expected: FAIL — `Class "App\Application\UseCase\ModifierCommandeUseCase" not found`.

- [ ] **Step 3: Write minimal implementation**

```php
<?php

declare(strict_types=1);

namespace App\Application\UseCase;

use App\Application\Command\ModifierCommandeCommande;
use App\Application\Result\ModifierCommandeResultat;
use App\Domain\Entity\Client;
use App\Domain\Entity\Commande;
use App\Domain\Entity\LigneCde;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Exception\ClientObligatoireException;
use App\Domain\Exception\CommandeDejaLivreeException;
use App\Domain\Exception\LigneRequiseException;
use App\Domain\Exception\ProduitMagasinIncompatibleException;
use App\Domain\Exception\QuantiteInvalideException;
use App\Domain\Service\EtatCommandeCalculateur;
use App\Domain\Service\GenerateurNumeroBonCommandeCas1;
use App\Infrastructure\Audit\Action;
use App\Infrastructure\Audit\AuditTrail;
use App\Infrastructure\Legacy\IdentifiantLegacyTronque;
use App\Infrastructure\Repository\ClientRepository;
use App\Infrastructure\Repository\LigneCdeRepository;
use App\Infrastructure\Repository\ProduitRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Modification d'un bon de commande (Cas 1, `ALC`) tant qu'aucun BL n'y est
 * associé — docs/superpowers/specs/2026-08-22-confirmation-bl-et-modification-bc-design.md,
 * §3. Miroir de `CreerCommandeUseCase` pour les règles RG-VTE (client,
 * lignes, quantité, cohérence produit/magasin), mais SANS le mécanisme
 * snapshot/annulation/recréation d'un BL validé : une commande seule ne
 * touche jamais le stock (CLAUDE.md, invariants du stock), une mise à jour
 * en place de `Commande` et le remplacement intégral de ses `LigneCde`
 * suffisent.
 *
 * Contrôle de permission (`Permission::CREER_COMMANDE`) fait par le
 * contrôleur, jamais ici — même philosophie que `CreerCommandeUseCase`. Le
 * garde-fou d'ÉTAT (commande déjà livrée) est en revanche une règle
 * MÉTIER : il vit ici, levé via `CommandeDejaLivreeException`, AVANT toute
 * écriture — même patron que `AnnulationEntreeImpossibleException`
 * (`ModifierAnnulerEntreeStockUseCase`, M3).
 *
 * Transaction gérée MANUELLEMENT — même patron et même justification que
 * `CreerCommandeUseCase`.
 */
final class ModifierCommandeUseCase
{
    private const APPLICATION = 'SYMFONY';

    private const IDENTIFIANT_LEGACY_LONGUEUR_MAX = 40;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ClientRepository $clientRepository,
        private readonly ProduitRepository $produitRepository,
        private readonly LigneCdeRepository $ligneCdeRepository,
        private readonly AuditTrail $auditTrail,
        private readonly EtatCommandeCalculateur $etatCommandeCalculateur,
        private readonly GenerateurNumeroBonCommandeCas1 $generateurNumero,
    ) {
    }

    /**
     * @throws CommandeDejaLivreeException          au moins un BL déjà associé
     * @throws ClientObligatoireException           RG-VTE-01, client manquant
     * @throws LigneRequiseException                 RG-VTE-01, aucune ligne
     * @throws QuantiteInvalideException             RG-VTE-02, quantité ≤ 0
     * @throws ProduitMagasinIncompatibleException   RG-VTE-04
     */
    public function execute(Commande $commande, ModifierCommandeCommande $donnees, string $utilisateur): ModifierCommandeResultat
    {
        $connexion = $this->entityManager->getConnection();
        $connexion->beginTransaction();

        try {
            $resultat = $this->executeCoeur($commande, $donnees, $utilisateur);

            $connexion->commit();

            return $resultat;
        } catch (
            CommandeDejaLivreeException|
            ClientObligatoireException|
            LigneRequiseException|
            QuantiteInvalideException|
            ProduitMagasinIncompatibleException $exception
        ) {
            if ($connexion->isTransactionActive()) {
                $connexion->rollBack();
            }

            $this->entityManager->clear();

            throw $exception;
        } catch (\Throwable $exception) {
            if ($connexion->isTransactionActive()) {
                $connexion->rollBack();
            }

            $this->entityManager->close();

            throw $exception;
        }
    }

    private function executeCoeur(Commande $commande, ModifierCommandeCommande $donnees, string $utilisateur): ModifierCommandeResultat
    {
        if (!$this->entityManager->getConnection()->isTransactionActive()) {
            throw new \LogicException('ModifierCommandeUseCase::executeCoeur() doit être appelé depuis une transaction déjà ouverte.');
        }

        // Garde-fou AVANT toute écriture : une commande déjà livrée (même
        // partiellement) ne peut plus être modifiée.
        if ('ENREGISTREE' !== $this->etatCommandeCalculateur->etatLivraison($commande)) {
            throw CommandeDejaLivreeException::pourModification();
        }

        $client = $this->resoudreClientObligatoire($donnees->idClient);

        if ([] === $donnees->lignes) {
            throw LigneRequiseException::pourCommande();
        }

        foreach ($donnees->lignes as $ligne) {
            if ((int) $ligne->quantite <= 0) {
                throw QuantiteInvalideException::pourCommande();
            }
        }

        $commun = $donnees->commun ?? false;

        $premiereLigne = $donnees->lignes[0];
        $premierProduit = $this->resoudreProduit($premiereLigne->idProduit);
        $magasin = $premierProduit->getMagasin();

        if (!$magasin instanceof Magasin) {
            throw ProduitMagasinIncompatibleException::produitIntrouvable();
        }

        $identifiantLegacy = IdentifiantLegacyTronque::pour($utilisateur, self::IDENTIFIANT_LEGACY_LONGUEUR_MAX);
        $maintenant = new \DateTimeImmutable();

        $numeroBonCommande = $donnees->numeroBonCommande;
        if (null === $numeroBonCommande || '' === $numeroBonCommande) {
            $numeroBonCommande = $this->generateurNumero->generer($magasin->getIdMagasin() ?? '0', $maintenant);
        }

        $commande->setClient($client);
        $commande->setIdMagasin($magasin->getIdMagasin());
        $commande->setCommun($commun);
        $commande->setDateCommande($donnees->dateCommande);
        $commande->setNumeroBonCommande($numeroBonCommande);
        $commande->setModifiePar($identifiantLegacy);
        $commande->setModifieLe($maintenant);

        // Remplacement intégral des lignes — pas de diff ligne-à-ligne,
        // même simplicité que la recréation d'un BL modifié (CLAUDE.md,
        // « Modification d'un BL validé ») mais sans mouvement de stock à
        // compenser puisqu'aucun BL n'existe encore (garde-fou ci-dessus).
        foreach ($this->ligneCdeRepository->findBy(['commande' => $commande]) as $ligneExistante) {
            $this->entityManager->remove($ligneExistante);
        }
        $this->entityManager->flush();

        $lignesAudit = [];

        foreach ($donnees->lignes as $index => $ligneDonnee) {
            $produit = 0 === $index ? $premierProduit : $this->resoudreProduit($ligneDonnee->idProduit);

            if ($index > 0 && !$commun) {
                $magasinProduit = $produit->getMagasin();
                if (!$magasinProduit instanceof Magasin || $magasinProduit->getIdMagasin() !== $magasin->getIdMagasin()) {
                    throw ProduitMagasinIncompatibleException::pourVente($magasin);
                }
            }

            $ligneCde = new LigneCde();
            $ligneCde->setCommande($commande);
            $ligneCde->setProduit($produit);
            $ligneCde->setReference($produit->getReference());
            $ligneCde->setLibProd($produit->getLibelle());
            $ligneCde->setQuantite((int) $ligneDonnee->quantite);

            $this->entityManager->persist($ligneCde);

            $lignesAudit[(string) $produit->getIdProduit()] = (int) $ligneDonnee->quantite;
        }

        $this->entityManager->flush();

        $this->journaliserModification($commande, $utilisateur, $lignesAudit);

        return new ModifierCommandeResultat($commande);
    }

    private function resoudreClientObligatoire(?string $idClient): Client
    {
        if (null === $idClient || '' === $idClient) {
            throw ClientObligatoireException::pourCommande();
        }

        $client = $this->clientRepository->find($idClient);

        if (!$client instanceof Client) {
            throw ClientObligatoireException::pourCommande();
        }

        return $client;
    }

    private function resoudreProduit(string $idProduit): Produit
    {
        $produit = $this->produitRepository->find($idProduit);

        if (!$produit instanceof Produit) {
            throw ProduitMagasinIncompatibleException::produitIntrouvable();
        }

        return $produit;
    }

    /**
     * @param array<string, int> $lignesAudit
     */
    private function journaliserModification(Commande $commande, string $utilisateur, array $lignesAudit): void
    {
        $entree = $this->auditTrail->construire(
            action: Action::MODIFICATION,
            utilisateur: $utilisateur,
            application: self::APPLICATION,
            entite: 'Commande',
            idEntite: $commande->getIdCommande(),
            numDocument: $commande->getNumeroBonCommande(),
            idMagasin: $commande->getIdMagasin(),
            nouvellesValeurs: [
                'idClient' => $commande->getClient()?->getIdClient(),
                'commun' => $commande->isCommun(),
                'dateCommande' => $commande->getDateCommande()?->format('Y-m-d'),
                'numeroBonCommande' => $commande->getNumeroBonCommande(),
                'lignes' => $lignesAudit,
            ],
        );

        $this->entityManager->persist($entree);
        $this->entityManager->flush();
    }
}
```

- [ ] **Step 4: Run test to verify it passes**

Run: `export PATH="/Applications/MAMP/bin/php/php8.4.17/bin:$PATH" && php -d memory_limit=1G bin/phpunit tests/Integration/ModifierCommandeUseCaseTest.php`
Expected: PASS — 3 tests. Si `testRefuseLaModificationSiUnBonDeLivraisonExisteDeja` échoue à la compilation à cause d'une signature différente pour `ValiderBonLivraisonCommande`/`LigneBonLivraisonCommande`/`ValiderBonLivraisonUseCase::execute()`, corriger les noms de paramètres nommés dans le test pour correspondre aux VRAIES signatures (lues avant d'écrire le test, voir la note du Step 1) — ne jamais deviner une signature.

- [ ] **Step 5: Commit**

```bash
git add src/Application/UseCase/ModifierCommandeUseCase.php tests/Integration/ModifierCommandeUseCaseTest.php
git commit -m "feat(vente): ModifierCommandeUseCase — modification du BC tant qu'aucun BL n'existe"
```

---

## Task 7: Écran de confirmation — nouvelle route + template, redirection de `nouveau()` modifiée

**Files:**
- Modify: `src/Controller/Vente/CommandeController.php`
- Create: `templates/vente/commandes/confirmation.html.twig`
- Modify: `tests/Integration/CommandeControllerTest.php` (corrige les 5 assertions de redirection existantes, ajoute les tests du nouvel écran)
- Modify: `tests/Integration/BonLivraisonControllerTest.php` (corrige 1 assertion de redirection dans le test e2e)

**Interfaces:**
- Consumes: `EtatCommandeCalculateur::etatLivraison(Commande): string` (existant), `CommandeRepository::estVisiblePar(Commande, PerimetreMagasin): bool` (existant), `CommandeRepository::find()` (héritée).
- Produces: nouvelle route `commande_confirmation` (`GET /commandes/{id}/confirmation`).

- [ ] **Step 1: Write the failing tests**

Dans `tests/Integration/CommandeControllerTest.php`, il existe exactement 2 occurrences de `self::assertResponseRedirects('/commandes/nouveau'` (vérifié par grep) — toutes deux après un POST RÉUSSI, aucune autre à corriger. Remplacer chacune par une assertion générique sur le préfixe, puisque l'ID de la commande créée n'est connu qu'après coup.

Ligne dans `testUnMagasinierDuMagasin1PeutCreerUneCommandeSurSonMagasin` :

```php
        self::assertResponseRedirects('/commandes/nouveau');
```

devient :

```php
        self::assertResponseRedirects();
        self::assertMatchesRegularExpression(
            '#^http://localhost/commandes/\d+/confirmation$#',
            (string) $this->client->getResponse()->headers->get('Location'),
        );
```

Ligne dans `testUnMagasinierNonAdminPeutCreerUnDocumentCommunAvecLesDeuxMagasins` :

```php
        self::assertResponseRedirects('/commandes/nouveau', 302, 'Un document commun avec des produits des deux magasins doit réussir (pas de 403).');
```

devient :

```php
        self::assertResponseRedirects();
        self::assertMatchesRegularExpression(
            '#^http://localhost/commandes/\d+/confirmation$#',
            (string) $this->client->getResponse()->headers->get('Location'),
            'Un document commun avec des produits des deux magasins doit réussir (pas de 403).',
        );
```

Ajouter à la fin du fichier, avant la dernière accolade fermante, ces 3 nouveaux tests :

```php
    public function testLecranDeConfirmationAffichesLesTroisActions(): void
    {
        $magasinier = $this->creerUtilisateurJetable('magasinier-confirmation', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $client = $this->creerClientJetable();
        $produit = $this->creerProduitJetable($this->magasin1);

        $crawlerBc = $this->client->request('GET', '/commandes/nouveau');
        $csrfToken = $crawlerBc->filter('input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', '/commandes/nouveau', [
            'id_client' => $client->getIdClient(),
            'commun' => '0',
            'date_commande' => '2026-08-14',
            'numero_bon_commande' => 'BC-CONFIRMATION-ECRAN',
            'lignes' => [0 => ['id_produit' => $produit->getIdProduit(), 'quantite' => '5']],
            '_csrf_token' => $csrfToken,
        ]);

        $idCommande = $this->connection->fetchOne('SELECT IDCommande FROM Commande WHERE NuméroBonCommande = ?', ['BC-CONFIRMATION-ECRAN']);

        $crawlerConfirmation = $this->client->request('GET', sprintf('/commandes/%s/confirmation', $idCommande));

        self::assertResponseIsSuccessful();

        $router = self::getContainer()->get('router');
        self::assertCount(1, $crawlerConfirmation->filter(sprintf('a[href="%s"]', $router->generate('bon_livraison_preparer', ['id' => $idCommande]))));
        self::assertCount(1, $crawlerConfirmation->filter(sprintf('a[href="%s"]', $router->generate('commande_nouveau'))));
        self::assertCount(1, $crawlerConfirmation->filter(sprintf('a[href="%s"]', $router->generate('commande_modifier', ['id' => $idCommande]))));
    }

    public function testLecranDeConfirmationRedirigeVersLaListeSiUnBlExisteDeja(): void
    {
        $magasinier = $this->creerUtilisateurJetable('magasinier-confirmation-livree', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $client = $this->creerClientJetable();
        $produit = $this->creerProduitJetable($this->magasin1);

        $this->connection->executeStatement(
            'INSERT INTO Stock (IDProduit, `QtéEnStock`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `QtéEnStock` = `QtéEnStock` + VALUES(`QtéEnStock`)',
            [$produit->getIdProduit(), 20],
        );

        $crawlerBc = $this->client->request('GET', '/commandes/nouveau');
        $csrfToken = $crawlerBc->filter('input[name="_csrf_token"]')->attr('value');
        $this->client->request('POST', '/commandes/nouveau', [
            'id_client' => $client->getIdClient(),
            'commun' => '0',
            'date_commande' => '2026-08-14',
            'numero_bon_commande' => 'BC-DEJA-LIVREE-CTRL',
            'lignes' => [0 => ['id_produit' => $produit->getIdProduit(), 'quantite' => '5']],
            '_csrf_token' => $csrfToken,
        ]);
        $idCommande = $this->connection->fetchOne('SELECT IDCommande FROM Commande WHERE NuméroBonCommande = ?', ['BC-DEJA-LIVREE-CTRL']);

        $crawlerPreparation = $this->client->request('GET', sprintf('/commandes/%s/preparer-bl', $idCommande));
        $csrfTokenBl = $crawlerPreparation->filter('input[name="_csrf_token"]')->attr('value');
        $this->client->request('POST', sprintf('/commandes/%s/preparer-bl', $idCommande), [
            'num_bon_livraison' => 'BL-DEJA-LIVREE-CTRL',
            'lignes' => [0 => ['id_produit' => (string) $produit->getIdProduit(), 'quantite' => '5']],
            '_csrf_token' => $csrfTokenBl,
        ]);

        $this->client->request('GET', sprintf('/commandes/%s/confirmation', $idCommande));

        self::assertResponseRedirects('/commandes/livrables');
    }

    public function testLecranDeConfirmationEstRefuseHorsPerimetre(): void
    {
        $magasinierM2 = $this->creerUtilisateurJetable('magasinier-confirmation-hp', ['ROLE_MAGASINIER']);
        $magasinierM2->setMagasin($this->magasin2);
        $this->entityManager->flush();

        $client = $this->creerClientJetable();
        $produit = $this->creerProduitJetable($this->magasin1);

        $magasinierM1 = $this->creerUtilisateurJetable('magasinier-confirmation-m1', ['ROLE_MAGASINIER']);
        $magasinierM1->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinierM1);

        $crawlerBc = $this->client->request('GET', '/commandes/nouveau');
        $csrfToken = $crawlerBc->filter('input[name="_csrf_token"]')->attr('value');
        $this->client->request('POST', '/commandes/nouveau', [
            'id_client' => $client->getIdClient(),
            'commun' => '0',
            'date_commande' => '2026-08-14',
            'numero_bon_commande' => 'BC-HORS-PERIMETRE-CONF',
            'lignes' => [0 => ['id_produit' => $produit->getIdProduit(), 'quantite' => '5']],
            '_csrf_token' => $csrfToken,
        ]);
        $idCommande = $this->connection->fetchOne('SELECT IDCommande FROM Commande WHERE NuméroBonCommande = ?', ['BC-HORS-PERIMETRE-CONF']);

        $this->client->loginUser($magasinierM2);
        $this->client->request('GET', sprintf('/commandes/%s/confirmation', $idCommande));

        self::assertResponseStatusCodeSame(404);
    }
```

Dans `tests/Integration/BonLivraisonControllerTest.php`, corriger la ligne (dans `testParcoursNominalCompletDeLaCreationDuBCALaValidationDuBL`) :

```php
        self::assertResponseRedirects('/commandes/nouveau');
```

qui suit `$this->client->request('POST', '/commandes/nouveau', [...]);` (PAS celle qui suit la préparation du BL, qui reste `assertResponseRedirects('/commandes/livrables');` inchangée) par :

```php
        self::assertResponseRedirects();
        self::assertMatchesRegularExpression(
            '#^http://localhost/commandes/\d+/confirmation$#',
            (string) $this->client->getResponse()->headers->get('Location'),
        );
```

- [ ] **Step 2: Run test to verify it fails**

Run: `export PATH="/Applications/MAMP/bin/php/php8.4.17/bin:$PATH" && php -d memory_limit=1G bin/phpunit tests/Integration/CommandeControllerTest.php tests/Integration/BonLivraisonControllerTest.php --filter "confirmation|LecranDeConfirmation|CreationDuBCALaValidationDuBL|CreerUneCommandeSurSonMagasin|CreerUnDocumentCommunAvecLesDeuxMagasins"`
Expected: FAIL — route `commande_confirmation` inexistante (`RouteNotFoundException` sur `$router->generate(...)`, et les 2 assertions de redirection corrigées échouent car la redirection pointe encore vers `/commandes/nouveau`).

- [ ] **Step 3: Write minimal implementation**

Dans `src/Controller/Vente/CommandeController.php` :

1. Ajouter les imports :

```php
use App\Domain\Entity\Commande;
```

2. Dans `nouveau()`, le bloc `try` actuel est :

```php
            if ([] === $erreurs) {
                try {
                    $useCase->execute($commande, $utilisateur->getUserIdentifier());

                    $this->addFlash('success', 'Bon de commande enregistré.');

                    return $this->redirectToRoute('commande_nouveau');
                } catch (
                    ClientObligatoireException|
                    LigneRequiseException|
                    QuantiteInvalideException|
                    ProduitMagasinIncompatibleException $exception
                ) {
                    $erreurs = [$exception->getMessage()];
                }
            }
```

Remplacer ce bloc ENTIER (les 3 lignes entre `try {` et le `} catch` restent la seule partie qui change — capture le retour dans `$resultat` au lieu de l'ignorer, retire le flash devenu redondant puisque l'écran de confirmation affiche directement le récapitulatif, et redirige vers `commande_confirmation` avec l'ID de la commande créée) par :

```php
            if ([] === $erreurs) {
                try {
                    $resultat = $useCase->execute($commande, $utilisateur->getUserIdentifier());

                    return $this->redirectToRoute('commande_confirmation', ['id' => $resultat->commande->getIdCommande()]);
                } catch (
                    ClientObligatoireException|
                    LigneRequiseException|
                    QuantiteInvalideException|
                    ProduitMagasinIncompatibleException $exception
                ) {
                    $erreurs = [$exception->getMessage()];
                }
            }
```

3. Ajouter une nouvelle méthode, après `nouveau()` et avant `listerLivrables()` :

```php
    /**
     * Écran de confirmation après enregistrement d'un BC — docs/superpowers/specs/2026-08-22-confirmation-bl-et-modification-bc-design.md,
     * §2. Propose d'enchaîner directement sur `bon_livraison_preparer`
     * (déjà préempli), de revenir au formulaire vide, ou de modifier le BC
     * qui vient d'être enregistré. Écran de lecture seule, aucune écriture.
     */
    #[Route('/commandes/{id}/confirmation', name: 'commande_confirmation', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function confirmation(
        string $id,
        EtatCommandeCalculateur $etatCommandeCalculateur,
        PerimetreMagasinResolver $perimetreMagasinResolver,
    ): Response {
        $this->denyAccessUnlessGranted(Permission::CREER_COMMANDE);

        $commande = $this->commandeRepository()->find($id);

        if (!$commande instanceof Commande) {
            throw $this->createNotFoundException('Commande introuvable.');
        }

        /** @var User $utilisateur */
        $utilisateur = $this->getUser();
        $perimetre = $perimetreMagasinResolver->pour($utilisateur);

        if (!$this->commandeRepository()->estVisiblePar($commande, $perimetre)) {
            throw $this->createNotFoundException('Commande introuvable.');
        }

        if ('ENREGISTREE' !== $etatCommandeCalculateur->etatLivraison($commande)) {
            $this->addFlash('info', 'Cette commande a déjà été livrée.');

            return $this->redirectToRoute('commande_livrables');
        }

        return $this->render('vente/commandes/confirmation.html.twig', [
            'commande' => $commande,
            'lignes' => $this->ligneCdeRepository()->findBy(['commande' => $commande]),
        ]);
    }
```

4. `$this->commandeRepository()`/`$this->ligneCdeRepository()` n'existent pas encore comme méthodes privées — ajoute-les comme injections de méthode normales (Symfony injecte automatiquement les paramètres typés dans une action de contrôleur) : remplace les DEUX appels `$this->commandeRepository()`/`$this->ligneCdeRepository()` ci-dessus par des paramètres de la méthode `confirmation()` :

```php
    #[Route('/commandes/{id}/confirmation', name: 'commande_confirmation', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function confirmation(
        string $id,
        CommandeRepository $commandeRepository,
        LigneCdeRepository $ligneCdeRepository,
        EtatCommandeCalculateur $etatCommandeCalculateur,
        PerimetreMagasinResolver $perimetreMagasinResolver,
    ): Response {
        $this->denyAccessUnlessGranted(Permission::CREER_COMMANDE);

        $commande = $commandeRepository->find($id);

        if (!$commande instanceof Commande) {
            throw $this->createNotFoundException('Commande introuvable.');
        }

        /** @var User $utilisateur */
        $utilisateur = $this->getUser();
        $perimetre = $perimetreMagasinResolver->pour($utilisateur);

        if (!$commandeRepository->estVisiblePar($commande, $perimetre)) {
            throw $this->createNotFoundException('Commande introuvable.');
        }

        if ('ENREGISTREE' !== $etatCommandeCalculateur->etatLivraison($commande)) {
            $this->addFlash('info', 'Cette commande a déjà été livrée.');

            return $this->redirectToRoute('commande_livrables');
        }

        return $this->render('vente/commandes/confirmation.html.twig', [
            'commande' => $commande,
            'lignes' => $ligneCdeRepository->findBy(['commande' => $commande]),
        ]);
    }
```

Et ajoute les imports correspondants en tête de fichier :

```php
use App\Infrastructure\Repository\CommandeRepository;
use App\Infrastructure\Repository\LigneCdeRepository;
```

Créer `templates/vente/commandes/confirmation.html.twig` :

```twig
{% extends 'base.html.twig' %}

{% block title %}Bon de commande enregistré{% endblock %}

{% block body %}
    <h1>Bon de commande enregistré</h1>

    <p>
        N° <strong>{{ commande.numeroBonCommande }}</strong> —
        client : <strong>{{ commande.client ? commande.client.nom : '—' }}</strong> —
        date : <strong>{{ commande.dateCommande ? commande.dateCommande|date('d/m/Y') : '—' }}</strong>
    </p>

    <table class="table">
        <thead>
            <tr>
                <th>Produit</th>
                <th>Quantité</th>
            </tr>
        </thead>
        <tbody>
            {% for ligne in lignes %}
                <tr>
                    <td>{{ ligne.reference }} — {{ ligne.libProd }}</td>
                    <td>{{ ligne.quantite }}</td>
                </tr>
            {% endfor %}
        </tbody>
    </table>

    <p>Voulez-vous enregistrer le Bon de Livraison maintenant ?</p>

    <a class="btn btn-primary" href="{{ path('bon_livraison_preparer', { id: commande.idCommande }) }}">Oui, livrer maintenant</a>
    <a class="btn btn-secondary" href="{{ path('commande_nouveau') }}">Non, plus tard</a>
    <a class="btn btn-secondary" href="{{ path('commande_modifier', { id: commande.idCommande }) }}">Modifier</a>
{% endblock %}
```

- [ ] **Step 4: Run test to verify it passes**

Run: `export PATH="/Applications/MAMP/bin/php/php8.4.17/bin:$PATH" && php -d memory_limit=1G bin/phpunit tests/Integration/CommandeControllerTest.php tests/Integration/BonLivraisonControllerTest.php`
Expected: FAIL uniquement sur les tests référençant `commande_modifier` (route pas encore créée, Task 8) — tous les AUTRES tests de ces deux fichiers doivent PASSER. Si `testLecranDeConfirmationAffichesLesTroisActions` échoue à cause de `commande_modifier`, c'est attendu à ce stade — le corriger en Task 8, pas ici.

- [ ] **Step 5: Commit**

```bash
git add src/Controller/Vente/CommandeController.php templates/vente/commandes/confirmation.html.twig tests/Integration/CommandeControllerTest.php tests/Integration/BonLivraisonControllerTest.php
git commit -m "feat(vente): écran de confirmation après enregistrement du BC"
```

---

## Task 8: Route et écran de modification du BC

**Files:**
- Modify: `src/Controller/Vente/CommandeController.php`
- Modify: `templates/vente/commandes/formulaire.html.twig`
- Modify: `tests/Integration/CommandeControllerTest.php`

**Interfaces:**
- Consumes: `ModifierCommandeUseCase::execute()` (Task 6), `ModifierCommandeCommande` (Task 5), `CommandeDejaLivreeException` (Task 4).
- Produces: nouvelle route `commande_modifier` (`GET|POST /commandes/{id}/modifier`) — comble la dernière référence manquante utilisée par Task 7 (`commande_modifier` dans le template de confirmation et le test `testLecranDeConfirmationAffichesLesTroisActions`).

- [ ] **Step 1: Write the failing tests**

Ajouter à `tests/Integration/CommandeControllerTest.php` :

```php
    public function testModifierPreremplitLeFormulaireAvecLesValeursActuelles(): void
    {
        $magasinier = $this->creerUtilisateurJetable('magasinier-modifier-get', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $client = $this->creerClientJetable();
        $produit = $this->creerProduitJetable($this->magasin1);

        $crawlerBc = $this->client->request('GET', '/commandes/nouveau');
        $csrfToken = $crawlerBc->filter('input[name="_csrf_token"]')->attr('value');
        $this->client->request('POST', '/commandes/nouveau', [
            'id_client' => $client->getIdClient(),
            'commun' => '0',
            'date_commande' => '2026-08-14',
            'numero_bon_commande' => 'BC-A-MODIFIER-GET',
            'lignes' => [0 => ['id_produit' => $produit->getIdProduit(), 'quantite' => '6']],
            '_csrf_token' => $csrfToken,
        ]);
        $idCommande = $this->connection->fetchOne('SELECT IDCommande FROM Commande WHERE NuméroBonCommande = ?', ['BC-A-MODIFIER-GET']);

        $crawlerModifier = $this->client->request('GET', sprintf('/commandes/%s/modifier', $idCommande));

        self::assertResponseIsSuccessful();
        self::assertSame('BC-A-MODIFIER-GET', $crawlerModifier->filter('#inputNumeroBonCommande')->attr('value'));
        self::assertSame('2026-08-14', $crawlerModifier->filter('#inputDateCommande')->attr('value'));
    }

    public function testModifierEnregistreLesNouvellesValeursEtRedirigeVersLaConfirmation(): void
    {
        $magasinier = $this->creerUtilisateurJetable('magasinier-modifier-post', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $client = $this->creerClientJetable();
        $produitInitial = $this->creerProduitJetable($this->magasin1);
        $produitRemplacant = $this->creerProduitJetable($this->magasin1);

        $crawlerBc = $this->client->request('GET', '/commandes/nouveau');
        $csrfToken = $crawlerBc->filter('input[name="_csrf_token"]')->attr('value');
        $this->client->request('POST', '/commandes/nouveau', [
            'id_client' => $client->getIdClient(),
            'commun' => '0',
            'date_commande' => '2026-08-14',
            'numero_bon_commande' => 'BC-A-MODIFIER-POST',
            'lignes' => [0 => ['id_produit' => $produitInitial->getIdProduit(), 'quantite' => '6']],
            '_csrf_token' => $csrfToken,
        ]);
        $idCommande = $this->connection->fetchOne('SELECT IDCommande FROM Commande WHERE NuméroBonCommande = ?', ['BC-A-MODIFIER-POST']);

        $crawlerModifier = $this->client->request('GET', sprintf('/commandes/%s/modifier', $idCommande));
        $csrfTokenModifier = $crawlerModifier->filter('input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', sprintf('/commandes/%s/modifier', $idCommande), [
            'id_client' => $client->getIdClient(),
            'commun' => '0',
            'date_commande' => '2026-08-20',
            'numero_bon_commande' => 'BC-MODIFIEE-POST',
            'lignes' => [0 => ['id_produit' => $produitRemplacant->getIdProduit(), 'quantite' => '11']],
            '_csrf_token' => $csrfTokenModifier,
        ]);

        self::assertResponseRedirects(sprintf('/commandes/%s/confirmation', $idCommande));

        $commandeApres = $this->connection->fetchAssociative('SELECT * FROM Commande WHERE IDCommande = ?', [$idCommande]);
        self::assertSame('BC-MODIFIEE-POST', $commandeApres['NuméroBonCommande']);
        self::assertSame('2026-08-20', substr((string) $commandeApres['DateCommande'], 0, 10));

        $lignes = $this->connection->fetchAllAssociative('SELECT IDProduit FROM LigneCde WHERE IDCommande = ?', [$idCommande]);
        self::assertCount(1, $lignes);
        self::assertSame($produitRemplacant->getIdProduit(), (string) $lignes[0]['IDProduit']);
    }

    public function testModifierEstRefuseeSiUnBonDeLivraisonExisteDeja(): void
    {
        $magasinier = $this->creerUtilisateurJetable('magasinier-modifier-refus', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $client = $this->creerClientJetable();
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->connection->executeStatement(
            'INSERT INTO Stock (IDProduit, `QtéEnStock`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `QtéEnStock` = `QtéEnStock` + VALUES(`QtéEnStock`)',
            [$produit->getIdProduit(), 20],
        );

        $crawlerBc = $this->client->request('GET', '/commandes/nouveau');
        $csrfToken = $crawlerBc->filter('input[name="_csrf_token"]')->attr('value');
        $this->client->request('POST', '/commandes/nouveau', [
            'id_client' => $client->getIdClient(),
            'commun' => '0',
            'date_commande' => '2026-08-14',
            'numero_bon_commande' => 'BC-MODIF-REFUS-CTRL',
            'lignes' => [0 => ['id_produit' => $produit->getIdProduit(), 'quantite' => '5']],
            '_csrf_token' => $csrfToken,
        ]);
        $idCommande = $this->connection->fetchOne('SELECT IDCommande FROM Commande WHERE NuméroBonCommande = ?', ['BC-MODIF-REFUS-CTRL']);

        $crawlerPreparation = $this->client->request('GET', sprintf('/commandes/%s/preparer-bl', $idCommande));
        $csrfTokenBl = $crawlerPreparation->filter('input[name="_csrf_token"]')->attr('value');
        $this->client->request('POST', sprintf('/commandes/%s/preparer-bl', $idCommande), [
            'num_bon_livraison' => 'BL-MODIF-REFUS-CTRL',
            'lignes' => [0 => ['id_produit' => (string) $produit->getIdProduit(), 'quantite' => '5']],
            '_csrf_token' => $csrfTokenBl,
        ]);

        $crawlerModifier = $this->client->request('GET', sprintf('/commandes/%s/modifier', $idCommande));
        $csrfTokenModifier = $crawlerModifier->filter('input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', sprintf('/commandes/%s/modifier', $idCommande), [
            'id_client' => $client->getIdClient(),
            'commun' => '0',
            'date_commande' => '2026-08-14',
            'numero_bon_commande' => 'BC-TENTATIVE-REFUS',
            'lignes' => [0 => ['id_produit' => $produit->getIdProduit(), 'quantite' => '3']],
            '_csrf_token' => $csrfTokenModifier,
        ]);

        self::assertResponseIsSuccessful('Le formulaire doit être réaffiché (200) avec un message d\'erreur, pas une redirection.');
        self::assertStringContainsString('déjà été livrée', $crawlerModifier->filter('body')->text());
    }

    public function testModifierEstRefuseeHorsPerimetre(): void
    {
        $magasinierM1 = $this->creerUtilisateurJetable('magasinier-modifier-hp-m1', ['ROLE_MAGASINIER']);
        $magasinierM1->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinierM1);

        $client = $this->creerClientJetable();
        $produit = $this->creerProduitJetable($this->magasin1);
        $crawlerBc = $this->client->request('GET', '/commandes/nouveau');
        $csrfToken = $crawlerBc->filter('input[name="_csrf_token"]')->attr('value');
        $this->client->request('POST', '/commandes/nouveau', [
            'id_client' => $client->getIdClient(),
            'commun' => '0',
            'date_commande' => '2026-08-14',
            'numero_bon_commande' => 'BC-MODIF-HP',
            'lignes' => [0 => ['id_produit' => $produit->getIdProduit(), 'quantite' => '5']],
            '_csrf_token' => $csrfToken,
        ]);
        $idCommande = $this->connection->fetchOne('SELECT IDCommande FROM Commande WHERE NuméroBonCommande = ?', ['BC-MODIF-HP']);

        $magasinierM2 = $this->creerUtilisateurJetable('magasinier-modifier-hp-m2', ['ROLE_MAGASINIER']);
        $magasinierM2->setMagasin($this->magasin2);
        $this->entityManager->flush();
        $this->client->loginUser($magasinierM2);

        $this->client->request('GET', sprintf('/commandes/%s/modifier', $idCommande));

        self::assertResponseStatusCodeSame(404);
    }
```

- [ ] **Step 2: Run test to verify it fails**

Run: `export PATH="/Applications/MAMP/bin/php/php8.4.17/bin:$PATH" && php -d memory_limit=1G bin/phpunit tests/Integration/CommandeControllerTest.php --filter Modifier`
Expected: FAIL — route `commande_modifier` inexistante (`No route found`).

- [ ] **Step 3: Write minimal implementation**

Dans `templates/vente/commandes/formulaire.html.twig`, appliquer ces changements :

1. Titre/H1 conditionnels — remplacer :

```twig
{% block title %}Nouveau bon de commande{% endblock %}
```

par :

```twig
{% block title %}{{ commandeExistante ? 'Modifier le bon de commande' : 'Nouveau bon de commande' }}{% endblock %}
```

et :

```twig
    <h1>Nouveau bon de commande</h1>
```

par :

```twig
    <h1>{{ commandeExistante ? 'Modifier le bon de commande' : 'Nouveau bon de commande' }}</h1>
```

2. Case "commun" — remplacer :

```twig
            <input type="checkbox" name="commun" id="checkboxCommun" value="1" {{ communSelectionne ? 'checked' : '' }}>
```

(inchangé — `communSelectionne` reste calculé par le contrôleur pour les deux modes, voir Step 3 du contrôleur ci-dessous)

3. Client sélectionné — remplacer :

```twig
                <option value="{{ client.idClient }}" {{ commande and commande.idClient == client.idClient ? 'selected' : '' }}>{{ client.nom }}</option>
```

par :

```twig
                {% set idClientSelectionne = commande ? commande.idClient : (commandeExistante and commandeExistante.client ? commandeExistante.client.idClient : null) %}
                <option value="{{ client.idClient }}" {{ idClientSelectionne == client.idClient ? 'selected' : '' }}>{{ client.nom }}</option>
```

4. Date — remplacer :

```twig
        <input type="date" name="date_commande" id="inputDateCommande" class="form-control" value="{{ commande and commande.dateCommande ? commande.dateCommande|date('Y-m-d') : '' }}" required>
```

par :

```twig
        <input type="date" name="date_commande" id="inputDateCommande" class="form-control" value="{{ commande and commande.dateCommande ? commande.dateCommande|date('Y-m-d') : (commandeExistante and commandeExistante.dateCommande ? commandeExistante.dateCommande|date('Y-m-d') : '') }}" required>
```

5. Numéro de BC — devient facultatif (retire `required`, met à jour le label et le préremplissage) — remplacer :

```twig
        <label for="inputNumeroBonCommande">N° de bon de commande (celui du client)</label>
        <input type="text" name="numero_bon_commande" id="inputNumeroBonCommande" class="form-control" maxlength="50" value="{{ commande ? commande.numeroBonCommande : '' }}" required>
```

par :

```twig
        <label for="inputNumeroBonCommande">N° de bon de commande (celui du client — laisser vide pour générer automatiquement)</label>
        <input type="text" name="numero_bon_commande" id="inputNumeroBonCommande" class="form-control" maxlength="50" value="{{ commande ? commande.numeroBonCommande : (commandeExistante ? commandeExistante.numeroBonCommande : '') }}">
```

6. Lignes produit/quantité — remplacer la boucle :

```twig
                {% for i in 0..(nombreLignes - 1) %}
                    <tr>
                        <td>
                            <select name="lignes[{{ i }}][id_produit]" class="form-control selectProduit">
                                <option value="">—</option>
                                {% for produit in produits %}
                                    <option value="{{ produit.idProduit }}" data-magasin="{{ produit.magasin ? produit.magasin.idMagasin : '' }}">{{ produit.reference }} — {{ produit.libelle }}</option>
                                {% endfor %}
                            </select>
                        </td>
                        <td>
                            <input type="number" min="1" step="1" name="lignes[{{ i }}][quantite]" class="form-control">
                        </td>
                    </tr>
                {% endfor %}
```

par :

```twig
                {% for i in 0..(nombreLignes - 1) %}
                    {% set ligneExistante = lignesExistantes[i] is defined ? lignesExistantes[i] : null %}
                    <tr>
                        <td>
                            <select name="lignes[{{ i }}][id_produit]" class="form-control selectProduit">
                                <option value="">—</option>
                                {% for produit in produits %}
                                    <option value="{{ produit.idProduit }}" data-magasin="{{ produit.magasin ? produit.magasin.idMagasin : '' }}" {{ ligneExistante and ligneExistante.produit and ligneExistante.produit.idProduit == produit.idProduit ? 'selected' : '' }}>{{ produit.reference }} — {{ produit.libelle }}</option>
                                {% endfor %}
                            </select>
                        </td>
                        <td>
                            <input type="number" min="1" step="1" name="lignes[{{ i }}][quantite]" class="form-control" value="{{ ligneExistante ? ligneExistante.quantite : '' }}">
                        </td>
                    </tr>
                {% endfor %}
```

7. Jeton CSRF et bouton — remplacer :

```twig
        <input type="hidden" name="_csrf_token" value="{{ csrf_token('submit') }}">

        <button class="btn btn-primary" type="submit">Enregistrer</button>
```

par :

```twig
        <input type="hidden" name="_csrf_token" value="{{ csrf_token(commandeExistante ? ('commande-modifier-' ~ commandeExistante.idCommande) : 'submit') }}">

        <button class="btn btn-primary" type="submit">{{ commandeExistante ? 'Enregistrer les modifications' : 'Enregistrer' }}</button>
```

Dans `src/Controller/Vente/CommandeController.php` :

1. Dans `nouveau()`, la vue rendue doit maintenant recevoir `commandeExistante: null` et `lignesExistantes: []` (le template utilise ces deux variables) — modifier le `return $this->render(...)` final de `nouveau()` :

```php
        return $this->render('vente/commandes/formulaire.html.twig', [
            'commande' => $commande,
            'commandeExistante' => null,
            'lignesExistantes' => [],
            'erreurs' => $erreurs,
            'clients' => $clientRepository->findBy([], ['nom' => 'ASC']),
            'produits' => $this->produitsSelectionnables($produitRepository),
            'communSelectionne' => $communSelectionne,
            'estAdministrateur' => $perimetre->estAdministrateur,
            'magasinsVisibles' => $perimetre->idsMagasinsVisibles,
            'nombreLignes' => self::NOMBRE_LIGNES_FORMULAIRE,
        ]);
```

2. Ajouter les imports :

```php
use App\Application\Command\ModifierCommandeCommande;
use App\Application\UseCase\ModifierCommandeUseCase;
use App\Domain\Exception\CommandeDejaLivreeException;
```

3. Ajouter une nouvelle méthode, après `confirmation()` et avant `listerLivrables()` :

```php
    /**
     * Modification d'un BC tant qu'aucun BL n'y est associé — docs/superpowers/specs/2026-08-22-confirmation-bl-et-modification-bc-design.md,
     * §3. Réutilise le même template que la création (`formulaire.html.twig`),
     * préempli avec les valeurs actuelles. Même patron de garde d'accès que
     * `confirmation()` (404 hors périmètre) ; le garde-fou d'ÉTAT (commande
     * déjà livrée) est en revanche levé par `ModifierCommandeUseCase`
     * (CommandeDejaLivreeException) et affiché comme une erreur de
     * formulaire — même patron que `AnnulationEntreeImpossibleException`
     * dans `EntreeStockController::modifier()`.
     */
    #[Route('/commandes/{id}/modifier', name: 'commande_modifier', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function modifier(
        string $id,
        Request $request,
        ValidatorInterface $validator,
        ModifierCommandeUseCase $useCase,
        CommandeRepository $commandeRepository,
        LigneCdeRepository $ligneCdeRepository,
        ClientRepository $clientRepository,
        ProduitRepository $produitRepository,
        PerimetreMagasinResolver $perimetreMagasinResolver,
    ): Response {
        $this->denyAccessUnlessGranted(Permission::CREER_COMMANDE);

        $commandeExistante = $commandeRepository->find($id);

        if (!$commandeExistante instanceof Commande) {
            throw $this->createNotFoundException('Commande introuvable.');
        }

        /** @var User $utilisateur */
        $utilisateur = $this->getUser();
        $perimetre = $perimetreMagasinResolver->pour($utilisateur);

        if (!$commandeRepository->estVisiblePar($commandeExistante, $perimetre)) {
            throw $this->createNotFoundException('Commande introuvable.');
        }

        $erreurs = [];
        $commande = null;

        $communSelectionne = $request->isMethod('POST')
            ? '1' === (string) $request->request->get('commun', '')
            : true === $commandeExistante->isCommun();

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('commande-modifier-'.$id, (string) $request->request->get('_csrf_token'))) {
                throw $this->createAccessDeniedException('Jeton CSRF invalide.');
            }

            $lignes = $this->extraireLignes($request);
            $commun = $communSelectionne;

            if (!$perimetre->estAdministrateur && !$commun) {
                foreach ($lignes as $ligne) {
                    $produit = $produitRepository->find($ligne->idProduit);

                    if ($produit instanceof Produit
                        && null !== $produit->getMagasin()
                        && !$perimetre->peutVoirMagasin((string) $produit->getMagasin()->getIdMagasin())
                    ) {
                        throw $this->createAccessDeniedException('Produit hors périmètre.');
                    }
                }
            }

            $commande = new ModifierCommandeCommande(
                idCommande: $id,
                idClient: $this->valeurOuNull($request, 'id_client'),
                commun: $commun,
                dateCommande: $this->dateOuNull($request, 'date_commande'),
                numeroBonCommande: $this->valeurOuNull($request, 'numero_bon_commande'),
                lignes: $lignes,
            );

            $erreurs = $this->extraireMessages($validator->validate($commande));

            if ([] === $erreurs) {
                try {
                    $resultat = $useCase->execute($commandeExistante, $commande, $utilisateur->getUserIdentifier());

                    return $this->redirectToRoute('commande_confirmation', ['id' => $resultat->commande->getIdCommande()]);
                } catch (
                    CommandeDejaLivreeException|
                    ClientObligatoireException|
                    LigneRequiseException|
                    QuantiteInvalideException|
                    ProduitMagasinIncompatibleException $exception
                ) {
                    $erreurs = [$exception->getMessage()];
                    // Même patron que EntreeStockController::modifier() : la
                    // transaction a été annulée, on recharge l'état RÉEL
                    // avant de réafficher (le formulaire doit refléter la
                    // base, pas la tentative refusée).
                    $commandeExistante = $commandeRepository->find($id);

                    if (!$commandeExistante instanceof Commande) {
                        throw $this->createNotFoundException('Commande introuvable.');
                    }
                }
            }
        }

        $lignesExistantes = $ligneCdeRepository->findBy(['commande' => $commandeExistante]);

        return $this->render('vente/commandes/formulaire.html.twig', [
            'commande' => $commande,
            'commandeExistante' => $commandeExistante,
            'lignesExistantes' => $lignesExistantes,
            'erreurs' => $erreurs,
            'clients' => $clientRepository->findBy([], ['nom' => 'ASC']),
            'produits' => $this->produitsSelectionnables($produitRepository),
            'communSelectionne' => $communSelectionne,
            'estAdministrateur' => $perimetre->estAdministrateur,
            'magasinsVisibles' => $perimetre->idsMagasinsVisibles,
            'nombreLignes' => max(self::NOMBRE_LIGNES_FORMULAIRE, count($lignesExistantes)),
        ]);
    }
```

- [ ] **Step 4: Run test to verify it passes**

Run: `export PATH="/Applications/MAMP/bin/php/php8.4.17/bin:$PATH" && php -d memory_limit=1G bin/phpunit tests/Integration/CommandeControllerTest.php tests/Integration/BonLivraisonControllerTest.php`
Expected: PASS — tous les tests des deux fichiers, y compris ceux de Task 7 qui référençaient `commande_modifier`.

- [ ] **Step 5: Run the FULL suite**

Run: `export PATH="/Applications/MAMP/bin/php/php8.4.17/bin:$PATH" && php -d memory_limit=1G bin/phpunit`
Expected: PASS intégral, aucune régression sur les autres modules (M1-M8). Lancer de manière SYNCHRONE dans le même tour d'outils, aucune notification d'arrière-plan n'existe dans cet environnement — si la commande dépasse le timeout par défaut, la relancer en arrière-plan et ATTENDRE explicitement son retour avant de committer.

- [ ] **Step 6: Commit**

```bash
git add src/Controller/Vente/CommandeController.php templates/vente/commandes/formulaire.html.twig tests/Integration/CommandeControllerTest.php
git commit -m "feat(vente): modification du bon de commande tant qu'aucun BL n'existe"
```

---

## Task 9: Documentation

**Files:**
- Modify: `docs/Lot2/05_SFD_Specifications_Fonctionnelles.md`
- Modify: `docs/Lot2/07_Matrice_Regles_Metier.md`
- Modify: `docs/Lot1/02_Dictionnaire_Donnees.md`
- Create: `docs/00_REVISION_v2.3_Confirmation_Livraison_Et_Modification_BC.md`

Pas de test automatisé pour cette tâche (documentation pure) — vérifier à l'œil que chaque fichier modifié reste cohérent avec le reste du document (même style Markdown, mêmes conventions de tableau).

- [ ] **Step 1: Mettre à jour `docs/Lot2/05_SFD_Specifications_Fonctionnelles.md`**

Dans la section `### UC-M4-01`, remplacer l'étape 3 actuelle :

```
3. Enregistrement du BC → audit `CREATION`.
```

par :

```
3. Enregistrement du BC → audit `CREATION`. Le numéro de bon de commande est FACULTATIF : laissé vide, il est auto-généré (`BC-{IDMagasin}-{année}-{mois}-{séquence}`). Le système demande alors : « Voulez-vous enregistrer le Bon de Livraison maintenant ? » — Oui enchaîne directement sur l'étape 4 (préparation du BL), Non revient au formulaire vide (la commande reste accessible plus tard via la liste des commandes non soldées, alternatif A1). Un troisième choix, « Modifier », permet de corriger le BC qui vient d'être enregistré (voir UC-M4-01bis).
```

Après le paragraphe `**Exceptions :**` de UC-M4-01 (avant `### UC-M4-02`), ajouter un nouveau cas d'usage :

```markdown
### UC-M4-01bis — Modification d'un bon de commande non livré

**Acteur :** magasinier ou administrateur (même permission que la création) · **Précondition :** aucun bon de livraison associé à ce BC.

**Scénario nominal :**
1. Depuis l'écran de confirmation (UC-M4-01, étape 3) ou plus tard, ouverture du formulaire de modification, préempli avec les valeurs actuelles.
2. Modification de n'importe quel champ : client, date, numéro de BC (y compris le vider pour le régénérer), lignes produit/quantité (remplacement intégral, pas une fusion).
3. Enregistrement → mise à jour EN PLACE de la commande existante (même IDCommande) et de ses lignes, audit `MODIFICATION`. Aucun mouvement de stock (une commande ne touche jamais le stock, CLAUDE.md).
4. Retour à l'écran de confirmation (étape 3 de UC-M4-01) avec les nouvelles valeurs.

**Exceptions :** E1 — un bon de livraison existe déjà (même partiel) pour cette commande : modification refusée, message « Cette commande a déjà été livrée, elle ne peut plus être modifiée. » E2/E3 — mêmes règles RG-VTE-01/02/04 que la création (UC-M4-01).
```

- [ ] **Step 2: Mettre à jour `docs/Lot2/07_Matrice_Regles_Metier.md`**

Le numéro `RG-VTE` le plus élevé actuellement dans le fichier est `RG-VTE-33` (vérifié par grep) — ajouter une nouvelle ligne `RG-VTE-34` à la suite du dernier `RG-VTE-*` du tableau de la section Ventes, dans le même format que les lignes existantes (colonnes : `#`, `Règle`, criticité, `Contrôle`, `Comportement/message`, `Effet`, `Référence`) :

```
| RG-VTE-34 | Un bon de commande (Cas 1) est modifiable intégralement tant qu'aucun bon de livraison n'y est associé | ⛔ | `EtatCommandeCalculateur::etatLivraison() === 'ENREGISTREE'` | « Cette commande a déjà été livrée, elle ne peut plus être modifiée. » | Refus, rien n'est écrit | UC-M4-01bis |
```

Puis mettre à jour le tableau de synthèse (section `## 8. SYNTHÈSE`, ligne ~166-175) — la nouvelle règle est bloquante (⛔) et de catégorie Ventes (VTE). Remplacer :

```
| Ventes (VTE) | 17 | 1 | 8 | 26 |
```

par :

```
| Ventes (VTE) | 18 | 1 | 8 | 27 |
```

et remplacer la ligne Total :

```
| **Total** | **70** | **3** | **21** | **94** |
```

par :

```
| **Total** | **71** | **3** | **21** | **95** |
```

- [ ] **Step 3: Mettre à jour `docs/Lot1/02_Dictionnaire_Donnees.md`**

Ligne 27 actuelle :

```
| NuméroBonCommande | VARCHAR(50) ∅ | N° du BC. Provisoire `BC-{date}-BL-{numBL}` si auto-généré, remplacé par le vrai n° client à la **régularisation** (Cas 2) |
```

Remplacer par :

```
| NuméroBonCommande | VARCHAR(50) ∅ | N° du BC. Provisoire `BC-{date}-BL-{numBL}` si auto-généré (Cas 2), remplacé par le vrai n° client à la **régularisation**. Pour le Cas 1 (`ALC`), facultatif — auto-généré au format `BC-{IDMagasin}-{année}-{mois}-{séquence}` si laissé vide à la création ou à la modification |
```

- [ ] **Step 4: Créer `docs/00_REVISION_v2.3_Confirmation_Livraison_Et_Modification_BC.md`**

```markdown
# RÉVISION 2.3 — CONFIRMATION DE LIVRAISON IMMÉDIATE ET MODIFICATION DU BC (CAS 1)

**Projet SKH** · 22/08/2026 · Complément à l'avenant v2

---

## 1. Décision — enchaîner sur la livraison, corriger une erreur, numéro facultatif

**Constat initial.** Le Cas 1 (UC-M4-01) s'arrêtait, une fois le BC enregistré, sur un simple retour au formulaire vide — l'alternative A1 (livraison différée) restait possible mais uniquement via un aller-retour par la liste des commandes non soldées. Aucune fonctionnalité de modification du BC n'existait. Le numéro de bon de commande était obligatoire.

**Décisions retenues, actées avec le porteur de projet :**
1. Après l'enregistrement du BC, un écran de confirmation propose d'enchaîner directement sur la préparation du BL (déjà préemplie), de revenir au formulaire vide, ou de modifier le BC qui vient d'être enregistré.
2. Un bon de commande (Cas 1) est désormais modifiable intégralement (client, date, numéro, lignes) tant qu'aucun bon de livraison n'y est associé. Simple mise à jour en place — une commande ne touche jamais le stock, aucun mécanisme de compensation n'est nécessaire.
3. Le numéro de bon de commande devient facultatif. Laissé vide (à la création comme à la modification), il est auto-généré au format `BC-{IDMagasin}-{année}-{mois}-{séquence}`, séquence remise à zéro chaque mois par magasin.

**Ce qui ne change pas.** Les règles RG-VTE-01/02/04 (client obligatoire, quantité > 0, cohérence produit/magasin), le mécanisme de préparation/validation du BL (`bon_livraison_preparer`), et tous les autres cas de vente (Cas 2/3).

---

## 2. Documents et code mis à jour

| Fichier | Modification |
|---|---|
| **05 — SFD** (`docs/Lot2/05_SFD_Specifications_Fonctionnelles.md`) | UC-M4-01 étape 3 enrichie (question de confirmation, numéro facultatif) ; nouveau UC-M4-01bis (modification) |
| **07 — Matrice des règles** | Nouvelle règle : BC modifiable tant qu'aucun BL n'existe |
| **02 — Dictionnaire** | `NuméroBonCommande` : format d'auto-génération du Cas 1 documenté |
| **`src/Domain/Service/GenerateurNumeroBonCommandeCas1.php`** | Nouveau service, numérotation auto du Cas 1 |
| **`src/Infrastructure/Repository/CommandeRepository.php`** | `compterPourMagasinEtMois()` |
| **`src/Application/Command/CreerCommandeCommande.php`** | `numeroBonCommande` devient facultatif |
| **`src/Application/UseCase/CreerCommandeUseCase.php`** | Auto-génération si numéro vide |
| **`src/Domain/Exception/CommandeDejaLivreeException.php`** | Nouveau garde-fou de modification |
| **`src/Application/Command/ModifierCommandeCommande.php`**, **`src/Application/Result/ModifierCommandeResultat.php`** | Nouveaux DTO/résultat |
| **`src/Application/UseCase/ModifierCommandeUseCase.php`** | Nouveau use case |
| **`src/Controller/Vente/CommandeController.php`** | Redirection de succès changée (`commande_confirmation`) ; nouvelles actions `confirmation()`/`modifier()` |
| **`templates/vente/commandes/confirmation.html.twig`** | Nouveau |
| **`templates/vente/commandes/formulaire.html.twig`** | Réutilisé pour la modification (préremplissage), numéro non obligatoire |

---

## 3. Questions ouvertes

Aucune nouvelle question ouverte par cette révision. Ne bloque pas la suite du développement.
```

- [ ] **Step 5: Commit**

```bash
git add docs/Lot2/05_SFD_Specifications_Fonctionnelles.md docs/Lot2/07_Matrice_Regles_Metier.md docs/Lot1/02_Dictionnaire_Donnees.md docs/00_REVISION_v2.3_Confirmation_Livraison_Et_Modification_BC.md
git commit -m "docs: révision v2.3 — confirmation de livraison immédiate et modification du BC"
```

---

## Final Verification

- [ ] Run the full suite one last time: `export PATH="/Applications/MAMP/bin/php/php8.4.17/bin:$PATH" && php -d memory_limit=1G bin/phpunit` — expect 100% green, no new failures.
- [ ] Run `php bin/console lint:twig templates` — expect clean.
- [ ] Run `grep -n "EntityManagerInterface\|->flush(" src/Controller/Vente/CommandeController.php` — expect NO output (AR-01/AR-02).
- [ ] Manually verify in the browser (throwaway admin/magasinier accounts, deleted after use — established pattern this session): create a BC with an empty numero, confirm the auto-generated format, click "Oui" and confirm it lands on the prefilled BL screen, create another BC and click "Modifier", change the lines, confirm it lands back on confirmation with the new values, then try to modify a BC that already has a BL and confirm the refusal message appears.
