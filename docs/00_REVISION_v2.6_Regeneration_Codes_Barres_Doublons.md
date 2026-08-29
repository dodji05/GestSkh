# RÉVISION 2.6 — RÉGÉNÉRATION DES CODES-BARRES EN DOUBLON

**Projet SKH** · 29/08/2026 · Complément à l'avenant v2

---

## 1. Décision — les DEUX produits d'un groupe en doublon sont régénérés, pas seulement le plus récent

**Constat initial.** `docs/00_REVISION_v2.1_Transfert_CodesBarres.md` §1 documentait une décision antérieure :
pour un groupe de produits partageant le même code-barre (114 doublons constatés sur les données legacy),
seul le produit le plus récent (`SaisiLe`) recevait un nouveau code lors du rattrapage (UC-M2-06) ; les
autres membres du groupe conservaient le code partagé tel quel. Le CLAUDE.md gardait pourtant cette même
question comme « encore ouverte » (question n°2) — incohérence documentaire préexistante, jamais corrigée,
signalée et corrigée par cette révision.

**Décision retenue, actée avec le porteur de projet (29/08/2026) :** renversement de la décision v2.1 §1.
**Tous les membres d'un groupe en doublon reçoivent désormais un nouveau code-barre**, pas seulement le plus
récent. Un groupe de 2 produits partageant un code → les deux changent. Un groupe de 3 → les trois changent
en une seule exécution (élimine au passage l'« état transitoire » documenté par v2.1, où un groupe de 3
nécessitait plusieurs passages de rattrapage successifs pour se résorber complètement).

**Nouveau, non couvert par v2.1** : un bouton « Tout régénérer » sur l'écran de rattrapage
(`/produits/codes-barres`), réservé à l'administrateur comme le reste de cet écran
(`Permission::GENERER_CODES_BARRES`). Il traite en un clic TOUS les candidats actuellement listés (produits
sans code + tous les membres de tous les groupes en doublon), recalculés côté serveur au moment du clic —
pas dépendant des cases à cocher du formulaire, qui restent disponibles pour une sélection manuelle
partielle.

**Ce qui ne change pas.** La génération automatique d'un code-barre à la création d'un produit
(`CreerModifierProduitUseCase::attribuerCodeBarreSiNecessaire()`, RG-REF-14) existait déjà avant cette
révision et n'est pas concernée. L'algorithme de génération lui-même (`AttributeurCodeBarreUnique`,
RG-REF-12/13) est inchangé — cette révision ne touche que le **périmètre** des produits éligibles à une
régénération dans le rattrapage, pas la mécanique de génération.

---

## 2. Documents et code mis à jour

| Fichier | Modification |
|---|---|
| **`src/Application/Result/GroupeDoublonCodeBarre.php`** | `produitEligible()` (singulier) supprimée — tous les membres de `$produits` sont désormais éligibles |
| **`src/Application/UseCase/GenererCodesBarresManquantsUseCase.php`** | `indexerEligibles()` : boucle sur tous les membres d'un groupe en doublon, plus seulement le dernier |
| **`src/Controller/Referentiel/ProduitController.php`** | `codesBarres()` : gère le nouveau bouton « Tout régénérer » (recalcul serveur des IDs, ignore les cases cochées) |
| **`templates/referentiel/codes_barres/rattrapage.html.twig`** | Chaque ligne d'un groupe en doublon a sa case cochée par défaut, plus de distinction « conservé tel quel » ; bouton « Tout régénérer » ajouté |
| **`CLAUDE.md`** | Question ouverte « codes-barres en doublon » retirée, renvoi vers ce document |
| **`tests/Integration/GenererCodesBarresManquantsUseCaseTest.php`** | 2 tests réécrits (2 et 3 membres d'un groupe : tous régénérés, plus aucun ne conserve l'ancien code) |
| **`tests/Integration/ProduitCodesBarresControllerTest.php`** | Nouveau test HTTP bout en bout pour le bouton « Tout régénérer » |
| **`docs/00_REVISION_v2.6_Regeneration_Codes_Barres_Doublons.md`** | Ce document |

---

## 3. Questions ouvertes

Aucune nouvelle question ouverte par cette révision. La question « codes-barres en doublon (114) : tout
régénérer, ou seulement le plus récent de chaque paire ? » est désormais tranchée et retirée de la liste du
CLAUDE.md.
