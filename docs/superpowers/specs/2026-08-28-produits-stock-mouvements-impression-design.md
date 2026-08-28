# Module Produits — consultation du stock, historique des mouvements, impression

Date : 2026-08-28
Statut : validé par le porteur de projet, prêt pour plan d'implémentation

> **Révision du 2026-08-28 (post-implémentation) : §1/§2 ci-dessous décrivent la version INITIALE**
> **(source `MouvementStock`), depuis remplacée.** Après constat en production que `MouvementStock`
> a un trou d'historique (dette D3 : pas d'INITIALISATION exécutée, les entrées antérieures au début
> du traçage n'y figurent pas) ET garde les versions révolues d'un document modifié (mécanisme
> snapshot/annulation/recréation, immuable), le porteur de projet a demandé de rebasculer les onglets
> Entrées/Sorties/Mouvements et les totaux sur `LigneEntreStock`/`EntréeStock` et `LigneBL`/`BonLivraison` —
> ces tables ne contiennent QUE l'état actuellement en vigueur d'un document (suppression physique +
> recréation à la modification), donc ni trou d'historique ni version fantôme, pour AUCUN rôle. Le
> masquage `ANNULATION_LIVRAISON`/`ANNULATION_APPROVISIONNEMENT` et le dédoublonnage par version
> (ajoutés entre-temps pour magasinier/secrétaire) sont devenus inutiles et ont été retirés : la
> distinction de rôle sur ces onglets n'existe plus, admin inclus. `Stock virtuel` (Σ LigneEntreStock −
> Σ LigneBL) diverge désormais de `Stock actuel` uniquement en présence d'un ajustement d'inventaire
> manuel (`AJUSTEMENT_INVENTAIRE`, visible seulement dans `MouvementStock`, plus représenté sur cette
> fiche) — distinction restaurée, pas un défaut. Voir le docblock de `ProduitController::fiche()` pour
> le détail à jour.

## Contexte

Demande du porteur de projet : faire évoluer la page Produits pour améliorer la consultation du stock,
donner accès à l'historique des mouvements (approvisionnements/livraisons) par produit, et permettre
l'impression d'une sélection de produits (référence, nom, stock disponible).

## 1. Clarifications actées

- **Stock actuel** = `Stock.QtéEnStock` (valeur réelle stockée pour le produit).
- **Stock virtuel** = `totalApprovisionné − totalSorti`, recalculé à partir des mêmes agrégats que
  ceux affichés juste à côté sur la fiche produit, **aucune requête supplémentaire** ni nouveau champ en
  base. Somme brute de TOUS les mouvements `Sens='E'` moins TOUS les mouvements `Sens='S'` — y compris
  ajustements d'inventaire et annulations, sans filtre sur `TypeMouvement` (décision explicite du porteur
  de projet, 2026-08-28). Il est donc normal, sur un produit dont l'historique est intact, que Stock
  virtuel coïncide avec Stock actuel : les deux découlent de la même chaîne de mouvements.
- **Impression** : PDF via `dompdf`, même patron que le module Éditions déjà en place (`ImpressionController`,
  4 documents métier).
- **Liste produits** : paginée (1270 lignes en base aujourd'hui, aucune pagination actuellement — même
  patron `?page=`/taille fixe que les autres écrans du projet). "Sélectionner tout" s'applique à la page
  affichée, pas à l'ensemble du catalogue.
- **N+1** : 3 points de vigilance explicitement demandés par le porteur de projet —
  1. `Produit.magasin` n'est pas en eager-load sur la liste actuelle (`ProduitRepository::listerVisiblesPar()`)
     → corrigé au passage (`leftJoin`+`addSelect`, même patron que les autres repositories déjà corrigés
     dans ce projet).
  2. Le stock affiché en colonne (liste) et sur l'impression doit être chargé en **batch**
     (`StockRepository::trouverQuantitesParProduits()`, déjà existant), jamais une requête par produit.
  3. `MouvementStockRepository::historiqueParProduit()` (déjà existant) est appelé **une seule fois** par
     fiche produit — les 3 onglets (Mouvements/Entrées/Sorties) et les 2 totaux (approvisionné/sorti)
     sont tous dérivés de ce même résultat en PHP, sans requête supplémentaire.

## 2. Fiche produit — informations générales + onglets

Nouvelle route `GET /produits/{id}/fiche` (nom `produit_fiche`), nouvelle action sur
`ProduitController` (ou un contrôleur dédié si le fichier existant grossit trop — à trancher en écrivant
le plan).

**Une seule requête** alimente toute la fiche : `MouvementStockRepository::historiqueParProduit($produit)`
(méthode déjà existante, **inchangée** — elle est aussi utilisée par `ControleurCoherenceStock` (M8), qui
dépend probablement de son ordre chronologique croissant pour vérifier la chaîne `StockAvant`/`StockAprès` ;
ne jamais modifier son tri). À partir de ce résultat unique :

- Total approvisionné = Σ `quantite` des mouvements `Sens='E'`.
- Total sorti = Σ `quantite` des mouvements `Sens='S'`.
- Stock virtuel = Total approvisionné − Total sorti (voir §1).
- **Onglet "Mouvements"** : la liste complète, affichée **inversée** (plus récent en premier) —
  `array_reverse()` fait en PHP dans le contrôleur, jamais dans le repository partagé.
- **Onglet "Entrées"** : la même liste filtrée sur `Sens='E'`.
- **Onglet "Sorties"** : la même liste filtrée sur `Sens='S'`.

**Informations générales** (partie supérieure de la fiche) : Référence, Nom, Stock actuel, Stock virtuel,
Total approvisionné, Total sorti.

**Lien "Détails" par ligne de mouvement** (Entrées/Sorties, pas nécessaire sur l'onglet Mouvements générique) :
- Entrées → route déjà existante `entree_stock_afficher` (`EntreeStockController::afficher()`), via
  `MouvementStock.IDDocumentSource` (`TypeDocumentSource = 'ENTREE_STOCK'`).
- Sorties → route déjà existante `bon_livraison_resume` (`BonLivraisonController::resume()`), via
  `MouvementStock.IDDocumentSource` (`TypeDocumentSource = 'BON_LIVRAISON'`).

Aucun nouvel écran de détail à construire — les deux routes cibles existent déjà et sont directement
réutilisées.

## 3. Liste produits — pagination, sélection, impression

**Liste** (`ProduitController::liste()`) :
- `ProduitRepository::listerVisiblesPar()` gagne `leftJoin('p.magasin', 'm')->addSelect('m')` (fix N+1,
  §1) et des paramètres `?int $limite = null, ?int $offset = null` (même patron SQL déjà établi ailleurs
  dans ce projet).
- Contrôleur : `?page=`, taille fixe, `limite = TAILLE_PAGE + 1` pour détecter une page suivante sans
  `COUNT()` séparé — même patron que les listes déjà paginées (BC, livraisons, ventes directes).
- Colonnes du tableau : case à cocher, Référence, Nom du produit, Stock disponible (batch via
  `StockRepository::trouverQuantitesParProduits()` sur les seuls produits de la page), Action (bouton
  "Détails" → `produit_fiche`).

**Sélection multiple** : case à cocher par ligne, nommée `ids_produits[{IDProduit}]` — convention déjà
utilisée par `ProduitController::extraireIdsProduits()`/`TransfertProduitController::extraireIdsProduits()`,
réutilisée telle quelle (aucune nouvelle convention inventée). "Sélectionner tout"/"Désélectionner tout" :
case à cocher d'en-tête, JS pur (coche/décoche les cases de la page affichée) — pas de composant Stimulus
existant pour ce besoin précis, un contrôleur minimal et réutilisable est ajouté.

**Impression** : nouvelle route `POST /produits/imprimer` (nom `produit_imprimer`).
- Le tableau de la liste devient un `<form>` englobant ; le bouton "Imprimer" soumet ce formulaire.
- Le contrôleur reçoit `ids_produits`, résout les `Produit` correspondants, **revérifie le cloisonnement**
  sur chacun (`estVisiblePar`/périmètre magasin — ne jamais faire confiance aux IDs postés sans
  re-contrôle, même patron défensif que partout ailleurs dans ce projet).
- Stock chargé en batch (§1) sur la sélection résolue.
- PDF généré avec le même patron que `ImpressionController::nouveauDompdf()` (Options `isRemoteEnabled:
  false`, format A4 portrait) ; nouveau template `edition/impression/produits.html.twig`, même style que
  `entree-stock.html.twig` (tableau Référence/Nom/Stock, titre "Liste des produits", date d'impression,
  nombre de produits — éléments facultatifs du cahier des charges, ajoutés puisqu'ils sont simples).
- **Pas d'audit** sur cette impression, contrairement aux 4 impressions de documents déjà en place :
  il n'y a pas de document source unique (`IDDocumentSource`), juste une sélection ad hoc de produits —
  écart assumé par rapport au patron existant, signalé explicitement plutôt que deviné.
- Bouton "Imprimer" désactivé en JS tant qu'aucune case n'est cochée (évite un aller-retour serveur
  inutile) ; le contrôleur refuse aussi proprement une soumission sans aucune sélection (défense en
  profondeur, ne jamais dépendre uniquement du JS).

## 4. Architecture et fichiers touchés

- `src/Infrastructure/Repository/ProduitRepository.php` — `listerVisiblesPar()` : eager-load magasin +
  pagination.
- `src/Controller/Referentiel/ProduitController.php` — `liste()` adapté (pagination + stock batch),
  nouvelle action `fiche()`, nouvelle action `imprimer()`.
- `templates/referentiel/produits/liste.html.twig` — réécrit (checkboxes, colonne stock, bouton
  Imprimer, pagination).
- `templates/referentiel/produits/fiche.html.twig` — nouveau (informations générales + 3 onglets,
  `nav-tabs` Bootstrap déjà disponible dans la base AdminLTE de l'app).
- `templates/edition/impression/produits.html.twig` — nouveau, même style que `entree-stock.html.twig`.
- Contrôleur Stimulus minimal (JS pur) pour "sélectionner tout"/"désélectionner tout".

## 5. Tests

- `ProduitRepository` : pagination (limite/offset), eager-load magasin (pas de requête supplémentaire à
  l'accès), tri, cloisonnement inchangé.
- Écran liste : checkboxes présentes et nommées correctement, pagination fonctionnelle, colonne stock
  correcte (vérité terrain SQL), cloisonnement par magasin inchangé.
- Fiche produit : totaux (approvisionné/sorti/virtuel) corrects par comparaison à une vérité terrain SQL
  directe sur `MouvementStock` ; les 3 onglets filtrent bien par `Sens` ; liens "Détails" pointent vers
  les bonnes routes existantes (`entree_stock_afficher`/`bon_livraison_resume`) avec le bon ID.
- Impression : PDF généré avec exactement les produits sélectionnés (pas plus, pas moins) ; re-vérification
  du cloisonnement sur des IDs postés hors périmètre (doivent être silencieusement exclus, jamais
  provoquer une fuite d'information) ; soumission sans aucune sélection refusée proprement côté serveur.
- Suite complète du projet verte à la fin.

## Hors périmètre

- Aucune nouvelle colonne, aucun changement de structure des tables legacy (CLAUDE.md règle 1) — "stock
  virtuel" est un calcul d'affichage, jamais stocké.
- Aucune modification de `MouvementStockRepository::historiqueParProduit()` ni de son tri (utilisée par
  `ControleurCoherenceStock`, M8 — ne pas casser cette dépendance).
- Aucune nouvelle règle métier de mouvement de stock — uniquement de la consultation/affichage/impression.
- Audit de l'impression de liste de produits — délibérément absent (§3), écart signalé par rapport au
  patron des 4 impressions de documents existantes.
