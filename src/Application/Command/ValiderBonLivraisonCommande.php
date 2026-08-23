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
 * `lignes` : sans contrainte `Assert`, même décision que partout ailleurs —
 * RG-VTE-20 et le cas "toutes les lignes filtrées à zéro"
 * (`LigneRequiseException::pourBonLivraison()`) sont des règles métier
 * levées par le use case.
 */
final class ValiderBonLivraisonCommande
{
    /**
     * @param list<LigneBonLivraisonCommande> $lignes
     */
    public function __construct(
        public readonly ?string $idCommande,
        #[Assert\NotBlank(message: 'Veuillez saisir un numéro de bon de livraison.')]
        public readonly ?string $numBonLivraison,
        public readonly ?string $numFacture,
        public readonly ?string $numProforma,
        #[Assert\NotBlank(message: 'Veuillez indiquer la date de livraison.')]
        public readonly ?\DateTimeImmutable $dateLivraison,
        public readonly array $lignes,
    ) {
    }
}
