<?php

declare(strict_types=1);

namespace App\Tests\Architecture;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * AR-07 — `doctrine:schema:update` et `doctrine:schema:drop` doivent rester hors
 * d'atteinte (App\Infrastructure\Doctrine\RemoveDangerousSchemaCommandsPass).
 *
 * La passe de compilation ignore silencieusement un identifiant de service
 * inconnu, afin de ne pas casser le build si doctrine-bundle le renomme d'une
 * version à l'autre. Ce test est donc le SEUL point qui signalerait que la
 * protection a sauté.
 */
final class SchemaCommandsGuardTest extends KernelTestCase
{
    private Application $application;

    protected function setUp(): void
    {
        $this->application = new Application(self::bootKernel());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function commandesInterditesProvider(): iterable
    {
        yield 'doctrine:schema:update' => ['doctrine:schema:update'];
        yield 'doctrine:schema:drop' => ['doctrine:schema:drop'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function commandesLegitimesProvider(): iterable
    {
        yield 'doctrine:schema:validate' => ['doctrine:schema:validate'];
        yield 'doctrine:mapping:info' => ['doctrine:mapping:info'];
        yield 'doctrine:migrations:migrate' => ['doctrine:migrations:migrate'];
        yield 'doctrine:migrations:diff' => ['doctrine:migrations:diff'];
        yield 'doctrine:migrations:status' => ['doctrine:migrations:status'];
    }

    #[DataProvider('commandesInterditesProvider')]
    public function testLaCommandeEstIntrouvable(string $commande): void
    {
        self::assertFalse(
            $this->application->has($commande),
            sprintf('AR-07: %s doit être retirée du conteneur (structure legacy figée)', $commande),
        );
    }

    /**
     * Contre-épreuve : sans elle, le test ci-dessus passerait aussi si TOUTES les
     * commandes doctrine avaient disparu.
     */
    #[DataProvider('commandesLegitimesProvider')]
    public function testLaCommandeLegitimeResteDisponible(string $commande): void
    {
        self::assertTrue(
            $this->application->has($commande),
            sprintf('AR-07: %s doit rester disponible', $commande),
        );
    }
}
