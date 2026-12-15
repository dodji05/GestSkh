# Menu « BL sans facture » — design court

Date : 2026-12-02 · Taille : petit changement (lecture seule, aucune règle métier).

## Intention
Donner aux utilisateurs une liste des bons de livraison pour lesquels il reste à saisir le numéro de facture, avec un formulaire multicritère (période, client, produit).

## Définition de « sans facture » (décision du porteur de projet)
Un BL est listé si `NumFacture` est vide (NULL ou chaîne vide/blanche, cf. `BonLivraison::aNumFacture()`). Le n° de proforma (`NumFactureProfomat`) est ignoré : un BL qui porte un n° de proforma mais pas de n° de facture **apparaît**.

## Goals
- Nouvelle route `GET /bons-livraison/sans-facture` + entrée de menu « BL sans facture » (sous « Bons de livraison », permission `CONSULTER_DOCUMENTS_VENTE`).
- Filtres combinables, tous optionnels : période (livré du / au), client, produit (référence ou libellé).
- Mêmes colonnes et actions que `bon_livraison_liste` (voir, renseigner la facture, modifier, supprimer selon permissions).
- Pagination numérotée, total correct.

## Non-goals / anti-goals
- Aucune modification de schéma, aucune écriture, aucun appel à `GestionnaireStock`.
- Ne pas modifier le comportement de la liste « Bons de livraison » existante.
- Ne pas dupliquer la logique de cloisonnement par magasin.

## Approches
1. **Nouvelle route + filtre « sans facture » dans `BonLivraisonRepository` (retenue)** : paramètres optionnels (client, produit, sans facture) ajoutés aux méthodes de liste/comptage existantes ; filtre SQL, donc pagination exacte, cloisonnement réutilisé.
2. Filtre « sans facture » en PHP après chargement : rejetée, fausse la pagination.
3. Ajouter une case à cocher sur la liste existante : rejetée, le porteur veut un menu dédié.

## Design
- Contrôleur : méthode dans `BonLivraisonController` qui lit les filtres (`date_debut`, `date_fin`, `client`, `produit`, `page`), résout le périmètre magasin, appelle le repository, rend `vente/bons-livraison/sans-facture.html.twig`.
- Repository : `listerTousVisiblesPar` / `compterVisiblesPar` reçoivent `?Client $client`, `?string $produit`, `bool $sansFacture`. Filtre produit par `EXISTS` sur `LigneBL` → `Produit` (référence/libellé LIKE) pour éviter les doublons de lignes.
- Vue : champ client = `_champ_recherche_client.html.twig` ; produit = champ texte simple ; gabarit `.skh-filtre-compact`.
- Tests d'intégration : exclusion des BL avec facture ; inclusion des BL avec proforma seule ; chaque filtre seul et combiné ; cloisonnement magasin ; pagination.

## À la discrétion du builder
Libellé exact du menu, position dans le menu, ordre des colonnes (identique à la liste existante par défaut).
