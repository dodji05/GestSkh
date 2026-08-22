# MATRICE DES RÈGLES MÉTIER
**Projet SKH — Réécriture WinDev → Symfony 8** · Version 1.0 — Lot 2 · Statut : Soumis à validation

**Identification :** `RG-{MODULE}-{n°}` · **Priorité :** ⛔ Bloquante (refus de l'opération) · ⚠️ Alerte (avertit, n'empêche pas) · ℹ️ Informative (comportement automatique)

Modules : STK (stock/mouvements) · VTE (ventes) · APP (approvisionnements) · INV (inventaires) · REF (référentiels) · AUD (audit) · SEC (sécurité/accès) · TRX (transactions).

---

## 1. RÈGLES FONDAMENTALES DU STOCK (STK)

| ID | Description | Prio | Préconditions | Traitement | Résultat attendu | Message d'erreur |
|---|---|---|---|---|---|---|
| RG-STK-01 | Le stock n'augmente que par approvisionnement, annulation de livraison, ajustement positif ou initialisation | ⛔ | — | Aucun autre chemin de code ne peut incrémenter QtéEnStock | Stock cohérent avec les mouvements | — (invariant technique) |
| RG-STK-02 | Le stock ne diminue que par livraison, annulation d'approvisionnement ou ajustement négatif | ⛔ | — | Idem | Idem | — |
| RG-STK-03 | Une commande ne modifie jamais le stock | ⛔ | — | Aucun mouvement n'a Commande pour document source | Aucun mouvement généré | — |
| RG-STK-04 | Une régularisation ne modifie jamais le stock | ⛔ | BC en attente | Mise à jour de Commande uniquement | Aucun mouvement généré | — |
| RG-STK-05 | Le stock ne peut jamais devenir négatif | ⛔ | Mouvement de sortie | Vérifier QtéEnStock ≥ quantité demandée **avant** écriture | Opération refusée si insuffisant | « Stock insuffisant pour {référence} : disponible {n}, demandé {m}. » |
| RG-STK-06 | Toute quantité de mouvement est un entier strictement positif ; le sens porte la direction | ⛔ | — | CHECK Quantité > 0 + Sens ∈ {E,S} | Aucun mouvement à quantité nulle ou négative | « La quantité doit être supérieure à zéro. » |
| RG-STK-07 | StockAprès = StockAvant ± Quantité selon le sens | ⛔ | — | Calcul systématique, jamais saisi | Arithmétique vérifiable a posteriori | — |
| RG-STK-08 | Pour un produit, StockAvant = StockAprès du mouvement précédent (chaîne continue) | ⛔ | — | Verrou pessimiste sur la ligne Stock, écriture sérialisée | Chaîne ininterrompue | — |
| RG-STK-09 | QtéEnStock est toujours égal au StockAprès du dernier mouvement du produit | ⛔ | — | Mise à jour dans la même transaction que le mouvement | Cohérence permanente | — |
| RG-STK-10 | Aucun mouvement n'est modifié ni supprimé | ⛔ | — | Pas de setter, pas de méthode de suppression ; privilèges SQL INSERT/SELECT | Immuabilité garantie | — |
| RG-STK-11 | Toute correction d'un mouvement se fait par un mouvement de compensation le référençant | ⛔ | Mouvement erroné identifié, droit administrateur | Création d'un mouvement inverse, IDMouvementCompense renseigné, commentaire obligatoire | Contre-passation tracée | « Un commentaire est obligatoire pour une compensation. » |
| RG-STK-12 | Le magasin d'un mouvement est celui du **produit**, jamais celui de l'en-tête du document | ⛔ | — | IDMagasin := Produit.IDMagasin | Documents `commun` correctement ventilés | — |
| RG-STK-13 | Un document validé possède toujours ses mouvements, et réciproquement | ⛔ | — | Même transaction, tout ou rien | Aucun document orphelin, aucun mouvement orphelin | — |
| RG-STK-14 | La ligne Stock est créée automatiquement (à 0) au premier mouvement d'un produit qui n'en a pas | ℹ️ | Produit sans ligne Stock | Création avant verrouillage | Comble la dette historique | — |
| RG-STK-15 | Le contrôle de cohérence ne corrige jamais automatiquement : il signale | ℹ️ | Exécution planifiée | Comparaison chaîne / somme / solde | Rapport d'écarts | — |

---

## 2. VENTES — BON DE COMMANDE (VTE)

| ID | Description | Prio | Préconditions | Traitement | Résultat attendu | Message d'erreur |
|---|---|---|---|---|---|---|
| RG-VTE-01 | Un BC comporte un client et au moins une ligne | ⛔ | Création | Contrôle de saisie | BC valide | « Veuillez sélectionner un client. » / « Le bon de commande doit comporter au moins une ligne. » |
| RG-VTE-02 | La quantité commandée est un entier > 0 | ⛔ | Saisie de ligne | Contrôle | — | « La quantité commandée doit être supérieure à zéro. » |
| RG-VTE-03 | Le type de commande est déterminé par le menu d'entrée, jamais saisi librement | ℹ️ | — | **VD → Cas 3 ; SBC → Cas 2 ; ALC → Cas 1. `SLC` n'est plus jamais écrit** (valeur historique morte) | Cohérence type ↔ workflow | — |
| RG-VTE-04 | Un BC ne contient que des produits d'un seul magasin, sauf s'il est marqué `commun` | ⛔ | Ajout de ligne | Vérifier Produit.IDMagasin vs magasin du document | Document homogène ou marqué mixte | « Ce produit appartient au magasin {X}. Cochez “document commun” pour mélanger les magasins. » |
| RG-VTE-05 | Un BC créé automatiquement (Cas 2/3) reprend les lignes du BL à l'identique | ℹ️ | Cas 2 ou 3 | Recopie produit/référence/libellé/quantité | Cohérence BC ↔ BL | — |
| RG-VTE-06 | Cas 3 (VD) : le BC auto-généré est **régularisé immédiatement** | ℹ️ | Cas 3 | EstRegularise=1, EstCompleted=1, DateDeRegularisation = date du jour | N'apparaît pas dans les régularisations en attente | — |
| RG-VTE-07 | Cas 2 (SBC) : le BC auto-généré reste **en attente de régularisation** avec un numéro provisoire | ℹ️ | Cas 2 | Numéro `BC-{date}-BL-{numBL}`, EstRegularise=0 | Apparaît dans la liste à régulariser | — |
| RG-VTE-08 | La régularisation consiste à saisir le véritable numéro de BC du client | ⛔ | BC en attente | Mise à jour NuméroBonCommande + DateDeRegularisation + flags | BC régularisé, stock inchangé | « Le numéro de bon de commande est obligatoire. » |
| RG-VTE-09 | Un BC déjà régularisé ne peut pas être régularisé à nouveau | ⛔ | — | Contrôle de l'état | Action indisponible | « Ce bon de commande a déjà été régularisé le {date}. » |
| RG-VTE-10 | Un numéro de BC déjà utilisé pour le même client déclenche une alerte | ⚠️ | Régularisation ou saisie | Recherche du doublon | Confirmation demandée, non bloquante | « Ce numéro existe déjà pour ce client. Continuer ? » |
| RG-VTE-11 | La quantité commandée ne peut pas être réduite en dessous du cumul déjà livré | ⛔ | Modification d'un BC livré | Comparaison par (commande, produit) | Modification refusée | « {n} unité(s) de {référence} déjà livrée(s) : la quantité ne peut pas être inférieure. » |
| RG-VTE-12 | Un BC ayant un BL validé ne peut pas être supprimé | ⛔ | Suppression | Vérifier l'existence de BL rattachés | Suppression refusée | « Ce bon de commande a {n} livraison(s). Annulez-les d'abord. » |

---

## 3. VENTES — BON DE LIVRAISON (VTE)

| ID | Description | Prio | Préconditions | Traitement | Résultat attendu | Message d'erreur |
|---|---|---|---|---|---|---|
| RG-VTE-20 | Le cumul livré ne dépasse jamais la quantité commandée, par couple (commande, produit) | ⛔ | Validation d'un BL rattaché à un BC | Σ livré (tous BL) + quantité en cours ≤ Σ commandé | Livraison refusée si dépassement | « {référence} : {n} déjà livré(s) sur {m} commandé(s). Vous ne pouvez pas livrer plus de {reste}. » |
| RG-VTE-21 | La validation d'un BL exige un stock suffisant pour chaque ligne | ⛔ | Validation | Contrôle produit par produit avant écriture (voir RG-STK-05) | Livraison refusée si insuffisant | « Stock insuffisant pour {référence} : disponible {n}, demandé {m}. » |
| RG-VTE-22 | Le n° de bon de livraison est unique | ⛔ | Création | Contrainte UNIQUE + contrôle applicatif | — | « Ce numéro de bon de livraison existe déjà. » |
| RG-VTE-23 | Une commande peut être livrée en plusieurs fois | ℹ️ | BC partiellement livré | Génération d'un nouveau BL prérempli avec le restant à livrer | Livraisons successives possibles | — |
| RG-VTE-24 | Le BL prérempli propose par défaut le restant à livrer | ℹ️ | Cas 1 | Quantité proposée = commandé − déjà livré | Saisie facilitée | — |
| RG-VTE-25 | Une ligne de BL à quantité nulle n'est pas enregistrée | ℹ️ | Validation | Filtrage des lignes à 0 | Aucun mouvement inutile | — |
| RG-VTE-26 | La validation d'un BL génère un mouvement de sortie par ligne, dans la même transaction | ⛔ | Validation | Document + mouvements + stock + audit | Atomicité | — |
| RG-VTE-27 | `RefBonLivraison` de la commande porte le numéro du **dernier** BL émis | ℹ️ | Validation d'un BL | Mise à jour du champ | Redondance maintenue correctement | — |
| RG-VTE-28 | Le n° de facture est une référence externe : jamais généré, toujours reporté | ℹ️ | — | Saisie libre ; report en cas de recréation | Lien externe préservé | — |
| RG-VTE-29 | La modification d'un BL validé suit obligatoirement le mécanisme en 5 étapes | ⛔ | **Créateur du BL ou administrateur** | ① snapshot ② restockage ③ suppression ④ recréation ⑤ déstockage — une transaction | Stock juste, histoire complète | — |
| RG-VTE-30 | Le n° de BL est réutilisé lors de la recréation | ℹ️ | Modification | Report du numéro | Continuité documentaire | — |
| RG-VTE-31 | Les contrôles de cumul et de stock s'appliquent aux nouvelles quantités lors d'une modification | ⛔ | Modification | RG-VTE-20 et RG-VTE-21 rejouées | Cohérence préservée | idem |
| RG-VTE-32 | L'annulation d'un BL restocke intégralement les quantités livrées | ⛔ | Annulation | Mouvements d'annulation puis suppression | Stock restitué, commande réouverte | — |
| RG-VTE-33 | Toute suppression physique de BL est précédée de son snapshot d'audit dans la même transaction | ⛔ | Suppression | AuditLog avant DELETE | Reconstitution possible | — |
| RG-VTE-34 | Un bon de commande (Cas 1, `ALC`) est modifiable intégralement tant qu'aucun bon de livraison n'y est associé, ni s'il n'est pas de type `ALC` | ⛔ | `EtatCommandeCalculateur::etatLivraison() === 'ENREGISTREE'` et `type === 'ALC'` | Refus levé par `ModifierCommandeUseCase` avant toute écriture | Refus, rien n'est écrit | « Cette commande a déjà été livrée, elle ne peut plus être modifiée. » |

---

## 4. APPROVISIONNEMENTS (APP)

| ID | Description | Prio | Préconditions | Traitement | Résultat attendu | Message d'erreur |
|---|---|---|---|---|---|---|
| RG-APP-01 | Une entrée comporte un fournisseur, un magasin, une date et au moins une ligne | ⛔ | Création | Contrôle de saisie | Entrée valide | « Fournisseur, magasin et date sont obligatoires. » |
| RG-APP-02 | Le magasin est **obligatoirement renseigné** (fin de la pratique historique IDMagasin = 0) | ⛔ | Création | Contrôle | Stock par magasin exploitable | « Veuillez sélectionner un magasin. » |
| RG-APP-03 | La référence de livraison est unique | ⛔ | Création | Contrainte UNIQUE | — | « Cette référence de livraison existe déjà. » |
| RG-APP-04 | La quantité reçue est un entier > 0 (quantités négatives proscrites) | ⛔ | Saisie de ligne | Contrôle | Fin du détournement « retour » | « La quantité reçue doit être supérieure à zéro. » |
| RG-APP-05 | Les produits d'une entrée appartiennent au magasin sélectionné | ⛔ | Ajout de ligne | Vérification | Cohérence dépôt | « Ce produit appartient au magasin {X}. » |
| RG-APP-06 | La validation génère un mouvement d'entrée par ligne, dans la même transaction | ⛔ | Validation | Document + mouvements + stock + audit | Atomicité | — |
| RG-APP-07 | L'annulation d'une entrée est refusée si elle rendrait un stock négatif | ⛔ | Annulation | Simulation du restockage inverse | Refus explicite | « Impossible d'annuler : {référence} n'a plus que {n} en stock sur {m} à retirer. Utilisez une compensation. » |

---

## 5. INVENTAIRES (INV)

| ID | Description | Prio | Préconditions | Traitement | Résultat attendu | Message d'erreur |
|---|---|---|---|---|---|---|
| RG-INV-01 | Un inventaire porte sur un seul magasin | ⛔ | Création | Sélection unique | Périmètre clair | — |
| RG-INV-02 | Un seul inventaire en cours par magasin | ⛔ | Création | Vérifier l'absence d'inventaire EN_COURS | Création refusée | « Un inventaire est déjà en cours pour ce magasin ({numéro}). » |
| RG-INV-03 | Un produit ne figure qu'une fois dans un inventaire | ⛔ | Ajout de ligne | Contrôle d'unicité | — | « Ce produit figure déjà dans l'inventaire. » |
| RG-INV-04 | Seuls les produits du magasin inventorié peuvent être ajoutés | ⛔ | Ajout de ligne | Vérification | Cohérence | « Ce produit appartient au magasin {X}. » |
| RG-INV-05 | La quantité comptée est un entier ≥ 0 | ⛔ | Saisie | Contrôle | Le zéro est une valeur valide | « La quantité comptée ne peut pas être négative. » |
| RG-INV-06 | La quantité théorique est **recalculée à l'instant de la validation** | ⛔ | Validation | Relecture de QtéEnStock sous verrou | Écart juste malgré les ventes pendant le comptage | — |
| RG-INV-07 | Toute ligne en écart exige un commentaire | ⛔ | Validation | Contrôle ligne à ligne | Validation refusée sinon | « Ligne {référence} : un commentaire est obligatoire pour justifier l'écart de {n}. » |
| RG-INV-08 | Les lignes non comptées sont ignorées à la validation | ℹ️ | Validation | Filtrage QtéComptée NULL | Aucun ajustement indu | — |
| RG-INV-09 | La validation génère un ajustement par ligne en écart et aligne QtéEnStock sur la quantité comptée | ⛔ | Validation | Mouvements + mise à jour, une transaction | Stock aligné sur le physique | — |
| RG-INV-10 | Un inventaire validé est immuable | ⛔ | — | Aucune transition sortante | Correction par nouvel inventaire ou compensation | « Un inventaire validé ne peut pas être modifié. » |
| RG-INV-11 | Un inventaire en cours peut être annulé sans impact stock | ℹ️ | Statut EN_COURS | Passage à ANNULE | Lignes conservées pour trace | — |
| RG-INV-12 | La validation exige un droit spécifique | ⛔ | — | Contrôle de permission | — | « Vous n'êtes pas autorisé à valider un inventaire. » |

---

## 6. RÉFÉRENTIELS (REF)

| ID | Description | Prio | Préconditions | Traitement | Résultat attendu | Message d'erreur |
|---|---|---|---|---|---|---|
| RG-REF-01 | La référence produit est unique et limitée à 20 caractères | ⛔ | Création | Contrainte + contrôle | — | « Cette référence existe déjà. » / « La référence ne peut pas dépasser 20 caractères. » |
| RG-REF-02 | Le libellé produit est limité à 40 caractères | ⚠️ | Saisie | Alerte de troncature avant enregistrement | Utilisateur informé de la limite de structure | « Le libellé sera tronqué à 40 caractères. » |
| RG-REF-03 | Tout produit appartient à un magasin (obligatoire) | ⛔ | Création | Contrôle | Stock par magasin exploitable | « Veuillez sélectionner le magasin du produit. » |
| RG-REF-04 | Le magasin d'un produit ne peut plus être modifié dès qu'il existe un mouvement sur ce produit | ⛔ | Modification | Vérifier l'existence de mouvements | Modification refusée | « Ce produit a un historique de mouvements : son magasin ne peut plus être modifié. » |
| RG-REF-05 | La création d'un produit crée sa ligne de stock à zéro | ℹ️ | Création | Insertion automatique | Cohérence Stock/Produit | — |
| RG-REF-06 | Un produit référencé par un document ou un mouvement ne peut pas être supprimé | ⛔ | Suppression | Recherche des références | Suppression refusée (protège du CASCADE destructeur) | « Ce produit est utilisé dans {n} document(s) : suppression impossible. » |
| RG-REF-07 | Une alerte de similarité est proposée avant création d'un client ou d'un fournisseur | ⚠️ | Création | Recherche par nom | Confirmation demandée | « Un tiers au nom similaire existe déjà : {nom}. Créer quand même ? » |
| RG-REF-08 | Le transfert d'un produit consiste à **changer `Produit.IDMagasin`** ; la fiche et son stock suivent le produit | ℹ️ | Droit habilité | Mise à jour du rattachement | Produit rattaché au nouveau magasin | — |
| RG-REF-09 | Un transfert de produit **ne génère aucun mouvement de stock** : rien n'entre, rien ne sort | ℹ️ | Transfert | `QtéEnStock` inchangé ; chaîne du produit intacte | Simplicité assumée | — |
| RG-REF-10 | Le transfert est tracé **par l'audit** : ancien et nouveau magasin, motif « Transfert de produit » | ⛔ | Transfert | Écriture `AuditLog` | Opération reconstituable | — |
| RG-REF-10b | Les mouvements antérieurs conservent leur magasin d'origine | ⛔ | — | `IDMagasin` figé sur chaque mouvement | L'histoire n'est jamais réécrite | — |
| RG-REF-10c | Le contrôle de cohérence **ne signale pas** comme écart la variation d'un agrégat par magasin due à un transfert | ⛔ | Contrôle | Lecture des transferts journalisés | Aucun faux positif | — |
| RG-REF-11 | Transfert refusé si le magasin de destination est le magasin actuel, ou si le produit figure dans un inventaire en cours | ⛔ | Transfert | Contrôles préalables | Refus | « Le produit figure dans l'inventaire {n°} en cours. » |
| RG-REF-12 | Tout code-barre est un **EAN-13 à préfixe `2`** (usage interne), séquentiel, clé de contrôle calculée | ⛔ | Génération | Générateur dédié | Codes conformes et non conflictuels avec les codes GS1 du commerce | — |
| RG-REF-13 | **Unicité du code-barre garantie applicativement** avant attribution — dans les deux applications (aucune contrainte UNIQUE en base) | ⛔ | Génération | Vérification d'existence puis attribution, dans la transaction | Aucun nouveau doublon | « Ce code-barre est déjà attribué au produit {référence}. » |
| RG-REF-14 | Un produit possédant déjà un code-barre unique et valide n'est jamais remplacé | ℹ️ | Rattrapage | Filtrage | Codes existants préservés | — |

---

## 6 bis. CLOISONNEMENT PAR MAGASIN ET DOCUMENTS COMMUNS (MAG)

| ID | Description | Prio | Préconditions | Traitement | Résultat attendu | Message d'erreur |
|---|---|---|---|---|---|---|
| RG-MAG-01 | Tout utilisateur non administrateur est rattaché à un magasin et ne voit que les produits, documents et stocks de ce magasin | ⛔ | Connexion | Filtrage systématique de toutes les listes et recherches | Cloisonnement effectif | — |
| RG-MAG-02 | L'administrateur voit les deux magasins | ℹ️ | — | Aucun filtrage | Vue globale | — |
| RG-MAG-03 | Un document `commun` est visible **en entier** par les magasiniers des deux magasins | ℹ️ | Document marqué `commun` | Levée du filtrage pour ce document | Vision partagée | — |
| RG-MAG-04 | Les lignes correspondant aux produits du magasin de l'utilisateur portent un **signe distinctif** | ℹ️ | Affichage d'un document `commun` | Marquage visuel | Lecture immédiate de son périmètre | — |
| RG-MAG-05 | Un magasinier ne peut modifier que les lignes de **ses** produits dans un document `commun` | ⛔ | Modification | Contrôle **ligne à ligne** | Lignes de l'autre magasin protégées | « Cette ligne concerne le magasin {X} : vous ne pouvez pas la modifier. » |
| RG-MAG-06 | Un magasinier ne supprime que **sa partie** d'un document `commun` | ⛔ | Suppression partielle | Traitée comme une **modification de lignes** : aucune suppression/recréation du document entier, aucun mouvement neutre sur les lignes de l'autre magasin | Historique de l'autre magasin non pollué | — |
| RG-MAG-07 | Aucune action de validation explicite : l'enregistrement vaut validation | ℹ️ | — | Traitement transparent | Ergonomie inchangée pour l'utilisateur | — |

---

## 7. AUDIT ET SÉCURITÉ (AUD / SEC / TRX)

| ID | Description | Prio | Préconditions | Traitement | Résultat attendu | Message d'erreur |
|---|---|---|---|---|---|---|
| RG-AUD-01 | Toute opération auditable est journalisée dans la transaction de l'opération | ⛔ | — | Subscriber synchrone | Aucun trou de piste | — |
| RG-AUD-02 | Chaque entrée d'audit renseigne qui, quoi, quand, où, pourquoi | ⛔ | — | Champs obligatoires | Auditabilité complète | — |
| RG-AUD-03 | Les modifications et suppressions journalisent les anciennes et nouvelles valeurs | ⛔ | — | Snapshot JSON | Comparaison possible | — |
| RG-AUD-04 | Une suppression de document journalise l'en-tête **et ses lignes** | ⛔ | Suppression | Snapshot complet avant DELETE | Reconstitution possible | — |
| RG-AUD-05 | Aucune entrée d'audit n'est modifiée ni supprimée | ⛔ | — | Applicatif + privilèges SQL | Immuabilité | — |
| RG-AUD-06 | Les connexions, échecs de connexion, impressions et exports sont journalisés | ⛔ | — | Événements applicatifs dédiés | Couverture au-delà des entités | — |
| RG-AUD-07 | Les mots de passe ne sont jamais journalisés, même hachés | ⛔ | — | Exclusion explicite des champs sensibles | Confidentialité | — |
| RG-SEC-01 | Chaque utilisateur agit sous son identité (pas de compte partagé) | ⛔ | — | Comptes nominatifs dans `user` | Imputabilité | — |
| RG-SEC-02 | Les actions sensibles (compensation, suppression de produit, export, validation d'inventaire) exigent un droit spécifique | ⛔ | — | Contrôle de permission | — | « Action non autorisée. » |
| RG-SEC-03 | Le changement de mot de passe est imposé à la première connexion | ⛔ | first_connexion = 1 | Redirection forcée | Fin des mots de passe provisoires | — |
| RG-TRX-01 | Toute opération métier modifiant plusieurs tables s'exécute dans une transaction unique | ⛔ | — | Service transactionnel | Tout ou rien | — |
| RG-TRX-02 | Les lignes de stock concernées sont verrouillées, triées par identifiant de produit | ⛔ | Opération de stock | SELECT … FOR UPDATE ordonné | Pas d'interblocage, chaîne fiable | — |
| RG-TRX-03 | Tout échec provoque un rollback intégral : ni document, ni mouvement, ni stock modifié | ⛔ | — | Gestion d'exception | Cohérence garantie | « L'opération a échoué : aucune modification n'a été enregistrée. » |
| RG-TRX-04 | Tout mouvement porte son **application émettrice** (`SYMFONY` / `WINDEV`) | ⛔ | Cohabitation | Champ `Application` obligatoire | Origine traçable | — |
| RG-TRX-05 | Les invariants du stock s'imposent **aux deux applications** | ⛔ | Cohabitation | Contrat d'interopérabilité (document 14) | Chaîne de mouvements continue | — |

---

## 8. SYNTHÈSE

| Catégorie | Bloquantes ⛔ | Alertes ⚠️ | Informatives ℹ️ | Total |
|---|---|---|---|---|
| Stock (STK) | 12 | 0 | 3 | 15 |
| Ventes (VTE) | 18 | 1 | 8 | 27 |
| Approvisionnements (APP) | 7 | 0 | 0 | 7 |
| Inventaires (INV) | 9 | 0 | 3 | 12 |
| Référentiels (REF) | 9 | 2 | 3 | 14 |
| Cloisonnement magasin (MAG) | 3 | 0 | 4 | 7 |
| Audit / Sécurité / Transactions (AUD/SEC/TRX) | 13 | 0 | 0 | 13 |
| **Total** | **71** | **3** | **21** | **95** |

> Les messages d'erreur figurant dans cette matrice constituent la **référence des libellés** de l'application. Toute modification de formulation devra être reportée ici.
