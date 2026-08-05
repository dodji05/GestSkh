<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\Command;

use App\Application\Command\CreerModifierProduitCommande;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Validation de forme du DTO UC-M2-01, sans kernel : seules des contraintes
 * Symfony standard (`NotBlank`, `Length`) sont utilisées, contrairement à
 * `ChangerMotDePasseCommande` (contrainte personnalisée `MotDePasseValide`,
 * qui justifiait le passage par le conteneur dans ses propres tests).
 *
 * RG-REF-01 (référence, ⛔) est vérifiée ici pour son volet FORME
 * (20 caractères max) — le volet unicité (base de données) est du ressort
 * de `CreerModifierProduitUseCaseTest`, seul endroit où une référence
 * dupliquée peut être observée.
 *
 * RG-REF-02 (libellé, ⚠️) n'a délibérément AUCUNE contrainte `Length` ici :
 * la troncature n'est pas un refus de validation, voir le docblock du DTO.
 */
final class CreerModifierProduitCommandeTest extends TestCase
{
    private ValidatorInterface $validator;

    protected function setUp(): void
    {
        $this->validator = Validation::createValidatorBuilder()
            ->enableAttributeMapping()
            ->getValidator();
    }

    public function testUneCommandeValideNeProduitAucuneViolation(): void
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: 'REF-001',
            libelle: 'Un produit',
            description: 'Une description',
            idMagasin: '1',
        );

        self::assertCount(0, $this->validator->validate($commande));
    }

    public function testUneReferenceVideEstRefusee(): void
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: '',
            libelle: 'Un produit',
            description: null,
            idMagasin: '1',
        );

        self::assertGreaterThan(0, \count($this->validator->validate($commande)));
    }

    /**
     * RG-REF-01, volet forme : « La référence ne peut pas dépasser 20
     * caractères. » (message exact de la matrice des règles, docs/Lot2/07).
     */
    public function testUneReferenceDePlusDeVingtCaracteresEstRefuseeAvecLeMessageDeLaMatrice(): void
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: str_repeat('A', 21),
            libelle: 'Un produit',
            description: null,
            idMagasin: '1',
        );

        $violations = $this->validator->validate($commande);

        self::assertGreaterThan(0, \count($violations));
        self::assertSame('La référence ne peut pas dépasser 20 caractères.', $violations[0]->getMessage());
    }

    public function testUneReferenceDeVingtCaracteresExactementEstAcceptee(): void
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: str_repeat('A', 20),
            libelle: 'Un produit',
            description: null,
            idMagasin: '1',
        );

        self::assertCount(0, $this->validator->validate($commande));
    }

    public function testUnLibelleVideEstRefuse(): void
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: 'REF-001',
            libelle: '',
            description: null,
            idMagasin: '1',
        );

        self::assertGreaterThan(0, \count($this->validator->validate($commande)));
    }

    /**
     * RG-REF-02 : un libellé de plus de 40 caractères N'EST PAS une erreur de
     * validation — seulement une troncature signalée, faite par le use case.
     */
    public function testUnLibelleDePlusDeQuaranteCaracteresNestPasUneErreurDeValidation(): void
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: 'REF-001',
            libelle: str_repeat('L', 60),
            description: null,
            idMagasin: '1',
        );

        self::assertCount(0, $this->validator->validate($commande));
    }

    /**
     * `idMagasin` n'a AUCUNE contrainte Assert (contrairement à `reference`
     * et `libelle`) : RG-REF-03 est une règle métier conditionnelle
     * (obligatoire seulement à la création), vérifiée par
     * `MagasinObligatoireException` dans le use case — pas par le validateur
     * de formulaire, qui ne connaît pas le contexte création/modification.
     */
    public function testUnIdMagasinNulNestPasUneErreurDeValidationDuDto(): void
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: 'REF-001',
            libelle: 'Un produit',
            description: null,
            idMagasin: null,
        );

        self::assertCount(0, $this->validator->validate($commande));
    }
}
