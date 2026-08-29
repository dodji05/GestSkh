# Écran de gestion des bons de livraison — Design

**Projet SKH** · 2026-08-29

## 1. Contexte et objectif

Aujourd'hui, un bon de livraison (BL) ne peut être consulté/modifié/supprimé qu'en connaissant son
identifiant (accès direct via `bon_livraison_resume`/`bon_livraison_modifier`/`bon_livraison_annuler`) ou
en retrouvant sa commande d'origine. Aucun écran ne liste TOUS les BL des 3 cas de vente (`ALC`/`SBC`/`VD`)
en un seul endroit.

Le porteur de projet demande un écran de gestion centralisé : tableau avec filtre date, et 4 actions par
ligne (Détails, Mettre à jour la facture, Modifier, Supprimer).

## 2. Périmètre

- Nouveau : écran de liste (`bon_livraison_liste`), action de mise à jour du n° de facture (nouveau use
  case léger), entrée de navigation.
- Réutilisation pure (aucune logique dupliquée) : écran de détail (`bon_livraison_resume`), modification
  (`bon_livraison_modifier`), suppression/annulation (`bon_livraison_annuler`) — tous trois déjà construits.
- Hors périmètre : aucun changement au mécanisme de modification/annulation existant, aucune nouvelle règle
  de retour/unité/valorisation/facturation (CLAUDE.md, « ne jamais élargir le périmètre »).

## 3. Écran de liste — `GET /bons-livraison` (route `bon_livraison_liste`)

**Permission** : `Permission::CONSULTER_DOCUMENTS_VENTE` (même population que `commande_liste`/
`bon_livraison_resume` : magasinier, secrétaire, admin).

**Repository** — nouvelle méthode `BonLivraisonRepository::listerTousVisiblesPar()` :

```php
public function listerTousVisiblesPar(
    PerimetreMagasin $perimetre,
    ?\DateTimeImmutable $dateDebut,
    ?\DateTimeImmutable $dateFin,
    ?int $limite = null,
    ?int $offset = null,
): array
```

- Même patron que `CommandeRepository::listerToutesVisiblesPar()`/`listerCandidatesEtatLivraisonVisiblesPar()` :
  `leftJoin('b.commande', 'c')->leftJoin('c.client', 'cl')->addSelect('c', 'cl')` (évite le N+1 sur
  `commande.numeroBonCommande`/`commande.client.nom` affichés sur chaque ligne).
- Filtre `DateLivraison BETWEEN :dateDebut AND :dateFin` (bornes incluses, `null` = pas de borne — même
  parsing que `RechercheVenteController::parseDateDebutDeJournee()`/`parseFinDeJournee()`).
- Tri `DateLivraison DESC`, puis `IDBonLivraison DESC` (ordre stable, même patron que
  `listerToutesVisiblesPar`).
- Pagination : `setMaxResults($limite)`/`setFirstResult($offset)` au niveau SQL, `$limite = TAILLE_PAGE + 1`
  demandé par le contrôleur pour détecter une page suivante sans `COUNT()` (même patron déjà en place
  partout ailleurs dans `CommandeController`).
- Visibilité filtrée en PHP après la requête, via une nouvelle méthode privée du repository (même rôle que
  `CommandeRepository::estVisiblePar()`, mais directement sur les champs propres du BL — pas besoin de
  repasser par la Commande, `BonLivraison.IDMagasin`/`isCommun()` sont déjà renseignés à la création) :
  administrateur → tout voit ; `peutVoirMagasin(bl.idMagasin)` → visible ; sinon, si `bl.commun`, visible si
  au moins une `LigneBL` porte un produit du périmètre (même logique que le filtrage ligne-à-ligne déjà fait
  dans `BonLivraisonController::annuler()`).

**Contrôleur** — `BonLivraisonController::liste()` (même classe que les autres actions BL) :
- `?page=`, `?date_debut=`, `?date_fin=` en query string.
- Calcule pour chaque ligne si le bouton "Mettre à jour la facture" est actif :
  `null === $bl->getNumFacture() || '' === trim($bl->getNumFacture())`.

**Template** — `templates/vente/bons-livraison/liste.html.twig` :
- Table AdminLTE (mêmes classes que `templates/vente/commandes/liste-gestion.html.twig`), colonnes : Date
  de livraison, N° bon de commande, N° bon de livraison, N° facture (`—` si vide), Client, Actions.
- Formulaire de filtre date (mêmes champs `date_debut`/`date_fin`, même bouton que
  `templates/vente/commandes/liste-par-etat.html.twig`).
- Pagination (même partiel/macro que les autres écrans de liste, si un partiel commun existe — sinon même
  balisage dupliqué que les autres écrans, cohérent avec l'existant).
- 4 boutons d'action par ligne : lien vers `bon_livraison_resume`, lien vers `bon_livraison_maj_facture`
  (désactivé si facture déjà renseignée — attribut `disabled`/classe grisée, PAS de lien cliquable dans ce
  cas), lien vers `bon_livraison_modifier`, lien vers `bon_livraison_annuler`.

**Navigation** — entrée ajoutée dans `_navigation.html.twig`, gate `is_granted('CONSULTER_DOCUMENTS_VENTE')`,
libellé « Bons de livraison », icône `bi-receipt` (à côté du sous-menu « Bons de commande » déjà existant).

## 4. Actions A/C/D — réutilisation pure

| Action | Route réutilisée | Rien à écrire |
|---|---|---|
| Détails | `bon_livraison_resume` | Écran de résumé déjà construit (Tâche 9, module écran-résumé-BL) |
| Modifier | `bon_livraison_modifier` | Mécanisme complet (snapshot/restockage/recréation) déjà câblé |
| Supprimer | `bon_livraison_annuler` | Idem, déjà le bouton « Annuler » existant sur `resume.html.twig` |

Ces 3 boutons sont de simples liens `<a href="{{ path(...) }}">` vers les routes existantes — aucun
contrôleur, use case ou template nouveau. Les redirections post-action existantes (vers `commande_livrables`/
`livraison_sans_bc_nouveau`/`vente_directe_nouveau`/`bon_livraison_resume` selon le cas) restent INCHANGÉES :
elles sont partagées avec d'autres points d'entrée (ex. le bouton « Modifier » déjà présent sur
`resume.html.twig`), les modifier casserait ces flux existants — hors périmètre de cette tâche.

## 5. Action B — mise à jour du n° de facture (nouveau, léger, exception documentée)

**Décision actée avec le porteur de projet** (2026-08-29) : ne PAS passer par le mécanisme lourd de
modification d'un BL validé (snapshot AuditLog + mouvements `ANNULATION_LIVRAISON` + suppression physique +
recréation). `NumFacture` est un champ purement administratif, sans lien avec le stock ni les quantités —
contrairement aux champs déjà couverts par le mécanisme lourd (lignes, dates de livraison touchant le calcul
de solde). Nouveau use case, `UPDATE` direct.

Cette décision est une **exception ciblée** au mécanisme CLAUDE.md « Modification d'un BL validé », du même
type que les exceptions déjà actées et documentées pour `user.IDMagasin` et `BonLivraison.NumProforma` — à
documenter explicitement comme telle dans ce spec (ce document) plutôt que passée sous silence.

### 5.1 `Application\Command\MettreAJourFactureBonLivraisonCommande` (DTO)

```php
final class MettreAJourFactureBonLivraisonCommande
{
    public function __construct(
        #[Assert\NotBlank(message: 'Veuillez saisir un numéro de facture.')]
        #[Assert\Length(max: 50, maxMessage: 'Le numéro de facture ne peut pas dépasser {{ limit }} caractères.')]
        public readonly ?string $numFacture,
    ) {
    }
}
```

Même patron de validation que `numFacture` dans `ValiderBonLivraisonCommande`/`ValiderVenteDirecteCommande`/
`ValiderLivraisonSansBonCommandeCommande` (`Assert\Length(max: 50)`), avec `Assert\NotBlank` en plus : ici la
saisie EST le numéro de facture (contrairement aux 3 DTO de création où c'est un champ optionnel parmi
d'autres).

### 5.2 `Application\UseCase\MettreAJourFactureBonLivraisonUseCase`

```php
final class MettreAJourFactureBonLivraisonUseCase
{
    public function execute(BonLivraison $bonLivraison, string $numFacture, string $utilisateur): BonLivraison
    {
        return $this->entityManager->wrapInTransaction(function () use ($bonLivraison, $numFacture, $utilisateur) {
            $numFactureActuel = $bonLivraison->getNumFacture();
            if (null !== $numFactureActuel && '' !== trim($numFactureActuel)) {
                throw NumeroFactureDejaRenseigneException::pourBonLivraison($bonLivraison->getNumBonLivraison());
            }

            $ancienneValeur = $bonLivraison->getNumFacture();
            $bonLivraison->setNumFacture($numFacture);

            $entree = $this->auditTrail->construire(
                action: Action::MODIFICATION,
                utilisateur: $utilisateur,
                application: self::APPLICATION, // 'SYMFONY'
                entite: 'BonLivraison',
                idEntite: $bonLivraison->getIdBonLivraison(),
                numDocument: $bonLivraison->getNumBonLivraison(),
                idMagasin: $bonLivraison->getIdMagasin(),
                motif: 'Mise à jour du numéro de facture',
                anciennesValeurs: ['numFacture' => $ancienneValeur],
                nouvellesValeurs: ['numFacture' => $numFacture],
            );

            $this->entityManager->persist($bonLivraison);
            $this->entityManager->persist($entree);
            $this->entityManager->flush();

            return $bonLivraison;
        });
    }
}
```

- Garde SERVEUR (pas seulement le bouton désactivé côté UI) : refuse si `NumFacture` déjà renseigné (`null`
  OU chaîne vide/blanche traitée comme « absent », demande explicite du porteur de projet) via une nouvelle
  exception `NumeroFactureDejaRenseigneException` (même patron que les autres exceptions métier du module
  vente, ex. `CommandeDejaLivreeException`).
- **`BonLivraison` n'implémente PAS `Audited`** : l'entité a déjà des écritures étage-1 explicites ailleurs
  (`ModifierAnnulerBonLivraisonUseCase::supprimerAvecAudit()`, `Action::SUPPRESSION`). L'implémenter en plus
  doublerait l'audit sur CE mécanisme existant à chaque suppression/recréation. Précédent inverse trouvé dans
  `ModifierMagasinierUseCase` (`Magasinier implements Audited`, donc PAS d'appel manuel à `AuditTrail` —
  même règle appliquée dans l'autre sens ici : `BonLivraison` n'implémente pas `Audited`, donc appel manuel
  obligatoire).
- `wrapInTransaction()` (CLAUDE.md règle 5 — une opération métier = une transaction unique, même sans
  mouvement de stock).

### 5.3 Message d'erreur — point à signaler, pas à trancher seul

Cette règle (refus si `NumFacture` déjà renseigné) n'existe dans **aucun document de la matrice**
(`docs/Lot2/07_Matrice_Regles_Metier.md`). Message proposé, cohérent avec le style de la matrice sans en
reprendre un existant mot pour mot : *« Ce bon de livraison a déjà un numéro de facture renseigné. »* — à
valider par le porteur de projet ; à verser dans la matrice dans un travail ultérieur si confirmé (hors
périmètre de cette tâche).

### 5.4 Contrôleur — `BonLivraisonController::majFacture()`

- Route `GET/POST /bons-livraison/{id}/facture`, nom `bon_livraison_maj_facture`.
- Résolution + cloisonnement + permission, même ordre que `modifier()`/`annuler()` :
  1. `find()` → 404 si absent.
  2. `CommandeRepository::estVisiblePar()` sur la commande liée → 404 si hors périmètre.
  3. `denyAccessUnlessGranted(Permission::MODIFIER_BL, $bonLivraison)` — même permission et même subject que
     le bouton « Modifier » (même contrôle « créateur ou admin », déjà câblé dans
     `PermissionVoter::voteModifierOuAnnulerBl()`).
  4. Garde supplémentaire propre à cette action : si `NumFacture` déjà renseigné, refuse (redirection avec
     flash d'erreur vers `bon_livraison_liste` — pas un 403/404, l'utilisateur a le droit d'être ici, c'est
     l'état du document qui l'interdit).
- GET : affiche le formulaire (numéro de facture actuel en lecture seule pour contexte — vide ici puisque le
  bouton n'est accessible que si absent —, un seul champ de saisie).
- POST : CSRF (même patron que `annuler()`, jeton `bon-livraison-maj-facture-{id}`), validation du DTO,
  appel du use case, flash de succès, redirection vers `bon_livraison_liste`.

### 5.5 Template — `templates/vente/bons-livraison/maj-facture.html.twig`

Un seul champ de saisie (numéro de facture), aucune autre information modifiable — conforme à la demande
explicite du porteur de projet (« Ne pas permettre de modifier d'autres informations du bon de livraison
depuis cet écran »). Mêmes classes AdminLTE que `templates/vente/bons-livraison/annuler.html.twig` (formulaire
minimal à un champ).

## 6. Gestion des valeurs null/vide/absente (RG explicite du porteur de projet)

- **Affichage** (colonne « N° facture » du tableau, et calcul du bouton actif) : `null` et chaîne vide/blanche
  après `trim()` sont traités IDENTIQUEMENT comme « absent ».
- **Garde serveur** (use case) : même règle, ne fait jamais confiance au seul état du bouton côté UI.
- **DTO de saisie** (`MettreAJourFactureBonLivraisonCommande`) : `Assert\NotBlank` empêche déjà l'envoi d'une
  valeur vide/blanche depuis CE formulaire — mais la garde serveur ci-dessus reste nécessaire pour le cas
  où `NumFacture` a été renseigné entre-temps par un autre acteur (concurrence, pas de verrou pessimiste ici
  — TOCTOU accepté : conséquence limitée à un écrasement d'un numéro de facture par un autre, pas un
  problème de stock/cohérence, contrairement aux verrous déjà en place sur `Commande`/`Stock`).

## 7. Tests

- `BonLivraisonRepositoryListeTest` (ou fichier équivalent) : visibilité par périmètre (cloisonnement,
  commun ligne-à-ligne), filtre date, pagination — même gabarit que
  `tests/Integration/CommandeRepositoryEtatLivraisonTest.php`.
- `BonLivraisonControllerListeTest` (ou ajout à un fichier existant) : accès HTTP, colonnes affichées, état
  du bouton « Mettre à jour la facture » selon `NumFacture` (null/vide/renseigné).
- `MettreAJourFactureBonLivraisonUseCaseTest` : succès (numFacture absent → renseigné), refus si déjà
  renseigné (exception + message), entrée `AuditLog` correcte (anciennes/nouvelles valeurs, action, motif),
  absence de double-audit (vérifier qu'une seule entrée `AuditLog` est créée par l'opération).
- Test HTTP sur la route `bon_livraison_maj_facture` : CSRF, validation DTO (vide → 422/réaffichage, > 50
  caractères → refus), cloisonnement magasin (404 hors périmètre), permission (`MODIFIER_BL`, créateur vs
  admin vs tiers), redirection + flash après succès, bouton réellement inactif après coup (re-GET de la
  liste).

## 8. Points explicitement hors périmètre

- Aucune modification des routes/redirections/mécanismes existants de `bon_livraison_resume`/
  `bon_livraison_modifier`/`bon_livraison_annuler`.
- Aucun ajout du message d'erreur au document de référence (07_Matrice_Regles_Metier.md) — signalé au
  porteur de projet, pas tranché ici.
- Aucun verrou pessimiste sur la mise à jour de `NumFacture` (TOCTOU accepté, justifié §6).
