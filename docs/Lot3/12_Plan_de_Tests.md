# PLAN DE TESTS
**Projet SKH — Réécriture WinDev → Symfony 8** · Version 1.0 — Lot 3 · Statut : Soumis à validation

Le critère de réussite du projet est double : **iso-fonctionnalité** (les utilisateurs retrouvent leurs processus) et **intégrité du stock** (aucune divergence entre le stock, les mouvements et les documents).

---

## 1. STRATÉGIE

| Niveau | Objet | Volume visé |
|---|---|---|
| Unitaire | Services métier isolés (contrôles, calculs, générateurs) | Couverture élevée des règles |
| Intégration | Services applicatifs avec base réelle, transactions incluses | Un test par cas d'usage |
| Fonctionnel | Parcours utilisateur de bout en bout | Les 3 cas de vente + inventaire |
| Architecture | Vérifications structurelles automatisées | Quelques tests, à forte valeur |
| Recette comparative | **Confrontation WinDev / Symfony sur les mêmes données** | Phase de bascule |

Base de test : jeu de données anonymisé issu de la production (2 magasins, produits des deux dépôts, commandes partiellement livrées, documents `commun`).

---

## 2. TESTS D'INTÉGRITÉ DU STOCK *(priorité maximale)*

| # | Scénario | Attendu |
|---|---|---|
| IS-01 | Approvisionnement de 10 unités | QtéEnStock +10 ; 1 mouvement E ; StockAprès = StockAvant + 10 |
| IS-02 | Livraison de 4 unités | QtéEnStock −4 ; 1 mouvement S ; chaîne continue |
| IS-03 | Enchaînement de 20 opérations aléatoires sur un produit | QtéEnStock = Σ(E) − Σ(S) = StockAprès du dernier mouvement |
| IS-04 | Chaîne StockAvant/StockAprès sur 50 mouvements | Aucune rupture : chaque StockAvant = StockAprès précédent |
| IS-05 | Livraison supérieure au stock | **Refus** ; aucun mouvement ; aucune modification de stock |
| IS-06 | Annulation d'une entrée dont la marchandise a été vendue | **Refus** avec message indiquant produit et quantité |
| IS-07 | Compensation d'un mouvement erroné | Mouvement inverse créé, `IDMouvementCompense` renseigné, mouvement d'origine intact |
| IS-08 | Document `commun` (produits des deux magasins) | Chaque mouvement porte le magasin **de son produit** |
| IS-09 | Premier mouvement d'un produit sans ligne Stock | Ligne créée à 0 puis mouvement appliqué |
| IS-10 | Contrôle de cohérence sur base saine | Zéro écart signalé |
| IS-11 | Contrôle de cohérence après incohérence injectée (via compte SQL de maintenance) | Écart détecté et signalé, aucune correction automatique |

---

## 3. TESTS FONCTIONNELS PAR CAS D'USAGE

### Cas 1 — Commande puis livraisons
| # | Scénario | Attendu |
|---|---|---|
| F1-01 | BC de 20 unités enregistré | **Aucun mouvement, stock inchangé** |
| F1-02 | BL prérempli généré | Quantités proposées = restant à livrer (20) |
| F1-03 | Livraison de 15 | Stock −15 ; commande partiellement livrée ; restant 5 |
| F1-04 | Seconde livraison de 5 | Stock −5 ; commande totalement livrée |
| F1-05 | Tentative de livrer 6 alors qu'il reste 5 | **Refus** : « 15 déjà livré(s) sur 20 commandé(s)… » |
| F1-06 | Livraison de 3 puis 3 puis 3 sur 10 commandés | Trois BL, cumul 9 ≤ 10, commande partiellement livrée |
| F1-07 | `RefBonLivraison` après plusieurs BL | Porte le numéro du dernier BL émis |

### Cas 3 — Vente directe (VD)
| # | Scénario | Attendu |
|---|---|---|
| F3-01 | Vente directe de 5 unités | BL créé + BC auto type VD **régularisé immédiatement** ; stock −5 |
| F3-02 | Le BC généré | N'apparaît **pas** dans la liste des régularisations en attente |
| F3-03 | Audit | 2 créations (dont une AUTO) + n mouvements |

### Cas 2 — Livraison sans BC (SBC)
| # | Scénario | Attendu |
|---|---|---|
| F2-01 | Livraison directe | BL créé + BC auto type SBC, **numéro provisoire**, en attente |
| F2-02 | Le BC généré | Apparaît dans la liste à régulariser |
| F2-03 | Régularisation avec le vrai numéro | Numéro et flags mis à jour ; **stock strictement inchangé ; aucun mouvement créé** |
| F2-04 | Audit de la régularisation | Ancien et nouveau numéro journalisés |
| F2-05 | Tentative de régulariser deux fois | **Refus** |

### Modification d'un BL validé
| # | Scénario | Attendu |
|---|---|---|
| FM-01 | BL de 15 modifié à 12 | Stock final = initial − 12 ; 3 mouvements : S 15, E 15, S 12 |
| FM-02 | Audit | Snapshot complet (en-tête + lignes) avant suppression, puis création |
| FM-03 | Traçabilité | Les mouvements du BL supprimé restent lisibles via le numéro conservé |
| FM-04 | Modification portant la quantité au-delà du stock | **Refus** ; BL d'origine intact ; aucun mouvement |
| FM-05 | Panne simulée à l'étape 4 | **Rollback intégral** : BL d'origine présent, stock inchangé, aucun mouvement parasite |
| FM-06 | N° de facture | Correctement reporté sur le BL recréé |
| FM-07 | Annulation pure d'un BL | Restockage intégral ; commande réouverte |

### Inventaire
| # | Scénario | Attendu |
|---|---|---|
| FI-01 | Inventaire validé, compté 25 pour théorique 27 | Mouvement d'ajustement S 2 ; QtéEnStock = 25 |
| FI-02 | Livraison pendant le comptage | Théorique **recalculée à la validation** ; écart juste |
| FI-03 | Ligne en écart sans commentaire | **Validation refusée** |
| FI-04 | Lignes non comptées | Ignorées, aucun ajustement |
| FI-05 | Second inventaire en cours sur le même magasin | **Refus** |
| FI-06 | Modification d'un inventaire validé | **Impossible** |
| FI-07 | Annulation d'un inventaire en cours | Aucun impact stock |

---

## 4. TESTS D'AUDIT

| # | Scénario | Attendu |
|---|---|---|
| A-01 | Connexion réussie / échouée | Deux entrées distinctes ; jamais le mot de passe |
| A-02 | Création d'un document | Entrée avec nouvelles valeurs, utilisateur, horodatage, magasin |
| A-03 | Modification d'une entité | Anciennes **et** nouvelles valeurs |
| A-04 | Suppression d'un BL | Snapshot en-tête + **toutes** les lignes |
| A-05 | Tentative d'UPDATE sur `AuditLog` via le compte applicatif | **Rejet par le SGBD** |
| A-06 | Tentative de DELETE sur `MouvementStock` | **Rejet par le SGBD** |
| A-07 | Impression d'un document | Entrée `IMPRESSION` |
| A-08 | Export de données | Entrée `EXPORT` avec le périmètre |
| A-09 | Rollback d'une opération | **Aucune** entrée d'audit résiduelle (l'audit est dans la transaction) |
| A-10 | Reconstitution de l'historique d'un document supprimé | Récit complet obtenu |
| A-11 | Couverture des 8 questions (qui/quoi/quand/où/pourquoi/machine/avant/après) | Toutes renseignées |

---

## 5. TESTS DE CONCURRENCE

| # | Scénario | Attendu |
|---|---|---|
| C-01 | Deux livraisons simultanées du même produit | Sérialisation par verrou ; chaîne cohérente ; pas de survente |
| C-02 | Stock 10, deux livraisons de 8 en parallèle | L'une passe, l'autre est **refusée** (stock insuffisant) |
| C-03 | Deux documents `commun` croisant les mêmes produits en ordre inverse | **Aucun interblocage** (verrous triés par identifiant) |
| C-04 | Validation d'inventaire pendant une livraison | Cohérence maintenue ; théorique recalculée |
| C-05 | Deux utilisateurs éditant le même document | Modification concurrente **détectée**, message explicite |
| C-06 | Génération simultanée de numéros de document | Aucun doublon |

---

## 6. TESTS DE CAS LIMITES

| # | Cas | Attendu |
|---|---|---|
| L-01 | Quantité 0 ou négative | Refus |
| L-02 | Stock exactement égal à la quantité livrée | Autorisé ; stock à 0 |
| L-03 | Livraison sur stock à 0 | Refus |
| L-04 | Commande contenant deux fois le même produit | Agrégation correcte dans le contrôle de cumul |
| L-05 | Libellé produit > 40 caractères | Alerte de troncature avant enregistrement |
| L-06 | Référence produit déjà existante | Refus |
| L-07 | Suppression d'un produit référencé | Refus ; historique préservé |
| L-08 | Suppression d'un BC ayant un BL | Refus |
| L-09 | Caractères accentués dans les libellés (latin1) | Affichage et enregistrement corrects |
| L-10 | Produit sans ligne Stock (dette historique) | Ligne créée automatiquement |
| L-11 | Commande sans date (donnée historique) | Consultable sans erreur |
| L-12 | Document mixte deux magasins | Traité correctement de bout en bout |
| L-13 | Très grand document (100 lignes) | Transaction unique, performance acceptable |

---

## 7. TESTS D'ARCHITECTURE (automatisés)

| # | Vérification | Attendu |
|---|---|---|
| AR-01 | Aucun contrôleur n'injecte l'EntityManager | Aucune occurrence |
| AR-02 | Aucun contrôleur n'appelle `flush()` | Aucune occurrence |
| AR-03 | Seul `GestionnaireStock` écrit dans `Stock` et `MouvementStock` | Aucune autre référence |
| AR-04 | Les entités `MouvementStock` et `AuditLog` n'ont aucun setter public | Vérifié |
| AR-05 | Aucun repository ne propose `remove()` sur les tables immuables | Vérifié |
| AR-06 | Chaque service applicatif ouvre et ferme sa transaction | Vérifié |

---

## 8. TESTS DE NON-RÉGRESSION

Constitution progressive d'une suite rejouée à chaque livraison. Cœur incompressible : **IS-01 à IS-11** (intégrité du stock), **F2-03** (la régularisation ne touche pas le stock), **FM-01/FM-05** (modification de BL et rollback), **A-05/A-06** (immuabilité), **C-01/C-02** (concurrence). Toute anomalie détectée en production donne lieu à un test de non-régression **avant** correction.

---

## 9. RECETTE COMPARATIVE WINDEV / SYMFONY *(phase de bascule)*

| # | Protocole | Critère |
|---|---|---|
| RC-01 | Même jeu de données, même opération exécutée dans les deux applications | Stock final identique |
| RC-02 | Les 3 cas de vente rejoués à l'identique | Documents équivalents, mêmes numéros, mêmes états |
| RC-03 | Contrôle bloquant de stock insuffisant | **Même comportement** (blocage confirmé côté WinDev) |
| RC-04 | Restitution du stock après initialisation | QtéEnStock identique produit par produit |
| RC-05 | Édition des documents | Contenu équivalent |

Cette recette est le juge de paix de l'iso-fonctionnalité : elle doit être conduite avec les utilisateurs, sur les cas réels qu'ils rencontrent quotidiennement.

---

## 10. CRITÈRES DE MISE EN PRODUCTION

1. 100 % des tests d'intégrité du stock au vert ;
2. 100 % des tests d'audit et d'immuabilité au vert ;
3. Les 3 cas de vente validés par les utilisateurs en recette comparative ;
4. Contrôle de cohérence exécuté sans écart sur le jeu de bascule ;
5. Tests de concurrence au vert ;
6. Sauvegarde et procédure de restauration testées ;
7. Documentation à jour et validée.
