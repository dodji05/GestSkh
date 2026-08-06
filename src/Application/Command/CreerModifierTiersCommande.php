<?php

declare(strict_types=1);

namespace App\Application\Command;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * DTO de saisie UNIQUE du formulaire UC-M2-03 (création et modification d'un
 * client OU d'un fournisseur — docs/Lot2/05_SFD_Specifications_Fonctionnelles.md
 * §UC-M2-03), partagé entre `CreerModifierClientUseCase` et
 * `CreerModifierFournisseurUseCase`.
 *
 * DÉCISION DE CONCEPTION (les deux entités ne sont PAS symétriques — voir
 * `Client`/`Fournisseur`, M0) : plutôt que deux DTOs quasi identiques, un
 * DTO unique dont les champs propres à une seule entité sont simplement
 * `nullable` et ignorés par l'autre use case :
 *   - `email` et `codeClient` : Client SEULEMENT (`Fournisseur` n'a ni l'un
 *     ni l'autre).
 *   - `observations` : Fournisseur SEULEMENT (`Client` n'a pas ce champ).
 *   - `nom`, `numeroIfu`, `telephone` : communs aux deux (`Client.Nom` /
 *     `Fournisseur.NomFourniseur` — faute d'orthographe figée du
 *     dictionnaire, CLAUDE.md « points d'attention » — portent le même sens
 *     métier malgré des noms de colonne différents).
 * Le formulaire Twig n'affiche que les champs pertinents pour le type en
 * cours (`templates/referentiel/tiers/formulaire.html.twig`), donc
 * l'utilisateur ne voit jamais un champ qui ne le concerne pas — seul le DTO
 * PHP porte l'union des deux ensembles de champs.
 *
 * `idTiers` distingue création (`null`) de modification (renseigné), même
 * patron que `CreerModifierProduitCommande::$idProduit`.
 *
 * `confirmerMalgreSimilarite` : RG-REF-07, alerte non bloquante — positionné
 * à `true` seulement quand l'utilisateur a explicitement coché la case
 * affichée après un premier refus pour similarité (flux à deux soumissions,
 * même patron que le récapitulatif de transfert de produit, Tâche 4).
 */
final class CreerModifierTiersCommande
{
    public function __construct(
        public readonly ?string $idTiers,
        #[Assert\NotBlank(message: 'Le nom est obligatoire.')]
        #[Assert\Length(max: 200, maxMessage: 'Le nom ne peut pas dépasser 200 caractères.')]
        public readonly string $nom,
        #[Assert\Length(max: 50, maxMessage: 'Le numéro IFU ne peut pas dépasser 50 caractères.')]
        public readonly ?string $numeroIfu,
        #[Assert\Length(max: 20, maxMessage: 'Le téléphone ne peut pas dépasser 20 caractères.')]
        public readonly ?string $telephone,
        #[Assert\Length(max: 50, maxMessage: 'L\'email ne peut pas dépasser 50 caractères.')]
        public readonly ?string $email,
        #[Assert\Length(max: 50, maxMessage: 'Le code client ne peut pas dépasser 50 caractères.')]
        public readonly ?string $codeClient,
        public readonly ?string $observations,
        public readonly bool $confirmerMalgreSimilarite = false,
    ) {
    }
}
