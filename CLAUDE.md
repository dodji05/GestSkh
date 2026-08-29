# SKH — Application de gestion de stock (Symfony 8)

## Nature du projet

Réécriture **iso-fonctionnelle** d'une application WinDev en production, qui fonctionne bien. Le changement est **technique** (maintenabilité), pas fonctionnel. Ce n'est pas une refonte : les workflows existants sont reconduits à l'identique.

## Règles absolues (non négociables)

1. **La structure des 15 tables existantes est FIGÉE.** Aucune colonne ajoutée, modifiée ou supprimée. Aucun changement de type, de contrainte ou de charset. Si une table semble mal conçue, c'est documenté en dette (dictionnaire, annexe D) — on ne la corrige pas.
   **Exception validée (M1, décision explicite du porteur de projet) :** `user` (Dictionnaire A.15, table cible Symfony — pas une table WinDev legacy) reçoit une colonne `IDMagasin` (FK → `Magasin`, nullable) pour porter le rattachement utilisateur↔magasin. Le besoin de cloisonnement lui-même est posé par `docs/Lot3/10_Securite.md` §2 et `docs/00_AVENANT_Revision_v2.md` §3 — **mais ces deux sections décrivent littéralement le mécanisme inverse** (« table de configuration applicative, `user` ne pouvant recevoir de colonne »), rejeté ici au profit d'une colonne directe. Cette exception vaut uniquement pour `user` ; les 14 autres tables listées au dictionnaire restent figées sans exception. Les deux documents cités restent à mettre à jour pour refléter ce choix (non fait à ce stade — signalé, pas tranché unilatéralement).

   **Seconde exception validée (décision explicite du porteur de projet, 23/08/2026) :** `BonLivraison` (Dictionnaire A.3, table LEGACY WinDev — contrairement à `user` ci-dessus) reçoit une colonne `NumProforma VARCHAR(50) NULL`, sur le même modèle que `NumFacture` déjà existant. Détail, motivation et distinction avec l'exception `user.IDMagasin` : `docs/00_REVISION_v2.4_Champs_Facture_Proforma_Livraison.md`. Colonne nullable, jamais renseignée côté WinDev (aucun impact sur la cohabitation, règle 7). Cette exception vaut uniquement pour `BonLivraison.NumProforma` ; les 14 autres tables legacy listées au dictionnaire restent figées sans exception.
2. **Seules 4 tables nouvelles existent** : `MouvementStock`, `AuditLog`, `Inventaire`, `LigneInventaire`. (`user` existe déjà — voir l'exception à la règle 1 — ce n'est pas une 5e table nouvelle créée par M1.)
3. **Aucune logique métier dans les contrôleurs.** Contrôleur → service applicatif (transaction) → service métier (règles) → entités.
4. **`GestionnaireStock` est le seul composant autorisé** à écrire dans `Stock` et `MouvementStock`. Aucune exception, y compris pour les commandes console.
5. **Toute opération métier = une transaction Doctrine unique** englobant document + mouvements + stock + audit. Tout ou rien.
6. **`MouvementStock` et `AuditLog` sont immuables** : pas de setter, pas de `remove()`, pas d'UPDATE/DELETE. Toute correction passe par un mouvement de compensation.
7. **Cohabitation** : l'application WinDev tourne en parallèle sur la même base distante et alimente aussi `MouvementStock` et `AuditLog`. Chaque écriture porte `Application = 'SYMFONY'`.
8. **Les messages d'erreur sont ceux de la matrice des règles** (document 07), mot pour mot.

## Invariants du stock

- Le stock augmente uniquement par : approvisionnement, annulation de livraison, ajustement d'inventaire positif, initialisation.
- Le stock diminue uniquement par : livraison, annulation d'approvisionnement, ajustement négatif.
- **Une commande ne modifie jamais le stock. Une régularisation non plus.**
- **Le stock ne peut jamais devenir négatif** (blocage strict — comportement WinDev reconduit).
- `Quantité` toujours > 0 ; le champ `Sens` (E/S) porte la direction.
- `StockAprès = StockAvant ± Quantité`, calculés, jamais saisis.
- Chaîne continue par produit : `StockAvant` = `StockAprès` du mouvement précédent → **verrou pessimiste** (`SELECT … FOR UPDATE`) sur la ligne `Stock`, produits **triés par IDProduit** (anti-interblocage).
- `MouvementStock.IDMagasin` vient **toujours du produit** (`Produit.IDMagasin`), jamais de l'en-tête du document (cas des documents `commun`).

## Les trois workflows de vente (chacun a son propre menu)

| Cas | Type | Description |
|---|---|---|
| **Cas 1** | `ALC` | BC saisi → BL prérempli (quantités = restant à livrer) → livraisons **multiples** possibles. Contrôle : Σ livré ≤ Σ commandé par couple (IDCommande, IDProduit) |
| **Cas 2** | `SBC` | BL saisi directement → BC auto-généré avec **numéro provisoire** (`BC-{date}-BL-{numBL}`), `EstRegularise=0` → **régularisation** ultérieure = saisie du vrai n° de BC du client |
| **Cas 3** | `VD` | BL saisi directement → BC auto-généré et **auto-régularisé immédiatement**, jamais présenté à la régularisation |

`SLC` = valeur historique morte (remplacée par `VD` le 28/04/2025), **jamais réécrite**.

## Modification d'un BL validé (mécanisme obligatoire, une transaction)

1. Snapshot intégral (en-tête + toutes les lignes) dans `AuditLog`
2. Mouvements `ANNULATION_LIVRAISON` — restockage
3. Suppression physique du BL (CASCADE sur les lignes)
4. Recréation avec les nouvelles valeurs (n° de BL réutilisé, `NumFacture` reporté)
5. Mouvements `LIVRAISON` — nouvelles quantités

Les mouvements conservent `NumDocumentSource` : l'histoire survit à la suppression du document. Même mécanisme pour la modification d'une entrée de stock validée.

## Points d'attention du schéma legacy

- Colonnes accentuées (`Référence`, `QtéEnStock`, `IDEntréeStock`, `Téléphone`…) → propriétés PHP normalisées, colonne réelle en `name:`
- Fautes figées : `NomFourniseur`, `DerniereConnexioon`, `ModifiePar` (sur BonLivraison uniquement)
- Champ `bbb` (Magasinier) : non mappé
- Charset **latin1** : charset de connexion explicite ; les 4 tables nouvelles en utf8mb4
- Statuts encodés par flags (`Esttraite`, `EstCompleted`, `EstRegularise`) → **méthodes calculées** sur l'entité, aucune colonne ajoutée
- `ON DELETE CASCADE` de LigneCde/LigneBL vers Produit : **ne jamais le déclencher** — suppression d'un produit référencé bloquée applicativement
- `Produit.Référence` VARCHAR(20), `Produit.Libellé` VARCHAR(40) : limites à respecter côté formulaires

## Cloisonnement par magasin

Tout utilisateur non-administrateur est rattaché à un magasin et ne voit que ses produits, documents et stocks. L'administrateur voit les deux. Le rattachement passe par une **table de configuration applicative** (`user` ne peut pas recevoir de colonne).

**Documents `commun`** (produits des deux magasins) : les deux magasiniers voient le document entier, leurs propres lignes portent un signe distinctif, chacun ne modifie et ne supprime que ses lignes (contrôle **ligne à ligne**).

## Ordre de développement

1. **M0** — Socle : mapping legacy, 4 tables nouvelles, structure en couches, service transactionnel
2. **M7** — Audit : deux étages (Domain Events principal + listener Doctrine `onFlush` en filet), immuabilité
3. **M5** — Stock : `GestionnaireStock`, consultation, compensation, contrôle de cohérence
4. **M1** — Authentification · 5. **M2** — Référentiels · 6. **M3** — Approvisionnements
7. **M4** — Ventes (le plus lourd, à découper) · 8. **M6** — Inventaires · 9. **M8** — Éditions · 10. **M9** — Bascule

## Documentation de référence (dans `/docs`)

| Doc | Contenu |
|---|---|
| `00_AVENANT_Revision_v2.md`, `00_REVISION_v2.1_*.md` | **Décisions les plus récentes — priment sur le reste** |
| `Lot1/01_BRD` | Vision, contraintes, risques |
| `Lot1/02_Dictionnaire_Donnees` | Toutes les tables, champ par champ + dette identifiée |
| `Lot1/03_Etats_Documents` | États et transitions |
| `Lot1/04_Specification_MouvementStock_Audit_Inventaire` | Invariants, scénarios détaillés |
| `Lot2/05_SFD` | 32 cas d'utilisation |
| `Lot2/06_Catalogue_Documents_Metier` | Les 7 documents métier |
| `Lot2/07_Matrice_Regles_Metier` | **96 règles + messages d'erreur de référence** |
| `Lot2/08_Diagrammes_Metier` | 13 diagrammes Mermaid |
| `Lot3/09_Architecture_Metier` | Services, événements, responsabilités |
| `Lot3/10_Securite` | Rôles, permissions, concurrence |
| `Lot3/11_Matrice_Tracabilite` | Reconstitution d'historique |
| `Lot3/12_Plan_de_Tests` | Scénarios de test |
| `Lot3/13_Roadmap_Technique` | Modules, jalons, réserves |
| `Lot3/14_Contrat_Interoperabilite_WinDev` | Contrat de cohabitation |

## Méthode de travail attendue

- **Lire la doc pertinente avant de coder** — ne pas deviner une règle métier.
- **Signaler toute contradiction** entre la doc et le code plutôt que de trancher seul.
- Tests systématiques sur les invariants du stock et l'audit.
- Ne jamais élargir le périmètre : pas de retours, pas d'unités, pas de valorisation, pas de facturation.
- En cas de doute sur une règle métier : **demander**, ne pas inventer.

## Questions encore ouvertes

1. Produits obsolètes : aucune colonne « actif » possible — liste d'exclusion applicative ?
2. Modèles d'édition WinDev : à fournir avant le module M8.

**Tranchées depuis** :
- Qui a le droit de transférer un produit d'un magasin à un autre → admin + secrétaire
  (docs/00_REVISION_v2.5_Permission_Transfert_Produit.md).
- Codes-barres en doublon (114) : tout régénérer, ou seulement le plus récent de chaque paire ? → tous les
  membres du groupe (docs/00_REVISION_v2.6_Regeneration_Codes_Barres_Doublons.md).
