<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Service;

use App\Domain\Service\DetecteurSimilarite;
use PHPUnit\Framework\TestCase;

/**
 * RG-REF-07 : une alerte de similarité est proposée avant création d'un
 * client ou d'un fournisseur (non bloquant — simple confirmation).
 */
final class DetecteurSimilariteTest extends TestCase
{
    private DetecteurSimilarite $detecteur;

    protected function setUp(): void
    {
        $this->detecteur = new DetecteurSimilarite();
    }

    public function testRetourneNullQuandAucunNomExistantNestFourni(): void
    {
        self::assertNull($this->detecteur->estSimilaire('SARL Dupont', []));
    }

    public function testRetourneNullQuandAucunNomNestSuffisammentSimilaire(): void
    {
        $nomsExistants = ['Établissements Martin', 'Fournitures Générales du Nord'];

        self::assertNull($this->detecteur->estSimilaire('SARL Dupont', $nomsExistants));
    }

    public function testDetecteUneQuasiIdentiteAUneSimpleFauteDeFrappePres(): void
    {
        $nomsExistants = ['Établissements Martin et Fils'];

        self::assertSame(
            'Établissements Martin et Fils',
            $this->detecteur->estSimilaire('Établissement Martin et Fils', $nomsExistants),
        );
    }

    public function testRetourneLeNomIdentiqueCommeCasLimiteDeSimilarite(): void
    {
        $nomsExistants = ['SARL Dupont'];

        self::assertSame('SARL Dupont', $this->detecteur->estSimilaire('SARL Dupont', $nomsExistants));
    }

    public function testRetourneLePremierNomSimilaireRencontreParmiPlusieurs(): void
    {
        $nomsExistants = ['Rien à voir', 'SARL Dupont', 'SARL Dupont2'];

        self::assertSame('SARL Dupont', $this->detecteur->estSimilaire('SARL Dupont', $nomsExistants));
    }

    public function testAccepteUnIterableGenerique(): void
    {
        $generateur = (static function (): iterable {
            yield 'Rien à voir';
            yield 'SARL Dupont';
        })();

        self::assertSame('SARL Dupont', $this->detecteur->estSimilaire('SARL Dupont', $generateur));
    }
}
