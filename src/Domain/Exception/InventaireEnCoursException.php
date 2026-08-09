<?php

declare(strict_types=1);

namespace App\Domain\Exception;

use App\Domain\Entity\Magasin;

/**
 * RG-INV-02 : un seul inventaire `EN_COURS` par magasin — la création d'un
 * second inventaire pour un magasin qui en a déjà un ouvert est refusée.
 * Message exact de la matrice des règles (docs/Lot2/07_Matrice_Regles_Metier.md)
 * — CLAUDE.md règle 8, avec interpolation du numéro de l'inventaire déjà en
 * cours (`$numeroExistant`, typiquement `InventaireRepository::existeEnCoursPour()`
 * suivi d'une relecture du numéro pour le message).
 */
final class InventaireEnCoursException extends \DomainException
{
    public static function pour(Magasin $magasin, string $numeroExistant): self
    {
        return new self(sprintf(
            'Un inventaire est déjà en cours pour ce magasin (%s).',
            $numeroExistant,
        ));
    }
}
