<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Service;

use App\Domain\Service\GenerateurCodeBarreEan13;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * RG-REF-12 : EAN-13 à préfixe '2', séquentiel, clé de contrôle calculée
 * (norme GS1 standard).
 */
final class GenerateurCodeBarreEan13Test extends TestCase
{
    private GenerateurCodeBarreEan13 $generateur;

    protected function setUp(): void
    {
        $this->generateur = new GenerateurCodeBarreEan13();
    }

    public function testGenereUnCodeDeTreizeChiffresAvecLePrefixeInterne(): void
    {
        $code = $this->generateur->genererDepuisSequentiel(42);

        self::assertMatchesRegularExpression('/^2\d{12}$/', $code);
    }

    public function testCorpsZeroPaddeSurOnzeChiffres(): void
    {
        $code = $this->generateur->genererDepuisSequentiel(42);

        // '2' + 11 chiffres zero-paddés (donc 00000000042) + 1 clé.
        self::assertSame('200000000042', substr($code, 0, 12));
    }

    /**
     * Vérification de l'algorithme de clé de contrôle EAN-13 (norme GS1
     * standard) sur un exemple RÉEL connu (l'exemple canonique du dentifrice
     * Blend-a-med, référencé notamment par la documentation GS1/Wikipedia) :
     * corps "400638133393" -> clé 1, code complet "4006381333931".
     *
     * Calcul manuel indépendant, pour ne pas être seulement autocohérent
     * avec l'implémentation :
     *   positions impaires (1,3,5,7,9,11) = 4,0,3,1,3,9 -> somme = 20, poids 1 -> 20
     *   positions paires   (2,4,6,8,10,12) = 0,6,8,3,3,3 -> somme = 23, poids 3 -> 69
     *   somme totale = 89 ; 89 mod 10 = 9 ; clé = (10 - 9) mod 10 = 1.
     *
     * calculerCle() est private (fidèle au brief) : on l'atteint par
     * réflexion plutôt que de changer sa visibilité pour le seul besoin du
     * test.
     */
    public function testCalculDeCleSurUnExempleEan13ReelConnu(): void
    {
        $methode = new \ReflectionMethod(GenerateurCodeBarreEan13::class, 'calculerCle');

        $cle = $methode->invoke($this->generateur, '400638133393');

        self::assertSame(1, $cle);
    }

    /**
     * Second exemple réel indépendant, pour s'assurer que le premier cas
     * n'est pas une coïncidence : corps GS1 "301762042200" (code-barre
     * commercial d'un pot de Nutella 400g) -> clé 3, code complet
     * "3017620422003".
     *
     * Calcul manuel indépendant :
     *   positions impaires (1,3,5,7,9,11) = 3,1,6,0,2,0 -> somme = 12, poids 1 -> 12
     *   positions paires   (2,4,6,8,10,12) = 0,7,2,4,2,0 -> somme = 15, poids 3 -> 45
     *   somme totale = 57 ; 57 mod 10 = 7 ; clé = (10 - 7) mod 10 = 3.
     */
    #[DataProvider('exemplesEan13Reels')]
    public function testCalculDeCleSurPlusieursExemplesEan13Reels(string $corps12Chiffres, int $cleAttendue): void
    {
        $methode = new \ReflectionMethod(GenerateurCodeBarreEan13::class, 'calculerCle');

        self::assertSame($cleAttendue, $methode->invoke($this->generateur, $corps12Chiffres));
    }

    /**
     * @return iterable<string, array{0: string, 1: int}>
     */
    public static function exemplesEan13Reels(): iterable
    {
        // Blend-a-med (exemple canonique GS1/Wikipedia) : 4006381333931.
        yield 'blend-a-med' => ['400638133393', 1];

        // Nutella 400g (code-barre commercial courant) : 3017620422003.
        yield 'nutella-400g' => ['301762042200', 3];
    }

    public function testCoherenceInterneEntreGenererDepuisSequentielEtLaCleCalculee(): void
    {
        $code = $this->generateur->genererDepuisSequentiel(123456789);

        $corps = substr($code, 0, 12);
        $cleGeneree = (int) substr($code, 12, 1);

        $methode = new \ReflectionMethod(GenerateurCodeBarreEan13::class, 'calculerCle');
        $cleAttendue = $methode->invoke($this->generateur, $corps);

        self::assertSame($cleAttendue, $cleGeneree);
    }
}
