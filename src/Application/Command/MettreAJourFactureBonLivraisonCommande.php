<?php

declare(strict_types=1);

namespace App\Application\Command;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * DTO de saisie de l'écran dédié "Mettre à jour la facture" (spec
 * 2026-08-29-ecran-gestion-bons-livraison-design.md §5.1). `Assert\NotBlank`
 * — contrairement à `numFacture` dans `ValiderBonLivraisonCommande`/
 * `ValiderVenteDirecteCommande`/`ValiderLivraisonSansBonCommandeCommande`
 * (champ optionnel parmi d'autres à la création) : ici la saisie EST le
 * numéro de facture, un envoi vide n'a pas de sens fonctionnel sur cet
 * écran étroit.
 *
 * `Assert\Length(max: 50)` : `BonLivraison.NumFacture` est `VARCHAR(50)`
 * (Dictionnaire A.3) — même patron que les 3 DTO cités ci-dessus.
 */
final class MettreAJourFactureBonLivraisonCommande
{
    public function __construct(
        #[Assert\NotBlank(message: 'Veuillez saisir un numéro de facture.')]
        #[Assert\Length(max: 50, maxMessage: 'Le numéro de facture ne peut pas dépasser {{ limit }} caractères.')]
        public readonly ?string $numFacture,
    ) {
    }
}
