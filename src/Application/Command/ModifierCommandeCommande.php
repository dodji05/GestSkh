<?php

declare(strict_types=1);

namespace App\Application\Command;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * DTO de saisie du formulaire de modification d'un bon de commande (Cas 1,
 * `ALC`) — docs/superpowers/specs/2026-08-22-confirmation-bl-et-modification-bc-design.md,
 * §3. Mêmes champs que `CreerCommandeCommande`, plus `idCommande` (la
 * commande à modifier, chargée par le contrôleur AVANT construction de ce
 * DTO — même patron que `ModifierAnnulerEntreeStockUseCase::execute()` qui
 * reçoit l'entité déjà chargée en premier argument).
 *
 * `numeroBonCommande` : FACULTATIF, même décision que `CreerCommandeCommande`
 * (révision docs/superpowers/specs/2026-08-22-confirmation-bl-et-modification-bc-design.md,
 * §4) — un champ vidé lors d'une modification est régénéré, pas refusé.
 */
final class ModifierCommandeCommande
{
    /**
     * @param list<LigneCommandeCommande> $lignes
     */
    public function __construct(
        public readonly string $idCommande,
        public readonly ?string $idClient,
        public readonly ?bool $commun,
        #[Assert\NotBlank(message: 'Veuillez indiquer la date de la commande.')]
        public readonly ?\DateTimeImmutable $dateCommande,
        public readonly ?string $numeroBonCommande,
        public readonly array $lignes,
    ) {
    }
}
