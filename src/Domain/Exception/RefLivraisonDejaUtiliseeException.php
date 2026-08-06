<?php

declare(strict_types=1);

namespace App\Domain\Exception;

/** RG-APP-03 : la référence de livraison d'une entrée de stock est unique. */
final class RefLivraisonDejaUtiliseeException extends \DomainException
{
    public static function dejaUtilisee(): self
    {
        return new self('Cette référence de livraison existe déjà.');
    }
}
