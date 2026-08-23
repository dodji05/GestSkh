# Spec — Liste de gestion des bons de commande (Cas 1/Cas 2) + suppression (RG-VTE-12)

## Contexte

Le seul écran listant des bons de commande aujourd'hui est `commande_livrables` (`/commandes/livrables`),
restreint aux commandes non soldées de type `ALC` et sans aucune action autre que « Préparer le BL ». Il n'existe
aucun écran de gestion listant l'ensemble des BC avec les actions du quotidien (voir, modifier, générer le BL,
régulariser, supprimer). La suppression d'un BC n'est par ailleurs pas implémentée du tout : `Permission::SUPPRIMER_COMMANDE_SANS_BL`
existe depuis M1 mais n'a jamais eu de consommateur, et `RG-VTE-12` (matrice des règles, ligne 47) n'a jamais été
codée.

## Décisions de conception validées

1. **Périmètre** : la liste couvre les BC de type `ALC` (Cas 1) et `SBC` (Cas 2) — pas `VD` (Cas 3), déjà soldé et
   auto-régularisé à la création, sans action utile sur cet écran.
2. **Actions par ligne**, déterminées par type + état de livraison/régularisation :

   | Type | État | Générer le BL | Voir détails | Modifier | Régulariser | Supprimer |
   |---|---|---|---|---|---|---|
   | ALC | `ENREGISTREE` | ✅ | ✅ | ✅ | — | ✅ si 0 BL rattaché |
   | ALC | `PARTIELLEMENT_LIVREE` | ✅ | ✅ | — | — | ✅ si 0 BL rattaché (cas limite, cohérence) |
   | ALC | `TOTALEMENT_LIVREE` | — | ✅ | — | — | ✅ si 0 BL rattaché (cas limite, cohérence) |
   | SBC | en attente de régularisation | — | ✅ | — | ✅ | ✅ si 0 BL rattaché (n'arrive jamais en pratique) |
   | SBC | régularisé | — | ✅ | — | — | ✅ si 0 BL rattaché (idem) |

   Un ALC peut être livré plusieurs fois (Σ livré ≤ Σ commandé par produit, CLAUDE.md) : « Générer le BL » reste
   visible tant que l'état n'est pas `TOTALEMENT_LIVREE`, pas seulement à l'état initial.

   Correctif (revue finale N-4) : la version précédente de ce tableau regroupait à tort `ENREGISTREE` et
   `PARTIELLEMENT_LIVREE` sur une seule ligne avec « Modifier ✅ ». En réalité, `ModifierCommandeUseCase` lève
   `CommandeDejaLivreeException` dès qu'au moins un BL est associé à la commande — « Modifier » n'est donc
   possible QUE si l'état est `ENREGISTREE` (aucun BL du tout), jamais en `PARTIELLEMENT_LIVREE`. Le template
   (`liste-gestion.html.twig`) applique déjà correctement cette restriction (`etatLivraison == 'ENREGISTREE'`) ;
   seul ce document était en tort.
3. **« Voir détails »** réutilise l'écran déjà existant `vente_recherche_detail` (`RechercheVenteController`,
   lecture seule, UC-M4-08) — aucun nouvel écran de détail n'est créé.
4. **« Modifier »** réutilise `commande_modifier` déjà existant (restreint côté serveur aux BC `ALC`, contrôle déjà
   en place dans `ModifierCommandeUseCase`/`CommandeController::modifier()`).
5. **« Régulariser »** réutilise `regularisation_formulaire` déjà existant.
6. **« Générer le BL »** réutilise `bon_livraison_preparer` déjà existant.
7. **Chaque bouton est masqué côté vue** si l'utilisateur n'a pas la permission de l'action cible
   (`is_granted()` en Twig), mais l'application réelle de chaque règle reste entièrement côté serveur sur la
   route ciblée — pour 3 des 4/5 actions, cette application serveur existe déjà. Seule la suppression est
   nouvelle.
8. **Suppression (RG-VTE-12, nouvelle fonctionnalité)** :
   - Nouvelle route `POST /commandes/{id}/supprimer`, permission `Permission::SUPPRIMER_COMMANDE_SANS_BL`
     (Secrétaire+Admin), CSRF, cloisonnement par magasin (404 hors périmètre — même patron que
     `confirmation()`/`modifier()`).
   - Nouveau `SupprimerCommandeUseCase` (patron `SupprimerProduitUseCase`) : compte les BL rattachés via une
     nouvelle méthode `BonLivraisonRepository::compterPourCommande(Commande $commande): int` (retourne un
     **nombre**, pas un booléen — un ALC peut avoir plusieurs BL) ; si `> 0`, refuse avec le message EXACT de la
     matrice (RG-VTE-12) : *« Ce bon de commande a {n} livraison(s). Annulez-les d'abord. »* — nouvelle exception
     dédiée `CommandeADesLivraisonsException` (patron `CommandeDejaLivreeException`/`NumeroBonCommandeDoublonException`
     déjà existants), aucune écriture si refusé.
   - Si autorisé : snapshot intégral (en-tête + lignes) dans `AuditLog` (RG-AUD-04, `Action::SUPPRESSION`), PUIS
     suppression physique de la `Commande` (cascade base sur `LigneCde`, déjà en place).
   - Correctif (revue finale N-3) : le code utilise en réalité `wrapInTransaction()` — pas le patron manuel
     `beginTransaction`/`commit`/`rollBack` des autres use cases de ce module (`CreerCommandeUseCase`/
     `ModifierCommandeUseCase`) — même patron que `SupprimerProduitUseCase`. C'est correct : ce use case n'a
     jamais besoin de réafficher un formulaire dans la même requête après un refus (le contrôleur se contente
     d'un flash + redirection, comme `ProduitController::supprimer()`), contrairement aux use cases de
     création/modification qui doivent pouvoir renvoyer une erreur métier à réafficher dans le formulaire déjà
     soumis.
9. **Nouvelle liste** : `CommandeRepository::listerToutesVisiblesPar(PerimetreMagasin $perimetre, array $typesInclus = ['ALC', 'SBC']): array` —
   même patron de cloisonnement que `listerNonSolderesVisiblesPar()`/`listerEnAttenteDeRegularisationVisiblesPar()`.
   Route `GET /commandes` (nom `commande_liste`), permission `Permission::CONSULTER_DOCUMENTS_VENTE` (les 3
   rôles).
10. **Colonnes de la liste** : n° de BC, date, client, magasin, type (ALC/SBC), état de livraison
    (`EtatCommandeCalculateur::etatLivraison()` déjà existant : `ENREGISTREE`/`PARTIELLEMENT_LIVREE`/`TOTALEMENT_LIVREE`),
    puis les actions du tableau ci-dessus. Pour un SBC, l'état affiché est plutôt son état de régularisation
    (`estEnAttenteDeRegularisation()` déjà existant) — les deux axes (livraison/régularisation) sont déjà décrits
    séparément dans `docs/Lot1/03_Etats_Documents.md` §1.1 et déjà utilisés tels quels par `RechercheVenteController`.

## 11. Écran de régularisation existant (`/regularisation`) — complété, pas recréé

`RegularisationController::liste()` (route `regularisation_liste`) existe déjà et couvre exactement le besoin
« SBC en attente de régularisation, pas de modification, un bouton pour régulariser » — mais :
- Il n'a **aucune entrée dans le menu de navigation** (`templates/_navigation.html.twig`) : ajouter un lien
  (permission `Permission::REGULARISER_COMMANDE`, même patron `is_granted()` que les autres entrées).
- Son template (`templates/vente/regularisation/liste.html.twig`) n'a pas de lien « Voir détails » par ligne :
  ajouter un lien vers `vente_recherche_detail` (déjà existant, réutilisé), à côté du bouton « Régulariser ».

Aucun nouveau contrôleur ni nouvelle règle métier pour ce point — uniquement un lien de navigation + un lien de
détail ajoutés à de l'existant.

## Hors périmètre

- Aucun changement aux règles métier existantes de modification/génération de BL/régularisation — uniquement de
  nouveaux points d'entrée (liens) vers des écrans déjà existants.
- Pas de pagination avancée ni de filtres de recherche sur ce nouvel écran (l'écran de recherche avancée
  `vente_recherche_liste` existe déjà pour ce besoin) — une liste simple, comme `commande_livrables`.
- Pas de tests automatisés à écrire par défaut pour ce lot, sauf le chemin métier nouveau (suppression RG-VTE-12)
  qui doit être couvert par un test d'intégration minimal (refus si BL rattaché, succès sinon + audit), cohérent
  avec la pratique déjà établie sur ce projet pour toute nouvelle règle métier serveur.
