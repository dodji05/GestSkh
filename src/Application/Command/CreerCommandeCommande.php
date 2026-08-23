<?php

declare(strict_types=1);

namespace App\Application\Command;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * DTO de saisie du formulaire UC-M4-01 (Cas 1 `ALC` : BC saisi, livraisons
 * ultérieures multiples possibles — CLAUDE.md « Les trois workflows de
 * vente »). Patron identique à `SaisirEntreeStockCommande` (M3).
 *
 * `idClient` et `idMagasin` sont délibérément SANS `Assert\NotBlank` : comme
 * pour `SaisirEntreeStockCommande::$idMagasin` (RG-APP-02, décision #2 du
 * plan M3), RG-VTE-01 (client, « Veuillez sélectionner un client. ») et le
 * magasin obligatoire sont des règles métier avec leur propre message
 * dédié — levées par le use case (`ClientObligatoireException::pourCommande()`
 * et l'équivalent magasin, Tâche 2), pas par le validateur Symfony. Même
 * décision reconduite ici pour rester cohérente avec M3.
 *
 * `commun` : nullable, défaut `false` côté use case (pas ici, cf.
 * `EntreeStock::$commun`/`Commande::$commun`, colonne nullable en base —
 * aucune valeur par défaut PHP imposée au DTO, le use case décide).
 *
 * `dateCommande` (revue du reviewer de Tâche 2, finding Important corrigé
 * en round de fix) : SFD UC-M4-01, scénario nominal, étape 1 — « Sélection
 * du client, date, n° de bon de commande (celui du client) » — la date est
 * une SAISIE de l'étape 1, pas la date système du moment de l'enregistrement
 * (à la différence de `SaisiLe`/`ModifiéLe`, qui restent, eux, calculés).
 * `\DateTimeImmutable` (et non `string`) : même patron que
 * `SaisirEntreeStockCommande::$dateAppro` (M3) — un `<input type="date">`
 * est parsé côté contrôleur (`dateOuNull()`), le typage PHP fait le travail
 * qu'un `Assert\Date` (qui valide une chaîne) referait sinon en double.
 * `Assert\NotBlank` avec un message dédié : aucune règle RG-VTE de la
 * matrice ne couvre explicitement l'absence de date à la création d'un BC —
 * message dérivé et signalé (CLAUDE.md règle 8), même décision que
 * `numBonLivraison` sur `ValiderBonLivraisonCommande` (Tâche 1) : une date
 * vide n'a pas de sens fonctionnel pour un champ que le SFD liste
 * explicitement comme une saisie de l'étape 1.
 *
 * `numeroBonCommande` (révision docs/superpowers/specs/2026-08-22-confirmation-bl-et-modification-bc-design.md,
 * §4) : DEVENU FACULTATIF — décision explicite du porteur de projet. Si
 * vide au moment de l'enregistrement, `CreerCommandeUseCase` génère un
 * numéro via `GenerateurNumeroBonCommandeCas1` (format
 * `BC-{IDMagasin}-{année}-{mois}-{séquence}`). Un numéro fourni n'est
 * jamais écrasé. Ancienne contrainte `Assert\NotBlank` retirée avec cette
 * révision.
 *
 * `lignes` n'a volontairement aucune contrainte `Assert` : RG-VTE-01 (« au
 * moins une ligne ») et RG-VTE-02 (quantité par ligne) sont des règles
 * métier levées par le use case (`LigneRequiseException::pourCommande()`,
 * `QuantiteInvalideException::pourCommande()`), pas des contraintes DTO —
 * même décision que `SaisirEntreeStockCommande::$lignes`.
 *
 * `confirmerMalgreDoublon` (RG-VTE-10, répliqué depuis `RegulariserCommandeCommande` —
 * docs/superpowers/specs/2026-08-23-formulaire-saisie-vente-dynamique-design.md §3) :
 * alerte non bloquante, même patron que RG-REF-07 — positionné à `true`
 * seulement après confirmation explicite de l'utilisateur sur un doublon de
 * numéro déjà signalé.
 */
final class CreerCommandeCommande
{
    /**
     * @param list<LigneCommandeCommande> $lignes
     */
    public function __construct(
        public readonly ?string $idClient,
        public readonly ?string $idMagasin,
        public readonly ?bool $commun,
        #[Assert\NotBlank(message: 'Veuillez indiquer la date de la commande.')]
        public readonly ?\DateTimeImmutable $dateCommande,
        public readonly ?string $numeroBonCommande,
        public readonly array $lignes,
        public readonly bool $confirmerMalgreDoublon = false,
    ) {
    }
}
