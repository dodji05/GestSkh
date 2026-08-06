<?php

declare(strict_types=1);

namespace App\Application\Result;

/**
 * Résultat de `CreerModifierClientUseCase::execute()` /
 * `CreerModifierFournisseurUseCase::execute()`. Générique aux deux entités
 * (`Client|Fournisseur`) plutôt que typé strictement : les deux use cases
 * partagent ce même objet de valeur, comme ils partagent
 * `CreerModifierTiersCommande` en entrée.
 *
 * Répertoire séparé de `Application/Command` (entrée) et `Application/UseCase`
 * (services, scannés par `ArchitectureRulesTest::testAr06…` qui exige
 * `wrapInTransaction()` dans CHAQUE fichier du répertoire) — même patron que
 * `CreerModifierProduitResultat`.
 */
final class CreerModifierTiersResultat
{
    public function __construct(
        public readonly object $tiers,
    ) {
    }
}
