<?php

declare(strict_types=1);

namespace App\Application\Command;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * DTO de saisie de l'écran de régularisation de stock (demande du porteur de
 * projet, 2026-12-15, réservée à `Permission::REGULARISER_STOCK`).
 *
 * `nouvelleQuantite` SANS `Assert\Positive` (zéro est un solde valide, comme
 * pour un comptage d'inventaire, RG-INV-05) : la négativité est vérifiée par
 * `GestionnaireStock::regulariserStock()`
 * (`QuantiteInvalideException::pourRegularisationStock()`), pas ici — garder
 * la forme (un nombre) côté DTO, la règle métier côté domaine.
 */
final class RegulariserStockCommande
{
    public function __construct(
        #[Assert\NotBlank(message: 'Veuillez sélectionner un produit.')]
        public readonly ?string $idProduit,

        #[Assert\NotBlank(message: 'Veuillez saisir la nouvelle quantité en stock.')]
        #[Assert\Regex(pattern: '/^\d+$/', message: 'La nouvelle quantité en stock doit être un nombre entier positif ou nul.')]
        public readonly ?string $nouvelleQuantite,

        #[Assert\NotBlank(message: 'Un motif est obligatoire pour une régularisation de stock.')]
        public readonly ?string $motif,
    ) {
    }
}
