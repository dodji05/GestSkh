<?php

declare(strict_types=1);

namespace App\Application\Result;

use App\Domain\Entity\Produit;

/**
 * Résultat de `CreerModifierProduitUseCase::execute()`.
 *
 * Porte, en plus du produit enregistré, le signal RG-REF-02 (libellé
 * tronqué) que le contrôleur transforme en message flash d'avertissement.
 * Ce n'est pas une erreur de validation (⚠️, et non ⛔ comme RG-REF-01) :
 * elle n'empêche jamais l'enregistrement — d'où un résultat plutôt qu'une
 * exception.
 *
 * Répertoire séparé de `Application/Command` (entrée) et `Application/UseCase`
 * (services, scannés par `ArchitectureRulesTest::testAr06…` qui exige
 * `wrapInTransaction()` dans CHAQUE fichier du répertoire — un objet de
 * valeur n'en contient pas et casserait ce garde-fou s'il y était placé).
 */
final class CreerModifierProduitResultat
{
    public function __construct(
        public readonly Produit $produit,
        public readonly bool $libelleTronque,
    ) {
    }
}
