<?php

declare(strict_types=1);

namespace App\Application\Result;

use App\Domain\Entity\Produit;

/**
 * Résultat de `GenererCodesBarresManquantsUseCase::listerCandidats()` — les
 * deux ensembles de l'écran de rattrapage (UC-M2-06, RG-REF-14) : produits
 * sans aucun code-barre, et groupes de produits partageant un code en
 * doublon. Par construction (les deux ensembles proviennent de requêtes
 * qui EXCLUENT tout produit à code déjà unique et valide), aucun produit
 * listé ici ne peut jamais être RG-REF-14 (« un code déjà unique et valide
 * n'est jamais remplacé »).
 */
final class CandidatsRattrapageCodeBarres
{
    /**
     * @param list<Produit>              $sansCodeBarre
     * @param list<GroupeDoublonCodeBarre> $groupesEnDoublon
     */
    public function __construct(
        public readonly array $sansCodeBarre,
        public readonly array $groupesEnDoublon,
    ) {
    }
}
