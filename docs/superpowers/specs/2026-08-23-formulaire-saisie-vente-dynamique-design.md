# Spec — Formulaire de saisie de vente dynamique (client/produit en recherche live)

## Contexte

Les formulaires de saisie des trois documents de vente (`commandes/formulaire.html.twig` pour le Cas 1 ALC,
`vente-directe/formulaire.html.twig` pour le Cas 3 VD, `livraison-sans-bc/formulaire.html.twig` pour le Cas 2 SBC)
sont aujourd'hui du copier-coller quasi identique : un `<select>` HTML natif listant TOUS les produits (1000+),
sans recherche, et un champ client par `<select>` classique. Aucune recherche dynamique, aucune factorisation entre
les trois écrans, aucun mécanisme d'ajout rapide de client.

Le porteur de projet demande une refonte de ces formulaires vers une interface **moderne, fluide, dynamique et
facile d'utilisation**, avec recherche client (dès 2 caractères) et recherche produit par référence ou libellé
(dès 3 caractères, affichant aussi le stock disponible), un modal d'ajout rapide de client, et un tableau de lignes
avec ajout/suppression dynamique — le tout **réutilisable** entre les trois workflows de vente. Sans tests
automatisés dans ce lot (décision explicite du porteur de projet).

## Décisions de conception validées

1. **Portée** : Cas 1 (création ET modification de BC) en premier, puis migration de Cas 2 (SBC) et Cas 3 (VD) vers
   les mêmes partiels Twig + mêmes contrôleurs Stimulus. Aucune règle métier ni permission modifiée — refonte
   UI/UX et ergonomie de saisie uniquement (CLAUDE.md règle 3).
2. **Recherche produit filtrée par stock, non bloquante sur dépassement** : le champ "quantité demandée" peut
   dépasser le stock affiché — un avertissement visuel non bloquant s'affiche, la soumission reste possible.
   Cohérent avec CLAUDE.md : une commande ne modifie jamais le stock, rien n'empêche de commander plus que le
   stock actuel (réapprovisionnement à venir).
3. **Doublon de numéro de BC (RG-VTE-10)** : le mécanisme existant pour la régularisation
   (`NumeroBonCommandeDoublonException`, case à cocher de confirmation) est répliqué à l'identique dans
   `CreerCommandeUseCase`/`CommandeController::nouveau()` — pas de nouvelle règle, réutilisation de l'exception
   et du message déjà définis.
4. **Style visuel** : classes et composants AdminLTE 4 (déjà vendorisé dans `assets/vendor/adminlte/`) — cartes
   (`card`), groupes de formulaire, `modal` Bootstrap (première utilisation dans le projet, le JS est déjà inclus
   dans `adminlte.min.js`).
5. **Pas de tests automatisés pour ce lot** — décision explicite, à documenter comme dette dans le rapport final
   plutôt que silencieusement omise.

## Architecture

### Backend — 3 nouveaux endpoints JSON, aucune nouvelle règle métier

Patron JSON de référence dans le projet : `MagasinController::liste()` (`src/Controller/MagasinController.php:18`),
seul exemple actuel de `JsonResponse` dans `src/Controller/`.

| Endpoint | Contrôleur | Détail |
|---|---|---|
| `GET /tiers/clients/recherche?q=` | `TiersController` (nouvelle action `rechercherClientsJson`) | Réutilise `ClientRepository` (méthode `rechercherParNom(string $q): list<Client>` à ajouter — QueryBuilder `LIKE :q%` ou `%q%`, limite 20). Retourne `[{idClient, nom}]`. Refuse `q` < 2 caractères (400, tableau vide de préférence à une erreur bruyante). |
| `GET /produits/recherche?q=` | `ProduitController` (nouvelle action `rechercherProduitsJson`) | Réutilise/étend `ProduitRepository::rechercherParReference()` existant + recherche libellé (`LIKE`), **filtré par `PerimetreMagasinResolver::pour($utilisateur)`** comme `listerVisiblesPar()` — jamais de produit hors périmètre dans les suggestions. Pour chaque résultat, résout le stock via `StockRepository::trouverParProduit($produit)?->getQuantiteEnStock() ?? 0`. Retourne `[{idProduit, reference, libelle, quantiteStock}]`. Refuse `q` < 3 caractères. |
| `POST /tiers/clients/nouveau-ajax` | `TiersController` (nouvelle action `creerClientAjax`) | CSRF (`tiers-client-ajax`), délègue à `CreerModifierClientUseCase` déjà existant (aucune duplication de règle — même validation, même gestion de `SimilariteDetecteeException`). Succès → 201 `{idClient, nom}`. Échec validation → 422 `{erreurs: [...]}`. |

Ces 3 actions sont de simples traducteurs HTTP↔JSON : aucune logique métier, conformes à CLAUDE.md règle 3.

### `CreerCommandeUseCase` — réplique RG-VTE-10

Ajout du même bloc que dans `RegulariserCommandeUseCase` : si le numéro de BC saisi existe déjà pour ce client et
que `confirmerMalgreDoublon` n'est pas vrai, lève `NumeroBonCommandeDoublonException` (déjà existante, réutilisée
telle quelle). `CreerCommandeCommande` gagne un champ `confirmerMalgreDoublon: bool = false`. Le contrôleur affiche
l'alerte et réaffiche le formulaire avec la case pré-cochable, même patron que `RegularisationController`.

### Frontend — Stimulus, debounce, sans dépendance externe

Deux contrôleurs Stimulus génériques (aucune librairie tierce — le projet n'a aucune dépendance JS de recherche à
ce jour, en ajouter une serait hors périmètre) :

- **`autocomplete_controller.js`** — générique, réutilisé pour client ET produit via des `data-` :
  `data-autocomplete-url-value`, `data-autocomplete-min-length-value` (2 ou 3), `data-autocomplete-debounce-value`
  (300ms par défaut). Affiche une liste de suggestions sous le champ (`<ul class="dropdown-menu show">`, patron
  Bootstrap déjà chargé par AdminLTE). Navigation clavier (flèches haut/bas, Entrée, Échap) pour l'accessibilité et
  la fluidité demandées. Émet un événement personnalisé `autocomplete:selection` avec le payload JSON de l'élément
  choisi, écouté par les contrôleurs spécifiques (voir ci-dessous).
- **`ligne_produit_controller.js`** — écoute `autocomplete:selection` du champ produit : ajoute une ligne au
  tableau (référence, libellé, stock en lecture seule, quantité éditable), empêche l'ajout d'un doublon (si le
  `idProduit` est déjà présent, sélectionne/surligne brièvement la ligne existante au lieu d'en ajouter une
  nouvelle — comportement demandé), gère la suppression de ligne, et l'avertissement visuel non bloquant si
  quantité > stock affiché (classe `is-warning` + message inline, pas de `alert()` bloquant).
- **`modal_client_controller.js`** — ouvre le modal Bootstrap, soumet le formulaire en `fetch()` vers
  `/tiers/clients/nouveau-ajax`, affiche les erreurs de validation inline dans le modal sans le fermer, et en cas
  de succès : ferme le modal, ajoute le client à la liste locale d'options connues de l'autocomplete, et déclenche
  la sélection automatique du champ client (même événement `autocomplete:selection` que pour une sélection
  normale — un seul chemin de code pour "client sélectionné", qu'il vienne de la recherche ou de la création).

Fluidité : aucun rechargement de page à aucune étape (recherche, ajout produit, ajout client) — tout est en
`fetch()`/DOM. Indicateur de chargement discret (spinner AdminLTE `spinner-border spinner-border-sm`) pendant la
requête réseau, annulation de la requête précédente si une nouvelle est déclenchée avant sa résolution
(`AbortController`) pour éviter l'affichage d'un résultat obsolète.

### Templates — factorisation, un seul balisage pour les 3 workflows

- `templates/vente/_champ_recherche_client.html.twig` : champ + bouton "Ajouter un client" + modal, paramétré par
  `name` (nom du champ hidden `id_client` à soumettre) et valeur initiale (mode modification).
- `templates/vente/_tableau_lignes_produits.html.twig` : champ de recherche produit + tableau dynamique, paramétré
  par `nomChamp` (préfixe `lignes[]`) et lignes initiales (mode modification/réaffichage après erreur — réutilise
  `lignesExistantes` déjà normalisé par le contrôleur, cf. session précédente).
- Les 3 formulaires (`commandes/formulaire.html.twig`, `vente-directe/formulaire.html.twig`,
  `livraison-sans-bc/formulaire.html.twig`) incluent ces deux partiels au lieu de dupliquer le balisage — seule la
  logique propre à chaque Cas (ex. numéro provisoire auto-généré en Cas 2/3, case "commun") reste dans le
  template appelant.
- Style : cartes AdminLTE (`<div class="card"><div class="card-header">...</div><div class="card-body">...</div>`)
  pour séparer visuellement "Informations générales" et "Produits", plutôt que le `<table>` nu actuel — répond à
  la demande d'interface "moderne, claire".

## Validation avant soumission (côté client, en complément du serveur)

Avant l'envoi du formulaire, JS bloque et affiche un message clair si : date absente, client non sélectionné
(un `id_client` vide malgré du texte tapé = pas de sélection valide), aucune ligne de produit, une ligne avec
quantité ≤ 0 ou non numérique. Le serveur reste la source de vérité finale (RG-VTE existantes,
`ClientObligatoireException`, `LigneRequiseException`, `QuantiteInvalideException` déjà en place) — le JS n'est
qu'un confort UX, jamais le seul rempart.

## Hors périmètre

- Aucune nouvelle règle métier, aucune colonne, aucun changement de permission.
- Pas de tests automatisés dans ce lot (décision explicite).
- La migration effective de Cas 2/Cas 3 vers les partiels communs est incluse dans ce lot (portée confirmée), mais
  sans changement de leurs règles métier propres (numéro provisoire, auto-régularisation Cas 3, etc.).
- Pas de librairie JS tierce de recherche (Select2, Choices.js...) — Stimulus + fetch natif uniquement, cohérent
  avec l'absence de dépendance JS de ce type dans le projet à ce jour.
