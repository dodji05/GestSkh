# SFD — SPÉCIFICATIONS FONCTIONNELLES DÉTAILLÉES
**Projet SKH — Réécriture WinDev → Symfony 8** · Version 1.0 — Lot 2 · Statut : Soumis à validation

Référence : BRD, Dictionnaire de données, États des documents, Spécification MouvementStock/Audit/Inventaire (Lot 1).

---

## 1. DÉCISIONS INTÉGRÉES DEPUIS LA VALIDATION DU LOT 1

| # | Décision |
|---|---|
| Q1 | **Blocage strict du stock négatif** : WinDev bloque une livraison supérieure au stock → comportement reconduit (Option A). Invariant I7 confirmé, bloquant |
| P2 | **Chaque cas a son propre menu** : l'utilisateur choisit explicitement le workflow par le point d'entrée. Aucune déduction automatique |
| P1a | `VD` (Vente Directe) = **Cas 3** — livraison directe, BC auto-généré et **auto-régularisé** immédiatement (1 256 occurrences) |
| P1b | `SBC` (Sans Bon de Commande) = **Cas 2** — livraison directe, BC auto-généré **en attente de régularisation** (837 occurrences) |
| P1c | ✔ `ALC` = **Cas 1**. `SLC` = **valeur historique morte** : l'analyse des données montre que SLC (13/01 → 28/04/2025) a été **remplacé par VD** le 28/04/2025 — même famille de numéros `BC-VD…`, aucun recouvrement de période. SLC n'est plus jamais écrit ; les 895 commandes historiques restent lisibles |
| Q2–Q7 | Non bloquants — recommandations du Lot 1 retenues par défaut, ajustables ultérieurement |

---

## 2. DÉCOUPAGE EN MODULES

| Module | Code | Contenu | Priorité |
|---|---|---|---|
| Authentification \& Utilisateurs | M1 | Connexion, rôles, migration Login→user, première connexion | 1 |
| Référentiels | M2 | Produits, Clients, Fournisseurs, Magasins, Magasiniers | 1 |
| Approvisionnements | M3 | Entrées de stock et leurs lignes | 2 |
| Ventes | M4 | Bons de commande, bons de livraison, régularisation — **3 menus** (Cas 1/ALC, VD, SBC) | 2 |
| Stock & Mouvements | M5 | Consultation du stock, historique des mouvements, compensations | 2 |
| Inventaires | M6 | Création, comptage, validation, ajustements | 3 |
| Audit | M7 | Journalisation transverse, consultation de la piste d'audit | 2 (transverse) |
| Éditions & Exports | M8 | Impression des documents, exports, états de stock | 3 |

---

## 3. MODULE M1 — AUTHENTIFICATION ET UTILISATEURS

### UC-M1-01 — Se connecter
**Acteur :** tout utilisateur · **Précondition :** compte actif dans `user`
**Nominal :** saisie email + mot de passe → vérification bcrypt → ouverture de session → audit `CONNEXION` → si `first_connexion = 1`, redirection forcée vers le changement de mot de passe → accueil selon le rôle.
**Alternatifs :** A1 — identifiants invalides : message générique (ne pas indiquer quel champ est faux), audit `CONNEXION` + Motif « échec ». A2 — compte désactivé : accès refusé, audit.
**Exception :** E1 — 5 échecs consécutifs : temporisation (détail au Lot 3, Sécurité).

### UC-M1-02 — Migrer les comptes Login vers user
**Acteur :** administrateur · **Unique, à la bascule**
Chaque compte `Login` actif reçoit un compte `user` (email attribué, mot de passe provisoire, `first_connexion = 1`, rôle mappé MAGASINIER/SECRETAIRE/ADMIN). `Login` passe en lecture seule et n'est plus utilisée que pour interpréter les `SaisiPar` historiques (NumAgent '1'…'4'). Les mots de passe en clair sont neutralisés. Audit `CREATION` par compte.

### UC-M1-03 — Changer son mot de passe
Obligatoire à la première connexion ; possible ensuite. Audit `MODIFICATION` (sans jamais journaliser la valeur du mot de passe, ni ancienne ni nouvelle).

---

## 4. MODULE M2 — RÉFÉRENTIELS

### UC-M2-01 — Créer / modifier un produit
**Acteur :** secrétaire, administrateur
**Nominal :** saisie Référence (unique, 20 car. max), Libellé (40 car. max), Description, **Magasin propriétaire** (obligatoire), code-barres. Enregistrement → création automatique de la ligne `Stock` associée avec QtéEnStock = 0 (comble la dette D4) → audit `CREATION`.
**Règles :** la Référence est unique sur l'ensemble de la base. Un **code-barre EAN-13 est généré automatiquement** (préfixe `2`, séquentiel, unicité vérifiée — voir UC-M2-06). Le changement de magasin ne se fait pas par le formulaire de modification mais par le **transfert de produit** (UC-M2-05), qui trace le mouvement de stock associé.
**Exceptions :** E1 — référence déjà existante : refus. E2 — libellé > 40 caractères : troncature signalée à l'utilisateur avant enregistrement (contrainte de structure figée).

### UC-M2-02 — Supprimer un produit
**Acteur :** administrateur uniquement
**Règle bloquante :** suppression **interdite** si le produit est référencé par une LigneCde, LigneBL, LigneEntreStock, LigneInventaire ou un MouvementStock. Motif : le `ON DELETE CASCADE` existant détruirait l'historique de ventes (dette D1, risque R5). Message : « Produit utilisé dans {n} document(s) — suppression impossible. »
**Alternatif :** proposition de désactivation logique — ⚠ aucune colonne « actif » n'existe sur Produit (structure figée) : à défaut, le produit reste visible. **Point à trancher** : accepter cette limite, ou gérer une liste d'exclusion applicative.

### UC-M2-05 — Transférer un produit d'un magasin à un autre

**Acteur :** habilité (droit à préciser) · **Précondition :** produit existant

**Principe validé — volontairement simple :** le transfert consiste à **changer le magasin de rattachement du produit** (`Produit.IDMagasin`). La fiche et son stock suivent le produit. **Aucun mouvement de stock n'est généré** : rien n'est entré ni sorti, le produit change simplement de dépôt.

**Scénario nominal :**
1. Sélection du produit et du magasin de destination.
2. Mise à jour de `Produit.IDMagasin`.
3. Audit `MODIFICATION`, motif « Transfert de produit », avec **ancien et nouveau magasin** — c'est la trace de l'opération.

**Règles :**
- `QtéEnStock` est inchangé ; la chaîne StockAvant/StockAprès du produit n'est pas affectée.
- Les mouvements antérieurs **conservent leur magasin d'origine** (`IDMagasin` figé à l'écriture) : l'histoire n'est pas réécrite.
- **Conséquence assumée :** le total de stock d'un magasin peut varier sans mouvement correspondant. Le contrôle de cohérence (UC-M5-04) en tient compte : il reste exact **par produit**, et les agrégats par magasin se lisent au regard des transferts journalisés dans l'audit. Aucun faux écart ne doit être signalé.

**Exceptions :** E1 — magasin de destination identique à l'actuel : refus. E2 — produit figurant dans un inventaire en cours : refus jusqu'à validation ou annulation de l'inventaire (sinon l'inventaire porterait sur un produit ayant quitté le magasin).

### UC-M2-06 — Générer les codes-barres manquants ou en doublon

**Acteur :** administrateur
**Contexte :** l'analyse des données montre **114 codes-barres en doublon** et **64 produits sans code-barre**.

**Scénario nominal :**
1. L'écran liste les produits concernés, en distinguant les deux cas.
2. L'utilisateur sélectionne tout ou partie et lance la génération.
3. Pour chaque produit : génération d'un **EAN-13 à préfixe `2`** (plage réservée à l'usage interne), numérotation **séquentielle**, clé de contrôle calculée, **unicité vérifiée** avant attribution.
4. Audit `MODIFICATION` par produit (ancien code, nouveau code).

**Règles :** un produit qui possède déjà un code-barre **unique et valide** n'est jamais modifié. Pour un doublon, seul le produit le plus récent reçoit un nouveau code, celui du plus ancien étant conservé. La génération est également disponible à la création d'un produit (UC-M2-01).
**Exception :** E1 — collision malgré la vérification (concurrence) : nouvelle tentative automatique.

### UC-M2-03 — Créer / modifier un client, un fournisseur
Saisie nom, IFU, téléphone, email, code. **Aide au dédoublonnage** : recherche par nom proposée avant création, avec alerte non bloquante en cas de similarité (réponse à la dette D9, sans dédoublonnage rétroactif). Audit `CREATION` / `MODIFICATION`.

### UC-M2-04 — Gérer les magasins et magasiniers
Consultation et modification (2 magasins actifs). Le champ résiduel `bbb` n'est ni affiché ni alimenté.

---

## 5. MODULE M3 — APPROVISIONNEMENTS

### UC-M3-01 — Saisir une entrée de stock
**Acteur :** magasinier · **Précondition :** fournisseur et produits existants

**Scénario nominal :**
1. Sélection du **magasin** (obligatoire — la dette D2 s'arrête ici : plus jamais d'IDMagasin = 0) et du **fournisseur**.
2. Saisie de la référence de livraison (`RefLivraison`, unique) et de la date d'approvisionnement.
3. Ajout des lignes : produit (restreint aux produits du magasin sélectionné, sauf entrée `commun`), quantité > 0.
4. Validation → **une transaction** : création EntréeStock + LigneEntreStock, un mouvement `APPROVISIONNEMENT` (Sens E) par ligne avec StockAvant/StockAprès, incrément de `QtéEnStock`, écritures d'audit `CREATION` + `MOUVEMENT_STOCK`.
5. Confirmation avec récapitulatif des stocks mis à jour.

**Alternatifs :** A1 — produit absent du catalogue : création à la volée (UC-M2-01) sans perdre la saisie. A2 — plusieurs lignes du même produit : agrégation proposée.
**Exceptions :** E1 — `RefLivraison` déjà utilisée : refus (contrainte UNIQUE). E2 — quantité ≤ 0 : refus (invariant I1). E3 — échec en cours de transaction : rollback intégral, aucun stock modifié, aucun mouvement écrit.

### UC-M3-02 — Modifier ou annuler une entrée validée
Mécanisme symétrique à celui du BL (snapshot → annulation → suppression → recréation), **sous réserve de Q5**. Règle bloquante spécifique : l'annulation ne doit pas rendre un stock négatif (marchandise déjà revendue) → refus avec indication du produit et de la quantité en cause, orientation vers une compensation commentée.

### UC-M3-03 — Consulter l'historique des approvisionnements
Recherche par fournisseur, magasin, période, référence. Accès au détail des lignes et aux mouvements générés.

---

## 6. MODULE M4 — VENTES

> **Quatre points d'entrée distincts dans le menu**, un par cas d'usage (décision P2). L'utilisateur ne choisit jamais un « type » dans un formulaire : le menu détermine le type.

### UC-M4-01 — Cas 1 : Bon de commande puis livraison(s) — *type `ALC`*

**Scénario nominal :**
1. Menu « Commande avec livraison ». Sélection du client, date, n° de bon de commande (celui du client).
2. Ajout des lignes : produit, quantité commandée. **Aucun impact stock** (invariant).
3. Enregistrement du BC → audit `CREATION`. Le numéro de bon de commande est FACULTATIF : laissé vide, il est auto-généré (`BC-{IDMagasin}-{année}-{mois}-{séquence}`). Le système demande alors : « Voulez-vous enregistrer le Bon de Livraison maintenant ? » — Oui enchaîne directement sur l'étape 4 (préparation du BL), Non revient au formulaire vide (la commande reste accessible plus tard via la liste des commandes non soldées, alternatif A1). Un troisième choix, « Modifier », permet de corriger le BC qui vient d'être enregistré (voir UC-M4-01bis).
4. Le système **génère automatiquement un BL prérempli** : une ligne par produit, quantité proposée = **restant à livrer** (commandé − déjà livré).
5. L'utilisateur ajuste les quantités effectivement livrées (peut mettre 0 ou retirer une ligne).
6. Validation du BL → **une transaction** : création BonLivraison + LigneBL, un mouvement `LIVRAISON` (Sens S) par ligne, décrément de `QtéEnStock`, mise à jour de `Commande.RefBonLivraison` (dernier BL émis, Q6), audit.
7. Si tout est livré → commande `TOTALEMENT_LIVREE` ; sinon `PARTIELLEMENT_LIVREE`, et l'utilisateur pourra générer un nouveau BL plus tard (étapes 4 à 6).

**Alternatifs :** A1 — livraison différée : le BC est enregistré seul, le BL est créé ultérieurement depuis la liste des commandes non soldées. A2 — livraison partielle : quantité < restant à livrer. A3 — commande finalement non livrée : elle reste `ENREGISTREE`.
**Exceptions :**
- E1 — **quantité livrée > restant à livrer** : refus bloquant. Contrôle par couple (IDCommande, IDProduit) : Σ livré tous BL + quantité en cours ≤ Σ commandé.
- E2 — **stock insuffisant** : refus bloquant (Q1, comportement WinDev reconduit). Message indiquant produit, stock disponible, quantité demandée.
- E3 — produit du mauvais magasin : autorisé uniquement si le document est marqué `commun`.

### UC-M4-01bis — Modification d'un bon de commande non livré

**Acteur :** magasinier ou administrateur (même permission que la création) · **Précondition :** aucun bon de livraison associé à ce BC.

**Scénario nominal :**
1. Depuis l'écran de confirmation (UC-M4-01, étape 3) ou plus tard, ouverture du formulaire de modification, préempli avec les valeurs actuelles.
2. Modification de n'importe quel champ : client, date, numéro de BC (y compris le vider pour le régénérer), lignes produit/quantité (remplacement intégral, pas une fusion).
3. Enregistrement → mise à jour EN PLACE de la commande existante (même IDCommande) et de ses lignes, audit `MODIFICATION`. Aucun mouvement de stock (une commande ne touche jamais le stock, CLAUDE.md).
4. Retour à l'écran de confirmation (étape 3 de UC-M4-01) avec les nouvelles valeurs.

**Exceptions :** E1 — un bon de livraison existe déjà (même partiel) pour cette commande : modification refusée, message « Cette commande a déjà été livrée, elle ne peut plus être modifiée. » E2/E3 — mêmes règles RG-VTE-01/02/04 que la création (UC-M4-01).

### UC-M4-02 — Cas 3 : Vente directe — *type VD*

**Scénario nominal :**
1. Menu « Vente directe ». Sélection du client, date de livraison.
2. Ajout direct des lignes livrées (produit, quantité).
3. Validation → **une transaction** :
   - création du **BonLivraison** ;
   - création **automatique et transparente** du BonCommande lié : type `VD`, n° auto-généré, `Esttraite=1`, `EstCompleted=1`, **`EstRegularise=1` immédiatement** (auto-régularisation), `DateDeRegularisation` renseignée, lignes LigneCde recopiées des lignes livrées ;
   - un mouvement `LIVRAISON` par ligne, décrément du stock ;
   - audit : `CREATION` (BL) + `CREATION` (BC, Origine AUTO) + `MOUVEMENT_STOCK` ×n.
4. Le BC généré **ne sera jamais régularisé manuellement** : il n'apparaît pas dans la liste des régularisations en attente.

**Exceptions :** E1 — stock insuffisant : refus bloquant. E2 — client inexistant : création à la volée.

### UC-M4-03 — Cas 2 : Livraison sans bon de commande — *type SBC*

**Scénario nominal :**
1. Menu « Livraison sans bon de commande ». Client, date, lignes livrées.
2. Validation → **une transaction** : identique à UC-M4-02 **sauf** que le BC auto-généré porte un **numéro provisoire** (`BC-{date}-BL-{numBL}`), `EstRegularise = 0`, `EstCompleted = 0` → état `AUTO_EN_ATTENTE_REGULARISATION`.
3. Le BC apparaît dans la **liste des commandes à régulariser**.

### UC-M4-04 — Régulariser un bon de commande (suite du Cas 2)

**Acteur :** secrétaire · **Précondition :** BC en attente de régularisation
**Nominal :**
1. Ouverture de la liste « Commandes à régulariser » (911 en historique à la bascule).
2. Sélection d'un BC ; l'écran affiche le n° provisoire, le client, le BL lié et ses lignes.
3. Saisie du **véritable numéro de bon de commande** (celui fourni par le client) et de la date de régularisation.
4. Validation → mise à jour de `NuméroBonCommande`, `DateDeRegularisation`, `EstRegularise=1`, `EstCompleted=1` → audit `REGULARISATION` avec ancien et nouveau numéro.
5. **Aucun impact stock, aucun mouvement** (invariant confirmé).

**Exceptions :** E1 — numéro déjà utilisé pour ce client : alerte non bloquante (aucune contrainte d'unicité en base). E2 — BC déjà régularisé : action indisponible.

### UC-M4-05 — ~~Commande sans livraison (SLC)~~ — **SUPPRIMÉ DU PÉRIMÈTRE**
Aucun menu, aucun cas d'usage. `SLC` est une valeur historique qui n'est plus jamais écrite. Une commande enregistrée sans livraison reste possible via UC-M4-01 (le BL est simplement créé plus tard) et porte le type `ALC`.

### UC-M4-06 — Modifier un bon de livraison validé

**Acteur :** magasinier / administrateur (droit spécifique) · **Précondition :** BL existant
**Nominal — une seule transaction (mécanisme validé) :**
1. Ouverture du BL, modification des quantités ou des lignes.
2. Contrôles préalables : cumul livré ≤ commandé (E1 de UC-M4-01), stock suffisant pour les augmentations (E2).
3. **① Snapshot** intégral (en-tête + lignes) dans `AuditLog`, action `SUPPRESSION`, Motif « Modification BL validé — recréation ».
4. **② Restockage** : mouvements `ANNULATION_LIVRAISON` (Sens E) des quantités initiales, `NumDocumentSource` conservé.
5. **③ Suppression** physique du BL (CASCADE sur LigneBL).
6. **④ Recréation** du BL avec les nouvelles valeurs ; `NumBonLivraison` réutilisé (Q7), `NumFacture` reporté, lien `IDCommande` conservé.
7. **⑤ Déstockage** : mouvements `LIVRAISON` (Sens S) des nouvelles quantités.
8. Audit `CREATION` du nouveau document.
**Exception :** E1 — échec à n'importe quelle étape : rollback intégral, le BL d'origine est intact.

### UC-M4-07 — Annuler un bon de livraison
Étapes ① à ③ uniquement (snapshot, restockage, suppression), sans recréation. La commande liée revient à `ENREGISTREE` ou `PARTIELLEMENT_LIVREE`. Audit `SUPPRESSION` + `ANNULATION`.

### UC-M4-08 — Consulter et rechercher les documents de vente
Recherche multicritère (client, période, magasin, n° BC/BL/facture, état). Affichage des deux axes d'état : avancement de livraison et statut de régularisation. Accès au détail, aux mouvements générés et à la piste d'audit du document.

---

## 7. MODULE M5 — STOCK ET MOUVEMENTS

### UC-M5-01 — Consulter le stock
Liste des produits avec QtéEnStock, filtrée par magasin, référence, libellé. Indication des stocks à zéro. Accès direct à l'historique des mouvements du produit.

### UC-M5-02 — Consulter l'historique des mouvements d'un produit
Chronologie complète : date/heure, type, sens, quantité, stock avant/après, document source (numéro cliquable si le document existe encore, sinon numéro seul), tiers, utilisateur, commentaire. **C'est l'écran qui rend la piste de stock lisible**, y compris pour les BL supprimés/recréés.

### UC-M5-03 — Créer un mouvement de compensation
**Acteur :** administrateur uniquement
Sélection du mouvement erroné → création d'un mouvement inverse `COMPENSATION` (`IDMouvementCompense` renseigné), **commentaire obligatoire**, mise à jour de QtéEnStock, audit `AJUSTEMENT`. Le mouvement d'origine n'est ni modifié ni supprimé. Contrôle : la compensation ne doit pas rendre le stock négatif.

### UC-M5-04 — Contrôle de cohérence du stock
Traitement planifié (et déclenchable manuellement par l'administrateur) : pour chaque produit, vérification de la continuité de la chaîne StockAvant/StockAprès, de l'arithmétique de chaque mouvement, et de l'égalité QtéEnStock = dernier StockAprès = Σ(E) − Σ(S). Production d'un **rapport d'écarts sans correction automatique**. Ne porte que sur les mouvements post-bascule.

---

## 8. MODULE M6 — INVENTAIRES

### UC-M6-01 — Créer un inventaire
Choix du magasin, date, commentaire. Peuplement des lignes : tout le magasin ou sélection de produits. `QtéThéorique` figée à l'ajout de chaque ligne. Statut `EN_COURS`. Audit `CREATION`.
**Règle :** un seul inventaire `EN_COURS` par magasin (Q4).

### UC-M6-02 — Saisir le comptage
Saisie des `QtéComptée` (≥ 0), progressive, sur plusieurs sessions si nécessaire. Le stock **n'est pas gelé** : les ventes continuent pendant le comptage.

### UC-M6-03 — Valider l'inventaire
**Une transaction :**
1. Pour chaque ligne comptée, la `QtéThéorique` est **recalculée à l'instant de la validation** (règle anti-concurrence : intègre les mouvements survenus pendant le comptage) ; Écart = QtéComptée − QtéThéorique recalculée.
2. Toute ligne en écart **exige un commentaire** — sinon validation refusée.
3. Pour chaque écart ≠ 0 : mouvement `AJUSTEMENT_INVENTAIRE` (Sens E si positif, S si négatif, Quantité = |écart|), `QtéEnStock := QtéComptée`.
4. Lignes non comptées (QtéComptée NULL) : **ignorées** (Q3).
5. Statut → `VALIDE`, ValidePar/ValideLe renseignés. Audit `VALIDATION` + `INVENTAIRE_VALIDATION` + `MOUVEMENT_STOCK` ×n.
**Immuabilité :** un inventaire validé ne peut plus être modifié ; une erreur se corrige par un nouvel inventaire ou une compensation.

### UC-M6-04 — Annuler un inventaire en cours
Statut → `ANNULE`, lignes conservées, aucun impact stock, audit `ANNULATION`.

---

## 9. MODULE M7 — AUDIT

### UC-M7-01 — Consulter la piste d'audit
**Acteur :** administrateur
Recherche par utilisateur, période, action, entité, numéro de document, magasin. Affichage des anciennes/nouvelles valeurs en comparaison lisible. **Aucune action de modification ou de suppression n'est proposée** (immuabilité).

### UC-M7-02 — Reconstituer l'historique d'un document
Depuis un document (ou son numéro, même supprimé) : chronologie unifiée des événements d'audit et des mouvements de stock associés. C'est la fonction qui répond à « que s'est-il passé sur ce BL ? ».

### UC-M7-03 — Journalisation transverse (automatique)
Chaque connexion, création, modification, validation, annulation, suppression, régularisation, impression, export et mouvement est journalisé automatiquement (voir architecture, Lot 3). Aucune action utilisateur.

---

## 10. MODULE M8 — ÉDITIONS ET EXPORTS

### UC-M8-01 — Imprimer un document
Édition PDF d'un BC, BL, entrée de stock ou inventaire. **Audit `IMPRESSION`** (utilisateur, document, horodatage).

### UC-M8-02 — Exporter des données
Export tabulaire (stock, mouvements, documents d'une période). **Audit `EXPORT`** avec le périmètre exporté. Droit restreint.

### UC-M8-03 — États de stock
État du stock par magasin à date, liste des mouvements d'une période, rapport de cohérence (UC-M5-04).

---

## 11. RÈGLES TRANSVERSES

| # | Règle |
|---|---|
| RT1 | Toute opération modifiant le stock s'exécute dans **une transaction unique** englobant document + mouvements + QtéEnStock + audit |
| RT2 | Le magasin d'un mouvement vient **toujours du produit**, jamais de l'en-tête du document (cas `commun`) |
| RT3 | Une commande et une régularisation ne modifient **jamais** le stock |
| RT4 | Le stock ne peut jamais devenir négatif (blocage, Q1) |
| RT5 | Aucun mouvement ni ligne d'audit n'est modifiable ou supprimable |
| RT6 | Toute suppression physique de document est précédée de son snapshot d'audit, dans la même transaction |
| RT7 | Les quantités sont des entiers strictement positifs dans les lignes de documents |
| RT8 | Aucune logique métier dans les contrôleurs |

---

## 12. POINTS RESTANT À CONFIRMER

| # | Point | Impact |
|---|---|---|
| PC1 | Attribution de `ALC` et `SLC` aux cas d'usage (hypothèses : Cas 1 / commande sans livraison) | Libellés de menus et règles de génération |
| PC2 | Existe-t-il un menu distinct pour la commande sans livraison (SLC), ou est-ce une variante du Cas 1 ? | Ergonomie du module M4 |
| PC3 | Q5 : la modification d'une entrée de stock validée existe-t-elle dans WinDev ? | Périmètre UC-M3-02 |
| PC4 | Désactivation logique d'un produit : accepter la limite (pas de colonne) ou gérer une exclusion applicative ? | UC-M2-02 |
