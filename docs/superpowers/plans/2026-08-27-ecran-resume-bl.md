# Écran de résumé BL (Cas 1/2/3) + extension Modifier/Supprimer — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Après validation d'un BL (Cas 1/2/3), afficher un écran de résumé avec Modifier/Supprimer/Nouveau, et lever la restriction ALC-only sur `modifier()`/`annuler()` en ajoutant la cascade Commande (suppression/resync) pour les Cas 2 non régularisé/Cas 3.

**Architecture:** Une méthode calculée `Commande::estAutoGenereeModifiable()` pilote un branchement dans les deux use cases existants (`ModifierAnnulerBonLivraisonUseCase` document-entier, `ModifierAnnulerLignesBonLivraisonCommunesUseCase` ligne-à-ligne) — cascade supprime/resynchronise la `Commande`/`LigneCde` auto-générées dans la même transaction. Le contrôleur perd sa restriction de type et gagne une route `resume()` de lecture seule ; les 3 contrôleurs de création y redirigent désormais.

**Tech Stack:** Symfony 8, Doctrine ORM/DBAL, PHPUnit (WebTestCase/KernelTestCase), Twig.

## Global Constraints

- CLAUDE.md règle 1 : aucune colonne ajoutée/modifiée sur les tables legacy — ce chantier n'en ajoute aucune.
- CLAUDE.md règle 3 : aucune logique métier dans les contrôleurs — `resume()` reste un simple GET de lecture, la cascade vit entièrement dans les use cases.
- CLAUDE.md règle 4 : `GestionnaireStock` seul écrivain de `Stock`/`MouvementStock` — la cascade Commande/LigneCde ne l'appelle jamais.
- CLAUDE.md règle 5 : chaque cascade reste dans la transaction déjà ouverte du use case appelant, jamais une transaction séparée.
- CLAUDE.md règle 6 : `AuditLog` immuable — uniquement `persist()`, jamais `remove()`/update.
- CLAUDE.md règle 7 : toute écriture Symfony porte `Application = 'SYMFONY'`.
- Spec de référence : `docs/superpowers/specs/2026-08-27-ecran-resume-bl-design.md` — toute décision déjà tranchée là n'est pas rediscutée ici.
- Après CHAQUE tâche : `export PATH="/Applications/MAMP/bin/php/php8.4.17/bin:$PATH"` puis lancer les tests indiqués dans la tâche avant de commiter.

---

### Task 1 : `Commande::estAutoGenereeModifiable()`

**Files:**
- Modify: `src/Domain/Entity/Commande.php`
- Test: `tests/Unit/Domain/Entity/CommandeTest.php` (créer si absent)

**Interfaces:**
- Produces: `Commande::estAutoGenereeModifiable(): bool` — utilisée par les Tasks 3 et 5.

- [ ] **Step 1: Vérifier si un test unitaire existe déjà pour `Commande`**

Run: `ls tests/Unit/Domain/Entity/ | grep -i Commande`

Si `CommandeTest.php` existe, l'ouvrir et ajouter les tests ci-dessous à la suite des méthodes existantes (même style que `testEstEnAttenteDeRegularisation...` s'il y en a). Sinon, créer le fichier avec le contenu du Step 2.

- [ ] **Step 2: Écrire le fichier de test (ou les 4 méthodes) — échoue d'abord**

```php
<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Entity;

use App\Domain\Entity\Commande;
use PHPUnit\Framework\TestCase;

final class CommandeTest extends TestCase
{
    public function testEstAutoGenereeModifiableEstFauxPourAlc(): void
    {
        $commande = new Commande();
        $commande->setType('ALC');
        $commande->setEstRegularise(false);

        self::assertFalse($commande->estAutoGenereeModifiable());
    }

    public function testEstAutoGenereeModifiableEstVraiPourSbcNonRegularise(): void
    {
        $commande = new Commande();
        $commande->setType('SBC');
        $commande->setEstRegularise(false);

        self::assertTrue($commande->estAutoGenereeModifiable());
    }

    public function testEstAutoGenereeModifiableEstFauxPourSbcRegularise(): void
    {
        $commande = new Commande();
        $commande->setType('SBC');
        $commande->setEstRegularise(true);

        self::assertFalse($commande->estAutoGenereeModifiable());
    }

    public function testEstAutoGenereeModifiableEstVraiPourVdMemeRegularise(): void
    {
        $commande = new Commande();
        $commande->setType('VD');
        $commande->setEstRegularise(true);

        self::assertTrue($commande->estAutoGenereeModifiable());
    }
}
```

- [ ] **Step 3: Lancer le test, vérifier qu'il échoue (méthode inexistante)**

Run: `export PATH="/Applications/MAMP/bin/php/php8.4.17/bin:$PATH" && php -d memory_limit=1G bin/phpunit tests/Unit/Domain/Entity/CommandeTest.php`
Expected: FAIL — `Call to undefined method App\Domain\Entity\Commande::estAutoGenereeModifiable()`

- [ ] **Step 4: Ajouter la méthode à `Commande.php`**

Dans `src/Domain/Entity/Commande.php`, juste après `estEnAttenteDeRegularisation()` (avant `getRefBonLivraison()`), ajouter :

```php
    /**
     * Vrai quand cette Commande a été auto-générée EN MÊME TEMPS que son
     * BonLivraison (Cas 2 SBC non régularisé, ou Cas 3 VD) — elle reste
     * alors liée au cycle de vie du BL : le supprimer/le modifier doit
     * supprimer/resynchroniser cette Commande en cascade (spec
     * 2026-08-27-ecran-resume-bl-design.md §3). Méthode CALCULÉE (CLAUDE.md
     * règle 8), aucune colonne ajoutée.
     *
     * Faux pour Cas 1 (`ALC`, Commande indépendante du cycle de vie du BL)
     * ET pour un SBC déjà régularisé (`EstRegularise=true`) : une fois
     * régularisée, la Commande porte le vrai numéro de BC du client et n'a
     * plus de raison d'être liée au BL qui l'a fait naître — traitée comme
     * le Cas 1 (décision explicite, spec §1).
     */
    public function estAutoGenereeModifiable(): bool
    {
        if ('VD' === $this->type) {
            return true;
        }

        return 'SBC' === $this->type && false === $this->estRegularise;
    }
```

- [ ] **Step 5: Relancer le test, vérifier qu'il passe**

Run: `php -d memory_limit=1G bin/phpunit tests/Unit/Domain/Entity/CommandeTest.php`
Expected: PASS (4 tests)

- [ ] **Step 6: Commit**

```bash
git add src/Domain/Entity/Commande.php tests/Unit/Domain/Entity/CommandeTest.php
git commit -m "feat(vente): Commande::estAutoGenereeModifiable() — pilote la cascade Cas 2/3"
```

---

### Task 2 : `LigneCdeRepository::trouverParCommande()`

**Files:**
- Modify: `src/Infrastructure/Repository/LigneCdeRepository.php`
- Test: `tests/Integration/LigneCdeRepositoryTest.php` (créer si absent — vérifier d'abord)

**Interfaces:**
- Consumes: aucune (repository autonome).
- Produces: `LigneCdeRepository::trouverParCommande(Commande $commande): list<LigneCde>` — utilisée par les Tasks 3 et 5.

- [ ] **Step 1: Vérifier l'existence d'un test de repository**

Run: `ls tests/Integration/ | grep -i LigneCdeRepository`

- [ ] **Step 2: Écrire le test (KernelTestCase, transaction DBAL rollback)**

Créer (ou compléter) `tests/Integration/LigneCdeRepositoryTest.php` :

```php
<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerCommandeCommande;
use App\Application\Command\CreerModifierProduitCommande;
use App\Application\Command\LigneCommandeCommande;
use App\Application\UseCase\CreerCommandeUseCase;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Domain\Entity\Client;
use App\Domain\Entity\Commande;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use App\Infrastructure\Repository\LigneCdeRepository;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class LigneCdeRepositoryTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private LigneCdeRepository $ligneCdeRepository;

    private CreerCommandeUseCase $creerCommandeUseCase;

    private CreerModifierProduitUseCase $creerProduitUseCase;

    private Magasin $magasin1;

    private Client $client;

    private int $compteur = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->ligneCdeRepository = self::getContainer()->get(LigneCdeRepository::class);
        $this->creerCommandeUseCase = self::getContainer()->get(CreerCommandeUseCase::class);
        $this->creerProduitUseCase = self::getContainer()->get(CreerModifierProduitUseCase::class);

        $this->connection->beginTransaction();

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        $this->magasin1 = $magasin1;

        $client = new Client();
        $client->setNom('Client test LigneCdeRepository');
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

    public function testTrouverParCommandeRetourneToutesLesLignesDeCetteCommande(): void
    {
        $produit1 = $this->creerProduitJetable();
        $produit2 = $this->creerProduitJetable();

        $commande = new CreerCommandeCommande(
            idClient: $this->client->getIdClient(),
            idMagasin: null,
            commun: false,
            dateCommande: new \DateTimeImmutable('2026-02-01'),
            numeroBonCommande: $this->numeroJetable('BC'),
            lignes: [
                new LigneCommandeCommande(idProduit: (string) $produit1->getIdProduit(), quantite: '5'),
                new LigneCommandeCommande(idProduit: (string) $produit2->getIdProduit(), quantite: '3'),
            ],
        );
        $commandeEntite = $this->creerCommandeUseCase->execute($commande, 'testeur.ligne-cde-repo')->commande;

        $lignes = $this->ligneCdeRepository->trouverParCommande($commandeEntite);

        self::assertCount(2, $lignes);
    }

    public function testTrouverParCommandeRetourneVideSiAucuneLigne(): void
    {
        $commandeVide = new Commande();
        $commandeVide->setType('SBC');
        $commandeVide->setClient($this->client);
        $commandeVide->setIdMagasin('1');
        $commandeVide->setSaisiLe(new \DateTimeImmutable());
        $commandeVide->setModifiePar('testeur');
        $this->entityManager->persist($commandeVide);
        $this->entityManager->flush();

        self::assertSame([], $this->ligneCdeRepository->trouverParCommande($commandeVide));
    }

    private function creerProduitJetable(): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: $this->numeroJetable('LCR'),
            libelle: 'Produit test LigneCdeRepository',
            description: null,
            idMagasin: $this->magasin1->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.ligne-cde-repo')->produit;
    }

    private function numeroJetable(string $prefixe): string
    {
        return sprintf('%s-%s%02d', $prefixe, substr(uniqid(), -10), $this->compteur++);
    }
}
```

- [ ] **Step 3: Lancer le test, vérifier qu'il échoue**

Run: `php -d memory_limit=1G bin/phpunit tests/Integration/LigneCdeRepositoryTest.php`
Expected: FAIL — `Call to undefined method App\Infrastructure\Repository\LigneCdeRepository::trouverParCommande()`

- [ ] **Step 4: Ajouter la méthode**

Dans `src/Infrastructure/Repository/LigneCdeRepository.php`, après `quantiteCommandeeParProduit()` :

```php

    /**
     * Toutes les lignes d'une commande donnée — nécessaire à la
     * resynchronisation des `LigneCde` d'un BC auto-généré (Cas 2 non
     * régularisé/Cas 3, `ModifierAnnulerBonLivraisonUseCase`/
     * `ModifierAnnulerLignesBonLivraisonCommunesUseCase`), même patron que
     * `LigneBLRepository::trouverParBonLivraison()`.
     *
     * @return list<LigneCde>
     */
    public function trouverParCommande(Commande $commande): array
    {
        return $this->createQueryBuilder('l')
            ->andWhere('l.commande = :commande')
            ->setParameter('commande', $commande)
            ->getQuery()
            ->getResult();
    }
```

- [ ] **Step 5: Relancer le test, vérifier qu'il passe**

Run: `php -d memory_limit=1G bin/phpunit tests/Integration/LigneCdeRepositoryTest.php`
Expected: PASS (2 tests)

- [ ] **Step 6: Commit**

```bash
git add src/Infrastructure/Repository/LigneCdeRepository.php tests/Integration/LigneCdeRepositoryTest.php
git commit -m "feat(vente): LigneCdeRepository::trouverParCommande() — nécessaire à la resync Cas 2/3"
```

---

### Task 3 : Cascade dans `ModifierAnnulerBonLivraisonUseCase` (document entier)

**Files:**
- Modify: `src/Application/UseCase/ModifierAnnulerBonLivraisonUseCase.php`

**Interfaces:**
- Consumes: `Commande::estAutoGenereeModifiable(): bool` (Task 1), `LigneCdeRepository::trouverParCommande(Commande): list<LigneCde>` (Task 2), `LigneBLRepository::trouverParBonLivraison(BonLivraison): list<LigneBL>` (déjà existant).
- Produces: comportement de cascade — pas de nouvelle interface publique, `execute()` garde exactement sa signature actuelle.

- [ ] **Step 1: Ajouter les imports et le constructeur**

En tête de `src/Application/UseCase/ModifierAnnulerBonLivraisonUseCase.php`, ajouter aux `use` existants (après `use App\Domain\Entity\BonLivraison;`) :

```php
use App\Domain\Entity\Commande;
use App\Domain\Entity\LigneCde;
```

et après `use App\Infrastructure\Repository\BonLivraisonRepository;` :

```php
use App\Infrastructure\Repository\LigneCdeRepository;
```

Dans le constructeur, ajouter le paramètre (après `private readonly LigneBLRepository $ligneBLRepository,`) :

```php
        private readonly LigneCdeRepository $ligneCdeRepository,
```

- [ ] **Step 2: Ajouter la relecture sous verrou pessimiste de `Commande`**

Remplacer :

```php
            $commandeOrigine = $bonLivraison->getCommande();
            $clientOrigine = $commandeOrigine?->getClient();
```

par :

```php
            $commandeOrigine = $bonLivraison->getCommande();

            // Protection TOCTOU supplémentaire (spec 2026-08-27 §4a) :
            // relecture sous verrou pessimiste, DANS la transaction, AVANT
            // de décider si la Commande doit être supprimée/resynchronisée
            // en cascade — évite de supprimer une Commande qui vient d'être
            // régularisée en concurrence par un autre utilisateur (même
            // famille de risque que le fix I-2 sur le verrou de
            // BonLivraison ci-dessus).
            if (null !== $commandeOrigine) {
                $commandeVerrouillee = $this->entityManager->find(
                    Commande::class,
                    $commandeOrigine->getIdCommande(),
                    LockMode::PESSIMISTIC_WRITE,
                );

                if ($commandeVerrouillee instanceof Commande) {
                    $commandeOrigine = $commandeVerrouillee;
                }
            }

            $clientOrigine = $commandeOrigine?->getClient();
```

- [ ] **Step 3: Brancher la cascade sur les étapes ④/⑤ (T13) et le bloc T14**

Remplacer le bloc complet :

```php
            $nouveauBonLivraison = null;
            if (null !== $nouvellesValeurs && null !== $commandeOrigine) {
                $resultat = $this->validerBonLivraisonUseCase->executeCoeur($commandeOrigine, $nouvellesValeurs, $utilisateur);
                $nouveauBonLivraison = $resultat->bonLivraison;

                // RG-VTE-28 : NumFacture/NumProforma/DateLivraison reportés
                // explicitement, même transaction — filet de sécurité
                // défensif redondant avec le report déjà fait par le
                // contrôleur (voir docblock de la classe, fix I-1).
                $nouveauBonLivraison->setNumFacture($numFactureOrigine);
                $nouveauBonLivraison->setNumProforma($numProformaOrigine);

                // Fix round 2 (revue finale whole-branch) : contrairement à
                // NumFacture/NumProforma (NULL → NULL est le comportement
                // voulu, aucune contrainte `NotBlank` dessus), le report de
                // `dateLivraison` doit rester CONDITIONNEL. Le contrôleur
                // (`BonLivraisonController::modifier()`) pose volontairement
                // `dateLivraison: $bonLivraison->getDateLivraison() ?? new
                // \DateTimeImmutable()` avant d'appeler ce use case —
                // repli nécessaire car `ValiderBonLivraisonCommande` porte
                // `Assert\NotBlank` sur ce champ, et un `BonLivraison`
                // legacy (cohabitation WinDev) peut avoir `DateLivraison`
                // NULL en base. Écraser inconditionnellement avec
                // `$dateLivraisonOrigine` remettrait le champ à NULL dans ce
                // cas précis, au lieu de garder la valeur de repli déjà
                // posée par `executeCoeur()` — une régression, pas un filet
                // de sécurité. On ne réécrit donc que si l'origine n'est PAS
                // NULL ; sinon, on laisse la valeur déjà posée sur
                // `$nouveauBonLivraison` (celle transmise par le
                // contrôleur).
                if (null !== $dateLivraisonOrigine) {
                    $nouveauBonLivraison->setDateLivraison($dateLivraisonOrigine);
                }

                $this->entityManager->flush();
            } elseif (null !== $commandeOrigine) {
                // Fix I-4 (revue finale whole-branch, sous-lot ④) — RG-VTE-27 :
                // `RefBonLivraison` porte le numéro du DERNIER BL ÉMIS.
                // Après une annulation PURE (T14), le BL qui vient d'être
                // supprimé physiquement (étape ③ ci-dessus) n'est plus ce
                // dernier BL. Option (a) retenue (voir docblock de la
                // classe pour la décision (a)/(b)/(c) et sa justification) :
                // reporter le numéro du BL restant le plus RÉCEMMENT créé
                // pour cette commande s'il en reste un, sinon `null`.
                $bonLivraisonRestant = $this->bonLivraisonRepository->trouverLePlusRecentPourCommande($commandeOrigine);
                $commandeOrigine->setRefBonLivraison($bonLivraisonRestant?->getNumBonLivraison());
                $this->entityManager->flush();
            }
```

par :

```php
            $nouveauBonLivraison = null;
            if (null !== $nouvellesValeurs && null !== $commandeOrigine) {
                $resultat = $this->validerBonLivraisonUseCase->executeCoeur($commandeOrigine, $nouvellesValeurs, $utilisateur);
                $nouveauBonLivraison = $resultat->bonLivraison;

                // RG-VTE-28 : NumFacture/NumProforma/DateLivraison reportés
                // explicitement, même transaction — filet de sécurité
                // défensif redondant avec le report déjà fait par le
                // contrôleur (voir docblock de la classe, fix I-1).
                $nouveauBonLivraison->setNumFacture($numFactureOrigine);
                $nouveauBonLivraison->setNumProforma($numProformaOrigine);

                // Fix round 2 (revue finale whole-branch) : contrairement à
                // NumFacture/NumProforma (NULL → NULL est le comportement
                // voulu, aucune contrainte `NotBlank` dessus), le report de
                // `dateLivraison` doit rester CONDITIONNEL — voir le
                // docblock de la classe pour l'explication complète.
                if (null !== $dateLivraisonOrigine) {
                    $nouveauBonLivraison->setDateLivraison($dateLivraisonOrigine);
                }

                $this->entityManager->flush();

                // Cascade Commande (spec 2026-08-27-ecran-resume-bl-design.md
                // §4a) : Cas 2 SBC non régularisé/Cas 3 VD uniquement — les
                // LigneCde du BC auto-généré doivent toujours refléter les
                // LigneBL actuelles (RG-VTE-05), y compris après une
                // modification du BL.
                if ($commandeOrigine->estAutoGenereeModifiable()) {
                    $this->resynchroniserLigneCde($commandeOrigine, $nouveauBonLivraison, $utilisateur);
                }
            } elseif (null !== $commandeOrigine) {
                if ($commandeOrigine->estAutoGenereeModifiable()) {
                    // Cascade Commande (spec 2026-08-27-ecran-resume-bl-design.md
                    // §4a) : annulation Cas 2 SBC non régularisé/Cas 3 VD —
                    // le BC auto-généré n'a plus de raison d'être sans le BL
                    // qui l'a fait naître (risque de « commande fantôme »,
                    // handoff 2026-08-24 §6.1) : suppression en cascade,
                    // même transaction.
                    $this->supprimerCommandeAutoGenereeEnCascade($commandeOrigine, $utilisateur);
                } else {
                    // Fix I-4 (revue finale whole-branch, sous-lot ④) —
                    // RG-VTE-27 : `RefBonLivraison` porte le numéro du
                    // DERNIER BL ÉMIS. S'applique au Cas 1 (ALC) ET au SBC
                    // déjà régularisé (identité métier propre, traité comme
                    // le Cas 1 — décision spec §1) : reporter le numéro du
                    // BL restant le plus RÉCEMMENT créé pour cette commande
                    // s'il en reste un, sinon `null`.
                    $bonLivraisonRestant = $this->bonLivraisonRepository->trouverLePlusRecentPourCommande($commandeOrigine);
                    $commandeOrigine->setRefBonLivraison($bonLivraisonRestant?->getNumBonLivraison());
                    $this->entityManager->flush();
                }
            }
```

- [ ] **Step 4: Ajouter les deux méthodes privées de cascade**

Après la méthode `journaliserSuppression()` existante (juste avant l'accolade fermante de la classe), ajouter :

```php

    /**
     * Cascade Commande — modification (T13, spec
     * 2026-08-27-ecran-resume-bl-design.md §4a). Resync complet : les
     * anciennes `LigneCde` sont supprimées et recréées à l'identique des
     * `LigneBL` du `BonLivraison` recréé — même transformation qu'à la
     * création initiale par `ValiderLivraisonSansBonCommandeUseCase`/
     * `ValiderVenteDirecteUseCase` (produit/quantité recopiés, aucun
     * contrôle de dépassement : le BC suit désormais le BL).
     */
    private function resynchroniserLigneCde(Commande $commande, BonLivraison $nouveauBonLivraison, string $utilisateur): void
    {
        $anciennesLignes = $this->ligneCdeRepository->trouverParCommande($commande);
        foreach ($anciennesLignes as $ancienneLigne) {
            $this->entityManager->remove($ancienneLigne);
        }
        $this->entityManager->flush();

        $nouvellesLignesBL = $this->ligneBLRepository->trouverParBonLivraison($nouveauBonLivraison);
        foreach ($nouvellesLignesBL as $ligneBL) {
            $ligneCde = new LigneCde();
            $ligneCde->setCommande($commande);
            $ligneCde->setProduit($this->produitDeLaLigne($ligneBL));
            $ligneCde->setReference($ligneBL->getReference());
            $ligneCde->setLibProd($ligneBL->getLibProd());
            $ligneCde->setQuantite((int) $ligneBL->getQuantite());

            $this->entityManager->persist($ligneCde);
        }
        $this->entityManager->flush();

        $this->journaliserResyncLigneCde($commande, $nouvellesLignesBL, $utilisateur);
    }

    /**
     * Cascade Commande — annulation (T14, spec
     * 2026-08-27-ecran-resume-bl-design.md §4a). Supprime la Commande
     * auto-générée et ses `LigneCde` dans la MÊME transaction que la
     * suppression du BL — snapshot `AuditLog` AVANT suppression (même
     * patron que `journaliserSuppression()` pour le BL).
     */
    private function supprimerCommandeAutoGenereeEnCascade(Commande $commande, string $utilisateur): void
    {
        $lignesCde = $this->ligneCdeRepository->trouverParCommande($commande);

        $this->journaliserSuppressionCommande($commande, $lignesCde, $utilisateur);

        foreach ($lignesCde as $ligneCde) {
            $this->entityManager->remove($ligneCde);
        }
        $this->entityManager->flush();

        $this->entityManager->remove($commande);
        $this->entityManager->flush();
    }

    /**
     * @param list<LigneCde> $lignes
     */
    private function journaliserSuppressionCommande(Commande $commande, array $lignes, string $utilisateur): void
    {
        $entree = $this->auditTrail->construire(
            action: Action::SUPPRESSION,
            utilisateur: $utilisateur,
            application: self::APPLICATION,
            entite: 'Commande',
            idEntite: $commande->getIdCommande(),
            numDocument: $commande->getNumeroBonCommande(),
            idMagasin: $commande->getIdMagasin(),
            motif: 'Annulation BC auto-généré (Cas 2/3 non régularisé)',
            anciennesValeurs: [
                'idClient' => $commande->getClient()?->getIdClient(),
                'type' => $commande->getType(),
                'numeroBonCommande' => $commande->getNumeroBonCommande(),
                'lignes' => array_map(
                    static fn (LigneCde $ligne): array => [
                        'idProduit' => $ligne->getProduit()?->getIdProduit(),
                        'reference' => $ligne->getReference(),
                        'libProd' => $ligne->getLibProd(),
                        'quantite' => $ligne->getQuantite(),
                    ],
                    $lignes,
                ),
            ],
        );

        $this->entityManager->persist($entree);
        $this->entityManager->flush();
    }

    /**
     * @param list<LigneBL> $lignesBL
     */
    private function journaliserResyncLigneCde(Commande $commande, array $lignesBL, string $utilisateur): void
    {
        $entree = $this->auditTrail->construire(
            action: Action::MODIFICATION,
            utilisateur: $utilisateur,
            application: self::APPLICATION,
            entite: 'Commande',
            idEntite: $commande->getIdCommande(),
            numDocument: $commande->getNumeroBonCommande(),
            idMagasin: $commande->getIdMagasin(),
            motif: 'Resynchronisation LigneCde après modification du BL (Cas 2/3 non régularisé)',
            nouvellesValeurs: [
                'lignes' => array_map(
                    static fn (LigneBL $ligne): array => [
                        'idProduit' => $ligne->getProduit()?->getIdProduit(),
                        'reference' => $ligne->getReference(),
                        'libProd' => $ligne->getLibProd(),
                        'quantite' => $ligne->getQuantite(),
                    ],
                    $lignesBL,
                ),
            ],
        );

        $this->entityManager->persist($entree);
        $this->entityManager->flush();
    }
```

- [ ] **Step 5: Vérifier que le fichier compile et que la suite existante ne régresse pas**

Run: `php -d memory_limit=1G bin/phpunit tests/Integration/ModifierAnnulerBonLivraisonUseCaseTest.php`
Expected: PASS (tous les tests existants, aucun test de cascade encore écrit — Task 4 les ajoute)

- [ ] **Step 6: Commit**

```bash
git add src/Application/UseCase/ModifierAnnulerBonLivraisonUseCase.php
git commit -m "feat(vente): cascade Commande dans ModifierAnnulerBonLivraisonUseCase (Cas 2/3 non régularisé)"
```

---

### Task 4 : Tests de cascade — `ModifierAnnulerBonLivraisonUseCaseTest`

**Files:**
- Modify: `tests/Integration/ModifierAnnulerBonLivraisonUseCaseTest.php`

**Interfaces:**
- Consumes: `ModifierAnnulerBonLivraisonUseCase::execute()` (signature inchangée), `ValiderVenteDirecteUseCase`, `ValiderLivraisonSansBonCommandeUseCase`, `RegulariserCommandeUseCase::execute(Commande, RegulariserCommandeCommande, string): Commande`.

- [ ] **Step 1: Ajouter les imports et propriétés nécessaires**

En tête du fichier, ajouter aux `use` existants :

```php
use App\Application\Command\LigneLivraisonSansBonCommandeCommande;
use App\Application\Command\LigneVenteDirecteCommande;
use App\Application\Command\RegulariserCommandeCommande;
use App\Application\Command\ValiderLivraisonSansBonCommandeCommande;
use App\Application\Command\ValiderVenteDirecteCommande;
use App\Application\UseCase\RegulariserCommandeUseCase;
use App\Application\UseCase\ValiderLivraisonSansBonCommandeUseCase;
use App\Application\UseCase\ValiderVenteDirecteUseCase;
```

Dans la classe, ajouter les propriétés (après `private ValiderBonLivraisonUseCase $validerBonLivraisonUseCase;`) :

```php
    private ValiderVenteDirecteUseCase $validerVenteDirecteUseCase;

    private ValiderLivraisonSansBonCommandeUseCase $validerLivraisonSansBonCommandeUseCase;

    private RegulariserCommandeUseCase $regulariserCommandeUseCase;
```

Dans `setUp()`, après `$this->validerBonLivraisonUseCase = self::getContainer()->get(ValiderBonLivraisonUseCase::class);` :

```php
        $this->validerVenteDirecteUseCase = self::getContainer()->get(ValiderVenteDirecteUseCase::class);
        $this->validerLivraisonSansBonCommandeUseCase = self::getContainer()->get(ValiderLivraisonSansBonCommandeUseCase::class);
        $this->regulariserCommandeUseCase = self::getContainer()->get(RegulariserCommandeUseCase::class);
```

- [ ] **Step 2: Écrire les tests de cascade — annulation**

Ajouter à la fin de la classe (avant la section fixtures, ou juste avant `private function creerCommandeJetable`) :

```php
    // -----------------------------------------------------------------
    // Cascade Commande (spec 2026-08-27-ecran-resume-bl-design.md §4a).
    // -----------------------------------------------------------------

    public function testAnnulerUnBlVenteDirecteSupprimeLaCommandeEtSesLigneCdeEnCascade(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 10);
        $bonLivraison = $this->validerVenteDirecteJetable($produit, 5);
        $idCommande = $bonLivraison->getCommande()?->getIdCommande();
        self::assertNotNull($idCommande);

        $this->useCase->execute($bonLivraison, null, 'testeur.cascade-vd-annuler');

        $commandeApres = $this->connection->fetchAssociative('SELECT * FROM Commande WHERE IDCommande = ?', [$idCommande]);
        self::assertFalse($commandeApres, 'La Commande auto-générée (VD) doit avoir été supprimée en cascade.');

        $lignesCdeApres = $this->connection->fetchAllAssociative('SELECT * FROM LigneCde WHERE IDCommande = ?', [$idCommande]);
        self::assertCount(0, $lignesCdeApres, 'Les LigneCde doivent avoir été supprimées en cascade.');
    }

    public function testAnnulerUnBlSbcNonRegulariseSupprimeLaCommandeEnCascade(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 10);
        $bonLivraison = $this->validerLivraisonSansBonCommandeJetable($produit, 5);
        $idCommande = $bonLivraison->getCommande()?->getIdCommande();
        self::assertNotNull($idCommande);

        $this->useCase->execute($bonLivraison, null, 'testeur.cascade-sbc-annuler');

        $commandeApres = $this->connection->fetchAssociative('SELECT * FROM Commande WHERE IDCommande = ?', [$idCommande]);
        self::assertFalse($commandeApres, 'La Commande auto-générée (SBC non régularisé) doit avoir été supprimée en cascade.');
    }

    public function testAnnulerUnBlSbcRegulariseNeSupprimePasLaCommande(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 10);
        $bonLivraison = $this->validerLivraisonSansBonCommandeJetable($produit, 5);
        $commande = $bonLivraison->getCommande();
        self::assertNotNull($commande);
        $idCommande = $commande->getIdCommande();

        $this->regulariserCommandeUseCase->execute(
            $commande,
            new RegulariserCommandeCommande(numeroBonCommande: 'BC-REEL-'.substr(uniqid(), -8)),
            'testeur.cascade-sbc-regularise',
        );

        $this->useCase->execute($bonLivraison, null, 'testeur.cascade-sbc-regularise-annuler');

        $commandeApres = $this->connection->fetchAssociative('SELECT * FROM Commande WHERE IDCommande = ?', [$idCommande]);
        self::assertNotFalse($commandeApres, 'Une Commande régularisée doit être traitée comme le Cas 1 : jamais supprimée en cascade.');
    }

    public function testAnnulerUnBlAlcNeSupprimePasLaCommande(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 10);
        $commande = $this->creerCommandeJetable($produit, 5, false);
        $idCommande = $commande->getIdCommande();
        $bonLivraison = $this->validerBLJetable($commande, $this->numeroJetable('BL'), [$produit->getIdProduit() => '5']);

        $this->useCase->execute($bonLivraison, null, 'testeur.cascade-alc-annuler');

        $commandeApres = $this->connection->fetchAssociative('SELECT * FROM Commande WHERE IDCommande = ?', [$idCommande]);
        self::assertNotFalse($commandeApres, 'Non-régression : une Commande Cas 1 (ALC) ne doit jamais être supprimée en cascade.');
    }

    public function testModifierUnBlVenteDirecteResynchroniseLesLigneCde(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 20);
        $bonLivraison = $this->validerVenteDirecteJetable($produit, 5);
        $commande = $bonLivraison->getCommande();
        self::assertNotNull($commande);

        $nouvellesValeurs = new ValiderBonLivraisonCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idCommande: $commande->getIdCommande(),
            numBonLivraison: $bonLivraison->getNumBonLivraison(),
            lignes: [new LigneBonLivraisonCommande(idProduit: (string) $produit->getIdProduit(), quantite: '8')],
        );

        $this->useCase->execute($bonLivraison, $nouvellesValeurs, 'testeur.cascade-vd-modifier');

        $ligneCdeApres = $this->connection->fetchAllAssociative('SELECT * FROM LigneCde WHERE IDCommande = ?', [$commande->getIdCommande()]);
        self::assertCount(1, $ligneCdeApres);
        self::assertSame('8', (string) $ligneCdeApres[0]['Quantité'], 'La LigneCde doit refléter la nouvelle quantité livrée (RG-VTE-05).');
    }

    public function testModifierUnBlSbcRegulariseNeTouchePasLesLigneCde(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 20);
        $bonLivraison = $this->validerLivraisonSansBonCommandeJetable($produit, 5);
        $commande = $bonLivraison->getCommande();
        self::assertNotNull($commande);

        $this->regulariserCommandeUseCase->execute(
            $commande,
            new RegulariserCommandeCommande(numeroBonCommande: 'BC-REEL-'.substr(uniqid(), -8)),
            'testeur.cascade-sbc-regularise-modifier',
        );

        $ligneCdeAvant = $this->connection->fetchAllAssociative('SELECT * FROM LigneCde WHERE IDCommande = ?', [$commande->getIdCommande()]);
        self::assertCount(1, $ligneCdeAvant);
        self::assertSame('5', (string) $ligneCdeAvant[0]['Quantité']);

        $nouvellesValeurs = new ValiderBonLivraisonCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idCommande: $commande->getIdCommande(),
            numBonLivraison: $bonLivraison->getNumBonLivraison(),
            lignes: [new LigneBonLivraisonCommande(idProduit: (string) $produit->getIdProduit(), quantite: '2')],
        );

        $this->useCase->execute($bonLivraison, $nouvellesValeurs, 'testeur.cascade-sbc-regularise-modifier');

        $ligneCdeApres = $this->connection->fetchAllAssociative('SELECT * FROM LigneCde WHERE IDCommande = ?', [$commande->getIdCommande()]);
        self::assertCount(1, $ligneCdeApres);
        self::assertSame('5', (string) $ligneCdeApres[0]['Quantité'], 'Une Commande régularisée garde ses LigneCde d\'origine : jamais resynchronisées.');
    }

    /**
     * Fix C-1 (repris de BonLivraisonModificationControllerTest, spec §5) :
     * `validerVenteDirecteJetable()`/`validerLivraisonSansBonCommandeJetable()`
     * — mêmes fixtures que le use case de création, adaptées à ce fichier.
     */
    private function validerVenteDirecteJetable(Produit $produit, int $quantite): BonLivraison
    {
        $donnees = new ValiderVenteDirecteCommande(
            numFacture: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idClient: $this->client->getIdClient(),
            commun: false,
            numBonLivraison: $this->numeroJetable('BLVD'),
            lignes: [new LigneVenteDirecteCommande(idProduit: (string) $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        return $this->validerVenteDirecteUseCase->execute($donnees, 'testeur.cascade')->bonLivraison;
    }

    private function validerLivraisonSansBonCommandeJetable(Produit $produit, int $quantite): BonLivraison
    {
        $donnees = new ValiderLivraisonSansBonCommandeCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idClient: $this->client->getIdClient(),
            commun: false,
            numBonLivraison: $this->numeroJetable('BLSBC'),
            lignes: [new LigneLivraisonSansBonCommandeCommande(idProduit: (string) $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        return $this->validerLivraisonSansBonCommandeUseCase->execute($donnees, 'testeur.cascade')->bonLivraison;
    }
```

Vérifier le nom exact des méthodes fixtures déjà existantes dans ce fichier (`validerBLJetable`, `creerCommandeJetable`, `creerProduitJetable`, `approvisionnerJetable`, `numeroJetable`) avant d'ajouter — ne pas les dupliquer si elles existent déjà avec un nom légèrement différent (vérifier par `grep -n "private function" tests/Integration/ModifierAnnulerBonLivraisonUseCaseTest.php`).

- [ ] **Step 3: Lancer les nouveaux tests, vérifier qu'ils passent**

Run: `php -d memory_limit=1G bin/phpunit tests/Integration/ModifierAnnulerBonLivraisonUseCaseTest.php --filter Cascade`
Expected: PASS (6 tests) — si la commande `--filter` ne matche rien à cause du nommage, lancer le fichier complet.

Run: `php -d memory_limit=1G bin/phpunit tests/Integration/ModifierAnnulerBonLivraisonUseCaseTest.php`
Expected: PASS (tous les tests, anciens + nouveaux)

- [ ] **Step 4: Commit**

```bash
git add tests/Integration/ModifierAnnulerBonLivraisonUseCaseTest.php
git commit -m "test(vente): couvre la cascade Commande de ModifierAnnulerBonLivraisonUseCase (Cas 2/3)"
```

---

### Task 5 : Resync dans `ModifierAnnulerLignesBonLivraisonCommunesUseCase` (ligne-à-ligne)

**Files:**
- Modify: `src/Application/UseCase/ModifierAnnulerLignesBonLivraisonCommunesUseCase.php`

**Interfaces:**
- Consumes: `Commande::estAutoGenereeModifiable()` (Task 1), `LigneCdeRepository::trouverParCommande()` (Task 2, déjà injecté dans cette classe).

- [ ] **Step 1: Ajouter l'import `LigneCde`**

En tête du fichier, après `use App\Domain\Entity\LigneBL;` :

```php
use App\Domain\Entity\LigneCde;
```

(`LigneCdeRepository` est déjà injecté dans le constructeur de cette classe — vérifié, aucun changement de constructeur nécessaire ici.)

- [ ] **Step 2: Brancher la resync après le « touch » de l'en-tête**

Remplacer :

```php
            // « Touch » de l'en-tête : ses LIGNES viennent de changer, même
            // si l'en-tête lui-même n'est jamais recréé ici (décision
            // documentée dans le rapport de tâche — aucune règle ne
            // l'impose explicitement pour ce mécanisme ligne à ligne, mais
            // laisser ModifiePar/ModifiéLe périmés serait trompeur).
            $bonLivraison->setModifiePar($identifiantLegacyModifiePar);
            $bonLivraison->setModifieLe(new \DateTimeImmutable());
            $this->entityManager->flush();

            $connexion->commit();
```

par :

```php
            // « Touch » de l'en-tête : ses LIGNES viennent de changer, même
            // si l'en-tête lui-même n'est jamais recréé ici (décision
            // documentée dans le rapport de tâche — aucune règle ne
            // l'impose explicitement pour ce mécanisme ligne à ligne, mais
            // laisser ModifiePar/ModifiéLe périmés serait trompeur).
            $bonLivraison->setModifiePar($identifiantLegacyModifiePar);
            $bonLivraison->setModifieLe(new \DateTimeImmutable());
            $this->entityManager->flush();

            // Cascade Commande (spec 2026-08-27-ecran-resume-bl-design.md
            // §4b) : Cas 2 SBC non régularisé/Cas 3 VD uniquement, sur un BL
            // `commun` — même après un edit PARTIEL (un seul magasinier), le
            // BC auto-généré doit refléter l'INTÉGRALITÉ des LigneBL
            // actuelles (les deux magasins), pas seulement le périmètre de
            // l'acteur courant. Décision explicite (spec §1) : jamais de
            // suppression de la Commande dans ce mode — l'en-tête BL n'est
            // jamais supprimé ici.
            if ($commande->estAutoGenereeModifiable()) {
                $this->resynchroniserLigneCde($commande, $bonLivraison, $utilisateur);
            }

            $connexion->commit();
```

- [ ] **Step 3: Ajouter la méthode privée de resync**

Après la méthode `journaliserCreation()` existante (juste avant l'accolade fermante de la classe), ajouter :

```php

    /**
     * Cascade Commande — resync ligne-à-ligne (spec
     * 2026-08-27-ecran-resume-bl-design.md §4b). Contrairement à
     * `ModifierAnnulerBonLivraisonUseCase::resynchroniserLigneCde()`
     * (document entier), part de TOUTES les `LigneBL` actuelles du BL — pas
     * seulement celles du périmètre de l'acteur courant — puisqu'un seul
     * magasinier peut avoir agi mais le BC doit refléter le document
     * entier.
     */
    private function resynchroniserLigneCde(Commande $commande, BonLivraison $bonLivraison, string $utilisateur): void
    {
        $anciennesLignes = $this->ligneCdeRepository->trouverParCommande($commande);
        foreach ($anciennesLignes as $ancienneLigne) {
            $this->entityManager->remove($ancienneLigne);
        }
        $this->entityManager->flush();

        $toutesLesLignesBL = $this->ligneBLRepository->trouverParBonLivraison($bonLivraison);
        foreach ($toutesLesLignesBL as $ligneBL) {
            $ligneCde = new LigneCde();
            $ligneCde->setCommande($commande);
            $ligneCde->setProduit($this->produitDeLaLigne($ligneBL));
            $ligneCde->setReference($ligneBL->getReference());
            $ligneCde->setLibProd($ligneBL->getLibProd());
            $ligneCde->setQuantite((int) $ligneBL->getQuantite());

            $this->entityManager->persist($ligneCde);
        }
        $this->entityManager->flush();

        $entree = $this->auditTrail->construire(
            action: Action::MODIFICATION,
            utilisateur: $utilisateur,
            application: self::APPLICATION,
            entite: 'Commande',
            idEntite: $commande->getIdCommande(),
            numDocument: $commande->getNumeroBonCommande(),
            idMagasin: $commande->getIdMagasin(),
            motif: 'Resynchronisation LigneCde après modification ligne à ligne du BL commun (Cas 2/3 non régularisé)',
            nouvellesValeurs: [
                'lignes' => array_map(
                    static fn (LigneBL $ligne): array => [
                        'idProduit' => $ligne->getProduit()?->getIdProduit(),
                        'reference' => $ligne->getReference(),
                        'libProd' => $ligne->getLibProd(),
                        'quantite' => $ligne->getQuantite(),
                    ],
                    $toutesLesLignesBL,
                ),
            ],
        );

        $this->entityManager->persist($entree);
        $this->entityManager->flush();
    }
```

- [ ] **Step 4: Vérifier la non-régression**

Run: `php -d memory_limit=1G bin/phpunit tests/Integration/ModifierAnnulerLignesBonLivraisonCommunesUseCaseTest.php`
Expected: PASS (tous les tests existants — aucun test de cascade encore écrit, Task 6 les ajoute)

- [ ] **Step 5: Commit**

```bash
git add src/Application/UseCase/ModifierAnnulerLignesBonLivraisonCommunesUseCase.php
git commit -m "feat(vente): resync LigneCde dans ModifierAnnulerLignesBonLivraisonCommunesUseCase (BL commun Cas 2/3)"
```

---

### Task 6 : Tests de resync — `ModifierAnnulerLignesBonLivraisonCommunesUseCaseTest`

**Files:**
- Modify: `tests/Integration/ModifierAnnulerLignesBonLivraisonCommunesUseCaseTest.php`

**Interfaces:**
- Consumes: mêmes fixtures que Task 4 (adapter au fichier — vérifier d'abord les helpers déjà présents avec `grep -n "private function" tests/Integration/ModifierAnnulerLignesBonLivraisonCommunesUseCaseTest.php`).

- [ ] **Step 1: Explorer les fixtures existantes du fichier**

Run: `grep -n "private function\|class .*Test\|use App\\\\" tests/Integration/ModifierAnnulerLignesBonLivraisonCommunesUseCaseTest.php`

Ce fichier gère déjà des BL `commun` à deux lignes (magasin 1 + magasin 2) — repérer le nom exact de la fixture équivalente à `creerCommandeJetableMultiLignes()`/`validerBLJetable()` vues dans `BonLivraisonModificationControllerTest`, et le nom du use case testé (probablement `private ModifierAnnulerLignesBonLivraisonCommunesUseCase $useCase;`).

- [ ] **Step 2: Ajouter les imports et propriétés pour créer un BL `commun` Cas 2/3**

Ajouter aux `use` du fichier (si absents) :

```php
use App\Application\Command\LigneLivraisonSansBonCommandeCommande;
use App\Application\Command\ValiderLivraisonSansBonCommandeCommande;
use App\Application\UseCase\ValiderLivraisonSansBonCommandeUseCase;
```

Ajouter la propriété et son câblage dans `setUp()` sur le même patron que les autres use cases déjà injectés dans ce fichier :

```php
    private ValiderLivraisonSansBonCommandeUseCase $validerLivraisonSansBonCommandeUseCase;
```

```php
        $this->validerLivraisonSansBonCommandeUseCase = self::getContainer()->get(ValiderLivraisonSansBonCommandeUseCase::class);
```

- [ ] **Step 3: Écrire le test de resync partiel**

Ajouter à la fin de la classe :

```php
    /**
     * Cascade Commande, mode ligne-à-ligne (spec
     * 2026-08-27-ecran-resume-bl-design.md §4b) : un BL `commun` Cas 2 (SBC
     * non régularisé) modifié par UN SEUL magasinier (ses lignes
     * uniquement) doit resynchroniser les LigneCde à partir de TOUTES les
     * LigneBL actuelles (les deux magasins), pas seulement celles du
     * périmètre de l'acteur.
     */
    public function testModifierSesLignesSurUnBlCommunSbcResynchroniseLesLigneCdeAvecTouteLIntegraliteDuBl(): void
    {
        $produit1 = $this->creerProduitJetable($this->magasin1);
        $produit2 = $this->creerProduitJetable($this->magasin2);
        $this->approvisionnerJetable($produit1, 20);
        $this->approvisionnerJetable($produit2, 20);

        $donnees = new ValiderLivraisonSansBonCommandeCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idClient: $this->client->getIdClient(),
            commun: true,
            numBonLivraison: $this->numeroJetable('BLSBC-COMMUN'),
            lignes: [
                new LigneLivraisonSansBonCommandeCommande(idProduit: (string) $produit1->getIdProduit(), quantite: '10'),
                new LigneLivraisonSansBonCommandeCommande(idProduit: (string) $produit2->getIdProduit(), quantite: '10'),
            ],
        );
        $bonLivraison = $this->validerLivraisonSansBonCommandeUseCase->execute($donnees, 'testeur.resync-lal')->bonLivraison;
        $commande = $bonLivraison->getCommande();
        self::assertNotNull($commande);
        self::assertTrue($bonLivraison->isCommun());

        $perimetreMagasin1 = new PerimetreMagasin(estAdministrateur: false, idMagasin: (string) $this->magasin1->getIdMagasin());

        $this->useCase->execute(
            $bonLivraison,
            $perimetreMagasin1,
            [new LigneBonLivraisonCommande(idProduit: (string) $produit1->getIdProduit(), quantite: '6')],
            'testeur.resync-lal',
        );

        $lignesCdeApres = $this->connection->fetchAllAssociative(
            'SELECT * FROM LigneCde WHERE IDCommande = ? ORDER BY IDProduit',
            [$commande->getIdCommande()],
        );
        self::assertCount(2, $lignesCdeApres, 'Les LigneCde doivent refléter les DEUX magasins, pas seulement celui modifié.');

        $quantitesParProduit = [];
        foreach ($lignesCdeApres as $ligne) {
            $quantitesParProduit[(string) $ligne['IDProduit']] = (string) $ligne['Quantité'];
        }
        self::assertSame('6', $quantitesParProduit[(string) $produit1->getIdProduit()], 'Ligne du magasin modifié : nouvelle quantité.');
        self::assertSame('10', $quantitesParProduit[(string) $produit2->getIdProduit()], 'Ligne de l\'AUTRE magasin : inchangée mais toujours présente dans le resync.');
    }
```

Vérifier le nom exact de la classe `PerimetreMagasin` et de son constructeur (`grep -n "class PerimetreMagasin" -A 10 src/Domain/Service/PerimetreMagasin.php`) avant d'écrire ce test — adapter les noms de paramètres nommés si différents de ceux montrés ici.

- [ ] **Step 4: Lancer le test**

Run: `php -d memory_limit=1G bin/phpunit tests/Integration/ModifierAnnulerLignesBonLivraisonCommunesUseCaseTest.php`
Expected: PASS (tous les tests, ancien + nouveau)

- [ ] **Step 5: Commit**

```bash
git add tests/Integration/ModifierAnnulerLignesBonLivraisonCommunesUseCaseTest.php
git commit -m "test(vente): couvre la resync LigneCde ligne-à-ligne sur BL commun Cas 2/3"
```

---

### Task 7 : Lever `refuserSiCommandeNonAlc()` dans `BonLivraisonController`

**Files:**
- Modify: `src/Controller/Vente/BonLivraisonController.php`

**Interfaces:**
- Consumes: aucune nouvelle.
- Produces: `modifier()`/`annuler()` acceptent désormais tous les types de `Commande`.

- [ ] **Step 1: Retirer l'appel dans `modifier()`**

Dans `src/Controller/Vente/BonLivraisonController.php`, supprimer la ligne (et son commentaire d'appel immédiat) :

```php
        $this->refuserSiCommandeNonAlc($commande);

```

de la méthode `modifier()` (juste après le bloc `if (!$commandeRepository->estVisiblePar($commande, $perimetre))`).

- [ ] **Step 2: Retirer l'appel dans `annuler()`**

Même suppression dans `annuler()` :

```php
        $this->refuserSiCommandeNonAlc($commande);

```

- [ ] **Step 3: Supprimer la méthode privée `refuserSiCommandeNonAlc()`**

Supprimer entièrement la méthode privée `refuserSiCommandeNonAlc()` (docblock + corps, ~50 lignes) — plus aucun appelant après les Steps 1/2.

Run: `grep -n "refuserSiCommandeNonAlc" src/Controller/Vente/BonLivraisonController.php`
Expected: aucune occurrence après suppression.

- [ ] **Step 4: Adapter les docblocks de classe/méthodes qui décrivaient cette restriction**

Dans le docblock de `modifier()`, remplacer le paragraphe commençant par `**Restriction TEMPORAIRE Cas 1 (`ALC`) UNIQUEMENT**...` par :

```php
     * **Restriction ALC-only LEVÉE** (spec 2026-08-27-ecran-resume-bl-design.md
     * §3) : la cascade Commande (suppression/resync du BC auto-généré, Cas
     * 2 SBC non régularisé/Cas 3 VD) est désormais portée par
     * `ModifierAnnulerBonLivraisonUseCase`/
     * `ModifierAnnulerLignesBonLivraisonCommunesUseCase` eux-mêmes
     * (`Commande::estAutoGenereeModifiable()`) — ce contrôleur n'a plus
     * besoin de connaître le type de la commande pour refuser l'accès.
```

Faire la même adaptation dans le docblock de `annuler()`.

- [ ] **Step 4bis : Mettre à jour `BonLivraisonModificationControllerTest`**

Les 8 tests de la section « 6. Finding Critique C-1 — VD/SBC bloqués sur modifier()/annuler() » (`testUnBlIssuDUneVenteDirecteEstRefuseEnGetSurModifier()` et les 7 suivants) attendaient un 403 qui n'existe plus — **supprimer ces 8 méthodes** de `tests/Integration/BonLivraisonModificationControllerTest.php` (elles seront remplacées par des tests de comportement positif dans Task 8).

Run: `grep -n "public function test.*(VD|VenteDirecte|SansBonCommande)" tests/Integration/BonLivraisonModificationControllerTest.php`

pour repérer précisément les 8 méthodes à supprimer (section entre les commentaires `// 6. Finding Critique C-1...` et `// 7. Finding Important I-1...`).

- [ ] **Step 5: Lancer la suite HTTP du module BL**

Run: `php -d memory_limit=1G bin/phpunit tests/Integration/BonLivraisonControllerTest.php tests/Integration/BonLivraisonModificationControllerTest.php`
Expected: PASS (les 8 tests C-1 ont été supprimés, le reste passe)

- [ ] **Step 6: Commit**

```bash
git add src/Controller/Vente/BonLivraisonController.php tests/Integration/BonLivraisonModificationControllerTest.php
git commit -m "feat(vente): lève la restriction ALC-only sur modifier()/annuler() (cascade Cas 2/3 en place)"
```

---

### Task 8 : Tests HTTP de comportement — Cas 2/3 sur `modifier()`/`annuler()`

**Files:**
- Modify: `tests/Integration/BonLivraisonModificationControllerTest.php`

**Interfaces:**
- Consumes: `validerVenteDirecteJetable()`, `validerLivraisonSansBonCommandeJetable()` (déjà présentes dans ce fichier, vues en Task 7 exploration).

- [ ] **Step 1: Écrire les tests de remplacement**

Ajouter, à l'endroit où se trouvaient les 8 tests supprimés (section 6), les 6 tests suivants :

```php
    // -----------------------------------------------------------------
    // 6. Cascade Commande — Cas 2/3 désormais autorisés sur modifier()/
    // annuler() (spec 2026-08-27-ecran-resume-bl-design.md §3/§4).
    // -----------------------------------------------------------------

    public function testAnnulerUnBlVenteDirecteViaHttpSupprimeAussiLaCommandeAutoGeneree(): void
    {
        $magasinier = $this->creerUtilisateurJetable('t8-vd-ann', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 10);
        $bonLivraison = $this->validerVenteDirecteJetable($produit, 5);
        $idCommande = $bonLivraison->getCommande()?->getIdCommande();
        self::assertNotNull($idCommande);

        $crawler = $this->client->request('GET', sprintf('/bons-livraison/%s/annuler', $bonLivraison->getIdBonLivraison()));
        self::assertResponseIsSuccessful('Un BL VD doit désormais accéder à l\'écran d\'annulation (plus de 403).');
        $csrfToken = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', sprintf('/bons-livraison/%s/annuler', $bonLivraison->getIdBonLivraison()), [
            '_csrf_token' => $csrfToken,
        ]);
        self::assertResponseRedirects('/commandes/livrables');

        $commandeApres = $this->connection->fetchAssociative('SELECT * FROM Commande WHERE IDCommande = ?', [$idCommande]);
        self::assertFalse($commandeApres, 'La Commande VD auto-générée doit avoir été supprimée en cascade via la requête HTTP.');
    }

    public function testAnnulerUnBlSbcNonRegulariseViaHttpSupprimeAussiLaCommandeAutoGeneree(): void
    {
        $magasinier = $this->creerUtilisateurJetable('t8-sbc-ann', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 10);
        $bonLivraison = $this->validerLivraisonSansBonCommandeJetable($produit, 5);
        $idCommande = $bonLivraison->getCommande()?->getIdCommande();
        self::assertNotNull($idCommande);

        $crawler = $this->client->request('GET', sprintf('/bons-livraison/%s/annuler', $bonLivraison->getIdBonLivraison()));
        self::assertResponseIsSuccessful('Un BL SBC non régularisé doit désormais accéder à l\'écran d\'annulation (plus de 403).');
        $csrfToken = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', sprintf('/bons-livraison/%s/annuler', $bonLivraison->getIdBonLivraison()), [
            '_csrf_token' => $csrfToken,
        ]);
        self::assertResponseRedirects('/commandes/livrables');

        $commandeApres = $this->connection->fetchAssociative('SELECT * FROM Commande WHERE IDCommande = ?', [$idCommande]);
        self::assertFalse($commandeApres, 'La Commande SBC non régularisée doit avoir été supprimée en cascade via la requête HTTP.');
    }

    public function testModifierUnBlVenteDirecteViaHttpEstAccepteEtResynchroniseLesLigneCde(): void
    {
        $magasinier = $this->creerUtilisateurJetable('t8-vd-mod', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 20);
        $bonLivraison = $this->validerVenteDirecteJetable($produit, 5);
        $numBonLivraison = $bonLivraison->getNumBonLivraison();
        $idCommande = $bonLivraison->getCommande()?->getIdCommande();
        self::assertNotNull($idCommande);

        $crawler = $this->client->request('GET', sprintf('/bons-livraison/%s/modifier', $bonLivraison->getIdBonLivraison()));
        self::assertResponseIsSuccessful('Un BL VD doit désormais accéder au formulaire de modification (plus de 403).');
        $csrfToken = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', sprintf('/bons-livraison/%s/modifier', $bonLivraison->getIdBonLivraison()), [
            'num_bon_livraison' => $numBonLivraison,
            'lignes' => [0 => ['id_produit' => (string) $produit->getIdProduit(), 'quantite' => '9']],
            '_csrf_token' => $csrfToken,
        ]);
        self::assertResponseRedirects('/commandes/livrables');

        $ligneCdeApres = $this->connection->fetchAllAssociative('SELECT * FROM LigneCde WHERE IDCommande = ?', [$idCommande]);
        self::assertCount(1, $ligneCdeApres);
        self::assertSame('9', (string) $ligneCdeApres[0]['Quantité'], 'La LigneCde doit avoir été resynchronisée via la requête HTTP.');
    }

    public function testModifierUnBlSbcRegulariseViaHttpEstAccepteMaisNeTouchePasLesLigneCde(): void
    {
        $magasinier = $this->creerUtilisateurJetable('t8-sbc-reg-mod', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 20);
        $bonLivraison = $this->validerLivraisonSansBonCommandeJetable($produit, 5);
        $commande = $bonLivraison->getCommande();
        self::assertNotNull($commande);

        $regulariserCommandeUseCase = self::getContainer()->get(\App\Application\UseCase\RegulariserCommandeUseCase::class);
        $regulariserCommandeUseCase->execute(
            $commande,
            new \App\Application\Command\RegulariserCommandeCommande(numeroBonCommande: 'BC-REEL-'.substr(uniqid(), -8)),
            'testeur.t8-sbc-reg-mod',
        );

        $crawler = $this->client->request('GET', sprintf('/bons-livraison/%s/modifier', $bonLivraison->getIdBonLivraison()));
        self::assertResponseIsSuccessful('Un BL SBC régularisé doit accéder au formulaire de modification, traité comme le Cas 1.');
        $csrfToken = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', sprintf('/bons-livraison/%s/modifier', $bonLivraison->getIdBonLivraison()), [
            'num_bon_livraison' => $bonLivraison->getNumBonLivraison(),
            'lignes' => [0 => ['id_produit' => (string) $produit->getIdProduit(), 'quantite' => '2']],
            '_csrf_token' => $csrfToken,
        ]);
        self::assertResponseRedirects('/commandes/livrables');

        $ligneCdeApres = $this->connection->fetchAllAssociative('SELECT * FROM LigneCde WHERE IDCommande = ?', [$commande->getIdCommande()]);
        self::assertCount(1, $ligneCdeApres);
        self::assertSame('5', (string) $ligneCdeApres[0]['Quantité'], 'Une Commande régularisée garde sa LigneCde d\'origine : jamais resynchronisée, même via HTTP.');
    }
```

- [ ] **Step 2: Lancer la suite complète du fichier**

Run: `php -d memory_limit=1G bin/phpunit tests/Integration/BonLivraisonModificationControllerTest.php`
Expected: PASS (tous les tests)

- [ ] **Step 3: Commit**

```bash
git add tests/Integration/BonLivraisonModificationControllerTest.php
git commit -m "test(vente): couvre le nouveau comportement HTTP Cas 2/3 sur modifier()/annuler()"
```

---

### Task 9 : Écran de résumé — route, template, redirections

**Files:**
- Modify: `src/Controller/Vente/BonLivraisonController.php`
- Modify: `src/Controller/Vente/LivraisonSansBonCommandeController.php`
- Modify: `src/Controller/Vente/VenteDirecteController.php`
- Create: `templates/vente/bons-livraison/resume.html.twig`

**Interfaces:**
- Produces: route `bon_livraison_resume` (GET `/bons-livraison/{id}/resume`).

- [ ] **Step 1: Ajouter l'action `resume()` à `BonLivraisonController`**

Après la méthode `preparer()` (avant `modifier()`), ajouter :

```php
    /**
     * Écran de résumé après soumission d'un BL (Cas 1/2/3, spec
     * 2026-08-27-ecran-resume-bl-design.md §2) — remplace les redirections
     * directes vers `commande_livrables`/le formulaire vidé. Même
     * résolution/cloisonnement que `modifier()`/`annuler()` (404 générique
     * hors périmètre), permission `Permission::VALIDER_BL` — suite
     * immédiate d'une validation, les boutons Modifier/Supprimer
     * re-vérifient `MODIFIER_BL`/`ANNULER_BL` séparément au clic.
     */
    #[Route('/bons-livraison/{id}/resume', name: 'bon_livraison_resume', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function resume(
        string $id,
        BonLivraisonRepository $bonLivraisonRepository,
        CommandeRepository $commandeRepository,
        LigneBLRepository $ligneBLRepository,
        PerimetreMagasinResolver $perimetreMagasinResolver,
    ): Response {
        $this->denyAccessUnlessGranted(Permission::VALIDER_BL);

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

        return $this->render('vente/bons-livraison/resume.html.twig', [
            'bonLivraison' => $bonLivraison,
            'lignes' => $ligneBLRepository->trouverParBonLivraison($bonLivraison),
        ]);
    }

```

(Tous les imports nécessaires — `BonLivraisonRepository`, `CommandeRepository`, `LigneBLRepository`, `PerimetreMagasinResolver`, `Permission`, `User` — sont déjà présents en tête de `BonLivraisonController.php`.)

- [ ] **Step 2: Créer le template**

Créer `templates/vente/bons-livraison/resume.html.twig` :

```twig
{% extends 'base.html.twig' %}

{% block title %}Bon de livraison {{ bonLivraison.numBonLivraison }} enregistré{% endblock %}

{#
    Écran de résumé après soumission d'un BL (Cas 1/2/3, spec
    2026-08-27-ecran-resume-bl-design.md §2) — sur le modèle de
    templates/vente/commandes/confirmation.html.twig.
#}

{% block body %}
    <h1>Bon de livraison enregistré</h1>

    {% for type, messages in app.flashes %}
        {% for message in messages %}
            <div class="alert alert-{{ type == 'success' ? 'success' : (type == 'warning' ? 'warning' : 'info') }}">{{ message }}</div>
        {% endfor %}
    {% endfor %}

    <div class="card mb-3">
        <div class="card-body">
            <strong>N° de bon de livraison :</strong> {{ bonLivraison.numBonLivraison }}<br>
            <strong>Client :</strong> {{ bonLivraison.commande.client ? bonLivraison.commande.client.nom : '—' }}<br>
            <strong>N° de facture :</strong> {{ bonLivraison.numFacture ?? '—' }}<br>
            <strong>N° proforma :</strong> {{ bonLivraison.numProforma ?? '—' }}<br>
            <strong>Date de livraison :</strong> {{ bonLivraison.dateLivraison ? bonLivraison.dateLivraison|date('d/m/Y') : '—' }}
            {% if bonLivraison.commun %}
                <br><span class="badge bg-info">Commun aux deux magasins</span>
            {% endif %}
        </div>
    </div>

    <table class="table">
        <thead>
            <tr>
                <th>Référence</th>
                <th>Libellé</th>
                <th>Quantité livrée</th>
            </tr>
        </thead>
        <tbody>
            {% for ligne in lignes %}
                <tr>
                    <td>{{ ligne.reference }}</td>
                    <td>{{ ligne.libProd }}</td>
                    <td>{{ ligne.quantite }}</td>
                </tr>
            {% endfor %}
        </tbody>
    </table>

    <a class="btn btn-primary" href="{{ path('bon_livraison_modifier', { id: bonLivraison.idBonLivraison }) }}">Modifier</a>
    <a class="btn btn-danger" href="{{ path('bon_livraison_annuler', { id: bonLivraison.idBonLivraison }) }}">Supprimer</a>
    {% if bonLivraison.commande.type == 'SBC' %}
        <a class="btn btn-secondary" href="{{ path('livraison_sans_bc_nouveau') }}">Nouveau</a>
    {% elseif bonLivraison.commande.type == 'VD' %}
        <a class="btn btn-secondary" href="{{ path('vente_directe_nouveau') }}">Nouveau</a>
    {% else %}
        <a class="btn btn-secondary" href="{{ path('commande_livrables') }}">Nouveau</a>
    {% endif %}
{% endblock %}
```

- [ ] **Step 3: Rediriger `preparer()` (Cas 1) vers le résumé**

Dans `BonLivraisonController::preparer()`, remplacer :

```php
                try {
                    $validerUseCase->execute($commande, $donnees, $utilisateur->getUserIdentifier());

                    $this->addFlash('success', 'Bon de livraison validé.');

                    return $this->redirectToRoute('commande_livrables');
                } catch (
```

par :

```php
                try {
                    $resultatValidation = $validerUseCase->execute($commande, $donnees, $utilisateur->getUserIdentifier());

                    $this->addFlash('success', 'Bon de livraison validé.');

                    return $this->redirectToRoute('bon_livraison_resume', ['id' => $resultatValidation->bonLivraison->getIdBonLivraison()]);
                } catch (
```

- [ ] **Step 4: Rediriger `LivraisonSansBonCommandeController::nouveau()` (Cas 2) vers le résumé**

Dans `src/Controller/Vente/LivraisonSansBonCommandeController.php`, remplacer :

```php
                try {
                    $useCase->execute($donnees, $utilisateur->getUserIdentifier());

                    $this->addFlash('success', 'Livraison sans bon de commande enregistrée.');

                    return $this->redirectToRoute('livraison_sans_bc_nouveau');
                } catch (
```

par :

```php
                try {
                    $resultat = $useCase->execute($donnees, $utilisateur->getUserIdentifier());

                    $this->addFlash('success', 'Livraison sans bon de commande enregistrée.');

                    return $this->redirectToRoute('bon_livraison_resume', ['id' => $resultat->bonLivraison->getIdBonLivraison()]);
                } catch (
```

- [ ] **Step 5: Rediriger `VenteDirecteController::nouveau()` (Cas 3) vers le résumé**

Dans `src/Controller/Vente/VenteDirecteController.php`, remplacer :

```php
                try {
                    $useCase->execute($donnees, $utilisateur->getUserIdentifier());

                    $this->addFlash('success', 'Vente directe enregistrée.');

                    return $this->redirectToRoute('vente_directe_nouveau');
                } catch (
```

par :

```php
                try {
                    $resultat = $useCase->execute($donnees, $utilisateur->getUserIdentifier());

                    $this->addFlash('success', 'Vente directe enregistrée.');

                    return $this->redirectToRoute('bon_livraison_resume', ['id' => $resultat->bonLivraison->getIdBonLivraison()]);
                } catch (
```

- [ ] **Step 6: Vérifier que le routing se charge sans erreur**

Run: `php -d memory_limit=1G bin/console debug:router bon_livraison_resume`
Expected: affiche la route `bon_livraison_resume`, méthode `GET`, path `/bons-livraison/{id}/resume`.

- [ ] **Step 7: Commit**

```bash
git add src/Controller/Vente/BonLivraisonController.php src/Controller/Vente/LivraisonSansBonCommandeController.php src/Controller/Vente/VenteDirecteController.php templates/vente/bons-livraison/resume.html.twig
git commit -m "feat(vente): écran de résumé BL (Cas 1/2/3) — route, template, redirections post-validation"
```

---

### Task 10 : Tests de l'écran de résumé + suite complète

**Files:**
- Create: `tests/Integration/BonLivraisonResumeControllerTest.php`

**Interfaces:**
- Consumes: route `bon_livraison_resume` (Task 9), fixtures `validerBLJetable`/`validerVenteDirecteJetable`/`validerLivraisonSansBonCommandeJetable` (répliquer le patron de `BonLivraisonModificationControllerTest`).

- [ ] **Step 1: Écrire le fichier de test complet**

Créer `tests/Integration/BonLivraisonResumeControllerTest.php` :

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
use App\Application\Command\LigneVenteDirecteCommande;
use App\Application\Command\SaisirEntreeStockCommande;
use App\Application\Command\ValiderBonLivraisonCommande;
use App\Application\Command\ValiderLivraisonSansBonCommandeCommande;
use App\Application\Command\ValiderVenteDirecteCommande;
use App\Application\UseCase\CreerCommandeUseCase;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Application\UseCase\SaisirEntreeStockUseCase;
use App\Application\UseCase\ValiderBonLivraisonUseCase;
use App\Application\UseCase\ValiderLivraisonSansBonCommandeUseCase;
use App\Application\UseCase\ValiderVenteDirecteUseCase;
use App\Domain\Entity\BonLivraison;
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

/**
 * Spec 2026-08-27-ecran-resume-bl-design.md §2/§6 — test HTTP réel de
 * `BonLivraisonController::resume()` et des redirections post-validation
 * des 3 workflows de vente.
 */
final class BonLivraisonResumeControllerTest extends WebTestCase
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

    private ValiderVenteDirecteUseCase $validerVenteDirecteUseCase;

    private ValiderLivraisonSansBonCommandeUseCase $validerLivraisonSansBonCommandeUseCase;

    private Magasin $magasin1;

    private Magasin $magasin2;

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
        $this->validerVenteDirecteUseCase = self::getContainer()->get(ValiderVenteDirecteUseCase::class);
        $this->validerLivraisonSansBonCommandeUseCase = self::getContainer()->get(ValiderLivraisonSansBonCommandeUseCase::class);

        $this->connection->beginTransaction();

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        $magasin2 = $this->entityManager->getRepository(Magasin::class)->find('2');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        self::assertInstanceOf(Magasin::class, $magasin2, 'Précondition : le magasin 2 doit exister.');
        $this->magasin1 = $magasin1;
        $this->magasin2 = $magasin2;

        $client = new Client();
        $client->setNom('Client HTTP résumé BL '.substr(uniqid(), -8));
        $this->entityManager->persist($client);
        $this->entityManager->flush();
        $this->client_ = $client;

        $fournisseur = new Fournisseur();
        $fournisseur->setNomFournisseur('Fournisseur HTTP résumé BL '.substr(uniqid(), -8));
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

    public function testValiderUnBlCas1RedirigeVersLeResumeEtLAfficheAvecLesBonsBoutons(): void
    {
        $magasinier = $this->creerUtilisateurJetable('resume-cas1', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 10);
        $commande = $this->creerCommandeJetable($produit, 5);

        $crawler = $this->client->request('GET', sprintf('/commandes/%s/preparer-bl', $commande->getIdCommande()));
        self::assertResponseIsSuccessful();
        $csrfToken = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', sprintf('/commandes/%s/preparer-bl', $commande->getIdCommande()), [
            'num_bon_livraison' => $this->numeroJetable('BL'),
            'date_livraison' => '2026-02-01',
            'lignes' => [0 => ['id_produit' => (string) $produit->getIdProduit(), 'quantite' => '5']],
            '_csrf_token' => $csrfToken,
        ]);

        self::assertTrue($this->client->getResponse()->isRedirect(), 'La validation doit rediriger.');
        $location = $this->client->getResponse()->headers->get('Location');
        self::assertNotNull($location);
        self::assertStringContainsString('/resume', $location, 'Cas 1 doit désormais rediriger vers l\'écran de résumé.');

        $crawler = $this->client->request('GET', $location);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->selectLink('Modifier'));
        self::assertCount(1, $crawler->selectLink('Supprimer'));
        self::assertCount(1, $crawler->selectLink('Nouveau'));
    }

    public function testValiderUneVenteDirecteRedirigeVersLeResumeAvecLeBoutonNouveauVersVenteDirecte(): void
    {
        $magasinier = $this->creerUtilisateurJetable('resume-cas3', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 10);

        $crawler = $this->client->request('GET', '/vente-directe/nouveau');
        self::assertResponseIsSuccessful();
        $csrfToken = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', '/vente-directe/nouveau', [
            'id_client' => $this->client_->getIdClient(),
            'num_bon_livraison' => $this->numeroJetable('BLVD'),
            'date_livraison' => '2026-02-01',
            'lignes' => [0 => ['id_produit' => (string) $produit->getIdProduit(), 'quantite' => '5']],
            '_csrf_token' => $csrfToken,
        ]);

        self::assertTrue($this->client->getResponse()->isRedirect());
        $location = $this->client->getResponse()->headers->get('Location');
        self::assertNotNull($location);
        self::assertStringContainsString('/resume', $location);

        $crawler = $this->client->request('GET', $location);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->selectLink('Nouveau'));
        self::assertSame('/vente-directe/nouveau', parse_url((string) $crawler->selectLink('Nouveau')->link()->getUri(), \PHP_URL_PATH));
    }

    public function testValiderUneLivraisonSansBcRedirigeVersLeResumeAvecLeBoutonNouveauVersLivraisonSansBc(): void
    {
        $magasinier = $this->creerUtilisateurJetable('resume-cas2', ['ROLE_MAGASINIER']);
        $magasinier->setMagasin($this->magasin1);
        $this->entityManager->flush();
        $this->client->loginUser($magasinier);

        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 10);

        $crawler = $this->client->request('GET', '/livraison-sans-bc/nouveau');
        self::assertResponseIsSuccessful();
        $csrfToken = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', '/livraison-sans-bc/nouveau', [
            'id_client' => $this->client_->getIdClient(),
            'num_bon_livraison' => $this->numeroJetable('BLSBC'),
            'date_livraison' => '2026-02-01',
            'lignes' => [0 => ['id_produit' => (string) $produit->getIdProduit(), 'quantite' => '5']],
            '_csrf_token' => $csrfToken,
        ]);

        self::assertTrue($this->client->getResponse()->isRedirect());
        $location = $this->client->getResponse()->headers->get('Location');
        self::assertNotNull($location);
        self::assertStringContainsString('/resume', $location);

        $crawler = $this->client->request('GET', $location);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->selectLink('Nouveau'));
        self::assertSame('/livraison-sans-bc/nouveau', parse_url((string) $crawler->selectLink('Nouveau')->link()->getUri(), \PHP_URL_PATH));
    }

    public function testUnUtilisateurHorsPerimetreRecoit404SurLeResume(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 10);
        $bonLivraison = $this->validerVenteDirecteJetable($produit, 5);

        $magasinierAutreMagasin = $this->creerUtilisateurJetable('resume-hors-perim', ['ROLE_MAGASINIER']);
        $magasinierAutreMagasin->setMagasin($this->magasin2);
        $this->entityManager->flush();
        $this->client->loginUser($magasinierAutreMagasin);

        $this->client->request('GET', sprintf('/bons-livraison/%s/resume', $bonLivraison->getIdBonLivraison()));
        self::assertResponseStatusCodeSame(404, 'Un utilisateur hors périmètre ne doit voir aucun résumé (404, pas 403).');
    }

    public function testUnUtilisateurNonAuthentifieEstRefuseSurLeResume(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 10);
        $bonLivraison = $this->validerVenteDirecteJetable($produit, 5);

        $this->client->request('GET', sprintf('/bons-livraison/%s/resume', $bonLivraison->getIdBonLivraison()));
        self::assertResponseRedirects();
    }

    private function creerCommandeJetable(Produit $produit, int $quantite): Commande
    {
        $commande = new CreerCommandeCommande(
            idClient: $this->client_->getIdClient(),
            idMagasin: null,
            commun: false,
            dateCommande: new \DateTimeImmutable('2026-02-01'),
            numeroBonCommande: $this->numeroJetable('BC'),
            lignes: [new LigneCommandeCommande(idProduit: (string) $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        return $this->creerCommandeUseCase->execute($commande, 'testeur.resume')->commande;
    }

    private function validerVenteDirecteJetable(Produit $produit, int $quantite): BonLivraison
    {
        $donnees = new ValiderVenteDirecteCommande(
            numFacture: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idClient: $this->client_->getIdClient(),
            commun: false,
            numBonLivraison: $this->numeroJetable('BLVD'),
            lignes: [new LigneVenteDirecteCommande(idProduit: (string) $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        return $this->validerVenteDirecteUseCase->execute($donnees, 'testeur.resume')->bonLivraison;
    }

    private function approvisionnerJetable(Produit $produit, int $quantite): void
    {
        $commande = new SaisirEntreeStockCommande(
            idMagasin: (string) $produit->getMagasin()?->getIdMagasin(),
            idFournisseur: $this->fournisseur->getIdFournisseur(),
            refLivraison: $this->numeroJetable('APP'),
            dateAppro: new \DateTimeImmutable('2026-01-01'),
            lignes: [new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        $this->saisirEntreeStockUseCase->execute($commande, 'testeur.resume');
    }

    private function creerProduitJetable(Magasin $magasin): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: $this->numeroJetable('RESP'),
            libelle: 'Produit HTTP résumé BL',
            description: null,
            idMagasin: $magasin->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.resume')->produit;
    }

    /**
     * @param list<string> $roles
     */
    private function creerUtilisateurJetable(string $prefixe, array $roles): User
    {
        $utilisateur = new User();
        $utilisateur->setEmail(sprintf('resume.%s.%s@t.test', $prefixe, substr(uniqid(), -8)));
        $utilisateur->setRoles($roles);
        $utilisateur->setPassword($this->passwordHasher->hashPassword($utilisateur, self::MOT_DE_PASSE));
        $utilisateur->setFirstConnexion(false);

        $this->entityManager->persist($utilisateur);
        $this->entityManager->flush();

        self::assertNotNull($utilisateur->getId(), 'Précondition : l\'utilisateur jetable doit avoir été réellement persisté.');

        return $utilisateur;
    }

    private function numeroJetable(string $prefixe): string
    {
        return sprintf('%s-RES%s%02d', $prefixe, substr(uniqid(), -10), $this->compteur++);
    }
}
```

- [ ] **Step 2: Lancer ce fichier de test seul**

Run: `php -d memory_limit=1G bin/phpunit tests/Integration/BonLivraisonResumeControllerTest.php`
Expected: PASS (5 tests)

Si `selectLink('Nouveau')` échoue parce que Twig produit plusieurs liens texte "Nouveau" ambigus dans `base.html.twig` (menu de navigation), remplacer l'assertion par une recherche CSS plus précise, ex. `$crawler->filter('a.btn-secondary')->text()` contient le bon path — ajuster au comportement réel observé, ne pas deviner à l'avance.

- [ ] **Step 3: Lancer la suite complète du projet**

Run: `php -d memory_limit=1G bin/phpunit`
Expected: OK — tous les tests passent (573 tests existants + tous les tests ajoutés par ce plan).

- [ ] **Step 4: Vérifier manuellement dans le navigateur (parcours réel)**

Démarrer le serveur de dev (`php -S 127.0.0.1:8901 -t public` avec le PATH PHP 8.4.17 exporté), se connecter avec un compte magasinier réel, et dérouler à la main : créer un BC (Cas 1) → livrer → vérifier l'écran de résumé → cliquer Modifier → revenir → cliquer Supprimer → confirmer → vérifier la redirection. Répéter pour Cas 2 (Livraison sans BC) et Cas 3 (Vente directe). Vérifier que le bouton Nouveau pointe vers le bon formulaire dans chaque Cas. Documenter tout écart avec le comportement attendu avant de continuer — ne jamais déduire ce résultat du code, l'observer réellement.

- [ ] **Step 5: Commit final**

```bash
git add tests/Integration/BonLivraisonResumeControllerTest.php
git commit -m "test(vente): couvre l'écran de résumé BL (Cas 1/2/3) et les redirections post-validation"
```

---

## Fin de plan

Une fois les 10 tâches terminées et la suite complète verte : suivre `superpowers:finishing-a-development-branch` (fusion locale / PR / garder tel quel, selon le choix du porteur de projet), puis mettre à jour la mémoire persistante (`ecran_resume_bl_a_faire.md` → marquer comme fait) et `docs/superpowers/HANDOFF_SESSION_2026-08-24.md` si une nouvelle session doit reprendre après ce chantier.
