# Écran de résumé après soumission d'un BL (Cas 1/2/3) + extension Modifier/Supprimer

Date : 2026-08-27
Statut : validé par le porteur de projet, prêt pour plan d'implémentation

## Contexte

Demande initiale (2026-08-24, mise en pause) : pour les Cas 1, 2 et 3, quand on termine de remplir un bon de
livraison, afficher un écran de résumé du BL avec des boutons Modifier et Supprimer. Exploration antérieure
détaillée dans `docs/superpowers/HANDOFF_SESSION_2026-08-24.md` §6.1 et
`~/.claude/projects/-Applications-MAMP-htdocs-SKH/memory/ecran_resume_bl_a_faire.md`.

**Blocage identifié à l'origine de la mise en pause** : `BonLivraisonController::modifier()`/`::annuler()` sont
aujourd'hui restreints au Cas 1 (`ALC`) uniquement (`refuserSiCommandeNonAlc()`, 403 pour Cas 2/3), à cause d'un
risque de « commande fantôme » — le bon de commande (`Commande`) auto-généré en même temps que le BL (Cas 2/3)
n'est jamais nettoyé/resynchronisé si on modifie ou annule le BL. Le porteur de projet a choisi d'étendre
Modifier/Supprimer aux 3 Cas plutôt que de limiter l'écran de résumé au Cas 1 seul.

## 1. Portée et flux général

Après validation d'un BL (Cas 1, 2 ou 3), l'utilisateur atterrit systématiquement sur un **nouvel écran de résumé
dédié** — remplace les redirections actuelles (`commande_livrables` pour Cas 1, formulaire vidé pour Cas 2/3).

Boutons de l'écran de résumé :
- **Modifier** → route existante `bon_livraison_modifier`.
- **Supprimer** → route existante `bon_livraison_annuler` (écran de confirmation déjà en place, inchangé).
- **Nouveau** → vers le formulaire de saisie propre à chaque Cas : `livraison_sans_bc_nouveau` (Cas 2),
  `vente_directe_nouveau` (Cas 3), `commande_livrables` (Cas 1 — pas de « nouveau BL à vide » possible sans
  passer par une commande existante).

La restriction `refuserSiCommandeNonAlc()` est levée pour Modifier/Annuler document-entier, avec un branchement
selon le type/état de la `Commande` liée :

| Situation | Comportement Modifier/Annuler |
|---|---|
| Cas 1 (`ALC`) | Inchangé — la `Commande` n'est jamais touchée (état calculé, RG-VTE-32) |
| Cas 2 SBC **régularisé** (`EstRegularise=1`) | Traité comme Cas 1 — `Commande`/`LigneCde` jamais touchées (décision explicite : une fois régularisée, la Commande a une identité métier propre au client, indépendante du BL) |
| Cas 2 SBC **non régularisé** / Cas 3 (`VD`) | Cascade : `Commande` + `LigneCde` supprimées à l'annulation, `LigneCde` resynchronisées à la modification |

Le mode **ligne-à-ligne** (BL `commun`, acteur non-admin, `ModifierAnnulerLignesBonLivraisonCommunesUseCase`)
suit la même logique de cascade/resync, adaptée à son périmètre partiel : jamais de suppression de la `Commande`
(l'en-tête `BonLivraison` n'est jamais supprimé dans ce mode), mais resync des `LigneCde` même pour un edit
partiel — à partir de **toutes** les `LigneBL` actuelles du BL (les deux magasins), pas seulement le périmètre de
l'acteur courant.

## 2. Écran de résumé — contenu, route, template

**Nouvelle route** `GET /bons-livraison/{id}/resume` (nom `bon_livraison_resume`), ajoutée à
`BonLivraisonController` — même résolution/cloisonnement que `modifier()`/`annuler()` (404 générique hors
périmètre via `CommandeRepository::estVisiblePar()` sur la `Commande` liée), permission `Permission::VALIDER_BL`
(suite immédiate d'une validation — les boutons Modifier/Supprimer re-vérifient `MODIFIER_BL`/`ANNULER_BL`
séparément au clic, patron déjà en place).

**Contenu du template** (`vente/bons-livraison/resume.html.twig`, sur le modèle de
`templates/vente/commandes/confirmation.html.twig`) :
- N° de BL, n° de facture/proforma, date de livraison, client (mis en évidence — cohérent avec le lot
  facture/proforma/livraison déjà fusionné), magasin/commun le cas échéant.
- Tableau des lignes livrées (produit, quantité).
- Boutons Modifier / Supprimer / Nouveau.

**Redirections modifiées** (au lieu du comportement actuel) :
- `BonLivraisonController::preparer()` (Cas 1) : `redirectToRoute('commande_livrables')` →
  `redirectToRoute('bon_livraison_resume', ['id' => <id du BL créé>])`.
- `LivraisonSansBonCommandeController::nouveau()` (Cas 2) : `redirectToRoute('livraison_sans_bc_nouveau')` →
  `redirectToRoute('bon_livraison_resume', [...])`.
- `VenteDirecteController::nouveau()` (Cas 3) : `redirectToRoute('vente_directe_nouveau')` →
  `redirectToRoute('bon_livraison_resume', [...])`.

À vérifier en écrivant le plan (détail d'implémentation, ne change pas la conception) : la forme exacte du
résultat retourné par `ValiderBonLivraisonUseCase`/`ValiderLivraisonSansBonCommandeUseCase`/
`ValiderVenteDirecteUseCase` pour en extraire l'ID du `BonLivraison` créé.

## 3. Levée de la restriction ALC-only — branchement modifier()/annuler()

`BonLivraisonController::refuserSiCommandeNonAlc()` est **retirée** des deux méthodes (`modifier()`/`annuler()`).
Le contrôleur n'a plus besoin de connaître le type de `Commande` pour décider d'un refus global — seul le
routage document-entier/ligne-à-ligne déjà existant (`$ligneALigne`) reste de son ressort.

**Nouvelle méthode calculée sur `Commande`** : `estAutoGenereeModifiable(): bool` — vrai quand
`type IN ('SBC','VD')` ET (`type = 'VD'` OU `EstRegularise = false`). Cohérent avec CLAUDE.md règle 8 (« statuts
encodés par flags → méthodes calculées, aucune colonne ajoutée »). Utilisée par les deux use cases (section 4)
pour décider d'activer ou non la cascade.

Permissions (`MODIFIER_BL`/`ANNULER_BL`, via `PermissionVoter::voteModifierOuAnnulerBl()`) : **inchangées** —
elles ne connaissent pas le type de commande, uniquement le rôle/créateur.

## 4. Mécanique de cascade

### 4a. `ModifierAnnulerBonLivraisonUseCase` (document entier)

Après l'étape existante (annulation pure T14, ou recréation T13), étape conditionnelle sur
`$commandeOrigine->estAutoGenereeModifiable()` :

- **Annulation (T14)** : suppression en cascade de `$commandeOrigine` + ses `LigneCde` (via
  `LigneCdeRepository`), dans la transaction déjà ouverte. Snapshot de la `Commande` + ses lignes dans
  `AuditLog` avant suppression (même patron que le snapshot du BL), motif dédié
  `'Annulation BC auto-généré (Cas 2/3 non régularisé)'`. Le bloc existant de report de `RefBonLivraison`
  (fix I-4) est sauté pour ce cas — sans objet puisque la `Commande` elle-même disparaît.
- **Modification (T13)** : après recréation du `BonLivraison` (déjà fait par `executeCoeur()`), resync des
  `LigneCde` de `$commandeOrigine` : suppression des anciennes, recréation à partir des nouvelles `LigneBL`
  (même produit/quantité — même transformation qu'à la création initiale par
  `ValiderLivraisonSansBonCommandeUseCase`/`ValiderVenteDirecteUseCase`). Audit dédié pour tracer ce resync.

**Protection TOCTOU supplémentaire** : relecture de `Commande` sous verrou pessimiste
(`LockMode::PESSIMISTIC_WRITE`) juste avant de tester `estAutoGenereeModifiable()`, dans la même transaction —
évite de supprimer une `Commande` qui vient d'être régularisée en concurrence par un autre utilisateur (même
famille de risque que le fix I-2 déjà présent dans ce use case pour le verrou sur `BonLivraison`).

### 4b. `ModifierAnnulerLignesBonLivraisonCommunesUseCase` (ligne-à-ligne)

Même condition (`$commande->estAutoGenereeModifiable()`), mais **jamais de suppression de `Commande`**. Seule
action : après le traitement des lignes du périmètre, resync complet des `LigneCde` à partir de **toutes** les
`LigneBL` actuelles du BL (les deux magasins).

### Points communs
- `Commande` n'a pas besoin d'un verrou pessimiste permanent — protégée par le verrou déjà en place sur
  `BonLivraison` (transaction unique, écriture séquentielle), sauf le point TOCTOU ci-dessus (4a).
- `GestionnaireStock` reste le seul composant qui écrit dans `Stock`/`MouvementStock` (CLAUDE.md règle 4) — la
  cascade Commande/LigneCde ne mouvemente jamais le stock.

## 5. Gestion des erreurs et cas limites

- **Écran de résumé** : 404 générique si BL hors périmètre ou inexistant.
- **Resync `LigneCde` (modification Cas 2/3 non régularisé)** : aucun contrôle de dépassement nécessaire — le
  BC suit désormais le BL (recopie), contrairement à Cas 1 où le BC est la référence figée que le BL ne doit pas
  dépasser (RG-VTE-20).
- **Race condition régularisation concurrente** : couverte par le verrou pessimiste sur `Commande` (section 4a).
- **Messages d'erreur** : aucun nouveau message métier requis par la matrice des règles (07) — la levée de
  `refuserSiCommandeNonAlc()` fait disparaître son message, sans remplacement nécessaire.

## 6. Tests

- Écran de résumé : rendu par Cas (1/2/3), cloisonnement (404 hors périmètre), boutons/routes corrects,
  redirection post-validation des 3 contrôleurs.
- `Commande::estAutoGenereeModifiable()` : unitaire, 4 combinaisons (ALC, SBC non régularisé, SBC régularisé, VD).
- `ModifierAnnulerBonLivraisonUseCase` :
  - Annulation Cas 2 non régularisé/Cas 3 → `Commande`+`LigneCde` supprimées, audit journalisé, restockage
    correct.
  - Annulation Cas 1/Cas 2 régularisé → non-régression, `Commande` intacte.
  - Modification Cas 2 non régularisé/Cas 3 → `LigneCde` resynchronisées.
  - Race condition : verrou pessimiste empêche la suppression d'une commande régularisée entre-temps
    (intégration, connexion concurrente — même patron que le test TOCTOU RG-VTE-12 existant).
- `ModifierAnnulerLignesBonLivraisonCommunesUseCase` : resync `LigneCde` sur BL `commun` Cas 2/3 à partir de
  toutes les lignes ; non-régression BL `commun` Cas 1 (aucun resync).
- Suite complète (573 tests actuels + nouveaux) verte.

Dette de test déjà connue (§6.2 du handoff, TOCTOU du use case existant) non comblée par ce chantier, sauf le
nouveau risque de race condition sur `Commande` introduit ici (doit être testé, code nouveau).

## Hors périmètre

- Pas de nouvelle colonne, pas de changement de structure des tables legacy (CLAUDE.md règle 1).
- Aucune modification des permissions `MODIFIER_BL`/`ANNULER_BL`.
- Pas de retour, unité, valorisation ni facturation (CLAUDE.md, « ne jamais élargir le périmètre »).
