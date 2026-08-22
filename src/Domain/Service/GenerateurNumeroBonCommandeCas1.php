<?php

declare(strict_types=1);

namespace App\Domain\Service;

use App\Infrastructure\Repository\CommandeRepository;

/**
 * Cas 1 (`ALC`) : numéro de BC auto-généré quand l'utilisateur laisse le
 * champ vide (docs/superpowers/specs/2026-08-22-confirmation-bl-et-modification-bc-design.md,
 * §4 — décision explicite du porteur de projet, aucun format legacy WinDev
 * n'existe pour ce cas contrairement à `GenerateurNumeroBonCommandeAuto`
 * des Cas 2/3, qui encapsule un numéro de BL déjà connu).
 *
 * Format : `BC-{IDMagasin}-{année}-{mois}-{séquence}`, ex. `BC-1-2026-08-0001`.
 * Séquence sur 4 chiffres zero-paddée, remise à zéro CHAQUE MOIS par
 * magasin — divergence assumée avec `GenerateurNumeroInventaire` (remise à
 * zéro annuelle), décision explicite du porteur de projet.
 *
 * Pas de verrou anti-collision (même choix assumé que
 * `GenerateurNumeroInventaire`) : `NuméroBonCommande` ne porte aucune
 * contrainte `UNIQUE` en base (Dictionnaire A.1, confirmé par le docblock de
 * `GenerateurNumeroBonCommandeAuto`) — une course concurrentielle rarissime
 * resterait sans conséquence bloquante.
 */
final class GenerateurNumeroBonCommandeCas1
{
    private const CHIFFRES_SEQUENCE = 4;

    public function __construct(
        private readonly CommandeRepository $commandeRepository,
    ) {
    }

    public function generer(string $idMagasin, \DateTimeImmutable $date): string
    {
        $annee = (int) $date->format('Y');
        $mois = (int) $date->format('n');
        $sequence = $this->commandeRepository->compterPourMagasinEtMois($idMagasin, $annee, $mois) + 1;

        return sprintf(
            'BC-%s-%d-%s-%s',
            $idMagasin,
            $annee,
            str_pad((string) $mois, 2, '0', STR_PAD_LEFT),
            str_pad((string) $sequence, self::CHIFFRES_SEQUENCE, '0', STR_PAD_LEFT),
        );
    }
}
