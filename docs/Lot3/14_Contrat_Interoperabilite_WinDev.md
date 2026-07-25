# CONTRAT D'INTEROPÉRABILITÉ WINDEV ↔ SYMFONY
**Projet SKH** · Version 1.0 — Document 14 (nouveau) · Statut : Soumis à validation

Ce document définit les obligations que **l'application WinDev doit respecter** pour écrire dans `MouvementStock` et `AuditLog`, afin que les deux applications puissent cohabiter durablement sur la même base distante sans compromettre l'intégrité du stock ni la piste d'audit.

> **Portée.** Ce contrat est destiné au développeur WinDev. Aucun code WinDev n'est fourni ici : le contrat décrit *ce qui doit être fait*, pas *comment l'écrire en WLangage*.

---

## 1. POURQUOI CE CONTRAT

`MouvementStock` n'a de valeur que si **toutes** les variations de stock y figurent. Si une seule application écrit ses mouvements et l'autre non :

- la chaîne `StockAvant` → `StockAprès` se rompt à la première saisie non tracée ;
- l'invariant « le stock est recalculable depuis l'historique » devient faux ;
- le contrôle de cohérence remonte des écarts permanents, donc inexploitables ;
- la piste d'audit devient partielle et trompeuse.

Une table de mouvements incomplète est **pire qu'absente** : elle donne une fausse confiance. D'où le caractère strict de ce qui suit.

---

## 2. LES SEPT OBLIGATIONS

| # | Obligation | Pourquoi |
|---|---|---|
| **O1** | **Jamais de variation de `Stock.QtéEnStock` sans mouvement correspondant**, et jamais de mouvement sans variation. Les deux écritures sont dans la **même transaction** | Fondement de tout le dispositif |
| **O2** | **Verrouiller la ligne `Stock` du produit** avant de lire `QtéEnStock`, et conserver le verrou jusqu'au commit | Base distante partagée : deux saisies concurrentes fausseraient la chaîne |
| **O3** | `StockAvant` = valeur lue **sous verrou** ; `StockAprès` = calculé (`StockAvant ± Quantité`). Jamais saisis ni devinés | Garantit la vérifiabilité arithmétique |
| **O4** | `Quantité` **toujours strictement positive** ; c'est le champ `Sens` (`E`/`S`) qui porte la direction | Évite la double vérité signe/sens |
| **O5** | `IDMagasin` du mouvement = magasin **du produit** (`Produit.IDMagasin`), jamais celui de l'en-tête du document | Traite correctement les documents `commun` |
| **O6** | **Aucun UPDATE, aucun DELETE** sur `MouvementStock` et `AuditLog`. Toute correction se fait par un mouvement de compensation | Immuabilité — également imposée par les privilèges SQL |
| **O7** | Renseigner `Application = 'WINDEV'` sur chaque mouvement et chaque entrée d'audit | Permet de tracer l'origine et de diagnostiquer tout écart |
| **O8** | **Générer les codes-barres selon la règle commune** : EAN-13 à préfixe `2`, séquentiel, **unicité vérifiée avant attribution** (aucune contrainte UNIQUE en base pour rattraper un oubli) | 114 doublons existent déjà ; les deux applications doivent cesser d'en produire |
| **O9** | **Transfert de produit** : simple mise à jour de `Produit.IDMagasin`, **sans mouvement de stock**, mais **avec une entrée d'audit** mentionnant l'ancien et le nouveau magasin | La trace du changement doit exister, même si le stock n'est pas affecté |

---

## 3. SÉQUENCE OBLIGATOIRE D'UNE OPÉRATION DE STOCK

Identique dans les deux applications :

1. **Début de transaction**
2. Contrôles métier (stock suffisant, cumul livré ≤ commandé, cohérence magasin)
3. **Verrou** sur la ou les lignes `Stock` concernées — **produits traités dans l'ordre croissant de `IDProduit`** (prévention des interblocages)
4. Lecture de `QtéEnStock` sous verrou → `StockAvant`
5. Écriture du document et de ses lignes
6. Écriture du mouvement (`StockAprès` calculé)
7. Mise à jour de `QtéEnStock`
8. Écriture de l'entrée d'audit
9. **Commit** — ou **rollback intégral** sur la moindre erreur

L'ordre des étapes 3 et 4 est impératif : lire le stock avant de le verrouiller invalide toute la chaîne.

---

## 4. VALEURS AUTORISÉES

**`TypeMouvement`** — `APPROVISIONNEMENT` · `LIVRAISON` · `ANNULATION_LIVRAISON` · `ANNULATION_APPROVISIONNEMENT` · `AJUSTEMENT_INVENTAIRE` · `INITIALISATION` · `COMPENSATION`

**Sens imposé par le type**

| Type | Sens |
|---|---|
| APPROVISIONNEMENT, ANNULATION_LIVRAISON, INITIALISATION | `E` |
| LIVRAISON, ANNULATION_APPROVISIONNEMENT | `S` |
| AJUSTEMENT_INVENTAIRE, COMPENSATION | `E` ou `S` selon le signe de l'écart |

**`Origine`** — `MANUEL` · `AUTO` · `MIGRATION`
**`Application`** — `SYMFONY` · `WINDEV`
**`TypeDocumentSource`** — `ENTREE_STOCK` · `BON_LIVRAISON` · `INVENTAIRE` · `MIGRATION`
**`TypeTiers`** — `CLIENT` · `FOURNISSEUR` · vide (inventaire, compensation, initialisation)

**Champs à ne jamais omettre** : `NumDocumentSource` (le numéro lisible du document — il survit à la suppression de celui-ci) et `NomTiers` (le nom figé au moment du mouvement).

---

## 5. RÈGLES MÉTIER COMMUNES AUX DEUX APPLICATIONS

| Règle | Vérification |
|---|---|
| Le stock ne peut jamais devenir négatif | Déjà en place dans WinDev — à conserver |
| Le cumul livré ne dépasse jamais le commandé, par couple (commande, produit) | Déjà en place — à conserver |
| Une commande ne modifie jamais le stock | Déjà en place |
| Une régularisation ne modifie jamais le stock | Déjà en place |
| Modification d'un BL ou d'une entrée : annulation puis recréation, jamais de modification silencieuse du stock | À aligner sur le mécanisme en cinq étapes |

---

## 6. AUDIT — CE QUE WINDEV DOIT JOURNALISER

Actions minimales : `CONNEXION` · `CREATION` · `MODIFICATION` · `SUPPRESSION` · `REGULARISATION` · `MOUVEMENT_STOCK` · `AJUSTEMENT`.

Champs obligatoires : `DateAction`, `Utilisateur`, `Action`, `Entite`, `IDEntite`, `NumDocument`, `IDMagasin`, `Application = 'WINDEV'`. Pour les modifications et suppressions : `AnciennesValeurs` et `NouvellesValeurs` au format JSON — pour une suppression de document, le snapshot doit contenir **l'en-tête et toutes les lignes**.

Interdit : journaliser un mot de passe, sous quelque forme que ce soit.

---

## 7. ORDRE DE MISE EN ŒUVRE (important)

```mermaid
flowchart TD
    A[1. Création des tables MouvementStock et AuditLog] --> B[2. Initialisation: un mouvement INITIALISATION par produit à stock non nul]
    B --> C[3. WinDev alimente les deux tables - mise en service]
    C --> D[4. Période d'observation: contrôle de cohérence quotidien]
    D --> E{Chaîne continue ?}
    E -->|Non| F[Correction avant d'aller plus loin]
    E -->|Oui| G[5. Ouverture de l'application Symfony]
    G --> H[6. Cohabitation - les deux alimentent les mêmes tables]
    H --> I[7. Décommissionnement de WinDev]
```

**Point critique : WinDev doit écrire ses mouvements avant l'ouverture de Symfony.** Dans le cas contraire, il existerait une période pendant laquelle le stock bouge sans être tracé, et la chaîne démarrerait déjà rompue. L'initialisation n'est faite **qu'une seule fois**, avant tout.

---

## 8. CONTRÔLE DE COHÉRENCE PENDANT LA COHABITATION

Exécution **quotidienne** durant toute la période de cohabitation. Pour chaque produit, trois vérifications :

1. `QtéEnStock` = `StockAprès` du dernier mouvement ;
2. `QtéEnStock` = Σ(entrées) − Σ(sorties) depuis l'initialisation ;
3. Continuité : chaque `StockAvant` = `StockAprès` du mouvement précédent.

Tout écart est signalé **sans correction automatique**, avec l'application émettrice des mouvements concernés — c'est précisément à cela que sert le champ `Application`. Un écart signale presque toujours qu'une opération a échappé au contrat.

---

## 9. RISQUES ET PARADES

| # | Risque | Parade |
|---|---|---|
| I1 | WinDev oublie un mouvement sur un chemin de code | Recensement exhaustif des points d'écriture du stock côté WinDev, avant mise en service ; contrôle quotidien |
| I2 | Verrou non posé ou relâché trop tôt | Test de concurrence conjoint (une saisie dans chaque application, simultanément, sur le même produit) |
| I3 | `IDMagasin` pris sur l'en-tête au lieu du produit | Test dédié sur un document `commun` |
| I4 | Divergence des règles entre les deux applications | Ce document fait référence unique ; toute évolution de règle est répercutée des deux côtés |
| I5 | Un magasinier utilise les deux applications en parallèle | Écarté par l'organisation (confirmé) ; le verrou protège malgré tout |

---

## 10. RECETTE CONJOINTE AVANT OUVERTURE DE SYMFONY

| # | Test | Attendu |
|---|---|---|
| RJ-01 | Approvisionnement saisi dans WinDev | Mouvement `E` créé, `Application = WINDEV`, chaîne correcte |
| RJ-02 | Livraison saisie dans WinDev | Mouvement `S`, stock décrémenté, audit écrit |
| RJ-03 | Livraison supérieure au stock dans WinDev | Refus, aucun mouvement |
| RJ-04 | Document `commun` dans WinDev | Chaque mouvement porte le magasin de son produit |
| RJ-05 | Modification d'un BL dans WinDev | Mouvements d'annulation puis de livraison, snapshot d'audit présent |
| RJ-06 | Saisies simultanées sur le même produit depuis deux postes | Sérialisation, chaîne continue, aucun stock négatif |
| RJ-07 | Contrôle de cohérence après une journée d'exploitation | Zéro écart |
| RJ-08 | Tentative d'UPDATE sur `MouvementStock` depuis WinDev | Rejet par le SGBD |

**Le test RJ-07 conditionne l'ouverture de l'application Symfony.**
