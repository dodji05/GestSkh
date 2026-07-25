# ARCHITECTURE MÉTIER
**Projet SKH — Réécriture WinDev → Symfony 8** · Version 1.0 — Lot 3 · Statut : Soumis à validation

Principe directeur : **aucune logique métier dans les contrôleurs**. Le contrôleur reçoit une requête HTTP, la traduit en commande, délègue, et présente le résultat. Toute la connaissance métier vit dans les services et les entités.

---

## 1. VUE EN COUCHES

```mermaid
flowchart TD
    UI[Contrôleurs / Formulaires / Templates] --> APP[Services applicatifs - orchestration et transaction]
    APP --> DOM[Services métier / Domain Services - règles et invariants]
    APP --> EVT[Domain Events]
    DOM --> ENT[Entités Doctrine - état et cohérence locale]
    APP --> REPO[Repositories - accès aux données]
    EVT --> SUB[Event Subscribers - audit, effets dérivés]
    SUB --> AUD[AuditTrail]
    REPO --> DB[(MariaDB - schéma legacy figé)]
    AUD --> DB
```

| Couche | Responsabilité | Interdits |
|---|---|---|
| **Contrôleurs** | Router, valider le format, appeler un service applicatif, rendre la vue | Aucun calcul métier, aucun accès direct à l'EntityManager, aucun `flush()` |
| **Services applicatifs** | Orchestrer un cas d'usage complet, ouvrir/fermer **la** transaction, séquencer les appels métier, émettre les événements | Ne contiennent pas les règles elles-mêmes |
| **Services métier (Domain Services)** | Porter les règles : contrôles de cumul, de stock, de magasin, génération des mouvements, cohérence des documents | Ne gèrent pas la transaction ni le HTTP |
| **Entités** | État, invariants locaux, états calculés | Pas de dépendance à un service, pas d'accès base |
| **Repositories** | Requêtes, verrous, agrégats de lecture | Aucune règle métier |
| **Subscribers** | Effets transverses (audit) déclenchés par les événements | Ne modifient pas le métier |

---

## 2. SERVICES APPLICATIFS (un par cas d'usage transactionnel)

| Service | Cas d'usage | Séquence |
|---|---|---|
| `EnregistrerEntreeStock` | UC-M3-01 | Contrôles → verrous → création document → mouvements → stock → événements → commit |
| `EnregistrerBonCommande` | UC-M4-01 (étape BC) | Contrôles → création BC + lignes → événement (aucun stock) |
| `GenererBonLivraisonPrerempli` | UC-M4-01 (étape 4) | Calcul du restant à livrer par produit → objet de saisie (aucune écriture) |
| `ValiderBonLivraison` | UC-M4-01 (étapes 5-6) | Contrôles cumul + stock → verrous → BL + lignes → mouvements sortie → stock → `RefBonLivraison` → événements |
| `EnregistrerVenteDirecte` | UC-M4-02 (VD, Cas 3) | Contrôles → BL → **BC auto régularisé** → mouvements → stock → événements |
| `EnregistrerLivraisonSansCommande` | UC-M4-03 (SBC, Cas 2) | Contrôles → BL → **BC auto en attente, numéro provisoire** → mouvements → stock → événements |
| `RegulariserBonCommande` | UC-M4-04 | Contrôles → mise à jour du numéro et des flags → événement (**aucun mouvement**) |
| `ModifierBonLivraison` | UC-M4-06 | Les 5 étapes du mécanisme validé, dans une transaction |
| `AnnulerBonLivraison` | UC-M4-07 | Snapshot → mouvements d'annulation → suppression → événements |
| `CreerInventaire` / `SaisirComptage` / `ValiderInventaire` / `AnnulerInventaire` | UC-M6-01…04 | Validation : recalcul des théoriques sous verrou → ajustements → stock |
| `CreerCompensation` | UC-M5-03 | Contrôles → mouvement inverse → stock → événement |
| `ControlerCoherenceStock` | UC-M5-04 | Lecture seule → rapport d'écarts |
| `MigrerComptesLogin` | UC-M1-02 | Opération unique de bascule |

Chaque service applicatif expose **une seule méthode publique** (`execute(...)` avec un objet de commande typé), ce qui rend le périmètre transactionnel explicite et testable.

---

## 3. SERVICES MÉTIER (Domain Services)

| Service | Responsabilité | Règles portées |
|---|---|---|
| `GestionnaireStock` | **Point de passage unique de toute variation de stock.** Verrouille la ligne Stock, lit StockAvant, écrit le mouvement, met à jour QtéEnStock | RG-STK-05 à 09, 12, 13, 14 |
| `ControleurLivraison` | Calcule le déjà-livré et le restant à livrer par couple (commande, produit) ; vérifie le non-dépassement | RG-VTE-20, 23, 24 |
| `ControleurDisponibilite` | Vérifie la suffisance du stock avant toute sortie | RG-STK-05, RG-VTE-21 |
| `GenerateurNumero` | Numéros de BC provisoires, de BL, d'inventaire | RG-VTE-07, RG-INV-01 |
| `GenerateurBonCommandeAuto` | Crée le BC associé à un BL direct, régularisé (VD) ou en attente (SBC) | RG-VTE-05, 06, 07 |
| `ControleurMagasin` | Cohérence produit/magasin, gestion du flag `commun` | RG-VTE-04, RG-APP-05, RG-STK-12 |
| `CalculateurEtatDocument` | Détermine les états **calculés** des BC, BL, entrées à partir des champs existants | Document États |
| `SnapshotDocument` | Sérialise un document et ses lignes en JSON pour l'audit avant suppression | RG-AUD-04 |
| `ValidateurInventaire` | Recalcul des théoriques, calcul des écarts, exigence de commentaire | RG-INV-06, 07, 08, 09 |

> **`GestionnaireStock` est le composant le plus critique du système.** Aucun autre service, aucun repository, aucune commande console ne doit écrire dans `Stock.QtéEnStock` ou dans `MouvementStock`. Cette règle est vérifiée par un test d'architecture automatisé (voir Plan de tests).

---

## 4. DOMAIN EVENTS

Émis par les services applicatifs après l'action, **consommés de façon synchrone dans la transaction**.

| Événement | Émis par | Consommé pour |
|---|---|---|
| `UtilisateurConnecte` / `ConnexionEchouee` / `UtilisateurDeconnecte` | Sécurité Symfony | Audit |
| `EntreeStockEnregistree` | EnregistrerEntreeStock | Audit |
| `BonCommandeEnregistre` | EnregistrerBonCommande | Audit |
| `BonCommandeGenereAutomatiquement` | GenerateurBonCommandeAuto | Audit (Origine AUTO) |
| `BonCommandeRegularise` | RegulariserBonCommande | Audit (ancien/nouveau numéro) |
| `BonLivraisonValide` | ValiderBonLivraison / ventes directes | Audit |
| `BonLivraisonModifie` | ModifierBonLivraison | Audit (snapshot + recréation) |
| `BonLivraisonAnnule` | AnnulerBonLivraison | Audit |
| `MouvementStockEcrit` | GestionnaireStock | Audit |
| `InventaireValide` | ValiderInventaire | Audit |
| `CompensationCreee` | CreerCompensation | Audit |
| `DocumentImprime` / `DonneesExportees` | Services d'édition | Audit |

**Pourquoi synchrone et non asynchrone (Messenger)** : la perte ou le retard d'un message produirait un trou dans la piste d'audit ou un document sans trace. L'atomicité prime sur la performance — le volume (quelques milliers d'opérations par an) ne justifie aucune file d'attente.

---

## 5. AUDIT — ARCHITECTURE À DEUX ÉTAGES

| Étage | Composant | Rôle | Apporte |
|---|---|---|---|
| **1 — Intention (principal)** | `AuditSubscriber` abonné aux Domain Events | Journalise l'action métier | Le **pourquoi** : « régularisation », « modification de BL », « validation d'inventaire », et tout ce qui n'est pas une entité (connexion, impression, export) |
| **2 — Valeurs (filet)** | `DoctrineAuditListener` sur `onFlush` | Journalise les changements d'entités auditées | Les **anciennes/nouvelles valeurs** issues de l'UnitOfWork, et rattrape ce que l'étage 1 aurait manqué |
| Convergence | Façade `AuditTrail` | Seul point d'écriture dans `AuditLog` | Format homogène, exclusion des champs sensibles (mots de passe) |

Précautions techniques : le listener Doctrine ne déclenche jamais de `flush()` imbriqué (il ajoute ses entités via l'UnitOfWork) ; les entités auditées sont déclarées explicitement (liste blanche) ; les deux étages sont dédupliqués par corrélation (même transaction, même entité, même action).

---

## 6. TRANSACTIONS ET CONCURRENCE

**Règle unique : une opération métier = une transaction.** Le service applicatif est le seul à ouvrir et fermer la transaction ; aucun service métier ne commit.

Séquence type d'une opération de stock :

1. `BEGIN`
2. Contrôles métier (cumul, disponibilité, magasin) — échec ⇒ exception ⇒ rollback
3. `SELECT … FOR UPDATE` sur les lignes `Stock` concernées, **triées par IDProduit** (prévention des interblocages)
4. Écriture du document et de ses lignes
5. Pour chaque ligne : `GestionnaireStock` écrit le mouvement (StockAvant/StockAprès) et met à jour QtéEnStock
6. Émission des Domain Events → écritures d'audit
7. `COMMIT` (ou `ROLLBACK` intégral sur toute exception)

Le contexte est favorable (un utilisateur par magasin), mais le verrouillage est maintenu : il protège les documents `commun`, l'usage web multi-onglets et les évolutions futures. Coût négligeable au volume constaté.

---

## 7. MAPPING DOCTRINE SUR UN SCHÉMA LEGACY FIGÉ

La structure de la base ne change pas : c'est le mapping qui absorbe ses particularités.

| Particularité | Traitement |
|---|---|
| Colonnes accentuées (`Référence`, `Téléphone`, `QtéEnStock`, `IDEntréeStock`…) | Propriétés PHP normalisées (`reference`, `telephone`, `quantiteEnStock`) mappées explicitement sur le nom de colonne réel |
| Fautes figées (`NomFourniseur`, `DerniereConnexioon`, `ModifiePar` sur BL) | Propriétés correctement orthographiées, colonne legacy en `name:` |
| Champ résiduel `bbb` | Non mappé (ignoré) |
| Charset latin1 avec collations hétérogènes | Charset de connexion explicite dans la configuration ; tables nouvelles en utf8mb4 ; tests dédiés sur les libellés accentués |
| Statuts encodés par flags | Méthodes de l'entité (`estRegularise()`, `estEnAttenteDeRegularisation()`, `etatLivraison()`) — **aucune colonne ajoutée** |
| `ON DELETE CASCADE` vers Produit | Jamais déclenché : suppression de produit bloquée applicativement (RG-REF-06) |
| Clés primaires bigint | Identifiants typés `int` PHP, générateur `IDENTITY` |
| Tables immuables | Entités sans setters, repositories sans `remove()`, privilèges SQL restreints |

---

## 8. ORGANISATION DU CODE (proposition)

```
src/
├── Controller/           # HTTP uniquement
├── Application/
│   ├── Command/          # Objets de commande typés
│   └── UseCase/          # Services applicatifs (transaction)
├── Domain/
│   ├── Entity/           # Entités Doctrine (schéma legacy)
│   ├── Service/          # Services métier
│   ├── Event/            # Domain Events
│   └── Exception/        # Exceptions métier porteuses des messages de la matrice
├── Infrastructure/
│   ├── Repository/
│   ├── Audit/            # AuditTrail, subscribers, listener Doctrine
│   └── Doctrine/         # Types, configuration legacy
├── Form/
└── Command/              # Commandes console (contrôle de cohérence, migration)
```

Les messages d'erreur des exceptions métier reprennent **mot pour mot** les libellés de la matrice des règles (document 07), qui reste la référence unique.

---

## 9. RESPONSABILITÉS — RÉCAPITULATIF

| Question | Composant responsable |
|---|---|
| Qui ouvre la transaction ? | Le service applicatif, lui seul |
| Qui décide qu'une livraison est possible ? | `ControleurLivraison` + `ControleurDisponibilite` |
| Qui écrit dans le stock ? | `GestionnaireStock`, exclusivement |
| Qui crée le BC automatique ? | `GenerateurBonCommandeAuto` |
| Qui détermine l'état d'un document ? | `CalculateurEtatDocument` (calcul, sans colonne) |
| Qui écrit l'audit ? | La façade `AuditTrail`, alimentée par les deux étages |
| Qui garantit l'immuabilité ? | L'applicatif (pas de setters/remove) **et** les privilèges SQL |
| Qui vérifie la cohérence a posteriori ? | `ControlerCoherenceStock` (rapport, sans correction automatique) |
