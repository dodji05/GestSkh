<?php

declare(strict_types=1);

namespace App\Tests\Architecture;

use PHPUnit\Framework\TestCase;

final class ArchitectureRulesTest extends TestCase
{
    public function testAr01NoControllerInjectsEntityManager(): void
    {
        foreach ($this->phpFilesIn(__DIR__ . '/../../src/Controller') as $file) {
            $contents = file_get_contents($file);
            self::assertStringNotContainsString(
                'EntityManagerInterface',
                $contents,
                sprintf('AR-01: %s ne doit pas injecter EntityManagerInterface', $file),
            );
            self::assertStringNotContainsString(
                'EntityManager ',
                $contents,
                sprintf('AR-01: %s ne doit pas injecter EntityManager', $file),
            );
        }
    }

    public function testAr02NoControllerCallsFlush(): void
    {
        foreach ($this->phpFilesIn(__DIR__ . '/../../src/Controller') as $file) {
            self::assertStringNotContainsString(
                '->flush(',
                file_get_contents($file),
                sprintf('AR-02: %s ne doit pas appeler flush()', $file),
            );
        }
    }

    public function testAr04ImmutableEntitiesHaveNoPublicSetters(): void
    {
        foreach (['MouvementStock', 'AuditLog'] as $class) {
            $reflection = new \ReflectionClass('App\\Domain\\Entity\\' . $class);
            foreach ($reflection->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                self::assertStringStartsNotWith(
                    'set',
                    $method->getName(),
                    sprintf('AR-04: %s::%s ne doit pas exister (entité immuable)', $class, $method->getName()),
                );
            }
        }
    }

    public function testAr05ImmutableRepositoriesHaveNoRemoveMethod(): void
    {
        foreach (['MouvementStockRepository', 'AuditLogRepository'] as $class) {
            $reflection = new \ReflectionClass('App\\Infrastructure\\Repository\\' . $class);
            self::assertFalse(
                $reflection->hasMethod('remove'),
                sprintf('AR-05: %s ne doit pas proposer remove()', $class),
            );
        }
    }

    public function testAr06EachUseCaseWrapsItsExecuteInATransaction(): void
    {
        foreach ($this->phpFilesIn(__DIR__ . '/../../src/Application/UseCase') as $file) {
            self::assertStringContainsString(
                'wrapInTransaction(',
                file_get_contents($file),
                sprintf('AR-06: %s doit ouvrir/fermer sa transaction via wrapInTransaction()', $file),
            );
        }
    }

    /**
     * @return list<string>
     */
    private function phpFilesIn(string $directory): array
    {
        if (!is_dir($directory)) {
            return [];
        }

        $files = [];
        foreach (new \DirectoryIterator($directory) as $fileInfo) {
            if ($fileInfo->isFile() && $fileInfo->getExtension() === 'php') {
                $files[] = $fileInfo->getPathname();
            }
        }

        return $files;
    }
}
