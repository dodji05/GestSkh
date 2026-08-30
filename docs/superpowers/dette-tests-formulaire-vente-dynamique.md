# Dette de tests — formulaire de saisie de vente dynamique + liste de gestion des BC

Ces deux lots ont été livrés sans tests automatisés sur leur UI/endpoints propres (décision explicite du porteur
de projet à chaque fois), en s'appuyant sur une vérification manuelle réelle (navigateur/curl authentifié) à
chaque tâche. Cette page listait ce qui restait à couvrir par des tests automatisés.

*Mise à jour du 2026-08-30 : 7 des 8 points ci-dessous sont désormais RÉSOLUS — traités via
`docs/superpowers/plans/2026-08-30-dette-tests-vente-dynamique.md` (7 tâches, revues individuellement,
chacune Approved sans finding Critical/Important). Seul le point 8 (tests JS des contrôleurs Stimulus) reste
ouvert, explicitement laissé de côté (décision du porteur de projet, 2026-08-30 : nécessite d'abord de
choisir et d'installer un outillage de test JS, hors périmètre pour l'instant).*

## Lot « formulaire de saisie de vente dynamique » (`feature/formulaire-vente-dynamique`, fusionné)

- `RechercheDocumentVenteController::rechercherClients()` (`GET /api/vente/clients/recherche`) — **RÉSOLU**
  (2026-08-30) : `tests/Integration/RechercheDocumentVenteControllerTest.php` couvre la recherche ≥2
  caractères, le tableau vide en dessous, et le format JSON exact.
- `RechercheDocumentVenteController::rechercherProduits()` (`GET /api/vente/produits/recherche`) — **RÉSOLU**
  (cloisonnement déjà couvert incidemment ailleurs ; le format JSON exact des 4 clés
  `{idProduit, reference, libelle, quantiteStock}` est désormais couvert directement par le même fichier que
  ci-dessus).
- `RechercheDocumentVenteController::creerClientRapide()` (`POST /api/vente/clients/creation-rapide`) —
  **RÉSOLU** (2026-08-30) : `tests/Integration/RechercheDocumentVenteControllerTest.php` couvre les 3 chemins
  de réponse (201 succès + vérification DB, 422 validation avec message exact, 409 similarité RG-REF-07 avec
  une paire réelle reprise de `CreerModifierClientUseCaseTest`), le CSRF invalide, et le corps JSON malformé
  (voir point suivant).
- Les 3 contrôleurs Stimulus (`autocomplete_controller.js`, `ligne_produit_controller.js`,
  `modal_client_controller.js`) — **toujours ouvert**, aucun outillage de test JS dans le projet (pas de
  `jest`/`vitest`/config équivalente), vérifiés uniquement à la main en navigateur. Décision du porteur de
  projet (2026-08-30) : laissé de côté pour l'instant, nécessite d'abord un choix d'outillage.
- RG-VTE-10 à la création de BC : **déjà couvert** par un test ajouté lors de la revue finale
  (`tests/Integration/CommandeControllerTest.php`).
- `json_decode()` sans `try/catch` sur `creerClientRapide()` — **RÉSOLU** (2026-08-30, commit `5598e77`) :
  `try/catch (\JsonException)` ajouté autour de l'appel, retourne désormais une 400 propre
  (`{'erreurs': ['Corps de requête JSON invalide.']}`) au lieu d'une 500 non contrôlée. Test dédié dans
  `RechercheDocumentVenteControllerTest.php`.
- N+1 résiduel dans le contrôle de périmètre de `CommandeController::nouveau()`/`modifier()` — **RÉSOLU**
  (2026-08-30, commit `785ba0b`) : les deux méthodes chargent désormais les produits en un seul appel batch
  (`ProduitRepository::trouverParIdentifiants()`) avant la boucle de contrôle, au lieu d'un `find()` par
  ligne. Comportement fonctionnel strictement inchangé (vérifié par la suite de tests existante, aucune
  régression).
- Comportement connu et corrigé : sur `vente-directe/nouveau` et `livraison-sans-bc/nouveau`, un rejet de
  soumission effaçait le tableau de lignes et le nom du client — **RÉSOLU** (2026-08-30, commit `2e9af55`) :
  les deux contrôleurs reproduisent désormais exactement le correctif RG-VTE-10 déjà en place sur
  `CommandeController::nouveau()` (rechargement batch des produits/stocks initiaux + nom du client depuis le
  DTO soumis). Un test de préservation par formulaire confirme que la référence produit et le nom du client
  restent visibles après un refus métier réel (`StockInsuffisantException`).

## Lot « liste de gestion des bons de commande » (`feature/liste-gestion-bons-commande`, fusionné)

- `CommandeController::liste()` (`GET /commandes`) — **RÉSOLU** (2026-08-30, commit `aa805b4`) :
  `tests/Integration/CommandeListeRenduControllerTest.php` couvre la matrice réelle (dérivée du template, pas
  supposée) des 5 actions (Générer le BL / Voir détails / Modifier / Régulariser / Supprimer) croisées avec 5
  états (BC ALC non livré/partiellement livré/totalement livré, BC SBC non régularisé/régularisé). Point
  notable découvert en écrivant ce test : « Supprimer » n'est conditionné dans le template que par la
  permission, jamais par le type/état — RG-VTE-12 n'est donc appliquée que par le use case, jamais reflétée
  dans l'affichage du bouton (comportement confirmé correct, pas une anomalie).
- Affichage conditionnel des boutons selon type + état — **RÉSOLU**, voir ci-dessus.
- Entrées de navigation — **RÉSOLU** : `tests/Integration/AccueilControllerTest.php` couvre bien la
  visibilité de `_navigation.html.twig` par rôle avec preuve concrète (routes vérifiées par `is_granted()`).
- `SupprimerCommandeUseCase`/RG-VTE-12 (comportement fonctionnel) : **déjà couvert** par 2 tests
  d'intégration (succès + refus).
- Le verrou pessimiste anti-TOCTOU de `SupprimerCommandeUseCase` — **RÉSOLU** (2026-08-30, commit `fe2f635`) :
  `tests/Integration/SupprimerCommandeConcurrenceTest.php` prouve sous concurrence RÉELLE (deux vrais
  sous-processus, nouvelle commande console `app:test-support:supprimer-ou-livrer-commande`, même patron que
  `GestionnaireStockConcurrenceTest`) que la course entre une suppression de Commande et une validation de
  BonLivraison concurrentes ne corrompt jamais la base — les deux issues possibles de la course (suppression
  gagne → violation FK propre côté livraison ; livraison gagne → refus métier propre côté suppression) ont
  été observées sur des exécutions réelles (5×/3× sur 8 lancements), pas supposées côté test.

## Lot « champs facture/proforma/livraison + stock + client visible (BL Cas 1/2/3) » (`feature/champs-bl-cas123`)

- Persistance réelle de `NumFacture`/`NumProforma`/`DateLivraison` (plutôt que la date système) — **RÉSOLU**
  (2026-08-30, commit `2e88f9f`) : les 3 tests HTTP nominaux (BonLivraisonControllerTest Cas 1,
  VenteDirecteControllerTest Cas 3, LivraisonSansBonCommandeControllerTest Cas 2) portent désormais chacun 2
  ou 3 `assertSame` comparant la valeur réellement persistée à la valeur réellement soumise dans le MÊME
  test (même variable, pas de valeur recopiée à la main qui pourrait diverger).

## Dette résiduelle

Un seul point reste ouvert : **tests JS des 3 contrôleurs Stimulus** (`autocomplete_controller.js`,
`ligne_produit_controller.js`, `modal_client_controller.js`) — nécessite de choisir et d'installer un
outillage de test JS (aucun dans le projet à ce jour, ex. Vitest). Décision du porteur de projet
(2026-08-30) : laissé de côté pour l'instant, à reprendre séparément le jour venu.

Points signalés au fil de l'implémentation, sans action requise pour l'instant (dette mineure, à trianguler
lors d'une prochaine revue de branche complète si l'occasion se présente) :
- Le bloc de chargement batch produits/stocks (introduit sur `CommandeController::nouveau()` pour RG-VTE-10)
  est désormais dupliqué **6 fois** quasi à l'identique : 4 occurrences dans `CommandeController.php` (2
  préexistantes avant cette branche, 2 ajoutées par le correctif de la Tâche 6), plus 1 occurrence chacun
  dans `VenteDirecteController.php` et `LivraisonSansBonCommandeController.php` (ajoutées par le correctif
  de la Tâche 7) — candidat à une extraction en une petite méthode privée partagée (par ex.
  `indexerParId(array $produits): array`, ou équivalent) si un futur passage touche ces 3 contrôleurs.
  Non traité dans cette branche : le mandat ici est de fermer la dette de tests sans changement de
  comportement, pas de refactorer le chemin de rendu de 3 contrôleurs — c'est du travail futur.
