<?php

declare(strict_types=1);

namespace App\Command;

use App\Application\Command\LigneBonLivraisonCommande;
use App\Application\Command\ValiderBonLivraisonCommande;
use App\Application\UseCase\SupprimerCommandeUseCase;
use App\Application\UseCase\ValiderBonLivraisonUseCase;
use App\Domain\Entity\Commande;
use App\Domain\Exception\CommandeADesLivraisonsException;
use App\Infrastructure\Repository\CommandeRepository;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Réservée au test de concurrence
 * (tests/Integration/SupprimerCommandeConcurrenceTest.php). Même patron que
 * TestSupportEnregistrerMouvementCommand (barrière de départ, fenêtre
 * mesurée) — n'a aucun autre appelant et n'en aura jamais.
 *
 *   app:test-support:supprimer-ou-livrer-commande ACTION ID_COMMANDE [ARGS...] [--demarrer-a=T]
 *
 *   ACTION = "supprimer" | "livrer"
 *   Pour "livrer" : ID_COMMANDE ID_PRODUIT QUANTITE NUM_BON_LIVRAISON
 *
 * Sortie, sur STDOUT :
 *   FENETRE <début> <fin>
 *   OK [IDBonLivraison]        succès
 *   REFUS: <message>           refus métier propre (CommandeADesLivraisonsException)
 *   ERREUR_FK                  violation de contrainte FK (Commande déjà supprimée pendant l'INSERT)
 */
#[AsCommand(
    name: 'app:test-support:supprimer-ou-livrer-commande',
    description: 'Réservé au test de concurrence RG-VTE-12 — supprime ou livre une commande dans un process séparé',
)]
final class TestSupportSupprimerOuLivrerCommandeCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly CommandeRepository $commandeRepository,
        private readonly SupprimerCommandeUseCase $supprimerCommandeUseCase,
        private readonly ValiderBonLivraisonUseCase $validerBonLivraisonUseCase,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('action', InputArgument::REQUIRED, '"supprimer" ou "livrer"')
            ->addArgument('idCommande', InputArgument::REQUIRED)
            ->addArgument('reste', InputArgument::IS_ARRAY, 'Pour "livrer" : IDProduit Quantite NumBonLivraison')
            ->addOption('demarrer-a', null, InputOption::VALUE_REQUIRED, 'Barrière de départ (microtime(true))');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        /** @var string $action */
        $action = $input->getArgument('action');
        /** @var string $idCommande */
        $idCommande = $input->getArgument('idCommande');
        /** @var list<string> $reste */
        $reste = $input->getArgument('reste');

        $commande = $this->commandeRepository->find($idCommande);

        if (!$commande instanceof Commande) {
            $output->writeln('ERREUR: commande introuvable');

            return Command::INVALID;
        }

        // Préchauffage — même raison que TestSupportEnregistrerMouvementCommand :
        // sans cet aller-retour, l'établissement de la connexion MySQL
        // tomberait après la barrière et décalerait les deux process.
        $this->entityManager->getConnection()->executeQuery('SELECT 1');

        $this->attendreLaBarriere($input->getOption('demarrer-a'));

        $debut = microtime(true);

        try {
            if ('supprimer' === $action) {
                $this->supprimerCommandeUseCase->execute($commande, 'test-concurrence-suppr');
                $this->ecrireFenetre($output, $debut);
                $output->writeln('OK');

                return Command::SUCCESS;
            }

            if ('livrer' === $action) {
                [$idProduit, $quantite, $numBonLivraison] = $reste;

                $donnees = new ValiderBonLivraisonCommande(
                    idCommande: $idCommande,
                    numBonLivraison: $numBonLivraison,
                    numFacture: null,
                    numProforma: null,
                    dateLivraison: new \DateTimeImmutable(),
                    lignes: [new LigneBonLivraisonCommande(idProduit: $idProduit, quantite: $quantite)],
                );

                $resultat = $this->validerBonLivraisonUseCase->execute($commande, $donnees, 'test-concurrence-livr');
                $this->ecrireFenetre($output, $debut);
                $output->writeln('OK '.$resultat->bonLivraison->getIdBonLivraison());

                return Command::SUCCESS;
            }

            $output->writeln('ERREUR: action inconnue');

            return Command::INVALID;
        } catch (CommandeADesLivraisonsException $exception) {
            $this->ecrireFenetre($output, $debut);
            $output->writeln('REFUS: '.$exception->getMessage());

            return Command::FAILURE;
        } catch (ForeignKeyConstraintViolationException) {
            $this->ecrireFenetre($output, $debut);
            $output->writeln('ERREUR_FK');

            return Command::FAILURE;
        }
    }

    private function attendreLaBarriere(mixed $instant): void
    {
        if (!\is_string($instant) || '' === $instant) {
            return;
        }

        $cible = (float) $instant;
        $restant = $cible - microtime(true);

        if ($restant > 0.002) {
            usleep((int) round(($restant - 0.002) * 1_000_000));
        }

        while (microtime(true) < $cible) {
            // Attente active — quelques millisecondes au plus.
        }
    }

    private function ecrireFenetre(OutputInterface $output, float $debut): void
    {
        $output->writeln(sprintf('FENETRE %.6F %.6F', $debut, microtime(true)));
    }
}
