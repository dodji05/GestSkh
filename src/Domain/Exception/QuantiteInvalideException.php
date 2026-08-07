<?php

declare(strict_types=1);

namespace App\Domain\Exception;

/** RG-STK-06 : toute quantité de mouvement est un entier strictement positif. */
final class QuantiteInvalideException extends \DomainException
{
    public static function doitEtreStrictementPositive(): self
    {
        return new self('La quantité doit être supérieure à zéro.');
    }

    /**
     * RG-APP-04 : la quantité reçue d'une ligne d'entrée de stock (après
     * agrégation des lignes portant le même produit, décision #3) doit être
     * un entier strictement positif — message distinct de
     * `doitEtreStrictementPositive()` (matrice des règles 07, RG-APP-04),
     * levée par `SaisirEntreeStockUseCase` AVANT `GestionnaireStock` pour ne
     * pas dépendre du message générique de `GestionnaireStock::validerQuantite()`.
     */
    public static function pourEntreeStock(): self
    {
        return new self('La quantité reçue doit être supérieure à zéro.');
    }
}
