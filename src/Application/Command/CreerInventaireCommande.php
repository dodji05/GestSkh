<?php

declare(strict_types=1);

namespace App\Application\Command;

/**
 * DTO de saisie du formulaire UC-M6-01 (création d'un inventaire).
 *
 * `idMagasin` : SANS `Assert\NotBlank`, même patron que
 * `SaisirEntreeStockCommande::$idMagasin` (M3) — RG-INV-01 (« Un inventaire
 * porte sur un seul magasin ») n'a AUCUN message dédié dans la matrice des
 * règles (docs/Lot2/07_Matrice_Regles_Metier.md, colonne « Message » à
 * « — » pour cette ligne) : `CreerInventaireUseCase` réutilise donc
 * `MagasinObligatoireException::pourEntreeStock()` (même texte,
 * « Veuillez sélectionner un magasin. ») plutôt que d'inventer un message
 * neuf non vérifiable contre la matrice (CLAUDE.md règle 8) — décision
 * documentée dans le use case, pas tranchée en silence.
 *
 * `date` : `?\DateTimeImmutable`, nullable — absence = date du jour au
 * moment de la création (décision documentée dans le use case,
 * `DateInventaire` étant NOT NULL en base).
 *
 * `lignes` : VIDE ou ABSENTE = peupler tout le magasin (mode par défaut) ;
 * NON VIDE = sélection de produits précis. Distinction portée par le use
 * case, aucune contrainte `Assert` ici — un tableau vide est une valeur
 * métier valide, pas une erreur de saisie.
 *
 * @param list<LigneInventaireCommande> $lignes
 */
final class CreerInventaireCommande
{
    public function __construct(
        public readonly ?string $idMagasin,
        public readonly ?\DateTimeImmutable $date,
        public readonly ?string $commentaire,
        public readonly array $lignes,
    ) {
    }
}
