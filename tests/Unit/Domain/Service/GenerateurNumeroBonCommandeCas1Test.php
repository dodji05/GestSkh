<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Service;

use App\Domain\Service\GenerateurNumeroBonCommandeCas1;
use App\Infrastructure\Repository\CommandeRepository;
use PHPUnit\Framework\TestCase;

/**
 * Révision v2.2 bis (docs/superpowers/specs/2026-08-22-confirmation-bl-et-modification-bc-design.md,
 * §4) : format `BC-{IDMagasin}-{année}-{mois}-{séquence}`, séquence sur 4
 * chiffres zero-paddée, remise à zéro CHAQUE MOIS (pas chaque année, à la
 * différence de `GenerateurNumeroInventaire`) — décision explicite du
 * porteur de projet. `CommandeRepository` est mocké ici, même patron que
 * `GenerateurNumeroInventaireTest` (service NON pur, dépendance base pour la
 * séquence).
 */
final class GenerateurNumeroBonCommandeCas1Test extends TestCase
{
    public function testAssembleLeNumeroAuFormatAttenduPourLaPremiereSequence(): void
    {
        $repository = $this->createMock(CommandeRepository::class);
        $repository->expects(self::once())
            ->method('compterPourMagasinEtMois')
            ->with('1', 2026, 8)
            ->willReturn(0);

        $generateur = new GenerateurNumeroBonCommandeCas1($repository);
        $numero = $generateur->generer('1', new \DateTimeImmutable('2026-08-14'));

        self::assertSame('BC-1-2026-08-0001', $numero);
    }

    public function testIncrementeLaSequenceAPartirDuCompteurExistant(): void
    {
        $repository = $this->createMock(CommandeRepository::class);
        $repository->expects(self::once())
            ->method('compterPourMagasinEtMois')
            ->with('2', 2026, 1)
            ->willReturn(41);

        $generateur = new GenerateurNumeroBonCommandeCas1($repository);
        $numero = $generateur->generer('2', new \DateTimeImmutable('2026-01-05'));

        self::assertSame('BC-2-2026-01-0042', $numero);
    }

    public function testZeroPaddeLaSequenceSurQuatreChiffresEtLeMoisSurDeuxChiffres(): void
    {
        $repository = $this->createMock(CommandeRepository::class);
        $repository->expects(self::once())
            ->method('compterPourMagasinEtMois')
            ->willReturn(8);

        $generateur = new GenerateurNumeroBonCommandeCas1($repository);
        $numero = $generateur->generer('1', new \DateTimeImmutable('2026-03-01'));

        self::assertSame('BC-1-2026-03-0009', $numero);
    }

    /**
     * La séquence dépend du MOIS passé dans `$date` — deux mois différents,
     * même magasin, deux comptages indépendants (contrairement à
     * `GenerateurNumeroInventaire` qui remet à zéro par ANNÉE).
     */
    public function testUnNouveauMoisRepartAUnSiLeCompteurRetourneZero(): void
    {
        $repository = $this->createMock(CommandeRepository::class);
        $repository->expects(self::once())
            ->method('compterPourMagasinEtMois')
            ->with('3', 2026, 9)
            ->willReturn(0);

        $generateur = new GenerateurNumeroBonCommandeCas1($repository);
        $numero = $generateur->generer('3', new \DateTimeImmutable('2026-09-01'));

        self::assertSame('BC-3-2026-09-0001', $numero);
    }
}
