<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\ModifierMagasinCommande;
use App\Application\UseCase\ModifierMagasinUseCase;
use App\Infrastructure\Repository\MagasinRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * UC-M2-04 (docs/Lot2/05_SFD_Specifications_Fonctionnelles.md) — modification
 * d'un `Magasin` existant (`IDMagasin` 1 ou 2, aucune création possible,
 * décision #7 du plan M2), contre la vraie base et la vraie table `AuditLog`.
 *
 * `Magasin` N'IMPLÉMENTE PAS `Audited` : ce use case journalise EXPLICITEMENT
 * (contrairement à `ModifierMagasinierUseCaseTest`, où l'audit est automatique
 * via l'étage 2 / `AuditableEntityListener`).
 *
 * ISOLATION — même patron que `CreerModifierClientUseCaseTest` : transaction
 * DBAL ouverte par setUp() et annulée par tearDown().
 *
 * Vérification exhaustive (matrice complète, cas de concurrence) hors
 * périmètre : Tâche 11.
 */
final class ModifierMagasinUseCaseTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private ModifierMagasinUseCase $useCase;

    private MagasinRepository $magasinRepository;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->useCase = self::getContainer()->get(ModifierMagasinUseCase::class);
        $this->magasinRepository = self::getContainer()->get(MagasinRepository::class);

        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testUneModificationNominaleEnregistreEtAuditeExplicitement(): void
    {
        $magasin = $this->magasinRepository->find('1');
        self::assertNotNull($magasin, 'Précondition : le magasin 1 doit exister en base.');

        $nouveauNom = 'Magasin 1 modifié '.substr(uniqid(), -8);

        $commande = new ModifierMagasinCommande(
            idMagasin: '1',
            nomMagasin: $nouveauNom,
            estActive: true,
            idMagasinier: '2',
        );

        $resultat = $this->useCase->execute($magasin, $commande, 'testeur.uc-m2-04-magasin');

        self::assertSame($nouveauNom, $resultat->getNomMagasin());
        self::assertTrue($resultat->isEstActive());
        self::assertNotNull($resultat->getMagasinier());
        self::assertSame('2', $resultat->getMagasinier()->getIdMagasinier());

        $lignesAudit = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Entite = ? AND IDEntite = ? ORDER BY IDAudit ASC',
            ['Magasin', '1'],
        );
        self::assertCount(1, $lignesAudit, 'Un seul audit explicite attendu : Magasin n\'implémente pas Audited (pas de double).');
        self::assertSame('MODIFICATION', $lignesAudit[0]['Action']);
        self::assertSame('SYMFONY', $lignesAudit[0]['Application'], 'CLAUDE.md règle 7 : signé SYMFONY.');
    }

    public function testUnDetachementDuMagasinierMetLeRattachementANull(): void
    {
        $magasin = $this->magasinRepository->find('2');
        self::assertNotNull($magasin, 'Précondition : le magasin 2 doit exister en base.');

        $commande = new ModifierMagasinCommande(
            idMagasin: '2',
            nomMagasin: $magasin->getNomMagasin(),
            estActive: (bool) $magasin->isEstActive(),
            idMagasinier: null,
        );

        $resultat = $this->useCase->execute($magasin, $commande, 'testeur.uc-m2-04-magasin');

        self::assertNull($resultat->getMagasinier());
    }
}
