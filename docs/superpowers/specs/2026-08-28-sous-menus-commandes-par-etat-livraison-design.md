# Sous-menus "Bons de commande" par état de livraison (Cas 1 uniquement)

Date : 2026-08-28
Statut : validé par le porteur de projet, prêt pour plan d'implémentation

## Contexte

Demande du porteur de projet : réorganiser le module Commandes avec 4 sous-menus basés sur l'état de
livraison d'un bon de commande, pour retrouver rapidement les BC selon leur avancement :
- Commandes en cours (aucune livraison)
- Commandes partiellement livrées
- Commandes entièrement livrées
- Toutes les commandes

Chaque écran propose des actions différentes selon l'état (afficher détails, créer/compléter un BL,
modifier le BC, consulter les livraisons), avec un filtre par période sur la date de commande.

## 1. Portée et structure de menu

**Limité au Cas 1 (`ALC`) uniquement** — décision explicite du porteur de projet. Le suivi
partiel/complet n'a de sens réel que pour ce cas (plusieurs BL possibles sur un même BC) ; un SBC/VD
(Cas 2/3) est créé déjà entièrement livré en pratique. Cas 2/3 restent gérés par leurs menus actuels,
inchangés (Vente directe, Livraison sans BC, Régularisation).

**Hors périmètre, signalé explicitement** : la suppression d'un SBC (RG-VTE-12) n'a aujourd'hui de bouton
que sur l'écran `liste-gestion.html.twig` (ALC+SBC mélangés), qui sort du menu avec ce chantier — sa route
reste fonctionnelle (accessible par URL directe), simplement plus liée depuis le menu. Le porteur de
projet a explicitement demandé de laisser ce point de côté pour l'instant, à traiter séparément si besoin.

**Menu** (`templates/_navigation.html.twig`) : l'entrée "Bons de commande" devient une entrée
**dépliable** (AdminLTE `nav-treeview`, déjà chargé dans l'app via `data-lte-toggle`) avec 4 sous-liens :
Commandes en cours / Commandes partiellement livrées / Commandes entièrement livrées / Toutes les
commandes.

## 2. Les 3 sous-menus filtrés par état

Réutilisation directe de `EtatCommandeCalculateur::etatLivraison()` (déjà écrit, aucune nouvelle règle
métier) — 3 valeurs exactes : `ENREGISTREE` (aucune livraison), `PARTIELLEMENT_LIVREE`,
`TOTALEMENT_LIVREE`.

### Actions par état

| État | Détails | Compléter/Créer BL | Modifier BC |
|---|---|---|---|
| `ENREGISTREE` (en cours) | ✅ `vente_recherche_detail` | ✅ « Créer un BL » → `bon_livraison_preparer` | ✅ → `commande_modifier` |
| `PARTIELLEMENT_LIVREE` | ✅ `vente_recherche_detail` | ✅ « Compléter la livraison » → **même route** `bon_livraison_preparer` (déjà restant-à-livrer uniquement, `PreparerBonLivraisonUseCase`) | — |
| `TOTALEMENT_LIVREE` | ✅ `vente_recherche_detail` | — | — |

**Un seul bouton "Détails"**, pas deux boutons séparés "Afficher les détails"/"Consulter les livraisons" :
`vente_recherche_detail` affiche déjà tout en une page (commande, ses lignes, tous ses BL avec
leurs lignes/mouvements, piste d'audit pour l'admin) — deux boutons pointeraient vers la même
destination. Décision explicitement confirmée par le porteur de projet (deux questions posées, deux
confirmations).

Boutons absents (jamais grisés) quand non pertinents — même patron déjà utilisé dans
`liste-gestion.html.twig` (`{% if %}` conditionnel sur chaque icône).

`Modifier BC`/`Créer un BL` réutilisent des gardes déjà en place, aucune nouvelle règle :
- `ModifierCommandeUseCase::executeCoeur()` refuse déjà si `etatLivraison() !== 'ENREGISTREE'` ou
  `type !== 'ALC'` — le bouton "Modifier" n'a donc besoin d'aucune garde supplémentaire côté template,
  juste de ne pas être proposé en dehors de `ENREGISTREE`.
- `PreparerBonLivraisonUseCase` calcule déjà le "restant à livrer" par ligne — la MÊME route
  `bon_livraison_preparer` sert à la fois "Créer un BL" (Cas en cours) et "Compléter la livraison" (Cas
  partiellement livré), seul le libellé du bouton change selon l'état.

## 3. "Toutes les commandes" + filtres

Nouvel écran (ALC uniquement, remplace `commande_liste`/`liste-gestion.html.twig` dans le menu — voir
§1). Chaque ligne affiche un **badge** de statut de livraison :
- `bg-warning` — Non livrée
- `bg-info` — Partiellement livrée
- `bg-success` — Entièrement livrée

Actions par ligne : mêmes règles que le tableau §2, appliquées ligne par ligne selon l'état de CHAQUE
commande affichée (pas un état fixe pour tout l'écran, contrairement aux 3 sous-menus filtrés).

### Filtre date de commande

Appliqué aux **4 écrans** (pas seulement "Toutes les commandes"). Même patron déjà en place et revu dans
`RechercheVenteController::liste()` :
- Paramètres `?date_debut=&date_fin=` (format `Y-m-d`).
- Bornes incluses : `date_debut` → début de journée, `date_fin` → fin de journée (23:59:59), même
  méthodes `parseDateDebutDeJournee()`/`parseFinDeJournee()` déjà écrites dans ce contrôleur, réutilisées
  telles quelles.
- Aucune date renseignée → toutes les commandes du sous-menu ; une seule renseignée → borne ouverte de
  l'autre côté.

### Pagination

Même patron `?page=`/taille fixe déjà en place sur les autres listes du module (`CommandeController`,
`LivraisonSansBonCommandeController`, `VenteDirecteController`) — cohérence + volumétrie (839+ BC
mesurés).

## 4. Architecture — repository, contrôleur, routes

**`CommandeRepository::listerParEtatLivraisonVisiblesPar()`** (nouvelle méthode) :

```
listerParEtatLivraisonVisiblesPar(
    PerimetreMagasin $perimetre,
    ?string $etat,              // null = tous (Toutes les commandes), sinon ENREGISTREE/PARTIELLEMENT_LIVREE/TOTALEMENT_LIVREE
    ?DateTimeImmutable $dateDebut,
    ?DateTimeImmutable $dateFin,
    ?int $limite,
    ?int $offset,
): array
```

- Filtre `type = 'ALC'` en SQL, plus `dateCommande BETWEEN` si fourni.
- Même eager-load client (`leftJoin`+`addSelect`) que le fix N+1 de `listerToutesVisiblesPar()`.
- Pagination SQL (`setMaxResults`/`setFirstResult`), même limite connue déjà documentée ailleurs
  (documents `commun` filtrés a posteriori par `estVisiblePar()` pour un non-admin).
- `etatLivraison()` calculé ensuite, borné à la page chargée (même correctif N+1 que
  `CommandeController::liste()` actuel), puis filtre PHP sur `$etat` si non `null`.

**Contrôleur** : une seule action paramétrée plutôt que 4 méthodes dupliquées —
`CommandeController::listeParEtat(string $etat)`, avec 4 routes distinctes (`commande_en_cours`,
`commande_partielles`, `commande_livrees`, `commande_toutes`) pointant vers la même méthode, `$etat` fixé
par la route elle-même (jamais par un paramètre de requête utilisateur — pas de confusion possible entre
les 4 écrans). Un seul template, blocs `{% if %}` sur l'état de chaque ligne pour les actions à afficher
— même patron que `liste-gestion.html.twig`.

**Menu** : `_navigation.html.twig`, le lien "Bons de commande" devient un `<li class="nav-item
has-treeview">` AdminLTE standard avec les 4 sous-liens.

## 5. Tests

- **Repository** : filtre par état (les 3 valeurs + `null`), filtre par date (début seul / fin seule /
  aucune / les deux / bornes incluses), pagination, cloisonnement magasin, type `ALC` uniquement (un
  SBC/VD ne doit jamais apparaître dans aucun des 4 écrans).
- **Contrôleur/HTTP** : les 4 routes accessibles avec la permission attendue, chaque écran n'affiche que
  les BC dans l'état attendu (sauf "Toutes"), boutons présents/absents conformes au tableau §2,
  `commande_liste` (ancien) reste fonctionnel mais absent du menu.
- **Menu** : le sous-menu se déplie, les 4 liens pointent vers les bonnes routes.
- Suite complète du projet verte à la fin.

## Hors périmètre

- Suppression d'un SBC (RG-VTE-12) — gap signalé §1, non traité, décision explicite du porteur de projet.
- Cas 2/3 (SBC/VD) — menus actuels inchangés.
- Aucune nouvelle colonne, aucun changement de structure des tables legacy (CLAUDE.md règle 1).
- Aucune nouvelle règle métier — uniquement réutilisation de `EtatCommandeCalculateur`,
  `ModifierCommandeUseCase`, `PreparerBonLivraisonUseCase` déjà existants.
