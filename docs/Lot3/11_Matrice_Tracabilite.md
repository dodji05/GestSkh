# MATRICE DE TRAÇABILITÉ
**Projet SKH — Réécriture WinDev → Symfony 8** · Version 1.0 — Lot 3 · Statut : Soumis à validation

Objectif : garantir qu'à partir de n'importe quel point d'entrée — un utilisateur, un document, un produit, une date, un mouvement — l'**historique complet d'une opération** peut être reconstitué, même si le document d'origine a été supprimé.

---

## 1. CHAÎNE DE TRAÇABILITÉ

```mermaid
flowchart LR
    U[Utilisateur] -->|SaisiPar / AuditLog.Utilisateur| D[Document]
    D -->|IDDocumentSource + NumDocumentSource| M[MouvementStock]
    M -->|IDProduit| P[Produit]
    M -->|StockAvant / StockAprès| S[(Stock)]
    D -->|Entite + IDEntite + NumDocument| A[AuditLog]
    M -->|IDEntite| A
    A -->|Motif| R[Règle métier appliquée]
    M -->|IDMouvementCompense| M
```

Deux chemins indépendants et complémentaires : `MouvementStock` explique **ce qui est arrivé au stock**, `AuditLog` explique **ce qu'un utilisateur a fait**. Les deux se rejoignent par le numéro de document, qui survit à la suppression de celui-ci.

---

## 2. UTILISATEURS ↔ OPÉRATIONS

| Point de départ | Chemin | Résultat |
|---|---|---|
| Un utilisateur | `AuditLog.Utilisateur` filtré par période | Toutes ses actions : connexions, créations, modifications, validations, impressions, exports |
| Un utilisateur | `MouvementStock.SaisiPar` | Tous les mouvements de stock qu'il a provoqués, avec stock avant/après |
| Une session | `AuditLog.SessionId` | Toute la séquence d'une session de travail |
| Un utilisateur historique (WinDev) | `SaisiPar` = NumAgent ('1'…'4') → table `Login` conservée en lecture | Interprétation des documents antérieurs à la bascule |

---

## 3. DOCUMENTS ↔ MOUVEMENTS ↔ AUDIT

| Document | Lien vers les mouvements | Lien vers l'audit | Reconstitution possible après suppression |
|---|---|---|---|
| Entrée de stock | `TypeDocumentSource = ENTREE_STOCK` + `IDDocumentSource` + `IDLigneDocumentSource` | `Entite = EntreeStock`, `IDEntite`, `NumDocument = RefLivraison` | Oui — `NumDocumentSource` + snapshot d'audit |
| Bon de livraison | `TypeDocumentSource = BON_LIVRAISON` | `Entite = BonLivraison`, `NumDocument = NumBonLivraison` | **Oui** — cas central : BL supprimé/recréé lors d'une modification |
| Bon de commande | Aucun (n'impacte jamais le stock) | `Entite = Commande`, `NumDocument = NuméroBonCommande` | Oui — snapshot d'audit |
| Inventaire | `TypeDocumentSource = INVENTAIRE` | `Entite = Inventaire`, `NumDocument = NumInventaire` | Oui (jamais supprimé une fois validé) |
| Compensation | `IDMouvementCompense` → mouvement corrigé | `Action = AJUSTEMENT` | Oui |

---

## 4. RECONSTITUTION D'UNE OPÉRATION — SCÉNARIOS

### 4.1 « Que s'est-il passé sur le BL n°BL-VD000-4 ? »

| Étape | Requête | Information obtenue |
|---|---|---|
| 1 | `AuditLog` où `NumDocument = 'BL-VD000-4'` | Création (qui, quand, valeurs), modifications éventuelles avec anciennes/nouvelles valeurs, suppression avec snapshot intégral |
| 2 | `MouvementStock` où `NumDocumentSource = 'BL-VD000-4'` | Toutes les sorties, annulations et re-sorties, avec stock avant/après |
| 3 | Fusion chronologique | Récit complet : « créé par X le J, 15 unités sorties, modifié par Y le J+2, restockées, 12 unités re-sorties » |

**Le document n'a pas besoin d'exister** pour que ce récit soit disponible.

### 4.2 « Pourquoi le stock du produit TGC20/27BL2.5 est-il à 25 ? »

`MouvementStock` filtré par produit, trié par date : la chaîne StockAvant/StockAprès remonte jusqu'à l'initialisation. Chaque ligne indique le document source, le tiers, l'utilisateur et, le cas échéant, le commentaire justifiant un ajustement.

### 4.3 « Qui a modifié cette commande et qu'a-t-il changé ? »

`AuditLog` où `Entite = 'Commande'` et `IDEntite = n` : chaque action avec ses valeurs avant et après. Pour une régularisation : l'ancien numéro provisoire et le nouveau numéro client.

### 4.4 « Que s'est-il passé lors de l'inventaire du magasin 2 ? »

`Inventaire` + `LigneInventaire` (théorique, compté, écart, commentaire) + `MouvementStock` où `TypeDocumentSource = INVENTAIRE` + `AuditLog` de la validation : qui a compté, qui a validé, quels écarts, quelles justifications.

---

## 5. RÈGLES MÉTIER ↔ COMPOSANTS ↔ TESTS

| Règle | Portée par | Vérifiée par |
|---|---|---|
| RG-STK-05 (stock jamais négatif) | `ControleurDisponibilite` | Tests fonctionnels + cas limites |
| RG-STK-07/08/09 (chaîne et solde) | `GestionnaireStock` | Tests d'intégrité + contrôle de cohérence |
| RG-STK-10/11 (immuabilité, compensation) | Entités sans setters + privilèges SQL | Tests d'immuabilité |
| RG-STK-12 (magasin depuis le produit) | `ControleurMagasin` | Tests documents `commun` |
| RG-VTE-06/07 (VD auto-régularisé, SBC en attente) | `GenerateurBonCommandeAuto` | Tests des Cas 2 et 3 |
| RG-VTE-08 (régularisation sans impact stock) | `RegulariserBonCommande` | Test de non-régression stock |
| RG-VTE-20 (cumul livré ≤ commandé) | `ControleurLivraison` | Tests de livraisons partielles |
| RG-VTE-29 (mécanisme en 5 étapes) | `ModifierBonLivraison` | Tests dédiés + vérification de la traçabilité |
| RG-INV-06/07 (recalcul, commentaire) | `ValidateurInventaire` | Tests d'inventaire et de concurrence |
| RG-AUD-01…07 | `AuditTrail` + subscribers | Tests d'audit |
| RG-TRX-01…03 | Services applicatifs | Tests transactionnels |
| RG-REF-06 (produit non supprimable) | Voter + service | Test de protection de l'historique |

---

## 6. COUVERTURE DES QUESTIONS D'AUDIT

| Question | Source | Champ |
|---|---|---|
| **Qui ?** | AuditLog / MouvementStock | `Utilisateur` / `SaisiPar` |
| **Quoi ?** | AuditLog | `Action` + `Entite` + `IDEntite` + `NumDocument` |
| **Quand ?** | Les deux | `DateAction` / `SaisiLe` (milliseconde) |
| **Où ?** | Les deux | `IDMagasin` |
| **Pourquoi ?** | AuditLog | `Motif` (action métier) ; `Commentaire` pour les ajustements |
| **Depuis quelle machine ?** | AuditLog | `SessionId` (adresse IP non collectée — décision validée) |
| **Anciennes valeurs ?** | AuditLog | `AnciennesValeurs` (JSON, en-tête + lignes pour les suppressions) |
| **Nouvelles valeurs ?** | AuditLog | `NouvellesValeurs` (JSON) |
| **Quel effet sur le stock ?** | MouvementStock | `Sens`, `Quantité`, `StockAvant`, `StockAprès` |
| **Avec quel tiers ?** | MouvementStock | `TypeTiers`, `IDTiers`, `NomTiers` (figé) |

---

## 7. LIMITES CONNUES DE LA TRAÇABILITÉ

| # | Limite | Origine | Atténuation |
|---|---|---|---|
| L1 | Les documents **antérieurs à la bascule** n'ont ni mouvements ni audit | Historique WinDev | Mouvement `INITIALISATION` marquant le point de départ ; l'historique documentaire reste consultable |
| L2 | `IDDocumentSource` d'un BL supprimé pointe un enregistrement disparu | Mécanisme de modification validé | `NumDocumentSource` + snapshot d'audit assurent la lisibilité |
| L3 | Aucun lien entre ligne de BL et ligne de commande | Structure figée | Rapprochement par produit ; suffisant pour tous les contrôles |
| L4 | Les consultations (lectures) ne sont pas auditées | Choix de périmètre | Impressions et exports le sont |
| L5 | Les 14 écarts de stock historiques restent inexpliqués | Données antérieures | Absorbés par l'initialisation ; premier inventaire recommandé après bascule |
