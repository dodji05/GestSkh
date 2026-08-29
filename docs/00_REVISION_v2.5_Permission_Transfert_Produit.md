# RÉVISION 2.5 — PERMISSION DE TRANSFERT DE PRODUIT ENTRE MAGASINS

**Projet SKH** · 29/08/2026 · Complément à l'avenant v2

---

## 1. Décision — `TRANSFERER_PRODUIT` élargie à la secrétaire

**Constat initial.** La question n°1 des « Questions encore ouvertes » du CLAUDE.md (identique à
`docs/00_REVISION_v2.1_Transfert_CodesBarres.md` §4, question 1 : « Qui peut transférer un produit —
administrateur seul, ou les magasiniers concernés ? ») n'avait en réalité jamais été tranchée par le porteur
de projet, malgré un commentaire trompeur dans `src/Infrastructure/Security/Permission.php` affirmant le
contraire (« réservé à l'administrateur seul... tranchée par le porteur de projet ») — l'implémentation
initiale (UC-M2-05) avait retenu « admin seul » par défaut, sans validation explicite. Ce document corrige
cette inexactitude documentaire au passage.

**Décision retenue, actée avec le porteur de projet (29/08/2026) :** `Permission::TRANSFERER_PRODUIT` est
élargie à **l'administrateur ET la secrétaire** (pas les magasiniers, l'autre option posée par la question
ouverte). Même patron de rôles que `REGULARISER_COMMANDE`/`GERER_TIERS`/`SUPPRIMER_COMMANDE_SANS_BL`/
`CREER_MODIFIER_PRODUIT` (déjà `['ROLE_SECRETAIRE', 'ROLE_ADMIN']` dans `PermissionVoter`) — cohérent avec le
rôle déjà accordé à la secrétaire sur la fiche produit elle-même.

**Ce qui ne change pas.** `Permission::GENERER_CODES_BARRES` reste réservée à l'administrateur seul (SFD
UC-M2-06, « Acteur : administrateur », explicite et non concerné par cette révision) — les deux permissions
étaient nées du même patron de décision par défaut, mais seule `TRANSFERER_PRODUIT` a été revue ici.

---

## 2. Documents et code mis à jour

| Fichier | Modification |
|---|---|
| **`src/Infrastructure/Security/PermissionVoter.php`** | `TRANSFERER_PRODUIT` déplacée de la liste « admin seul » vers `['ROLE_SECRETAIRE', 'ROLE_ADMIN']` |
| **`src/Infrastructure/Security/Permission.php`** | Docblock de `TRANSFERER_PRODUIT` corrigé (renvoie vers ce document plutôt que vers l'affirmation erronée) |
| **`CLAUDE.md`** | Question ouverte n°1 retirée de la liste, renvoi vers ce document |
| **`tests/Unit/Security/PermissionVoterTest.php`** | Cas `TRANSFERER_PRODUIT × Secrétaire` : `false` → `true` |
| **`tests/Integration/TransfertProduitControllerTest.php`** | `testUnSecretaireEstRefuseSurLaSelectionDuTransfert()` remplacé par un parcours bout en bout positif pour la secrétaire (même patron que le test administrateur existant) |
| **`docs/00_REVISION_v2.5_Permission_Transfert_Produit.md`** | Ce document |

---

## 3. Questions ouvertes

Aucune nouvelle question ouverte par cette révision. La question n°1 des « Questions encore ouvertes » du
CLAUDE.md est désormais tranchée et retirée de cette liste.
