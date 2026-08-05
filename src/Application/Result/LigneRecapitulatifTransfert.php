<?php

declare(strict_types=1);

namespace App\Application\Result;

use App\Domain\Entity\Produit;
use App\Domain\Entity\Stock;

/**
 * Une ligne du récapitulatif affiché avant confirmation d'un transfert
 * (UC-M2-05) — un produit sélectionné, le stock qui part avec lui (lecture
 * seule, RG-REF-08/09 : ni verrouillé ni modifié), et l'éventuelle alerte de
 * similarité non bloquante contre le magasin de destination.
 *
 * Répertoire séparé de `Application/UseCase` : objet de valeur, pas un
 * service — `ArchitectureRulesTest::testAr06…` exige `wrapInTransaction()`
 * dans CHAQUE fichier de ce répertoire, ce qu'un objet de valeur n'a pas
 * (même raison que `CreerModifierProduitResultat`).
 */
final class LigneRecapitulatifTransfert
{
    public function __construct(
        public readonly Produit $produit,
        public readonly ?Stock $stock,
        public readonly ?string $alerteSimilarite,
    ) {
    }
}
