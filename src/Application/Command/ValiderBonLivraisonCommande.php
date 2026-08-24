<?php

declare(strict_types=1);

namespace App\Application\Command;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * DTO de saisie du formulaire UC-M4-01 (Cas 1 `ALC` : livraison d'un bon de
 * commande existant, quantités = restant à livrer, prérempli — CLAUDE.md
 * « Les trois workflows de vente »).
 *
 * `idCommande` : SANS `Assert\NotBlank` — contrairement à `numBonLivraison`,
 * ce n'est pas une saisie utilisateur mais l'identifiant du BC déjà
 * sélectionné (route/formulaire), son absence est une erreur de
 * routage/IDOR à traiter par le use case (`CommandeIntrouvableException` ou
 * équivalent, hors périmètre de cette tâche), pas une règle RG-VTE.
 *
 * `numBonLivraison` : `Assert\NotBlank` — RG-VTE-22 (unicité) n'a pas
 * d'équivalent « obligatoire » séparé dans la matrice, mais un numéro vide
 * n'a pas de sens fonctionnel ; contrainte de forme simple légitime ici,
 * contrairement à `idClient`/`idMagasin` de `CreerCommandeCommande` qui
 * portent chacun un message RG-VTE dédié levé par le use case (décision
 * brief Tâche 1).
 *
 * `numBonLivraison` : `Assert\Length(max: 50)` (fix I-2 round 2, revue
 * finale whole-branch) — `BonLivraison.NumBonLivraison` est `VARCHAR(50)`
 * (Dictionnaire A.3) et ne portait ici AUCUNE limite de longueur serveur ;
 * même risque de 500 « Data too long » (sql_mode strict) que pour
 * `numFacture`/`numProforma` ci-dessous. `50` directement ici — PAS la
 * borne dérivée `33` des DTOs Cas 2/3
 * (`ValiderVenteDirecteCommande`/`ValiderLivraisonSansBonCommandeCommande`) :
 * dans ce Cas 1 (`ALC`), le BC existe déjà (`idCommande`), ce numéro de BL
 * n'est jamais encapsulé dans un numéro de BC généré
 * (`GenerateurNumeroBonCommandeAuto::genererDepuisBL()`, propre aux Cas
 * 2/3) — il correspond directement à la colonne `BonLivraison.NumBonLivraison`,
 * sans contrainte de gabarit supplémentaire.
 *
 * `lignes` : sans contrainte `Assert`, même décision que partout ailleurs —
 * RG-VTE-20 et le cas "toutes les lignes filtrées à zéro"
 * (`LigneRequiseException::pourBonLivraison()`) sont des règles métier
 * levées par le use case.
 *
 * `numFacture`/`numProforma` : `Assert\Length(max: 50)` (fix I-2, revue
 * finale whole-branch) — `BonLivraison.NumFacture`/`NumProforma` sont
 * `VARCHAR(50)` (Dictionnaire A.3) et ne portaient ici AUCUNE limite de
 * longueur serveur ; un POST forgé au-delà de 50 caractères produisait une
 * erreur 500 (« Data too long », sql_mode strict) au lieu d'un refus propre.
 * Même patron que `numBonLivraison` sur ce point (validation de forme, pas
 * une règle RG-VTE).
 */
final class ValiderBonLivraisonCommande
{
    /**
     * @param list<LigneBonLivraisonCommande> $lignes
     */
    public function __construct(
        public readonly ?string $idCommande,
        #[Assert\NotBlank(message: 'Veuillez saisir un numéro de bon de livraison.')]
        #[Assert\Length(max: 50, maxMessage: 'Le numéro de bon de livraison ne peut pas dépasser {{ limit }} caractères.')]
        public readonly ?string $numBonLivraison,
        #[Assert\Length(max: 50, maxMessage: 'Le numéro de facture ne peut pas dépasser {{ limit }} caractères.')]
        public readonly ?string $numFacture,
        #[Assert\Length(max: 50, maxMessage: 'Le numéro proforma ne peut pas dépasser {{ limit }} caractères.')]
        public readonly ?string $numProforma,
        #[Assert\NotBlank(message: 'Veuillez indiquer la date de livraison.')]
        public readonly ?\DateTimeImmutable $dateLivraison,
        public readonly array $lignes,
    ) {
    }
}
