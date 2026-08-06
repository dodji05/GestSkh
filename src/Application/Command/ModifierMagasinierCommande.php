<?php

declare(strict_types=1);

namespace App\Application\Command;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * DTO de saisie du formulaire UC-M2-04 — MODIFICATION seule d'un
 * `Magasinier` (docs/Lot2/05_SFD_Specifications_Fonctionnelles.md
 * §UC-M2-04). Pas de création, même décision #7 du plan M2 que pour
 * `ModifierMagasinCommande` — modification des fiches existantes uniquement.
 *
 * Le champ `bbb` (colonne résiduelle non mappée côté `Magasinier`, voir
 * Dictionnaire A.12) n'a AUCUN pendant ici — structurellement impossible à
 * exposer par erreur puisque l'entité elle-même ne le mappe pas.
 */
final class ModifierMagasinierCommande
{
    public function __construct(
        #[Assert\NotBlank(message: 'L\'identifiant du magasinier est obligatoire.')]
        public readonly string $idMagasinier,
        #[Assert\Length(max: 200, maxMessage: 'Le nom ne peut pas dépasser 200 caractères.')]
        public readonly ?string $nom,
        #[Assert\Length(max: 200, maxMessage: 'Le prénom ne peut pas dépasser 200 caractères.')]
        public readonly ?string $prenom,
        #[Assert\Length(max: 200, maxMessage: 'Le téléphone ne peut pas dépasser 200 caractères.')]
        public readonly ?string $telephone,
        #[Assert\Length(max: 50, maxMessage: 'Le type ne peut pas dépasser 50 caractères.')]
        public readonly ?string $type,
        public readonly bool $estActive,
    ) {
    }
}
