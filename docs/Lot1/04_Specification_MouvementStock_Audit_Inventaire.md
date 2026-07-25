# SPÉCIFICATION DÉTAILLÉE — MOUVEMENTS DE STOCK, AUDIT, INVENTAIRE
**Projet SKH — Réécriture Symfony** · Version 1.0 — Lot 1 · Statut : Soumis à validation

Ce document spécifie le fonctionnement des quatre tables nouvelles (`MouvementStock`, `AuditLog`, `Inventaire`, `LigneInventaire`) : sémantique, invariants, scénarios détaillés, mécanique transactionnelle et stratégie d'audit Symfony. Les structures physiques sont dans le Dictionnaire de données (Partie B) ; les états et transitions dans le document États des documents. **Aucun code n'est produit ici** : les extraits de logique sont des spécifications, pas une implémentation.

---

## 1. MOUVEMENTS DE STOCK

### 1.1 Rôle et positionnement

`MouvementStock` est la **source officielle de vérité** de l'évolution du stock. `Stock.QtéEnStock` reste le solde temps réel affiché et utilisé par l'application (décision validée), mais il est un **dérivé** : chaque variation de QtéEnStock est causée par exactement un mouvement, écrit dans la même transaction. Il ne doit exister aucun chemin de code qui modifie QtéEnStock sans créer de mouvement, ni l'inverse.

### 1.2 Invariants formels

| # | Invariant |
|---|---|
| I1 | Quantité > 0 pour tout mouvement ; le champ `Sens` (E/S) porte la direction |
| I2 | StockAprès = StockAvant + Quantité (si Sens=E) ; StockAvant − Quantité (si Sens=S) |
| I3 | Pour un produit donné, le StockAvant d'un mouvement = le StockAprès du mouvement précédent (chaîne continue depuis INITIALISATION) |
| I4 | À tout instant : Stock.QtéEnStock(produit) = StockAprès du dernier mouvement du produit |
| I5 | Aucun UPDATE ni DELETE sur MouvementStock (applicatif + privilèges SQL INSERT/SELECT) |
| I6 | Toute correction = mouvement COMPENSATION référençant le mouvement corrigé (IDMouvementCompense), commentaire obligatoire |
| I7 | Un mouvement Sens=S ne peut pas produire StockAprès < 0 *(voir §1.6 — règle de stock négatif à valider)* |
| I8 | IDMagasin du mouvement = Produit.IDMagasin au moment du mouvement (jamais l'en-tête du document — cas `commun`) |
| I9 | Document validé ⇔ mouvements présents : même transaction, tout ou rien |
| I10 | **Tout mouvement porte son application émettrice** (`SYMFONY` / `WINDEV`). Les invariants I1 à I9 s'imposent **aux deux applications** (contrat d'interopérabilité, document 14) |

### 1.3 Ordonnancement et concurrence

La chaîne I3 exige que les mouvements d'un même produit soient écrits **séquentiellement**. Mécanique retenue (contexte : un utilisateur par magasin, concurrence faible, mais les documents `commun` et le web multi-session justifient la protection) :

1. Ouverture de la transaction Doctrine (obligatoire — directive C4) ;
2. `SELECT … FOR UPDATE` sur la ligne `Stock` de chaque produit du document (verrou pessimiste), **produits triés par IDProduit** pour prévenir les interblocages entre deux documents croisés ;
3. Lecture de QtéEnStock verrouillé = StockAvant ;
4. Écriture du mouvement (StockAvant/StockAprès calculés) ;
5. Mise à jour de QtéEnStock ;
6. Écritures d'audit ;
7. Commit (ou rollback intégral).

Si la ligne Stock n'existe pas encore pour le produit (dette D4 : 71 produits historiques), elle est **créée à ce moment** avec QtéEnStock=0 avant verrouillage.

### 1.4 Scénarios détaillés

**S1 — Approvisionnement (T20).** Entrée de 24 pots d'antirouille (produit 1, magasin 2, fournisseur 141, entrée APP-00000001, ligne 1). Stock avant : 0.

| Champ | Valeur |
|---|---|
| TypeMouvement / Sens / Quantité | APPROVISIONNEMENT / E / 24 |
| Origine | MANUEL |
| TypeDocumentSource / IDDocumentSource / IDLigneDocumentSource / NumDocumentSource | ENTREE_STOCK / 1 / 1 / APP-00000001 |
| TypeTiers / IDTiers / NomTiers | FOURNISSEUR / 141 / (nom du fournisseur au moment T) |
| IDMagasin | 2 (déduit du produit) |
| StockAvant / StockAprès | 0 / 24 |

**S2 — Livraison partielle (Cas 1, T11).** Commande de 20 tubes ; l'utilisateur livre 15. Mouvement LIVRAISON / S / 15, TypeTiers=CLIENT, StockAvant 40 → StockAprès 25. Le restant à livrer (5) est un calcul, pas une donnée. Une seconde livraison de 5 plus tard : second mouvement, StockAvant 25 → 20. Contrôle bloquant à chaque BL : Σ livré (15+5) ≤ 20.

**S3 — Livraison directe (Cas 2/3, T12).** Une seule transaction : création BL + création BC auto (numéro provisoire ; Cas 3 : EstRegularise=1 immédiat) + mouvements LIVRAISON par ligne + décréments QtéEnStock + audit (2 CREATION dont une Origine AUTO, n MOUVEMENT_STOCK). La **régularisation** ultérieure (Cas 2) ne touche ni Stock ni MouvementStock — elle ne produit qu'un UPDATE de Commande et une ligne d'audit REGULARISATION.

**S4 — Modification d'un BL validé (T13, mécanisme validé).** BL n°BL-VD000-4 : livré 15, l'utilisateur corrige à 12. Une transaction :

| Étape | Écritures |
|---|---|
| ① Snapshot | AuditLog SUPPRESSION : AnciennesValeurs = JSON {en-tête BL + toutes ses lignes}, NumDocument=BL-VD000-4, Motif="Modification BL validé — recréation" |
| ② Restockage | 1 mouvement ANNULATION_LIVRAISON / E / 15 par ligne, NumDocumentSource=BL-VD000-4 (IDDocumentSource pointera un enregistrement disparu — assumé, c'est le rôle de NumDocumentSource) ; QtéEnStock += 15 |
| ③ Suppression | DELETE BonLivraison (CASCADE → LigneBL) |
| ④ Recréation | INSERT nouveau BL : mêmes NumBonLivraison (H2) et NumFacture reportés, nouvelles quantités ; AuditLog CREATION (NouvellesValeurs) |
| ⑤ Déstockage | 1 mouvement LIVRAISON / S / 12 par ligne, source = nouveau BL ; QtéEnStock −= 12 |

Lecture a posteriori de l'historique du produit : … → S 15 (BL-VD000-4) → E 15 (BL-VD000-4, annulation) → S 12 (BL-VD000-4) — l'histoire complète est lisible sans le document d'origine.

**S5 — Ajustement d'inventaire (T32).** Ligne : théorique 27, compté 25 → mouvement AJUSTEMENT_INVENTAIRE / S / 2, source INVENTAIRE/IDInventaire/IDLigneInventaire/NumInventaire, commentaire de ligne repris, QtéEnStock := 25.

**S6 — Compensation ponctuelle (I6).** Le mouvement n°57 (S/10) était une erreur de saisie. Un utilisateur habilité crée : COMPENSATION / E / 10, IDMouvementCompense=57, Commentaire="Erreur de saisie — double validation", sans document source. Le n°57 n'est ni modifié ni supprimé ; il est simplement contre-passé.

**S7 — Initialisation (bascule).** Au jour J : pour chaque produit, 1 mouvement INITIALISATION / E / QtéEnStock courant, Origine=MIGRATION, StockAvant=0, StockAprès=QtéEnStock, Commentaire="Reprise stock WinDev {date}". Les produits à stock 0 reçoivent aussi leur mouvement (Quantité=0 est la **seule exception autorisée** à I1, bornée au type INITIALISATION — ou alternative : pas de mouvement pour les stocks nuls, la chaîne démarrant au premier mouvement réel. **Option à choisir ; recommandation : pas de mouvement pour les stocks nuls**, I1 reste absolu et I3 définit le point de départ de chaque produit à son premier mouvement).

### 1.5 Recalcul de contrôle

Un contrôle périodique (commande console planifiée) recalcule, par produit : QtéCalculée = Σ(E) − Σ(S) et la dernière valeur StockAprès, puis compare à Stock.QtéEnStock. Trois vérifications : I3 (continuité de chaîne), I4 (solde), I2 (arithmétique de chaque mouvement). Tout écart produit un rapport (aucune correction automatique) ; la correction est humaine, par COMPENSATION ou inventaire. Ce contrôle ne s'applique qu'aux mouvements post-bascule (les 14 écarts historiques sont absorbés par l'INITIALISATION — dette D3).

### 1.6 Règle de stock négatif — ✔ tranchée

I7 interdit le stock négatif. Or l'historique montre des écarts, et le terrain peut vendre une marchandise physiquement présente mais informatiquement absente (entrée non saisie). Deux options :

- **Option A (stricte, recommandée)** : blocage. Un BL ne peut pas sortir plus que QtéEnStock. L'utilisateur doit d'abord saisir l'entrée manquante ou une COMPENSATION commentée. Garantit I7, force la discipline de saisie.
- **Option B (souple)** : avertissement non bloquant, stock négatif autorisé, listé dans le rapport de contrôle.

**Décision : Option A retenue.** L'application WinDev bloque déjà la vente sans stock ; le comportement est reconduit à l'identique. Les deux applications appliquent donc la même règle pendant la cohabitation.

---

## 2. INVENTAIRE

### 2.1 Processus nominal

1. **Création** (T30) : choix du magasin ; peuplement des lignes — tout le magasin ou une sélection de produits. QtéThéorique figée ligne par ligne au moment de l'ajout.
2. **Comptage** (T31) : saisie des QtéComptée au fil de l'eau ; l'inventaire reste EN_COURS plusieurs heures/jours si besoin ; les ventes continuent (pas de gel du stock — choix de simplicité assumé, compensé par la règle 3).
3. **Validation** (T32) : pour chaque ligne, la QtéThéorique est **recalculée à l'instant de la validation** (règle anti-concurrence : si une livraison a eu lieu entre l'ajout de la ligne et la validation, l'écart est calculé sur le stock réel du moment) ; Écart = QtéComptée − QtéThéorique recalculée ; ligne en écart → mouvement AJUSTEMENT_INVENTAIRE + mise à jour QtéEnStock ; lignes non comptées (QtéComptée NULL) → **ignorées** (pas d'ajustement) — à valider ; commentaire obligatoire sur toute ligne en écart. Une transaction pour tout l'inventaire, verrous produits triés (§1.3).
4. Un inventaire VALIDE est immuable (T34).

### 2.2 Règles

| # | Règle |
|---|---|
| RI1 | Un inventaire concerne exactement un magasin ; seules les fiches produit de ce magasin peuvent y figurer |
| RI2 | Un produit n'apparaît qu'une fois par inventaire |
| RI3 | Deux inventaires EN_COURS simultanés sur le même magasin : interdit (recommandation, à valider) |
| RI4 | La validation exige un droit spécifique (séparation saisie/validation possible : ValidePar ≠ SaisiPar autorisé mais non exigé — 1 utilisateur/magasin) |
| RI5 | QtéComptée ≥ 0 |
| RI6 | Ligne en écart sans commentaire → validation refusée |

---

## 3. PISTE D'AUDIT

### 3.1 Couverture

| Événement | Déclencheur | Contenu spécifique |
|---|---|---|
| CONNEXION / DECONNEXION | Événements de sécurité Symfony (LoginSuccessEvent, LogoutEvent) ; échecs de connexion journalisés (CONNEXION + Motif="échec") | Utilisateur, SessionId |
| CREATION | Tout document/référentiel créé | NouvellesValeurs |
| MODIFICATION | Tout UPDATE d'entité auditée | AnciennesValeurs + NouvellesValeurs (champs modifiés uniquement) |
| VALIDATION | Validation d'inventaire | — |
| REGULARISATION | T5 | n° provisoire → n° définitif |
| ANNULATION | T14, T22, T33 | Motif |
| SUPPRESSION | Toute suppression physique (dont T13③) | **AnciennesValeurs = snapshot intégral en-tête + lignes** |
| CHANGEMENT_ETAT | Transitions d'état significatives | De → vers |
| IMPRESSION / EXPORT | Génération d'un PDF/impression ; export de données | Entité, NumDocument, périmètre exporté |
| MOUVEMENT_STOCK | Chaque mouvement écrit | IDEntite = IDMouvement |
| INVENTAIRE_VALIDATION / AJUSTEMENT | T32 / COMPENSATION | — |

Réponses garanties : **Qui** (Utilisateur) · **Quoi** (Action+Entite+IDEntite+NumDocument) · **Quand** (DateAction ms) · **Où** (IDMagasin) · **Pourquoi** (Motif) · **Anciennes/Nouvelles valeurs** (JSON). Machine : SessionId uniquement (pas d'IP — décision validée).

### 3.2 Mécanismes Symfony — analyse et architecture retenue

Rappel synthétique de l'analyse comparative (validée en cadrage) :

| Mécanisme | Forces | Faiblesses | Rôle retenu |
|---|---|---|---|
| **Domain Events + Event Subscribers** (EventDispatcher) | Porte l'intention métier (le « pourquoi ») ; découple action et effets ; couvre les événements non-entité (connexion, impression, export) ; testable ; extensible | Discipline requise : un cas d'usage qui n'émet pas son événement = trou d'audit | **Mécanisme principal.** Chaque service métier émet ses événements (BonLivraisonCree, BonLivraisonModifie, CommandeRegularisee, InventaireValide, MouvementEcrit…) ; des subscribers synchrones écrivent l'audit **dans la transaction** |
| **Doctrine Events** (listener `onFlush` unique) | Capture automatique et exhaustive de tout changement d'entité ; anciennes/nouvelles valeurs gratuites (UnitOfWork) ; rien ne peut être oublié | Aveugle au pourquoi ; ne voit pas le non-entité ; à manipuler avec précaution (pas de flush dans le flush) | **Filet de sécurité.** Journalise MODIFICATION/SUPPRESSION techniques avec valeurs avant/après sur les entités auditées, en complément de l'étage métier |
| Service d'audit injecté | Simple, explicite | Appels dispersés, oublis faciles | **Façade unique** (`AuditTrail`) appelée par les deux étages ; jamais appelée directement depuis les contrôleurs |
| Transactions Doctrine | Atomicité document+mouvements+stock+audit | — | **Obligatoires** (directive C4) : encapsulation par un service transactionnel unique ; subscribers d'audit synchrones (pas de Messenger asynchrone pour l'audit — la perte d'un message serait un trou de piste) |

Décision : **architecture hybride à deux étages** — Domain Events (intention, principal) + listener Doctrine (valeurs, filet), convergeant vers la façade `AuditTrail`, le tout synchrone dans la transaction. Aucune logique dans les contrôleurs : contrôleur → service applicatif → service métier → événements → subscribers. Détail des services au Lot 3 (Architecture métier).

### 3.3 Immuabilité — défense en profondeur

1. **Applicatif** : aucun repository ne propose update/delete sur AuditLog et MouvementStock ; entités sans setters post-création.
2. **SQL** : `GRANT SELECT, INSERT ON skh_db.AuditLog TO 'app'@…` (idem MouvementStock) — l'utilisateur applicatif ne **peut pas** modifier ces tables, même en cas de bug ou de compromission applicative.
3. **Rétention** : aucune suppression. Si la volumétrie l'exige un jour : archivage par export + conservation (jamais de purge sèche) — politique détaillée au Lot 3.
4. Option non retenue en V1 (consignée) : chaînage par hachage de l'enregistrement précédent, si une exigence de conformité forte apparaît.

---

## 4. QUESTIONS OUVERTES DE CE LOT (à trancher à la validation)

| # | Question | Statut |
|---|---|---|
| Q1 | Stock négatif | ✔ **Résolu** — WinDev bloque : blocage strict retenu (Option A), invariant I7 confirmé |
| Q2 | INITIALISATION des produits à stock nul : mouvement à 0 ou pas de mouvement ? (§1.4 S7) | Pas de mouvement |
| Q3 | Lignes d'inventaire non comptées (QtéComptée NULL) à la validation : ignorées ou bloquantes ? (§2.1) | Ignorées |
| Q4 | Deux inventaires EN_COURS sur le même magasin : interdit ? (RI3) | Interdit |
| Q5 | Modification d'une entrée de stock validée | ✔ **Résolu** — même logique que le BL |
| Q6 | `RefBonLivraison` en cas de livraisons multiples : dernier BL émis ? (Dictionnaire C.3) | Dernier BL émis |
| Q7 | Réutilisation du NumBonLivraison lors d'un T13 (H2) : confirmée ? | Oui |
