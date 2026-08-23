# Liste de gestion des bons de commande — Plan d'implémentation

> **Pour les agents exécutants :** utiliser superpowers:subagent-driven-development pour exécuter ce plan tâche
> par tâche (implémenteur → revue → correction → revue finale de branche).

**Goal:** Créer un écran listant tous les bons de commande de Cas 1 (ALC) et Cas 2 (SBC) avec les actions
adaptées à leur type/état (générer le BL, voir détails, modifier, régulariser, supprimer), implémenter la
suppression d'un BC (RG-VTE-12, jamais codée jusqu'ici), et rendre l'écran de régularisation déjà existant
accessible depuis le menu avec un lien de détails.

**Architecture:** Nouveau `SupprimerCommandeUseCase` (patron `SupprimerProduitUseCase`, transaction via
`wrapInTransaction()` — le contrôleur ne réaffiche jamais de formulaire après ce refus, juste un flash + redirection,
contrairement à `CreerCommandeUseCase`/`ModifierCommandeUseCase`). Nouvelle méthode de repository
`CommandeRepository::listerToutesVisiblesPar()` (même patron de cloisonnement que `listerNonSolderesVisiblesPar()`).
Un nouveau contrôleur d'action ajouté à `CommandeController` (liste + suppression) et deux petites retouches sur
l'existant (nav, template de régularisation).

**Tech Stack:** Symfony 8.1 / Doctrine ORM, Twig, patrons déjà établis dans ce module (voir
`docs/superpowers/specs/2026-08-23-liste-gestion-bons-commande-design.md`).

## Global Constraints

- CLAUDE.md règle 3 : aucune logique métier dans les contrôleurs — la règle RG-VTE-12 est portée entièrement par
  `SupprimerCommandeUseCase`.
- CLAUDE.md règle 6 : `AuditLog` est immuable — le snapshot de suppression se fait AVANT le `remove()`, jamais de
  correction a posteriori.
- CLAUDE.md règle 7 : toute écriture Symfony porte `Application = 'SYMFONY'`.
- CLAUDE.md règle 8 : le message de refus de suppression est EXACTEMENT celui de la matrice (RG-VTE-12,
  `docs/Lot2/07_Matrice_Regles_Metier.md:47`) : « Ce bon de commande a {n} livraison(s). Annulez-les d'abord. »
- Cloisonnement par magasin : toute action par ID (détails déjà existant, suppression nouvelle) vérifie
  `CommandeRepository::estVisiblePar()` AVANT toute écriture — 404 si hors périmètre, jamais 403 (ne révèle pas
  l'existence de la commande).
- Périmètre de la liste : types `ALC` et `SBC` uniquement (`VD` exclu, déjà soldé à la création).
- Un test d'intégration est requis pour la suppression (RG-VTE-12) — c'est une NOUVELLE règle métier serveur,
  contrairement au lot précédent (UI de saisie) qui n'en demandait pas.

---

## Vue d'ensemble des fichiers

```
src/Domain/Exception/
└── CommandeADesLivraisonsException.php     # NOUVEAU

src/Application/UseCase/
└── SupprimerCommandeUseCase.php            # NOUVEAU

src/Infrastructure/Repository/
├── BonLivraisonRepository.php              # + compterPourCommande()
└── CommandeRepository.php                  # + listerToutesVisiblesPar()

src/Controller/Vente/
└── CommandeController.php                  # + liste(), + supprimer()

templates/vente/commandes/
└── liste-gestion.html.twig                 # NOUVEAU

templates/vente/regularisation/
└── liste.html.twig                         # + lien "Voir détails"

templates/
└── _navigation.html.twig                   # + 2 entrées (commande_liste, regularisation_liste)

tests/Integration/
└── CommandeControllerTest.php              # + tests de suppression (RG-VTE-12)
```

---

## Task 1 — `SupprimerCommandeUseCase` (RG-VTE-12) + repository

**Files:**
- Create: `src/Domain/Exception/CommandeADesLivraisonsException.php`
- Create: `src/Application/UseCase/SupprimerCommandeUseCase.php`
- Modify: `src/Infrastructure/Repository/BonLivraisonRepository.php`

**Interfaces:**
- Produces: `BonLivraisonRepository::compterPourCommande(Commande $commande): int`.
- Produces: `CommandeADesLivraisonsException::pour(int $nombreLivraisons): self`, message
  `"Ce bon de commande a {n} livraison(s). Annulez-les d'abord."` (remplace `{n}` par la valeur réelle).
- Produces: `SupprimerCommandeUseCase::execute(Commande $commande, string $utilisateur): void`.
- Consumes (déjà existants, ne pas modifier) : `LigneCdeRepository::findBy(['commande' => $commande])`,
  `AuditTrail::construire()`, `Action::SUPPRESSION`.

- [ ] **Step 1 : ajouter `compterPourCommande()` à `BonLivraisonRepository`**

Ajoute cette méthode à la fin de la classe :

```php
    /**
     * RG-VTE-12 : nombre de bons de livraison rattachés à ce BC — un ALC
     * peut être livré plusieurs fois (Σ livré ≤ Σ commandé par produit,
     * CLAUDE.md), le décompte doit donc rester un NOMBRE, pas un booléen
     * d'existence, pour produire le message exact de la matrice.
     */
    public function compterPourCommande(Commande $commande): int
    {
        return (int) $this->createQueryBuilder('b')
            ->select('COUNT(b.idBonLivraison)')
            ->andWhere('b.commande = :commande')
            ->setParameter('commande', $commande)
            ->getQuery()
            ->getSingleScalarResult();
    }
```

- [ ] **Step 2 : créer l'exception**

```php
<?php

declare(strict_types=1);

namespace App\Domain\Exception;

/**
 * RG-VTE-12 (docs/Lot2/07_Matrice_Regles_Metier.md:47) : un bon de commande
 * ayant au moins un bon de livraison rattaché ne peut pas être supprimé —
 * refus BLOQUANT, avant toute écriture. Message exact de la matrice
 * (CLAUDE.md règle 8).
 */
final class CommandeADesLivraisonsException extends \DomainException
{
    public static function pour(int $nombreLivraisons): self
    {
        return new self(sprintf(
            'Ce bon de commande a %d livraison(s). Annulez-les d\'abord.',
            $nombreLivraisons,
        ));
    }
}
```

- [ ] **Step 3 : créer `SupprimerCommandeUseCase`**

```php
<?php

declare(strict_types=1);

namespace App\Application\UseCase;

use App\Domain\Entity\Commande;
use App\Domain\Exception\CommandeADesLivraisonsException;
use App\Infrastructure\Audit\Action;
use App\Infrastructure\Audit\AuditTrail;
use App\Infrastructure\Repository\BonLivraisonRepository;
use App\Infrastructure\Repository\LigneCdeRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * RG-VTE-12 — suppression d'un bon de commande (Cas 1 `ALC` ou Cas 2
 * `SBC`), tant qu'aucun bon de livraison n'y est rattaché.
 *
 * Contrôle de permission (`Permission::SUPPRIMER_COMMANDE_SANS_BL`) fait
 * par le contrôleur, jamais ici (CLAUDE.md règle 3, même philosophie que
 * `SupprimerProduitUseCase`).
 *
 * `wrapInTransaction()` — PAS le patron manuel `beginTransaction()`/
 * `commit()`/`rollBack()` de `CreerCommandeUseCase`/`ModifierCommandeUseCase` :
 * cette action n'a jamais besoin de réafficher un formulaire dans la MÊME
 * requête après un refus (le contrôleur fait un flash + redirection, comme
 * `ProduitController::supprimer()`) — même patron exact que
 * `SupprimerProduitUseCase`.
 */
final class SupprimerCommandeUseCase
{
    /** CLAUDE.md règle 7 : toute écriture Symfony est signée SYMFONY. */
    private const APPLICATION = 'SYMFONY';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly BonLivraisonRepository $bonLivraisonRepository,
        private readonly LigneCdeRepository $ligneCdeRepository,
        private readonly AuditTrail $auditTrail,
    ) {
    }

    /**
     * @throws CommandeADesLivraisonsException RG-VTE-12 : rien n'est écrit
     *                                          si un ou plusieurs BL sont
     *                                          rattachés.
     */
    public function execute(Commande $commande, string $utilisateur): void
    {
        $this->entityManager->wrapInTransaction(function () use ($commande, $utilisateur): void {
            // Le comptage est vérifié AVANT tout remove() : un total > 0 ne
            // doit rien écrire, ni suppression ni audit — même garde-fou que
            // SupprimerProduitUseCase::execute() pour RG-REF-06.
            $nombreLivraisons = $this->bonLivraisonRepository->compterPourCommande($commande);

            if ($nombreLivraisons > 0) {
                throw CommandeADesLivraisonsException::pour($nombreLivraisons);
            }

            // Snapshot AVANT suppression physique (RG-AUD-04, en-tête +
            // lignes) : une fois la commande supprimée, plus rien ne peut
            // être relu depuis la base.
            $lignesAudit = [];
            foreach ($this->ligneCdeRepository->findBy(['commande' => $commande]) as $ligne) {
                $lignesAudit[(string) $ligne->getProduit()?->getIdProduit()] = $ligne->getQuantite();
            }

            $anciennesValeurs = [
                'idClient' => $commande->getClient()?->getIdClient(),
                'type' => $commande->getType(),
                'numeroBonCommande' => $commande->getNumeroBonCommande(),
                'dateCommande' => $commande->getDateCommande()?->format('Y-m-d'),
                'commun' => $commande->isCommun(),
                'lignes' => $lignesAudit,
            ];

            $entree = $this->auditTrail->construire(
                action: Action::SUPPRESSION,
                utilisateur: $utilisateur,
                application: self::APPLICATION,
                entite: 'Commande',
                idEntite: $commande->getIdCommande(),
                numDocument: $commande->getNumeroBonCommande(),
                idMagasin: $commande->getIdMagasin(),
                anciennesValeurs: $anciennesValeurs,
            );

            $this->entityManager->persist($entree);
            $this->entityManager->flush();

            // Cascade base sur LigneCde déjà en place (dictionnaire des
            // données) — pas de suppression manuelle des lignes nécessaire.
            $this->entityManager->remove($commande);
            $this->entityManager->flush();
        });
    }
}
```

- [ ] **Step 4 : vérification manuelle**

```bash
export PATH="/Applications/MAMP/bin/php/php8.4.17/bin:$PATH"
bash /Applications/MAMP/bin/startMysql.sh
php bin/console lint:container
```

Pas de vérification fonctionnelle complète possible avant la Tâche 2 (aucun contrôleur ne consomme encore ce use
case) — noter dans le rapport que la vérification bout-en-bout est différée à la Tâche 2.

- [ ] **Step 5 : commit**

```bash
git add src/Domain/Exception/CommandeADesLivraisonsException.php src/Application/UseCase/SupprimerCommandeUseCase.php src/Infrastructure/Repository/BonLivraisonRepository.php
git commit -m "feat(vente): SupprimerCommandeUseCase — RG-VTE-12 (BC avec livraisons non supprimable)"
```

---

## Task 2 — Écran de liste de gestion des BC (Cas 1 + Cas 2) + action de suppression câblée

**Files:**
- Modify: `src/Infrastructure/Repository/CommandeRepository.php`
- Modify: `src/Controller/Vente/CommandeController.php`
- Create: `templates/vente/commandes/liste-gestion.html.twig`

**Interfaces:**
- Consumes: `SupprimerCommandeUseCase::execute()` (Tâche 1), `EtatCommandeCalculateur::etatLivraison()` (déjà
  existant), `Commande::estEnAttenteDeRegularisation()` (déjà existant).
- Produces: route `GET /commandes` (nom `commande_liste`), route `POST /commandes/{id}/supprimer` (nom
  `commande_supprimer`).
- Produces: `CommandeRepository::listerToutesVisiblesPar(PerimetreMagasin $perimetre, array $typesInclus = ['ALC', 'SBC']): array`.

- [ ] **Step 1 : ajouter `listerToutesVisiblesPar()` à `CommandeRepository`**

Ajoute cette méthode juste après `listerNonSolderesVisiblesPar()` (même fichier, même patron de cloisonnement —
retour anticipé `[]`, puis filtrage PHP via `estVisiblePar()` déjà existante dans ce même fichier, pour couvrir
les documents `commun`) :

```php
    /**
     * Liste de gestion (UI, pas UC-M4-08 qui a son propre écran de
     * recherche avancée `RechercheVenteController`) : tous les BC visibles
     * des types indiqués, triés du plus récent au plus ancien. `VD` exclu
     * par défaut (Cas 3, déjà soldé et auto-régularisé à la création — voir
     * la spec de ce lot).
     *
     * @param list<string> $typesInclus
     *
     * @return list<Commande>
     */
    public function listerToutesVisiblesPar(PerimetreMagasin $perimetre, array $typesInclus = ['ALC', 'SBC']): array
    {
        if (!$perimetre->estAdministrateur && [] === $perimetre->idsMagasinsVisibles) {
            return [];
        }

        /** @var list<Commande> $commandes */
        $commandes = $this->createQueryBuilder('c')
            ->andWhere('c.type IN (:types)')
            ->setParameter('types', $typesInclus)
            ->orderBy('c.dateCommande', 'DESC')
            ->getQuery()
            ->getResult();

        return array_values(array_filter(
            $commandes,
            fn (Commande $commande): bool => $this->estVisiblePar($commande, $perimetre),
        ));
    }
```

- [ ] **Step 2 : ajouter l'action `liste()` à `CommandeController`**

Ajoute les imports nécessaires (`EtatCommandeCalculateur` déjà importé, ajoute
`use App\Application\UseCase\SupprimerCommandeUseCase;`, `use App\Domain\Exception\CommandeADesLivraisonsException;`),
puis cette action (par exemple juste avant `listerLivrables()`) :

```php
    /**
     * Écran de gestion : tous les BC de Cas 1 (`ALC`) et Cas 2 (`SBC`)
     * visibles par l'utilisateur, avec les actions adaptées à leur
     * type/état — docs/superpowers/specs/2026-08-23-liste-gestion-bons-commande-design.md.
     * Distinct de `listerLivrables()` (non soldés `ALC` uniquement, un seul
     * lien) et de `RechercheVenteController::liste()` (recherche avancée en
     * lecture seule, UC-M4-08) : cet écran est le point d'entrée quotidien
     * de gestion (voir, modifier, générer le BL, régulariser, supprimer).
     */
    #[Route('/commandes', name: 'commande_liste', methods: ['GET'])]
    public function liste(
        CommandeRepository $commandeRepository,
        EtatCommandeCalculateur $etatCommandeCalculateur,
        PerimetreMagasinResolver $perimetreMagasinResolver,
    ): Response {
        $this->denyAccessUnlessGranted(Permission::CONSULTER_DOCUMENTS_VENTE);

        /** @var User $utilisateur */
        $utilisateur = $this->getUser();
        $perimetre = $perimetreMagasinResolver->pour($utilisateur);

        $commandes = $commandeRepository->listerToutesVisiblesPar($perimetre);

        $etatsLivraison = [];
        foreach ($commandes as $commande) {
            $etatsLivraison[(string) $commande->getIdCommande()] = $etatCommandeCalculateur->etatLivraison($commande);
        }

        return $this->render('vente/commandes/liste-gestion.html.twig', [
            'commandes' => $commandes,
            'etatsLivraison' => $etatsLivraison,
        ]);
    }

    /**
     * RG-VTE-12 — suppression d'un BC sans livraison rattachée. Même patron
     * exact que `ProduitController::supprimer()` : le contrôleur charge la
     * commande, vérifie CSRF + cloisonnement, traduit l'exception métier en
     * flash, jamais de réaffichage de formulaire (CLAUDE.md règle 3).
     */
    #[Route('/commandes/{id}/supprimer', name: 'commande_supprimer', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function supprimer(
        string $id,
        Request $request,
        CommandeRepository $commandeRepository,
        SupprimerCommandeUseCase $useCase,
        PerimetreMagasinResolver $perimetreMagasinResolver,
    ): Response {
        $this->denyAccessUnlessGranted(Permission::SUPPRIMER_COMMANDE_SANS_BL);

        $commande = $commandeRepository->find($id);

        if (!$commande instanceof Commande) {
            throw $this->createNotFoundException('Commande introuvable.');
        }

        /** @var User $utilisateur */
        $utilisateur = $this->getUser();
        $perimetre = $perimetreMagasinResolver->pour($utilisateur);

        if (!$commandeRepository->estVisiblePar($commande, $perimetre)) {
            throw $this->createNotFoundException('Commande introuvable.');
        }

        if (!$this->isCsrfTokenValid('commande-supprimer-'.$id, (string) $request->request->get('_csrf_token'))) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }

        try {
            $useCase->execute($commande, $utilisateur->getUserIdentifier());

            $this->addFlash('success', 'Bon de commande supprimé.');
        } catch (CommandeADesLivraisonsException $exception) {
            $this->addFlash('danger', $exception->getMessage());
        }

        return $this->redirectToRoute('commande_liste');
    }
```

- [ ] **Step 3 : créer le template `liste-gestion.html.twig`**

```twig
{% extends 'base.html.twig' %}

{% block title %}Bons de commande{% endblock %}

{% block body %}
    <h1>Bons de commande</h1>

    {% for type, messages in app.flashes %}
        {% for message in messages %}
            <div class="alert alert-{{ type == 'success' ? 'success' : (type == 'danger' ? 'danger' : 'info') }}">{{ message }}</div>
        {% endfor %}
    {% endfor %}

    <table class="table">
        <thead>
            <tr>
                <th>N° de BC</th>
                <th>Date</th>
                <th>Client</th>
                <th>Magasin</th>
                <th>Type</th>
                <th>État</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
            {% for commande in commandes %}
                {% set etatLivraison = etatsLivraison[commande.idCommande] %}
                {% set enAttenteRegularisation = commande.estEnAttenteDeRegularisation is defined ? commande.estEnAttenteDeRegularisation() : (commande.type == 'SBC' and not commande.estRegularise) %}
                <tr>
                    <td>{{ commande.numeroBonCommande ?? '—' }}</td>
                    <td>{{ commande.dateCommande ? commande.dateCommande|date('d/m/Y') : '—' }}</td>
                    <td>{{ commande.client ? commande.client.nom : '—' }}</td>
                    <td>{{ commande.idMagasin }}{{ commande.commun ? ' (commun)' : '' }}</td>
                    <td>{{ commande.type }}</td>
                    <td>
                        {% if commande.type == 'ALC' %}
                            {{ etatLivraison }}
                        {% else %}
                            {{ enAttenteRegularisation ? 'EN_ATTENTE_REGULARISATION' : 'REGULARISE' }}
                        {% endif %}
                    </td>
                    <td>
                        {% if commande.type == 'ALC' and etatLivraison != 'TOTALEMENT_LIVREE' and is_granted('VALIDER_BL') %}
                            <a href="{{ path('bon_livraison_preparer', { id: commande.idCommande }) }}">Générer le BL</a>
                        {% endif %}

                        {% if is_granted('CONSULTER_DOCUMENTS_VENTE') %}
                            <a href="{{ path('vente_recherche_detail', { id: commande.idCommande }) }}">Voir détails</a>
                        {% endif %}

                        {% if commande.type == 'ALC' and etatLivraison == 'ENREGISTREE' and is_granted('CREER_COMMANDE') %}
                            <a href="{{ path('commande_modifier', { id: commande.idCommande }) }}">Modifier</a>
                        {% endif %}

                        {% if commande.type == 'SBC' and enAttenteRegularisation and is_granted('REGULARISER_COMMANDE') %}
                            <a href="{{ path('regularisation_formulaire', { id: commande.idCommande }) }}">Régulariser</a>
                        {% endif %}

                        {% if is_granted('SUPPRIMER_COMMANDE_SANS_BL') %}
                            <form method="post" action="{{ path('commande_supprimer', { id: commande.idCommande }) }}" style="display:inline" onsubmit="return confirm('Supprimer ce bon de commande ?');">
                                <input type="hidden" name="_csrf_token" value="{{ csrf_token('commande-supprimer-' ~ commande.idCommande) }}">
                                <button type="submit" class="btn btn-sm btn-outline-danger">Supprimer</button>
                            </form>
                        {% endif %}
                    </td>
                </tr>
            {% else %}
                <tr>
                    <td colspan="7">Aucun bon de commande.</td>
                </tr>
            {% endfor %}
        </tbody>
    </table>
{% endblock %}
```

Note pour l'implémenteur : vérifie le nom EXACT de la méthode d'entité pour l'état de régularisation
(`Commande::estEnAttenteDeRegularisation()`, déjà utilisée dans `RegulariserCommandeUseCase`/`CommandeController` —
confirme sa présence et son type de retour avant d'écrire le template, adapte la condition Twig ci-dessus si le
nom réel diffère légèrement).

- [ ] **Step 4 : vérification manuelle réelle**

Avec un compte magasinier jetable (créé puis supprimé après usage) :
1. Créer un BC (`ALC`), vérifier qu'il apparaît dans `/commandes` avec l'état `ENREGISTREE` et les 3 actions
   (Générer le BL, Voir détails, Modifier) + Supprimer si le compte a la permission.
2. Livrer partiellement ce BC (via `bon_livraison_preparer`), recharger `/commandes` : état `PARTIELLEMENT_LIVREE`,
   « Générer le BL » toujours présent, tenter « Supprimer » → refusé avec le message RG-VTE-12 exact (1 livraison).
3. Avec un compte secrétaire/admin, créer un SBC (livraison sans BC), vérifier qu'il apparaît avec l'état
   `EN_ATTENTE_REGULARISATION` et l'action « Régulariser » (pas « Modifier », pas « Générer le BL »).
4. Vérifier qu'un BC de type `VD` n'apparaît PAS dans cette liste.
5. Vérifier le cloisonnement : un magasinier d'un magasin ne voit pas les BC d'un autre magasin (sauf documents
   `commun`).

Coller les résultats RÉELLEMENT observés dans le rapport (pas une déduction).

- [ ] **Step 5 : commit**

```bash
git add src/Infrastructure/Repository/CommandeRepository.php src/Controller/Vente/CommandeController.php templates/vente/commandes/liste-gestion.html.twig
git commit -m "feat(vente): écran de liste de gestion des BC (Cas 1/2) avec actions et suppression"
```

---

## Task 3 — Navigation + lien de détails sur l'écran de régularisation existant

**Files:**
- Modify: `templates/_navigation.html.twig`
- Modify: `templates/vente/regularisation/liste.html.twig`

**Interfaces:**
- Consumes: route `commande_liste` (Tâche 2), route `regularisation_liste`/`vente_recherche_detail` (déjà
  existantes).

- [ ] **Step 1 : ajouter les 2 entrées de navigation**

Dans `templates/_navigation.html.twig`, ajoute (par exemple juste avant l'entrée `CREER_COMMANDE` existante, ou
juste après — l'ordre exact n'a pas d'importance fonctionnelle) :

```twig
        {% if is_granted('CONSULTER_DOCUMENTS_VENTE') %}
            <li class="nav-item">
                <a href="{{ path('commande_liste') }}" class="nav-link">
                    <i class="nav-icon bi bi-list-check"></i>
                    <p>Bons de commande</p>
                </a>
            </li>
        {% endif %}

        {% if is_granted('REGULARISER_COMMANDE') %}
            <li class="nav-item">
                <a href="{{ path('regularisation_liste') }}" class="nav-link">
                    <i class="nav-icon bi bi-clock-history"></i>
                    <p>Régularisation</p>
                </a>
            </li>
        {% endif %}
```

- [ ] **Step 2 : ajouter le lien "Voir détails" à l'écran de régularisation**

Dans `templates/vente/regularisation/liste.html.twig`, modifie la cellule d'actions (actuellement un seul lien
« Régulariser ») :

```twig
                    <td>
                        <a href="{{ path('vente_recherche_detail', { id: commande.idCommande }) }}">Voir détails</a>
                        <a href="{{ path('regularisation_formulaire', { id: commande.idCommande }) }}">Régulariser</a>
                    </td>
```

- [ ] **Step 3 : vérification manuelle**

Se connecter avec chacun des 3 rôles et confirmer que les entrées de menu apparaissent/disparaissent selon les
permissions attendues (magasinier : pas de « Régularisation » ; secrétaire/admin : les deux). Cliquer sur « Voir
détails » depuis l'écran de régularisation et confirmer que la bonne commande s'affiche.

- [ ] **Step 4 : commit**

```bash
git add templates/_navigation.html.twig templates/vente/regularisation/liste.html.twig
git commit -m "feat(vente): navigation vers la liste des BC + lien détails sur l'écran de régularisation"
```

---

## Task 4 — Test d'intégration RG-VTE-12 + vérification finale

**Files:**
- Modify: `tests/Integration/CommandeControllerTest.php`

**Interfaces:**
- Consumes: route `commande_supprimer` (Tâche 2).

- [ ] **Step 1 : lire la structure existante de `CommandeControllerTest.php`**

Repère le patron déjà utilisé pour créer un client/produit/commande de test (probablement des méthodes privées
`creerClientJetable()`/`creerProduitJetable()`/`creerCommandeJetable()` ou équivalent — vérifie les noms réels
avant d'écrire, ne suppose pas).

- [ ] **Step 2 : écrire les 2 tests**

```php
public function testSupprimerUnBcSansLivraisonReussitEtAuditeLaSuppression(): void
{
    // Arrange : créer un BC ALC sans aucun BL, avec le patron déjà établi
    // dans ce fichier pour créer une commande de test.
    // ... (adapter aux helpers réels du fichier)

    $client = self::createClient();
    $client->loginUser($this->utilisateurMagasinier1); // adapter au nom réel de la fixture utilisateur

    $client->request('POST', sprintf('/commandes/%s/supprimer', $commande->getIdCommande()), [
        '_csrf_token' => $this->genererJetonCsrf($client, 'commande-supprimer-'.$commande->getIdCommande()),
    ]);

    self::assertResponseRedirects('/commandes');

    $commandeEnBase = $this->commandeRepository->find($commande->getIdCommande());
    self::assertNull($commandeEnBase, 'La commande doit être physiquement supprimée.');

    // Vérifie qu'un AuditLog de suppression existe pour cette commande.
    $audit = $this->auditLogRepository->findOneBy(['entite' => 'Commande', 'idEntite' => (string) $commande->getIdCommande(), 'action' => 'SUPPRESSION']);
    self::assertNotNull($audit);
}

public function testSupprimerUnBcAvecUneLivraisonEstRefuseAvecLeMessageExact(): void
{
    // Arrange : créer un BC ALC PUIS un BL rattaché (patron déjà établi
    // pour valider une livraison dans ce fichier ou dans BonLivraisonControllerTest).

    $client = self::createClient();
    $client->loginUser($this->utilisateurSecretaire); // SUPPRIMER_COMMANDE_SANS_BL = Secrétaire+Admin

    $client->request('POST', sprintf('/commandes/%s/supprimer', $commande->getIdCommande()), [
        '_csrf_token' => $this->genererJetonCsrf($client, 'commande-supprimer-'.$commande->getIdCommande()),
    ]);

    self::assertResponseRedirects('/commandes');
    $client->followRedirect();
    self::assertSelectorTextContains('.alert-danger', 'Ce bon de commande a 1 livraison(s). Annulez-les d\'abord.');

    $commandeEnBase = $this->commandeRepository->find($commande->getIdCommande());
    self::assertNotNull($commandeEnBase, 'La commande ne doit PAS être supprimée.');
}
```

Adapte les noms de méthodes/fixtures aux helpers RÉELS déjà présents dans `CommandeControllerTest.php` (le code
ci-dessus donne l'intention et les assertions exactes attendues, pas une signature figée à copier verbatim si les
helpers du fichier ont des noms différents).

- [ ] **Step 3 : lancer les tests**

```bash
export PATH="/Applications/MAMP/bin/php/php8.4.17/bin:$PATH"
php -d memory_limit=1G bin/phpunit tests/Integration/CommandeControllerTest.php
```

- [ ] **Step 4 : suite complète + lints**

```bash
php -d memory_limit=1G bin/phpunit
php bin/console lint:twig templates
php bin/console lint:container
```

Coller les sorties réelles dans le rapport.

- [ ] **Step 5 : commit**

```bash
git add tests/Integration/CommandeControllerTest.php
git commit -m "test(vente): couvre RG-VTE-12 (suppression d'un BC avec/sans livraison)"
```
