<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Exception;

use App\Domain\Exception\CommandeDejaRegulariseeException;
use App\Domain\Exception\NumeroBonCommandeDoublonException;
use PHPUnit\Framework\TestCase;

/**
 * Vérifie les messages exacts RG-VTE-09/RG-VTE-10 (docs/Lot2/07_Matrice_Regles_Metier.md,
 * CLAUDE.md règle 8) construits par les factories statiques des deux
 * nouvelles exceptions de ce sous-lot (Tâche 1, brief).
 */
final class RegularisationExceptionsTest extends TestCase
{
    public function testCommandeDejaRegulariseeInterpoleLaDateAuFormatJourMoisAnnee(): void
    {
        $date = new \DateTimeImmutable('2026-01-14');

        $exception = CommandeDejaRegulariseeException::dejaRegularisee($date);

        self::assertSame(
            'Ce bon de commande a déjà été régularisé le 14/01/2026.',
            $exception->getMessage(),
        );
    }

    public function testNumeroBonCommandeDoublonPorteLeMessageExactDeLaMatrice(): void
    {
        $exception = NumeroBonCommandeDoublonException::pour();

        self::assertSame(
            'Ce numéro existe déjà pour ce client. Continuer ?',
            $exception->getMessage(),
        );
    }
}
