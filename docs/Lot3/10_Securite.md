# SÉCURITÉ, PERMISSIONS ET INTÉGRITÉ DES DONNÉES
**Projet SKH — Réécriture WinDev → Symfony 8** · Version 1.0 — Lot 3 · Statut : Soumis à validation

---

## 1. RÔLES

| Rôle | Code Symfony | Correspondance actuelle | Périmètre |
|---|---|---|---|
| Magasinier | `ROLE_MAGASINIER` | MAGASINIER (comptes MAGASIN1, MAGASIN2) | Commandes (création, Cas 1), approvisionnements, livraisons, inventaires, stock de **son** magasin |
| Secrétaire / Commerciale | `ROLE_SECRETAIRE` | SECRETAIRE (comptes SECRETAIRE, COMMERCIALE) | Ventes, régularisations de commandes, référentiels tiers |
| Administrateur | `ROLE_ADMIN` | Administrateur = 1 | Tout, plus paramétrage, compensations, audit, exports |

Hiérarchie : `ROLE_ADMIN` hérite de `ROLE_SECRETAIRE` et `ROLE_MAGASINIER`. Comptes **nominatifs obligatoires** (RG-SEC-01) : l'imputabilité de l'audit repose dessus. Les 4 comptes fonctionnels actuels sont convertis en comptes nominatifs à la bascule.

---

## 2. MATRICE DES PERMISSIONS

Légende : ● autorisé · ○ lecture seule · — interdit

| Fonctionnalité | Magasinier | Secrétaire | Admin |
|---|---|---|---|
| **Référentiels** | | | |
| Consulter produits / clients / fournisseurs | ● | ● | ● |
| Créer / modifier un produit | ○ | ● | ● |
| Supprimer un produit | — | — | ● (bloqué si référencé) |
| Créer / modifier client, fournisseur | — | ● | ● |
| Gérer magasins, magasiniers | — | ○ | ● |
| **Approvisionnements** | | | |
| Saisir une entrée de stock | ● | — | ● |
| Modifier / annuler une entrée | ● | — | ● |
| Consulter l'historique | ● | ● | ● |
| **Ventes** | | | |
| Créer un bon de commande (Cas 1, ALC) | ● | — | ● |
| Vente directe (VD, Cas 3) | ● | ● | ● |
| Livraison sans BC (SBC, Cas 2) | ● | ● | ● |
| Valider un bon de livraison | ● | ● | ● |
| **Régulariser** un bon de commande | — | ● | ● |
| **Modifier** un BL validé | ● *(ses propres BL)* | ● *(ses propres BL)* | ● (tous) |
| **Annuler** un BL | ● *(ses propres BL)* | ● *(ses propres BL)* | ● (tous) |
| Supprimer un bon de commande sans BL | — | ● | ● |
| **Stock et mouvements** | | | |
| Consulter stock et mouvements | ● | ● | ● |
| Créer une **compensation** | — | — | ● |
| Lancer le contrôle de cohérence | — | — | ● |
| **Inventaires** | | | |
| Créer, saisir un comptage | ● | — | ● |
| **Valider** un inventaire | ● | — | ● |
| Annuler un inventaire en cours | ● | — | ● |
| **Audit** | | | |
| Consulter la piste d'audit | — | — | ● |
| Reconstituer l'historique d'un document | ○ | ○ | ● |
| **Éditions** | | | |
| Imprimer un document | ● | ● | ● |
| Exporter des données | — | ○ | ● |
| **Administration** | | | |
| Gérer les utilisateurs | — | — | ● |

> **Décision validée (comportement WinDev reconduit) :** **le créateur d'un bon de livraison peut le modifier ou l'annuler** ; l'administrateur peut agir sur tous. La traçabilité intégrale (audit + mouvements) assure la responsabilisation. Le contrôle par rôle reste implémenté mais **désactivé par défaut** (« en sourdine ») : il pourra être resserré ultérieurement sans redéveloppement.
>
> Restent réservés à l'administrateur : compensation, suppression de produit, export, consultation de l'audit.
>
> **Dérogation validée le 2026-08-23** (formulaire de saisie de vente dynamique) : la ligne « Créer / modifier client, fournisseur » ci-dessus (réservée à `GERER_TIERS`, Secrétaire+Admin) ne couvre PAS les 3 nouveaux endpoints de recherche/création rapide de client consommés en AJAX depuis les formulaires de vente (`GET /api/vente/clients/recherche`, `GET /api/vente/produits/recherche`, `POST /api/vente/clients/creation-rapide` — `RechercheDocumentVenteController`). Ces endpoints sont protégés par `CREER_COMMANDE` OU `VENTE_DIRECTE` OU `LIVRAISON_SANS_BC` (`exigerAccesFormulaireVente()`), PAS par `GERER_TIERS` — un magasinier doit pouvoir créer un client à la volée en saisissant un BC/BL, même s'il ne peut pas gérer les tiers depuis le référentiel. Vérifié dans `PermissionVoter.php` : ces 3 permissions couvrent `ROLE_MAGASINIER`, `ROLE_SECRETAIRE` et `ROLE_ADMIN` — les trois seuls rôles métier du système. `User::getRoles()` ajoute systématiquement `ROLE_USER` (convention Symfony), donc un compte dont la colonne `roles` serait vide en base (état incomplet, jamais censé se produire en usage normal) serait authentifié mais ne porterait aucune de ces 3 permissions — « tout utilisateur authentifié » serait donc inexact dans ce cas limite, d'où le choix de nommer explicitement les 3 permissions plutôt que de s'appuyer sur `IS_AUTHENTICATED_FULLY`.

### Cloisonnement par magasin

**Cloisonnement obligatoire (validé).** Chaque utilisateur est rattaché à un magasin et **ne voit que les produits, documents et stocks de ce magasin**. Le rattachement est porté par une table de configuration applicative (aucune colonne ne peut être ajoutée à `user` — structure figée). **L'administrateur voit les deux magasins.**

> **Correction M1 (mécanisme révisé, besoin inchangé) :** le mécanisme de rattachement décrit ci-dessus (table de configuration séparée) a été **remplacé, à l'implémentation, par une colonne directe `user.IDMagasin`** — décision explicite du porteur de projet, documentée dans `CLAUDE.md` (règle #1, exception). Le besoin de cloisonnement lui-même reste inchangé et pleinement validé ; seul le support technique du rattachement diffère de ce paragraphe.

**Documents `commun` (produits des deux magasins) — règles validées :**

| Aspect | Règle |
|---|---|
| Visibilité | Les **deux** magasiniers voient le document **entier** |
| Distinction visuelle | Les lignes correspondant aux produits **du magasin de l'utilisateur** sont marquées d'un signe distinctif |
| Modification | Chaque magasinier ne peut modifier **que les lignes de ses propres produits** (contrôle ligne à ligne, pas document à document) |
| Suppression | Chaque magasinier ne supprime **que sa partie** — traitée techniquement comme une **modification de lignes**, sans toucher aux lignes de l'autre magasin ni générer de mouvements neutres dans son historique |
| Validation | **Aucune action de validation** : l'enregistrement vaut validation, de façon transparente pour l'utilisateur |
| Administrateur | Agit sur l'ensemble du document |

---

## 3. AUTHENTIFICATION

| Mesure | Mise en œuvre |
|---|---|
| Hachage | bcrypt (déjà en place dans `user`) — jamais de mot de passe en clair |
| Première connexion | `first_connexion = 1` ⇒ changement de mot de passe imposé (RG-SEC-03) |
| Politique de mot de passe | Longueur minimale, refus des mots de passe courants ; pas d'expiration forcée (contre-productive à cette échelle) |
| Échecs répétés | Temporisation progressive après 5 échecs ; chaque échec audité sans révéler quel champ est faux |
| Session | Expiration après inactivité (60 min proposé) ; identifiant de session journalisé dans l'audit |
| Neutralisation de `Login` | Comptes désactivés, mots de passe en clair effacés ou remplacés, table conservée en lecture seule pour interpréter les `SaisiPar` historiques |

---

## 4. CONCURRENCE ET VERROUILLAGE

| Situation | Risque | Parade |
|---|---|---|
| Deux sorties simultanées du même produit | Chaîne StockAvant/StockAprès faussée, stock négatif | **Verrou pessimiste** `SELECT … FOR UPDATE` sur la ligne `Stock`, dans la transaction |
| Document multi-lignes / document `commun` | Interblocage entre deux transactions croisées | Verrous acquis dans un **ordre déterministe** (tri par IDProduit) |
| Inventaire en cours pendant des ventes | Écart calculé sur une valeur périmée | Quantité théorique **recalculée à la validation**, sous verrou (RG-INV-06) |
| Deux utilisateurs modifiant le même document | Écrasement silencieux | **Verrouillage optimiste** par version applicative sur les écrans d'édition ⚠ aucune colonne `version` n'existe et la structure est figée → contrôle par comparaison des valeurs lues (détection de modification concurrente) et message explicite. **À valider** |
| Deux inventaires sur un même magasin | Ajustements contradictoires | Un seul inventaire `EN_COURS` par magasin (RG-INV-02) |
| Panier `ProduitSelectionne` global | Collision entre sessions web | Panier en **session Symfony** ; la table n'est alimentée que si la coexistence WinDev l'exige |
| Numéros de document | Doublons en cas de génération simultanée | Génération dans la transaction + contrainte UNIQUE en base comme filet |

---

## 5. INTÉGRITÉ DES DONNÉES

### 5.1 Niveaux de défense

| Niveau | Mécanisme |
|---|---|
| 1 — Interface | Contrôles de saisie, listes filtrées par magasin, quantités positives |
| 2 — Métier | Les 80 règles de la matrice, portées par les services (jamais par les contrôleurs) |
| 3 — Transaction | Atomicité document + mouvements + stock + audit ; rollback intégral |
| 4 — Base | Contraintes existantes (PK, UNIQUE, FK) + contraintes des tables nouvelles (CHECK quantité > 0, FK RESTRICT) |
| 5 — Privilèges SQL | Immuabilité de `MouvementStock` et `AuditLog` : l'utilisateur applicatif n'a que `SELECT, INSERT` |
| 6 — Contrôle a posteriori | Rapport de cohérence du stock, sans correction automatique |

### 5.2 Immuabilité — mise en œuvre

L'octroi se fait **explicitement table par table** : DML complet sur les 17 tables métier, `SELECT, INSERT` seulement sur les deux tables immuables. Aucun privilège n'est jamais octroyé au niveau base (`ON skh_db.*`), et aucun `REVOKE` n'est utilisé.

```sql
-- Tables métier : DML complet, une ligne par table (17 au total)
GRANT SELECT, INSERT, UPDATE, DELETE ON `skh_db`.`Commande`     TO 'skh_app'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON `skh_db`.`LigneCde`     TO 'skh_app'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON `skh_db`.`BonLivraison` TO 'skh_app'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON `skh_db`.`EntréeStock`  TO 'skh_app'@'%';
-- … idem Produit, Stock, Client, Fournisseur, Magasin, Magasinier,
--    ProduitSelectionne, Login, user, Inventaire, LigneInventaire,
--    LigneBL, LigneEntreStock

-- Table de suivi de doctrine/migrations (outillage, aucune donnée métier)
GRANT SELECT, INSERT, UPDATE, DELETE ON `skh_db`.`doctrine_migration_versions` TO 'skh_app'@'%';

-- Tables IMMUABLES : jamais UPDATE, jamais DELETE
GRANT SELECT, INSERT ON `skh_db`.`MouvementStock` TO 'skh_app'@'%';
GRANT SELECT, INSERT ON `skh_db`.`AuditLog`       TO 'skh_app'@'%';
```

Le script **`bin/provision-skh-app-user.sh`** est la source de vérité : idempotent, rejouable, paramétrable (hôte, port, compte root, bases cibles), il génère exactement cet ensemble de droits et sait être relancé sans écraser le mot de passe d'un compte existant. Ne pas recréer ces droits à la main.

> **Pourquoi pas un `GRANT` large suivi d'un `REVOKE` ciblé** *(correction établie empiriquement en M7, MySQL 8.0.44)*
>
> La recette intuitive — `GRANT SELECT, INSERT, UPDATE, DELETE ON skh_db.*` puis `REVOKE UPDATE, DELETE ON skh_db.MouvementStock` — **ne fonctionne pas**, et échoue de deux façons distinctes :
>
> 1. **Sur un compte vierge**, le `REVOKE` s'arrête sur `ERROR 1147 (42000): There is no such grant defined for user … on table 'mouvementstock'`. La fonctionnalité `partial_revokes` de MySQL 8.0 ne sait restreindre que du niveau **global → base** (`REVOKE ON db.*` après un `GRANT ON *.*`), jamais du niveau **base → table**. Un privilège octroyé sur `db.*` n'est pas décomposable en privilèges par table : il n'y a rien à retirer. Constaté avec `partial_revokes` à `ON` comme à `OFF`.
> 2. **Sur un compte qui possède déjà un privilège de niveau table** sur la table visée, le même `REVOKE` ne lève plus d'erreur : il retourne succès — mais **ne protège rien**. Il ne retire rien (la ligne de privilège table ne portait ni `UPDATE` ni `DELETE`) et laisse intact le privilège de **niveau base**, qui, lui, confère bien `UPDATE`/`DELETE`. Vérifié : l'`UPDATE` sur `AuditLog` passe alors sans erreur, pendant que `SHOW GRANTS` affiche toujours le rassurant `GRANT SELECT, INSERT ON skh_db.AuditLog`. C'est le cas le plus dangereux — l'immuabilité est perdue en silence.
>
> D'où la règle : **n'octroyer jamais au niveau base, octroyer table par table.** C'est la seule construction qui tienne.

Une tentative d'UPDATE ou de DELETE sur ces tables échoue au niveau du SGBD, **même en cas de bug applicatif ou d'injection SQL**. C'est la garantie la plus forte du dispositif. Elle est vérifiée automatiquement par les tests A-05 et A-06 (`tests/Architecture/AuditImmutabilityTest.php`), qui tentent réellement l'UPDATE/DELETE via la connexion applicative et exigent un refus de privilège MySQL (erreur 1142 « command denied »).

`skh_app` ne dispose d'aucun droit DDL (CREATE/ALTER/DROP) : les opérations de maintenance (migrations de schéma) utilisent un compte distinct, non employé par l'application.

Option non retenue en V1, consignée : chaînage par hachage de l'enregistrement précédent, si une exigence de conformité l'imposait un jour.

### 5.3 Protection de l'historique

| Menace | Parade |
|---|---|
| `ON DELETE CASCADE` vers Produit : suppression d'un produit = perte des lignes historiques | Suppression bloquée applicativement si le produit est référencé (RG-REF-06) ; droit administrateur ; audit systématique |
| Suppression d'un BC entraînant ses BL | Suppression interdite dès qu'un BL validé existe (RG-VTE-12) |
| Suppression physique d'un BL (mécanisme de modification) | Snapshot d'audit **avant** suppression, dans la même transaction ; mouvements conservant le numéro du document |
| Perte de la piste après une compensation | Le mouvement d'origine reste ; la compensation le référence |

---

## 6. SÉCURITÉ APPLICATIVE GÉNÉRALE

| Sujet | Mesure |
|---|---|
| Injection SQL | Doctrine ORM + requêtes paramétrées exclusivement ; aucune concaténation |
| XSS | Échappement automatique Twig ; pas de `|raw` sur des données saisies |
| CSRF | Jetons sur tous les formulaires (activés par défaut) |
| Contrôle d'accès | Voters Symfony par cas d'usage, vérifiés **dans le service applicatif** et pas seulement dans le contrôleur |
| Données sensibles | Mots de passe jamais journalisés ni exportés (RG-AUD-07) |
| Traçabilité des exports | Audit `EXPORT` avec le périmètre exporté |
| Sauvegardes | Sauvegarde quotidienne de la base, restauration testée — prérequis d'exploitation, hors développement |
| Journaux techniques | Distincts de l'audit métier ; pas de données sensibles |
| HTTPS | Obligatoire si l'application est exposée hors du réseau local |

---

## 7. DONNÉES PERSONNELLES ET RÉTENTION

L'audit journalise l'activité nominative des employés. À cadrer avec la direction :

| Point | Recommandation |
|---|---|
| Finalité | Traçabilité des opérations de gestion — **information des utilisateurs** |
| Durée de conservation | Aucune suppression prévue (exigence d'immuabilité). Si une durée doit être fixée, procéder par **archivage exporté** puis retrait, jamais par purge sèche |
| Accès | Administrateur uniquement |
| Données collectées | Utilisateur, session, action, valeurs métier. **Pas d'adresse IP** (décision validée) |

---

## 8. POINTS À TRANCHER

| # | Question | Recommandation |
|---|---|---|
| S1 | Permissions de modification/annulation de BL | ✔ **Résolu** — le créateur peut, contrôle en sourdine |
| S2 | Rattachement utilisateur ↔ magasin | ✔ **Résolu** — obligatoire, par table de configuration applicative |
| S3 | Détection des modifications concurrentes sans colonne `version` : comparaison des valeurs lues — acceptable ? | Oui, à ce niveau de concurrence |
| S4 | Durée d'expiration de session | 60 minutes |
