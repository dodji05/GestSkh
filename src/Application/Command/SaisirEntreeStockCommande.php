<?php

declare(strict_types=1);

namespace App\Application\Command;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * DTO de saisie du formulaire UC-M3-01 (entrée de stock, un seul cas de
 * saisie — pas de distinction création/modification comme
 * `CreerModifierProduitCommande` : une entrée de stock validée n'est jamais
 * modifiée en place, cf. CLAUDE.md « Modification d'un BL validé » — même
 * mécanisme snapshot + suppression + recréation pour l'entrée de stock,
 * porté par la Tâche 3, pas ce DTO).
 *
 * `idMagasin` est délibérément SANS `Assert\NotBlank` : RG-APP-01 (« Fournisseur,
 * magasin et date sont obligatoires. ») est portée ici par `idFournisseur`,
 * `refLivraison` et `dateAppro` — le magasin a son propre message RG-APP-02
 * (« Veuillez sélectionner un magasin. »), distinct, levé par
 * `MagasinObligatoireException::pourEntreeStock()` dans le use case (Tâche 2),
 * pas par le validateur Symfony (brief Tâche 1, décision #2 du plan). `idMagasin`
 * reste donc nullable ici.
 *
 * `dateAppro` en `\DateTimeImmutable` (et non `string`) : cohérent avec le
 * type déjà utilisé par l'entité `EntreeStock::$dateAppro` — aucun autre DTO
 * du projet ne valide de date de formulaire à ce jour (recherché dans
 * `src/Application/Command/`), donc pas de patron `Assert\Date` existant à
 * reprendre ; un formulaire Symfony `DateType` produit nativement un
 * `\DateTimeImmutable`, ce qui rend `Assert\Date` (qui valide une chaîne)
 * inutile ici — le typage PHP fait déjà ce travail.
 *
 * `lignes` n'a volontairement aucune contrainte `Assert` : RG-APP-01 ne porte
 * que sur fournisseur/magasin/date, pas sur les lignes (RG-APP-04, quantité
 * par ligne, est validée plus loin par `GestionnaireStock`).
 */
final class SaisirEntreeStockCommande
{
    /**
     * @param list<LigneEntreeStockCommande> $lignes
     */
    public function __construct(
        public readonly ?string $idMagasin,
        #[Assert\NotBlank(message: 'Fournisseur, magasin et date sont obligatoires.')]
        public readonly ?string $idFournisseur,
        #[Assert\NotBlank(message: 'Fournisseur, magasin et date sont obligatoires.')]
        public readonly string $refLivraison,
        #[Assert\NotBlank(message: 'Fournisseur, magasin et date sont obligatoires.')]
        public readonly ?\DateTimeImmutable $dateAppro,
        public readonly array $lignes,
    ) {
    }
}
