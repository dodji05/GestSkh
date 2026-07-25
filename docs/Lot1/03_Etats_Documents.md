# ÉTATS DES DOCUMENTS ET TRANSITIONS
**Projet SKH — Réécriture Symfony** · Version 1.0 — Lot 1 · Statut : Soumis à validation

Principes directeurs :
1. La structure de la base est figée : **aucune colonne d'état n'est ajoutée** aux tables existantes. Les états des documents existants sont **calculés** à partir des champs présents (flags, liens, agrégats) et encapsulés dans les entités Doctrine.
2. Seuls les documents nouveaux (Inventaire) portent une colonne `Statut` physique.
3. Chaque transition indique : son déclencheur, son impact stock, ses écritures d'audit.
4. Convention : **impact stock = uniquement à la validation d'un BL (sortie), d'une entrée (entrée), d'un inventaire (ajustement)**. Rien d'autre ne touche le stock.

---

## 1. BON DE COMMANDE (Commande)

### 1.1 États calculés

| État | Définition (champs existants) | Description |
|---|---|---|
| `SAISIE` | Document en cours de constitution (panier) | N'existe pas encore en table Commande, ou vient d'être créé sans lignes finalisées |
| `ENREGISTREE` | Ligne Commande + LigneCde présentes ; aucun BL rattaché | Commande enregistrée, non livrée. État normal du type SLC |
| `PARTIELLEMENT_LIVREE` | ≥1 BL rattaché **et** ∃ produit avec Σ livré < Σ commandé | Livraison(s) partielle(s) en cours |
| `TOTALEMENT_LIVREE` | ∀ produit : Σ livré (tous BL) = Σ commandé | Plus rien à livrer |
| `AUTO_EN_ATTENTE_REGULARISATION` | BC auto-généré (Cas 2) : `Esttraite=1, EstCompleted=0, EstRegularise=0`, NuméroBonCommande au format provisoire `BC-{date}-BL-…` | En attente que l'utilisateur saisisse le vrai n° de BC client (911 en historique) |
| `REGULARISEE` | `EstRegularise=1` (combinaison observée 1,1,1) | Régularisée par l'utilisateur (Cas 2) ou automatiquement (Cas 3, immédiat) |

> Les deux axes (avancement de livraison / régularisation) sont **orthogonaux** : une commande peut être TOTALEMENT_LIVREE et AUTO_EN_ATTENTE_REGULARISATION simultanément. L'IHM affichera les deux informations.

### 1.2 Transitions

| # | De → Vers | Déclencheur | Impact stock | Audit |
|---|---|---|---|---|
| T1 | (néant) → ENREGISTREE | Création par l'utilisateur (Cas 1) | **Aucun** (invariant : une commande ne modifie jamais le stock) | CREATION |
| T2 | (néant) → REGULARISEE ou AUTO_EN_ATTENTE_REGULARISATION | Création **automatique** depuis un BL (Cas 3 → auto-régularisée immédiatement ; Cas 2 → en attente) | Aucun | CREATION (Origine AUTO) |
| T3 | ENREGISTREE → PARTIELLEMENT_LIVREE | Validation d'un BL couvrant partiellement la commande | Porté par le BL | — (portée par le BL) |
| T4 | ENREGISTREE / PARTIELLEMENT_LIVREE → TOTALEMENT_LIVREE | Validation du BL soldant la commande | Porté par le BL | — |
| T5 | AUTO_EN_ATTENTE_REGULARISATION → REGULARISEE | **Régularisation** : saisie du vrai NuméroBonCommande ; renseigne DateDeRegularisation, EstRegularise=1, EstCompleted=1 | **Aucun** (règle confirmée) | REGULARISATION (anciennes/nouvelles valeurs : le n° provisoire et le n° définitif) |
| T6 | ENREGISTREE → modifiée | Modification avant toute livraison | Aucun | MODIFICATION |
| T7 | * → supprimée | Suppression (droit restreint ; CASCADE emporte LigneCde et BL rattachés) | ⚠ Interdite dès qu'un BL validé existe (sinon incohérence de stock) — règle bloquante | SUPPRESSION (snapshot complet) |

### 1.3 Règles complémentaires

- La quantité commandée d'un produit ne peut être réduite **en dessous** du cumul déjà livré.
- Le contrôle de livraison s'effectue par couple (IDCommande, IDProduit) en agrégeant les lignes (H1).
- `RefBonLivraison` est maintenu = numéro du **dernier BL émis** de la commande (convention à confirmer, cf. Dictionnaire C.3).

---

## 2. BON DE LIVRAISON (BonLivraison)

### 2.1 États calculés

| État | Définition | Description |
|---|---|---|
| *(pas d'état de saisie)* | Le BL prérempli du Cas 1 est un **écran de saisie**, pas un document : rien n'est persisté avant l'enregistrement | Quantités proposées = restant à livrer, ajustables |
| `VALIDE` | BL enregistré avec ses lignes ; les mouvements LIVRAISON existent | **Le stock est sorti.** État normal de tout BL en base |
| `SUPPRIME_RECREE` | (état terminal virtuel) BL supprimé physiquement dans le cadre du mécanisme de modification | N'existe plus en base ; son histoire persiste dans MouvementStock (NumDocumentSource) et AuditLog (snapshot) |

> Il n'existe **pas** de BL "brouillon" persisté : un BL présent en base a impacté le stock. C'est le comportement de l'application actuelle, reconduit.

### 2.2 Transitions

| # | De → Vers | Déclencheur | Impact stock | Audit |
|---|---|---|---|---|
| T10 | (BC) → écran de saisie prérempli | Génération de la proposition depuis un BC (Cas 1) — **aucune écriture en base** | Aucun | — |
| T11 | (saisie) → VALIDE | Confirmation utilisateur (quantités ajustées ≤ restant à livrer par produit) | **Sortie** : 1 mouvement LIVRAISON par ligne ; QtéEnStock décrémenté ; StockAvant/Après renseignés ; verrou par produit ; 1 transaction | CREATION + MOUVEMENT_STOCK |
| T12 | (néant) → VALIDE | Création directe (Cas 2 / Cas 3) ; le BC lié est créé automatiquement dans la même transaction | **Sortie** (idem T11) | CREATION (BL) + CREATION (BC, AUTO) + MOUVEMENT_STOCK |
| T13 | VALIDE → VALIDE (nouveau document) | **Modification d'un BL validé** — mécanisme validé, 1 transaction : ① snapshot audit (en-tête + lignes) ; ② mouvements ANNULATION_LIVRAISON (restockage intégral) ; ③ suppression physique BL + lignes (CASCADE) ; ④ création du nouveau BL (report NumFacture ; NumBonLivraison réutilisable, H2) ; ⑤ mouvements LIVRAISON (nouvelles quantités) | **Entrées puis sorties** ; solde net = différence | SUPPRESSION (snapshot) + CREATION + MOUVEMENT_STOCK ×n, Motif « Modification BL validé » |
| T14 | VALIDE → (supprimé) | **Annulation pure** d'un BL (sans recréation) | **Entrées** : mouvements ANNULATION_LIVRAISON, restockage intégral ; contrôle : la commande redevient ENREGISTREE ou PARTIELLEMENT_LIVREE | SUPPRESSION (snapshot) + ANNULATION |

### 2.3 Règles complémentaires

- Σ des quantités livrées par produit (tous BL de la commande, y compris celui en cours) ≤ Σ commandée. Contrôle **bloquant** à T11/T12/T13.
- Un BL `commun=1` peut mélanger les produits des deux magasins ; chaque mouvement prend le magasin **du produit**.
- `NumFacture` est une référence externe : jamais générée, toujours reportée lors d'un T13.

---

## 3. ENTRÉE DE STOCK (EntréeStock)

### 3.1 États calculés

| État | Définition | Description |
|---|---|---|
| `VALIDE` | Entrée enregistrée avec ses lignes ; mouvements APPROVISIONNEMENT existants | **Le stock est entré.** Tout enregistrement en base est validé (même logique que le BL) |
| `SUPPRIMEE` | (terminal virtuel) | Annulation par mouvements ANNULATION_APPROVISIONNEMENT puis suppression, snapshot d'audit préalable |

### 3.2 Transitions

| # | De → Vers | Déclencheur | Impact stock | Audit |
|---|---|---|---|---|
| T20 | (néant) → VALIDE | Saisie d'une entrée (fournisseur, lignes, quantités > 0) ; `IDMagasin` désormais **obligatoirement renseigné** (dette D2 stoppée) | **Entrée** : 1 mouvement APPROVISIONNEMENT par ligne ; QtéEnStock incrémenté | CREATION + MOUVEMENT_STOCK |
| T21 | VALIDE → modifiée | Modification d'une entrée validée : même mécanisme que le BL (T13) — annulation intégrale, suppression, recréation, ré-entrée | Sorties puis entrées | idem T13 |
| T22 | VALIDE → SUPPRIMEE | Annulation pure | **Sorties** : ANNULATION_APPROVISIONNEMENT. Contrôle bloquant : le restockage inverse ne peut pas rendre `QtéEnStock` négatif (marchandise déjà revendue) → refus ou compensation partielle commentée | SUPPRESSION + ANNULATION |

> **Décision validée :** la modification d'une entrée validée suit **exactement la même logique que le BL** (T13) : snapshot → mouvements `ANNULATION_APPROVISIONNEMENT` → suppression → recréation → mouvements `APPROVISIONNEMENT`, en une transaction.

---

## 4. INVENTAIRE (nouvelle table — Statut physique)

### 4.1 États (colonne `Statut`)

| État | Description |
|---|---|
| `EN_COURS` | Créé pour un magasin ; lignes ajoutées (QtéThéorique figée à l'ajout de chaque ligne) ; comptage en saisie. Modifiable/supprimable |
| `VALIDE` | Comptage terminé et validé. **Terminal.** Les ajustements sont générés |
| `ANNULE` | Abandonné avant validation. **Terminal.** Aucun impact stock, lignes conservées pour trace |

### 4.2 Transitions

| # | De → Vers | Déclencheur | Impact stock | Audit |
|---|---|---|---|---|
| T30 | (néant) → EN_COURS | Création (choix du magasin, ajout des produits — tout le magasin ou sélection) | Aucun | CREATION |
| T31 | EN_COURS → EN_COURS | Saisie des QtéComptée, ajout/retrait de lignes | Aucun | MODIFICATION |
| T32 | EN_COURS → VALIDE | Validation par un utilisateur habilité (ValidePar/ValideLe). Pour chaque ligne : Écart = QtéComptée − QtéThéorique ; si ≠ 0 → mouvement AJUSTEMENT_INVENTAIRE (E si +, S si −), commentaire de ligne requis ; QtéEnStock := QtéComptée. **1 transaction pour tout l'inventaire.** ⚠ Si QtéEnStock a bougé depuis la saisie (livraison entre-temps), la QtéThéorique est **recalculée au moment de la validation** et l'écart recalculé — règle anti-concurrence | **Ajustements** (E/S par ligne en écart) | VALIDATION + INVENTAIRE_VALIDATION + MOUVEMENT_STOCK ×n |
| T33 | EN_COURS → ANNULE | Abandon | Aucun | ANNULATION |
| T34 | VALIDE → ✗ | Aucune transition : un inventaire validé est immuable. Une erreur post-validation se corrige par un **nouvel inventaire** ou un mouvement COMPENSATION commenté | — | — |

---

## 5. MOUVEMENT DE STOCK (rappel — pas un document, pas d'états)

Un mouvement n'a **pas de cycle de vie** : il n'existe qu'écrit et définitif (décision validée : pas de colonne Statut). Il n'est jamais modifié ni supprimé. Sa seule "évolution" possible est d'être **référencé** par un mouvement COMPENSATION ultérieur (`IDMouvementCompense`), ce qui ne le modifie pas.

| Type de mouvement | Sens autorisé | Document source | Généré par |
|---|---|---|---|
| APPROVISIONNEMENT | E | ENTREE_STOCK | T20 |
| ANNULATION_APPROVISIONNEMENT | S | ENTREE_STOCK | T21/T22 |
| LIVRAISON | S | BON_LIVRAISON | T11/T12/T13⑤ |
| ANNULATION_LIVRAISON | E | BON_LIVRAISON | T13②/T14 |
| AJUSTEMENT_INVENTAIRE | E ou S | INVENTAIRE | T32 |
| INITIALISATION | E | MIGRATION | Bascule (1 par produit, = QtéEnStock au jour J) |
| COMPENSATION | E ou S | (mouvement compensé) | Correction ponctuelle, commentaire obligatoire, droit restreint |

---

## 6. RÉCAPITULATIF DES INTERDITS (invariants transverses)

1. Une commande ne modifie jamais le stock — aucun type de mouvement n'a Commande pour source.
2. Une régularisation ne modifie jamais le stock ni aucun mouvement.
3. Aucun document en base n'est "en brouillon avec stock impacté" ou "validé sans mouvement" : document validé ⇔ mouvements présents (même transaction).
4. Aucun mouvement, aucune ligne d'audit n'est modifié ou supprimé.
5. Aucune suppression de BC n'est possible si un BL validé y est rattaché (T7).
6. Aucune suppression/annulation d'entrée ne peut rendre un stock négatif (T22).
7. Toute suppression physique de document est **précédée** de son snapshot d'audit, dans la même transaction.
