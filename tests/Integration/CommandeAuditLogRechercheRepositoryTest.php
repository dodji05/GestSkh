<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Domain\Entity\AuditLog;
use App\Domain\Entity\BonLivraison;
use App\Domain\Entity\Client;
use App\Domain\Entity\Commande;
use App\Domain\Entity\Magasin;
use App\Domain\Service\PerimetreMagasin;
use App\Infrastructure\Repository\CommandeRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Sous-lot ⑤, Tâche 1 (M4, UC-M4-08) : couverture minimale des deux nouvelles
 * méthodes de recherche (`CommandeRepository::rechercherDocumentsVente()`,
 * `AuditLogRepository::trouverParEntiteEtId()`) — patron d'isolation identique
 * à `AgregationLignesVenteRepositoryTest` (transaction DBAL ouverte/annulée
 * par test). Couverture complète (tous les filtres, tous les cas de
 * cloisonnement `commun`) laissée aux Tâches 3/4 de ce sous-lot.
 */
final class CommandeAuditLogRechercheRepositoryTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private CommandeRepository $commandeRepository;
    private int $compteur = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->commandeRepository = self::getContainer()->get(CommandeRepository::class);

        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    /**
     * Filtre `numeroBonCommande` : trouve la commande qui porte exactement ce
     * numéro et ignore une autre commande du même client.
     */
    public function testRechercheParNumeroBonCommande(): void
    {
        $magasin = $this->trouverMagasin();
        $client = $this->creerClientJetable();
        $numero = 'BC-JETABLE-'.uniqid();

        $cible = $this->creerCommande($client, $magasin, $numero);
        $this->creerCommande($client, $magasin, 'BC-AUTRE-'.uniqid());

        $resultats = $this->commandeRepository->rechercherDocumentsVente(
            client: null,
            magasin: null,
            dateDebut: null,
            dateFin: null,
            numeroBonCommande: $numero,
            numBonLivraisonOuFacture: null,
        );

        self::assertCount(1, $resultats);
        self::assertSame($cible->getIdCommande(), $resultats[0]->getIdCommande());
    }

    /**
     * Filtre `numBonLivraisonOuFacture` : la jointure DQL vers `BonLivraison`
     * retrouve la commande via le numéro de BL, sans dupliquer la ligne
     * malgré la jointure (`->distinct()`).
     */
    public function testRechercheParNumeroBonLivraison(): void
    {
        $magasin = $this->trouverMagasin();
        $client = $this->creerClientJetable();
        $commande = $this->creerCommande($client, $magasin, 'BC-'.uniqid());
        $numBl = 'T4-BL-'.uniqid();
        $this->creerBonLivraison($commande, $magasin, $numBl);

        $resultats = $this->commandeRepository->rechercherDocumentsVente(
            client: null,
            magasin: null,
            dateDebut: null,
            dateFin: null,
            numeroBonCommande: null,
            numBonLivraisonOuFacture: $numBl,
        );

        self::assertCount(1, $resultats);
        self::assertSame($commande->getIdCommande(), $resultats[0]->getIdCommande());
    }

    /**
     * Périmètre non-admin sans aucun magasin visible : retour anticipé `[]`,
     * même patron que `EntreeStockRepository::rechercherHistorique()`.
     */
    public function testRenvoieTableauVideSiAucunMagasinVisible(): void
    {
        $magasin = $this->trouverMagasin();
        $client = $this->creerClientJetable();
        $this->creerCommande($client, $magasin, 'BC-'.uniqid());

        $perimetre = new PerimetreMagasin(estAdministrateur: false, idsMagasinsVisibles: []);

        $resultats = $this->commandeRepository->rechercherDocumentsVente(
            client: null,
            magasin: null,
            dateDebut: null,
            dateFin: null,
            numeroBonCommande: null,
            numBonLivraisonOuFacture: null,
            perimetre: $perimetre,
        );

        self::assertSame([], $resultats);
    }

    /**
     * `AuditLogRepository::trouverParEntiteEtId()` : renvoie les entrées de
     * l'entité/ID demandés, triées chronologiquement (le plus ancien
     * d'abord), et ignore une entrée d'un AUTRE `IDEntite`.
     */
    public function testTrouveParEntiteEtIdTrieChronologiquement(): void
    {
        /** @var \App\Infrastructure\Repository\AuditLogRepository $auditLogRepository */
        $auditLogRepository = self::getContainer()->get(\App\Infrastructure\Repository\AuditLogRepository::class);

        $idEntite = (string) random_int(100000, 999999);

        $ancien = new AuditLog(
            dateAction: new \DateTimeImmutable('-1 day'),
            utilisateur: 'tests',
            action: 'CREATION',
            application: 'SYMFONY',
            entite: 'Commande',
            idEntite: $idEntite,
        );
        $recent = new AuditLog(
            dateAction: new \DateTimeImmutable(),
            utilisateur: 'tests',
            action: 'MODIFICATION',
            application: 'SYMFONY',
            entite: 'Commande',
            idEntite: $idEntite,
        );
        $autreEntite = new AuditLog(
            dateAction: new \DateTimeImmutable(),
            utilisateur: 'tests',
            action: 'CREATION',
            application: 'SYMFONY',
            entite: 'Commande',
            idEntite: (string) random_int(1000000, 1999999),
        );

        $this->entityManager->persist($recent);
        $this->entityManager->persist($ancien);
        $this->entityManager->persist($autreEntite);
        $this->entityManager->flush();

        $resultats = $auditLogRepository->trouverParEntiteEtId('Commande', $idEntite);

        self::assertCount(2, $resultats);
        self::assertSame('CREATION', $resultats[0]->getAction());
        self::assertSame('MODIFICATION', $resultats[1]->getAction());
    }

    private function trouverMagasin(): Magasin
    {
        $magasin = $this->entityManager->getRepository(Magasin::class)->find('1');
        self::assertInstanceOf(Magasin::class, $magasin, 'Précondition : le magasin 1 doit exister.');

        return $magasin;
    }

    private function creerClientJetable(): Client
    {
        $client = new Client();
        $client->setNom('Client jetable M4 sous-lot 5 — '.uniqid());
        $client->setSaisiPar('tests');

        $this->entityManager->persist($client);
        $this->entityManager->flush();

        return $client;
    }

    private function creerCommande(Client $client, Magasin $magasin, string $numero): Commande
    {
        $commande = new Commande();
        $commande->setClient($client);
        $commande->setIdMagasin($magasin->getIdMagasin());
        $commande->setSaisiPar('tests');
        $commande->setModifiePar('tests');
        $commande->setSaisiLe(new \DateTimeImmutable());
        $commande->setDateCommande(new \DateTimeImmutable());
        $commande->setType('ALC');
        $commande->setNumeroBonCommande($numero);

        $this->entityManager->persist($commande);
        $this->entityManager->flush();

        return $commande;
    }

    private function creerBonLivraison(Commande $commande, Magasin $magasin, string $numBonLivraison): BonLivraison
    {
        $bl = new BonLivraison();
        $bl->setCommande($commande);
        $bl->setNumBonLivraison($numBonLivraison);
        $bl->setIdMagasin($magasin->getIdMagasin());
        $bl->setSaisiPar('tests');
        $bl->setSaisiLe(new \DateTimeImmutable());

        $this->entityManager->persist($bl);
        $this->entityManager->flush();

        return $bl;
    }
}
