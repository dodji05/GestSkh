<?php

declare(strict_types=1);

namespace App\Domain\Service;

use App\Infrastructure\Repository\BonLivraisonRepository;

/**
 * Génère un numéro de bon de livraison quand l'utilisateur ne l'a pas saisi
 * (04/09/2026, information communiquée tardivement par le porteur de
 * projet : le numéro de BL est FACULTATIF pour les 3 cas de vente ALC/SBC/VD
 * — contredit la décision antérieure `Assert\NotBlank` sur les 3 DTOs de
 * validation, corrigée à cette occasion).
 *
 * Format confirmé par le porteur de projet :
 * `BL-{IDMagasin}-{TYPE}-{année}-{mois sur 2 chiffres}-{séquence sur 3 chiffres}`
 * (ex. `BL-1-ALC-2026-09-001`).
 *
 * - Séquence remise à zéro CHAQUE MOIS, PAR MAGASIN, PARTAGÉE entre les 3
 *   types (ALC/SBC/VD confondus dans le même compteur) — confirmé
 *   explicitement par le porteur de projet, pas une supposition.
 * - Date TOUJOURS système (`new \DateTimeImmutable()`), jamais une date
 *   saisie par l'utilisateur (`DateLivraison`) — même principe que
 *   `GenerateurNumeroBonCommandeAuto` pour le numéro de BC provisoire.
 * - Comme `GenerateurNumeroInventaire`/`GenerateurNumeroBonCommandeAuto` :
 *   PAS de garantie stricte anti-collision sous concurrence élevée — la
 *   contrainte `UniqueConstraint` sur `BonLivraison.NumBonLivraison`
 *   (Dictionnaire A.3) rejette un doublon en cas de course, l'appelant
 *   devant alors réessayer. Documenté pour que ce ne soit pas considéré
 *   comme un oubli.
 */
final class GenerateurNumeroBonLivraisonAuto
{
    private const CHIFFRES_SEQUENCE = 3;

    public function __construct(
        private readonly BonLivraisonRepository $bonLivraisonRepository,
    ) {
    }

    public function generer(string $idMagasin, string $type, \DateTimeImmutable $date): string
    {
        $annee = (int) $date->format('Y');
        $mois = (int) $date->format('m');
        $sequence = $this->bonLivraisonRepository->compterPourMagasinEtMois($idMagasin, $annee, $mois) + 1;

        return sprintf(
            'BL-%s-%s-%d-%02d-%s',
            $idMagasin,
            $type,
            $annee,
            $mois,
            str_pad((string) $sequence, self::CHIFFRES_SEQUENCE, '0', STR_PAD_LEFT),
        );
    }
}
