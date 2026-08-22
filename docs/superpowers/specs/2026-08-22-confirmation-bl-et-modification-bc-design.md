# Design — Confirmation de livraison immédiate + modification du BC (Cas 1)

**Projet SKH** · 22/08/2026 · Périmètre : `CommandeController`, `CreerCommandeUseCase`, workflow Cas 1 (`ALC`)

---

## 1. Contexte et objectif

Le Cas 1 (BC → BL préempli → livraisons multiples, `docs/Lot2/05_SFD_Specifications_Fonctionnelles.md`, UC-M4-01) s'arrête aujourd'hui, une fois le BC enregistré, sur un simple retour au formulaire vide (`redirectToRoute('commande_nouveau')`). L'alternative documentée A1 (« livraison différée ») reste possible, mais uniquement via un aller-retour par la liste des commandes non soldées (`commande_livrables`).

Ce design ajoute :
1. Une étape de confirmation immédiatement après l'enregistrement du BC, proposant d'enchaîner directement sur la préparation du BL.
2. Une fonctionnalité de modification du BC, accessible tant qu'aucune livraison n'a eu lieu.
3. Un numéro de BC désormais facultatif, auto-généré si absent.

Aucune des trois n'entre en contradiction avec la doc existante : la (1) est un raccourci vers une action déjà prévue (A1/`bon_livraison_preparer`), la (2) comble un vide (aucune fonctionnalité de modification du BC n'existait), la (3) étend une règle déjà appliquée ailleurs (BC auto-générés du Cas 2/3, numérotation d'inventaire).

---

## 2. Écran de confirmation post-création

**Nouvelle route** `GET /commandes/{id}/confirmation`, nom `commande_confirmation`.

Après un `POST /commandes/nouveau` réussi, le contrôleur redirige vers `commande_confirmation` (au lieu de `commande_nouveau`). L'écran affiche :
- un récapitulatif du BC qui vient d'être enregistré (client, n° de BC — généré ou saisi —, lignes) ;
- trois actions :
  - **« Oui, livrer maintenant »** → lien vers `bon_livraison_preparer/{id}` (route existante, déjà préemplie avec le restant à livrer — aucune modification de cette route) ;
  - **« Non, plus tard »** → lien vers `commande_nouveau` (comportement actuel, formulaire vide) ;
  - **« Modifier »** → lien vers `commande_modifier/{id}` (nouvelle route, §3).

**Garde d'accès** : si la commande a déjà au moins un `BonLivraison` associé au moment où cet écran est demandé (ex. revisite via un signet après une livraison déjà faite ailleurs), redirection vers `commande_livrables` avec un flash informatif — cet écran n'a de sens que pour une commande fraîchement `ENREGISTREE` (`EtatCommandeCalculateur::etatLivraison() === 'ENREGISTREE'`, service déjà existant, réutilisé tel quel).

**Cloisonnement** : même patron que les autres routes de ce contrôleur — 404 si la commande est hors périmètre magasin de l'utilisateur non-admin.

---

## 3. Modification du BC (nouvelle fonctionnalité)

**Nouvelle route** `GET|POST /commandes/{id}/modifier`, nom `commande_modifier`.

- **Champs modifiables** : tous — client, date, numéro de BC, et toutes les lignes (produit/quantité). Même formulaire que la création (`vente/commandes/formulaire.html.twig`, réutilisé avec les valeurs actuelles préemplies), mêmes règles de validation (client obligatoire, lignes obligatoires, cohérence produit/magasin RG-VTE-04, cloisonnement défense-en-profondeur déjà en place dans `CommandeController::nouveau()`).
- **Garde-fou métier** : modification autorisée **seulement si** `EtatCommandeCalculateur::etatLivraison($commande) === 'ENREGISTREE'` (aucun `BonLivraison` associé). Dès qu'un BL existe — même partiel — modification refusée. **Décision affinée en phase de planification** (précédent constant du code existant, `AnnulationEntreeImpossibleException`/`EntreeStockController::modifier()`) : ce garde-fou d'état est une exception métier levée par le use case (`CommandeDejaLivreeException`), rattrapée par le contrôleur et affichée comme une erreur de formulaire — **réaffichage à 200**, message explicite « Cette commande a déjà été livrée, elle ne peut plus être modifiée. » — PAS un 403 (`createAccessDeniedException`), qui reste réservé aux violations de cloisonnement par magasin (IDOR).
- **Permission** : `Permission::CREER_COMMANDE` (même acteur, même document, avant toute livraison — pas de nouvelle permission créée).
- **Mécanisme de persistance** : **simple mise à jour en une transaction** — PAS le mécanisme lourd snapshot/annulation/recréation (CLAUDE.md, section « Modification d'un BL validé ») réservé aux documents ayant déjà impacté le stock. Une commande seule ne touche jamais le stock (invariant CLAUDE.md : « Une commande ne modifie jamais le stock ») ; tant qu'aucun BL n'existe, rien n'a été impacté, donc une mise à jour directe des champs de `Commande` et de ses `LigneCde` est sûre et suffisante.
- **Audit** : une entrée `AuditLog` `MODIFICATION` est écrite (ancien/nouvel état), cohérent avec le reste de l'application (ex. transfert de produit, régularisation de commande).
- **Après succès** : redirection vers `commande_confirmation/{id}` (même écran qu'après une création), pour permettre d'enchaîner sur Oui/Non avec les données corrigées.
- **Après échec de validation** : réaffichage du formulaire de modification avec les erreurs, même patron que `CommandeController::nouveau()`.

**Nouveau use case** : `ModifierCommandeUseCase` (Application/UseCase), miroir de `CreerCommandeUseCase` pour la validation des champs/lignes, mais sans transaction de création — une transaction de mise à jour. Contrôle de permission fait par le contrôleur (jamais dans le use case, même philosophie que l'existant).

---

## 4. Numéro de BC facultatif et auto-généré

- Le champ `numero_bon_commande` devient **optionnel** : la contrainte `Assert\NotBlank` actuellement portée par `CreerCommandeCommande` est retirée pour ce champ (uniquement pour ce champ — `dateCommande` reste obligatoire).
- Si le champ est vide (à la création **ou** à la modification, puisque le bouton "Modifier" peut aussi vider ce champ) au moment de l'enregistrement, un numéro est généré automatiquement selon le format :

  **`BC-{IDMagasin}-{année}-{mois}-{séquence}`**, exemple : `BC-1-2026-08-0001`.

  - Séquence sur **4 chiffres**, zero-paddée (`%04d`), remise à zéro **chaque mois**, par magasin — même patron que `GenerateurNumeroInventaire` (`docs/00_REVISION_v2.2...`, service déjà existant), adapté à une remise à zéro mensuelle plutôt qu'annuelle (décision explicite du porteur de projet).
  - Magasin utilisé : celui déjà dérivé pour `Commande.IDMagasin` (première ligne du BC, y compris pour un document `commun` — logique déjà en place dans `CreerCommandeUseCase`, non modifiée).
  - **Pas de verrou anti-collision** : même choix assumé que `GenerateurNumeroInventaire` — `NuméroBonCommande` ne porte aucune contrainte `UNIQUE` en base (confirmé dans le docblock de `GenerateurNumeroBonCommandeAuto`), une course concurrentielle rarissime resterait sans conséquence bloquante.
- **Nouveau service** : `GenerateurNumeroBonCommandeCas1` (Domain/Service), avec dépendance vers un nouveau `CommandeRepository::compterPourMagasinAnneeMois(Magasin, int $annee, int $mois): int` (même patron que `InventaireRepository::compterPourMagasinEtAnnee()`).
- **Emplacement de la génération** : dans `CreerCommandeUseCase::executeCoeur()` (et le nouveau `ModifierCommandeUseCase`) — c'est une règle métier, elle ne vit jamais dans le contrôleur (CLAUDE.md règle 3). Génération après résolution du magasin (première ligne), avant la persistance.
- Le numéro généré reste ensuite modifiable comme tout autre champ via "Modifier" (§3).

---

## 5. Impact sur l'existant

- `CommandeController::nouveau()` : redirection de succès change de `commande_nouveau` vers `commande_confirmation`.
- `CreerCommandeCommande` (DTO) : `numeroBonCommande` devient nullable/optionnel côté validation.
- `CreerCommandeUseCase` : ajoute l'appel au générateur si le numéro est vide.
- **Tests existants à mettre à jour** (écrits dans cette même session, avant ce changement) : tous les tests de `CommandeControllerTest` qui assertent `self::assertResponseRedirects('/commandes/nouveau')` après un POST réussi doivent être corrigés pour attendre une redirection vers `/commandes/{id}/confirmation`.
- Aucun changement sur `bon_livraison_preparer`, `BonLivraisonController`, `GestionnaireStock`, ou tout mécanisme touchant au stock.

---

## 6. Documentation à mettre à jour

- `docs/Lot2/05_SFD_Specifications_Fonctionnelles.md` (UC-M4-01) : insertion de l'étape de confirmation entre l'enregistrement du BC et la génération du BL ; nouveau cas d'usage pour la modification (ex. UC-M4-01bis) ; numéro de BC désormais facultatif dans le scénario nominal.
- `docs/Lot2/07_Matrice_Regles_Metier.md` : nouvelle règle — un BC est modifiable intégralement tant qu'aucun BL n'y est associé ; au-delà, modification refusée.
- `docs/Lot1/02_Dictionnaire_Donnees...md` : si ce document précise le caractère obligatoire de `NuméroBonCommande`, corriger la mention pour le Cas 1.
- Nouveau `docs/00_REVISION_v2.3_Confirmation_Livraison_Et_Modification_BC.md`, même convention que v2.1/v2.2 (décision, documents mis à jour, questions ouvertes).

---

## 7. Tests à ajouter/adapter

**Nouveaux tests (`CommandeControllerTest` et un nouveau `ModifierCommandeUseCaseTest`) :**
- Écran de confirmation : GET `/commandes/{id}/confirmation` affiche les 3 liens, avec les bonnes URLs (`bon_livraison_preparer`, `commande_nouveau`, `commande_modifier`).
- Confirmation refusée (redirection + flash) si la commande a déjà un BL.
- Modification : cas nominal (tous les champs changés, redirection vers confirmation, valeurs persistées).
- Modification refusée (réaffichage 200 avec message d'erreur, pas 403 — voir §3) si un BL existe déjà pour cette commande.
- Modification hors périmètre magasin (404, même patron que la création).
- Audit `MODIFICATION` bien écrit après une modification réussie.
- Numéro vide à la création → format `BC-{magasin}-{année}-{mois}-{séquence}` généré et persisté.
- Deux créations consécutives sans numéro, même magasin/mois → séquence incrémentée (0001, 0002).
- Numéro vide à la modification (numéro existant remplacé par vide) → régénéré selon le même format.
- Numéro fourni explicitement → jamais écrasé par le générateur (à la création comme à la modification).

**Tests existants à corriger** : toutes les assertions `assertResponseRedirects('/commandes/nouveau')` post-création dans `CommandeControllerTest` (5 tests identifiés dans le commit `aab63fc` de cette session).

---

## 8. Hors périmètre (explicitement)

- Aucune modification de `BonLivraisonController`, `ValiderBonLivraisonUseCase`, ou du mécanisme de modification d'un BL validé.
- Aucun changement sur les Cas 2/3 (`SBC`/`VD`) ni sur leurs générateurs de numéro existants.
- Pas de verrou anti-collision renforcé sur la séquence de numérotation (cohérent avec l'existant).
- Pas de suppression de commande — seule la modification est ajoutée.
