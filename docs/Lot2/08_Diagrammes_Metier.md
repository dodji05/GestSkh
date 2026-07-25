# DIAGRAMMES MÉTIER
**Projet SKH — Réécriture WinDev → Symfony 8** · Version 1.0 — Lot 2 · Statut : Soumis à validation

Diagrammes au format **Mermaid** (rendus par GitHub, GitLab, VS Code, Obsidian, Notion et la plupart des outils de documentation).

---

## 1. VUE D'ENSEMBLE DES FLUX

```mermaid
flowchart LR
    F[Fournisseur] -->|approvisionne| ES[Entrée de stock]
    ES -->|mouvement ENTRÉE| ST[(Stock)]
    ST -->|mouvement SORTIE| BL[Bon de livraison]
    BL -->|livre| C[Client]
    BC[Bon de commande] -.->|génère Cas 1| BL
    BL -.->|génère Cas 2 et 3| BC
    INV[Inventaire] -->|ajustement| ST
    ES --> MS[(MouvementStock)]
    BL --> MS
    INV --> MS
    MS -.->|source de vérité| ST
    BC -.->|aucun impact| ST
```

---

## 2. APPROVISIONNEMENT

```mermaid
flowchart TD
    A[Début] --> B[Sélection magasin et fournisseur]
    B --> C[Saisie référence livraison et date]
    C --> D[Ajout des lignes: produit, quantité]
    D --> E{Contrôles}
    E -->|Référence en double| X1[Refus: référence déjà utilisée]
    E -->|Quantité <= 0| X2[Refus: quantité invalide]
    E -->|Produit hors magasin| X3[Refus: produit d'un autre magasin]
    E -->|OK| T[Ouverture transaction]
    T --> T1[Verrou sur lignes Stock, triées par produit]
    T1 --> T2[Création EntréeStock et lignes]
    T2 --> T3[Mouvement APPROVISIONNEMENT par ligne]
    T3 --> T4[Incrément QtéEnStock]
    T4 --> T5[Audit CREATION + MOUVEMENT_STOCK]
    T5 --> T6{Succès ?}
    T6 -->|Oui| OK[Commit - stock à jour]
    T6 -->|Non| KO[Rollback - aucune modification]
```

---

## 3. CAS 1 — COMMANDE PUIS LIVRAISONS SUCCESSIVES

```mermaid
flowchart TD
    A[Menu: Commande avec livraison] --> B[Saisie BC: client, date, numéro]
    B --> C[Ajout lignes commandées]
    C --> D[Enregistrement BC - AUCUN impact stock]
    D --> E[Génération automatique BL prérempli]
    E --> F[Quantités proposées = restant à livrer]
    F --> G[Ajustement par l'utilisateur]
    G --> H{Contrôles bloquants}
    H -->|Cumul livré > commandé| X1[Refus: dépassement]
    H -->|Stock insuffisant| X2[Refus: stock insuffisant]
    H -->|OK| I[Transaction: BL + mouvements SORTIE + décrément stock + audit]
    I --> J{Tout est livré ?}
    J -->|Non| K[Commande PARTIELLEMENT LIVREE]
    K -.->|nouvelle livraison ultérieure| E
    J -->|Oui| L[Commande TOTALEMENT LIVREE]
```

---

## 4. CAS 3 — VENTE DIRECTE (type VD)

```mermaid
flowchart TD
    A[Menu: Vente directe] --> B[Saisie client et lignes livrées]
    B --> C{Stock suffisant ?}
    C -->|Non| X[Refus: stock insuffisant]
    C -->|Oui| T[Transaction unique]
    T --> T1[Création du Bon de Livraison]
    T1 --> T2[Création automatique du BC type VD]
    T2 --> T3[BC AUTO-RÉGULARISÉ immédiatement]
    T3 --> T4[Mouvements SORTIE + décrément stock]
    T4 --> T5[Audit: CREATION BL + CREATION BC auto + MOUVEMENT_STOCK]
    T5 --> F[Terminé - aucune régularisation à faire]
```

---

## 5. CAS 2 — LIVRAISON SANS BON DE COMMANDE (type SBC) ET RÉGULARISATION

```mermaid
flowchart TD
    A[Menu: Livraison sans bon de commande] --> B[Saisie client et lignes livrées]
    B --> C{Stock suffisant ?}
    C -->|Non| X[Refus]
    C -->|Oui| T[Transaction unique]
    T --> T1[Création du Bon de Livraison]
    T1 --> T2[Création automatique du BC type SBC]
    T2 --> T3[Numéro PROVISOIRE - EstRegularise = 0]
    T3 --> T4[Mouvements SORTIE + décrément stock + audit]
    T4 --> W[BC en ATTENTE DE RÉGULARISATION]
    W --> R[Plus tard: liste des commandes à régulariser]
    R --> R1[Saisie du VRAI numéro de BC du client]
    R1 --> R2[Mise à jour: numéro, date, EstRegularise = 1]
    R2 --> R3[Audit REGULARISATION - ancien et nouveau numéro]
    R3 --> R4[AUCUN impact stock - AUCUN mouvement]
    R4 --> F[BC RÉGULARISÉ]
```

---

## 6. MODIFICATION D'UN BON DE LIVRAISON VALIDÉ

```mermaid
flowchart TD
    A[Ouverture du BL validé] --> B[Modification des quantités]
    B --> C{Contrôles: cumul commandé et stock}
    C -->|KO| X[Refus - BL inchangé]
    C -->|OK| T[TRANSACTION UNIQUE]
    T --> S1[1. Snapshot audit: en-tête + toutes les lignes]
    S1 --> S2[2. Mouvements ANNULATION_LIVRAISON - restockage]
    S2 --> S3[3. Suppression physique du BL - cascade sur lignes]
    S3 --> S4[4. Recréation du BL - numéro réutilisé, facture reportée]
    S4 --> S5[5. Mouvements LIVRAISON - nouvelles quantités]
    S5 --> S6{Succès ?}
    S6 -->|Oui| OK[Commit - stock juste, histoire complète]
    S6 -->|Non| KO[Rollback - BL d'origine intact]
```

**Lecture de l'historique après l'opération** (le document supprimé reste lisible via `NumDocumentSource`) :

```mermaid
timeline
    title Historique du produit après modification du BL BL-VD000-4
    Sortie 15 : LIVRAISON - BL-VD000-4 - stock 40 vers 25
    Entrée 15 : ANNULATION_LIVRAISON - BL-VD000-4 - stock 25 vers 40
    Sortie 12 : LIVRAISON - BL-VD000-4 recréé - stock 40 vers 28
```

---

## 7. INVENTAIRE ET AJUSTEMENTS

```mermaid
stateDiagram-v2
    [*] --> EN_COURS: Création (magasin, lignes, quantités théoriques figées)
    EN_COURS --> EN_COURS: Saisie du comptage (stock non gelé)
    EN_COURS --> ANNULE: Abandon (aucun impact stock)
    EN_COURS --> VALIDE: Validation
    VALIDE --> [*]: Immuable
    ANNULE --> [*]
    note right of VALIDE
        Recalcul des quantités théoriques
        Écart = compté - théorique recalculé
        Commentaire obligatoire si écart
        Mouvement AJUSTEMENT_INVENTAIRE par écart
        QtéEnStock := quantité comptée
        Le tout en une transaction
    end note
```

---

## 8. CYCLE DE VIE DU BON DE COMMANDE (deux axes)

```mermaid
stateDiagram-v2
    direction LR
    state "Axe livraison" as AL {
        [*] --> ENREGISTREE
        ENREGISTREE --> PARTIELLEMENT_LIVREE: BL partiel validé
        PARTIELLEMENT_LIVREE --> PARTIELLEMENT_LIVREE: autre BL partiel
        PARTIELLEMENT_LIVREE --> TOTALEMENT_LIVREE: BL soldant
        ENREGISTREE --> TOTALEMENT_LIVREE: BL couvrant tout
    }
    state "Axe régularisation" as AR {
        [*] --> EN_ATTENTE: BC auto Cas 2 (SBC)
        EN_ATTENTE --> REGULARISEE: saisie du vrai numéro
        [*] --> REGULARISEE: BC auto Cas 3 (VD) - immédiat
    }
```

---

## 9. CYCLE DE VIE DU BON DE LIVRAISON

```mermaid
stateDiagram-v2
    [*] --> PREREMPLI: généré depuis un BC (Cas 1)
    PREREMPLI --> VALIDE: confirmation - SORTIE de stock
    [*] --> VALIDE: création directe (Cas 2 et 3) - SORTIE de stock
    VALIDE --> SUPPRIME: annulation - RESTOCKAGE
    VALIDE --> VALIDE: modification (suppression puis recréation)
    SUPPRIME --> [*]
    note right of SUPPRIME
        Le document disparaît de la base
        mais son histoire persiste dans
        MouvementStock (numéro conservé)
        et AuditLog (snapshot complet)
    end note
```

---

## 10. MOUVEMENTS DE STOCK — TYPES ET ORIGINES

```mermaid
flowchart LR
    subgraph Entrées
        A1[APPROVISIONNEMENT] --> S[(QtéEnStock)]
        A2[ANNULATION_LIVRAISON] --> S
        A3[AJUSTEMENT_INVENTAIRE +] --> S
        A4[INITIALISATION] --> S
    end
    subgraph Sorties
        S --> B1[LIVRAISON]
        S --> B2[ANNULATION_APPROVISIONNEMENT]
        S --> B3[AJUSTEMENT_INVENTAIRE -]
    end
    subgraph Correction
        C1[COMPENSATION] -.->|référence le mouvement corrigé| C2[Mouvement erroné]
        C1 --> S
    end
```

---

## 11. MÉCANIQUE TRANSACTIONNELLE (toute opération de stock)

```mermaid
sequenceDiagram
    participant U as Utilisateur
    participant C as Contrôleur
    participant SA as Service applicatif
    participant SM as Service métier
    participant DB as Base de données
    participant AU as Audit (subscriber)

    U->>C: Valide le document
    C->>SA: Délègue (aucune logique métier ici)
    SA->>DB: BEGIN
    SA->>SM: Contrôles métier (cumul, stock, magasin)
    SM-->>SA: OK ou exception
    SA->>DB: SELECT ... FOR UPDATE sur Stock (produits triés)
    SA->>DB: Écriture du document et de ses lignes
    SA->>DB: Écriture des mouvements (StockAvant / StockAprès)
    SA->>DB: Mise à jour QtéEnStock
    SA->>AU: Domain Event
    AU->>DB: Écriture AuditLog
    alt Tout est correct
        SA->>DB: COMMIT
        SA-->>U: Confirmation
    else Erreur à n'importe quelle étape
        SA->>DB: ROLLBACK
        SA-->>U: Message d'erreur, aucune modification
    end
```

---

## 12. PISTE D'AUDIT — ARCHITECTURE À DEUX ÉTAGES

```mermaid
flowchart TD
    subgraph Etage1[Étage 1 - Intention métier - principal]
        E1[Services métier] -->|Domain Events| E2[Event Subscribers]
        E2 --> AT[Façade AuditTrail]
    end
    subgraph Etage2[Étage 2 - Valeurs techniques - filet]
        D1[Doctrine onFlush] -->|anciennes et nouvelles valeurs| AT
    end
    subgraph HorsEntite[Événements hors entité]
        H1[Connexion / Déconnexion]
        H2[Impression]
        H3[Export]
        H1 --> E2
        H2 --> E2
        H3 --> E2
    end
    AT --> AL[(AuditLog - INSERT seulement)]
    AL -.->|jamais| NO[UPDATE ou DELETE interdits]
```

---

## 13. RECONSTITUTION DE L'HISTORIQUE D'UNE OPÉRATION

```mermaid
flowchart LR
    Q[Question: que s'est-il passé sur ce BL ?] --> A[AuditLog par NumDocument]
    Q --> M[MouvementStock par NumDocumentSource]
    A --> R[Chronologie unifiée]
    M --> R
    R --> R1[Qui a créé, quand]
    R --> R2[Qui a modifié, avec quelles anciennes valeurs]
    R --> R3[Quels mouvements de stock, quels stocks avant et après]
    R --> R4[Quel client, quels produits, quelles quantités]
    R --> R5[Même si le document a été supprimé]
```
