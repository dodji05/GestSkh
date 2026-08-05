<?php

declare(strict_types=1);

namespace App\Application\Command;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * DTO de saisie du formulaire UC-M2-01 (création et modification d'un
 * produit). Objet de formulaire, jamais l'entité `Produit` directement —
 * `idProduit` distingue création (`null`) de modification (renseigné), sans
 * dupliquer la commande en deux classes distinctes.
 *
 * `idMagasin` n'est significatif qu'à la création (RG-REF-03) : le
 * formulaire de modification ne l'expose jamais (décision #2 du plan M2 —
 * RG-REF-04 est levée par docs/00_REVISION_v2.1…md, le changement de magasin
 * passe exclusivement par le transfert de produit, une tâche séparée). Le
 * contrôleur envoie alors `null`, et `CreerModifierProduitUseCase` l'ignore
 * purement et simplement en modification.
 *
 * Aucune contrainte `Assert\Length` sur `libelle` : RG-REF-02 est une
 * troncature signalée (⚠️), pas un refus (⛔, contrairement à RG-REF-01 sur
 * la référence) — une contrainte de longueur romprait la saisie au lieu de
 * la corriger. La troncature est une transformation explicite faite par
 * `CreerModifierProduitUseCase`, jamais une erreur de validation.
 */
final class CreerModifierProduitCommande
{
    public function __construct(
        public readonly ?string $idProduit,
        #[Assert\NotBlank(message: 'La référence est obligatoire.')]
        #[Assert\Length(max: 20, maxMessage: 'La référence ne peut pas dépasser 20 caractères.')]
        public readonly string $reference,
        #[Assert\NotBlank(message: 'Le libellé est obligatoire.')]
        public readonly string $libelle,
        public readonly ?string $description,
        public readonly ?string $idMagasin,
    ) {
    }
}
