<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\ModifierMagasinierCommande;
use App\Application\UseCase\ModifierMagasinierUseCase;
use App\Infrastructure\Repository\MagasinierRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * UC-M2-04 (docs/Lot2/05_SFD_Specifications_Fonctionnelles.md) — modification
 * d'un `Magasinier` existant, contre la vraie base et la vraie table
 * `AuditLog`.
 *
 * `Magasinier implements Audited` (M0/M7) : l'audit de la modification est
 * ENTIÈREMENT automatique, produit par l'étage 2 (`AuditableEntityListener::onFlush`)
 * au moment du `flush()` fait par ce use case — ce test le vérifie
 * explicitement, ainsi que l'ABSENCE de tout double audit (le use case
 * n'appelle jamais `AuditTrail::construire()` lui-même).
 *
 * ISOLATION — même patron que `CreerModifierClientUseCaseTest` : transaction
 * DBAL ouverte par setUp() et annulée par tearDown().
 *
 * Vérification exhaustive hors périmètre : Tâche 11.
 */
final class ModifierMagasinierUseCaseTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private ModifierMagasinierUseCase $useCase;

    private MagasinierRepository $magasinierRepository;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->useCase = self::getContainer()->get(ModifierMagasinierUseCase::class);
        $this->magasinierRepository = self::getContainer()->get(MagasinierRepository::class);

        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testUneModificationNominaleEnregistreEtAuditeAutomatiquementSansDoublon(): void
    {
        $magasinier = $this->magasinierRepository->find('1');
        self::assertNotNull($magasinier, 'Précondition : le magasinier 1 doit exister en base.');

        $nouveauNom = 'Magasinier 1 modifié '.substr(uniqid(), -8);

        $commande = new ModifierMagasinierCommande(
            idMagasinier: '1',
            nom: $nouveauNom,
            prenom: $magasinier->getPrenom(),
            telephone: '0102030405',
            type: $magasinier->getType(),
            estActive: true,
        );

        $resultat = $this->useCase->execute($magasinier, $commande);

        self::assertSame($nouveauNom, $resultat->getNom());
        self::assertSame('0102030405', $resultat->getTelephone());

        $lignesAudit = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Entite = ? AND IDEntite = ? ORDER BY IDAudit ASC',
            ['Magasinier', '1'],
        );
        self::assertCount(1, $lignesAudit, 'Un seul audit ATTENDU, produit par l\'étage 2 (AuditableEntityListener) — aucun appel manuel dans ce use case, sinon doublon.');
        self::assertSame('MODIFICATION', $lignesAudit[0]['Action']);
        self::assertSame('SYMFONY', $lignesAudit[0]['Application']);
        self::assertSame('system', $lignesAudit[0]['Utilisateur'], 'Convention B.4 : "system" pour les actions automatiques de l\'étage 2.');
    }
}
