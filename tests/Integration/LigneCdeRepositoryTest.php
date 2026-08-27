<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerCommandeCommande;
use App\Application\Command\CreerModifierProduitCommande;
use App\Application\Command\LigneCommandeCommande;
use App\Application\UseCase\CreerCommandeUseCase;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Domain\Entity\Client;
use App\Domain\Entity\Commande;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use App\Infrastructure\Repository\LigneCdeRepository;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class LigneCdeRepositoryTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private LigneCdeRepository $ligneCdeRepository;

    private CreerCommandeUseCase $creerCommandeUseCase;

    private CreerModifierProduitUseCase $creerProduitUseCase;

    private Magasin $magasin1;

    private Client $client;

    private int $compteur = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->ligneCdeRepository = self::getContainer()->get(LigneCdeRepository::class);
        $this->creerCommandeUseCase = self::getContainer()->get(CreerCommandeUseCase::class);
        $this->creerProduitUseCase = self::getContainer()->get(CreerModifierProduitUseCase::class);

        $this->connection->beginTransaction();

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        $this->magasin1 = $magasin1;

        $client = new Client();
        $client->setNom('Client test LigneCdeRepository');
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

    public function testTrouverParCommandeRetourneToutesLesLignesDeCetteCommande(): void
    {
        $produit1 = $this->creerProduitJetable();
        $produit2 = $this->creerProduitJetable();

        $commande = new CreerCommandeCommande(
            idClient: $this->client->getIdClient(),
            idMagasin: null,
            commun: false,
            dateCommande: new \DateTimeImmutable('2026-02-01'),
            numeroBonCommande: $this->numeroJetable('BC'),
            lignes: [
                new LigneCommandeCommande(idProduit: (string) $produit1->getIdProduit(), quantite: '5'),
                new LigneCommandeCommande(idProduit: (string) $produit2->getIdProduit(), quantite: '3'),
            ],
        );
        $commandeEntite = $this->creerCommandeUseCase->execute($commande, 'testeur.ligne-cde-repo')->commande;

        $lignes = $this->ligneCdeRepository->trouverParCommande($commandeEntite);

        self::assertCount(2, $lignes);
    }

    public function testTrouverParCommandeRetourneVideSiAucuneLigne(): void
    {
        $commandeVide = new Commande();
        $commandeVide->setType('SBC');
        $commandeVide->setClient($this->client);
        $commandeVide->setIdMagasin('1');
        $commandeVide->setSaisiLe(new \DateTimeImmutable());
        $commandeVide->setModifiePar('testeur');
        $this->entityManager->persist($commandeVide);
        $this->entityManager->flush();

        self::assertSame([], $this->ligneCdeRepository->trouverParCommande($commandeVide));
    }

    private function creerProduitJetable(): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: $this->numeroJetable('LCR'),
            libelle: 'Produit test LigneCdeRepository',
            description: null,
            idMagasin: $this->magasin1->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.ligne-cde-repo')->produit;
    }

    private function numeroJetable(string $prefixe): string
    {
        return sprintf('%s-%s%02d', $prefixe, substr(uniqid(), -10), $this->compteur++);
    }
}
