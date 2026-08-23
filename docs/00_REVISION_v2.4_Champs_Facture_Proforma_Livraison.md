# RÉVISION 2.4 — CHAMP FACTURE PROFORMA SUR LE BON DE LIVRAISON

**Projet SKH** · 23/08/2026 · Complément à l'avenant v2

---

## 1. Décision — ajouter `NumProforma` à `BonLivraison`, exception ciblée à la règle 1

**Constat initial.** Le porteur de projet demande, le 23/08/2026, la saisie d'un numéro de facture proforma sur le bon de livraison, en complément du `NumFacture` déjà existant. Aucune des 15 tables legacy ne porte de colonne équivalente : la table `BonLivraison` (Dictionnaire A.3) est figée par CLAUDE.md règle 1, et partagée en cohabitation avec l'application WinDev en production (règle 7).

**Décision retenue, actée avec le porteur de projet :** ajout d'une colonne `BonLivraison.NumProforma VARCHAR(50) NULL`, sur le même modèle que `NumFacture` (même longueur, même nullabilité). C'est une **exception explicite et ciblée** à la règle 1, distincte de celle déjà documentée pour `user.IDMagasin` (Version20260804141426.php) :

| | `user.IDMagasin` | `BonLivraison.NumProforma` |
|---|---|---|
| Nature de la table | CIBLE Symfony (créée pour ce projet) | LEGACY WinDev (partagée avec la production) |
| Motif | Cloisonnement par magasin (besoin de sécurité) | Confort de saisie (numéro proforma) |
| Impact WinDev | Aucun (table non lue par WinDev) | Aucun — colonne nullable, jamais renseignée côté WinDev |

Les 14 autres tables legacy restent figées sans aucune exception.

**Ce qui ne change pas.** Le reste de la structure de `BonLivraison`, les workflows de vente (Cas 1/2/3), le mécanisme de modification d'un BL validé (snapshot + restockage + recréation), et le comportement de l'application WinDev — qui ignore cette colonne (`NULL` de son côté, sans impact sur ses propres écritures).

---

## 2. Documents et code mis à jour

| Fichier | Modification |
|---|---|
| **`migrations/Version20260823210028.php`** | Nouvelle migration, `ALTER TABLE BonLivraison ADD NumProforma VARCHAR(50) DEFAULT NULL` |
| **`src/Domain/Entity/BonLivraison.php`** | Propriété `$numProforma`, getter/setter `getNumProforma()`/`setNumProforma()` (même patron que `NumFacture`) |
| **`docs/00_REVISION_v2.4_Champs_Facture_Proforma_Livraison.md`** | Ce document |

**Note d'outillage.** `doctrine:migrations:diff` ne détecte pas ce changement : le `schema_filter` de `config/packages/doctrine.yaml` restreint volontairement l'introspection DBAL aux 4 tables nouvelles (`MouvementStock`, `AuditLog`, `Inventaire`, `LigneInventaire`) plus `doctrine_migration_versions`, pour éviter qu'un DDL généré automatiquement ne touche aveuglément les tables legacy (voir le commentaire détaillé dans `doctrine.yaml`). La migration a donc été écrite à la main, en ne reprenant que le changement demandé — un diff généré aurait par ailleurs remonté un écart préexistant sans rapport (précision `DATETIME(3)` sur `AuditLog.DateAction`/`MouvementStock.SaisiLe`), volontairement écarté de cette migration.

---

## 3. Questions ouvertes

Aucune nouvelle question ouverte par cette révision. Ne bloque pas la suite du développement.
