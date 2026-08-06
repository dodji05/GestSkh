<?php

declare(strict_types=1);

namespace App\Domain\Exception;

/** RG-REF-03 : tout produit appartient obligatoirement à un magasin. */
final class MagasinObligatoireException extends \DomainException
{
    public static function pourProduit(): self
    {
        return new self('Veuillez sélectionner le magasin du produit.');
    }

    /**
     * RG-APP-02 : le magasin d'une entrée de stock est obligatoire — levée par
     * le use case (Tâche 2) quand `SaisirEntreeStockCommande::$idMagasin` est
     * vide, message distinct de RG-APP-01 (fournisseur/magasin/date en bloc).
     */
    public static function pourEntreeStock(): self
    {
        return new self('Veuillez sélectionner un magasin.');
    }
}
