<?php

declare(strict_types=1);

namespace App\Domain\Exception;

/** RG-STK-06 : toute quantité de mouvement est un entier strictement positif. */
final class QuantiteInvalideException extends \DomainException
{
    public static function doitEtreStrictementPositive(): self
    {
        return new self('La quantité doit être supérieure à zéro.');
    }

    /**
     * RG-APP-04 : la quantité reçue d'une ligne d'entrée de stock (après
     * agrégation des lignes portant le même produit, décision #3) doit être
     * un entier strictement positif — message distinct de
     * `doitEtreStrictementPositive()` (matrice des règles 07, RG-APP-04),
     * levée par `SaisirEntreeStockUseCase` AVANT `GestionnaireStock` pour ne
     * pas dépendre du message générique de `GestionnaireStock::validerQuantite()`.
     */
    public static function pourEntreeStock(): self
    {
        return new self('La quantité reçue doit être supérieure à zéro.');
    }

    /**
     * RG-VTE-02 : la quantité commandée d'une ligne de bon de commande doit
     * être un entier strictement positif — message dédié (matrice des règles
     * 07), distinct de `doitEtreStrictementPositive()` et de
     * `pourEntreeStock()`, même patron (levée par le use case avant
     * `GestionnaireStock`, une commande ne mouvemente d'ailleurs jamais le
     * stock — CLAUDE.md « Invariants du stock »).
     */
    public static function pourCommande(): self
    {
        return new self('La quantité commandée doit être supérieure à zéro.');
    }

    /**
     * RG-INV-05 (M6, UC-M6-02) : « La quantité comptée est un entier ≥ 0 » —
     * le ZÉRO est une valeur VALIDE (un produit compté à zéro est un compte
     * légitime, distinct d'une ligne non comptée dont `QtéComptée` reste
     * `NULL`, RG-INV-08). Message dédié, DIFFÉRENT de
     * `doitEtreStrictementPositive()`/`pourEntreeStock()`/`pourCommande()` :
     * ces trois-là interdisent le zéro (« supérieure à zéro »), celui-ci
     * l'autorise explicitement (« ne peut pas être négative ») — les
     * réutiliser aurait rejeté à tort une saisie de comptage à zéro. Texte
     * vérifié mot pour mot contre docs/Lot2/07_Matrice_Regles_Metier.md,
     * RG-INV-05 (CLAUDE.md règle 8).
     */
    public static function pourComptageInventaire(): self
    {
        return new self('La quantité comptée ne peut pas être négative.');
    }

    /**
     * Régularisation de stock (demande du porteur de projet, 2026-12-15) :
     * la NOUVELLE quantité saisie est un entier ≥ 0, comme pour le comptage
     * d'inventaire (RG-INV-05) — zéro est un solde valide, distinct de
     * `doitEtreStrictementPositive()`/`pourEntreeStock()`/`pourCommande()`,
     * qui portent sur un DELTA (toujours strictement positif), pas sur un
     * solde final.
     */
    public static function pourRegularisationStock(): self
    {
        return new self('La nouvelle quantité en stock ne peut pas être négative.');
    }
}
