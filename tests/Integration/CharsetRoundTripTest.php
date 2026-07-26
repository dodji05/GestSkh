<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Domain\Entity\AuditLog;
use App\Domain\Entity\Fournisseur;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class CharsetRoundTripTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    /** @var list<string> */
    private array $auditLogIdsACNettoyer = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
    }

    protected function tearDown(): void
    {
        // AuditLog est immuable (CLAUDE.md règle 6) : ni setter, ni remove() ORM.
        // Les lignes créées par les tests sont donc effacées par un DELETE DBAL
        // direct, ciblé sur l'identifiant capturé — sans quoi la table de test
        // accumule des orphelins d'exécution en exécution.
        $connection = $this->entityManager->getConnection();
        foreach ($this->auditLogIdsACNettoyer as $id) {
            $connection->executeStatement('DELETE FROM AuditLog WHERE IDAudit = ?', [$id]);
        }
        $this->auditLogIdsACNettoyer = [];

        parent::tearDown();
    }

    public function testAccentedLabelRoundTripsOnALegacyLatin1Table(): void
    {
        $libelle = 'Établissements Café du Nord — Cité déjà présente';

        $fournisseur = new Fournisseur();
        $fournisseur->setNomFournisseur($libelle);
        $this->entityManager->persist($fournisseur);
        $this->entityManager->flush();
        $id = $fournisseur->getIdFournisseur();
        $this->entityManager->clear();

        $reloaded = $this->entityManager->getRepository(Fournisseur::class)->find($id);
        self::assertSame($libelle, $reloaded->getNomFournisseur());

        $this->entityManager->remove($reloaded);
        $this->entityManager->flush();
    }

    public function testAccentedTextRoundTripsOnANewUtf8mb4Table(): void
    {
        $motif = 'Écriture pilote — validation du charset utf8mb4 : é è ê ë à ç € 中文';

        $audit = new AuditLog(
            dateAction: new \DateTimeImmutable(),
            utilisateur: 'system',
            action: 'CREATION',
            application: 'SYMFONY',
            motif: $motif,
        );
        $this->entityManager->persist($audit);
        $this->entityManager->flush();
        $id = $audit->getIdAudit();
        self::assertNotNull($id);
        $this->auditLogIdsACNettoyer[] = $id;

        $this->entityManager->clear();

        $reloaded = $this->entityManager->getRepository(AuditLog::class)->find($id);
        self::assertSame($motif, $reloaded->getMotif());
    }
}
