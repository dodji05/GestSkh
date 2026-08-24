# DICTIONNAIRE DE DONNÉES — SKH
**Base :** `skh_db` — MariaDB 10.5 — InnoDB — latin1_swedish_ci
**Référence :** dump `skh_db_06-01-2026_08-59-31.sql` (la base réelle fait foi, pas le document de schéma antérieur)
**Version :** 1.0 — Lot 1 · **Statut :** Soumis à validation

Ce dictionnaire couvre : **Partie A** — les 15 tables existantes (figées, non modifiables) ; **Partie B** — les 4 tables nouvelles ; **Partie C** — les relations ; **Annexe D** — dette et anomalies identifiées, hors périmètre.

Conventions : PK = clé primaire · FK = clé étrangère · AI = auto-incrément · ∅ = nullable.

---

# PARTIE A — TABLES EXISTANTES (STRUCTURE FIGÉE)

## A.1 — Commande *(bon de commande client)*

Rôle : en-tête des bons de commande, quel que soit le cas de workflow (saisi par l'utilisateur ou auto-généré depuis un BL). **Une commande ne modifie jamais le stock.**

| Champ | Type | Contrainte métier |
|---|---|---|
| IDCommande | BIGINT PK AI | Identifiant |
| DateCommande | DATE ∅ | Date de la commande (189 NULL en historique, sur BC auto-générés) |
| IDClient | BIGINT FK→Client | Client donneur d'ordre |
| SaisiPar | VARCHAR(40) ∅ | Utilisateur créateur (code agent) |
| SaisiLe | DATETIME NOT NULL | Horodatage de création |
| ModifiéPar | VARCHAR(40) NOT NULL | Dernier modificateur (souvent '' en historique) |
| ModifiéLe | DATETIME ∅ | Horodatage de modification |
| NuméroBonCommande | VARCHAR(50) ∅ | N° du BC. Provisoire `BC-{date}-BL-{numBL}` si auto-généré (Cas 2), remplacé par le vrai n° client à la **régularisation**. Pour le Cas 1 (`ALC`), facultatif — auto-généré au format `BC-{IDMagasin}-{année}-{mois}-{séquence}` si laissé vide à la création ou à la modification |
| Esttraite | TINYINT déf. 0 | Flag traitement |
| EstCompleted | TINYINT déf. 0 | Flag complétion |
| type | VARCHAR(50) NOT NULL | `VD` Vente Directe · `SLC` Sans Livraison Commande · `SBC` Sans Bon de Commande · `ALC` Avec Livraison de Commande ('' sur 54 lignes historiques) |
| EstRegularise | TINYINT déf. 0 | 1 = régularisée. Combinaisons observées : (1,1,1)=régularisée, (1,0,0)=en attente |
| RefBonLivraison | VARCHAR(50) ∅ | N° du BL lié (redondance exploitée par l'applicatif — voir C.3) |
| DateDeRegularisation | DATE ∅ | Date de la régularisation |
| IDMagasin | BIGINT déf. 0 | Magasin du document (sans FK) |
| commun | TINYINT ∅ | 1 = document mixte contenant des produits des **deux** magasins (exception) |

Index : DateCommande, IDClient, SaisiPar, ModifiéPar, RefBonLivraison, IDMagasin, (NuméroBonCommande,IDClient), (NuméroBonCommande,IDMagasin,IDClient). FK réelle : IDClient→Client.

## A.2 — LigneCde *(ligne de bon de commande)*

| Champ | Type | Contrainte métier |
|---|---|---|
| IDLigneCommande | BIGINT PK AI | Identifiant |
| IDCommande | BIGINT FK→Commande **ON DELETE CASCADE** | En-tête |
| Référence | VARCHAR(20) ∅ | Référence produit (copie) |
| LibProd | VARCHAR(40) ∅ | Libellé produit figé au moment de la saisie |
| Quantité | INT déf. 0 | Quantité commandée (entier) |
| IDProduit | BIGINT FK→Produit **ON DELETE CASCADE** ⚠ | Produit |

⚠ Le CASCADE sur IDProduit signifie : supprimer un produit supprime ses lignes de commandes historiques. Non modifiable (structure figée) → parade applicative : interdiction de supprimer un produit référencé (voir BRD R5).

## A.3 — BonLivraison

Rôle : en-tête des bons de livraison. **Seul document qui sort du stock** (à la validation). Peut être supprimé/recréé par le mécanisme de modification (BRD §3.5).

| Champ | Type | Contrainte métier |
|---|---|---|
| IDBonLivraison | BIGINT PK AI | Identifiant |
| IDClient | BIGINT ∅ | Client livré (0 incohérence constatée avec le client de la commande) |
| DateLivraison | DATE ∅ | Date de livraison |
| Observations | LONGTEXT ∅ | Notes |
| SaisiPar | VARCHAR(40) ∅ | Créateur |
| SaisiLe | DATETIME ∅ | Horodatage création |
| IDCommande | BIGINT déf. 0, FK→Commande **ON DELETE CASCADE** | Commande d'origine (source de vérité du lien) |
| NumBonLivraison | VARCHAR(50) **UNIQUE** | N° du BL. Réutilisable lors d'une modification par suppression/recréation (H2) |
| NumFacture | VARCHAR(50) ∅ | Référence de facturation **externe** (2 469 renseignés). À reporter lors d'une modification |
| NumProforma | VARCHAR(50) ∅ | Référence de facture proforma **externe**, même patron que NumFacture. À reporter lors d'une modification. **Colonne ajoutée à cette table legacy — exception ciblée à la règle 1 de CLAUDE.md, voir `docs/00_REVISION_v2.4_Champs_Facture_Proforma_Livraison.md`** |
| IDMagasin | BIGINT déf. 0 | Magasin du document (sans FK) |
| commun | TINYINT ∅ | 1 = document mixte deux magasins |
| ModifiéLe | DATETIME ∅ | — |
| ModifiePar | VARCHAR(50) ∅ | ⚠ orthographe sans accent, différente des autres tables |

Index : IDClient, DateLivraison, SaisiPar, IDCommande, NumFacture, IDMagasin, (IDCommande,NumBonLivraison), (IDCommande,NumBonLivraison,IDMagasin).

## A.4 — LigneBL *(ligne de bon de livraison)*

| Champ | Type | Contrainte métier |
|---|---|---|
| Quantité | BIGINT ∅ | Quantité livrée |
| IDLigneBonLivraison | BIGINT PK AI | Identifiant |
| IDBonLivraison | BIGINT FK→BonLivraison **ON DELETE CASCADE** | En-tête (la CASCADE sert le mécanisme de modification du BL) |
| Référence | VARCHAR(20) ∅ | Référence produit (copie) |
| LibProd | VARCHAR(40) ∅ | Libellé figé |
| IDProduit | BIGINT FK→Produit **ON DELETE CASCADE** ⚠ | Produit |

> **Il n'existe aucun lien LigneBL → LigneCde.** Le contrôle des livraisons partielles s'effectue par agrégation sur le couple (IDCommande, IDProduit) : Σ quantités livrées (tous BL de la commande) ≤ Σ quantités commandées pour ce produit.

## A.5 — EntréeStock *(approvisionnement fournisseur)*

Rôle : en-tête des entrées de stock. **Seul document qui augmente le stock** (hors annulations/ajustements/initialisation).

| Champ | Type | Contrainte métier |
|---|---|---|
| IDFournisseur | BIGINT ∅ FK→Fournisseur | Fournisseur |
| IDEntréeStock | BIGINT PK AI | Identifiant |
| DateAppro | DATE ∅ | Date d'approvisionnement |
| SaisiPar | VARCHAR(40) ∅ | Créateur |
| SaisiLe | DATE ∅ | Date de saisie (DATE, pas DATETIME) |
| RefLivraison | VARCHAR(50) **UNIQUE** | Référence interne. Formats constatés : `1-EAxxxxx` / `2-EAxxxxx` (préfixe = magasin) et libres |
| IDMagasin | BIGINT déf. 0 | ⚠ = 0 sur 100 % de l'historique (497 lignes). Le magasin réel se déduit des produits des lignes. **La nouvelle application doit renseigner ce champ correctement** |

## A.6 — LigneEntreStock

| Champ | Type | Contrainte métier |
|---|---|---|
| IDLigneEntreStock | BIGINT PK AI | Identifiant |
| IDProduit | BIGINT déf. 0, FK→Produit | Produit |
| Référence | VARCHAR(20) ∅ | Référence (copie) |
| Libellé | VARCHAR(50) ∅ | Libellé figé (colonne absente du document de schéma initial) |
| Quantité | INT déf. 0 | Quantité reçue. ⚠ 3 valeurs négatives en historique (retours détournés — pratique abandonnée : les retours sont hors périmètre) |
| IDEntréeStock | BIGINT ∅ FK→EntréeStock | En-tête (FK sans CASCADE) |

## A.7 — Produit

Rôle : catalogue produit, **lié à un magasin** (décision métier : un produit appartient à un seul magasin ; un même article vendu dans les deux magasins = deux fiches distinctes).

| Champ | Type | Contrainte métier |
|---|---|---|
| Référence | VARCHAR(20) **UNIQUE** ∅ | Référence produit — clé métier |
| Libellé | VARCHAR(40) ∅ | Nom (tronqué à 40 sur certaines fiches — figé) |
| Description | LONGTEXT ∅ | — |
| IDProduit | BIGINT PK AI | Identifiant |
| SaisiPar / SaisiLe / ModifiéLe / ModifiéPar | — | Traçabilité de la fiche |
| IDMagasin | BIGINT ∅ FK→Magasin | **Magasin propriétaire** (368 en M1, 900 en M2) |
| code_barre_produit | VARCHAR(50) ∅ | Code-barres EAN-13. ⚠ **Aucune contrainte UNIQUE** en base — voir dette D15. Unicité à garantir **applicativement, dans les deux applications** |
| prix | INT ∅ | Renseigné sur 4 fiches / 1 268 — non exploité, non modifié |

## A.8 — Stock

Rôle : **solde temps réel** par produit. Une ligne par produit (UNIQUE Référence — cohérent car le produit est lié à un magasin ; le stock par magasin s'obtient par jointure Produit.IDMagasin). Décision validée : `QtéEnStock` est incrémenté à chaque entrée, décrémenté à chaque livraison, réajusté à l'inventaire — **toujours dans la même transaction que le mouvement correspondant**, et jamais écrit sans mouvement.

| Champ | Type | Contrainte métier |
|---|---|---|
| Référence | VARCHAR(20) **UNIQUE** ∅ | Référence produit |
| QtéEnStock | BIGINT ∅ | Solde courant |
| IDStock | BIGINT PK AI | Identifiant |
| SaisiPar / SaisiLe / ModifiéPar / ModifiéLe | — | Traçabilité |
| IDProduit | BIGINT ∅ FK→Produit | Produit (⚠ 2 lignes orphelines et 71 produits sans ligne en historique — voir Annexe D) |

## A.9 — Client

| Champ | Type | Contrainte métier |
|---|---|---|
| IDClient | BIGINT PK AI | Identifiant |
| NuméroIFU | VARCHAR(50) déf. '0' | Identifiant fiscal (peu renseigné) |
| Nom | VARCHAR(200) ∅ | Nom/raison sociale (~47 doublons en historique) |
| SaisiPar / SaisiLe / ModifiéPar / ModifiéLe | — | Traçabilité |
| Téléphone | VARCHAR(20) ∅ | 6 renseignés / 1 671 |
| Email | VARCHAR(50) ∅ | — |
| Codeclient | VARCHAR(50) ∅ | Code client (indexé, non unique) |

## A.10 — Fournisseur

| Champ | Type | Contrainte métier |
|---|---|---|
| IDFournisseur | BIGINT PK AI | Identifiant |
| NomFourniseur | VARCHAR(200) ∅ | ⚠ orthographe figée (un seul « s ») — à mapper proprement dans l'entité Doctrine |
| Téléphone | VARCHAR(20) ∅ | — |
| Observations | LONGTEXT ∅ | — |
| SaisiPar / SaisiLe / ModifiéLe / ModifiéPar | — | Traçabilité |
| NuméroIFU | VARCHAR(50) déf. '0' | — |

## A.11 — Magasin

| Champ | Type | Contrainte métier |
|---|---|---|
| IDMagasin | BIGINT PK AI | Identifiant (2 magasins actifs : 1 et 2) |
| NomMagasin | VARCHAR(50) ∅ | — |
| EstActive | TINYINT déf. 0 | — |
| IDMagasinier | BIGINT ∅ FK→Magasinier | Responsable |

## A.12 — Magasinier

| Champ | Type | Contrainte métier |
|---|---|---|
| IDMagasinier | BIGINT PK AI | Identifiant |
| Nom / Prenom | VARCHAR(200) ∅ | — |
| Téléphone | VARCHAR(200) ∅ | — |
| type | VARCHAR(50) ∅ | Catégorie (usage à confirmer) |
| EstActive | TINYINT déf. 0 | — |
| bbb | VARCHAR(50) ∅ | ⚠ champ résiduel sans signification connue — ignoré par la nouvelle application, non supprimé (structure figée) |

## A.13 — ProduitSelectionne

Rôle confirmé : **panier de saisie temporaire** (produits en cours de sélection pendant la constitution d'un document). Table technique, vidée/alimentée au fil de la saisie.

| Champ | Type | Contrainte métier |
|---|---|---|
| IDProduitSelectionne | BIGINT PK AI | — |
| IDProduit | BIGINT déf. 0 **UNIQUE** | Un produit ne peut être qu'une fois dans le panier |
| Reference | VARCHAR(50) déf. '' **UNIQUE** | — |
| Stock | INT déf. 0 | Stock affiché au moment de la sélection |
| Designation | VARCHAR(50) ∅ | — |

> Point d'architecture (Lot 3) : cette table est **globale** (pas de notion d'utilisateur ni de session). En mono-utilisateur WinDev c'était sans conséquence ; en web multi-session, deux saisies simultanées se marcheraient dessus. La structure étant figée, la nouvelle application utilisera de préférence la **session Symfony** comme panier et n'écrira dans cette table que si la compatibilité WinDev l'exige pendant la transition. À trancher au Lot 3.

## A.14 — Login *(authentification legacy — à migrer)*

| Champ | Type | Contrainte métier |
|---|---|---|
| IDLogin | BIGINT PK AI | — |
| MotDePasse | VARCHAR(40) ∅ | ⚠ **stocké en clair** — voir BRD R6 |
| Utilisateur | VARCHAR(40) ∅ | — |
| Administrateur / CompteActif | TINYINT ∅ | — |
| NumAgent | VARCHAR(50) ∅ | Valeur utilisée par les champs `SaisiPar` des documents ('1'…'4') |
| CodeAgent | VARCHAR(50) **UNIQUE** | — |
| DerniereConnexioon | DATE ∅ | ⚠ orthographe figée (double faute) |
| Role | VARCHAR(50) ∅ | MAGASINIER / SECRETAIRE |

Devenir : les comptes sont repris dans `user`, `Login` est désactivée (lecture seule, conservée pour l'interprétation des `SaisiPar` historiques).

## A.15 — user *(authentification Symfony — cible)*

| Champ | Type | Contrainte métier |
|---|---|---|
| id | INT PK AI | — |
| email | VARCHAR(180) NOT NULL **UNIQUE** | Identifiant de connexion |
| roles | LONGTEXT JSON NOT NULL | Rôles Symfony (`ROLE_*`) |
| password | VARCHAR(255) NOT NULL | Hash bcrypt |
| nom / prenoms | VARCHAR(255) ∅ | — |
| first_connexion | TINYINT(1) ∅ | Forcer le changement de mot de passe à la 1re connexion |

---

# PARTIE B — TABLES NOUVELLES (ADDITIVES)

> Créées en **utf8mb4**. Immuabilité de `MouvementStock` et `AuditLog` : aucun UPDATE/DELETE applicatif ; au niveau SQL, l'utilisateur applicatif ne reçoit que INSERT et SELECT sur ces deux tables.

## B.1 — MouvementStock *(source officielle de vérité de l'évolution du stock)* — VALIDÉE

| Champ | Type | Description |
|---|---|---|
| IDMouvement | BIGINT UNSIGNED PK AI | Identifiant |
| IDProduit | BIGINT NOT NULL, FK→Produit (RESTRICT) | Article concerné |
| IDMagasin | BIGINT NOT NULL | Dépôt concerné — **toujours déduit du produit** (Produit.IDMagasin), dénormalisé pour les requêtes. Jamais pris sur l'en-tête du document (cas `commun`) |
| TypeMouvement | VARCHAR(30) NOT NULL | `APPROVISIONNEMENT` · `LIVRAISON` · `ANNULATION_LIVRAISON` · `ANNULATION_APPROVISIONNEMENT` · `AJUSTEMENT_INVENTAIRE` · `INITIALISATION` · `COMPENSATION` |
| Sens | CHAR(1) NOT NULL | `E` (entrée) / `S` (sortie). CHECK : Quantité > 0. Le sens autorisé dépend du type (RG au Lot 2) |
| Quantité | BIGINT NOT NULL, CHECK > 0 | Toujours positive ; le sens porte la direction |
| Origine | VARCHAR(10) NOT NULL | `MANUEL` (action utilisateur) · `AUTO` (généré par le système) · `MIGRATION` (initialisation à la bascule) |
| Application | VARCHAR(10) NOT NULL | **Application émettrice : `SYMFONY` ou `WINDEV`** — indispensable pendant la cohabitation pour tracer l'origine de chaque mouvement |
| TypeDocumentSource | VARCHAR(20) NOT NULL | `ENTREE_STOCK` · `BON_LIVRAISON` · `INVENTAIRE` · `MIGRATION` |
| IDDocumentSource | BIGINT ∅ | ID de l'en-tête source (IDEntréeStock / IDBonLivraison / IDInventaire) |
| IDLigneDocumentSource | BIGINT ∅ | ID de la ligne source (IDLigneEntreStock / IDLigneBonLivraison / IDLigneInventaire) |
| NumDocumentSource | VARCHAR(50) ∅ | Copie du numéro lisible (NumBonLivraison, RefLivraison, NumInventaire). **Survit à la suppression du document** (mécanisme de modification des BL) |
| TypeTiers | VARCHAR(15) ∅ | `CLIENT` / `FOURNISSEUR` — vide pour inventaire, initialisation, compensation |
| IDTiers | BIGINT ∅ | IDClient ou IDFournisseur selon TypeTiers |
| NomTiers | VARCHAR(200) ∅ | Nom du tiers figé au moment du mouvement (survit aux renommages et suppressions) |
| StockAvant | BIGINT NOT NULL | QtéEnStock avant application |
| StockAprès | BIGINT NOT NULL | QtéEnStock après application. Invariant : StockAprès = StockAvant ± Quantité selon Sens |
| IDMouvementCompense | BIGINT ∅, FK→MouvementStock | Sur un mouvement `COMPENSATION` : référence du mouvement qu'il annule (contre-passation). L'historique reste complet : rien n'est effacé |
| PrixUnitaire | DECIMAL(15,2) ∅ | **Réservé évolution future** — non alimenté dans cette version |
| Commentaire | LONGTEXT ∅ | Justification (obligatoire applicativement pour COMPENSATION et AJUSTEMENT_INVENTAIRE en écart) |
| SaisiPar | VARCHAR(180) NOT NULL | Utilisateur (email `user`) |
| SaisiLe | DATETIME(3) NOT NULL | Date et heure (milliseconde) |

Index : (IDProduit, SaisiLe) · (IDMagasin, SaisiLe) · (TypeDocumentSource, IDDocumentSource) · TypeMouvement · SaisiLe · Application.

**Invariants (rappel BRD §3.1) :** aucun mouvement supprimé ni modifié ; correction = mouvement compensatoire ; stock recalculable : pour tout produit, QtéEnStock = StockAprès du dernier mouvement = Σ(E) − Σ(S) depuis l'INITIALISATION. Écriture **sérialisée par produit** (verrou pessimiste sur la ligne Stock dans la transaction) pour garantir la chaîne StockAvant/StockAprès.

## B.2 — Inventaire *(document source des ajustements)* — NOUVELLE

| Champ | Type | Description |
|---|---|---|
| IDInventaire | BIGINT UNSIGNED PK AI | Identifiant |
| NumInventaire | VARCHAR(50) NOT NULL UNIQUE | N° généré (ex. `INV-{magasin}-{année}-{seq}`) |
| IDMagasin | BIGINT NOT NULL | Magasin inventorié (un inventaire = un magasin, H4) |
| Statut | VARCHAR(20) NOT NULL | `EN_COURS` → `VALIDE` \| `ANNULE` (transitions au doc. États) |
| DateInventaire | DATE NOT NULL | Date du comptage |
| Commentaire | LONGTEXT ∅ | — |
| SaisiPar / SaisiLe | VARCHAR(180) / DATETIME NOT NULL | Créateur |
| ValidePar / ValideLe | VARCHAR(180) ∅ / DATETIME ∅ | Valideur (peut différer du créateur) |

## B.3 — LigneInventaire — NOUVELLE

| Champ | Type | Description |
|---|---|---|
| IDLigneInventaire | BIGINT UNSIGNED PK AI | Identifiant |
| IDInventaire | BIGINT NOT NULL, FK→Inventaire (CASCADE tant que EN_COURS uniquement — géré applicativement, la FK reste RESTRICT) | En-tête |
| IDProduit | BIGINT NOT NULL, FK→Produit (RESTRICT) | Produit compté |
| Référence / Libellé | VARCHAR(20) / VARCHAR(100) | Copies figées |
| QtéThéorique | BIGINT NOT NULL | QtéEnStock au moment de l'ajout de la ligne |
| QtéComptée | BIGINT ∅ | Saisie du comptage (NULL = non compté) |
| Écart | BIGINT ∅ | QtéComptée − QtéThéorique (calculé à la validation) |
| Commentaire | LONGTEXT ∅ | Justification de l'écart |

À la **validation** de l'inventaire : pour chaque ligne d'écart ≠ 0, un mouvement `AJUSTEMENT_INVENTAIRE` (Sens selon le signe, Quantité = |écart|) est créé et `QtéEnStock` est réajusté — une seule transaction pour l'ensemble.

## B.4 — AuditLog *(piste d'audit)* — NOUVELLE

| Champ | Type | Description |
|---|---|---|
| IDAudit | BIGINT UNSIGNED PK AI | Identifiant |
| DateAction | DATETIME(3) NOT NULL | **Quand** |
| Utilisateur | VARCHAR(180) NOT NULL | **Qui** (email `user` ; `system` pour les actions automatiques) |
| SessionId | VARCHAR(64) ∅ | Rattachement de session (l'IP n'est pas collectée — décision validée) |
| Action | VARCHAR(40) NOT NULL | **Quoi** : `CONNEXION` · `DECONNEXION` · `CREATION` · `MODIFICATION` · `VALIDATION` · `ANNULATION` · `SUPPRESSION` · `REGULARISATION` · `CHANGEMENT_ETAT` · `IMPRESSION` · `EXPORT` · `MOUVEMENT_STOCK` · `INVENTAIRE_VALIDATION` · `AJUSTEMENT` |
| Entite | VARCHAR(50) ∅ | Table/entité concernée (Commande, BonLivraison, …) |
| IDEntite | BIGINT ∅ | Identifiant de l'enregistrement |
| NumDocument | VARCHAR(50) ∅ | Numéro lisible du document (survit aux suppressions) |
| IDMagasin | BIGINT ∅ | **Où** (si applicable) |
| Motif | VARCHAR(255) ∅ | **Pourquoi** : action métier / événement déclencheur (ex. « Modification BL validé — recréation ») |
| AnciennesValeurs | LONGTEXT JSON ∅ | Snapshot avant (obligatoire pour MODIFICATION et SUPPRESSION ; contient l'en-tête **et les lignes** pour la suppression d'un BL) |
| NouvellesValeurs | LONGTEXT JSON ∅ | Snapshot après |
| Application | VARCHAR(10) NOT NULL | `SYMFONY` ou `WINDEV` — origine de l'action |

Index : DateAction · (Entite, IDEntite) · Utilisateur · Action · NumDocument.

Immuabilité : identique à MouvementStock (INSERT/SELECT uniquement). Alimentation : Domain Events (intention métier) + listener Doctrine `onFlush` (filet de sécurité valeurs avant/après) — architecture détaillée au Lot 3.

---

# PARTIE C — RELATIONS

## C.1 Relations existantes (FK réelles en base)

```
Client (1) ──< Commande                    [Commande_ibfk_1]
Commande (1) ──< BonLivraison              [CASCADE]
Commande (1) ──< LigneCde                  [CASCADE]
BonLivraison (1) ──< LigneBL               [CASCADE]
Produit (1) ──< LigneCde                   [CASCADE ⚠]
Produit (1) ──< LigneBL                    [CASCADE ⚠]
Produit (1) ──< LigneEntreStock            [RESTRICT]
Produit (1) ──< Stock                      [RESTRICT]
Fournisseur (1) ──< EntréeStock            [RESTRICT]
EntréeStock (1) ──< LigneEntreStock        [RESTRICT]
Magasinier (1) ──< Magasin
Magasin (1) ──< Produit
```

## C.2 Relations sans FK (logiques, contrôlées applicativement)

BonLivraison.IDClient → Client · Commande.IDMagasin / BonLivraison.IDMagasin / EntréeStock.IDMagasin → Magasin · SaisiPar → Login.NumAgent (historique) puis user.email (cible).

## C.3 Redondance Commande.RefBonLivraison ↔ BonLivraison.IDCommande

Les deux sens du même lien coexistent. `BonLivraison.IDCommande` (FK) est la **source de vérité** ; `RefBonLivraison` est une redondance exploitée par l'applicatif (confirmé), maintenue par la nouvelle application. ⚠ Avec les **livraisons partielles** (plusieurs BL par commande), ce champ scalaire ne peut porter qu'un numéro : convention retenue — il porte le **dernier BL émis** (à confirmer en validation). 9 incohérences historiques constatées (Annexe D).

## C.4 Relations des tables nouvelles

```
Produit (1) ──< MouvementStock             [RESTRICT]
MouvementStock (0..1) ──< MouvementStock   [IDMouvementCompense]
Magasin (1) ──< Inventaire
Inventaire (1) ──< LigneInventaire         [RESTRICT]
Produit (1) ──< LigneInventaire            [RESTRICT]
MouvementStock →(logique) EntréeStock | BonLivraison | Inventaire   [TypeDocumentSource + IDDocumentSource]
AuditLog →(logique) toute entité            [Entite + IDEntite]
```

Les liens « logiques » de MouvementStock et AuditLog sont volontairement **sans FK** : ils doivent survivre à la suppression physique des documents (mécanisme de modification des BL).

---

# ANNEXE D — DETTE ET ANOMALIES IDENTIFIÉES (HORS PÉRIMÈTRE, NON TRAITÉES)

Consignées pour mémoire. **Aucune action dans ce projet** (structure figée, données historiques intouchées). Chaque point reste candidat à un chantier ultérieur.

| # | Constat | Impact potentiel | Parade dans la nouvelle application |
|---|---|---|---|
| D1 | `ON DELETE CASCADE` de LigneCde/LigneBL vers Produit : supprimer un produit efface l'historique de ventes | Perte d'historique | Interdiction applicative de supprimer un produit référencé |
| D2 | `EntréeStock.IDMagasin` = 0 sur 100 % de l'historique | Stock par magasin non calculable depuis les en-têtes historiques | La nouvelle application renseigne le champ ; le magasin des mouvements vient du produit |
| D3 | 14 soldes `QtéEnStock` ≠ Σ entrées − Σ sorties (historique) | Écarts inexpliqués | Mouvement INITIALISATION à la bascule = point zéro assumé ; premier inventaire recommandé |
| D4 | 71 produits sans ligne Stock ; 2 lignes Stock orphelines | Requêtes de stock incomplètes | Création automatique de la ligne Stock au premier mouvement du produit |
| D5 | 9 `Commande.RefBonLivraison` incohérents avec le BL rattaché | Confusion d'affichage | La nouvelle application maintient la redondance correctement |
| D6 | 3 quantités négatives dans LigneEntreStock (retours détournés) | Sémantique ambiguë | Pratique abandonnée ; retours hors périmètre |
| D7 | Mots de passe `Login` en clair | Sécurité | Migration vers `user` + désactivation + rotation (au périmètre, BRD R6) |
| D8 | `ProduitSelectionne` globale, sans notion d'utilisateur | Collisions en multi-session web | Panier en session Symfony (décision au Lot 3) |
| D9 | Doublons clients (~47), téléphones quasi absents, IFU '0' | Qualité référentiel | Aide à la saisie (recherche avant création) sans dédoublonnage rétroactif |
| D10 | Charset latin1, colonnes accentuées, collations hétérogènes | Risques d'encodage web | Charset de connexion Doctrine explicite ; nouvelles tables en utf8mb4 |
| D11 | Fautes figées : `NomFourniseur`, `DerniereConnexioon`, `ModifiePar` (BL), champ `bbb` | Lisibilité | Mapping Doctrine propre (nom de propriété correct → colonne legacy) |
| D12 | 189 commandes sans date, 54 sans type (historique) | Statistiques faussées | Champs obligatoires dans les formulaires de la nouvelle application |
| D13 | Statut de commande encodé par 3 flags (Esttraite/EstCompleted/EstRegularise) | Expressivité limitée | Interprétation encapsulée dans l'entité Doctrine (méthode de statut calculé) — sans nouvelle colonne |
| D14 | `Produit.prix` INT quasi vide ; aucun montant en base | Pas de valorisation | Hors périmètre ; `MouvementStock.PrixUnitaire` réservé pour l'avenir |
| **D15** | **Codes-barres : 114 doublons** (1 204 codes pour 1 038 valeurs distinctes) et **64 produits sans code**. Génération aléatoire des 12 premiers chiffres (clé EAN-13 correcte, mais unicité non vérifiée) ; aucune contrainte UNIQUE en base | Un scan ne permet pas d'identifier le produit ; collision possible avec des codes GS1 de vrais fabricants | **Au périmètre** : nouveau générateur séquentiel à préfixe `2` (usage interne), unicité vérifiée applicativement dans les **deux** applications ; action de rattrapage des doublons et des codes manquants (UC-M2-06) |
