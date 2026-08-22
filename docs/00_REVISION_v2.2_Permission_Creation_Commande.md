# RÉVISION 2.2 — CRÉATION D'UN BON DE COMMANDE (CAS 1) : RÔLE HABILITÉ

**Projet SKH** · 22/08/2026 · Complément à l'avenant v2

---

## 1. Décision — le magasinier crée le bon de commande, pas la secrétaire

**Constat initial (document 10, §2, version précédente).** La matrice des permissions livrée en Lot 3 assignait `CREER_COMMANDE` (création d'un bon de commande, Cas 1 — `ALC`) à la secrétaire et à l'administrateur, en excluant le magasinier. Cette règle avait été implémentée telle quelle (`PermissionVoter::ROLES_PAR_PERMISSION`) et couverte par les tests correspondants.

**Décision révisée, actée avec le porteur de projet.** C'est le **magasinier** qui saisit le bon de commande (Cas 1), pas la secrétaire. Le droit `CREER_COMMANDE` est donc **retiré à `ROLE_SECRETAIRE`** et accordé à `ROLE_MAGASINIER` (`ROLE_ADMIN` le conserve, comme pour toute permission).

**Pourquoi.** Le magasinier connaît directement les besoins de réapprovisionnement de **son** magasin (cloisonnement déjà en vigueur pour les autres opérations de stock — approvisionnements, inventaires) ; c'est lui qui est le mieux placé pour déclencher une commande auprès d'un fournisseur pour son propre dépôt.

**Ce qui ne change PAS.**
- `REGULARISER_COMMANDE` (saisie du vrai n° de BC du client, Cas 2) reste secrétaire/admin — la régularisation est une opération commerciale distincte de la création initiale.
- `VALIDER_BL`, `VENTE_DIRECTE`, `LIVRAISON_SANS_BC` restent inchangées (magasinier + secrétaire + admin).
- Le workflow du Cas 1 lui-même (BC → BL prérempli avec les quantités restant à livrer → livraisons multiples possibles, contrôle Σ livré ≤ Σ commandé) est inchangé — seul le rôle qui déclenche la première étape (création du BC) change.
- Le listing `commande_livrables` (préparation de BL depuis une commande existante) reste gardé par `Permission::VALIDER_BL`, pas par `CREER_COMMANDE` — la secrétaire garde accès à ce listing pour préparer un BL, même si elle ne crée plus le BC en amont.

**Aucun impact sur le stock ni sur les invariants** (CLAUDE.md, règle 4 : `CreerCommandeUseCase` n'a jamais touché `GestionnaireStock`, ce n'est pas ce use case qui change).

---

## 2. Documents et code mis à jour

| Fichier | Modification |
|---|---|
| **10 — Sécurité** (`docs/Lot3/10_Securite.md`) | §1 (périmètre par rôle) et §2 (matrice des permissions, ligne « Créer un bon de commande ») inversés : magasinier ●, secrétaire — |
| **`src/Infrastructure/Security/PermissionVoter.php`** | `Permission::CREER_COMMANDE` déplacée du groupe « Secrétaire ou administrateur » au groupe « Magasinier ou administrateur », avec commentaire de justification |
| **`src/Controller/Vente/CommandeController.php`** | Docblock de `listerLivrables()` mis à jour (l'explication du choix de `VALIDER_BL` plutôt que `CREER_COMMANDE` était inversée par rapport à la nouvelle règle) |
| **`tests/Unit/Security/PermissionVoterTest.php`** | 3 tests de régression enum/string (utilisaient `CREER_COMMANDE` + secrétaire comme exemple, sans rapport avec la matrice elle-même) basculés sur magasinier ; 3 entrées du data provider de la matrice (Magasinier/Secrétaire/Admin × CREER_COMMANDE) inversées |
| **`tests/Integration/CommandeControllerTest.php`**, **`tests/Integration/BonLivraisonControllerTest.php`**, **`tests/Integration/AccueilControllerTest.php`** | Vérifiés et mis à jour si nécessaire pour refléter le nouveau rôle habilité |
| **`templates/_navigation.html.twig`** | Aucun changement de code nécessaire — le lien « Nouveau bon de commande » est déjà gardé par `is_granted('CREER_COMMANDE')`, il suit automatiquement le nouveau rôle habilité |

---

## 3. Questions ouvertes

Aucune nouvelle question ouverte par cette révision. Ne bloque pas la suite du développement.
