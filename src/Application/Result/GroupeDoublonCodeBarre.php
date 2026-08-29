<?php

declare(strict_types=1);

namespace App\Application\Result;

use App\Domain\Entity\Produit;

/**
 * UC-M2-06 : un groupe de produits qui PARTAGENT le même code-barre
 * (`Produit.codeBarreProduit`, doublon). `$produits` est trié du plus ANCIEN
 * au plus RÉCENT (`Produit.SaisiLe` croissant, `ProduitRepository::trouverGroupesCodeBarresEnDoublon()`).
 *
 * Décision révisée (docs/00_REVISION_v2.6_Regeneration_Codes_Barres_Doublons.md §1,
 * renverse docs/00_REVISION_v2.1_Transfert_CodesBarres.md §1) : TOUS les
 * membres du groupe sont éligibles à la régénération, pas seulement le plus
 * récent — élimine au passage l'ancien « état transitoire » d'un groupe de
 * 3+ produits, qui nécessitait plusieurs passages de rattrapage successifs
 * pour se résorber complètement.
 */
final class GroupeDoublonCodeBarre
{
    /**
     * @param list<Produit> $produits trié SaisiLe croissant, au moins 2 éléments
     */
    public function __construct(
        public readonly string $codeBarre,
        public readonly array $produits,
    ) {
    }
}
