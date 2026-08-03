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
}
