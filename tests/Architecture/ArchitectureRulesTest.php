<?php

declare(strict_types=1);

namespace App\Tests\Architecture;

use PHPUnit\Framework\TestCase;

final class ArchitectureRulesTest extends TestCase
{
    public function testAr01NoControllerInjectsEntityManager(): void
    {
        $files = $this->phpFilesIn(__DIR__ . '/../../src/Controller');

        // Sans cette garde, le test passerait « en silence » si le répertoire
        // était vidé ou renommé : vert, mais ne prouvant plus rien.
        self::assertNotEmpty($files, 'AR-01: aucun fichier scanné dans src/Controller — le test ne prouve rien');

        foreach ($files as $file) {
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
        $files = $this->phpFilesIn(__DIR__ . '/../../src/Controller');

        self::assertNotEmpty($files, 'AR-02: aucun fichier scanné dans src/Controller — le test ne prouve rien');

        foreach ($files as $file) {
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

    /**
     * PORTÉE LIMITÉE — à lire avant de conclure quoi que ce soit d'un AR-05 vert.
     *
     * Vérifie uniquement l'absence de remove() sur les repositories. Ne détecte
     * PAS un appel direct à $entityManager->remove() ailleurs dans le code.
     * AR-05 vert ne signifie donc pas « l'immuabilité est garantie », seulement
     * « les repositories n'offrent aucune porte d'entrée ».
     *
     * CE QUI GARANTIT RÉELLEMENT L'IMMUABILITÉ (livré par M7) : les privilèges
     * MySQL eux-mêmes. L'application se connecte sous `skh_app`, qui ne détient
     * que SELECT et INSERT sur MouvementStock et AuditLog — jamais UPDATE ni
     * DELETE (bin/provision-skh-app-user.sh, docs/Lot3/10_Securite.md §5.2).
     * Un $entityManager->remove() échappant à ce test se heurterait donc au
     * SGBD, erreur 1142 « command denied », y compris en cas d'injection SQL.
     * C'est vérifié pour de bon par les tests A-05/A-06 de
     * tests/Architecture/AuditImmutabilityTest.php, qui tentent réellement
     * l'UPDATE et le DELETE via la connexion applicative.
     *
     * Cette garantie a été préférée au listener Doctrine preRemove/preUpdate
     * un temps envisagé : un listener se contourne (SQL natif, DQL, autre
     * client de la base — WinDev tourne en parallèle sur la même base), un
     * privilège SGBD non.
     */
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
        $files = $this->phpFilesIn(__DIR__ . '/../../src/Application/UseCase');

        self::assertNotEmpty($files, 'AR-06: aucun fichier scanné dans src/Application/UseCase — le test ne prouve rien');

        foreach ($files as $file) {
            self::assertStringContainsString(
                'wrapInTransaction(',
                file_get_contents($file),
                sprintf('AR-06: %s doit ouvrir/fermer sa transaction via wrapInTransaction()', $file),
            );
        }
    }

    /**
     * Parcourt le répertoire de façon RÉCURSIVE : les modules à venir créeront
     * des sous-répertoires (Controller/Vente/, Application/UseCase/Stock/…) et
     * un \DirectoryIterator simple cesserait alors de les couvrir, en silence.
     *
     * @return list<string>
     */
    private function phpFilesIn(string $directory): array
    {
        if (!is_dir($directory)) {
            return [];
        }

        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterator as $fileInfo) {
            if ($fileInfo->isFile() && $fileInfo->getExtension() === 'php') {
                $files[] = $fileInfo->getPathname();
            }
        }

        sort($files);

        return $files;
    }
}
