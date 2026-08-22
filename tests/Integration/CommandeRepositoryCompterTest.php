<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Domain\Entity\Client;
use App\Domain\Entity\Commande;
use App\Infrastructure\Repository\CommandeRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Task 2 (docs/superpowers/plans/2026-08-22-confirmation-bl-et-modification-bc.md) —
 * `CommandeRepository::compterPourMagasinEtMois()`, alimente
 * `GenerateurNumeroBonCommandeCas1` (Task 1). Compte par MOIS (pas par
 * année, à la différence de `InventaireRepository::compterPourMagasinEtAnnee()`),
 * filtré sur `SaisiLe` (date réelle d'enregistrement), pas `DateCommande`
 * (saisie utilisateur, potentiellement antidatée).
 *
 * ISOLATION — même patron que les autres tests de repository de ce module :
 * transaction DBAL ouverte en setUp(), annulée en tearDown().
 */
final class CommandeRepositoryCompterTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private CommandeRepository $commandeRepository;

    private Client $client;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->commandeRepository = self::getContainer()->get(CommandeRepository::class);

        $this->connection->beginTransaction();

        $client = new Client();
        $client->setNom('Client de test compterPourMagasinEtMois');
        $this->entityManager->persist($client);
        $this->entityManager->flush();
        $this->client = $client;
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testRetourneZeroQuandAucuneCommandeNExistePourCeMagasinEtCeMois(): void
    {
        $compte = $this->commandeRepository->compterPourMagasinEtMois('1', 2019, 6);

        self::assertSame(0, $compte);
    }

    public function testCompteUniquementLesCommandesDuMagasinEtDuMoisDemandes(): void
    {
        $this->creerCommandeJetable('1', new \DateTimeImmutable('2026-08-05 10:00:00'));
        $this->creerCommandeJetable('1', new \DateTimeImmutable('2026-08-20 10:00:00'));
        // Autre magasin, même mois : ne doit pas être compté.
        $this->creerCommandeJetable('2', new \DateTimeImmutable('2026-08-10 10:00:00'));
        // Même magasin, mois suivant : ne doit pas être compté.
        $this->creerCommandeJetable('1', new \DateTimeImmutable('2026-09-01 10:00:00'));

        $compte = $this->commandeRepository->compterPourMagasinEtMois('1', 2026, 8);

        self::assertSame(2, $compte);
    }

    private function creerCommandeJetable(string $idMagasin, \DateTimeImmutable $saisiLe): void
    {
        $commande = new Commande();
        $commande->setType('ALC');
        $commande->setClient($this->client);
        $commande->setIdMagasin($idMagasin);
        $commande->setDateCommande($saisiLe);
        $commande->setNumeroBonCommande('BC-TEST-'.substr(uniqid(), -8));
        $commande->setSaisiPar('testeur.compter');
        $commande->setSaisiLe($saisiLe);
        $commande->setModifiePar('testeur.compter');
        $commande->setModifieLe($saisiLe);
        $commande->setEstTraitee(false);
        $commande->setEstCompleted(false);
        $commande->setEstRegularise(false);

        $this->entityManager->persist($commande);
        $this->entityManager->flush();
    }
}
