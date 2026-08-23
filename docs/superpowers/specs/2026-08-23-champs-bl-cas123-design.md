# Spec — Champs facture/proforma/livraison + stock + client visible sur les 3 formulaires de BL

## Contexte

Les 3 écrans de saisie/validation d'un bon de livraison (Cas 1 `preparer.html.twig`, Cas 2
`livraison-sans-bc/formulaire.html.twig`, Cas 3 `vente-directe/formulaire.html.twig`) n'exposent aujourd'hui ni
numéro de facture, ni numéro proforma, ni date de livraison saisissable (`BonLivraison.DateLivraison` existe déjà
mais est toujours renseignée avec la date système du moment de la validation, jamais une saisie utilisateur). Le
Cas 1 n'affiche pas le stock disponible (contrairement aux Cas 2/3, déjà équipés depuis le lot précédent) et
pré-remplit encore la quantité à livrer avec le restant à livrer.

## Décisions de conception validées

1. **`NumProforma`** : colonne absente de la table legacy figée `BonLivraison` (Dictionnaire A.3, une des 15
   tables existantes non modifiables). **Exception explicitement validée par le porteur de projet** (2026-08-23,
   distincte de l'exception `user.IDMagasin` qui portait sur une table CIBLE Symfony, pas legacy) : ajout d'une
   migration Doctrine `ALTER TABLE BonLivraison ADD NumProforma VARCHAR(50) NULL`. L'application WinDev ne remplira
   jamais cette colonne (NULL de son côté) — aucun impact sur son fonctionnement existant. À documenter dans une
   nouvelle révision `docs/00_REVISION_v2.4_Champs_Facture_Proforma_Livraison.md`, sur le modèle de la révision
   v1 déjà écrite pour `user.IDMagasin`.
2. **3 champs ajoutés aux 3 formulaires**, tous facultatifs sauf mention contraire :
   - **N° de facture** (`numFacture`) : facultatif, les 3 Cas.
   - **N° proforma** (`numProforma`) : facultatif, **Cas 1 et 2 uniquement** — absent du formulaire et du DTO du
     Cas 3 (`ValiderVenteDirecteCommande` ne reçoit pas ce champ).
   - **Date de livraison** (`dateLivraison`) : remplace la valeur système actuelle (`$maintenant`, codée en dur
     dans les 3 use cases) par une vraie saisie `<input type="date">`, avec la date du jour proposée par défaut.
     Contrainte de forme `Assert\NotBlank` (même décision que `dateCommande` sur `CreerCommandeCommande`) — un
     champ vide n'a pas de sens fonctionnel pour une date de livraison.
3. **Stock affiché dans le tableau du Cas 1** (`preparer.html.twig`) : nouvelle colonne « Quantité en stock »,
   entre « Libellé » et « Quantité commandée », peuplée via `StockRepository::trouverQuantitesParProduits()`
   (méthode batch déjà existante, réutilisée telle quelle — pas de nouvelle requête N+1).
4. **Quantité à livrer non pré-remplie (Cas 1 uniquement)** : retrait de `value="{{ ligne.restantALivrer }}"` sur
   l'`<input type="number">` — le `max="{{ ligne.restantALivrer }}"` est conservé (garde-fou de saisie côté
   client, la vraie limite reste appliquée côté serveur par RG-VTE-20/21). Les Cas 2/3 sont déjà vides par
   construction (lignes ajoutées dynamiquement via la recherche produit, aucun changement nécessaire).
5. **Client bien visible** :
   - Cas 1 : le nom du client (déjà affiché en texte simple au-dessus du tableau) est mis en évidence dans un
     encart visuel (`card`/`alert-info`), sans changement de donnée affichée.
   - Cas 2/3 : après sélection via la recherche dynamique déjà existante, le nom du client sélectionné est
     répété dans un encart visuel similaire sous le champ de recherche — aucune modification de l'endpoint de
     recherche existant (`GET /api/vente/clients/recherche`, qui renvoie déjà `nom` ; pas d'ajout de téléphone/email
     pour rester dans le périmètre demandé).
6. **DTOs et use cases** :
   - `ValiderBonLivraisonCommande` (Cas 1), `ValiderLivraisonSansBonCommandeCommande` (Cas 2) : + `numFacture`,
     `numProforma`, `dateLivraison`.
   - `ValiderVenteDirecteCommande` (Cas 3) : + `numFacture`, `dateLivraison` (PAS `numProforma`).
   - Les 3 use cases (`ValiderBonLivraisonUseCase`, `ValiderVenteDirecteUseCase`,
     `ValiderLivraisonSansBonCommandeUseCase`) remplacent `$bonLivraison->setDateLivraison($maintenant)` par
     `$bonLivraison->setDateLivraison($donnees->dateLivraison)`, et ajoutent
     `$bonLivraison->setNumFacture($donnees->numFacture)` / `->setNumProforma($donnees->numProforma)` (ce dernier
     absent pour le Cas 3, entité passe `null` implicitement — colonne nullable).
7. **Entité `BonLivraison`** : + propriété `numProforma` (colonne `NumProforma`, `string|null`, longueur 50) +
   getter/setter, même patron que `numFacture` déjà présent.

## Hors périmètre

- Aucun changement aux règles métier de calcul de stock, de mouvement, ou de génération de numéro de BC — ce lot
  ajoute uniquement des champs de saisie et d'affichage.
- L'endpoint de recherche client n'est pas enrichi (téléphone/email) — seul le nom, déjà disponible, est mis en
  avant visuellement.
- Pas de champ « N° proforma » sur le Cas 3, conformément à la demande explicite.
- Pas de tests automatisés par défaut pour l'UI (cohérent avec la pratique déjà établie sur ce projet), sauf la
  migration Doctrine elle-même et le changement de comportement serveur (DateLivraison désormais réellement
  saisie) — à couvrir par une mise à jour minimale des tests d'intégration existants qui valident déjà un bon de
  livraison de bout en bout pour chacun des 3 Cas (ils doivent continuer de passer avec le nouveau champ
  obligatoire `date_livraison`).
