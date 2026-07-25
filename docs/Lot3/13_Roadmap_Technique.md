# ROADMAP TECHNIQUE
**Projet SKH — Réécriture WinDev → Symfony 8** · Version 1.0 — Lot 3 · Statut : Soumis à validation

---

## 1. PRINCIPES DE DÉCOUPAGE

1. **Le socle avant les fonctionnalités** : mapping du schéma legacy, transactions, audit et gestion du stock sont transverses ; les développer d'abord évite de les rétrofiter.
2. **Le stock avant les ventes** : on ne peut pas livrer ce qu'on n'a pas approvisionné.
3. **Livrer par flux complet** : chaque module s'achève par un parcours utilisable de bout en bout, testable par le métier.
4. **Bascule tardive et franche** : la mise en production intervient quand le périmètre iso-fonctionnel est couvert, pour éviter toute double saisie prolongée.

---

## 2. MODULES ET ORDONNANCEMENT

| Ordre | Module | Objectif | Dépendances | Priorité |
|---|---|---|---|---|
| 1 | **M0 — Socle technique** | Projet Symfony, mapping Doctrine du schéma legacy, tables nouvelles, transactions, structure en couches | — | Critique |
| 2 | **M7 — Audit** | Piste d'audit à deux étages, immuabilité, privilèges SQL | M0 | Critique |
| 3 | **M5 — Stock & Mouvements** | `GestionnaireStock`, mouvements, contrôle de cohérence, consultation | M0, M7 | Critique |
| 4 | **M1 — Authentification** | Connexion, rôles, migration Login→user, permissions | M0, M7 | Haute |
| 5 | **M2 — Référentiels** | Produits, clients, fournisseurs, magasins | M0, M1, M7 | Haute |
| 6 | **M3 — Approvisionnements** | Entrées de stock — **premier flux complet** | M2, M5 | Haute |
| 7 | **M4 — Ventes** | Les 3 cas + régularisation + modification de BL | M3, M5 | Critique |
| 8 | **M6 — Inventaires** | Comptage, validation, ajustements | M5 | Moyenne |
| 9 | **M8 — Éditions & Exports** | Impressions PDF, exports, états de stock | M3, M4, M6 | Moyenne |
| 10 | **M9 — Bascule** | Initialisation du stock, reprise, recette comparative, mise en production | Tous | Critique |

```mermaid
flowchart LR
    M0[M0 Socle] --> M7[M7 Audit]
    M7 --> M5[M5 Stock]
    M0 --> M1[M1 Auth]
    M1 --> M2[M2 Référentiels]
    M2 --> M3[M3 Approvisionnements]
    M5 --> M3
    M3 --> M4[M4 Ventes]
    M5 --> M6[M6 Inventaires]
    M4 --> M8[M8 Éditions]
    M6 --> M8
    M8 --> M9[M9 Bascule]
    M4 --> M9
```

---

## 3. DÉTAIL DES MODULES

### M0 — Socle technique
**Objectif.** Poser les fondations : projet, connexion à la base existante, entités mappées sur le schéma legacy (accents, fautes figées, latin1), création des 4 tables nouvelles, squelette en couches, service transactionnel.
**Critères d'acceptation :** toutes les tables existantes sont lisibles et écrivables via Doctrine sans altérer leur structure · les libellés accentués s'affichent correctement · les 4 tables nouvelles sont créées en utf8mb4 · un cas d'usage pilote démontre le schéma transactionnel · les tests d'architecture AR-01 et AR-02 passent.

### M7 — Audit
**Objectif.** Rendre toute opération traçable avant d'écrire la moindre opération métier.
**Critères :** les deux étages fonctionnent · les 8 questions d'audit sont couvertes · les privilèges SQL rejettent UPDATE/DELETE (tests A-05, A-06) · aucune trace résiduelle après rollback (A-09) · les mots de passe ne sont jamais journalisés.

### M5 — Stock & Mouvements
**Objectif.** Point de passage unique de toute variation de stock.
**Contenu.** `GestionnaireStock` (verrou, chaîne StockAvant/StockAprès, écriture du mouvement, mise à jour du solde), consultation du stock et des mouvements, compensations, contrôle de cohérence.
**Critères :** tests IS-01 à IS-11 au vert · test AR-03 (aucun autre écrivain) au vert · tests de concurrence C-01 à C-03 au vert.

### M1 — Authentification
**Objectif.** Comptes nominatifs, rôles, permissions.
**Contenu.** Connexion, changement de mot de passe imposé, voters, migration des comptes Login, neutralisation des mots de passe en clair.
**Critères :** matrice des permissions appliquée · connexions et échecs audités · aucun accès sans authentification · rattachement utilisateur/magasin opérationnel.

### M2 — Référentiels
**Objectif.** Gérer produits, clients, fournisseurs, magasins.
**Critères :** création d'un produit ⇒ ligne de stock à 0 · référence unique contrôlée · suppression bloquée si référencé (L-07) · alerte de similarité sur les tiers · magasin obligatoire et non modifiable après mouvement.

### M3 — Approvisionnements
**Objectif.** Premier flux complet : saisir une entrée fait bouger le stock, avec mouvement et audit.
**Critères :** IS-01 au vert · magasin obligatoire (fin de la pratique IDMagasin = 0) · référence de livraison unique · quantités strictement positives · annulation refusée si stock insuffisant (IS-06) · rollback intégral en cas d'échec.

### M4 — Ventes *(module le plus lourd)*
**Objectif.** Les trois cas, chacun avec son menu, plus la régularisation et la modification de BL.
**Sous-lots recommandés :** ① Cas 1 (BC + BL prérempli + livraisons partielles) ② Cas 3 (VD) ③ Cas 2 (SBC) + régularisation ④ modification et annulation de BL ⑤ recherche et consultation.
**Critères :** tests F1, F2, F3, FM au vert · contrôle de cumul et blocage du stock insuffisant effectifs · la régularisation ne touche jamais le stock (F2-03) · le mécanisme en 5 étapes préserve stock et traçabilité (FM-01 à FM-05).

### M6 — Inventaires
**Objectif.** Donner enfin un justificatif documenté aux corrections de stock.
**Critères :** tests FI-01 à FI-07 au vert · recalcul des théoriques à la validation · commentaire obligatoire sur les écarts · immuabilité après validation.

### M8 — Éditions & Exports
**Objectif.** Imprimer les documents et sortir les états.
**Critères :** éditions conformes aux modèles WinDev actuels (à recueillir) · impressions et exports audités · état de stock par magasin · rapport de cohérence consultable.

### M9 — Bascule
**Objectif.** Passer en production sans perte ni double saisie.
**Contenu.** Gel de la saisie WinDev · exécution du script d'initialisation (un mouvement `INITIALISATION` par produit à stock non nul) · vérification produit par produit · recette comparative (RC-01 à RC-05) · ouverture de la nouvelle application · WinDev en lecture seule pendant une période d'observation.
**Critères :** stock identique avant/après bascule · les 3 cas validés par les utilisateurs · aucun écart au contrôle de cohérence · procédure de retour arrière documentée et testée.

---

## 4. STRATÉGIE DE BASCULE

```mermaid
flowchart TD
    A[Recette complète en environnement de test sur copie de production] --> B[Formation des utilisateurs]
    B --> C[Gel de la saisie WinDev - fin de journée]
    C --> D[Sauvegarde complète de la base]
    D --> E[Initialisation: un mouvement par produit à stock non nul]
    E --> F[Vérification produit par produit]
    F --> G{Conforme ?}
    G -->|Non| R[Restauration de la sauvegarde - report]
    G -->|Oui| H[Ouverture de l'application Symfony]
    H --> I[WinDev en lecture seule - période d'observation]
    I --> J[Décommissionnement de WinDev]
```

**Recommandation forte : bascule franche, pas de double saisie.** La coexistence en écriture des deux applications produirait des divergences de stock impossibles à départager (risque R2 du BRD). Si une transition progressive était imposée, elle devrait se faire **magasin par magasin**, chaque magasin n'étant saisi que dans une seule application.

---

## 5. JALONS

| Jalon | Contenu | Démontrable par |
|---|---|---|
| J1 | Socle + audit opérationnels | Une opération pilote tracée de bout en bout |
| J2 | Stock et mouvements | Chaîne de mouvements vérifiable, contrôle de cohérence |
| J3 | Authentification et référentiels | Connexion nominative, gestion des produits |
| J4 | **Premier flux complet** : approvisionnement | Une entrée fait bouger le stock, avec mouvement et audit |
| J5 | Ventes — les 3 cas | Recette utilisateur des workflows quotidiens |
| J6 | Inventaires et éditions | Périmètre fonctionnel complet |
| J7 | **Mise en production** | Recette comparative validée |

---

## 6. RISQUES DE RÉALISATION

| # | Risque | Mitigation |
|---|---|---|
| RR1 | Règles implicites de WinDev non documentées, découvertes tardivement | Recette comparative précoce, dès le module Ventes ; validation par les utilisateurs à chaque jalon |
| RR2 | Le mapping legacy (accents, latin1, fautes figées) réserve des surprises | Traité dès M0, avec tests dédiés — ne pas le repousser |
| RR3 | Le module Ventes concentre la complexité | Découpage en 5 sous-lots livrés séparément |
| RR4 | Les modèles d'édition WinDev ne sont pas disponibles | Les recueillir dès maintenant (exemplaires imprimés de chaque document) |
| RR5 | La bascule échoue le jour J | Sauvegarde préalable, vérification produit par produit, procédure de retour arrière testée |
| RR6 | Dérive du périmètre (« tant qu'on y est… ») | Le BRD fait foi : réécriture iso-fonctionnelle ; toute demande nouvelle est consignée pour une version ultérieure |

---

## 7. APRÈS LA MISE EN PRODUCTION — ÉVOLUTIONS CANDIDATES

Consignées, hors périmètre actuel, réalisables sans remise en cause de l'architecture :

| Évolution | Pré-requis déjà en place |
|---|---|
| Valorisation du stock, prix d'achat et de vente | `PrixUnitaire` déjà prévu sur `MouvementStock` |
| **États de stock rétroactifs par magasin** *(réserve documentée, voir §7 bis)* | Structure de `MouvementStock` déjà compatible : deux types à réactiver |
| Gestion des retours clients et fournisseurs | Modèle de mouvements extensible |
| Seuils d'alerte et réapprovisionnement | Nécessiterait un champ sur le produit (hors structure figée) → table de paramétrage applicative |
| Tableaux de bord et statistiques | L'historique des mouvements les rend enfin possibles |
| Correction de la dette identifiée (annexe D du dictionnaire) | Chantier distinct, à arbitrer une fois la nouvelle application stabilisée |

---

## 7 bis. RÉSERVE DOCUMENTÉE — MOUVEMENTS DE TRANSFERT DE PRODUIT

**Décision actuelle (validée).** Le transfert d'un produit d'un magasin à un autre consiste en un simple changement de `Produit.IDMagasin`, tracé par l'audit, **sans génération de mouvement de stock** (UC-M2-05, règles RG-REF-08 à RG-REF-11).

**Limite acceptée.** Les vues et éditions de stock par magasin donnent la situation **actuelle**, jamais rétroactive : un état de stock du magasin 1 reconstitué aujourd'hui pour une date passée ne contiendra plus les produits transférés depuis. Un état de stock est daté du jour de son édition — les éditions doivent le mentionner explicitement.

**Solution en réserve, à activer si le besoin apparaît.** Générer, lors de chaque transfert dont le stock est supérieur à zéro, **deux mouvements appariés** :

| Mouvement | Sens | Magasin | Quantité |
|---|---|---|---|
| `TRANSFERT_SORTIE` | S | Magasin d'origine | Totalité du stock au moment du transfert |
| `TRANSFERT_ENTREE` | E | Magasin de destination | Idem |

Reliés par un champ `IDMouvementLie` (à ajouter à `MouvementStock` le moment venu), écrits dans une transaction sous verrou de la ligne `Stock`. `QtéEnStock` revient à sa valeur initiale — le produit ne perd rien — et la chaîne StockAvant/StockAprès reste continue.

**Conditions de déclenchement.** Ce chantier devient pertinent si l'un de ces besoins émerge : états de stock rétroactifs par magasin · analyse des flux inter-dépôts · valorisation du stock par magasin à une date donnée.

**Compatibilité.** L'introduction ultérieure de ces mouvements est **purement additive** : aucun mouvement existant n'est modifié, aucune structure n'est cassée. Seule limite : la période antérieure à leur mise en place restera non reconstituable par magasin — d'où l'intérêt de trancher plutôt tôt que tard si le besoin se dessine.
