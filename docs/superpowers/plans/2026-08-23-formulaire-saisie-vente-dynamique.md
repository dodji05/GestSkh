# Formulaire de saisie de vente dynamique — Plan d'implémentation

> **Pour les agents exécutants :** utiliser superpowers:subagent-driven-development pour exécuter ce plan tâche par tâche (implémenteur → revue → correction → revue finale de branche).

**Goal:** Remplacer les sélecteurs HTML natifs des 3 formulaires de saisie de vente (BC Cas 1, vente directe Cas 3,
livraison sans BC Cas 2) par une recherche dynamique client/produit (autocomplete, debounce), un modal d'ajout
rapide de client, et un tableau de lignes à ajout/suppression dynamique — factorisé dans des partiels Twig et des
contrôleurs Stimulus réutilisables par les 3 workflows.

**Architecture:** 3 endpoints JSON en lecture/écriture minimale (recherche client, recherche produit+stock,
création rapide de client), gérés par un nouveau contrôleur dédié `RechercheDocumentVenteController` (aucune
logique métier — délègue aux repositories/use cases existants). Côté frontend : 3 contrôleurs Stimulus génériques
(`autocomplete_controller.js`, `ligne_produit_controller.js`, `modal_client_controller.js`) et 2 partiels Twig
réutilisés par les 3 formulaires.

**Tech Stack:** Symfony 8.1 / Doctrine ORM, Stimulus (déjà présent, `assets/controllers/`, auto-découverte par
convention de nom `*_controller.js` — pas d'entrée manuelle dans `assets/controllers.json`), fetch natif +
`AbortController` (aucune librairie JS tierce), AdminLTE 4 (déjà vendorisé, `assets/vendor/adminlte/`, inclut le JS
du modal Bootstrap).

## Global Constraints

- CLAUDE.md règle 3 : aucune logique métier dans les contrôleurs. Les 3 nouveaux endpoints JSON ne font que
  traduire HTTP↔JSON en délégant aux repositories/use cases existants.
- CLAUDE.md règle 4 : aucun code de ce lot n'appelle `GestionnaireStock` — la lecture du stock (affichage informatif
  uniquement) passe exclusivement par `StockRepository` en lecture seule (pas de verrou pessimiste, ce n'est pas
  une écriture).
- CLAUDE.md règle 8 : tout message d'erreur nouveau reprend un message déjà défini dans la matrice des règles
  (`docs/Lot2/07_Matrice_Regles_Metier.md`) ou une exception déjà existante — ce lot n'invente aucune nouvelle
  règle métier, il réplique RG-VTE-10 (déjà implémentée pour la régularisation) dans `CreerCommandeUseCase`.
- Décision validée (session du 2026-08-23) : quantité demandée > stock affiché = avertissement JS non bloquant,
  jamais un blocage serveur — cohérent avec « une commande ne modifie jamais le stock ».
- Décision validée (session du 2026-08-23) : les 3 nouveaux endpoints JSON sont accessibles à quiconque peut
  accéder à au moins un des 3 formulaires de vente (`Permission::CREER_COMMANDE` OU `Permission::VENTE_DIRECTE` OU
  `Permission::LIVRAISON_SANS_BC`), PAS `Permission::GERER_TIERS` — un magasinier sans droit de gestion des tiers
  peut créer un client rapide depuis ce formulaire.
- Pas de tests automatisés dans ce lot — décision explicite du porteur de projet. Chaque tâche se termine par une
  vérification manuelle (curl pour le JSON, navigateur pour l'UI), documentée dans le rapport de tâche.
- Aucune nouvelle dépendance JS/npm : Stimulus + `fetch()`/`AbortController` natifs uniquement.
- Cloisonnement par magasin (`PerimetreMagasinResolver`) inchangé et respecté par la recherche produit — jamais de
  produit hors périmètre dans les suggestions d'un non-administrateur.

---

## Vue d'ensemble des fichiers

```
src/Infrastructure/Repository/
├── ClientRepository.php                    # + rechercherParNom()
├── ProduitRepository.php                   # + rechercherParReferenceOuLibelle()
└── StockRepository.php                     # + trouverQuantitesParProduits()

src/Controller/Vente/
└── RechercheDocumentVenteController.php    # NOUVEAU — 3 actions JSON

src/Application/Command/
└── CreerCommandeCommande.php               # + confirmerMalgreDoublon: bool = false

src/Application/UseCase/
└── CreerCommandeUseCase.php                # + RG-VTE-10 (doublon numéro BC)

src/Controller/Vente/
└── CommandeController.php                  # nouveau() : gère NumeroBonCommandeDoublonException

assets/controllers/
├── autocomplete_controller.js              # NOUVEAU — générique, réutilisé client+produit
├── ligne_produit_controller.js             # NOUVEAU — tableau dynamique
└── modal_client_controller.js              # NOUVEAU — modal d'ajout rapide

templates/vente/
├── _champ_recherche_client.html.twig       # NOUVEAU — partiel réutilisable
├── _modal_ajout_client.html.twig           # NOUVEAU — partiel réutilisable
├── _tableau_lignes_produits.html.twig      # NOUVEAU — partiel réutilisable
├── commandes/formulaire.html.twig          # migré vers les partiels
├── vente-directe/formulaire.html.twig      # migré vers les partiels
└── livraison-sans-bc/formulaire.html.twig  # migré vers les partiels

config/routes ou attributs : 3 nouvelles routes sur RechercheDocumentVenteController.
```

---

## Task 1 — `ClientRepository::rechercherParNom()` + endpoint JSON de recherche client

**Files:**
- Modify: `src/Infrastructure/Repository/ClientRepository.php`
- Create: `src/Controller/Vente/RechercheDocumentVenteController.php`

**Interfaces:**
- Produces: `ClientRepository::rechercherParNom(string $q): array` (retourne `list<Client>`, triés par nom, limite 20).
- Produces: route `GET /api/vente/clients/recherche?q=...` (nom `vente_recherche_clients`), réponse JSON
  `[{"idClient": "...", "nom": "..."}]`.
- Produces: méthode privée réutilisée dans les tâches suivantes,
  `RechercheDocumentVenteController::exigerAccesFormulaireVente(): void` — lève un 403 si l'utilisateur n'a AUCUNE
  des 3 permissions de saisie de vente.

- [ ] **Step 1 : ajouter `rechercherParNom()` à `ClientRepository`**

Ajoute cette méthode à la fin de la classe (avant l'accolade fermante), dans le même style que
`listerNoms()` déjà présente dans ce fichier :

```php
    /**
     * Recherche dynamique du formulaire de saisie de vente (client) :
     * déclenchée côté client à partir de 2 caractères (contrôleur Stimulus
     * `autocomplete_controller.js`), reproduite ici côté serveur en défense
     * en profondeur. Aucun cloisonnement par magasin : `Client` n'a pas de
     * notion de magasin dans le schéma (CLAUDE.md, table figée) — tous les
     * clients sont visibles par tout utilisateur pouvant saisir un document
     * de vente, comme c'était déjà le cas du `<select>` complet qu'elle
     * remplace.
     *
     * @return list<Client>
     */
    public function rechercherParNom(string $q): array
    {
        if (mb_strlen($q) < 2) {
            return [];
        }

        return $this->createQueryBuilder('c')
            ->andWhere('c.nom LIKE :q')
            ->setParameter('q', '%'.$q.'%')
            ->orderBy('c.nom', 'ASC')
            ->setMaxResults(20)
            ->getQuery()
            ->getResult();
    }
```

- [ ] **Step 2 : créer `RechercheDocumentVenteController` avec l'action de recherche client**

```php
<?php

declare(strict_types=1);

namespace App\Controller\Vente;

use App\Infrastructure\Repository\ClientRepository;
use App\Infrastructure\Security\Permission;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Endpoints JSON en lecture seule (+ une création minimale, Tâche 3)
 * consommés par les contrôleurs Stimulus des 3 formulaires de saisie de
 * vente (BC Cas 1, vente directe Cas 3, livraison sans BC Cas 2) — spec
 * docs/superpowers/specs/2026-08-23-formulaire-saisie-vente-dynamique-design.md.
 *
 * Aucune logique métier ici (CLAUDE.md règle 3) : chaque action délègue
 * entièrement à un repository ou à un use case déjà existant.
 *
 * Accès : Décision validée (session du 2026-08-23) — ces endpoints ne sont
 * PAS protégés par `Permission::GERER_TIERS` (qui resterait trop restrictif
 * pour un magasinier saisissant un BC), mais par la même condition que
 * "peut accéder à au moins un des 3 formulaires de vente qui les consomme" :
 * `CREER_COMMANDE` (magasinier+admin) OU `VENTE_DIRECTE` OU
 * `LIVRAISON_SANS_BC` (tout rôle authentifié pour ces deux dernières).
 */
final class RechercheDocumentVenteController extends AbstractController
{
    #[Route('/api/vente/clients/recherche', name: 'vente_recherche_clients', methods: ['GET'])]
    public function rechercherClients(Request $request, ClientRepository $clientRepository): JsonResponse
    {
        $this->exigerAccesFormulaireVente();

        $q = (string) $request->query->get('q', '');

        $clients = $clientRepository->rechercherParNom($q);

        return new JsonResponse(array_map(
            static fn ($client): array => [
                'idClient' => $client->getIdClient(),
                'nom' => $client->getNom(),
            ],
            $clients,
        ));
    }

    /**
     * Défense en profondeur : un utilisateur qui ne peut saisir AUCUN des 3
     * documents de vente n'a aucune raison légitime d'appeler ces endpoints
     * (formulaires jamais atteints dans l'UI dans ce cas).
     */
    private function exigerAccesFormulaireVente(): void
    {
        if (
            !$this->isGranted(Permission::CREER_COMMANDE)
            && !$this->isGranted(Permission::VENTE_DIRECTE)
            && !$this->isGranted(Permission::LIVRAISON_SANS_BC)
        ) {
            throw $this->createAccessDeniedException('Accès refusé.');
        }
    }
}
```

- [ ] **Step 3 : vérification manuelle**

Démarrer le serveur de dev (`symfony server:start` ou équivalent déjà utilisé dans ce projet), se connecter avec un
compte magasinier, puis :

```bash
curl -s -b cookies.txt "http://localhost:8000/api/vente/clients/recherche?q=du" | php -r 'var_dump(json_decode(file_get_contents("php://stdin"), true));'
```

Attendu : un tableau JSON de clients dont le nom contient "du" (ou vide si aucun ne correspond), jamais une erreur
500. Vérifier aussi `?q=d` (1 caractère) → tableau vide (pas d'erreur).

- [ ] **Step 4 : commit**

```bash
git add src/Infrastructure/Repository/ClientRepository.php src/Controller/Vente/RechercheDocumentVenteController.php
git commit -m "feat(vente): endpoint de recherche dynamique de client"
```

---

## Task 2 — Recherche produit (référence/libellé + stock), filtrée par périmètre magasin

**Files:**
- Modify: `src/Infrastructure/Repository/ProduitRepository.php`
- Modify: `src/Infrastructure/Repository/StockRepository.php`
- Modify: `src/Controller/Vente/RechercheDocumentVenteController.php`

**Interfaces:**
- Consumes: `RechercheDocumentVenteController::exigerAccesFormulaireVente()` (Tâche 1).
- Produces: `ProduitRepository::rechercherParReferenceOuLibelle(string $q, PerimetreMagasin $perimetre): array`
  (retourne `list<Produit>`, filtré par périmètre, limite 20).
- Produces: `StockRepository::trouverQuantitesParProduits(array $produits): array` — retourne
  `array<string, string>` (`idProduit => quantiteEnStock`), `'0'` si aucune ligne `Stock` pour ce produit.
- Produces: route `GET /api/vente/produits/recherche?q=...` (nom `vente_recherche_produits`), réponse JSON
  `[{"idProduit": "...", "reference": "...", "libelle": "...", "quantiteStock": "..."}]`.

- [ ] **Step 1 : ajouter `rechercherParReferenceOuLibelle()` à `ProduitRepository`**

Ajoute cette méthode à la fin de la classe (même fichier que `rechercherParReference()`/`listerVisiblesPar()` déjà
présentes) :

```php
    /**
     * Recherche dynamique du formulaire de saisie de vente (produit) :
     * déclenchée côté client à partir de 3 caractères, sur référence OU
     * libellé. Même filtrage par périmètre que `listerVisiblesPar()`
     * ci-dessus (défense en profondeur : jamais un produit hors périmètre
     * dans les suggestions d'un non-administrateur).
     *
     * @return list<Produit>
     */
    public function rechercherParReferenceOuLibelle(string $q, PerimetreMagasin $perimetre): array
    {
        if (mb_strlen($q) < 3) {
            return [];
        }

        if (!$perimetre->estAdministrateur && [] === $perimetre->idsMagasinsVisibles) {
            return [];
        }

        $qb = $this->createQueryBuilder('p')
            ->andWhere('p.reference LIKE :q OR p.libelle LIKE :q')
            ->setParameter('q', '%'.$q.'%')
            ->orderBy('p.reference', 'ASC')
            ->setMaxResults(20);

        if (!$perimetre->estAdministrateur) {
            $qb->andWhere('p.magasin IN (:idsMagasinsVisibles)')
                ->setParameter('idsMagasinsVisibles', $perimetre->idsMagasinsVisibles);
        }

        return $qb->getQuery()->getResult();
    }
```

- [ ] **Step 2 : ajouter `trouverQuantitesParProduits()` à `StockRepository`**

Ajoute cette méthode à la fin de la classe (le fichier importe déjà `Produit`) — batch plutôt qu'une requête par
produit, pour éviter un N+1 sur une liste de résultats de recherche :

```php
    /**
     * Lecture seule en lot (jamais de verrou — pas une écriture) des
     * quantités en stock d'un ensemble de produits, pour l'affichage
     * informatif dans la recherche dynamique de vente (jamais utilisé pour
     * une décision de stock, CLAUDE.md règle 4). Absence de ligne `Stock`
     * pour un produit = `'0'`, jamais une clé absente.
     *
     * @param list<Produit> $produits
     *
     * @return array<string, string> idProduit => quantiteEnStock
     */
    public function trouverQuantitesParProduits(array $produits): array
    {
        $quantites = [];
        foreach ($produits as $produit) {
            $quantites[(string) $produit->getIdProduit()] = '0';
        }

        if ([] === $produits) {
            return $quantites;
        }

        $lignes = $this->createQueryBuilder('s')
            ->select('IDENTITY(s.produit) AS idProduit', 's.quantiteEnStock AS quantiteEnStock')
            ->andWhere('s.produit IN (:produits)')
            ->setParameter('produits', $produits)
            ->getQuery()
            ->getArrayResult();

        foreach ($lignes as $ligne) {
            $quantites[(string) $ligne['idProduit']] = (string) $ligne['quantiteEnStock'];
        }

        return $quantites;
    }
```

- [ ] **Step 3 : ajouter l'action de recherche produit au contrôleur**

Dans `src/Controller/Vente/RechercheDocumentVenteController.php`, ajoute les imports
`App\Domain\Entity\User`, `App\Domain\Service\PerimetreMagasinResolver`, `App\Infrastructure\Repository\ProduitRepository`,
`App\Infrastructure\Repository\StockRepository`, puis cette action (avant la méthode privée
`exigerAccesFormulaireVente`) :

```php
    #[Route('/api/vente/produits/recherche', name: 'vente_recherche_produits', methods: ['GET'])]
    public function rechercherProduits(
        Request $request,
        ProduitRepository $produitRepository,
        StockRepository $stockRepository,
        PerimetreMagasinResolver $perimetreMagasinResolver,
    ): JsonResponse {
        $this->exigerAccesFormulaireVente();

        /** @var User $utilisateur */
        $utilisateur = $this->getUser();
        $perimetre = $perimetreMagasinResolver->pour($utilisateur);

        $q = (string) $request->query->get('q', '');

        $produits = $produitRepository->rechercherParReferenceOuLibelle($q, $perimetre);
        $quantites = $stockRepository->trouverQuantitesParProduits($produits);

        return new JsonResponse(array_map(
            static fn ($produit): array => [
                'idProduit' => $produit->getIdProduit(),
                'reference' => $produit->getReference(),
                'libelle' => $produit->getLibelle(),
                'quantiteStock' => $quantites[(string) $produit->getIdProduit()] ?? '0',
            ],
            $produits,
        ));
    }
```

- [ ] **Step 4 : vérification manuelle**

```bash
curl -s -b cookies.txt "http://localhost:8000/api/vente/produits/recherche?q=ABC" | php -r 'var_dump(json_decode(file_get_contents("php://stdin"), true));'
```

Attendu : produits dont la référence ou le libellé contient "ABC", chacun avec `quantiteStock`. Se connecter avec un
compte magasinier d'un magasin précis et vérifier qu'aucun produit d'un AUTRE magasin n'apparaît (comparer avec un
compte admin, qui doit voir plus de résultats sur une recherche large comme `?q=pro`).

- [ ] **Step 5 : commit**

```bash
git add src/Infrastructure/Repository/ProduitRepository.php src/Infrastructure/Repository/StockRepository.php src/Controller/Vente/RechercheDocumentVenteController.php
git commit -m "feat(vente): endpoint de recherche dynamique de produit avec stock"
```

---

## Task 3 — Création rapide de client en AJAX

**Files:**
- Modify: `src/Controller/Vente/RechercheDocumentVenteController.php`

**Interfaces:**
- Consumes: `CreerModifierClientUseCase::execute(?Client $existant, CreerModifierTiersCommande $commande, string $utilisateur): Client`
  (déjà existant, `src/Application/UseCase/CreerModifierClientUseCase.php`), `SimilariteDetecteeException` (déjà
  existante, RG-REF-07).
- Produces: route `POST /api/vente/clients/creation-rapide` (nom `vente_creation_rapide_client`). Requête JSON
  `{"nom": "...", "telephone": "...", "confirmer_malgre_similarite": false, "_csrf_token": "..."}`. Réponses :
  - 201 `{"idClient": "...", "nom": "..."}` (succès)
  - 422 `{"erreurs": ["..."]}` (validation Symfony échouée)
  - 409 `{"alerteSimilarite": "..."}` (RG-REF-07, non bloquant — l'appelant peut resoumettre avec
    `confirmer_malgre_similarite: true`)
  - 403 (jeton CSRF invalide ou permission insuffisante)

- [ ] **Step 1 : ajouter l'action au contrôleur**

Ajoute les imports `App\Application\Command\CreerModifierTiersCommande`, `App\Application\UseCase\CreerModifierClientUseCase`,
`App\Domain\Exception\SimilariteDetecteeException`, `Symfony\Component\Validator\Validator\ValidatorInterface`
à `RechercheDocumentVenteController.php`, puis cette action (avant `rechercherProduits` ou après, peu importe
l'ordre — avant la méthode privée) :

```php
    #[Route('/api/vente/clients/creation-rapide', name: 'vente_creation_rapide_client', methods: ['POST'])]
    public function creerClientRapide(
        Request $request,
        ValidatorInterface $validator,
        CreerModifierClientUseCase $useCase,
    ): JsonResponse {
        $this->exigerAccesFormulaireVente();

        $donnees = json_decode($request->getContent(), true, flags: JSON_THROW_ON_ERROR);

        if (!$this->isCsrfTokenValid('vente-creation-rapide-client', (string) ($donnees['_csrf_token'] ?? ''))) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }

        $commande = new CreerModifierTiersCommande(
            idTiers: null,
            nom: (string) ($donnees['nom'] ?? ''),
            numeroIfu: null,
            telephone: $this->chaineOuNull($donnees['telephone'] ?? null),
            email: null,
            codeClient: null,
            observations: null,
            confirmerMalgreSimilarite: true === ($donnees['confirmer_malgre_similarite'] ?? false),
        );

        $erreurs = array_map(
            static fn ($violation): string => (string) $violation->getMessage(),
            iterator_to_array($validator->validate($commande)),
        );

        if ([] !== $erreurs) {
            return new JsonResponse(['erreurs' => $erreurs], 422);
        }

        /** @var User $utilisateur */
        $utilisateur = $this->getUser();

        try {
            $client = $useCase->execute(null, $commande, $utilisateur->getUserIdentifier());

            return new JsonResponse(['idClient' => $client->getIdClient(), 'nom' => $client->getNom()], 201);
        } catch (SimilariteDetecteeException $exception) {
            return new JsonResponse(['alerteSimilarite' => $exception->getMessage()], 409);
        }
    }

    private function chaineOuNull(mixed $valeur): ?string
    {
        return null === $valeur || '' === $valeur ? null : (string) $valeur;
    }
```

- [ ] **Step 2 : vérification manuelle**

```bash
# Récupérer d'abord un jeton CSRF valide affiché sur une page du formulaire de vente (à ajouter en Tâche 8),
# ou temporairement via bin/console si le projet expose une commande de test — sinon vérifier directement dans
# le navigateur une fois la Tâche 7 (modal) branchée.
curl -s -b cookies.txt -X POST "http://localhost:8000/api/vente/clients/creation-rapide" \
  -H "Content-Type: application/json" \
  -d '{"nom":"Client Test Rapide","_csrf_token":"<jeton>"}'
```

Attendu : 201 avec `idClient`/`nom` si le nom n'existe pas déjà (ou 409 `alerteSimilarite` si RG-REF-07 se
déclenche) ; 422 si `nom` est vide. Vérifier en base que le client a bien `SaisiPar`/`Application` cohérents (même
patron que `/tiers/clients/nouveau`, aucune règle de `CreerModifierClientUseCase` n'est court-circuitée).

- [ ] **Step 3 : commit**

```bash
git add src/Controller/Vente/RechercheDocumentVenteController.php
git commit -m "feat(vente): création rapide de client en AJAX"
```

---

## Task 4 — RG-VTE-10 (doublon de numéro de BC) dans `CreerCommandeUseCase`

**Files:**
- Modify: `src/Application/Command/CreerCommandeCommande.php`
- Modify: `src/Application/UseCase/CreerCommandeUseCase.php`
- Modify: `src/Controller/Vente/CommandeController.php`

**Interfaces:**
- Consumes: `NumeroBonCommandeDoublonException::pour()` (déjà existante), `CommandeRepository::existeNumeroPourClient(string $numero, Client $client, string $excludeIdCommande): bool` (déjà existante).
- Produces: `CreerCommandeCommande` gagne un 6e paramètre nommé `confirmerMalgreDoublon: bool = false` (rétrocompatible — tous les appels existants par argument nommé restent valides).

- [ ] **Step 1 : ajouter le champ au DTO**

Dans `src/Application/Command/CreerCommandeCommande.php`, modifie le constructeur :

```php
    public function __construct(
        public readonly ?string $idClient,
        public readonly ?string $idMagasin,
        public readonly ?bool $commun,
        #[Assert\NotBlank(message: 'Veuillez indiquer la date de la commande.')]
        public readonly ?\DateTimeImmutable $dateCommande,
        public readonly ?string $numeroBonCommande,
        public readonly array $lignes,
        public readonly bool $confirmerMalgreDoublon = false,
    ) {
    }
```

Ajoute au docblock de la classe (juste avant la classe) le paragraphe suivant, à la suite du paragraphe existant sur
`numeroBonCommande` :

```
 * `confirmerMalgreDoublon` (RG-VTE-10, répliqué depuis `RegulariserCommandeCommande` —
 * docs/superpowers/specs/2026-08-23-formulaire-saisie-vente-dynamique-design.md §3) :
 * alerte non bloquante, même patron que RG-REF-07 — positionné à `true`
 * seulement après confirmation explicite de l'utilisateur sur un doublon de
 * numéro déjà signalé.
```

- [ ] **Step 2 : ajouter le contrôle dans `CreerCommandeUseCase::executeCoeur()`**

Dans `src/Application/UseCase/CreerCommandeUseCase.php`, ajoute l'import
`use App\Domain\Exception\NumeroBonCommandeDoublonException;` et `use App\Infrastructure\Repository\CommandeRepository;`,
injecte `CommandeRepository` dans le constructeur (à la suite de `ProduitRepository $produitRepository`) :

```php
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ClientRepository $clientRepository,
        private readonly ProduitRepository $produitRepository,
        private readonly CommandeRepository $commandeRepository,
        private readonly AuditTrail $auditTrail,
        private readonly GenerateurNumeroBonCommandeCas1 $generateurNumero,
    ) {
    }
```

Ajoute `NumeroBonCommandeDoublonException` à la liste des exceptions catchées dans `execute()` (les deux occurrences
du `catch (...)` groupé, celle qui fait `rollBack()` + `clear()`) :

```php
        } catch (
            ClientObligatoireException|
            LigneRequiseException|
            QuantiteInvalideException|
            ProduitMagasinIncompatibleException|
            NumeroBonCommandeDoublonException $exception
        ) {
```

Dans `executeCoeur()`, juste APRÈS le bloc qui résout `$numeroBonCommande` (auto-génération si vide) et AVANT la
construction de `$commandeEntite`, insère le contrôle RG-VTE-10 — seulement si un numéro a été EXPLICITEMENT saisi
par l'utilisateur (un numéro auto-généré ne peut structurellement pas être un doublon, il vient d'une séquence) :

```php
        // RG-VTE-10 (répliqué depuis RegulariserCommandeUseCase, même
        // patron que RG-REF-07) : alerte NON bloquante si le numéro saisi
        // par l'utilisateur existe déjà pour CE client — seulement si un
        // numéro a été explicitement fourni (un numéro auto-généré, résolu
        // juste au-dessus, ne peut pas être un doublon).
        if (
            null !== $commande->numeroBonCommande
            && '' !== $commande->numeroBonCommande
            && !$commande->confirmerMalgreDoublon
            && $this->commandeRepository->existeNumeroPourClient($commande->numeroBonCommande, $client, '0')
        ) {
            throw NumeroBonCommandeDoublonException::pour();
        }
```

Place ce bloc après la ligne `$numeroBonCommande = ...;` (fin du bloc d'auto-génération) — utilise bien
`$commande->numeroBonCommande` (la valeur BRUTE soumise, pas la variable locale `$numeroBonCommande` qui peut avoir
été auto-générée juste au-dessus) pour la comparaison de doublon.

`excludeIdCommande: '0'` : à la création, aucune commande n'existe encore à exclure — `existeNumeroPourClient()`
attend une chaîne non vide (comparateur `!=`), `'0'` ne correspondra jamais à un `IDCommande` réel (auto-incrément
positif) donc n'exclut rien en pratique, exactement l'effet recherché ici.

- [ ] **Step 3 : gérer l'exception dans `CommandeController::nouveau()`**

Dans `src/Controller/Vente/CommandeController.php`, ajoute `use App\Domain\Exception\NumeroBonCommandeDoublonException;`
et étends le `catch` de la méthode `nouveau()` :

```php
                } catch (
                    ClientObligatoireException|
                    LigneRequiseException|
                    QuantiteInvalideException|
                    ProduitMagasinIncompatibleException|
                    NumeroBonCommandeDoublonException $exception
                ) {
                    $erreurs = [$exception->getMessage()];
                }
```

Ajoute `confirmerMalgreDoublon` à la construction du DTO (ligne `$commande = new CreerCommandeCommande(...)`) :

```php
            $commande = new CreerCommandeCommande(
                idClient: $this->valeurOuNull($request, 'id_client'),
                idMagasin: null,
                commun: $commun,
                dateCommande: $this->dateOuNull($request, 'date_commande'),
                numeroBonCommande: $this->valeurOuNull($request, 'numero_bon_commande'),
                lignes: $lignes,
                confirmerMalgreDoublon: '1' === (string) $request->request->get('confirmer_malgre_doublon', ''),
            );
```

(La case à cocher correspondante `confirmer_malgre_doublon` sera ajoutée au template en Tâche 8 — elle n'est
affichée que lorsque `$erreurs` contient le message de `NumeroBonCommandeDoublonException::pour()`.)

- [ ] **Step 4 : vérification manuelle**

Créer un BC avec un numéro donné pour un client, puis tenter d'en créer un second avec le MÊME numéro pour le MÊME
client sans cocher la case : le formulaire doit se réafficher avec le message « Ce numéro existe déjà pour ce
client. Continuer ? » et la saisie préservée. Recommencer avec la case cochée : la création doit réussir.

- [ ] **Step 5 : commit**

```bash
git add src/Application/Command/CreerCommandeCommande.php src/Application/UseCase/CreerCommandeUseCase.php src/Controller/Vente/CommandeController.php
git commit -m "feat(vente): RG-VTE-10 (doublon de numéro de BC) répliquée à la création"
```

---

## Task 5 — Contrôleur Stimulus générique `autocomplete_controller.js`

**Files:**
- Create: `assets/controllers/autocomplete_controller.js`

**Interfaces:**
- Produces: contrôleur Stimulus `autocomplete`, targets `input` (champ texte visible), `hidden` (champ cadré à
  soumettre, ex. `id_client`/`id_produit`), `liste` (`<ul>` de suggestions). Values : `url` (string, endpoint JSON),
  `minLength` (number), `debounce` (number, ms, défaut 300). Émet un `CustomEvent('autocomplete:selection', {detail: <objet JSON choisi>, bubbles: true})`
  sur l'élément du contrôleur au moment de la sélection (clic ou Entrée sur une suggestion surlignée).
- Consumes : rien (générique, aucune dépendance à un endpoint particulier — configuré entièrement par les
  `data-*` posés par le template qui l'utilise, Tâche 8).

- [ ] **Step 1 : écrire le contrôleur**

```js
import { Controller } from '@hotwired/stimulus';

/**
 * Contrôleur d'autocomplétion générique, réutilisé pour la recherche client
 * ET la recherche produit (spec docs/superpowers/specs/2026-08-23-formulaire-saisie-vente-dynamique-design.md).
 * Aucune connaissance métier ici : l'URL, la longueur minimale et le
 * gabarit d'affichage d'une suggestion sont entièrement fournis par le
 * template consommateur via des `data-*` et un `<template>` HTML.
 */
export default class extends Controller {
    static targets = ['input', 'hidden', 'liste'];
    static values = {
        url: String,
        minLength: { type: Number, default: 2 },
        debounce: { type: Number, default: 300 },
    };

    connect() {
        this.minuteur = null;
        this.controleurAnnulation = null;
        this.indexSurligne = -1;
        this.suggestions = [];

        this.fermerListe();
    }

    disconnect() {
        window.clearTimeout(this.minuteur);
        this.controleurAnnulation?.abort();
    }

    saisie() {
        // Toute frappe invalide la sélection précédente : le champ caché ne
        // doit porter un identifiant que pour une VRAIE sélection, jamais
        // pour un texte tapé librement (évite une soumission avec un id
        // périmé correspondant à un texte modifié depuis).
        if (this.hasHiddenTarget) {
            this.hiddenTarget.value = '';
        }

        window.clearTimeout(this.minuteur);

        const q = this.inputTarget.value.trim();

        if (q.length < this.minLengthValue) {
            this.fermerListe();

            return;
        }

        this.minuteur = window.setTimeout(() => this.rechercher(q), this.debounceValue);
    }

    async rechercher(q) {
        this.controleurAnnulation?.abort();
        this.controleurAnnulation = new AbortController();

        this.inputTarget.classList.add('is-loading');

        try {
            const reponse = await fetch(`${this.urlValue}?q=${encodeURIComponent(q)}`, {
                signal: this.controleurAnnulation.signal,
                headers: { Accept: 'application/json' },
            });

            if (!reponse.ok) {
                this.fermerListe();

                return;
            }

            this.suggestions = await reponse.json();
            this.afficherSuggestions();
        } catch (erreur) {
            if ('AbortError' !== erreur.name) {
                this.fermerListe();
            }
        } finally {
            this.inputTarget.classList.remove('is-loading');
        }
    }

    afficherSuggestions() {
        this.indexSurligne = -1;
        this.listeTarget.innerHTML = '';

        if (0 === this.suggestions.length) {
            this.fermerListe();

            return;
        }

        this.suggestions.forEach((suggestion, index) => {
            const item = document.createElement('li');
            item.className = 'dropdown-item autocomplete-suggestion';
            item.setAttribute('role', 'option');
            item.dataset.index = String(index);
            item.textContent = this.libelleSuggestion(suggestion);
            item.addEventListener('mousedown', (evenement) => {
                // `mousedown` plutôt que `click` : se déclenche AVANT le
                // `blur` du champ texte, qui sinon fermerait la liste avant
                // que le clic n'ait pu être traité.
                evenement.preventDefault();
                this.choisir(suggestion);
            });

            this.listeTarget.appendChild(item);
        });

        this.listeTarget.classList.add('show');
    }

    /**
     * Gabarit d'affichage d'une suggestion — surchargé par le template
     * consommateur en passant `data-autocomplete-champs-affiches-value`
     * (liste de clés séparées par une virgule) ; par défaut, une seule
     * propriété `nom` (cas client).
     */
    libelleSuggestion(suggestion) {
        const champs = (this.element.dataset.autocompleteChampsAffiches || 'nom').split(',');

        return champs.map((champ) => suggestion[champ.trim()]).filter((valeur) => undefined !== valeur).join(' — ');
    }

    clavier(evenement) {
        if (!this.listeTarget.classList.contains('show')) {
            return;
        }

        if ('ArrowDown' === evenement.key) {
            evenement.preventDefault();
            this.deplacerSurbrillance(1);
        } else if ('ArrowUp' === evenement.key) {
            evenement.preventDefault();
            this.deplacerSurbrillance(-1);
        } else if ('Enter' === evenement.key) {
            if (this.indexSurligne >= 0) {
                evenement.preventDefault();
                this.choisir(this.suggestions[this.indexSurligne]);
            }
        } else if ('Escape' === evenement.key) {
            this.fermerListe();
        }
    }

    deplacerSurbrillance(direction) {
        const items = Array.from(this.listeTarget.children);
        if (0 === items.length) {
            return;
        }

        items[this.indexSurligne]?.classList.remove('active');
        this.indexSurligne = (this.indexSurligne + direction + items.length) % items.length;
        items[this.indexSurligne].classList.add('active');
        items[this.indexSurligne].scrollIntoView({ block: 'nearest' });
    }

    choisir(suggestion) {
        this.inputTarget.value = this.libelleSuggestion(suggestion);

        if (this.hasHiddenTarget) {
            this.hiddenTarget.value = suggestion.idClient ?? suggestion.idProduit ?? '';
        }

        this.fermerListe();

        this.element.dispatchEvent(new CustomEvent('autocomplete:selection', {
            detail: suggestion,
            bubbles: true,
        }));
    }

    fermerListe() {
        this.listeTarget.classList.remove('show');
        this.listeTarget.innerHTML = '';
        this.indexSurligne = -1;
    }

    perteFocus() {
        // Délai court : laisse le `mousedown` d'un item de la liste
        // s'exécuter avant la fermeture (voir le commentaire dans
        // `afficherSuggestions()`).
        window.setTimeout(() => this.fermerListe(), 150);
    }
}
```

- [ ] **Step 2 : vérification manuelle**

Différée à la Tâche 8 (nécessite un template qui déclare `data-controller="autocomplete"` avec ses `data-*-value`) —
noter dans le rapport de tâche que ce contrôleur est écrit mais non branché avant la Tâche 8.

- [ ] **Step 3 : commit**

```bash
git add assets/controllers/autocomplete_controller.js
git commit -m "feat(vente): contrôleur Stimulus autocomplete générique"
```

---

## Task 6 — Contrôleur Stimulus `ligne_produit_controller.js` (tableau dynamique)

**Files:**
- Create: `assets/controllers/ligne_produit_controller.js`

**Interfaces:**
- Consumes: événement `autocomplete:selection` (Tâche 5) avec un détail `{idProduit, reference, libelle, quantiteStock}`.
- Produces: contrôleur Stimulus `ligne-produit`, target `corps` (le `<tbody>` du tableau), `gabarit` (un
  `<template>` de ligne), `champRecherche` (l'élément portant `data-controller="autocomplete"` du produit).
  Value `nomChamp` (préfixe des champs de formulaire soumis, ex. `lignes`).

- [ ] **Step 1 : écrire le contrôleur**

```js
import { Controller } from '@hotwired/stimulus';

/**
 * Gère le tableau dynamique de lignes produit du formulaire de saisie de
 * vente (spec docs/superpowers/specs/2026-08-23-formulaire-saisie-vente-dynamique-design.md
 * §2) : ajout au clic sur une suggestion produit, anti-doublon (sélectionne
 * la ligne existante au lieu d'en ajouter une seconde), suppression de
 * ligne, avertissement non bloquant si la quantité saisie dépasse le stock
 * affiché (CLAUDE.md : une commande ne modifie jamais le stock, aucun
 * blocage serveur sur ce point — décision actée le 2026-08-23).
 */
export default class extends Controller {
    static targets = ['corps', 'gabarit', 'champRecherche'];
    static values = { nomChamp: String };

    connect() {
        this.compteur = this.corpsTarget.querySelectorAll('tr').length;
    }

    ajouterDepuisSelection(evenement) {
        const produit = evenement.detail;

        const ligneExistante = this.corpsTarget.querySelector(`tr[data-id-produit="${produit.idProduit}"]`);

        if (null !== ligneExistante) {
            ligneExistante.classList.add('table-active');
            ligneExistante.scrollIntoView({ block: 'center', behavior: 'smooth' });
            window.setTimeout(() => ligneExistante.classList.remove('table-active'), 1200);

            this.reinitialiserChampRecherche();

            return;
        }

        this.ajouterLigne(produit);
        this.reinitialiserChampRecherche();
    }

    ajouterLigne(produit) {
        const fragment = this.gabaritTarget.content.cloneNode(true);
        const ligne = fragment.querySelector('tr');

        ligne.dataset.idProduit = produit.idProduit;
        ligne.querySelector('[data-role="reference"]').textContent = produit.reference;
        ligne.querySelector('[data-role="libelle"]').textContent = produit.libelle;
        ligne.querySelector('[data-role="stock"]').textContent = produit.quantiteStock;

        const champIdProduit = ligne.querySelector('[data-role="id-produit"]');
        champIdProduit.name = `${this.nomChampValue}[${this.compteur}][id_produit]`;
        champIdProduit.value = produit.idProduit;

        const champQuantite = ligne.querySelector('[data-role="quantite"]');
        champQuantite.name = `${this.nomChampValue}[${this.compteur}][quantite]`;
        champQuantite.dataset.stock = produit.quantiteStock;

        this.compteur += 1;

        this.corpsTarget.appendChild(fragment);
    }

    supprimerLigne(evenement) {
        evenement.target.closest('tr').remove();
    }

    verifierQuantite(evenement) {
        const champ = evenement.target;
        const stock = Number(champ.dataset.stock ?? '0');
        const quantite = Number(champ.value);

        const ligne = champ.closest('tr');
        const avertissement = ligne.querySelector('[data-role="avertissement-stock"]');

        if (quantite > stock) {
            avertissement.classList.remove('d-none');
            champ.classList.add('is-warning');
        } else {
            avertissement.classList.add('d-none');
            champ.classList.remove('is-warning');
        }
    }

    reinitialiserChampRecherche() {
        const champTexte = this.champRechercheTarget.querySelector('[data-autocomplete-target="input"]');
        const champCache = this.champRechercheTarget.querySelector('[data-autocomplete-target="hidden"]');

        if (champTexte) {
            champTexte.value = '';
        }
        if (champCache) {
            champCache.value = '';
        }
    }
}
```

- [ ] **Step 2 : vérification manuelle**

Différée à la Tâche 8 (nécessite le gabarit `<template>` et le tableau HTML réels).

- [ ] **Step 3 : commit**

```bash
git add assets/controllers/ligne_produit_controller.js
git commit -m "feat(vente): contrôleur Stimulus ligne-produit (tableau dynamique)"
```

---

## Task 7 — Modal d'ajout rapide de client : contrôleur + partiel Twig

**Files:**
- Create: `assets/controllers/modal_client_controller.js`
- Create: `templates/vente/_modal_ajout_client.html.twig`

**Interfaces:**
- Consumes: `POST /api/vente/clients/creation-rapide` (Tâche 3).
- Produces: contrôleur Stimulus `modal-client`, targets `input` (champ nom), `telephone`, `erreurs` (zone
  d'affichage), `boutonConfirmerSimilarite` (masqué par défaut). Émet `autocomplete:selection` sur l'élément
  `data-modal-client-cible-recherche-outlet` (le composant de recherche client de la Tâche 5) avec le client créé —
  un seul chemin de code pour "client sélectionné", décision actée dans la spec §Frontend.

- [ ] **Step 1 : écrire le partiel Twig du modal**

```twig
{# templates/vente/_modal_ajout_client.html.twig
   Paramètre : `idModal` (string, ex. "modalAjoutClient") — permet plusieurs
   instances sur une même page si nécessaire (pas le cas actuel, mais évite
   un id en dur qui casserait silencieusement si ce partiel était un jour
   inclus deux fois). #}
<div class="modal fade" id="{{ idModal }}" tabindex="-1" aria-hidden="true"
     data-controller="modal-client"
     data-modal-client-url-value="{{ path('vente_creation_rapide_client') }}"
     data-modal-client-csrf-token-value="{{ csrf_token('vente-creation-rapide-client') }}">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Ajouter un client</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fermer"></button>
            </div>
            <div class="modal-body">
                <div data-modal-client-target="erreurs" class="alert alert-danger d-none"></div>

                <div class="mb-3">
                    <label class="form-label" for="{{ idModal }}NomClient">Nom du client</label>
                    <input type="text" class="form-control" id="{{ idModal }}NomClient" data-modal-client-target="input">
                </div>
                <div class="mb-3">
                    <label class="form-label" for="{{ idModal }}TelephoneClient">Téléphone</label>
                    <input type="text" class="form-control" id="{{ idModal }}TelephoneClient" data-modal-client-target="telephone">
                </div>

                <button type="button" class="btn btn-warning d-none" data-modal-client-target="boutonConfirmerSimilarite"
                        data-action="modal-client#confirmerMalgreSimilarite">
                    Continuer quand même
                </button>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annuler</button>
                <button type="button" class="btn btn-primary" data-action="modal-client#soumettre">Enregistrer</button>
            </div>
        </div>
    </div>
</div>
```

- [ ] **Step 2 : écrire le contrôleur**

```js
import { Controller } from '@hotwired/stimulus';

/**
 * Modal d'ajout rapide de client (spec docs/superpowers/specs/2026-08-23-formulaire-saisie-vente-dynamique-design.md
 * §Frontend). Après un succès, ferme le modal et déclenche
 * `autocomplete:selection` sur le champ de recherche client ciblé — chemin
 * de code UNIQUE pour "client sélectionné", qu'il vienne de la recherche ou
 * de cette création, consommé par `ligne_produit_controller.js` /
 * `autocomplete_controller.js` sans distinction.
 */
export default class extends Controller {
    static targets = ['input', 'telephone', 'erreurs', 'boutonConfirmerSimilarite'];
    static values = { url: String, csrfToken: String };
    static outlets = ['autocomplete'];

    soumettre() {
        this.envoyer(false);
    }

    confirmerMalgreSimilarite() {
        this.envoyer(true);
    }

    async envoyer(confirmerMalgreSimilarite) {
        this.erreursTarget.classList.add('d-none');
        this.boutonConfirmerSimilariteTarget.classList.add('d-none');

        const reponse = await fetch(this.urlValue, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                nom: this.inputTarget.value,
                telephone: this.telephoneTarget.value,
                confirmer_malgre_similarite: confirmerMalgreSimilarite,
                _csrf_token: this.csrfTokenValue,
            }),
        });

        const donnees = await reponse.json();

        if (201 === reponse.status) {
            this.fermer();
            this.autocompleteOutlets.forEach((outlet) => {
                outlet.choisir(donnees);
            });

            return;
        }

        if (409 === reponse.status) {
            this.afficherErreur(donnees.alerteSimilarite);
            this.boutonConfirmerSimilariteTarget.classList.remove('d-none');

            return;
        }

        this.afficherErreur((donnees.erreurs || ['Une erreur est survenue.']).join(' '));
    }

    afficherErreur(message) {
        this.erreursTarget.textContent = message;
        this.erreursTarget.classList.remove('d-none');
    }

    fermer() {
        this.inputTarget.value = '';
        this.telephoneTarget.value = '';
        this.erreursTarget.classList.add('d-none');

        const modalElement = this.element;
        const instance = window.bootstrap?.Modal?.getInstance(modalElement);
        instance?.hide();
    }
}
```

Note pour l'implémenteur : `choisir()` sur `autocomplete_controller.js` (Tâche 5) est déjà `public` (méthode de
classe standard, pas préfixée `_`) — aucune modification de ce fichier n'est nécessaire pour que l'outlet Stimulus
puisse l'appeler directement.

- [ ] **Step 3 : vérification manuelle**

Différée à la Tâche 8 (le modal doit être inclus dans une vraie page avec le bouton qui l'ouvre et le champ de
recherche client ciblé en outlet).

- [ ] **Step 4 : commit**

```bash
git add assets/controllers/modal_client_controller.js templates/vente/_modal_ajout_client.html.twig
git commit -m "feat(vente): modal d'ajout rapide de client"
```

---

## Task 8 — Partiels réutilisables + intégration dans `commandes/formulaire.html.twig` (Cas 1)

**Files:**
- Create: `templates/vente/_champ_recherche_client.html.twig`
- Create: `templates/vente/_tableau_lignes_produits.html.twig`
- Modify: `templates/vente/commandes/formulaire.html.twig`

**Interfaces:**
- Consumes: tous les contrôleurs Stimulus des Tâches 5-7, tous les endpoints des Tâches 1-4.
- Produces: partiels paramétrés utilisés tels quels par les Tâches 9 (vente-directe, livraison-sans-bc).

- [ ] **Step 1 : écrire `_champ_recherche_client.html.twig`**

```twig
{# Paramètres : `nomChampCache` (ex. "id_client"), `idClientInitial` (string|null,
   mode modification), `nomClientInitial` (string|null, libellé déjà connu à
   afficher au chargement en mode modification). #}
<div class="mb-3">
    <label class="form-label" for="rechercheClient">Client</label>
    <div class="input-group position-relative" data-controller="autocomplete"
         data-autocomplete-url-value="{{ path('vente_recherche_clients') }}"
         data-autocomplete-min-length-value="2"
         data-autocomplete-champs-affiches="nom"
         data-action="input->autocomplete#saisie keydown->autocomplete#clavier focusout->autocomplete#perteFocus">
        <input type="text" class="form-control" id="rechercheClient" autocomplete="off"
               placeholder="Rechercher un client (2 caractères min.)"
               value="{{ nomClientInitial }}"
               data-autocomplete-target="input">
        <input type="hidden" name="{{ nomChampCache }}" value="{{ idClientInitial }}" data-autocomplete-target="hidden">
        <button type="button" class="btn btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#modalAjoutClient">
            Ajouter un client
        </button>
        <ul class="dropdown-menu position-absolute w-100" style="top: 100%;" data-autocomplete-target="liste" role="listbox"></ul>
    </div>
</div>
```

- [ ] **Step 2 : écrire `_tableau_lignes_produits.html.twig`**

```twig
{# Paramètres : `nomChampLignes` (ex. "lignes"), `lignesInitiales` (list<array{idProduit,
   quantite}>, mode modification/réaffichage), `produitsInitiaux` (array<string, Produit>
   indexé par idProduit — pour retrouver référence/libellé/stock des lignes déjà
   présentes au chargement, sans recharger via l'autocomplete). #}
<div class="card mb-3" data-controller="ligne-produit"
     data-ligne-produit-nom-champ-value="{{ nomChampLignes }}"
     data-action="autocomplete:selection->ligne-produit#ajouterDepuisSelection"
     data-ligne-produit-champ-recherche-outlet="[data-recherche-produit]">
    <div class="card-header">Produits</div>
    <div class="card-body">
        <div class="mb-3 position-relative" data-recherche-produit data-controller="autocomplete"
             data-autocomplete-url-value="{{ path('vente_recherche_produits') }}"
             data-autocomplete-min-length-value="3"
             data-autocomplete-champs-affiches="reference,libelle"
             data-action="input->autocomplete#saisie keydown->autocomplete#clavier focusout->autocomplete#perteFocus">
            <input type="text" class="form-control" autocomplete="off"
                   placeholder="Rechercher un produit par référence ou libellé (3 caractères min.)"
                   data-autocomplete-target="input">
            <input type="hidden" data-autocomplete-target="hidden">
            <ul class="dropdown-menu position-absolute w-100" style="top: 100%;" data-autocomplete-target="liste" role="listbox"></ul>
        </div>

        <table class="table" data-ligne-produit-target="corps-conteneur">
            <thead>
                <tr>
                    <th>Référence</th>
                    <th>Libellé</th>
                    <th>Stock disponible</th>
                    <th>Quantité demandée</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody data-ligne-produit-target="corps">
                {% for ligne in lignesInitiales %}
                    {% set produit = produitsInitiaux[ligne.idProduit] is defined ? produitsInitiaux[ligne.idProduit] : null %}
                    <tr data-id-produit="{{ ligne.idProduit }}">
                        <td data-role="reference">{{ produit ? produit.reference : ligne.idProduit }}</td>
                        <td data-role="libelle">{{ produit ? produit.libelle : '' }}</td>
                        <td data-role="stock">{{ produit ? produit.quantiteEnStock : '' }}</td>
                        <td>
                            <input type="number" min="1" step="1" class="form-control" data-role="quantite"
                                   name="{{ nomChampLignes }}[{{ loop.index0 }}][quantite]"
                                   value="{{ ligne.quantite }}"
                                   data-stock="{{ produit ? produit.quantiteEnStock : 0 }}"
                                   data-action="input->ligne-produit#verifierQuantite">
                            <input type="hidden" data-role="id-produit" name="{{ nomChampLignes }}[{{ loop.index0 }}][id_produit]" value="{{ ligne.idProduit }}">
                            <div class="form-text text-warning d-none" data-role="avertissement-stock">Quantité supérieure au stock disponible.</div>
                        </td>
                        <td>
                            <button type="button" class="btn btn-sm btn-outline-danger" data-action="ligne-produit#supprimerLigne">Supprimer</button>
                        </td>
                    </tr>
                {% endfor %}
            </tbody>
        </table>

        <template data-ligne-produit-target="gabarit">
            <tr>
                <td data-role="reference"></td>
                <td data-role="libelle"></td>
                <td data-role="stock"></td>
                <td>
                    <input type="number" min="1" step="1" class="form-control" data-role="quantite"
                           data-action="input->ligne-produit#verifierQuantite">
                    <input type="hidden" data-role="id-produit">
                    <div class="form-text text-warning d-none" data-role="avertissement-stock">Quantité supérieure au stock disponible.</div>
                </td>
                <td>
                    <button type="button" class="btn btn-sm btn-outline-danger" data-action="ligne-produit#supprimerLigne">Supprimer</button>
                </td>
            </tr>
        </template>
    </div>
</div>
```

Note pour l'implémenteur : le contrôleur `ligne-produit` cible `champRecherche` via
`data-ligne-produit-champ-recherche-outlet="[data-recherche-produit]"` — si l'outlet Stimulus `champRecherche`
(déclaré `static targets` dans `ligne_produit_controller.js`, PAS `static outlets`) ne se résout pas correctement
avec cette syntaxe au moment de l'implémentation (les `targets` scoped au même élément `data-controller`
fonctionnent nativement, un `outlet` est une syntaxe différente pour cibler un AUTRE contrôleur) — utilise plutôt
un `target` classique en ajoutant `data-ligne-produit-target="champRecherche"` directement sur le
`div[data-recherche-produit]` ci-dessus, et retire l'attribut `-outlet` : les deux contrôleurs (`ligne-produit` sur
la `card`, `autocomplete` sur la div de recherche produit) sont bien imbriqués dans le même arbre DOM, donc un
`target` simple suffit et évite la complexité des outlets pour ce cas.

- [ ] **Step 3 : intégrer les partiels dans `commandes/formulaire.html.twig`**

Remplace le contenu du `<form>` existant (de `<label for="selectClient">` jusqu'à la fermeture du `</table>`
inclus, c'est-à-dire les lignes 52-95 du fichier actuel) par :

```twig
        {% include 'vente/_champ_recherche_client.html.twig' with {
            nomChampCache: 'id_client',
            idClientInitial: commande ? commande.idClient : (commandeExistante and commandeExistante.client ? commandeExistante.client.idClient : null),
            nomClientInitial: commandeExistante and commandeExistante.client ? commandeExistante.client.nom : '',
        } %}

        <label for="inputDateCommande">Date de la commande</label>
        <input type="date" name="date_commande" id="inputDateCommande" class="form-control" value="{{ commande and commande.dateCommande ? commande.dateCommande|date('Y-m-d') : (commandeExistante and commandeExistante.dateCommande ? commandeExistante.dateCommande|date('Y-m-d') : '') }}" required>

        <label for="inputNumeroBonCommande">N° de bon de commande (celui du client — laisser vide pour générer automatiquement)</label>
        <input type="text" name="numero_bon_commande" id="inputNumeroBonCommande" class="form-control" maxlength="50" value="{{ commande ? commande.numeroBonCommande : (commandeExistante ? commandeExistante.numeroBonCommande : '') }}">

        {% if erreurs is not empty and 'Ce numéro existe déjà pour ce client. Continuer ?' in erreurs %}
            <div class="form-check mb-3">
                <input type="checkbox" class="form-check-input" name="confirmer_malgre_doublon" id="confirmerMalgreDoublon" value="1">
                <label class="form-check-label" for="confirmerMalgreDoublon">Continuer malgré le doublon de numéro</label>
            </div>
        {% endif %}

        {% include 'vente/_tableau_lignes_produits.html.twig' with {
            nomChampLignes: 'lignes',
            lignesInitiales: lignesExistantes,
            produitsInitiaux: produitsInitiauxParId is defined ? produitsInitiauxParId : {},
        } %}
```

Conserve tel quel le reste du fichier (case `commun`, jeton CSRF, bouton de soumission) — seul le bloc client +
tableau produits est remplacé. Retire aussi le script `filtrerOptionsProduits()` (lignes 102-150 du fichier
actuel) : il n'a plus d'objet, la recherche produit ne charge plus une liste complète d'`<option>` à filtrer.

Dans `src/Controller/Vente/CommandeController.php`, méthode `modifier()` (celle qui prépare `lignesExistantes`),
ajoute une variable `produitsInitiauxParId` à la vue pour permettre au partiel d'afficher référence/libellé/stock
des lignes déjà en base sans un aller-retour JS :

```php
        $produitsInitiauxParId = [];
        foreach ($lignesExistantes as $ligne) {
            $produit = $produitRepository->find($ligne['idProduit']);
            if ($produit instanceof Produit) {
                $produitsInitiauxParId[$ligne['idProduit']] = $produit;
            }
        }
```

Insère ce bloc juste avant le `return $this->render(...)` de `modifier()`, et ajoute `'produitsInitiauxParId' => $produitsInitiauxParId,`
au tableau passé à `render()`. `nouveau()` n'a pas besoin de cette variable (toujours vide à la création) — le
`is defined` du template gère déjà ce cas.

Ajoute enfin l'inclusion du modal en bas du bloc `body`, juste avant la fermeture `{% endblock %}` :

```twig
    {% include 'vente/_modal_ajout_client.html.twig' with { idModal: 'modalAjoutClient' } %}
```

- [ ] **Step 4 : vérification manuelle complète (navigateur)**

Démarrer le serveur de dev, se connecter en magasinier, ouvrir `/commandes/nouveau` :
1. Taper 1 caractère dans le champ client → aucune suggestion. Taper un 2e caractère correspondant à un client
   existant → suggestions affichées avec uniquement le nom. Cliquer une suggestion → champ rempli, `id_client`
   caché renseigné.
2. Cliquer « Ajouter un client », saisir un nom nouveau, Enregistrer → modal se ferme, champ client rempli avec le
   nouveau nom.
3. Taper 2 caractères dans le champ produit → rien. Taper un 3e → suggestions avec référence/libellé/stock.
   Cliquer une suggestion → ligne ajoutée au tableau. Re-sélectionner le même produit → la ligne existante se
   surligne brièvement, aucune ligne dupliquée n'apparaît.
4. Saisir une quantité supérieure au stock affiché → avertissement visuel non bloquant apparaît ; soumettre quand
   même → la commande est créée (pas de blocage serveur).
5. Supprimer une ligne via le bouton dédié → elle disparaît du tableau.
6. Soumettre sans client sélectionné, sans ligne, avec une date vide → chaque cas produit un message d'erreur clair
   côté serveur (comportement déjà existant, à ne pas régresser).
7. Ouvrir `/commandes/{id}/modifier` sur un BC existant → le tableau et le champ client sont pré-remplis
   correctement avec les données actuelles.

Documenter dans le rapport de tâche toute casse visuelle ou JS trouvée et corrigée dans cette même tâche.

- [ ] **Step 5 : commit**

```bash
git add templates/vente/_champ_recherche_client.html.twig templates/vente/_tableau_lignes_produits.html.twig templates/vente/commandes/formulaire.html.twig src/Controller/Vente/CommandeController.php
git commit -m "feat(vente): formulaire de BC dynamique (recherche client/produit, tableau réactif)"
```

---

## Task 9 — Migration de `vente-directe/formulaire.html.twig` et `livraison-sans-bc/formulaire.html.twig`

**Files:**
- Modify: `templates/vente/vente-directe/formulaire.html.twig`
- Modify: `templates/vente/livraison-sans-bc/formulaire.html.twig`

**Interfaces:**
- Consumes: les mêmes partiels que la Tâche 8 (`_champ_recherche_client.html.twig`, `_tableau_lignes_produits.html.twig`,
  `_modal_ajout_client.html.twig`), sans aucune modification de ces fichiers.

- [ ] **Step 1 : lire les deux templates actuels**

Avant de modifier, relis intégralement `templates/vente/vente-directe/formulaire.html.twig` et
`templates/vente/livraison-sans-bc/formulaire.html.twig` — ils sont structurellement proches de
`commandes/formulaire.html.twig` (même `<table>` produit/quantité, même script `filtrerOptionsProduits()` dupliqué)
mais chacun porte ses propres champs spécifiques au Cas (numéro provisoire en lecture seule pour Cas 2/3, etc.) —
NE PAS toucher à ces champs spécifiques, seulement remplacer le bloc client et le bloc tableau produits par les
mêmes `{% include %}` que la Tâche 8, et retirer le script `filtrerOptionsProduits()` dupliqué de chacun.

- [ ] **Step 2 : appliquer la même substitution que la Tâche 8, Step 3, à `vente-directe/formulaire.html.twig`**

Remplace le bloc `<select name="id_client">`/`<table class="table">` de ce fichier par les deux mêmes
`{% include %}` (avec les variables de CE contrôleur — vérifie le nom exact des variables Twig déjà passées par
`VenteDirecteController`, probablement `commande`/`clients`/`produits`, à adapter aux noms réels du template plutôt
que de supposer une correspondance parfaite avec `commandes/formulaire.html.twig`). Retire le script
`filtrerOptionsProduits()` de ce fichier. Ajoute `{% include 'vente/_modal_ajout_client.html.twig' with { idModal: 'modalAjoutClient' } %}`
en bas du `body`.

- [ ] **Step 3 : appliquer la même substitution à `livraison-sans-bc/formulaire.html.twig`**

Même procédure que le Step 2, adaptée aux noms de variables réels de ce contrôleur
(`LivraisonSansBcController`/`ValiderLivraisonSansBonCommandeUseCase` — vérifie le contrôleur avant de modifier le
template, ne suppose pas les noms).

- [ ] **Step 4 : vérification manuelle**

Reproduire le même scénario de vérification que la Tâche 8, Step 4, sur `/vente-directe/nouveau` puis sur
`/livraison-sans-bc/nouveau` (ou les routes réelles — vérifie leurs noms exacts via
`php bin/console debug:router | grep -i vente` / `grep -i livraison`), avec un compte ayant respectivement
`Permission::VENTE_DIRECTE` / `Permission::LIVRAISON_SANS_BC`. Vérifier en particulier qu'aucun champ propre à ces
deux Cas (numéro provisoire, case spécifique) n'a été perdu dans la migration.

- [ ] **Step 5 : commit**

```bash
git add templates/vente/vente-directe/formulaire.html.twig templates/vente/livraison-sans-bc/formulaire.html.twig
git commit -m "feat(vente): migration des formulaires vente directe et livraison sans BC vers les partiels dynamiques"
```

---

## Task 10 — Vérification manuelle finale (le contrôleur, pas un agent) + nettoyage

**Files:** aucun fichier de code — vérification et éventuels correctifs mineurs trouvés en cours de route.

- [ ] **Step 1 : suite complète (les tests EXISTANTS, pas de nouveaux tests pour ce lot)**

```bash
export PATH="/Applications/MAMP/bin/php/php8.4.17/bin:$PATH"
bash /Applications/MAMP/bin/startMysql.sh
php -d memory_limit=1G bin/phpunit
```

Attendu : suite existante toujours verte (aucun test ne couvre le nouveau code de ce lot, mais aucun test existant
ne doit régresser — en particulier `CommandeControllerTest`, `CreerCommandeUseCaseTest`, `PermissionVoterTest`).

- [ ] **Step 2 : lints**

```bash
php bin/console lint:twig templates
php bin/console lint:container
```

- [ ] **Step 3 : grep de cohérence**

```bash
grep -rn "filtrerOptionsProduits" templates/   # doit être vide — script obsolète entièrement retiré
grep -rn "selectProduit" templates/vente/       # doit être vide — ancien <select> natif entièrement remplacé
```

- [ ] **Step 4 : vérification visuelle manuelle dans le navigateur, sur les 3 rôles**

Se connecter successivement avec un compte magasinier, un compte secrétaire (si applicable aux 2 autres
formulaires), et un compte admin (comptes jetables créés puis supprimés après usage — patron déjà établi dans ce
projet) :
- Les 3 formulaires (BC, vente directe, livraison sans BC) affichent la même expérience de recherche
  client/produit, cohérente visuellement (cartes AdminLTE, mêmes classes).
- Le cloisonnement par magasin reste strictement respecté dans la recherche produit (testé Tâche 2, à reconfirmer
  ici dans le contexte complet du formulaire).
- Le modal d'ajout de client fonctionne à l'identique sur les 3 formulaires.
- Aucune régression visuelle sur mobile/tablette (redimensionner la fenêtre du navigateur) — la demande initiale
  du porteur de projet insiste sur « responsive ».

- [ ] **Step 5 : documenter la dette de tests**

Si tout est vert et fonctionnel, ajouter une note courte dans le rapport final de branche (pas un nouveau document)
rappelant explicitement que ce lot n'a AUCUN test automatisé (décision actée), pour que ce ne soit jamais découvert
« silencieusement » plus tard par un futur contributeur qui chercherait la couverture de
`RechercheDocumentVenteController`/`autocomplete_controller.js`.

- [ ] **Step 6 : commit final si des correctifs mineurs ont été faits pendant la vérification**

```bash
git add -A
git commit -m "fix(vente): corrections trouvées lors de la vérification manuelle du formulaire dynamique"
```

(Ne commit que s'il y a effectivement eu des corrections — sinon cette tâche se termine sans nouveau commit.)
