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

**Note d'outillage.** `doctrine:migrations:diff` ne détecte pas ce changement. Cause vérifiée dans le code source de `doctrine/migrations` 3.9.7 (`Doctrine\Migrations\Generator\DiffGenerator::createToSchema()`, `vendor/doctrine/migrations/src/Generator/DiffGenerator.php`) : cette méthode récupère le schéma « to » à partir du mapping ORM, puis lui **réapplique explicitement** le `schema_filter` DBAL configuré dans `config/packages/doctrine.yaml` — `DROP TABLE` de toute table ORM ne matchant pas le filtre, y compris `BonLivraison`. Le schéma « from » (état réel de la base, via `$schemaManager->introspectSchema()`) applique le même filtre à l'introspection. Résultat : `BonLivraison` est absente des DEUX côtés de la comparaison, donc invisible au diff.

Ceci **contredit** le commentaire de `config/packages/doctrine.yaml`, qui affirme que `SchemaTool` (`Doctrine\ORM\Tools\SchemaTool::createSchemaForComparison`) « réélargit délibérément ce filtre pendant la comparaison de `doctrine:schema:update` / `migrations:diff` » — cette affirmation est probablement exacte pour `doctrine:schema:update` (commande ORM, aujourd'hui retirée du conteneur par `RemoveDangerousSchemaCommandsPass`) mais ne l'est **pas** pour `migrations:diff`, qui appartient au paquet `doctrine/migrations` et a sa propre implémentation, indépendante de `SchemaTool`. Ce commentaire de `doctrine.yaml` mériterait une correction dans un travail ultérieur ; non traité ici (hors périmètre de cette tâche, qui ne touche que `BonLivraison.NumProforma`).

La migration a donc été écrite à la main, en ne reprenant que le changement demandé — un diff généré (sur les seules tables du filtre) aurait par ailleurs remonté un écart préexistant sans rapport (précision `DATETIME(3)` sur `AuditLog.DateAction`/`MouvementStock.SaisiLe`), volontairement écarté de cette migration.

---

## 3. Questions ouvertes

Aucune nouvelle question ouverte par cette révision. Ne bloque pas la suite du développement.
