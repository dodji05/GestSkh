# CATALOGUE DES DOCUMENTS MÉTIER
**Projet SKH — Réécriture WinDev → Symfony 8** · Version 1.0 — Lot 2 · Statut : Soumis à validation

Pour chaque document : objectif, rôle, données principales, états, cycle de vie, validations, impact sur le stock, impact sur les autres documents, règles d'annulation et de modification.

---

## 1. BON DE COMMANDE (BC) — table `Commande` + `LigneCde`

**Objectif.** Enregistrer l'engagement d'un client : ce qui est commandé, par qui, quand, dans quel magasin.

**Rôle métier.** Document d'intention. Il ne constate aucun flux physique. Selon le cas d'usage, il est **saisi par l'utilisateur** (Cas 1, SLC) ou **généré automatiquement** par le système à partir d'un bon de livraison (Cas 2 = SBC, Cas 3 = VD), afin que tout BL possède un BC — cohérence métier structurelle.

**Données principales.** N° de bon de commande (réel ou provisoire), client, date de commande, type (VD/SLC/SBC/ALC), magasin, indicateur `commun`, flags Esttraite/EstCompleted/EstRegularise, date de régularisation, référence du BL, lignes (produit, référence, libellé figé, quantité commandée).

**États.** `ENREGISTREE` · `PARTIELLEMENT_LIVREE` · `TOTALEMENT_LIVREE` (axe livraison) — `AUTO_EN_ATTENTE_REGULARISATION` · `REGULARISEE` (axe régularisation). Les deux axes sont indépendants.

**Cycle de vie.**
- *Cas 1 / SLC* : création manuelle → (livraisons successives) → totalement livrée.
- *Cas 2 (SBC)* : création automatique avec n° provisoire → en attente → **régularisation manuelle** (saisie du vrai numéro) → régularisée.
- *Cas 3 (VD)* : création automatique → **auto-régularisée immédiatement**, aucune action attendue.

**Validations.**
| # | Contrôle |
|---|---|
| V1 | Client obligatoire |
| V2 | Au moins une ligne |
| V3 | Quantité commandée entière > 0 |
| V4 | Magasin obligatoire ; produits d'un seul magasin sauf `commun = 1` |
| V5 | Type cohérent avec le menu d'entrée (jamais saisi librement) |
| V6 | À la régularisation : numéro réel obligatoire, différent du numéro provisoire |

**Impact sur le stock.** **Aucun, en toute circonstance** — y compris à la régularisation. Invariant fondamental.

**Impact sur les autres documents.** Génère (Cas 1) ou est généré par (Cas 2/3) un bon de livraison. Porte `RefBonLivraison` = numéro du dernier BL émis. La suppression d'un BC entraîne en cascade celle de ses lignes **et de ses BL** (contrainte existante) — d'où la règle d'annulation ci-dessous.

**Règles d'annulation.** Suppression **interdite** dès qu'un BL validé est rattaché (le CASCADE détruirait un document ayant impacté le stock sans restockage). Suppression possible uniquement pour un BC sans BL, par un utilisateur habilité, avec snapshot d'audit préalable.

**Règles de modification.** Libre tant qu'aucune livraison n'existe. Ensuite : la quantité commandée d'un produit ne peut pas être réduite en dessous du cumul déjà livré. Le numéro d'un BC auto-généré ne se modifie que par la régularisation (Cas 2). Un BC auto-régularisé (Cas 3) n'est pas modifiable manuellement.

---

## 2. BON DE LIVRAISON (BL) — table `BonLivraison` + `LigneBL`

**Objectif.** Constater la sortie physique de marchandise vers un client.

**Rôle métier.** **Seul document qui décrémente le stock.** Il matérialise la livraison réelle, qui peut être partielle par rapport à la commande.

**Données principales.** N° de BL (unique), client, date de livraison, commande d'origine, n° de facture (référence **externe**), magasin, indicateur `commun`, observations, lignes (produit, référence, libellé figé, quantité livrée).

**États.** `PREREMPLI` (transitoire, avant confirmation) → `VALIDE`. Il n'existe pas de BL brouillon persisté : tout BL présent en base a impacté le stock.

**Cycle de vie.**
- *Cas 1* : prérempli par le système depuis le BC (quantités = restant à livrer) → ajusté → validé. Plusieurs BL possibles pour une même commande.
- *Cas 2 / 3* : saisi directement, le BC étant créé automatiquement dans la même transaction.
- *Modification* : suppression physique et recréation (mécanisme dédié) — l'histoire survit dans les mouvements et l'audit.

**Validations.**
| # | Contrôle | Type |
|---|---|---|
| V1 | Client et date obligatoires | Bloquant |
| V2 | Au moins une ligne, quantité entière > 0 | Bloquant |
| V3 | **Cumul livré ≤ commandé** par couple (commande, produit), tous BL confondus | Bloquant |
| V4 | **Stock suffisant** : QtéEnStock ≥ quantité livrée pour chaque produit | Bloquant (comportement WinDev reconduit) |
| V5 | N° de BL unique | Bloquant |
| V6 | Produits d'un seul magasin sauf `commun = 1` | Bloquant |

**Impact sur le stock.** À la validation : un mouvement `LIVRAISON` (sortie) par ligne, décrément de `QtéEnStock`, dans la transaction du document. À l'annulation ou à la modification : mouvements `ANNULATION_LIVRAISON` (entrée) restituant les quantités initiales.

**Impact sur les autres documents.** Fait avancer l'état de la commande liée (partiellement/totalement livrée) et alimente `RefBonLivraison`. Crée le BC lié dans les Cas 2 et 3. Le `NumFacture` pointe vers un système de facturation externe : jamais généré ici, toujours reporté en cas de recréation.

**Règles d'annulation.** Autorisée avec droit spécifique : snapshot d'audit → mouvements de restockage → suppression physique. La commande revient à l'état antérieur. L'annulation est refusée si elle est rendue impossible par une contrainte de cohérence (cas rare, documenté).

**Règles de modification.** Un BL validé **est modifiable**, exclusivement par le mécanisme en cinq étapes : ① snapshot intégral en audit, ② mouvements d'annulation (restockage), ③ suppression physique (cascade sur les lignes), ④ recréation avec les nouvelles valeurs (numéro réutilisé, facture reportée), ⑤ mouvements de livraison des nouvelles quantités. Le tout en **une seule transaction**. Les contrôles V3 et V4 s'appliquent aux nouvelles quantités.

---

## 3. ENTRÉE DE STOCK — table `EntréeStock` + `LigneEntreStock`

**Objectif.** Constater la réception de marchandise en provenance d'un fournisseur.

**Rôle métier.** **Seul document qui incrémente le stock** en fonctionnement normal (hors annulations, ajustements d'inventaire et initialisation).

**Données principales.** Référence de livraison (unique), fournisseur, date d'approvisionnement, magasin, lignes (produit, référence, libellé figé, quantité reçue).

**États.** `VALIDE` (tout enregistrement en base a impacté le stock) · `SUPPRIMEE` (état terminal virtuel après annulation).

**Cycle de vie.** Saisie → validation (impact stock immédiat) → éventuellement modification ou annulation par mécanisme compensé.

**Validations.**
| # | Contrôle |
|---|---|
| V1 | Fournisseur, magasin et date obligatoires |
| V2 | Référence de livraison unique |
| V3 | Au moins une ligne, quantité entière > 0 (les quantités négatives de l'historique sont proscrites) |
| V4 | Produits appartenant au magasin sélectionné |

**Impact sur le stock.** À la validation : mouvement `APPROVISIONNEMENT` (entrée) par ligne, incrément de `QtéEnStock`. À l'annulation : `ANNULATION_APPROVISIONNEMENT` (sortie).

**Impact sur les autres documents.** Aucun lien direct avec les documents de vente. Alimente le stock consommé par les BL.

**Règles d'annulation.** Refusée si le restockage inverse rendrait un stock négatif (marchandise déjà revendue) : message précisant le produit et la quantité en cause, orientation vers une compensation commentée.

**Règles de modification.** Même mécanisme que le BL, **sous réserve de confirmation** que l'application actuelle le permet (question PC3 / Q5).

---

## 4. INVENTAIRE — tables `Inventaire` + `LigneInventaire` *(nouveau)*

**Objectif.** Confronter le stock informatique au stock physique d'un magasin et corriger les écarts de façon tracée.

**Rôle métier.** Document de contrôle et **document source des ajustements**. Il donne un justificatif à toute correction de stock, ce qui n'existait pas jusqu'ici.

**Données principales.** N° d'inventaire, magasin, date, statut, créateur, valideur, lignes (produit, quantité théorique, quantité comptée, écart, commentaire).

**États.** `EN_COURS` → `VALIDE` (terminal) ou `ANNULE` (terminal).

**Cycle de vie.** Création (peuplement des lignes, quantité théorique figée) → comptage progressif (stock non gelé, ventes possibles) → validation (recalcul des théoriques, génération des ajustements) → immuable.

**Validations.**
| # | Contrôle |
|---|---|
| V1 | Un seul inventaire en cours par magasin |
| V2 | Un produit ne figure qu'une fois ; produits du magasin uniquement |
| V3 | Quantité comptée ≥ 0 |
| V4 | **Commentaire obligatoire sur toute ligne en écart** |
| V5 | Validation par un utilisateur habilité |

**Impact sur le stock.** À la validation uniquement : mouvement `AJUSTEMENT_INVENTAIRE` par ligne en écart (entrée si positif, sortie si négatif), `QtéEnStock := QtéComptée`. Les lignes non comptées sont ignorées.

**Impact sur les autres documents.** Aucun. Il ne modifie ni les commandes ni les livraisons ; il ne fait que rectifier le stock.

**Règles d'annulation.** Possible tant que le statut est `EN_COURS` : aucun impact stock, lignes conservées pour trace. Un inventaire validé ne s'annule pas.

**Règles de modification.** Libre tant qu'il est en cours. Un inventaire validé est **immuable** : une erreur se corrige par un nouvel inventaire ou un mouvement de compensation commenté.

---

## 5. MOUVEMENT DE STOCK — table `MouvementStock` *(nouveau)*

**Objectif.** Enregistrer, de façon définitive et vérifiable, chaque variation du stock.

**Rôle métier.** **Source officielle de vérité** de l'évolution des stocks. Ce n'est pas un document saisi : c'est la conséquence automatique d'un document validé (ou d'une compensation explicite).

**Données principales.** Produit, magasin (déduit du produit), type, sens, quantité, origine, document source (type, identifiant, ligne, numéro conservé), tiers (client ou fournisseur, avec nom figé), stock avant, stock après, mouvement compensé le cas échéant, commentaire, utilisateur, horodatage.

**États.** **Aucun** : un mouvement existe et est définitif. Il peut seulement être *référencé* ultérieurement par un mouvement de compensation.

**Cycle de vie.** Création (unique événement) → jamais modifié, jamais supprimé.

**Validations.** Quantité strictement positive ; cohérence sens/type ; stock après = stock avant ± quantité ; continuité de la chaîne par produit ; stock après jamais négatif ; commentaire obligatoire pour les compensations et les ajustements en écart.

**Impact sur le stock.** Par définition : il **est** la variation, appliquée à `QtéEnStock` dans la même transaction.

**Impact sur les autres documents.** Aucun impact ascendant. Il conserve le numéro de son document source, ce qui lui permet de survivre à la suppression de celui-ci — mécanisme clé de traçabilité des BL modifiés.

**Règles d'annulation et de modification.** **Aucune.** Toute correction passe par un mouvement inverse de type `COMPENSATION` référençant le mouvement corrigé (contre-passation). L'immuabilité est garantie applicativement et par privilèges SQL (INSERT/SELECT uniquement).

---

## 6. JOURNAL D'AUDIT — table `AuditLog` *(nouveau)*

**Objectif.** Répondre, pour toute opération : qui, quoi, quand, où, pourquoi, avec quelles anciennes et nouvelles valeurs.

**Rôle métier.** Piste d'audit transverse, non métier au sens strict, mais **exigence structurante du projet**.

**Données principales.** Horodatage, utilisateur, session, action, entité et identifiant, numéro de document, magasin, motif, anciennes valeurs (JSON), nouvelles valeurs (JSON).

**États.** Aucun. Enregistrement unique et définitif.

**Cycle de vie.** Écriture automatique, dans la transaction de l'opération auditée. Jamais de mise à jour.

**Impact sur le stock.** Aucun.

**Impact sur les autres documents.** Aucun — mais il conserve le **snapshot complet** des documents supprimés (en-tête et lignes), ce qui permet de reconstituer un BL disparu.

**Règles d'annulation et de modification.** **Aucune.** Immuabilité garantie applicativement et par privilèges SQL. Aucune purge : archivage possible, jamais de suppression.

---

## 7. PANIER DE SAISIE — table `ProduitSelectionne` *(existant, technique)*

**Objectif.** Stocker temporairement les produits sélectionnés pendant la constitution d'un document.

**Rôle.** Table **technique**, sans valeur métier ni traçabilité. Aucun état, aucun impact stock, aucun audit.

**Point d'attention.** Elle est globale (pas de notion d'utilisateur ni de session) : acceptable en mono-poste WinDev, risqué en web multi-session. La nouvelle application privilégiera la session Symfony ; l'écriture dans cette table ne sera maintenue que si la coexistence avec WinDev l'exige pendant la transition (décision au Lot 3).

---

## 8. TABLEAU DE SYNTHÈSE

| Document | Impact stock | Sens | Modifiable | Supprimable | Immuable |
|---|---|---|---|---|---|
| Bon de commande | Aucun | — | Oui (sous conditions) | Seulement sans BL | Non |
| Bon de livraison | **Oui** | Sortie | Oui (par suppression/recréation) | Oui (avec restockage) | Non |
| Entrée de stock | **Oui** | Entrée | À confirmer (PC3) | Oui (avec contrôle) | Non |
| Inventaire | **Oui** (à la validation) | Entrée ou sortie | Tant qu'en cours | Tant qu'en cours (annulation) | Une fois validé |
| Mouvement de stock | **Est** la variation | E / S | **Non** | **Non** | **Oui** |
| Journal d'audit | Aucun | — | **Non** | **Non** | **Oui** |
| Panier de saisie | Aucun | — | Oui | Oui | Non |
