# RÉVISION 2.1 — TRANSFERT DE PRODUIT ET CODES-BARRES
**Projet SKH** · 25/07/2026 · Complément à l'avenant v2

---

## 1. Anomalie découverte — codes-barres

L'analyse du dump révèle un défaut du générateur actuel :

| Constat | Détail |
|---|---|
| Format | EAN-13, 13 chiffres, **clé de contrôle valide à 100 %** (1 204/1 204) — la génération calcule bien la clé |
| Composition | Les **12 premiers chiffres sont aléatoires** : 644 préfixes distincts sur 3 chiffres, répartition uniforme du premier chiffre (101 à 140 occurrences chacun) |
| **Doublons** | **1 204 codes pour 1 038 valeurs distinctes → 114 doublons.** Des produits différents partagent le même code-barre |
| Codes manquants | **64 produits** sans code-barre |
| Contrainte base | **Aucune contrainte UNIQUE** sur `code_barre_produit` pour rattraper l'oubli applicatif |
| Plages GS1 | Les préfixes aléatoires empiètent sur des plages attribuées à de vrais fabricants → collision possible avec un produit du commerce |

**Impact.** Invisible aujourd'hui tant que personne ne scanne ; bloquant dès la première utilisation d'une douchette : un code en doublon ne permet pas d'identifier le produit.

**Correction retenue.** Nouveau générateur : **EAN-13 à préfixe `2`** (plage réservée à l'usage interne des entreprises), numérotation **séquentielle**, clé calculée, **unicité vérifiée avant attribution**. La contrainte UNIQUE ne pouvant pas être ajoutée (structure figée), le contrôle est applicatif — et doit donc être implémenté **dans les deux applications** (obligation O8 du contrat d'interopérabilité).

**Action de rattrapage** — nouveau cas d'usage **UC-M2-06** : écran listant les produits sans code et les produits en doublon, génération en masse ou sélective. Un produit possédant déjà un code unique et valide n'est jamais modifié ; pour un doublon, seul le produit le plus récent reçoit un nouveau code.

---

## 2. Nouvelle fonctionnalité — transfert de produit entre magasins

**Principe validé — volontairement simple.** Le transfert consiste à **changer le magasin de rattachement du produit** (`Produit.IDMagasin`). La fiche et son stock suivent le produit ; celui-ci cesse d'exister dans le magasin d'origine.

**Aucun mouvement de stock n'est généré.** Rien n'entre, rien ne sort : le produit change simplement de dépôt. `QtéEnStock` est inchangé et la chaîne StockAvant/StockAprès du produit n'est pas affectée.

**Traçabilité.** L'opération est tracée **par l'audit** : action `MODIFICATION`, motif « Transfert de produit », avec l'ancien et le nouveau magasin. C'est suffisant pour reconstituer l'opération.

**Point important.** Les mouvements **antérieurs conservent leur magasin d'origine**, car `IDMagasin` est figé sur chaque mouvement au moment de son écriture. L'histoire n'est jamais réécrite. C'est ce qui rend ce transfert simple sans compromettre l'audit — et cela **lève l'ancienne règle RG-REF-04**, qui interdisait par prudence de changer le magasin d'un produit ayant des mouvements.

**Conséquence assumée.** Le total de stock d'un magasin peut varier sans mouvement correspondant. Le **contrôle de cohérence** en tient compte : il reste exact **par produit** (c'est le niveau qui compte), et les agrégats par magasin se lisent au regard des transferts journalisés dans l'audit. Aucun faux écart ne doit être signalé au lendemain d'un transfert.

**Cas particuliers.** Destination identique au magasin actuel → refus. Produit figurant dans un inventaire en cours → refus jusqu'à validation ou annulation de l'inventaire, sinon l'inventaire porterait sur un produit ayant quitté le magasin.

**Modalités retenues au périmètre.** Sélection **multiple** de produits (on déplace souvent un lot, rarement un article isolé) · récapitulatif avant confirmation affichant **le stock qui part avec chaque produit** · motif obligatoire · une seule transaction pour l'ensemble (tout ou rien) · alerte non bloquante en cas de **libellé similaire déjà présent dans le magasin de destination** (risque de fiches concurrentes) · écran **historique des transferts** construit sur les entrées d'audit, filtrable par période et par magasin.

**Réserve documentée.** La génération de deux mouvements appariés (`TRANSFERT_SORTIE` / `TRANSFERT_ENTREE`) est **consignée en évolution post-production** (document 13, §7 bis). Elle deviendra nécessaire si des **états de stock rétroactifs par magasin** sont un jour requis. Son introduction ultérieure est purement additive.

## 3. Documents mis à jour

| Document | Modifications |
|---|---|
| **02 — Dictionnaire** | Note sur l'absence de contrainte UNIQUE du code-barre ; **dette D15** (codes-barres). *Aucun type de mouvement ajouté : le transfert n'en génère pas* |
| **05 — SFD** | **UC-M2-05** (transfert de produit) et **UC-M2-06** (génération des codes-barres) ; UC-M2-01 révisé (génération automatique à la création, changement de magasin renvoyé vers le transfert) |
| **07 — Matrice des règles** | 9 nouvelles règles `RG-REF-08` à `RG-REF-14` (transfert et codes-barres). **Total : 96 règles** |
| **14 — Contrat WinDev** | Obligations **O8** (unicité des codes-barres) et **O9** (transfert = changement de rattachement + entrée d'audit, sans mouvement) |

---

## 4. Questions ouvertes

| # | Question | Priorité |
|---|---|---|
| 1 | **Qui peut transférer un produit** — administrateur seul, ou les magasiniers concernés ? | Moyenne |
| 2 | Faut-il **conserver les 114 codes-barres en doublon** tels quels pour les produits anciens, ou tout régénérer ? (recommandation : ne régénérer que le plus récent de chaque doublon) | Basse |
| 3 | Désactivation d'un produit obsolète : liste d'exclusion applicative ? | Basse |
| 4 | Modèles d'édition WinDev | Reporté |

Aucune ne bloque le démarrage de l'implémentation.
