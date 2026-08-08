<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Service;

use App\Domain\Service\GenerateurNumeroBonCommandeAuto;
use PHPUnit\Framework\TestCase;

/**
 * BRD §3.2 (Cas 2/3), Dictionnaire A.1 : numéro provisoire
 * `BC-{date}-BL-{numBL}`. Format de date `d/m/Y` vérifié contre des exemples
 * RÉELS du dump de production (`docs/skh_db_06-01-2026_08-59-31.sql`, table
 * `Commande`), pas seulement autocohérent avec l'implémentation.
 */
final class GenerateurNumeroBonCommandeAutoTest extends TestCase
{
    private GenerateurNumeroBonCommandeAuto $generateur;

    protected function setUp(): void
    {
        $this->generateur = new GenerateurNumeroBonCommandeAuto();
    }

    public function testAssembleLeNumeroProvisoireAuFormatAttendu(): void
    {
        $numero = $this->generateur->genererDepuisBL('0001756', new \DateTimeImmutable('2025-01-14'));

        self::assertSame('BC-14/01/2025-BL-0001756', $numero);
    }

    /**
     * Second exemple réel indépendant tiré du même dump de production, pour
     * ne pas se fier à un seul cas : `BC-15/01/2025-BL-0003101`.
     */
    public function testAssembleLeNumeroProvisoireSurUnSecondExempleReel(): void
    {
        $numero = $this->generateur->genererDepuisBL('0003101', new \DateTimeImmutable('2025-01-15'));

        self::assertSame('BC-15/01/2025-BL-0003101', $numero);
    }

    public function testNeZeroPaddePasLeJourNiLeMoisAuDelaDeDeuxChiffres(): void
    {
        $numero = $this->generateur->genererDepuisBL('BL-1', new \DateTimeImmutable('2025-03-05'));

        self::assertSame('BC-05/03/2025-BL-BL-1', $numero);
    }
}
