# RÉVISION 2.7 — RETRAIT DU DROIT D'APPROVISIONNEMENT AU MAGASINIER

**Projet SKH** · 01/09/2026 · Complément à l'avenant v2

---

## 1. Décision — le magasinier perd `SAISIR_ENTREE_STOCK`/`MODIFIER_ANNULER_ENTREE_STOCK`, la secrétaire les reçoit

**Demande du porteur de projet (01/09/2026, verbatim) :** « le magasinier n'as pas le droit de faire
l'approvisionnement / si on clique sur le menu approvisionnement le magasinier doit juste voir les récentes
entrées de stock de ses produits ».

**Constat.** L'implémentation initiale (UC-M3-01/UC-M3-02) avait accordé `SAISIR_ENTREE_STOCK` et
`MODIFIER_ANNULER_ENTREE_STOCK` au magasinier (et à l'administrateur), sur le même patron par défaut que
`CREER_COMMANDE`/`CREER_SAISIR_INVENTAIRE` (« c'est lui qui connaît les besoins réels de son magasin »). Le
porteur de projet, en testant l'application, tranche à l'inverse pour l'approvisionnement : le magasinier ne
doit plus pouvoir créer, modifier ni annuler une entrée de stock — il reste uniquement lecteur de l'historique
de son propre magasin (déjà cloisonné, cf. §3).

**Qui hérite du droit retiré ?** Question posée explicitement au porteur de projet, qui a répondu :
**« L'admin + la secrétaire »** — même patron que `TRANSFERER_PRODUIT`/`CREER_MODIFIER_PRODUIT`
(docs/00_REVISION_v2.5_Permission_Transfert_Produit.md), pas « admin seul ».

**Décision retenue :**
- `Permission::SAISIR_ENTREE_STOCK` : `['ROLE_MAGASINIER', 'ROLE_ADMIN']` → `['ROLE_SECRETAIRE', 'ROLE_ADMIN']`
- `Permission::MODIFIER_ANNULER_ENTREE_STOCK` : `['ROLE_MAGASINIER', 'ROLE_ADMIN']` → `['ROLE_SECRETAIRE', 'ROLE_ADMIN']`

**Ce qui ne change pas.** `Permission::CONSULTER_HISTORIQUE_APPROVISIONNEMENTS` reste
`['ROLE_MAGASINIER', 'ROLE_SECRETAIRE', 'ROLE_ADMIN']` — le magasinier garde l'accès en lecture à l'écran
« Approvisionnements » du menu (`entree_stock_historique`), qui applique déjà le cloisonnement par magasin
(`PerimetreMagasinResolver`, vérifié avant cette révision : aucun changement de code nécessaire sur ce point,
seul le lien « Nouvelle entrée de stock » de cet écran était affiché sans contrôle de permission — corrigé
ci-dessous).

---

## 2. Documents et code mis à jour

| Fichier | Modification |
|---|---|
| **`src/Infrastructure/Security/PermissionVoter.php`** | `SAISIR_ENTREE_STOCK`/`MODIFIER_ANNULER_ENTREE_STOCK` déplacées vers `['ROLE_SECRETAIRE', 'ROLE_ADMIN']` |
| **`src/Infrastructure/Security/Permission.php`** | Docblock de `CONSULTER_HISTORIQUE_APPROVISIONNEMENTS` corrigé (renvoie vers ce document) |
| **`templates/approvisionnement/entrees/historique.html.twig`** | Lien « Nouvelle entrée de stock » désormais gaté par `is_granted('SAISIR_ENTREE_STOCK')` (n'était protégé par aucun contrôle avant cette révision — gap trouvé en préparant ce changement, pas introduit par lui) |
| **`tests/Unit/Security/PermissionVoterTest.php`** | Cas `SAISIR_ENTREE_STOCK`/`MODIFIER_ANNULER_ENTREE_STOCK` × Magasinier : `true` → `false` ; × Secrétaire : `false` → `true` |
| **`tests/Integration/EntreeStockControllerTest.php`** | Acteurs des tests de saisie/modification/annulation reportés de magasinier vers secrétaire ; deux nouveaux refus 403 pour le magasinier sur le formulaire de saisie et sur modifier/annuler ; les deux tests `testUnSecretaireEstRefuseSur...` inversés en parcours positifs ; les tests portant uniquement sur l'historique (lecture, cloisonnement) restent inchangés |
| **`docs/00_REVISION_v2.7_Retrait_Approvisionnement_Magasinier.md`** | Ce document |

---

## 3. Questions ouvertes

Aucune. Le cloisonnement par magasin de l'écran d'historique (déjà en place avant cette révision) satisfait
intégralement la seconde partie de la demande du porteur de projet.
