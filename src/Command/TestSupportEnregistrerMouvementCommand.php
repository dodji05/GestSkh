<?php

declare(strict_types=1);

namespace App\Command;

use App\Domain\Entity\Produit;
use App\Domain\Exception\StockInsuffisantException;
use App\Domain\Service\DemandeMouvement;
use App\Domain\Service\GestionnaireStock;
use App\Infrastructure\Repository\ProduitRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Réservée aux tests de concurrence (C-01 à C-03,
 * tests/Integration/GestionnaireStockConcurrenceTest.php). N'est pas destinée
 * à un usage métier : un futur cas d'usage appellera GestionnaireStock
 * directement depuis son propre service applicatif, pas via cette commande.
 */
#[AsCommand(
    name: 'app:test-support:enregistrer-mouvement',
    description: 'Réservé aux tests de concurrence — enregistre un mouvement isolé dans un process séparé',
)]
final class TestSupportEnregistrerMouvementCommand extends Command
{
    public function __construct(
        private readonly GestionnaireStock $gestionnaireStock,
        private readonly ProduitRepository $produitRepository,
        private readonly EntityManagerInterface $entityManager,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('idProduit', InputArgument::REQUIRED)
            ->addArgument('sens', InputArgument::REQUIRED, 'E ou S')
            ->addArgument('quantite', InputArgument::REQUIRED)
            ->addArgument('typeMouvement', InputArgument::OPTIONAL, '', 'APPROVISIONNEMENT');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $produit = $this->produitRepository->find($input->getArgument('idProduit'));

        if (!$produit instanceof Produit) {
            $output->writeln('ERREUR: produit introuvable');

            return Command::INVALID;
        }

        try {
            $this->entityManager->wrapInTransaction(function () use ($produit, $input): void {
                $this->gestionnaireStock->enregistrerMouvement(new DemandeMouvement(
                    produit: $produit,
                    sens: $input->getArgument('sens'),
                    quantite: (string) $input->getArgument('quantite'),
                    typeMouvement: (string) $input->getArgument('typeMouvement'),
                    origine: 'MANUEL',
                    application: 'SYMFONY',
                    typeDocumentSource: 'TEST_CONCURRENCE',
                    saisiPar: 'test-concurrence',
                ));
            });

            $output->writeln('OK');

            return Command::SUCCESS;
        } catch (StockInsuffisantException $exception) {
            $output->writeln('REFUS: ' . $exception->getMessage());

            return Command::FAILURE;
        }
    }
}
