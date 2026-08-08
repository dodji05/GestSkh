<?php

declare(strict_types=1);

namespace App\Domain\Service;

/**
 * Cas 2 (`SBC`) et Cas 3 (`VD`, CLAUDE.md « Les trois workflows de vente ») :
 * le BC auto-généré porte un numéro PROVISOIRE, jamais saisi par
 * l'utilisateur — `BC-{date}-BL-{numBonLivraison}` (BRD §3.2, Dictionnaire
 * A.1 : « Provisoire `BC-{date}-BL-{numBL}` si auto-généré »). Service pur,
 * sans dépendance repository/base : ce numéro n'a PAS de contrainte UNIQUE
 * en base d'après le Dictionnaire A.1 — seuls des index composites
 * `(NuméroBonCommande,IDClient)` / `(NuméroBonCommande,IDMagasin,IDClient)`
 * sont listés (aucun mot « unique » associé), à la différence de
 * `BonLivraison.NumBonLivraison` qui, lui, porte explicitement
 * `unique: true` (Dictionnaire A.3, réutilisé par
 * `NumeroBonLivraisonExistantException::dejaUtilise()`). L'unicité
 * fonctionnelle du numéro de BC provisoire découle donc uniquement de
 * l'unicité du `numBonLivraison` qu'il encapsule — pas de vérification
 * supplémentaire à la charge de ce service ni de son appelant.
 *
 * Format de date : `d/m/Y` (ex. `14/01/2025`), et non `Y-m-d` ou `Ymd`.
 * Aucun des deux documents de référence (`01_BRD_Vision_Projet.md`,
 * Dictionnaire A.1) ne fixe le format caractère pour caractère — mais le
 * dump de production (`docs/skh_db_06-01-2026_08-59-31.sql`, table
 * `Commande`) contient des numéros provisoires RÉELS déjà écrits par
 * l'application WinDev existante, ex. `BC-14/01/2025-BL-0001756`,
 * `BC-15/01/2025-BL-0003101` : le format constaté en production est
 * `JJ/MM/AAAA`. CLAUDE.md exige une réécriture iso-fonctionnelle — ce
 * service reproduit donc le format EXACT déjà en usage plutôt que d'en
 * choisir un autre "raisonnable" (`Y-m-d` aurait cassé la continuité
 * visuelle avec l'historique WinDev pour un même type de document).
 */
final class GenerateurNumeroBonCommandeAuto
{
    public function genererDepuisBL(string $numBonLivraison, \DateTimeImmutable $date): string
    {
        return sprintf('BC-%s-BL-%s', $date->format('d/m/Y'), $numBonLivraison);
    }
}
