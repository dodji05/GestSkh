<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Domain\Entity\AuditLog;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Preuve que l'horodatage à la MILLISECONDE survit à l'aller-retour PHP → MySQL → PHP.
 *
 * Le dictionnaire (Partie B) impose DATETIME(3) sur `AuditLog.DateAction` et
 * `MouvementStock.SaisiLe`, et la matrice de traçabilité (Lot3/11) précise que le
 * « Quand » de la piste d'audit est daté à la milliseconde. Deux régressions
 * possibles, toutes deux couvertes ici :
 *
 *  - la colonne n'est plus DATETIME(3) → MySQL tronque à la seconde ;
 *  - le type Doctrine repasse à `datetime_immutable` → la fraction est perdue
 *    côté PHP AVANT l'envoi, et la colonne reçoit `.000` malgré son DDL correct.
 *
 * On vérifie donc la chaîne complète, y compris la chaîne BRUTE réellement
 * stockée par MySQL (lue en DBAL, hors ORM).
 */
final class HorodatageMillisecondeTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private Connection $connection;

    /** @var list<string> */
    private array $auditLogIdsACcnettoyer = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
    }

    protected function tearDown(): void
    {
        // AuditLog est immuable (CLAUDE.md règle 6) : aucun remove() ORM.
        // Le nettoyage des lignes de test passe par un DELETE DBAL direct.
        foreach ($this->auditLogIdsACcnettoyer as $id) {
            $this->connection->executeStatement('DELETE FROM AuditLog WHERE IDAudit = ?', [$id]);
        }
        $this->auditLogIdsACcnettoyer = [];

        parent::tearDown();
    }

    public function testLaColonneDateActionEstBienDeclareeEnDatetime3(): void
    {
        $type = $this->connection->fetchOne(
            'SELECT COLUMN_TYPE FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            ['AuditLog', 'DateAction'],
        );

        self::assertSame('datetime(3)', $type);
    }

    public function testLaColonneSaisiLeDeMouvementStockEstBienDeclareeEnDatetime3(): void
    {
        $type = $this->connection->fetchOne(
            'SELECT COLUMN_TYPE FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            ['MouvementStock', 'SaisiLe'],
        );

        self::assertSame('datetime(3)', $type);
    }

    public function testLesMillisecondesSurviventAAllerRetourCompletSurAuditLog(): void
    {
        // .123456 en microsecondes : la troncature volontaire à la milliseconde
        // est le comportement attendu (DATETIME(3) ne stocke que 3 décimales).
        $dateAction = new \DateTimeImmutable('2026-01-01 12:00:00.123456');

        $audit = new AuditLog(
            dateAction: $dateAction,
            utilisateur: 'system',
            action: 'CREATION',
            application: 'SYMFONY',
            motif: 'Test horodatage milliseconde',
        );

        $this->entityManager->persist($audit);
        $this->entityManager->flush();

        $id = $audit->getIdAudit();
        self::assertNotNull($id);
        $this->auditLogIdsACcnettoyer[] = $id;

        // 1. Ce que MySQL a RÉELLEMENT stocké (chaîne brute, hors ORM).
        $brut = $this->connection->fetchOne('SELECT DateAction FROM AuditLog WHERE IDAudit = ?', [$id]);
        self::assertSame(
            '2026-01-01 12:00:00.123',
            $brut,
            'MySQL doit conserver une fraction à 3 chiffres, ni « .000 » ni aucune fraction.',
        );

        // 2. Ce que l'ORM relit après vidage complet du cache d'identité.
        $this->entityManager->clear();
        $recharge = $this->entityManager->getRepository(AuditLog::class)->find($id);

        self::assertNotNull($recharge);
        self::assertSame(
            '2026-01-01 12:00:00.123',
            $recharge->getDateAction()->format('Y-m-d H:i:s.v'),
        );
        self::assertSame(123000, (int) $recharge->getDateAction()->format('u'));
    }

    public function testLesValeursJsonDeAuditLogFontLAllerRetourSurUneColonneLongtext(): void
    {
        $anciennes = ['NumBonLivraison' => 'BL-2026-001', 'Quantité' => 12, 'Libellé' => 'Café « premium »'];
        $nouvelles = ['NumBonLivraison' => 'BL-2026-001', 'Quantité' => 15, 'Libellé' => 'Café « premium »'];

        $audit = new AuditLog(
            dateAction: new \DateTimeImmutable('2026-01-01 12:00:00.500'),
            utilisateur: 'system',
            action: 'MODIFICATION',
            application: 'SYMFONY',
            anciennesValeurs: $anciennes,
            nouvellesValeurs: $nouvelles,
        );

        $this->entityManager->persist($audit);
        $this->entityManager->flush();

        $id = $audit->getIdAudit();
        self::assertNotNull($id);
        $this->auditLogIdsACcnettoyer[] = $id;

        $this->entityManager->clear();
        $recharge = $this->entityManager->getRepository(AuditLog::class)->find($id);

        self::assertNotNull($recharge);
        self::assertSame($anciennes, $recharge->getAnciennesValeurs());
        self::assertSame($nouvelles, $recharge->getNouvellesValeurs());
    }

    public function testLesColonnesJsonDeAuditLogSontBienDuLongtextEtNonDuJsonNatif(): void
    {
        $types = $this->connection->fetchAllKeyValue(
            'SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
               AND COLUMN_NAME IN (?, ?)',
            ['AuditLog', 'AnciennesValeurs', 'NouvellesValeurs'],
        );

        self::assertSame('longtext', $types['AnciennesValeurs'] ?? null);
        self::assertSame('longtext', $types['NouvellesValeurs'] ?? null);
    }
}
