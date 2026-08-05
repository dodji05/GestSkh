<?php

declare(strict_types=1);

namespace App\Domain\Exception;

/** RG-REF-01 : la référence produit est unique et limitée à 20 caractères. */
final class ReferenceInvalideException extends \DomainException
{
    public static function dejaExistante(): self
    {
        return new self('Cette référence existe déjà.');
    }

    public static function depasseLongueurMaximale(): self
    {
        return new self('La référence ne peut pas dépasser 20 caractères.');
    }
}
