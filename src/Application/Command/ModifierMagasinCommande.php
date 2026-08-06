<?php

declare(strict_types=1);

namespace App\Application\Command;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * DTO de saisie du formulaire UC-M2-04 — MODIFICATION seule d'un `Magasin`
 * (docs/Lot2/05_SFD_Specifications_Fonctionnelles.md §UC-M2-04). Pas de
 * création : 2 magasins existent déjà en base (`IDMagasin` 1 et 2), décision
 * #7 du plan M2 actée dans le brief de la Tâche 7.
 *
 * `idMagasin` est donc TOUJOURS renseigné, contrairement à
 * `CreerModifierTiersCommande::$idTiers` (nullable, création possible) —
 * différence assumée entre les deux DTOs.
 *
 * `idMagasinier` porte le rattachement (`Magasin.IDMagasinier`, `nullable`
 * dans l'entité) : `null` signifie « aucun magasinier rattaché ».
 */
final class ModifierMagasinCommande
{
    public function __construct(
        #[Assert\NotBlank(message: 'L\'identifiant du magasin est obligatoire.')]
        public readonly string $idMagasin,
        #[Assert\NotBlank(message: 'Le nom du magasin est obligatoire.')]
        #[Assert\Length(max: 50, maxMessage: 'Le nom du magasin ne peut pas dépasser 50 caractères.')]
        public readonly string $nomMagasin,
        public readonly bool $estActive,
        public readonly ?string $idMagasinier,
    ) {
    }
}
