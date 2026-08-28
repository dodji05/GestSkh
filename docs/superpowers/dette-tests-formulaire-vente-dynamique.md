# Dette de tests — formulaire de saisie de vente dynamique + liste de gestion des BC

Ces deux lots ont été livrés sans tests automatisés sur leur UI/endpoints propres (décision explicite du porteur
de projet à chaque fois), en s'appuyant sur une vérification manuelle réelle (navigateur/curl authentifié) à
chaque tâche. Cette page liste ce qui reste à couvrir par des tests automatisés le jour où on y revient.

*Mise à jour du 2026-08-28 : chaque point ci-dessous a été revérifié individuellement dans le code réel (pas une
supposition) suite aux 38 commits mergés sur `main` entre le 24 et le 27/08 (chantiers indépendants : écran de
résumé BL, sous-menus BC par état de livraison, module Produits). Les points marqués **RÉSOLU** le sont
réellement ; les autres restent ouverts tels quels.*

## Lot « formulaire de saisie de vente dynamique » (`feature/formulaire-vente-dynamique`, fusionné)

- `RechercheDocumentVenteController::rechercherClients()` (`GET /api/vente/clients/recherche`) — **toujours
  ouvert**, aucun test d'intégration (recherche ≥2 caractères, tableau vide sinon, format JSON).
- `RechercheDocumentVenteController::rechercherProduits()` (`GET /api/vente/produits/recherche`) — **RÉSOLU pour
  le cloisonnement par magasin** : couvert (incidemment, pas par un test dédié à ce contrôleur) par
  `tests/Integration/CommandeControllerTest.php:181` et `tests/Integration/VenteDirecteControllerTest.php:370`,
  vraies requêtes HTTP authentifiées. Le format JSON exact (référence/libellé/stock) et le cas `q` < 3 caractères
  restent, eux, non testés directement.
- `RechercheDocumentVenteController::creerClientRapide()` (`POST /api/vente/clients/creation-rapide`) — **toujours
  ouvert**, aucun test d'intégration sur les 3 chemins de réponse (201 succès / 422 validation / 409 similarité
  RG-REF-07) ni sur le CSRF.
- Les 3 contrôleurs Stimulus (`autocomplete_controller.js`, `ligne_produit_controller.js`,
  `modal_client_controller.js`) — **toujours ouvert**, aucun outillage de test JS dans le projet (pas de
  `jest`/`vitest`/config équivalente), vérifiés uniquement à la main en navigateur.
- RG-VTE-10 à la création de BC : **déjà couvert** par un test ajouté lors de la revue finale
  (`tests/Integration/CommandeControllerTest.php`).
- `json_decode()` sans `try/catch` sur `creerClientRapide()` (`src/Controller/Vente/RechercheDocumentVenteController.php:109`)
  — **toujours présent**, revérifié dans le code réel : `JSON_THROW_ON_ERROR` sans bloc `try/catch` autour de
  l'appel lui-même (le `try` de la méthode, ligne 138, ne couvre que l'appel au use case, plus bas). Un corps JSON
  malformé produit une 500 non contrôlée au lieu d'un refus propre.
- N+1 résiduel dans le contrôle de périmètre de `CommandeController::nouveau()`/`modifier()` — **toujours
  présent**, revérifié : `$produitRepository->find($ligne->idProduit)` en boucle (lignes ~153 et ~385), alors que
  le même contrôleur utilise déjà les méthodes batch (`trouverParIdentifiants()`/`trouverQuantitesParProduits()`)
  ailleurs pour un besoin similaire (lignes ~230/236/471/476).
- Comportement connu mais non corrigé : sur `vente-directe/nouveau` et `livraison-sans-bc/nouveau`, un rejet de
  soumission efface encore le tableau de lignes et le nom du client — **toujours vrai**, revérifié :
  `templates/vente/vente-directe/formulaire.html.twig` et `templates/vente/livraison-sans-bc/formulaire.html.twig`
  codent encore en dur `lignesInitiales: []` et `nomClientInitial: ''`, indépendamment du DTO soumis en cas
  d'erreur (seul `CommandeController::nouveau()` a été corrigé pour RG-VTE-10, lot BL Cas 1/2/3).

## Lot « liste de gestion des bons de commande » (`feature/liste-gestion-bons-commande`, fusionné)

- `CommandeController::liste()` (`GET /commandes`) — **toujours ouvert**, aucun test automatisé sur le rendu de
  la liste elle-même (affichage conditionnel des colonnes/actions par type ALC/SBC et par état) ; revérifié : le
  seul test qui charge `/commandes` (`CommandeControllerTest.php`) le fait uniquement pour extraire un jeton CSRF
  avant une suppression, pas pour vérifier l'affichage conditionnel.
- Affichage conditionnel des boutons (Générer le BL / Voir détails / Modifier / Régulariser / Supprimer) selon
  type + état — **toujours ouvert**, jamais automatisé.
- Entrées de navigation — **RÉSOLU** : `tests/Integration/AccueilControllerTest.php` couvre bien la visibilité de
  `_navigation.html.twig` par rôle avec preuve concrète (routes vérifiées par `is_granted()`).
- `SupprimerCommandeUseCase`/RG-VTE-12 : **déjà couvert** par 2 tests d'intégration (succès + refus,
  `CommandeControllerTest::testSupprimerUnBcSansLivraisonReussitEtAuditeLaSuppression`/
  `::testSupprimerUnBcAvecUneLivraisonEstRefuseAvecLeMessageExact`).
- **Le verrou pessimiste anti-TOCTOU de `SupprimerCommandeUseCase` reste sans test de concurrence réel.** Un test
  de concurrence a bien été ajouté le 27/08 (`89ec5ef`,
  `ModifierAnnulerLignesBonLivraisonCommunesUseCaseTest.php`), mais il couvre un **autre** verrou — celui ajouté
  sur `Commande` dans `ModifierAnnulerLignesBonLivraisonCommunesUseCase` pour le chantier écran-résumé-BL, pas
  celui de `SupprimerCommandeUseCase`. Revérifié : `CommandeControllerTest.php` n'a toujours que les 2 tests
  fonctionnels cités ci-dessus, aucun scénario de concurrence réelle (deux connexions simultanées). **Reste le
  point le plus important à couvrir si ce lot précis est repris.**

## Lot « champs facture/proforma/livraison + stock + client visible (BL Cas 1/2/3) » (`feature/champs-bl-cas123`)

- Aucun test n'affirme explicitement que `NumFacture`/`NumProforma`/`DateLivraison` sont réellement persistées
  avec les valeurs saisies (plutôt que la date système, comportement d'avant ce lot) — **toujours ouvert**,
  revérifié : `grep` sur `getNumFacture()`/`getNumProforma()`/assertions dédiées dans
  `BonLivraisonControllerTest.php`/`VenteDirecteControllerTest.php`/`LivraisonSansBonCommandeControllerTest.php`
  ne remonte aucun résultat. Correctif suggéré, toujours peu coûteux : les 3 tests HTTP nominaux de chaque Cas
  font déjà un `SELECT` sur `BonLivraison` après soumission — il ne manque que 3 assertions par test
  (`assertSame` sur `NumFacture`/`NumProforma`/`DateLivraison`).

## Priorité suggérée si on y revient (mise à jour 2026-08-28)

1. Test de concurrence sur le verrou anti-TOCTOU de **`SupprimerCommandeUseCase`** — toujours non couvert, à ne
   pas confondre avec le test de concurrence ajouté le 27/08 sur un verrou différent (`Commande` dans le contexte
   BL commun).
2. Tests d'intégration dédiés des 3 endpoints `RechercheDocumentVenteController` (le cloisonnement magasin de
   `rechercherProduits()` est déjà couvert incidemment ailleurs, mais `rechercherClients()`/`creerClientRapide()`
   n'ont toujours aucune couverture directe).
3. Test de rendu de `CommandeController::liste()` (matrice actions × type × état).
4. 3 assertions de persistance (`NumFacture`/`NumProforma`/`DateLivraison`) sur les 3 tests HTTP nominaux déjà
   existants du lot BL Cas 1/2/3 — correctif quasi gratuit.
5. `json_decode()` sans `try/catch` sur `creerClientRapide()` — corriger le code (ajouter un `try/catch` autour
   du `json_decode`) ET le test associé en même temps.
6. N+1 résiduel dans le contrôle de périmètre de `CommandeController::nouveau()`/`modifier()` — appliquer le même
   correctif batch déjà utilisé ailleurs dans ce même fichier.
7. Perte du tableau de lignes/nom client sur rejet de soumission, Cas 2/3 — reproduire le correctif déjà fait sur
   `CommandeController::nouveau()` (RG-VTE-10) sur les 2 autres formulaires.
8. Tests JS des 3 contrôleurs Stimulus — nécessite d'abord de choisir et d'installer un outillage de test JS
   (aucun dans le projet à ce jour).
