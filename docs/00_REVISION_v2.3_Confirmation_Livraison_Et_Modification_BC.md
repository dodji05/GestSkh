# RÉVISION 2.3 — CONFIRMATION DE LIVRAISON IMMÉDIATE ET MODIFICATION DU BC (CAS 1)

**Projet SKH** · 22/08/2026 · Complément à l'avenant v2

---

## 1. Décision — enchaîner sur la livraison, corriger une erreur, numéro facultatif

**Constat initial.** Le Cas 1 (UC-M4-01) s'arrêtait, une fois le BC enregistré, sur un simple retour au formulaire vide — l'alternative A1 (livraison différée) restait possible mais uniquement via un aller-retour par la liste des commandes non soldées. Aucune fonctionnalité de modification du BC n'existait. Le numéro de bon de commande était obligatoire.

**Décisions retenues, actées avec le porteur de projet :**
1. Après l'enregistrement du BC, un écran de confirmation propose d'enchaîner directement sur la préparation du BL (déjà préemplie), de revenir au formulaire vide, ou de modifier le BC qui vient d'être enregistré.
2. Un bon de commande (Cas 1) est désormais modifiable intégralement (client, date, numéro, lignes) tant qu'aucun bon de livraison n'y est associé. Simple mise à jour en place — une commande ne touche jamais le stock, aucun mécanisme de compensation n'est nécessaire.
3. Le numéro de bon de commande devient facultatif. Laissé vide (à la création comme à la modification), il est auto-généré au format `BC-{IDMagasin}-{année}-{mois}-{séquence}`, séquence remise à zéro chaque mois par magasin.

**Ce qui ne change pas.** Les règles RG-VTE-01/02/04 (client obligatoire, quantité > 0, cohérence produit/magasin), le mécanisme de préparation/validation du BL (`bon_livraison_preparer`), et tous les autres cas de vente (Cas 2/3).

---

## 2. Documents et code mis à jour

| Fichier | Modification |
|---|---|
| **05 — SFD** (`docs/Lot2/05_SFD_Specifications_Fonctionnelles.md`) | UC-M4-01 étape 3 enrichie (question de confirmation, numéro facultatif) ; nouveau UC-M4-01bis (modification) |
| **07 — Matrice des règles** | Nouvelle règle : BC modifiable tant qu'aucun BL n'existe |
| **02 — Dictionnaire** | `NuméroBonCommande` : format d'auto-génération du Cas 1 documenté |
| **`src/Domain/Service/GenerateurNumeroBonCommandeCas1.php`** | Nouveau service, numérotation auto du Cas 1 |
| **`src/Infrastructure/Repository/CommandeRepository.php`** | `compterPourMagasinEtMois()` |
| **`src/Application/Command/CreerCommandeCommande.php`** | `numeroBonCommande` devient facultatif |
| **`src/Application/UseCase/CreerCommandeUseCase.php`** | Auto-génération si numéro vide |
| **`src/Domain/Exception/CommandeDejaLivreeException.php`** | Nouveau garde-fou de modification |
| **`src/Application/Command/ModifierCommandeCommande.php`**, **`src/Application/Result/ModifierCommandeResultat.php`** | Nouveaux DTO/résultat |
| **`src/Application/UseCase/ModifierCommandeUseCase.php`** | Nouveau use case |
| **`src/Controller/Vente/CommandeController.php`** | Redirection de succès changée (`commande_confirmation`) ; nouvelles actions `confirmation()`/`modifier()` |
| **`templates/vente/commandes/confirmation.html.twig`** | Nouveau |
| **`templates/vente/commandes/formulaire.html.twig`** | Réutilisé pour la modification (préremplissage), numéro non obligatoire |

---

## 3. Questions ouvertes

Aucune nouvelle question ouverte par cette révision. Ne bloque pas la suite du développement.
