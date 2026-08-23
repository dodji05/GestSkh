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

    public function testNumBonLivraisonVideEstRefuse(): void
    {
        $commande = new ValiderLivraisonSansBonCommandeCommande(
            idClient: '1',
            commun: null,
            numBonLivraison: '',
            numFacture: null,
            numProforma: null,
            dateLivraison: null,
            lignes: [],
        );

        $violations = $this->validator->validate($commande);

        self::assertGreaterThan(0, $violations->count());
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
