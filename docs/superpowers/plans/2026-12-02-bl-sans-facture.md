# Menu « BL sans facture » Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Un menu listant uniquement les bons de livraison sans n° de facture, avec formulaire multicritère (période, client, produit).

**Architecture:** On étend `BonLivraisonRepository::listerTousVisiblesPar()` / `compterVisiblesPar()` avec trois paramètres optionnels (client, produit, sansFacture) appliqués en SQL ; une nouvelle action dans `BonLivraisonController` rend un nouveau gabarit calqué sur la liste existante. Lecture seule, aucune règle métier.

**Tech Stack:** Symfony 8, Doctrine ORM, Twig, PHPUnit (`KernelTestCase` / `WebTestCase`). PHP : `/Applications/MAMP/bin/php/php8.5.2/bin/php`.

**Spec:** `docs/superpowers/specs/2026-12-02-bl-sans-facture-design.md`

## Global Constraints

- « Sans facture » = `NumFacture` NULL, vide ou blanc (cf. `BonLivraison::aUnNumeroFacture()`), **le n° de proforma est ignoré** : un BL avec proforma mais sans facture apparaît.
- Aucun changement de schéma, aucune écriture, aucun appel à `GestionnaireStock` (CLAUDE.md règles 1, 3, 4).
- La liste `/bons-livraison` existante garde son comportement : les nouveaux paramètres sont optionnels, valeurs par défaut neutres.
- Permission : `Permission::CONSULTER_DOCUMENTS_VENTE` via `denyAccessUnlessGranted()` (jamais `#[IsGranted]`).
- Cloisonnement par magasin : réutiliser `appliquerCloisonnementSql()`, ne pas le dupliquer.
- Commits sans ligne Co-Authored-By seulement si la mémoire projet l'exige : voir `feedback_no_coauthor_trailer` (messages simples).

## Review Focus

- BL `commun` d'un magasinier : le filtre produit ne doit pas faire apparaître un BL dont seules des lignes d'un autre magasin correspondent… (le cloisonnement et le filtre produit sont deux `EXISTS` indépendants : test combiné).
- Filtre produit sur un BL à plusieurs lignes correspondantes : le BL n'apparaît qu'une fois et le total reste exact (`EXISTS`, pas de join).
- `date_fin` = jour même : inclus (fin de journée 23:59:59, parseur existant).
- `client` inconnu / non numérique dans l'URL : liste vide ou filtre ignoré, jamais d'erreur 500.
- Texte produit avec `%` ou `_` : traité comme littéral (échapper les jokers LIKE).

---

### Task 1: Filtres repository (client, produit, sans facture)

**Files:**
- Modify: `src/Infrastructure/Repository/BonLivraisonRepository.php` (`listerTousVisiblesPar`, `compterVisiblesPar`, nouveau helper privé)
- Test: `tests/Integration/BonLivraisonRepositoryListeTest.php` (réutiliser ses helpers de création de BL ; s'ils ne permettent pas de passer `numFacture`/`numProforma`, les étendre)

**Interfaces:**
- Produces:
  - `listerTousVisiblesPar(PerimetreMagasin $perimetre, ?\DateTimeImmutable $dateDebut, ?\DateTimeImmutable $dateFin, ?int $limite = null, ?int $offset = null, ?Client $client = null, ?string $produit = null, bool $sansFacture = false): array`
  - `compterVisiblesPar(PerimetreMagasin $perimetre, ?\DateTimeImmutable $dateDebut, ?\DateTimeImmutable $dateFin, ?Client $client = null, ?string $produit = null, bool $sansFacture = false): int`
  - helper privé `appliquerFiltresSql(QueryBuilder $qb, ?Client $client, ?string $produit, bool $sansFacture): void` utilisé par les deux méthodes.

- [ ] **Step 1: Write failing tests** dans `BonLivraisonRepositoryListeTest` (admin = `PerimetreMagasin` administrateur, dates scopées sur la date des BL jetables comme les tests existants) :
  - `testSansFactureExclutLesBlAvecFactureEtInclutNullVideBlancEtProformaSeule` : 4 BL (facture `'F1'`, facture `null`, facture `'  '`, facture `null` + proforma `'PRO-1'`) → avec `sansFacture: true`, les 3 derniers sont présents, le premier absent ; `compterVisiblesPar(... sansFacture: true)` renvoie le même nombre.
  - `testFiltreClientNeRetourneQueLesBlDeCeClient`.
  - `testFiltreProduitParReferenceEtParLibelleSansDoublonSurPlusieursLignes` : BL à 2 lignes dont les 2 correspondent → 1 seul résultat, count = 1.
  - `testFiltreProduitTraiteLesJokersLikeCommeLitteraux` : `produit: '%'` ne renvoie que les BL dont une référence/libellé contient un `%` littéral (aucun ici).
  - `testFiltresCombinesAvecCloisonnementMagasin` : magasinier magasin 1, BL du magasin 2 avec même client + `sansFacture` → absent.
  - `testSansParametresOptionnelsLeComportementActuelEstInchange` : appel sans nouveaux paramètres renvoie aussi les BL avec facture.

- [ ] **Step 2: Run** `php bin/console` non requis ; `/Applications/MAMP/bin/php/php8.5.2/bin/php vendor/bin/phpunit tests/Integration/BonLivraisonRepositoryListeTest.php` — Expected: FAIL (paramètres inconnus).

- [ ] **Step 3: Implement** les signatures ci-dessus. `appliquerFiltresSql` : client → `c.client = :client` (jointure `c` déjà présente dans la liste ; dans le count, ajouter `leftJoin('b.commande','c')` ou utiliser `IDENTITY`/sous-requête équivalente) ; produit (si non vide après `trim`) → `EXISTS (SELECT 1 FROM App\Domain\Entity\LigneBL lbf JOIN lbf.produit pf WHERE lbf.bonLivraison = b AND (pf.reference LIKE :produit OR pf.libelle LIKE :produit))` avec paramètre `'%'.addcslashes($produit, '%_\\').'%'` (vérifier les noms de propriétés ORM de `Produit` pour référence/libellé) ; sansFacture → `(b.numFacture IS NULL OR TRIM(b.numFacture) = '')`.

- [ ] **Step 4: Run** le même fichier de test — Expected: PASS, et `BonLivraisonListeControllerTest` + `BonLivraisonRepositoryListeTest` entiers verts.

- [ ] **Step 5: Commit** `feat(vente): filtres client/produit/sans facture sur la liste des BL (repository)`.

---

### Task 2: Route, gabarit et menu « BL sans facture »

**Files:**
- Modify: `src/Controller/Vente/BonLivraisonController.php` (nouvelle action ; ajouter `ClientRepository` en injection)
- Create: `templates/vente/bons-livraison/sans-facture.html.twig`
- Modify: `templates/_navigation.html.twig` (entrée sous « Bons de livraison », même `is_granted('CONSULTER_DOCUMENTS_VENTE')`)
- Test: `tests/Integration/BonLivraisonSansFactureControllerTest.php` (nouveau, calqué sur `BonLivraisonListeControllerTest` : mêmes helpers de création d'utilisateur/client/produit/BL)

**Interfaces:**
- Consumes: signatures de la Task 1.
- Produces: route `bon_livraison_sans_facture`, `GET /bons-livraison/sans-facture`, paramètres de requête `date_debut`, `date_fin`, `client` (id), `produit` (texte), `page`.

- [ ] **Step 1: Write failing tests** (`WebTestCase`, filtre de date `2020-06-16` comme les tests existants) :
  - `testLaListeNAfficheQueLesBlSansFacture` : BL avec facture absent du HTML, BL sans facture présent, BL avec proforma seule présent.
  - `testFiltreClientEtProduit` : seul le BL du client/produit demandé apparaît.
  - `testUnMagasinierAccedeEtNeVoitPasLesBlDUnAutreMagasin`.
  - `testUnClientInconnuOuNonNumeriqueDansLUrlNeProduitPasD500` : `client=abc` et `client=99999999` → réponse 200.
  - `testLeMenuContientLeLienBlSansFacture` : GET `/bons-livraison` contient `href` vers `/bons-livraison/sans-facture`.
  - `testUtilisateurNonAuthentifieEstRedirigeVersLaConnexion`.

- [ ] **Step 2: Run** `.../php vendor/bin/phpunit tests/Integration/BonLivraisonSansFactureControllerTest.php` — Expected: FAIL (404 route).

- [ ] **Step 3: Implement** `sansFacture(Request, BonLivraisonRepository, ClientRepository, PerimetreMagasinResolver): Response` avec `#[Route('/bons-livraison/sans-facture', name: 'bon_livraison_sans_facture', methods: ['GET'])]`, déclarée **avant** toute route `/bons-livraison/{id}` (ces dernières ont `requirements: ['id' => '\d+']`, pas de conflit mais vérifier). Reprendre le patron de `liste()` (parseurs de dates, `TAILLE_PAGE`, pagination), avec `sansFacture: true`. Client : `ctype_digit` sur le paramètre puis `ClientRepository::find()`, sinon filtre ignoré. Rendre `facturesAbsentes` comme `liste()`. Gabarit : copie de `liste.html.twig` (titre « BL sans facture ») avec formulaire `.skh-filtre-compact` : dates, `<select name="client">` alimenté par `clientRepository->findBy([], ['nom' => 'ASC'])` (même patron que `vente/recherche/liste.html.twig`), champ texte `produit` (« Produit (référence ou libellé) »), boutons Filtrer/Réinitialiser ; pagination avec `nomRoute: 'bon_livraison_sans_facture'` et `parametresRoute` contenant les 4 filtres ; message vide « Aucun bon de livraison sans facture… ». Menu : lien `bi-receipt` « BL sans facture » après « Bons de livraison ».

- [ ] **Step 4: Run** le fichier de test puis `.../php vendor/bin/phpunit tests/Integration/BonLivraisonListeControllerTest.php tests/Integration/BonLivraisonRepositoryListeTest.php` — Expected: PASS.

- [ ] **Step 5: Vérification manuelle** : se connecter, ouvrir le menu, filtrer ; vérifier que renseigner une facture via l'action existante fait disparaître le BL de la liste.

- [ ] **Step 6: Commit** `feat(vente): menu BL sans facture avec filtres période/client/produit`.

---

## Self-Review

- Couverture spec : menu + route (T2), filtres période/client/produit (T1+T2), définition sans facture/proforma ignorée (T1 test dédié), cloisonnement (T1+T2), pagination (T2), non-régression liste existante (T1 dernier test, T2 step 4).
- Cohérence des types : `bool $sansFacture`, `?Client $client`, `?string $produit` identiques en T1 et T2.
- Note : la spec cite `aNumFacture()` ; le nom réel de la méthode est `aUnNumeroFacture()`.
