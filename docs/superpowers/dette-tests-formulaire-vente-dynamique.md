# Dette de tests — formulaire de saisie de vente dynamique + liste de gestion des BC

Ces deux lots ont été livrés sans tests automatisés sur leur UI/endpoints propres (décision explicite du porteur
de projet à chaque fois), en s'appuyant sur une vérification manuelle réelle (navigateur/curl authentifié) à
chaque tâche. Cette page liste ce qui reste à couvrir par des tests automatisés le jour où on y revient.

## Lot « formulaire de saisie de vente dynamique » (`feature/formulaire-vente-dynamique`, fusionné)

- `RechercheDocumentVenteController::rechercherClients()` (`GET /api/vente/clients/recherche`) — aucun test
  d'intégration (recherche ≥2 caractères, tableau vide sinon, format JSON).
- `RechercheDocumentVenteController::rechercherProduits()` (`GET /api/vente/produits/recherche`) — aucun test
  d'intégration, en particulier le **cloisonnement par magasin** (vérifié manuellement avec 2 comptes jetables,
  jamais automatisé) et le format JSON (référence/libellé/stock).
- `RechercheDocumentVenteController::creerClientRapide()` (`POST /api/vente/clients/creation-rapide`) — aucun
  test d'intégration sur les 3 chemins de réponse (201 succès / 422 validation / 409 similarité RG-REF-07) ni sur
  le CSRF.
- Les 3 contrôleurs Stimulus (`autocomplete_controller.js`, `ligne_produit_controller.js`,
  `modal_client_controller.js`) — aucun test JS (unitaire ou end-to-end), vérifiés uniquement à la main en
  navigateur.
- RG-VTE-10 à la création de BC : **déjà couvert** par un test ajouté lors de la revue finale
  (`tests/Integration/CommandeControllerTest.php`).
- Dette déjà connue et documentée dans le ledger de ce lot (voir git log des commits `feat(vente):`/`fix(vente):`
  de cette période) : `json_decode()` sans `try/catch` sur `creerClientRapide()`, N+1 résiduel préexistant dans le
  contrôle de périmètre de `modifier()`.
- Comportement connu mais non corrigé (hors périmètre à l'époque) : sur `vente-directe/nouveau` et
  `livraison-sans-bc/nouveau`, un rejet de soumission efface encore le tableau de lignes et le nom du client
  (seul `CommandeController::nouveau()` a été corrigé pour RG-VTE-10).

## Lot « liste de gestion des bons de commande » (`feature/liste-gestion-bons-commande`, fusionné)

- `CommandeController::liste()` (`GET /commandes`) — aucun test automatisé sur le rendu de la liste elle-même
  (affichage conditionnel des colonnes/actions par type ALC/SBC et par état), seulement vérifié manuellement.
- Affichage conditionnel des boutons (Générer le BL / Voir détails / Modifier / Régulariser / Supprimer) selon
  type + état — vérifié manuellement (5 scénarios), jamais automatisé.
- Entrées de navigation (Tâche 3) — vérification manuelle **non prouvée par preuve concrète** lors de la revue de
  tâche (parked, jugé à faible risque par lecture de code), jamais automatisée.
- `SupprimerCommandeUseCase`/RG-VTE-12 : **déjà couvert** par 2 tests d'intégration (succès + refus).
- Le verrou pessimiste anti-TOCTOU (`EntityManager::lock()` avant le comptage des BL, ajouté en revue finale)
  n'a **aucun test de concurrence réel** (deux connexions simultanées) — vérifié uniquement par lecture du code
  source Doctrine et de la contrainte FK en base, jamais par une exécution concurrente effective. C'est le point
  le plus important à couvrir si ce lot est repris.

## Lot « champs facture/proforma/livraison + stock + client visible (BL Cas 1/2/3) » (`feature/champs-bl-cas123`)

- Revue finale de branche (2026-08-23) : les 34 fichiers de test adaptés pour ce lot ajoutent `date_livraison` aux
  requêtes existantes pour les faire passer, mais AUCUN test n'affirme explicitement que `NumFacture`/`NumProforma`/
  `DateLivraison` sont réellement persistées avec les valeurs saisies (plutôt que la date système, comportement
  d'avant ce lot). Vérifié manuellement à chaque tâche (3/4/5) par requête SQL réelle, jamais automatisé.
  Correctif suggéré, peu coûteux : les 3 tests HTTP nominaux de chaque Cas font déjà un `SELECT` sur `BonLivraison`
  après soumission — il ne manque que 3 assertions par test (`assertSame` sur `NumFacture`/`NumProforma`/
  `DateLivraison`).

## Priorité suggérée si on y revient

1. Test de concurrence sur le verrou anti-TOCTOU de `SupprimerCommandeUseCase` (le seul point vérifié par
   raisonnement plutôt que par exécution).
2. Tests d'intégration des 3 endpoints `RechercheDocumentVenteController` (cloisonnement magasin en particulier).
3. Test de rendu de `CommandeController::liste()` (matrice actions × type × état).
4. Tests JS des 3 contrôleurs Stimulus (si l'outillage de test JS existe déjà dans le projet — à vérifier, ce
   projet n'en avait aucun avant ce lot).
