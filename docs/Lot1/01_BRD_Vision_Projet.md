# BRD — VISION DU PROJET
## Réécriture de l'application de gestion de stock SKH — WinDev → Symfony

**Projet :** SKH — Gestion commerciale et de stock
**Version du document :** 1.0 — Lot 1
**Date :** 25/07/2026
**Statut :** Soumis à validation

---

## 1. Contexte

### 1.1 Situation actuelle

L'entreprise exploite une application de gestion commerciale et de stock développée en **WinDev**, adossée à une base **MySQL/MariaDB** (`skh_db`). L'application est **en production et fonctionne correctement** sur le plan métier.

Elle couvre :
- la gestion des approvisionnements (entrées de stock fournisseurs) ;
- la gestion des commandes clients et des bons de livraison, selon trois workflows distincts ;
- le suivi du stock de deux magasins actifs ;
- les référentiels clients, fournisseurs, produits, magasins, magasiniers.

Volumétrie constatée (dump du 06/01/2026) : 3 051 commandes, 2 714 bons de livraison, 1 268 produits, 1 671 clients, 175 fournisseurs, 497 entrées de stock, 2 magasins, ~4 utilisateurs.

### 1.2 Problème à résoudre

Le problème n'est **pas fonctionnel** : il est **technique**. La stack WinDev pose un problème de **maintenabilité** (compétences, évolutivité, outillage). La décision est de réécrire l'application en **Symfony 8** (PHP), à **iso-fonctionnel**.

Une application web Symfony coexiste déjà partiellement (table `user` au format Symfony présente en base), signe que la migration est amorcée.

### 1.3 Nature du projet

> **Ce projet est une réécriture iso-fonctionnelle, pas une refonte.**
>
> **Cohabitation prolongée assumée :** l'application WinDev et l'application Symfony fonctionneront en parallèle sur la même base distante pendant une période longue, jusqu'au décommissionnement de WinDev. WinDev implémentera `MouvementStock` et `AuditLog` selon le contrat d'interopérabilité (document 14).

- Les workflows métier existants sont **reconduits à l'identique** (ils sont éprouvés en production).
- La structure de la base de données existante est **figée** : les 15 tables actuelles ne sont **pas modifiées** (ni colonnes, ni types, ni contraintes).
- Deux capacités nouvelles sont ajoutées, par **tables additives uniquement** :
  1. la **traçabilité des mouvements de stock** (table `MouvementStock`) ;
  2. la **piste d'audit** (table `AuditLog`) ;
  3. les **inventaires** (tables `Inventaire` + `LigneInventaire`), documents source des ajustements de stock.

---

## 2. Objectifs

| # | Objectif | Mesure de succès |
|---|---|---|
| O1 | Remplacer l'application WinDev par une application Symfony 8 | L'application WinDev peut être décommissionnée |
| O2 | Reconduire les 3 workflows de vente à l'identique | Les utilisateurs retrouvent leurs processus sans réapprentissage métier |
| O3 | Tracer chaque mouvement de stock | 100 % des variations de `QtéEnStock` expliquées par un mouvement |
| O4 | Mettre en place une piste d'audit complète | Toute opération répond à : qui, quoi, quand, où, pourquoi, anciennes/nouvelles valeurs |
| O5 | Permettre les inventaires et réajustements de stock | Écarts constatés → ajustements documentés et tracés |
| O6 | Améliorer la maintenabilité | Code Symfony structuré en services, sans logique métier dans les contrôleurs, testé |

### Hors objectifs (explicitement exclus du périmètre)

- Gestion des retours (clients ou fournisseurs) ;
- Gestion des unités et conditionnements ;
- Valorisation du stock (CUMP, FIFO) ;
- Facturation (les numéros de facture restent une référence externe) ;
- Modification de la structure des 15 tables existantes ;
- Correction des anomalies de données historiques (consignées en annexe du dictionnaire de données, non traitées) ;
- Gestion multi-société, multi-devise, codes-barres avancés.

Le champ `PrixUnitaire` (nullable) de `MouvementStock` est prévu **pour une évolution future** ; il n'est porté par aucune fonctionnalité de cette version.

---

## 3. Besoins métier

### 3.1 Principes fondamentaux du stock (invariants)

1. Le stock est **augmenté uniquement** par les approvisionnements (et les annulations de livraison, les ajustements positifs, l'initialisation).
2. Le stock est **diminué uniquement** par les livraisons effectivement réalisées (et les ajustements négatifs).
3. **Une commande ne modifie jamais le stock.**
4. La **régularisation** d'un bon de commande ne modifie jamais le stock.
5. `Stock.QtéEnStock` est tenu **en temps réel** : incrémenté à chaque entrée, décrémenté à chaque livraison, réajusté à l'inventaire.
6. La table `MouvementStock` est la **source officielle de vérité** de l'évolution du stock : le stock doit toujours pouvoir être **recalculé** depuis l'historique des mouvements (le recalcul sert de contrôle de cohérence, pas de mode de fonctionnement).
7. **Aucun mouvement n'est supprimé ni modifié.** Toute correction passe par un mouvement compensatoire.

### 3.2 Les trois workflows de vente (reconduits)

**Cas n°1 — Commande puis livraison(s)** *(types ALC / VD)*
1. L'utilisateur crée un Bon de Commande.
2. Le système génère automatiquement un Bon de Livraison prérempli.
3. L'utilisateur ajuste les quantités effectivement livrées.
4. Contraintes : quantité livrée ≤ quantité commandée restante ; seules les quantités livrées sortent du stock ; **une commande peut être livrée en plusieurs fois** ; la somme des livraisons ne dépasse jamais la quantité commandée (contrôle par couple Commande × Produit).

**Cas n°2 — Livraison directe, régularisation ultérieure** *(type SBC, en attente)*
1. L'utilisateur crée directement un Bon de Livraison.
2. Le système crée automatiquement un Bon de Commande lié, avec un **numéro provisoire** auto-généré (format constaté : `BC-{date}-BL-{numBL}`).
3. Plus tard, l'utilisateur **régularise** : il revient sur le BC auto-généré pour saisir le **véritable numéro de bon de commande** (celui du client).
4. La régularisation ne modifie jamais le stock.

**Cas n°3 — Livraison directe, auto-régularisée**
1. L'utilisateur crée directement un Bon de Livraison.
2. Le système crée automatiquement un Bon de Commande lié.
3. Ce BC est **immédiatement et automatiquement régularisé** : aucune action utilisateur n'est attendue. Il existe uniquement pour préserver la cohérence métier (tout BL a un BC).

Correspondance constatée avec les données de production : 2 140 commandes régularisées (flags 1,1,1), 911 en attente de régularisation (flags 1,0,0).

### 3.3 Types de commande

| Code | Signification | Rattachement |
|---|---|---|
| `VD` | Vente Directe | Cas 1 (variante) — 1 256 occurrences |
| `SLC` | Sans Livraison Commande | Commande sans livraison — 895 occurrences |
| `SBC` | Sans Bon de Commande | Cas 2 / Cas 3 — 837 occurrences |
| `ALC` | Avec Livraison de Commande | Cas 1 — 9 occurrences |

> La correspondance exacte type ↔ cas de workflow sera formalisée dans la SFD (Lot 2) et validée à cette occasion, notamment le comportement précis de `SLC` et `VD`.

### 3.4 Documents mixtes (`commun`)

En règle générale, un BC/BL ne contient que des produits d'un seul magasin. **Par exception**, un document peut contenir des produits des deux magasins : il est alors marqué `commun = 1`. Conséquence structurante : **le magasin d'un mouvement de stock se déduit toujours du produit** (jamais de l'en-tête du document).

### 3.5 Modification d'un Bon de Livraison validé

La modification d'un BL ayant déjà impacté le stock est autorisée, selon le mécanisme suivant (validé), exécuté en **une seule transaction** :

1. **Snapshot** intégral du BL et de ses lignes dans la piste d'audit (anciennes valeurs) ;
2. Mouvements **ANNULATION_LIVRAISON** (entrées) : restockage des quantités initiales ;
3. **Suppression physique** du BL et de ses lignes ;
4. **Création** du nouveau BL avec les valeurs modifiées ;
5. Mouvements **LIVRAISON** (sorties) : déstockage des nouvelles quantités.

Les mouvements conservent le numéro et le contenu du BL supprimé (`NumDocumentSource`), ce qui maintient un historique complet malgré la suppression physique. Le report du `NumFacture` et la gestion du `NumBonLivraison` (unique) sont spécifiés dans le catalogue des documents (Lot 2).

### 3.6 Inventaires et réajustements

- L'utilisateur crée un **Inventaire** pour un magasin : liste de produits avec quantité théorique (stock au moment du comptage) et quantité comptée.
- La **validation** de l'inventaire génère un mouvement `AJUSTEMENT_INVENTAIRE` par ligne en écart, et réajuste `QtéEnStock`.
- Un réajustement ponctuel hors inventaire est possible via un mouvement de **compensation** commenté.

### 3.7 Audit

Toute opération significative doit être tracée : connexions, créations, modifications, validations, annulations, suppressions (dont suppressions de BL du §3.5), impressions, exports, changements d'état, mouvements de stock, inventaires, ajustements.

Chaque trace répond à : **qui** (utilisateur), **quoi** (entité + identifiant + action), **quand** (horodatage), **où** (magasin concerné le cas échéant), **pourquoi** (action métier/événement), **anciennes valeurs**, **nouvelles valeurs**. L'adresse IP n'est pas requise (décision validée) ; la session utilisateur suffit.

Les journaux d'audit sont **immuables** : aucune suppression, aucune modification ; toute correction est historisée par un nouvel enregistrement.

---

## 4. Acteurs

| Acteur | Description | Origine |
|---|---|---|
| **Magasinier** | Gère les approvisionnements, livraisons et le stock de son magasin. Un utilisateur par magasin (2 magasins → concurrence faible). | Rôle `MAGASINIER` (Login) |
| **Secrétaire** | Saisie des commandes, régularisations, référentiels. | Rôle `SECRETAIRE` (Login) |
| **Commerciale** | Saisie des commandes/ventes. | Rôle `SECRETAIRE` (Login, compte COMMERCIALE) |
| **Administrateur** | Gestion des utilisateurs, paramétrage, accès complet, consultation de l'audit. | `user` (Symfony) |
| **Système** | Génération automatique des documents (BC auto, BL préremplis), mouvements automatiques. | — |

La matrice détaillée rôles × permissions sera produite au Lot 3 (document Sécurité). La migration de l'authentification `Login` → `user` fait partie du projet (les 4 comptes Login sont repris dans `user`, puis `Login` est désactivée).

---

## 5. Contraintes

| # | Contrainte | Type |
|---|---|---|
| C1 | Structure des 15 tables existantes **figée** — aucune modification de colonnes, types ou contraintes | Technique / Directive |
| C2 | Seules tables nouvelles autorisées : `MouvementStock`, `AuditLog`, `Inventaire`, `LigneInventaire` | Directive |
| C3 | Stack cible : Symfony 8 / PHP / Doctrine ORM / MariaDB 10.5 existante | Technique |
| C4 | **Transactions Doctrine obligatoires** : toute opération métier (document + mouvements + stock + audit) est atomique | Technique / Directive |
| C5 | Aucune logique métier dans les contrôleurs | Architecture |
| C6 | Base en production : la bascule doit préserver les données et permettre une coexistence transitoire éventuelle avec WinDev | Exploitation |
| C7 | Charset base : latin1 (colonnes accentuées) — l'application Symfony doit gérer l'encodage sans migration de charset | Technique |
| C8 | Immuabilité des mouvements et de l'audit : pas d'UPDATE/DELETE applicatif ; privilèges SQL restreints (INSERT/SELECT) sur ces tables | Sécurité |

---

## 6. Hypothèses

| # | Hypothèse | À confirmer par |
|---|---|---|
| H1 | Un même produit n'apparaît qu'une seule fois par commande (sinon, le contrôle de livraison agrège les lignes) | Vérification données (Lot 2) |
| H2 | Les numéros de BL peuvent être réutilisés lors du mécanisme de modification (§3.5) | Validation métier |
| H3 | Le type `SLC` correspond à une commande sans livraison ; `VD` à une vente directe livrée immédiatement | Validation SFD (Lot 2) |
| H4 | Les inventaires sont réalisés magasin par magasin | Validation métier |
| H5 | La coexistence WinDev/Symfony pendant la transition n'écrit pas simultanément sur les mêmes documents | Organisation de la bascule |
| H6 | Le stock initial à la bascule = `QtéEnStock` actuel, figé par un mouvement `INITIALISATION` par produit | Validation métier |

---

## 7. Risques

| # | Risque | Impact | Probabilité | Mitigation |
|---|---|---|---|---|
| R1 | Écart entre le comportement WinDev réel et sa compréhension documentée (règles implicites non écrites) | Régression fonctionnelle | Moyenne | SFD validée par les utilisateurs ; recette comparative WinDev/Symfony sur les 3 cas |
| R2 | **Cohabitation prolongée WinDev + Symfony sur la même base distante** | Fort | Certaine | **WinDev implémente `MouvementStock` et `AuditLog` selon le contrat d'interopérabilité (document 14)** : les deux applications alimentent les mêmes tables, la chaîne de mouvements reste continue. Champ `Application` distinguant l'origine. Un magasinier n'utilise jamais les deux applications simultanément |
| R2b | WinDev n'applique pas rigoureusement le contrat (mouvement manquant, verrou absent) | Fort | Moyenne | Contrat écrit et vérifiable (document 14) ; contrôle de cohérence quotidien ; recette conjointe avant ouverture |
| R3 | Suppression physique des BL (mécanisme §3.5) mal maîtrisée → perte d'historique | Fort | Faible | Snapshot d'audit obligatoire AVANT suppression, dans la même transaction ; tests dédiés |
| R4 | Données historiques incohérentes (14 écarts de stock, IDMagasin=0 sur les entrées, doublons clients) polluant les nouveaux contrôles | Moyen | Certaine | Les contrôles de cohérence ne s'appliquent qu'aux mouvements post-bascule ; anomalies historiques consignées en annexe, hors périmètre |
| R5 | `ON DELETE CASCADE` existant sur Produit (suppression produit = perte des lignes historiques) — non modifiable (C1) | Fort | Faible | Interdiction applicative de supprimer un produit référencé ; permission réservée à l'administrateur ; audit systématique |
| R6 | Mots de passe en clair dans `Login` | Sécurité | Certaine | Migration vers `user` (bcrypt) incluse au projet ; désactivation des comptes Login ; rotation des mots de passe |
| R7 | Croissance de `AuditLog` (volumétrie) | Faible | Moyenne | Index adaptés ; politique d'archivage définie au Lot 3 (jamais de suppression, archivage possible) |
| R8 | Encodage latin1 vs monde web UTF-8 | Moyen | Moyenne | Configuration Doctrine explicite (charset connexion) ; tests sur les colonnes accentuées |

---

## 8. Livrables documentaires du projet

| Lot | Documents | Statut |
|---|---|---|
| **Lot 1** | BRD (présent document) · Dictionnaire de données · États des documents · Spécification MouvementStock / AuditLog / Inventaire | **Livré — à valider** |
| Lot 2 | SFD · Catalogue des documents métier · Matrice des règles métier · Diagrammes métier | À produire après validation Lot 1 |
| Lot 3 | Architecture métier · Sécurité · Matrice de traçabilité · Plan de tests · Roadmap technique | À produire après validation Lot 2 |

> **Règle de travail : aucune implémentation ne démarre avant la validation de l'ensemble de la documentation.**
