<?php

declare(strict_types=1);

namespace App\Application\Command;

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
 * `lignes` n'a volontairement aucune contrainte `Assert` : RG-VTE-01 (« au
 * moins une ligne ») et RG-VTE-02 (quantité par ligne) sont des règles
 * métier levées par le use case (`LigneRequiseException::pourCommande()`,
 * `QuantiteInvalideException::pourCommande()`), pas des contraintes DTO —
 * même décision que `SaisirEntreeStockCommande::$lignes`.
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
        public readonly array $lignes,
    ) {
    }
}
