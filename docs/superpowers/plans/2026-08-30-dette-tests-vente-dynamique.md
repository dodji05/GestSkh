# Dette de tests — formulaire de vente dynamique + liste BC Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Combler les 7 points de dette de tests (sur 8) listés dans
`docs/superpowers/dette-tests-formulaire-vente-dynamique.md`, dans l'ordre de priorité déjà établi — le point
8 (outillage de test JS) est explicitement HORS PÉRIMÈTRE de ce plan (décision du porteur de projet,
2026-08-30 : laissé de côté pour l'instant).

**Architecture:** Chaque tâche est un test ou un correctif ciblé sur du code déjà en production — aucune
nouvelle architecture. Tâche 1 introduit une nouvelle commande console `app:test-support:*` (même patron que
`TestSupportEnregistrerMouvementCommand`, déjà en place pour `GestionnaireStockConcurrenceTest`) pour prouver
un verrou pessimiste sous concurrence RÉELLE (deux sous-processus).

**Tech Stack:** Symfony 8, Doctrine ORM, PHPUnit, `Symfony\Component\Process\Process` (Tâche 1 uniquement).

**Spec:** `docs/superpowers/dette-tests-formulaire-vente-dynamique.md` (document de dette, sert de spec pour
ce plan — chaque tâche cite le paragraphe exact qu'elle referme).

## Global Constraints

- CLAUDE.md règle 3 : aucune logique métier dans les contrôleurs (Tâche 5, Tâche 6 : les correctifs restent
  dans le contrôleur/repository existants, ne déplacent aucune règle).
- CLAUDE.md règle 8 : les messages d'erreur sont ceux de la matrice, mot pour mot — aucune tâche de ce plan
  n'invente de nouveau message métier (Tâche 5 ne fait qu'attraper une exception technique, pas une règle
  RG-VTE).
- Tous les tests de ce plan sont de VRAIS tests d'intégration (kernel réel, base réelle, requêtes HTTP
  réelles via `WebTestCase`/`KernelTestCase`) — jamais de mock sur les repositories/use cases métier, même
  patron que l'existant.
- Chaque nouveau fichier de test suit le patron d'authentification déjà établi dans le projet :
  `creerUtilisateurJetable(string $prefixe, array $roles): User` (via `UserPasswordHasherInterface`,
  `$client->loginUser($utilisateur)`) — jamais de fixture de rôle devinée.
- Isolation : `KernelTestCase`/`WebTestCase` + transaction DBAL ouverte en `setUp()`/annulée en `tearDown()`
  — SAUF Tâche 1, qui suit l'exception déjà documentée dans `GestionnaireStockConcurrenceTest` (sous-processus
  réels, transactions qui échappent par nature au test, résidu en base assumé et borné par des identifiants
  dédiés réutilisables).

---

## Task 1: Test de concurrence réelle sur le verrou `SupprimerCommandeUseCase`

**Files:**
- Create: `src/Command/TestSupportSupprimerOuLivrerCommandeCommand.php`
- Create: `tests/Integration/SupprimerCommandeConcurrenceTest.php`

**Interfaces:**
- Consumes: `SupprimerCommandeUseCase::execute(Commande, string): void` (existant, inchangé),
  `ValiderBonLivraisonUseCase::execute(Commande, ValiderBonLivraisonCommande, string): ValiderBonLivraisonResultat`
  (existant, inchangé).
- Produces: commande console `app:test-support:supprimer-ou-livrer-commande` — réservée à ce test, jamais
  appelée par du code métier.

Referme : « Le verrou pessimiste anti-TOCTOU de `SupprimerCommandeUseCase` reste sans test de concurrence
réel » (§ Lot « liste de gestion des bons de commande », priorité #1 du document de dette).

**Contexte vérifié avant d'écrire cette tâche** (ne pas re-découvrir, utiliser tel quel) :
- `SupprimerCommandeUseCase::execute()` pose `entityManager->lock($commande, LockMode::PESSIMISTIC_WRITE)`
  AVANT de compter les BL rattachés (RG-VTE-12) — `src/Application/UseCase/SupprimerCommandeUseCase.php:61`.
- `BonLivraison.IDCommande` porte une VRAIE contrainte FK vers `Commande.IDCommande`
  (`BonLivraison_ibfk_1`, vérifiée par requête directe sur `information_schema.KEY_COLUMN_USAGE`) — pas
  seulement logique. Conséquence : sous InnoDB, l'INSERT d'un `BonLivraison` prend un verrou PARTAGÉ
  implicite sur la ligne `Commande` référencée pour valider la FK. Un verrou `PESSIMISTIC_WRITE` (exclusif)
  déjà posé sur cette même ligne bloque donc RÉELLEMENT cet INSERT tant que la première transaction n'a pas
  fini — c'est exactement la protection que ce test doit prouver, pas une supposition.
- Deux issues possibles selon qui gagne la course, TOUTES DEUX CORRECTES (le gagnant est déterminé par la
  course, pas par le test — même patron que `GestionnaireStockConcurrenceTest::testC02...`) :
  1. **La suppression gagne et committe en premier** : l'INSERT du BL, débloqué ensuite, échoue avec une
     violation de contrainte FK (`SQLSTATE[23000]`, code MySQL 1452) — la ligne `Commande` référencée n'existe
     plus. C'est un échec BAS NIVEAU (pas une exception métier propre), mais il empêche à coup sûr la
     corruption (un BL ne peut jamais pointer vers une Commande supprimée). Améliorer ce message n'est PAS
     dans le périmètre de cette tâche (seulement prouver que le verrou empêche la corruption).
  2. **La validation du BL gagne et committe en premier** : la suppression, débloquée ensuite, relit sous
     verrou et voit `nombreLivraisons = 1` → lève proprement `CommandeADesLivraisonsException` (RG-VTE-12),
     rien n'est écrit côté suppression.
  Dans LES DEUX cas, l'invariant à vérifier en base après coup est le même : soit la Commande existe encore
  avec exactement 1 `BonLivraison` rattaché, soit la Commande n'existe plus et aucun `BonLivraison` ne
  référence son ancien ID.

- [ ] **Step 1: Écrire la commande console `app:test-support:supprimer-ou-livrer-commande`**

Créer `src/Command/TestSupportSupprimerOuLivrerCommandeCommand.php`, calqué sur
`src/Command/TestSupportEnregistrerMouvementCommand.php` (même barrière de départ `--demarrer-a`, même
préchauffage de connexion, même format de sortie `FENETRE <début> <fin>` sur STDOUT) :

```php
<?php

declare(strict_types=1);

namespace App\Command;

use App\Application\Command\LigneBonLivraisonCommande;
use App\Application\Command\ValiderBonLivraisonCommande;
use App\Application\UseCase\SupprimerCommandeUseCase;
use App\Application\UseCase\ValiderBonLivraisonUseCase;
use App\Domain\Entity\Commande;
use App\Domain\Exception\CommandeADesLivraisonsException;
use App\Infrastructure\Repository\CommandeRepository;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Réservée au test de concurrence
 * (tests/Integration/SupprimerCommandeConcurrenceTest.php). Même patron que
 * TestSupportEnregistrerMouvementCommand (barrière de départ, fenêtre
 * mesurée) — n'a aucun autre appelant et n'en aura jamais.
 *
 *   app:test-support:supprimer-ou-livrer-commande ACTION ID_COMMANDE [ARGS...] [--demarrer-a=T]
 *
 *   ACTION = "supprimer" | "livrer"
 *   Pour "livrer" : ID_COMMANDE ID_PRODUIT QUANTITE NUM_BON_LIVRAISON
 *
 * Sortie, sur STDOUT :
 *   FENETRE <début> <fin>
 *   OK [IDBonLivraison]        succès
 *   REFUS: <message>           refus métier propre (CommandeADesLivraisonsException)
 *   ERREUR_FK                  violation de contrainte FK (Commande déjà supprimée pendant l'INSERT)
 */
#[AsCommand(
    name: 'app:test-support:supprimer-ou-livrer-commande',
    description: 'Réservé au test de concurrence RG-VTE-12 — supprime ou livre une commande dans un process séparé',
)]
final class TestSupportSupprimerOuLivrerCommandeCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly CommandeRepository $commandeRepository,
        private readonly SupprimerCommandeUseCase $supprimerCommandeUseCase,
        private readonly ValiderBonLivraisonUseCase $validerBonLivraisonUseCase,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('action', InputArgument::REQUIRED, '"supprimer" ou "livrer"')
            ->addArgument('idCommande', InputArgument::REQUIRED)
            ->addArgument('reste', InputArgument::IS_ARRAY, 'Pour "livrer" : IDProduit Quantite NumBonLivraison')
            ->addOption('demarrer-a', null, InputOption::VALUE_REQUIRED, 'Barrière de départ (microtime(true))');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        /** @var string $action */
        $action = $input->getArgument('action');
        /** @var string $idCommande */
        $idCommande = $input->getArgument('idCommande');
        /** @var list<string> $reste */
        $reste = $input->getArgument('reste');

        $commande = $this->commandeRepository->find($idCommande);

        if (!$commande instanceof Commande) {
            $output->writeln('ERREUR: commande introuvable');

            return Command::INVALID;
        }

        // Préchauffage — même raison que TestSupportEnregistrerMouvementCommand :
        // sans cet aller-retour, l'établissement de la connexion MySQL
        // tomberait après la barrière et décalerait les deux process.
        $this->entityManager->getConnection()->executeQuery('SELECT 1');

        $this->attendreLaBarriere($input->getOption('demarrer-a'));

        $debut = microtime(true);

        try {
            if ('supprimer' === $action) {
                $this->supprimerCommandeUseCase->execute($commande, 'test-concurrence-suppr');
                $this->ecrireFenetre($output, $debut);
                $output->writeln('OK');

                return Command::SUCCESS;
            }

            if ('livrer' === $action) {
                [$idProduit, $quantite, $numBonLivraison] = $reste;

                $donnees = new ValiderBonLivraisonCommande(
                    idCommande: $idCommande,
                    numBonLivraison: $numBonLivraison,
                    numFacture: null,
                    numProforma: null,
                    dateLivraison: new \DateTimeImmutable(),
                    lignes: [new LigneBonLivraisonCommande(idProduit: $idProduit, quantite: $quantite)],
                );

                $resultat = $this->validerBonLivraisonUseCase->execute($commande, $donnees, 'test-concurrence-livr');
                $this->ecrireFenetre($output, $debut);
                $output->writeln('OK '.$resultat->bonLivraison->getIdBonLivraison());

                return Command::SUCCESS;
            }

            $output->writeln('ERREUR: action inconnue');

            return Command::INVALID;
        } catch (CommandeADesLivraisonsException $exception) {
            $this->ecrireFenetre($output, $debut);
            $output->writeln('REFUS: '.$exception->getMessage());

            return Command::FAILURE;
        } catch (ForeignKeyConstraintViolationException) {
            $this->ecrireFenetre($output, $debut);
            $output->writeln('ERREUR_FK');

            return Command::FAILURE;
        }
    }

    private function attendreLaBarriere(mixed $instant): void
    {
        if (!\is_string($instant) || '' === $instant) {
            return;
        }

        $cible = (float) $instant;
        $restant = $cible - microtime(true);

        if ($restant > 0.002) {
            usleep((int) round(($restant - 0.002) * 1_000_000));
        }

        while (microtime(true) < $cible) {
            // Attente active — quelques millisecondes au plus.
        }
    }

    private function ecrireFenetre(OutputInterface $output, float $debut): void
    {
        $output->writeln(sprintf('FENETRE %.6F %.6F', $debut, microtime(true)));
    }
}
```

**Note pour l'implémenteur** : vérifie que `ForeignKeyConstraintViolationException` est bien le nom/namespace
réel exposé par la version de `doctrine/dbal` de ce projet (`Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException`,
DBAL 3/4) avant de committer — si le nom diffère, adapte le `catch` en conséquence, ne devine pas silencieusement.
Vérifie aussi que `CommandeRepository` a bien une méthode `find()` héritée de `ServiceEntityRepository`
(devrait être le cas, aucune méthode custom nécessaire).

- [ ] **Step 2: Écrire le test de concurrence**

Créer `tests/Integration/SupprimerCommandeConcurrenceTest.php`, calqué sur
`tests/Integration/GestionnaireStockConcurrenceTest.php` pour tout ce qui est infrastructure (barrière,
lancement des process, lecture des fenêtres, `assertLesFenetresSeRecouvrent`) — **lis ce fichier en entier
avant d'écrire celui-ci**, copie ses méthodes utilitaires privées (`processConsole()`, `attendreLesDeux()`,
`assertLesFenetresSeRecouvrent()`, `diagnostic()`) en les adaptant au nom de la nouvelle commande, PAS en les
réinventant.

Contrairement à `GestionnaireStockConcurrenceTest`, PAS besoin de produits/résidus permanents partagés entre
exécutions : une Commande jetable par test (transaction DBAL classique en `setUp()`/rollback en `tearDown()`
NE PEUT PAS être utilisée pour la commande/le produit eux-mêmes, puisque les sous-processus committent
réellement et ont besoin de les voir — même contrainte que `GestionnaireStockConcurrenceTest`). Utilise donc
la même transaction DBAL que ce fichier pour le magasin/client/produit "de test" créés en dehors de toute
transaction annulée (comme `GestionnaireStockConcurrenceTest::produitDedie()`), OU committe explicitement
avant de lancer les process puis nettoie explicitement en `tearDown()` (DELETE direct sur les lignes créées
par CE test précis — Commande/LigneCde/BonLivraison/LigneBL/AuditLog générés dans ce test, PAS de résidu
partagé entre exécutions comme `GestionnaireStockConcurrenceTest` puisqu'une nouvelle Commande/un nouveau
Produit peuvent être créés à chaque lancement sans coût de "chaîne cassée" — `MouvementStock` n'est même pas
concerné ici, seule `Commande`/`BonLivraison`/`AuditLog` le sont).

```php
<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerCommandeCommande;
use App\Application\Command\CreerModifierProduitCommande;
use App\Application\Command\LigneCommandeCommande;
use App\Application\UseCase\CreerCommandeUseCase;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Application\UseCase\SaisirEntreeStockUseCase;
use App\Application\Command\SaisirEntreeStockCommande;
use App\Application\Command\LigneEntreeStockCommande;
use App\Domain\Entity\Client;
use App\Domain\Entity\Commande;
use App\Domain\Entity\Fournisseur;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Priorité #1 du document de dette
 * (docs/superpowers/dette-tests-formulaire-vente-dynamique.md) — le verrou
 * pessimiste anti-TOCTOU RG-VTE-12 de `SupprimerCommandeUseCase` éprouvé sous
 * concurrence RÉELLE (deux vrais sous-processus), même patron et même
 * justification que `GestionnaireStockConcurrenceTest` — lire son docblock
 * de classe avant de modifier ce fichier.
 *
 * Contrairement à `GestionnaireStockConcurrenceTest`, aucun résidu partagé
 * entre exécutions n'est nécessaire : chaque test crée sa PROPRE Commande/
 * Produit jetables (committés hors de la transaction DBAL annulable de ce
 * test, car les sous-processus doivent les voir), puis les nettoie
 * explicitement en tearDown() par DELETE direct — pas de chaîne
 * MouvementStock à préserver ici (RG-VTE-12 ne touche jamais le stock).
 */
final class SupprimerCommandeConcurrenceTest extends KernelTestCase
{
    private const DELAI_BARRIERE = 0.15;

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private Magasin $magasin1;

    private Client $client;

    private Fournisseur $fournisseur;

    private int $compteur = 0;

    /** @var list<string> IDCommande créés par ce test, à nettoyer en tearDown() */
    private array $idsCommandesANettoyer = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        $this->magasin1 = $magasin1;

        $client = new Client();
        $client->setNom('Client test concurrence suppression '.substr(uniqid(), -8));
        $this->entityManager->persist($client);

        $fournisseur = new Fournisseur();
        $fournisseur->setNomFournisseur('Fournisseur test concurrence suppression '.substr(uniqid(), -8));
        $this->entityManager->persist($fournisseur);

        $this->entityManager->flush();
        $this->client = $client;
        $this->fournisseur = $fournisseur;
    }

```

**Correction post-implémentation** : le `DELETE FROM AuditLog` du `tearDown()` ci-dessous s'est révélé
incorrect à l'exécution — le grant SQL de l'utilisateur applicatif refuse le DELETE sur `AuditLog`
(« command denied »), conformément à CLAUDE.md règle 6 (immuabilité d'`AuditLog`, pas de DELETE même en
test). Le `tearDown()` réel n'y touche pas — les entrées d'audit créées par ce test restent en base par
conception. Voir l'implémentation corrigée dans `tests/Integration/SupprimerCommandeConcurrenceTest.php`
et le détail dans `.superpowers/sdd/2026-08-30-dette-tests-vente-dynamique/task-1-report.md` (section
« `AuditLog` n'est pas nettoyable — et ne doit pas l'être »).

```php
    protected function tearDown(): void
    {
        // Résidu RÉEL (les sous-processus committent pour de vrai) — nettoyé
        // explicitement, PAS par un rollback DBAL (voir docblock de classe).
        foreach ($this->idsCommandesANettoyer as $idCommande) {
            $this->connection->executeStatement('DELETE FROM AuditLog WHERE Entite = ? AND IDEntite = ?', ['Commande', $idCommande]);
            $this->connection->executeStatement('DELETE FROM AuditLog b USING BonLivraison b WHERE b.IDCommande = ?', [$idCommande]);
            $this->connection->executeStatement('DELETE FROM LigneBL l USING LigneBL l INNER JOIN BonLivraison b ON l.IDBonLivraison = b.IDBonLivraison WHERE b.IDCommande = ?', [$idCommande]);
            $this->connection->executeStatement('DELETE FROM BonLivraison WHERE IDCommande = ?', [$idCommande]);
            $this->connection->executeStatement('DELETE FROM LigneCde WHERE IDCommande = ?', [$idCommande]);
            $this->connection->executeStatement('DELETE FROM Commande WHERE IDCommande = ?', [$idCommande]);
        }

        parent::tearDown();
    }

    /**
     * Scénario A : suppression contre livraison concurrentes sur la MÊME
     * commande sans aucun BL préexistant. Les deux issues possibles (voir
     * le contexte de la brief) sont TOUTES DEUX acceptées — le gagnant est
     * déterminé par la course, pas par le test (même patron que
     * GestionnaireStockConcurrenceTest::testC02...). L'invariant vérifié
     * après coup est le même dans les deux cas : jamais de BonLivraison
     * orphelin pointant vers une Commande supprimée.
     */
    public function testSuppressionEtLivraisonConcurrentesNeCorrompentJamaisLaBase(): void
    {
        $produit = $this->creerProduitJetable();
        $this->approvisionnerJetable($produit, 20);
        $commande = $this->creerCommandeJetable($produit, 10);
        $this->idsCommandesANettoyer[] = (string) $commande->getIdCommande();

        $depart = microtime(true) + self::DELAI_BARRIERE;

        $processSuppression = $this->processConsole(['supprimer', (string) $commande->getIdCommande()], $depart);
        $processLivraison = $this->processConsole(
            ['livrer', (string) $commande->getIdCommande(), (string) $produit->getIdProduit(), '5', 'BL-TOCTOU-'.substr(uniqid(), -8)],
            $depart,
        );

        $processSuppression->start();
        $processLivraison->start();
        $this->attendreLesDeux($processSuppression, $processLivraison);

        $this->assertLesFenetresSeRecouvrent($processSuppression, $processLivraison);

        $commandeEnBase = $this->connection->fetchAssociative('SELECT * FROM Commande WHERE IDCommande = ?', [$commande->getIdCommande()]);
        $bonsLivraisonEnBase = $this->connection->fetchAllAssociative('SELECT * FROM BonLivraison WHERE IDCommande = ?', [$commande->getIdCommande()]);

        if (false === $commandeEnBase) {
            // La suppression a gagné : la Commande n'existe plus. Invariant :
            // AUCUN BonLivraison ne doit exister pour cet IDCommande (la FK
            // l'aurait empêché, mais on le vérifie explicitement).
            self::assertCount(0, $bonsLivraisonEnBase, 'Aucun BonLivraison ne doit référencer une Commande supprimée.');
            self::assertSame(
                Command::SUCCESS,
                $processSuppression->getExitCode(),
                'Le process de suppression doit avoir réussi.'.$this->diagnostic($processSuppression),
            );
            self::assertSame(
                Command::FAILURE,
                $processLivraison->getExitCode(),
                'Le process de livraison doit avoir échoué (FK) si la suppression a gagné.'.$this->diagnostic($processLivraison),
            );
            self::assertStringContainsString('ERREUR_FK', $processLivraison->getOutput());
        } else {
            // La livraison a gagné : la Commande existe encore, avec
            // exactement 1 BonLivraison. La suppression doit avoir été
            // refusée PROPREMENT (RG-VTE-12), pas avec une erreur SQL.
            self::assertCount(1, $bonsLivraisonEnBase, 'Exactement un BonLivraison doit avoir été créé.');
            self::assertSame(
                Command::SUCCESS,
                $processLivraison->getExitCode(),
                'Le process de livraison doit avoir réussi.'.$this->diagnostic($processLivraison),
            );
            self::assertSame(
                Command::FAILURE,
                $processSuppression->getExitCode(),
                'Le process de suppression doit avoir été refusé proprement si la livraison a gagné.'.$this->diagnostic($processSuppression),
            );
            self::assertStringContainsString(
                'REFUS:',
                $processSuppression->getOutput(),
                'Le refus doit être un refus MÉTIER propre (CommandeADesLivraisonsException), pas un crash.',
            );
        }
    }

    private function creerProduitJetable(): Produit
    {
        $creerProduitUseCase = self::getContainer()->get(CreerModifierProduitUseCase::class);

        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('CCT%s%02d', substr(uniqid(), -8), $this->compteur++),
            libelle: 'Produit test concurrence suppression',
            description: null,
            idMagasin: $this->magasin1->getIdMagasin(),
        );

        return $creerProduitUseCase->execute(null, $commande, 'testeur.concurrence-suppr')->produit;
    }
```

**Correction post-implémentation** : créer un `Produit`/`Fournisseur` jetable à chaque exécution (comme
ci-dessus) s'est révélé incorrect — `MouvementStock` porte une FK `RESTRICT` vers `Produit` et `EntréeStock`
une FK vers `Fournisseur`, donc rien ne peut jamais être supprimé une fois référencé ; l'auto-revue a mesuré
149 lignes `Produit` et ~150 `Fournisseur` accumulées après une série de lancements. L'implémentation
corrigée utilise un `Produit`/`Fournisseur` **dédié et réutilisé** d'une exécution à l'autre (`produitDedie()`
/ `fournisseurDedie()`, même patron que `GestionnaireStockConcurrenceTest::produitDedie()`) plutôt qu'un
jetable par test. Voir `tests/Integration/SupprimerCommandeConcurrenceTest.php` et le détail dans
`.superpowers/sdd/2026-08-30-dette-tests-vente-dynamique/task-1-report.md` (section « Résidu non borné sur
`Produit`, `Fournisseur` et `Client` »).

```php

    private function approvisionnerJetable(Produit $produit, int $quantite): void
    {
        $saisirEntreeStockUseCase = self::getContainer()->get(SaisirEntreeStockUseCase::class);

        $commande = new SaisirEntreeStockCommande(
            idMagasin: (string) $produit->getMagasin()?->getIdMagasin(),
            idFournisseur: $this->fournisseur->getIdFournisseur(),
            refLivraison: sprintf('APP-CCT-%s%02d', substr(uniqid(), -8), $this->compteur++),
            dateAppro: new \DateTimeImmutable('2020-01-01'),
            lignes: [new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        $saisirEntreeStockUseCase->execute($commande, 'testeur.concurrence-suppr');
    }

    private function creerCommandeJetable(Produit $produit, int $quantite): Commande
    {
        $creerCommandeUseCase = self::getContainer()->get(CreerCommandeUseCase::class);

        $commandeCommande = new CreerCommandeCommande(
            idClient: $this->client->getIdClient(),
            idMagasin: null,
            commun: false,
            dateCommande: new \DateTimeImmutable('2020-06-15'),
            numeroBonCommande: sprintf('BC-CCT-%s%02d', substr(uniqid(), -8), $this->compteur++),
            lignes: [new LigneCommandeCommande(idProduit: (string) $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        return $creerCommandeUseCase->execute($commandeCommande, 'testeur.concurrence-suppr')->commande;
    }

    /**
     * @param list<string> $arguments
     */
    private function processConsole(array $arguments, float $demarrerA): Process
    {
        $binaireConsole = \dirname(__DIR__, 2).'/bin/console';

        $process = new Process([
            \PHP_BINARY,
            $binaireConsole,
            'app:test-support:supprimer-ou-livrer-commande',
            ...$arguments,
            '--demarrer-a='.$demarrerA,
            '--env=test',
        ]);
        $process->setTimeout(10);

        return $process;
    }

    private function attendreLesDeux(Process $process1, Process $process2): void
    {
        try {
            $process1->wait();
            $process2->wait();
        } catch (ProcessTimedOutException $exception) {
            self::fail('Un des deux process ne s\'est pas terminé à temps : '.$exception->getMessage());
        }
    }

    private function assertLesFenetresSeRecouvrent(Process $process1, Process $process2): void
    {
        $fenetre1 = $this->extraireFenetre($process1);
        $fenetre2 = $this->extraireFenetre($process2);

        self::assertNotNull($fenetre1, 'Le process 1 doit avoir publié sa fenêtre.'.$this->diagnostic($process1));
        self::assertNotNull($fenetre2, 'Le process 2 doit avoir publié sa fenêtre.'.$this->diagnostic($process2));

        $recouvrement = $fenetre1[0] < $fenetre2[1] && $fenetre2[0] < $fenetre1[1];
        self::assertTrue(
            $recouvrement,
            sprintf(
                'Les deux fenêtres de transaction doivent se recouvrir (preuve de concurrence réelle) : '
                .'process1=[%.6F, %.6F], process2=[%.6F, %.6F].',
                $fenetre1[0], $fenetre1[1], $fenetre2[0], $fenetre2[1],
            ),
        );
    }

    /**
     * @return array{0: float, 1: float}|null
     */
    private function extraireFenetre(Process $process): ?array
    {
        if (1 !== preg_match('/FENETRE ([\d.]+) ([\d.]+)/', $process->getOutput(), $matches)) {
            return null;
        }

        return [(float) $matches[1], (float) $matches[2]];
    }

    private function diagnostic(Process $process): string
    {
        return sprintf(
            "\nSTDOUT: %s\nSTDERR: %s\nCode de sortie: %s",
            $process->getOutput(),
            $process->getErrorOutput(),
            $process->getExitCode(),
        );
    }
}
```

**Note pour l'implémenteur, IMPORTANT** : les requêtes SQL de nettoyage du `tearDown()` ci-dessus sont
écrites à la main et PEUVENT contenir une erreur de syntaxe MySQL (en particulier les deux `DELETE ... USING
...` — vérifie leur syntaxe réelle contre la version de MySQL de ce projet, `SHOW VARIABLES LIKE
'version'`, ou simplifie en 2 requêtes séparées — un `SELECT` des IDBonLivraison suivi de 2 `DELETE`
simples si le `USING` pose problème). Le but est fonctionnel (ne rien laisser en base après le test), la
forme exacte des requêtes n'est PAS figée par ce brief.

- [ ] **Step 3: Lancer le test et vérifier qu'il passe, PLUSIEURS FOIS de suite**

Run (utiliser le binaire PHP du projet, pas `php` seul) :
`/Applications/MAMP/bin/php/php8.4.17/bin/php -d memory_limit=1G bin/phpunit tests/Integration/SupprimerCommandeConcurrenceTest.php`

Lance ce test AU MOINS 3 fois de suite (la course entre les deux issues doit être observée dans les deux
sens au moins une fois sur plusieurs lancements — sinon le test ne prouve qu'une seule branche du
`if`/`else`, pas les deux). Si les 3 lancements donnent systématiquement la même issue, essaie d'ajuster
`self::DELAI_BARRIERE` ou signale-le comme DONE_WITH_CONCERNS plutôt que de forcer un résultat.

- [ ] **Step 4: Vérifier qu'aucun résidu ne reste en base après le test**

Run : `/Applications/MAMP/bin/php/php8.4.17/bin/php bin/console dbal:run-sql "SELECT COUNT(*) FROM Commande WHERE NuméroBonCommande LIKE 'BC-CCT-%'" --env=test`
Doit retourner 0 après une exécution complète du fichier de test (le `tearDown()` doit avoir tout nettoyé).

- [ ] **Step 5: Commit**

```bash
git add src/Command/TestSupportSupprimerOuLivrerCommandeCommand.php tests/Integration/SupprimerCommandeConcurrenceTest.php
git commit -m "test(vente): preuve de concurrence réelle sur le verrou anti-TOCTOU de SupprimerCommandeUseCase (RG-VTE-12)"
```

---

## Task 2: Tests d'intégration des 3 endpoints `RechercheDocumentVenteController`

**Files:**
- Create: `tests/Integration/RechercheDocumentVenteControllerTest.php`

**Interfaces:**
- Consumes: routes existantes `vente_recherche_clients` (`GET /api/vente/clients/recherche`),
  `vente_recherche_produits` (`GET /api/vente/produits/recherche`), `vente_creation_rapide_client`
  (`POST /api/vente/clients/creation-rapide`) — aucun changement de code, tests uniquement.

Referme : « `rechercherClients()` — toujours ouvert » et « `creerClientRapide()` — toujours ouvert » (§ Lot
« formulaire de saisie de vente dynamique »), priorité #2 du document de dette. Le cloisonnement de
`rechercherProduits()` reste couvert incidemment ailleurs (déjà RÉSOLU) — ce fichier ajoute la couverture du
FORMAT JSON exact et du cas `q` trop court pour ce même endpoint, en plus des deux autres endpoints.

**Contexte vérifié** (lu en entier, `src/Controller/Vente/RechercheDocumentVenteController.php`) :
- `rechercherClients()` : délègue à `ClientRepository::rechercherParNom(string $q): array`, qui retourne déjà
  `[]` si `mb_strlen($q) < 2` (`src/Infrastructure/Repository/ClientRepository.php:52`) — le test doit
  PROUVER ce comportement via HTTP, pas le redémontrer côté repository (déjà testé ailleurs si applicable).
  Réponse JSON : `[{idClient, nom}, ...]`.
- `rechercherProduits()` : réponse JSON `[{idProduit, reference, libelle, quantiteStock}, ...]`.
- `creerClientRapide()` : POST JSON (PAS de formulaire classique — `json_decode($request->getContent())`),
  CSRF vérifié DANS le corps JSON (`_csrf_token`, pas un champ de formulaire) : jeton `vente-creation-rapide-client`.
  3 chemins de réponse : 201 (succès, `{idClient, nom}`), 422 (violations `Assert` du DTO, `{erreurs: [...]}`),
  409 (RG-REF-07 similarité détectée, `{alerteSimilarite: "..."}`, `SimilariteDetecteeException`).
- Accès aux 3 endpoints : `CREER_COMMANDE` OU `VENTE_DIRECTE` OU `LIVRAISON_SANS_BC` (donc magasinier,
  secrétaire OU admin — les 3 seuls rôles applicatifs, voir docblock de la classe) — PAS de rôle qui doive
  être refusé ici (contrairement à d'autres endpoints admin-only du projet), sauf un utilisateur non
  authentifié.

- [ ] **Step 1: Écrire le fichier de test, RED d'abord**

Créer `tests/Integration/RechercheDocumentVenteControllerTest.php`. Même patron d'authentification que tous
les autres fichiers `*ControllerTest.php` de ce projet (`creerUtilisateurJetable()`, `disableReboot()`) —
**lis un fichier existant comme `tests/Integration/VenteDirecteControllerTest.php` avant d'écrire celui-ci**
pour copier le patron exact (setUp/tearDown avec transaction DBAL, helpers `creerClientJetable()`/
`creerProduitJetable()` déjà présents ailleurs à réutiliser à l'identique, pas à réinventer).

Tests à couvrir (un test par ligne ci-dessous, noms français explicites même style que le reste du
projet) :

1. `rechercherClients()` : `q` de 2+ caractères correspondant à un client existant → 200, tableau contenant
   `{idClient, nom}` de ce client.
2. `rechercherClients()` : `q` d'1 seul caractère → 200, tableau VIDE (même si un client correspondrait).
3. `rechercherClients()` : utilisateur non authentifié → refus (redirection vers login ou 401/403 selon le
   firewall du projet — vérifie le comportement réel d'un autre test similaire, ex.
   `VenteDirecteControllerTest::testUnUtilisateurNonAuthentifieEstRefuse()`, et REPRODUIS exactement la même
   assertion, pas une supposition).
4. `rechercherProduits()` : `q` correspondant à un produit du magasin de l'utilisateur → 200, tableau
   contenant EXACTEMENT `{idProduit, reference, libelle, quantiteStock}` (vérifie les 4 clés, pas seulement
   la présence du produit).
5. `creerClientRapide()` : POST JSON valide (nom non vide, CSRF valide) → 201, corps
   `{idClient, nom}` — vérifie ENSUITE que le client existe réellement en base
   (`SELECT * FROM Client WHERE IDClient = ?`).
6. `creerClientRapide()` : POST JSON avec `nom` vide → 422, corps `{erreurs: [...]}` non vide (vérifie le
   message exact de la contrainte `Assert` sur `CreerModifierTiersCommande::$nom` — lis ce fichier pour le
   message exact, ne le suppose pas).
7. `creerClientRapide()` : POST JSON avec un `nom` très proche d'un client déjà existant (RG-REF-07) →
   409, corps `{alerteSimilarite: "..."}` — crée d'abord un client existant avec un nom, puis soumets un nom
   quasi identique (regarde `DetecteurSimilarite`/le test existant de `CreerModifierClientUseCase` ou
   `TiersControllerTest` pour un exemple RÉEL de paire de noms qui déclenche RG-REF-07, ne devine pas un
   algorithme de similarité).
8. `creerClientRapide()` : jeton CSRF invalide/absent dans le corps JSON → refus (403, même patron que les
   autres endpoints CSRF du projet).

- [ ] **Step 2: Lancer le fichier, vérifier qu'il passe (GREEN)**

Run: `/Applications/MAMP/bin/php/php8.4.17/bin/php -d memory_limit=1G bin/phpunit tests/Integration/RechercheDocumentVenteControllerTest.php`
Expected: `OK (8 tests, ...)`.

- [ ] **Step 3: Commit**

```bash
git add tests/Integration/RechercheDocumentVenteControllerTest.php
git commit -m "test(vente): couvre les 3 endpoints de RechercheDocumentVenteController (recherche clients/produits, création rapide)"
```

---

## Task 3: Test de rendu de `CommandeController::liste()` (matrice actions × type × état)

**Files:**
- Create: `tests/Integration/CommandeListeRenduControllerTest.php`

**Interfaces:**
- Consumes: route existante `commande_liste` (`GET /commandes`) — aucun changement de code.

Referme : « `CommandeController::liste()` — toujours ouvert, aucun test automatisé sur le rendu de la liste
elle-même » et « Affichage conditionnel des boutons... jamais automatisé » (§ Lot « liste de gestion des BC »),
priorité #3 du document de dette.

**Contexte à vérifier avant d'écrire cette tâche** (le brief ne le fige pas, l'implémenteur DOIT lire le
template réel avant d'écrire les assertions) : lis `templates/vente/commandes/liste-gestion.html.twig` en
entier pour connaître les conditions RÉELLES d'affichage de chaque bouton (Générer le BL / Voir détails /
Modifier / Régulariser / Supprimer) selon le type (`ALC`/`SBC`) et l'état de la commande — NE PAS deviner la
matrice depuis le nom du document de dette, elle doit venir du code réel.

- [ ] **Step 1: Lire le template et documenter la matrice réelle dans le fichier de test**

Avant d'écrire un seul test, lis `templates/vente/commandes/liste-gestion.html.twig` entièrement et note en
commentaire, en tête du nouveau fichier de test, la matrice exacte observée (quel bouton apparaît pour quel
`type`/état/permission) — cette matrice devient la spec du reste de la tâche.

- [ ] **Step 2: Écrire le fichier de test**

Créer `tests/Integration/CommandeListeRenduControllerTest.php`, même patron d'authentification que les
autres fichiers `*ControllerTest.php`. Pour chaque ligne de la matrice notée à l'étape 1, un test qui :
1. Crée une commande dans l'état/type concerné (réutilise les helpers déjà présents dans
   `tests/Integration/CommandeControllerTest.php` pour créer un BC ALC/SBC, valider un BL partiel/total,
   etc. — même patron, pas de nouvelle mécanique de fixture).
2. Requête `GET /commandes`.
3. Vérifie par `$crawler->filter(...)` la PRÉSENCE des boutons attendus et l'ABSENCE de ceux qui ne doivent
   pas apparaître pour cette ligne précise de la matrice (pas juste `assertStringContainsString` sur du
   texte libre — utilise un sélecteur CSS assez précis, ex. sur un `href` de route ou une classe de bouton,
   pour ne pas confondre un bouton "Modifier" d'une AUTRE ligne du tableau).

Vise une couverture d'au moins : BC ALC non livré, BC ALC partiellement livré, BC ALC totalement livré, BC
SBC non régularisé, BC SBC régularisé — croisées avec les boutons que la matrice notée à l'étape 1 réserve à
chaque cas.

- [ ] **Step 3: Lancer le fichier, vérifier qu'il passe**

Run: `/Applications/MAMP/bin/php/php8.4.17/bin/php -d memory_limit=1G bin/phpunit tests/Integration/CommandeListeRenduControllerTest.php`

- [ ] **Step 4: Commit**

```bash
git add tests/Integration/CommandeListeRenduControllerTest.php
git commit -m "test(vente): matrice de rendu actions × type × état sur CommandeController::liste()"
```

---

## Task 4: Assertions de persistance NumFacture/NumProforma/DateLivraison (BL Cas 1/2/3)

**Files:**
- Modify: `tests/Integration/BonLivraisonControllerTest.php` (méthode `testParcoursNominalCompletDeLaCreationDuBCALaValidationDuBL`)
- Modify: `tests/Integration/VenteDirecteControllerTest.php` (méthode `testUneSoumissionHttpNominaleCreeLeBcEtLeBlEtDecrementeLeStock`)
- Modify: `tests/Integration/LivraisonSansBonCommandeControllerTest.php` (méthode `testUneSoumissionHttpNominaleCreeLeBcEtLeBlEtDecrementeLeStock`)

**Interfaces:** aucune — tests uniquement, aucun code de production modifié.

Referme : « Aucun test n'affirme explicitement que NumFacture/NumProforma/DateLivraison sont réellement
persistées » (§ Lot « champs facture/proforma/livraison »), priorité #4 du document de dette.

**Contexte déjà vérifié** (valeurs exactes à utiliser, ne pas redécouvrir) :

- `BonLivraisonControllerTest::testParcoursNominalCompletDeLaCreationDuBCALaValidationDuBL()` (Cas 1, ~ligne
  441) : le POST vers `/commandes/{id}/preparer-bl` (~ligne 505) N'ENVOIE PAS aujourd'hui `num_facture`/
  `num_proforma`. Il faut AJOUTER ces deux champs au tableau POST, PUIS ajouter un `SELECT * FROM
  BonLivraison WHERE NumBonLivraison = ?` (n'existe pas encore dans ce test — la Commande y est déjà relue,
  pas le BonLivraison) et 3 `assertSame` (NumFacture, NumProforma, DateLivraison — format `Y-m-d` en base
  pour la date).
- `VenteDirecteControllerTest::testUneSoumissionHttpNominaleCreeLeBcEtLeBlEtDecrementeLeStock()` (Cas 3,
  ~ligne 350) : le POST vers `/vente-directe/nouveau` (~ligne 380) N'ENVOIE PAS `num_facture` aujourd'hui
  (`ValiderVenteDirecteCommande` n'a PAS de `numProforma`, seulement `numFacture` — Cas 3 auto-régularisé,
  pas de proforma). Le `SELECT * FROM BonLivraison` existe DÉJÀ (~ligne 395) et `$bonLivraison` est déjà
  assertions-prêt — ajouter `num_facture` au POST, puis 2 `assertSame` (NumFacture, DateLivraison) juste
  après `self::assertNotFalse($bonLivraison, ...)`.
- `LivraisonSansBonCommandeControllerTest::testUneSoumissionHttpNominaleCreeLeBcEtLeBlEtDecrementeLeStock()`
  (Cas 2) : à VÉRIFIER par l'implémenteur (pas confirmé dans ce brief) si `num_facture`/`num_proforma` sont
  déjà envoyés dans le POST et si un `SELECT * FROM BonLivraison` existe déjà — lire le fichier RÉEL avant
  d'éditer, suivre le MÊME patron que les deux fichiers ci-dessus (ajouter les champs manquants au POST,
  ajouter/compléter le SELECT, ajouter les 3 `assertSame`).

- [ ] **Step 1: `BonLivraisonControllerTest.php` — Cas 1**

Dans `testParcoursNominalCompletDeLaCreationDuBCALaValidationDuBL()` :
1. Ajoute `'num_facture' => 'FACT-E2E-'.substr(uniqid(), -8)` et `'num_proforma' => 'PRO-E2E-'.substr(uniqid(), -8)`
   au tableau POST vers `/commandes/{id}/preparer-bl` — capture ces deux valeurs dans des variables locales
   AVANT le POST (même patron que `$numBonLivraison` déjà présent juste au-dessus).
2. Après le bloc existant qui vérifie déjà `Commande.RefBonLivraison`, ajoute :
```php
$bonLivraisonEnBase = $this->connection->fetchAssociative('SELECT * FROM BonLivraison WHERE NumBonLivraison = ?', [$numBonLivraison]);
self::assertNotFalse($bonLivraisonEnBase);
self::assertSame($numFactureSoumis, $bonLivraisonEnBase['NumFacture']);
self::assertSame($numProformaSoumis, $bonLivraisonEnBase['NumProforma']);
self::assertSame('2026-02-15', (string) $bonLivraisonEnBase['DateLivraison'], 'La date de livraison SAISIE doit être persistée, pas la date système.');
```
(adapte les noms de variables `$numFactureSoumis`/`$numProformaSoumis` à ce que tu as choisi à l'étape 1 ;
`'2026-02-15'` est déjà la valeur `date_livraison` soumise plus haut dans ce même test — vérifie-le contre
le fichier réel avant de coller cette valeur en dur).

- [ ] **Step 2: `VenteDirecteControllerTest.php` — Cas 3**

Dans `testUneSoumissionHttpNominaleCreeLeBcEtLeBlEtDecrementeLeStock()` :
1. Ajoute `'num_facture' => $numFactureSoumis` (nouvelle variable, capturée avant le POST) au tableau POST
   vers `/vente-directe/nouveau`.
2. Juste après `self::assertNotFalse($bonLivraison, 'Le BonLivraison doit avoir été inséré.');`, ajoute :
```php
self::assertSame($numFactureSoumis, $bonLivraison['NumFacture']);
self::assertSame('2026-02-15', (string) $bonLivraison['DateLivraison'], 'La date de livraison SAISIE doit être persistée, pas la date système.');
```
(vérifie contre le fichier réel que `'2026-02-15'` est bien la valeur `date_livraison` déjà soumise dans ce
test avant de coller cette valeur en dur — sinon utilise la valeur réelle).

- [ ] **Step 3: `LivraisonSansBonCommandeControllerTest.php` — Cas 2**

Lis le fichier réel en entier (méthode `testUneSoumissionHttpNominaleCreeLeBcEtLeBlEtDecrementeLeStock()`).
Applique le MÊME traitement que les Steps 1/2 ci-dessus, adapté à ce que tu observes réellement dans ce
fichier (ce Cas a `numProforma` en plus de `numFacture`, contrairement au Cas 3) : ajoute les champs
manquants au POST si absents, ajoute/complète le `SELECT * FROM BonLivraison` si nécessaire, ajoute les 3
`assertSame` (NumFacture, NumProforma, DateLivraison).

- [ ] **Step 4: Lancer les 3 fichiers, vérifier qu'ils passent**

Run: `/Applications/MAMP/bin/php/php8.4.17/bin/php -d memory_limit=1G bin/phpunit tests/Integration/BonLivraisonControllerTest.php tests/Integration/VenteDirecteControllerTest.php tests/Integration/LivraisonSansBonCommandeControllerTest.php`

- [ ] **Step 5: Commit**

```bash
git add tests/Integration/BonLivraisonControllerTest.php tests/Integration/VenteDirecteControllerTest.php tests/Integration/LivraisonSansBonCommandeControllerTest.php
git commit -m "test(vente): assertions de persistance NumFacture/NumProforma/DateLivraison sur les 3 tests HTTP nominaux (BL Cas 1/2/3)"
```

---

## Task 5: `json_decode()` sans `try/catch` sur `creerClientRapide()`

**Files:**
- Modify: `src/Controller/Vente/RechercheDocumentVenteController.php`
- Modify: `tests/Integration/RechercheDocumentVenteControllerTest.php` (créé par la Task 2 — ajoute un test à
  ce fichier existant, ne le recrée pas)

**Interfaces:** aucune interface publique changée — comportement d'erreur uniquement.

Referme : « `json_decode()` sans `try/catch`... un corps JSON malformé produit une 500 non contrôlée » (§
Lot « formulaire de saisie de vente dynamique »), priorité #5 du document de dette.

**Dépend de la Task 2** (le fichier de test existe déjà) — si la Task 2 n'est pas encore mergée au moment
où cette tâche est dispatchée, le contrôleur doit signaler NEEDS_CONTEXT plutôt que de créer un second
fichier de test concurrent.

- [ ] **Step 1: Écrire le test du cas malformé (RED)**

Ajoute à `tests/Integration/RechercheDocumentVenteControllerTest.php` :

```php
public function testUnCorpsJsonMalformeEstRefuseProprementPasUne500(): void
{
    $utilisateur = $this->creerUtilisateurJetable('json-malforme', ['ROLE_MAGASINIER']);
    $this->client->loginUser($utilisateur);

    $this->client->request(
        'POST',
        '/api/vente/clients/creation-rapide',
        [],
        [],
        ['CONTENT_TYPE' => 'application/json'],
        '{ceci n\'est pas du JSON valide',
    );

    self::assertResponseStatusCodeSame(400, 'Un corps JSON malformé doit produire un refus propre (400), pas une 500.');
}
```

- [ ] **Step 2: Lancer, vérifier RED (500 actuellement, pas 400)**

Run: `/Applications/MAMP/bin/php/php8.4.17/bin/php -d memory_limit=1G bin/phpunit tests/Integration/RechercheDocumentVenteControllerTest.php --filter testUnCorpsJsonMalformeEstRefuseProprementPasUne500`
Expected: FAIL (500 au lieu de 400, ou une exception PHP non catchée remonte selon la config de gestion
d'erreur de l'environnement de test — dans les deux cas, PAS un succès).

- [ ] **Step 3: Corriger le contrôleur**

Dans `src/Controller/Vente/RechercheDocumentVenteController.php`, remplace :

```php
        $donnees = json_decode($request->getContent(), true, flags: JSON_THROW_ON_ERROR);
```

par :

```php
        try {
            $donnees = json_decode($request->getContent(), true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return new JsonResponse(['erreurs' => ['Corps de requête JSON invalide.']], 400);
        }
```

- [ ] **Step 4: Lancer, vérifier GREEN**

Run: `/Applications/MAMP/bin/php/php8.4.17/bin/php -d memory_limit=1G bin/phpunit tests/Integration/RechercheDocumentVenteControllerTest.php`
Expected: `OK (9 tests, ...)` (les 8 de la Task 2 + celui-ci).

- [ ] **Step 5: Commit**

```bash
git add src/Controller/Vente/RechercheDocumentVenteController.php tests/Integration/RechercheDocumentVenteControllerTest.php
git commit -m "fix(vente): refuse proprement (400) un corps JSON malformé sur creerClientRapide()"
```

---

## Task 6: N+1 résiduel dans `CommandeController::nouveau()`/`modifier()`

**Files:**
- Modify: `src/Controller/Vente/CommandeController.php`

**Interfaces:** aucun changement de comportement fonctionnel — optimisation de requêtes uniquement, les
tests existants sur `nouveau()`/`modifier()` doivent continuer à passer sans modification.

Referme : « N+1 résiduel dans le contrôle de périmètre de `CommandeController::nouveau()`/`modifier()` » (§
Lot « formulaire de saisie de vente dynamique »), priorité #6 du document de dette.

**Contexte vérifié** : aux lignes ~153 (`nouveau()`) et ~385 (`modifier()`) de
`src/Controller/Vente/CommandeController.php`, la boucle de contrôle de périmètre fait
`$produitRepository->find($ligne->idProduit)` PRODUIT PAR PRODUIT. Le même contrôleur utilise déjà
`ProduitRepository::trouverParIdentifiants(array $ids): array` (lignes ~230/471) pour un besoin similaire —
même méthode à réutiliser ici, PAS une nouvelle méthode de repository.

- [ ] **Step 1: Corriger `nouveau()`**

Trouve le bloc (vers la ligne 150) :
```php
                foreach ($lignes as $ligne) {
                    $produit = $produitRepository->find($ligne->idProduit);

                    if ($produit instanceof Produit
                        && null !== $produit->getMagasin()
                        && !$perimetre->peutVoirMagasin((string) $produit->getMagasin()->getIdMagasin())
                    ) {
                        throw $this->createAccessDeniedException('Produit hors périmètre.');
                    }
                }
```

Remplace par (batch AVANT la boucle, indexation par IDProduit pour une recherche O(1) dans la boucle) :
```php
                $produitsParId = [];
                foreach ($produitRepository->trouverParIdentifiants(array_map(
                    static fn (LigneCommandeCommande $ligne): string => $ligne->idProduit,
                    $lignes,
                )) as $produitCharge) {
                    $produitsParId[(string) $produitCharge->getIdProduit()] = $produitCharge;
                }

                foreach ($lignes as $ligne) {
                    $produit = $produitsParId[$ligne->idProduit] ?? null;

                    if ($produit instanceof Produit
                        && null !== $produit->getMagasin()
                        && !$perimetre->peutVoirMagasin((string) $produit->getMagasin()->getIdMagasin())
                    ) {
                        throw $this->createAccessDeniedException('Produit hors périmètre.');
                    }
                }
```

**Note pour l'implémenteur** : vérifie le type EXACT de `$lignes` (probablement `list<LigneCommandeCommande>`
dans `nouveau()`, potentiellement un autre type dans `modifier()` si ce contrôleur traite un DTO différent à
cet endroit — lis le fichier réel avant de copier ce bloc verbatim dans les deux méthodes, adapte le type
dans la closure `array_map` si besoin).

- [ ] **Step 2: Corriger `modifier()` de la même façon**

Applique EXACTEMENT le même correctif (même structure batch + index) au bloc équivalent de `modifier()`
(~ligne 385) — vérifie d'abord que la boucle y a la même forme (peut différer légèrement, ex. une branche
ligne-à-ligne vs document entier déjà présente dans ce fichier pour d'autres besoins) ; adapte sans changer
le comportement fonctionnel (même refus, même message, seule la façon de charger les produits change).

- [ ] **Step 3: Lancer la suite complète des tests de ce contrôleur, vérifier zéro régression**

Run: `/Applications/MAMP/bin/php/php8.4.17/bin/php -d memory_limit=1G bin/phpunit tests/Integration/CommandeControllerTest.php`
Expected: même nombre de tests qu'avant ce correctif, tous verts (le comportement fonctionnel ne change
pas, seule la façon de charger les produits est optimisée) — si le fichier `CommandeListeRenduControllerTest.php`
de la Task 3 est déjà mergé, lance-le aussi pour confirmer l'absence de régression croisée.

- [ ] **Step 4: Commit**

```bash
git add src/Controller/Vente/CommandeController.php
git commit -m "fix(vente): élimine le N+1 résiduel du contrôle de périmètre dans CommandeController::nouveau()/modifier()"
```

---

## Task 7: Perte du tableau de lignes/nom client sur rejet (Cas 2/3)

**Files:**
- Modify: `src/Controller/Vente/VenteDirecteController.php`
- Modify: `src/Controller/Vente/LivraisonSansBonCommandeController.php`
- Modify: `templates/vente/vente-directe/formulaire.html.twig`
- Modify: `templates/vente/livraison-sans-bc/formulaire.html.twig`
- Create: ajoute des tests aux fichiers `tests/Integration/VenteDirecteControllerTest.php` et
  `tests/Integration/LivraisonSansBonCommandeControllerTest.php` existants.

**Interfaces:**
- Consumes : `ProduitRepository::trouverParIdentifiants()`, `StockRepository::trouverQuantitesParProduits()`,
  `ClientRepository` (déjà tous existants et déjà utilisés par `CommandeController::nouveau()` pour le MÊME
  besoin — voir ce fichier comme référence exacte, lignes ~214-258).

Referme : « Comportement connu mais non corrigé : sur `vente-directe/nouveau` et `livraison-sans-bc/nouveau`,
un rejet de soumission efface encore le tableau de lignes et le nom du client » (§ Lot « formulaire de
saisie de vente dynamique »), priorité #7 du document de dette.

**Patron de référence, DÉJÀ CORRIGÉ pour ce même problème** : `CommandeController::nouveau()`
(`src/Controller/Vente/CommandeController.php`, RG-VTE-10, lignes ~214-258) — lis ce bloc en entier avant
d'écrire cette tâche, il fait exactement ce qui manque ici : normaliser `$lignesExistantes` depuis le DTO
soumis, charger `$produitsInitiauxParId`/`$stocksInitiauxParId` en BATCH, retrouver `$nomClientInitial`
depuis `$commande->idClient` via `ClientRepository::find()`.

- [ ] **Step 1: Écrire le test RED pour `VenteDirecteController`**

Ajoute à `tests/Integration/VenteDirecteControllerTest.php` :

```php
public function testUnRefusMetierEnPostPreserveLesLignesEtLeNomDuClient(): void
{
    $secretaire = $this->creerUtilisateurJetable('vd-preserve-refus', ['ROLE_SECRETAIRE']);
    $secretaire->setMagasin($this->magasin1);
    $this->entityManager->flush();
    $this->client->loginUser($secretaire);

    $client = $this->creerClientJetable();
    $produit = $this->creerProduitJetable($this->magasin1);
    // PAS d'approvisionnement : la soumission doit être refusée (stock insuffisant),
    // c'est CE refus qui doit préserver la saisie.

    $crawler = $this->client->request('GET', '/vente-directe/nouveau');
    $csrfToken = $crawler->filter('input[name="_csrf_token"]')->attr('value');

    $this->client->request('POST', '/vente-directe/nouveau', [
        'id_client' => $client->getIdClient(),
        'commun' => '0',
        'num_bon_livraison' => 'BL-REFUS-'.substr(uniqid(), -8),
        'date_livraison' => '2026-02-15',
        'lignes' => [
            0 => ['id_produit' => (string) $produit->getIdProduit(), 'quantite' => '999'],
        ],
        '_csrf_token' => $csrfToken,
    ]);

    self::assertResponseIsSuccessful('Un refus métier doit réafficher le formulaire (200), pas rediriger.');
    $page = $this->client->getResponse()->getContent();

    self::assertStringContainsString(
        $produit->getReference(),
        (string) $page,
        'Le tableau de lignes doit encore afficher le produit soumis après un refus.',
    );
    self::assertStringContainsString(
        $client->getNom(),
        (string) $page,
        'Le nom du client sélectionné doit encore être visible après un refus.',
    );
}
```

**Note pour l'implémenteur** : vérifie que soumettre une quantité de `999` sur un produit sans stock
déclenche bien un refus `StockInsuffisantException` (déjà catché par ce contrôleur, voir le bloc `catch`
existant) plutôt qu'un succès ou une autre erreur — si ce n'est pas le cas dans le code réel, choisis un
autre moyen fiable de déclencher un refus métier dans ce même test (ex. un `NumBonLivraison` déjà utilisé,
comme le fait déjà `testUnNumeroDeBonLivraisonTropLongEstRefuseParLaValidation` un peu plus loin dans ce
fichier pour un autre cas de refus — inspire-toi de ce test existant si besoin).

- [ ] **Step 2: Lancer, vérifier RED**

Run: `/Applications/MAMP/bin/php/php8.4.17/bin/php -d memory_limit=1G bin/phpunit tests/Integration/VenteDirecteControllerTest.php --filter testUnRefusMetierEnPostPreserveLesLignesEtLeNomDuClient`
Expected: FAIL (le produit/client ne sont plus dans la page, `lignesInitiales: []`/`nomClientInitial: ''`
codés en dur dans le template).

- [ ] **Step 3: Corriger `VenteDirecteController::nouveau()`**

Dans `src/Controller/Vente/VenteDirecteController.php`, ajoute les dépendances nécessaires à la signature de
`nouveau()` si absentes (`ClientRepository`, `StockRepository` — `ProduitRepository` est déjà injecté) :

```php
    public function nouveau(
        Request $request,
        ValidatorInterface $validator,
        ValiderVenteDirecteUseCase $useCase,
        ProduitRepository $produitRepository,
        StockRepository $stockRepository,
        ClientRepository $clientRepository,
        PerimetreMagasinResolver $perimetreMagasinResolver,
    ): Response {
```

Juste avant le `return $this->render(...)` final, ajoute (même patron que
`CommandeController::nouveau()`, adapté à `ValiderVenteDirecteCommande`/`LigneVenteDirecteCommande`) :

```php
        $lignesInitiales = null !== $donnees
            ? array_map(
                static fn (LigneVenteDirecteCommande $ligne): array => [
                    'idProduit' => $ligne->idProduit,
                    'quantite' => (int) $ligne->quantite,
                ],
                $donnees->lignes,
            )
            : [];

        $produitsInitiauxParId = [];
        $stocksInitiauxParId = [];

        if ([] !== $lignesInitiales) {
            $produitsInitiaux = $produitRepository->trouverParIdentifiants(array_column($lignesInitiales, 'idProduit'));

            foreach ($produitsInitiaux as $produitInitial) {
                $produitsInitiauxParId[(string) $produitInitial->getIdProduit()] = $produitInitial;
            }

            $stocksInitiauxParId = $stockRepository->trouverQuantitesParProduits($produitsInitiaux);
        }

        $nomClientInitial = null;

        if (null !== $donnees && null !== $donnees->idClient) {
            $clientInitial = $clientRepository->find($donnees->idClient);
            $nomClientInitial = $clientInitial?->getNom();
        }
```

Puis modifie le `return $this->render(...)` existant pour y ajouter les 4 nouvelles clés :

```php
        return $this->render('vente/vente-directe/formulaire.html.twig', [
            'donnees' => $donnees,
            'erreurs' => $erreurs,
            'nombreLignes' => self::NOMBRE_LIGNES_FORMULAIRE,
            'lignesInitiales' => $lignesInitiales,
            'produitsInitiauxParId' => $produitsInitiauxParId,
            'stocksInitiauxParId' => $stocksInitiauxParId,
            'nomClientInitial' => $nomClientInitial,
        ]);
```

**Note pour l'implémenteur** : vérifie le nom EXACT de la classe DTO de ligne (`LigneVenteDirecteCommande`,
confirmé dans `src/Application/Command/LigneVenteDirecteCommande.php` — champs `idProduit`/`quantite`) et
ajoute son `use` en haut du fichier si absent. Vérifie aussi que `ClientRepository`/`StockRepository` ne
sont pas déjà importés sous un autre alias.

- [ ] **Step 4: Corriger le template `vente-directe/formulaire.html.twig`**

Remplace :
```twig
        {% include 'vente/_champ_recherche_client.html.twig' with {
            nomChampCache: 'id_client',
            idClientInitial: donnees ? donnees.idClient : null,
            nomClientInitial: '',
        } %}
```
par :
```twig
        {% include 'vente/_champ_recherche_client.html.twig' with {
            nomChampCache: 'id_client',
            idClientInitial: donnees ? donnees.idClient : null,
            nomClientInitial: nomClientInitial ?? '',
        } %}
```

Et remplace :
```twig
        {% include 'vente/_tableau_lignes_produits.html.twig' with {
            nomChampLignes: 'lignes',
            lignesInitiales: [],
            produitsInitiaux: {},
            stocksInitiaux: {},
        } %}
```
par :
```twig
        {% include 'vente/_tableau_lignes_produits.html.twig' with {
            nomChampLignes: 'lignes',
            lignesInitiales: lignesInitiales ?? [],
            produitsInitiaux: produitsInitiauxParId ?? {},
            stocksInitiaux: stocksInitiauxParId ?? {},
        } %}
```

- [ ] **Step 5: Lancer, vérifier GREEN pour `VenteDirecteControllerTest`**

Run: `/Applications/MAMP/bin/php/php8.4.17/bin/php -d memory_limit=1G bin/phpunit tests/Integration/VenteDirecteControllerTest.php`

- [ ] **Step 6: Reproduire EXACTEMENT le même correctif pour `LivraisonSansBonCommandeController`**

Même Steps 1 à 5, appliqués à `src/Controller/Vente/LivraisonSansBonCommandeController.php` et
`templates/vente/livraison-sans-bc/formulaire.html.twig` et
`tests/Integration/LivraisonSansBonCommandeControllerTest.php` — ce Cas 2 a EN PLUS `numProforma` (absent du
Cas 3), mais ça ne change rien à CE correctif précis (qui ne touche que lignes/client). Vérifie le nom exact
du DTO de ligne pour ce Cas (`LigneLivraisonSansBonCommandeCommande`, à confirmer dans
`src/Application/Command/LigneLivraisonSansBonCommandeCommande.php`) avant d'écrire la closure `array_map`.

- [ ] **Step 7: Lancer les deux fichiers de test ensemble, vérifier zéro régression**

Run: `/Applications/MAMP/bin/php/php8.4.17/bin/php -d memory_limit=1G bin/phpunit tests/Integration/VenteDirecteControllerTest.php tests/Integration/LivraisonSansBonCommandeControllerTest.php`

- [ ] **Step 8: Commit**

```bash
git add src/Controller/Vente/VenteDirecteController.php src/Controller/Vente/LivraisonSansBonCommandeController.php templates/vente/vente-directe/formulaire.html.twig templates/vente/livraison-sans-bc/formulaire.html.twig tests/Integration/VenteDirecteControllerTest.php tests/Integration/LivraisonSansBonCommandeControllerTest.php
git commit -m "fix(vente): préserve les lignes et le nom du client sur rejet de soumission (Cas 2/3, RG-VTE-10)"
```

---

## Task 8: Vérification finale — suite complète + lints + mise à jour du document de dette

**Files:** `docs/superpowers/dette-tests-formulaire-vente-dynamique.md` (mis à jour) ; aucune autre
modification.

- [ ] **Step 1: Lint container + Twig**

Run: `/Applications/MAMP/bin/php/php8.4.17/bin/php bin/console lint:container`
Run: `/Applications/MAMP/bin/php/php8.4.17/bin/php bin/console lint:twig templates`

- [ ] **Step 2: Suite complète**

Run: `/Applications/MAMP/bin/php/php8.4.17/bin/php -d memory_limit=1G bin/phpunit`
Expected: vert, hors flakiness pré-existante déjà documentée (`SAVEPOINT ... does not exist`, contention DB
avec une éventuelle session concurrente sur la même base — si rencontrée, relancer les fichiers un par un
pour confirmer que c'est bien cette flakiness connue et pas une régression réelle).

- [ ] **Step 3: Mettre à jour `docs/superpowers/dette-tests-formulaire-vente-dynamique.md`**

Marquer les 7 points traités comme RÉSOLU (avec référence aux nouveaux tests/commits), garder le point 8
(tests JS) explicitement ouvert avec la note « laissé de côté, décision du porteur de projet du 2026-08-30 ».

- [ ] **Step 4: Commit**

```bash
git add docs/superpowers/dette-tests-formulaire-vente-dynamique.md
git commit -m "docs: met à jour le document de dette de tests — 7 points résolus, tests JS laissés de côté"
```
