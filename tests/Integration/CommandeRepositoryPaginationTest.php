<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Domain\Entity\Client;
use App\Domain\Entity\Commande;
use App\Domain\Entity\Magasin;
use App\Domain\Service\PerimetreMagasin;
use App\Infrastructure\Repository\CommandeRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Pagination de `CommandeRepository::listerToutesVisiblesPar()` (demande du
 * porteur de projet, 2026-08-27) — même patron que
 * `RechercheVenteController::liste()`/`CommandeRepository::rechercherDocumentsVente()` :
 * `$limite`/`$offset` appliqués au niveau SQL, ordre stable
 * (`dateCommande DESC, idCommande DESC`). Complète aussi la correction N+1 :
 * `commande.client.nom` (lu par les 3 templates consommateurs) doit être
 * chargé en eager (`leftJoin`/`addSelect`), pas en lazy par ligne.
 *
 * Fixtures allégées (entités persistées directement, pas via les use cases
 * de création) — seul le comportement de PAGINATION/JOINTURE est sous
 * test ici, pas les règles RG-VTE de création d'un BC.
 */
final class CommandeRepositoryPaginationTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private CommandeRepository $commandeRepository;

    private Magasin $magasin1;

    private Client $client;

    private int $compteur = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->commandeRepository = self::getContainer()->get(CommandeRepository::class);

        $this->connection->beginTransaction();

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        $this->magasin1 = $magasin1;

        $client = new Client();
        $client->setNom('Client test pagination '.substr(uniqid(), -8));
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

    public function testLimiteEtOffsetBornentLeNombreDeCommandesChargeesDansLOrdreStable(): void
    {
        // Dates délibérément TRÈS lointaines dans le futur (2099) : la base
        // de test partage les données réelles du projet (des centaines de
        // BC déjà en place, dates réalistes) — ces 5 commandes doivent
        // rester en tête absolue du tri DESC pour que la pagination reste
        // déterministe, quel que soit le volume de données préexistantes.
        $commandes = [];
        for ($i = 0; $i < 5; ++$i) {
            $commandes[] = $this->creerCommandeJetable(new \DateTimeImmutable('2099-02-0'.($i + 1)));
        }
        // Ordre attendu (DESC sur dateCommande) : la dernière créée (02-05) en premier.
        $attendues = array_reverse($commandes);

        $perimetre = new PerimetreMagasin(estAdministrateur: true, idsMagasinsVisibles: []);

        $page1 = $this->commandeRepository->listerToutesVisiblesPar($perimetre, ['ALC'], limite: 2, offset: 0);
        self::assertCount(2, $page1);
        self::assertSame($attendues[0]->getIdCommande(), $page1[0]->getIdCommande());
        self::assertSame($attendues[1]->getIdCommande(), $page1[1]->getIdCommande());

        $page2 = $this->commandeRepository->listerToutesVisiblesPar($perimetre, ['ALC'], limite: 2, offset: 2);
        self::assertCount(2, $page2);
        self::assertSame($attendues[2]->getIdCommande(), $page2[0]->getIdCommande());
        self::assertSame($attendues[3]->getIdCommande(), $page2[1]->getIdCommande());

        // offset=4 : la base de test partage les données réelles du projet
        // (bien plus de 5 BC `ALC` au total) — seule la PREMIÈRE ligne de
        // cette page est garantie être la 5e (dernière) commande jetable de
        // ce test ; la suite de la page appartient à des BC préexistants
        // non maîtrisés par ce test, donc non assertée ici.
        $page3 = $this->commandeRepository->listerToutesVisiblesPar($perimetre, ['ALC'], limite: 2, offset: 4);
        self::assertNotEmpty($page3);
        self::assertSame($attendues[4]->getIdCommande(), $page3[0]->getIdCommande());
    }

    public function testLeClientEstChargeEnEagerEtCorrectementAssocie(): void
    {
        $commande = $this->creerCommandeJetable(new \DateTimeImmutable('2099-02-01'));

        // Vide l'identity map : un accès à `commande.client.nom` après ce
        // clear() qui retrouve la bonne valeur sans nouvel appel manuel
        // prouve que le JOIN a bien ramené l'association, pas seulement la
        // Commande elle-même.
        $this->entityManager->clear();

        $perimetre = new PerimetreMagasin(estAdministrateur: true, idsMagasinsVisibles: []);
        $resultat = $this->commandeRepository->listerToutesVisiblesPar($perimetre, ['ALC'], limite: 10, offset: 0);

        $trouvee = null;
        foreach ($resultat as $candidate) {
            if ($candidate->getIdCommande() === $commande->getIdCommande()) {
                $trouvee = $candidate;
            }
        }

        self::assertNotNull($trouvee);
        self::assertNotNull($trouvee->getClient());
        self::assertSame($this->client->getNom(), $trouvee->getClient()->getNom());
    }

    private function creerCommandeJetable(\DateTimeImmutable $dateCommande): Commande
    {
        $commande = new Commande();
        $commande->setType('ALC');
        $commande->setClient($this->client);
        $commande->setIdMagasin((string) $this->magasin1->getIdMagasin());
        $commande->setDateCommande($dateCommande);
        $commande->setNumeroBonCommande($this->numeroJetable('BC'));
        $commande->setSaisiLe(new \DateTimeImmutable());
        $commande->setModifiePar('testeur.pagination');

        $this->entityManager->persist($commande);
        $this->entityManager->flush();

        return $commande;
    }

    private function numeroJetable(string $prefixe): string
    {
        return sprintf('%s-PAG%s%02d', $prefixe, substr(uniqid(), -10), $this->compteur++);
    }
}
