<?php

declare(strict_types=1);

namespace App\Application\Result;

use App\Domain\Entity\BonLivraison;

/**
 * Résultat de `ModifierAnnulerLignesBonLivraisonCommunesUseCase::execute()`
 * (UC-M4-06/07, mécanisme LIGNE À LIGNE, sous-lot ④ Tâche 3).
 *
 * Contrairement à `ModifierAnnulerBonLivraisonResultat` (Tâche 2, mécanisme
 * document entier), `$bonLivraison` n'est JAMAIS `null` ici : l'en-tête
 * `BonLivraison` n'est jamais supprimé par ce use case (seules SES lignes du
 * périmètre de l'utilisateur le sont, éventuellement recréées) — c'est
 * TOUJOURS la MÊME instance passée en paramètre à `execute()`, jamais un
 * nouveau document. Un appelant qui a besoin du BL après l'opération peut
 * donc toujours le lire ici, y compris pour une annulation pure de la
 * portion de l'utilisateur (`$nouvellesLignesDuPerimetre` vide).
 */
final class ModifierAnnulerLignesBonLivraisonCommunesResultat
{
    public function __construct(
        public readonly BonLivraison $bonLivraison,
    ) {
    }
}
