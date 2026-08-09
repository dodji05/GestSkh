<?php

declare(strict_types=1);

namespace App\Domain\Service;

use App\Domain\Entity\Magasin;
use App\Infrastructure\Repository\InventaireRepository;

/**
 * Format `INV-{IDMagasin}-{année}-{séquence}` (Task 1 brief M6, dictionnaire
 * de données à confirmer — aucun exemple réel de numéro d'inventaire n'a été
 * trouvé dans le dump de production consulté pour M4
 * (`GenerateurNumeroBonCommandeAuto`), car les inventaires sont une
 * fonctionnalité NOUVELLE du module M6, sans équivalent WinDev antérieur à
 * reproduire à l'identique — contrairement au numéro de BC provisoire.
 *
 * DIVERGENCE DE PATRON avec `GenerateurNumeroBonCommandeAuto` (M4, service
 * pur SANS dépendance) : celui-ci a nécessairement une dépendance vers
 * `InventaireRepository`, injectée au constructeur. Le numéro de BC
 * provisoire encapsule un identifiant DÉJÀ connu et déjà unique
 * (`numBonLivraison`, contrainte `unique: true` en base) — aucune requête
 * n'est nécessaire pour le composer. Le numéro d'inventaire, lui, embarque
 * une SÉQUENCE (`{séquence}`) qui n'existe dans aucune colonne de la table
 * `Inventaire` (Dictionnaire, structure figée — CLAUDE.md règle 1) : elle
 * doit être calculée à partir du nombre d'inventaires déjà créés pour ce
 * magasin sur cette année (`InventaireRepository::compterPourMagasinEtAnnee()`),
 * ce qui exige une lecture base. Ce générateur n'est donc PAS un service pur
 * — c'est une divergence assumée, pas un oubli du patron M4.
 *
 * DÉCISIONS (au-delà de ce que fixe le brief, à valider par le porteur de
 * projet si un format différent est attendu) :
 * - Séquence sur 4 chiffres, zero-paddée (`%04d`) : aligné sur le nombre de
 *   chiffres déjà utilisé pour `NumBonLivraison`/`NumFacture` dans le dump de
 *   production legacy (ex. `0001756`, tronqué ici à 4 plutôt que 7 car le
 *   volume d'inventaires attendu par magasin et par an est très inférieur à
 *   celui des BL/factures — 4 chiffres couvre confortablement jusqu'à 9999
 *   inventaires/magasin/an avant tout risque de dépassement visuel).
 * - Remise à zéro ANNUELLE de la séquence (repart à 1 chaque nouvelle
 *   année) : cohérent avec le format `{année}-{séquence}` du brief, qui n'a
 *   de sens que si la séquence est bornée par année (sinon l'année serait
 *   redondante avec un compteur global monotone). `compterPourMagasinEtAnnee()`
 *   filtre donc explicitement par année, pas de façon globale.
 * - PAS de garantie stricte anti-collision sous concurrence élevée : ce
 *   service, comme `GenerateurNumeroBonCommandeAuto`, ne verrouille rien —
 *   c'est le rôle de la contrainte `UniqueConstraint` sur `NumInventaire`
 *   (déjà posée sur l'entité `Inventaire`, M0) de rejeter un doublon en cas
 *   de course, l'appelant devant alors régénérer/réessayer. Documenté ici
 *   pour que ce ne soit pas considéré comme un oubli.
 */
final class GenerateurNumeroInventaire
{
    private const CHIFFRES_SEQUENCE = 4;

    public function __construct(
        private readonly InventaireRepository $inventaireRepository,
    ) {
    }

    public function generer(Magasin $magasin, \DateTimeImmutable $date): string
    {
        $annee = (int) $date->format('Y');
        $sequence = $this->inventaireRepository->compterPourMagasinEtAnnee($magasin, $annee) + 1;

        return sprintf(
            'INV-%s-%d-%s',
            $magasin->getIdMagasin() ?? '?',
            $annee,
            str_pad((string) $sequence, self::CHIFFRES_SEQUENCE, '0', STR_PAD_LEFT),
        );
    }
}
