<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\Command;

use App\Application\Command\ValiderLivraisonSansBonCommandeCommande;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Validation de forme du DTO UC-M4-02/03 (Cas 2 `SBC`), sans kernel — même
 * patron que `CreerModifierProduitCommandeTest` (M2). Couvre spécifiquement
 * la borne `Assert\Length(max: 33)` sur `numBonLivraison` posée dès la
 * création de ce DTO (Tâche 1, brief) : `33 = 50 (VARCHAR de
 * Commande.NuméroBonCommande) - 17 (longueur fixe du gabarit
 * BC-{d/m/Y}-BL- produit par GenerateurNumeroBonCommandeAuto::genererDepuisBL())`.
 */
final class ValiderLivraisonSansBonCommandeCommandeTest extends TestCase
{
    private ValidatorInterface $validator;

    protected function setUp(): void
    {
        $this->validator = Validation::createValidatorBuilder()
            ->enableAttributeMapping()
            ->getValidator();
    }

    /**
     * CORRECTIF (04/09/2026, information communiquée tardivement par le
     * porteur de projet) : le numéro de BL est FACULTATIF — une valeur
     * vide/null n'est PLUS un motif de refus au niveau de la validation de
     * forme du DTO (`Assert\NotBlank` retiré). Le use case
     * (`ValiderLivraisonSansBonCommandeUseCase`) génère un numéro via
     * `GenerateurNumeroBonLivraisonAuto` quand absent — comportement
     * couvert par `ValiderLivraisonSansBonCommandeUseCaseTest`, pas ici
     * (ce test-ci ne couvre que la validation de FORME, sans kernel).
     */
    public function testNumBonLivraisonVideEstAccepte(): void
    {
        $commande = new ValiderLivraisonSansBonCommandeCommande(
            idClient: '1',
            commun: null,
            numBonLivraison: '',
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            lignes: [],
        );

        $violations = $this->validator->validate($commande);

        self::assertCount(0, $violations, (string) $violations);
    }

    public function testNumBonLivraisonNullEstAccepte(): void
    {
        $commande = new ValiderLivraisonSansBonCommandeCommande(
            idClient: '1',
            commun: null,
            numBonLivraison: null,
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            lignes: [],
        );

        $violations = $this->validator->validate($commande);

        self::assertCount(0, $violations, (string) $violations);
    }

    public function testNumBonLivraisonDeTrenteTroisCaracteresEstAccepte(): void
    {
        $commande = new ValiderLivraisonSansBonCommandeCommande(
            idClient: '1',
            commun: null,
            numBonLivraison: str_repeat('9', 33),
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            lignes: [],
        );

        $violations = $this->validator->validate($commande);

        self::assertCount(0, $violations);
    }

    public function testNumBonLivraisonDeTrenteQuatreCaracteresEstRefuse(): void
    {
        $commande = new ValiderLivraisonSansBonCommandeCommande(
            idClient: '1',
            commun: null,
            numBonLivraison: str_repeat('9', 34),
            numFacture: null,
            numProforma: null,
            dateLivraison: null,
            lignes: [],
        );

        $violations = $this->validator->validate($commande);

        self::assertGreaterThan(0, $violations->count());
    }
}
