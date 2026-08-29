<?php

declare(strict_types=1);

namespace App\Domain\Exception;

/**
 * Garde-fou de `MettreAJourFactureBonLivraisonUseCase` (spec
 * 2026-08-29-ecran-gestion-bons-livraison-design.md §5.3) : un `NumFacture`
 * déjà renseigné (non `null` et non chaîne vide/blanche) ne peut plus être
 * modifié par cette action volontairement étroite — même patron structurel
 * que `CommandeDejaLivreeException`.
 *
 * Message NON issu de la matrice (docs/Lot2/07_Matrice_Regles_Metier.md) —
 * cette règle n'y figure pas encore, signalé au porteur de projet dans le
 * spec plutôt que tranché unilatéralement.
 */
final class NumeroFactureDejaRenseigneException extends \DomainException
{
    public static function pourBonLivraison(string $numBonLivraison): self
    {
        return new self(sprintf('Ce bon de livraison (%s) a déjà un numéro de facture renseigné.', $numBonLivraison));
    }
}
