<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Entity;

use App\Domain\Entity\Commande;
use PHPUnit\Framework\TestCase;

final class CommandeTest extends TestCase
{
    public function testEstAutoGenereeModifiableEstFauxPourAlc(): void
    {
        $commande = new Commande();
        $commande->setType('ALC');
        $commande->setEstRegularise(false);

        self::assertFalse($commande->estAutoGenereeModifiable());
    }

    public function testEstAutoGenereeModifiableEstVraiPourSbcNonRegularise(): void
    {
        $commande = new Commande();
        $commande->setType('SBC');
        $commande->setEstRegularise(false);

        self::assertTrue($commande->estAutoGenereeModifiable());
    }

    public function testEstAutoGenereeModifiableEstFauxPourSbcRegularise(): void
    {
        $commande = new Commande();
        $commande->setType('SBC');
        $commande->setEstRegularise(true);

        self::assertFalse($commande->estAutoGenereeModifiable());
    }

    public function testEstAutoGenereeModifiableEstVraiPourVdMemeRegularise(): void
    {
        $commande = new Commande();
        $commande->setType('VD');
        $commande->setEstRegularise(true);

        self::assertTrue($commande->estAutoGenereeModifiable());
    }
}
