<?php

declare(strict_types=1);

namespace App\Domain\Exception;

/**
 * RG-VTE-22 : unicité du numéro de bon de livraison (`BonLivraison.NumBonLivraison`
 * porte d'ailleurs une contrainte `unique: true` en base, Dictionnaire A.3) —
 * patron identique à `RefLivraisonDejaUtiliseeException` (M3, RG-APP-03).
 */
final class NumeroBonLivraisonExistantException extends \DomainException
{
    public static function dejaUtilise(): self
    {
        return new self('Ce numéro de bon de livraison existe déjà.');
    }
}
