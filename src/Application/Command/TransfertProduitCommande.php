<?php

declare(strict_types=1);

namespace App\Application\Command;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * DTO de saisie du formulaire UC-M2-05 (transfert d'un ou plusieurs produits
 * vers un autre magasin — docs/Lot2/05_SFD_Specifications_Fonctionnelles.md
 * §UC-M2-05). Sélection multiple assumée (« on déplace souvent un lot,
 * rarement un article isolé » — docs/00_REVISION_v2.1…md §2) : `idsProduits`
 * est toujours un tableau, même pour un seul produit.
 *
 * Pas de champ « motif » saisi par l'utilisateur : le motif obligatoire de
 * l'audit (RG-REF-10) est le texte FIXE « Transfert de produit », posé par
 * `TransfererProduitsUseCase`, pas une saisie libre de ce formulaire.
 *
 * Les deux contraintes ci-dessous sont des validations de FORME (saisie
 * vide) — à distinguer de RG-REF-11 (destination = magasin actuel), qui est
 * une règle MÉTIER vérifiée par `TransfererProduitsUseCase`, produit par
 * produit, pas ici.
 */
final class TransfertProduitCommande
{
    /**
     * @param list<string> $idsProduits
     */
    public function __construct(
        #[Assert\Count(min: 1, minMessage: 'Veuillez sélectionner au moins un produit à transférer.')]
        public readonly array $idsProduits,
        #[Assert\NotBlank(message: 'Veuillez sélectionner le magasin de destination.')]
        public readonly ?string $idMagasinDestination,
    ) {
    }
}
