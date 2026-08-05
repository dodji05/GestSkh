# AVENANT DE RÉVISION — VERSION 2 DU DOSSIER
**Projet SKH — Réécriture WinDev → Symfony 8** · 25/07/2026

Ce document consolide les décisions prises après la première livraison du dossier et recense précisément les mises à jour appliquées. **Les documents concernés ont été modifiés en place** ; cet avenant sert de journal de révision.

---

## 1. CHANGEMENT MAJEUR — COHABITATION DURABLE, WINDEV ÉCRIT LES MOUVEMENTS

**Décision.** Les deux applications cohabiteront longtemps sur la même base distante, et **WinDev implémentera `MouvementStock` et `AuditLog`**.

**Pourquoi c'est la bonne solution.** Le danger d'une cohabitation n'était pas la cohabitation elle-même, mais le fait que WinDev fasse bouger le stock sans laisser de trace : la chaîne de mouvements se serait rompue dès la première saisie, rendant l'invariant de recalcul faux et le contrôle de cohérence inexploitable. En alimentant les mêmes tables, les deux applications maintiennent ensemble une piste continue. Le risque R2 du BRD est donc requalifié.

**Contrepartie.** WinDev devient co-responsable des invariants. D'où la création d'un document dédié : **14 — Contrat d'interopérabilité WinDev ↔ Symfony**, qui fixe les sept obligations, la séquence transactionnelle imposée, les valeurs autorisées, l'ordre de mise en œuvre et la recette conjointe préalable. Deux points y sont critiques : le **verrouillage de la ligne `Stock` avant lecture** (base distante partagée) et le fait que **WinDev doit écrire ses mouvements avant l'ouverture de Symfony**, sans quoi la chaîne démarrerait déjà rompue.

**Nouveau champ.** `Application` (`SYMFONY` / `WINDEV`) sur `MouvementStock` et sur `AuditLog` : indispensable pour diagnostiquer l'origine d'un écart.

**Audit.** WinDev alimente également `AuditLog` : la piste d'audit reste complète pendant toute la cohabitation.

---

## 2. TYPES DE COMMANDE — CODIFICATION DÉFINITIVE

L'analyse des données a tranché la question restée ouverte :

| Constat | Lecture |
|---|---|
| `SLC` utilisé du **13/01 au 28/04/2025**, `VD` du **28/04 au 24/12/2025** — aucun recouvrement | `SLC` a été **remplacé par `VD`** le 28/04/2025 |
| Numéros de la même famille : `BC-VD000-0` (SLC) et `BC-VD00000001` (VD) | Même processus, codification renommée |
| `SBC` : 0 % régularisé, numéros provisoires `BC-{date}-BL-{n°}` | Cas 2, en attente de régularisation |
| `ALC` : vrais numéros clients, 100 % régularisé, toujours livré | Cas 1 |

**Codification retenue :** Cas 1 → `ALC` · Cas 2 → `SBC` · Cas 3 → `VD` · **`SLC` = valeur historique morte**, jamais réécrite, les 895 commandes antérieures restant lisibles.

**Menus :** trois seulement (Cas 1, VD, SBC). Le menu « commande sans livraison » est abandonné définitivement — une commande non encore livrée reste possible via le Cas 1, son BL étant créé plus tard.

---

## 3. DOCUMENTS `COMMUN` ET CLOISONNEMENT PAR MAGASIN

**Cloisonnement obligatoire.** Chaque utilisateur est rattaché à un magasin et ne voit que ses produits, documents et stocks. L'administrateur voit les deux magasins. Le rattachement passe par une table de configuration applicative (`user` ne pouvant recevoir de colonne).

> **Correction M1 :** implémenté finalement via une colonne directe `user.IDMagasin` plutôt qu'une table séparée — voir `CLAUDE.md` règle #1 (exception explicite) et `docs/Lot3/10_Securite.md` §2 (note de correction correspondante).

**Règles des documents mixtes** (nouvelle famille de règles `RG-MAG-01` à `RG-MAG-07`) :

| Aspect | Règle |
|---|---|
| Visibilité | Les deux magasiniers voient le document entier |
| Distinction | Les lignes de ses propres produits portent un signe distinctif |
| Modification | Chacun ne modifie que ses lignes — contrôle **ligne à ligne** |
| Suppression | Chacun supprime sa partie, traitée comme une **modification de lignes** (option b retenue) : pas de suppression/recréation du document entier, donc **aucun mouvement neutre** dans l'historique de l'autre magasin |
| Validation | Aucune action explicite : l'enregistrement vaut validation, de façon transparente |

---

## 4. AUTRES DÉCISIONS INTÉGRÉES

| Sujet | Décision | Documents mis à jour |
|---|---|---|
| **Permissions BL** | Le **créateur** d'un BL peut le modifier ou l'annuler (comportement WinDev reconduit) ; l'administrateur agit sur tous. Le contrôle par rôle est implémenté mais **désactivé par défaut**, resserrable sans redéveloppement | 10 |
| **Modification d'une entrée validée** | **Même logique que le BL** : snapshot → annulation → suppression → recréation → ré-entrée, en une transaction | 03, 05 |
| **Validation des documents** | Il n'existe **aucune action de validation** : un document enregistré est validé. L'état transitoire `PREREMPLI` disparaît — le BL prérempli du Cas 1 est un simple écran de saisie, rien n'est persisté avant l'enregistrement | 03 |
| **Stock négatif** | Blocage strict confirmé (WinDev bloque déjà) — les deux applications appliquent la même règle | 04 |
| **Décommissionnement** | WinDev sera supprimé une fois la nouvelle application stabilisée | 01, 13 |
| **Code WinDev** | Non fourni : ce dossier livre le **contrat technique** (document 14), l'implémentation restant à la charge du développeur WinDev | 14 |

---

## 5. DOCUMENTS MIS À JOUR

| Document | Nature des modifications |
|---|---|
| **01 — BRD** | Cohabitation prolongée inscrite dans la nature du projet ; risque R2 requalifié ; nouveau risque R2b (non-respect du contrat par WinDev) |
| **02 — Dictionnaire de données** | Champ `Application` ajouté à `MouvementStock` et `AuditLog` ; index correspondant |
| **03 — États des documents** | Suppression de l'état `PREREMPLI` ; modification d'entrée validée confirmée sur le modèle du BL |
| **04 — Spécification MouvementStock** | Invariant I10 (les invariants s'imposent aux deux applications) ; règle de stock négatif tranchée ; questions Q1 et Q5 closes |
| **05 — SFD** | Codification définitive des types ; UC-M4-05 (SLC) supprimé ; trois menus au lieu de quatre ; points PC1, PC2, PC3 clos |
| **07 — Matrice des règles** | Nouvelle famille `RG-MAG` (7 règles de cloisonnement et documents `commun`) ; `RG-TRX-04` et `RG-TRX-05` (interopérabilité) ; `RG-VTE-03` et `RG-VTE-29` révisées. **Total : 87 règles** (65 bloquantes) |
| **10 — Sécurité** | Permissions BL révisées ; cloisonnement par magasin détaillé ; règles complètes des documents `commun` ; points S1 et S2 clos |
| **14 — Contrat d'interopérabilité** | **Document nouveau** |

---

## 6. QUESTIONS ENCORE OUVERTES

| # | Question | Priorité |
|---|---|---|
| 1 | **Désactivation d'un produit** : aucune colonne « actif » n'est possible (structure figée). Accepter que les produits obsolètes restent visibles, ou gérer une liste d'exclusion applicative ? | Basse |
| 2 | **Modèles d'édition WinDev** (un exemplaire imprimé de chaque document : BC, BL, entrée) | Reporté, à fournir avant le module Éditions |

Aucune ne bloque le démarrage.

---

## 7. ÉTAT DU DOSSIER

**14 documents**, tous à jour. Le cadrage fonctionnel et technique est complet ; les invariants sont posés et vérifiables ; la cohabitation est sécurisée par un contrat écrit.

**Prochaine étape**, sur votre signal explicite : implémentation, en commençant par **M0** (socle et mapping legacy), **M7** (audit) et **M5** (stock et mouvements) — les trois modules qui ne dépendent d'aucune question ouverte.

> Conformément à la règle posée depuis le début : aucune ligne de code ne sera écrite avant votre feu vert.
