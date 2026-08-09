<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Service;

use App\Domain\Entity\Magasin;
use App\Domain\Service\GenerateurNumeroInventaire;
use App\Infrastructure\Repository\InventaireRepository;
use PHPUnit\Framework\TestCase;

/**
 * Task 1 (M6) : format `INV-{IDMagasin}-{année}-{séquence}`, séquence sur 4
 * chiffres zero-paddée, remise à zéro annuelle (voir docblock du générateur
 * pour la justification de ces choix). `InventaireRepository` est mocké ici
 * (contrairement à `GenerateurNumeroBonCommandeAutoTest`, service pur) —
 * c'est précisément la divergence de patron documentée dans le générateur.
 */
final class GenerateurNumeroInventaireTest extends TestCase
{
    private function creerMagasin(string $id): Magasin
    {
        $magasin = new Magasin();
        $reflection = new \ReflectionProperty(Magasin::class, 'idMagasin');
        $reflection->setAccessible(true);
        $reflection->setValue($magasin, $id);

        return $magasin;
    }

    public function testAssembleLeNumeroAuFormatAttenduPourLaPremiereSequence(): void
    {
        $magasin = $this->creerMagasin('1');

        $repository = $this->createMock(InventaireRepository::class);
        $repository->expects(self::once())
            ->method('compterPourMagasinEtAnnee')
            ->with($magasin, 2026)
            ->willReturn(0);

        $generateur = new GenerateurNumeroInventaire($repository);
        $numero = $generateur->generer($magasin, new \DateTimeImmutable('2026-03-14'));

        self::assertSame('INV-1-2026-0001', $numero);
    }

    public function testIncrementeLaSequenceAPartirDuCompteurExistant(): void
    {
        $magasin = $this->creerMagasin('2');

        $repository = $this->createMock(InventaireRepository::class);
        $repository->expects(self::once())
            ->method('compterPourMagasinEtAnnee')
            ->with($magasin, 2026)
            ->willReturn(41);

        $generateur = new GenerateurNumeroInventaire($repository);
        $numero = $generateur->generer($magasin, new \DateTimeImmutable('2026-11-01'));

        self::assertSame('INV-2-2026-0042', $numero);
    }

    public function testZeroPaddeLaSequenceSurQuatreChiffres(): void
    {
        $magasin = $this->creerMagasin('1');

        $repository = $this->createMock(InventaireRepository::class);
        $repository->expects(self::once())
            ->method('compterPourMagasinEtAnnee')
            ->willReturn(8);

        $generateur = new GenerateurNumeroInventaire($repository);
        $numero = $generateur->generer($magasin, new \DateTimeImmutable('2026-01-01'));

        self::assertSame('INV-1-2026-0009', $numero);
    }

    /**
     * La séquence dépend de l'année passée dans `$date` — deux magasins
     * différents, deux années différentes, deux comptages indépendants
     * (RG-INV-02 est par magasin, la séquence est par magasin ET année).
     */
    public function testUneNouvelleAnneeRepartAUnSiLeCompteurRetourneZero(): void
    {
        $magasin = $this->creerMagasin('3');

        $repository = $this->createMock(InventaireRepository::class);
        $repository->expects(self::once())
            ->method('compterPourMagasinEtAnnee')
            ->with($magasin, 2027)
            ->willReturn(0);

        $generateur = new GenerateurNumeroInventaire($repository);
        $numero = $generateur->generer($magasin, new \DateTimeImmutable('2027-01-01'));

        self::assertSame('INV-3-2027-0001', $numero);
    }
}
