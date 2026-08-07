<?php

declare(strict_types=1);

namespace App\Domain\Exception;

/**
 * RG-VTE-01 : un bon de commande est obligatoirement rattaché à un client —
 * patron identique à `MagasinObligatoireException::pourEntreeStock()` (M3) :
 * message dédié, levé par le use case (pas par une contrainte `Assert` sur
 * `CreerCommandeCommande::$idClient`, même décision que RG-APP-02).
 */
final class ClientObligatoireException extends \DomainException
{
    public static function pourCommande(): self
    {
        return new self('Veuillez sélectionner un client.');
    }
}
