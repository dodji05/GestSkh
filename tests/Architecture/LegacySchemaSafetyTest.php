<?php

declare(strict_types=1);

namespace App\Tests\Architecture;

use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Périmètre réel de schema_filter (voir config/packages/doctrine.yaml) : il masque
 * uniquement les assets SANS mapping Doctrine aux outils d'introspection. Il ne
 * protège PAS les 15 tables legacy, qui sont toutes mappées — la protection de la
 * règle CLAUDE.md #1 repose sur la discipline de process (jamais de schema:update
 * --force), pas sur ce mécanisme. Restriction de privilèges MySQL : reportée à un
 * module ultérieur (décision validée le 2026-07-25).
 */
final class LegacySchemaSafetyTest extends KernelTestCase
{
    private const TABLES_FIGEES = [
        'Commande', 'LigneCde', 'BonLivraison', 'LigneBL',
        'EntréeStock', 'LigneEntreStock', 'Produit', 'Stock',
        'Client', 'Fournisseur', 'Magasin', 'Magasinier',
        'ProduitSelectionne', 'Login', 'user',
    ];

    private const TABLES_NOUVELLES_ET_BOOKKEEPING = [
        'MouvementStock', 'AuditLog', 'Inventaire', 'LigneInventaire',
        'doctrine_migration_versions',
    ];

    public function testSchemaFilterHidesOnlyTrulyUnmappedAssetsFromIntrospection(): void
    {
        self::bootKernel();
        $connection = self::getContainer()->get('doctrine')->getConnection();
        $filter = $connection->getConfiguration()->getSchemaAssetsFilter();

        self::assertNotNull($filter, 'schema_filter doit être configuré (config/packages/doctrine.yaml)');

        foreach (self::TABLES_NOUVELLES_ET_BOOKKEEPING as $table) {
            self::assertTrue($filter($table), sprintf('"%s" doit passer le filtre (table nouvelle ou bookkeeping des migrations)', $table));
        }

        self::assertFalse(
            $filter('messenger_messages'),
            'Une table non mappée (ex. Messenger) doit être masquée par le filtre — c\'est son rôle réel.',
        );
    }

    /**
     * Documente (sans y remédier) la limite connue : SchemaTool réélargit le filtre
     * pour toute table mappée. Ce test échoue si Doctrine change un jour ce
     * comportement, pour qu'on le remarque plutôt que de continuer sur une hypothèse
     * caduque — il n'affirme PAS que c'est sûr, seulement que c'est le comportement
     * actuel, documenté et accepté (discipline de process en attendant mieux).
     */
    public function testKnownLimitationSchemaToolStillSeesMappedLegacyTables(): void
    {
        self::bootKernel();
        $entityManager = self::getContainer()->get('doctrine')->getManager();

        $schemaTool = new SchemaTool($entityManager);
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $sqlStatements = $schemaTool->getUpdateSchemaSql($metadata);

        $touchesALegacyTable = false;
        foreach ($sqlStatements as $sql) {
            foreach (self::TABLES_FIGEES as $table) {
                if (str_contains(strtolower($sql), strtolower($table))) {
                    $touchesALegacyTable = true;
                    break 2;
                }
            }
        }

        self::assertTrue(
            $touchesALegacyTable,
            'Comportement attendu à ce jour (voir PHPDoc de la classe) : si ceci devient false, '
            . 'schema_filter protège enfin les tables mappées — à documenter et à réévaluer, '
            . 'ce n\'est pas un échec à corriger aveuglément.',
        );
    }
}
