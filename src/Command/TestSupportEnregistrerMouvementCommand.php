<?php

declare(strict_types=1);

namespace App\Command;

use App\Domain\Entity\MouvementStock;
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
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Réservée aux tests de concurrence (C-01 à C-03,
 * tests/Integration/GestionnaireStockConcurrenceTest.php). N'est pas destinée
 * à un usage métier : un futur cas d'usage appellera GestionnaireStock
 * directement depuis son propre service applicatif, pas via cette commande.
 *
 * ------------------------------------------------------------------------
 * INTERFACE (élargie par la tâche 9)
 *
 *   app:test-support:enregistrer-mouvement LIGNE [LIGNE...] [--demarrer-a=T]
 *
 *   LIGNE = « IDProduit:Sens:Quantité[:TypeMouvement] »
 *
 * Les lignes sont soumises en UN SEUL appel à enregistrerMouvements() : c'est
 * ce que C-03 doit éprouver — le verrouillage groupé, trié par IDProduit
 * (verrouillerStocksTriesParProduit()), et non le verrouillage d'un produit
 * isolé. Une ligne unique reste possible (C-01, C-02) et emprunte exactement le
 * même chemin, ce qui évite d'avoir deux formes d'invocation à maintenir.
 *
 * Les trois arguments positionnels d'origine (idProduit / sens / quantite) ont
 * donc été remplacés par cet argument variadique — cette commande n'a aucun
 * autre appelant que le test de concurrence, et n'en aura jamais.
 *
 * --demarrer-a=T (T = microtime(true)) : barrière de départ. Le process fait
 * tout son travail préparatoire (démarrage du noyau, résolution des produits,
 * ouverture de la connexion), puis ATTEND l'instant T avant d'ouvrir sa
 * transaction. Sans elle, deux process lancés coup sur coup ne se recouvrent
 * pas de façon fiable : le démarrage de Symfony (~0,6 s) domine largement le
 * travail en base (~10 ms), et le premier process aurait souvent tout validé
 * avant même que le second n'ait fini de démarrer — le test serait vert sans
 * avoir jamais mis deux transactions en concurrence.
 *
 * Sortie, sur STDOUT, lisible par le test :
 *
 *   FENETRE <début> <fin>     instants d'ouverture et de fermeture de la
 *                             transaction ; leur recouvrement entre les deux
 *                             process est la PREUVE que la concurrence a bien
 *                             eu lieu.
 *   OK <IDMouvement>...       succès (code de sortie SUCCESS)
 *   REFUS: <message>          refus métier (code de sortie FAILURE)
 */
#[AsCommand(
    name: 'app:test-support:enregistrer-mouvement',
    description: 'Réservé aux tests de concurrence — enregistre un lot de mouvements dans un process séparé',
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
            ->addArgument(
                'lignes',
                InputArgument::REQUIRED | InputArgument::IS_ARRAY,
                'Une ou plusieurs lignes « IDProduit:Sens:Quantité[:TypeMouvement] », soumises en UN SEUL lot',
            )
            ->addOption(
                'demarrer-a',
                null,
                InputOption::VALUE_REQUIRED,
                'Instant (microtime(true)) avant lequel la transaction ne doit pas être ouverte — barrière de départ',
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        /** @var list<string> $lignes */
        $lignes = $input->getArgument('lignes');
        $demandes = [];

        foreach ($lignes as $ligne) {
            $champs = explode(':', $ligne);

            if (\count($champs) < 3 || \count($champs) > 4) {
                $output->writeln(sprintf('ERREUR: ligne mal formée « %s »', $ligne));

                return Command::INVALID;
            }

            $produit = $this->produitRepository->find($champs[0]);

            if (!$produit instanceof Produit) {
                $output->writeln(sprintf('ERREUR: produit introuvable « %s »', $champs[0]));

                return Command::INVALID;
            }

            $demandes[] = new DemandeMouvement(
                produit: $produit,
                sens: $champs[1],
                quantite: $champs[2],
                typeMouvement: $champs[3] ?? 'APPROVISIONNEMENT',
                origine: 'MANUEL',
                application: 'SYMFONY',
                typeDocumentSource: 'TEST_CONCURRENCE',
                saisiPar: 'test-concurrence',
            );
        }

        // Préchauffage : la connexion Doctrine est paresseuse. Sans cet aller-
        // retour, l'établissement de la connexion MySQL (quelques millisecondes,
        // variables) tomberait APRÈS la barrière et décalerait les deux process
        // l'un par rapport à l'autre, exactement ce que la barrière sert à éviter.
        $this->entityManager->getConnection()->executeQuery('SELECT 1');

        $this->attendreLaBarriere($input->getOption('demarrer-a'));

        $debut = microtime(true);

        try {
            /** @var list<MouvementStock> $mouvements */
            $mouvements = $this->entityManager->wrapInTransaction(
                fn (): array => $this->gestionnaireStock->enregistrerMouvements($demandes),
            );

            $this->ecrireFenetre($output, $debut);
            $output->writeln('OK '.implode(' ', array_map(
                static fn (MouvementStock $mouvement): string => (string) $mouvement->getIdMouvement(),
                $mouvements,
            )));

            return Command::SUCCESS;
        } catch (StockInsuffisantException $exception) {
            $this->ecrireFenetre($output, $debut);
            $output->writeln('REFUS: '.$exception->getMessage());

            return Command::FAILURE;
        }
    }

    /**
     * Attente jusqu'à l'instant demandé. Le gros du délai est passé en
     * usleep() ; les deux dernières millisecondes en attente active, car la
     * précision de usleep() (de l'ordre de la milliseconde, et dépendante de
     * l'ordonnanceur) ne suffit pas à faire partir deux process au même instant.
     */
    private function attendreLaBarriere(mixed $instant): void
    {
        if (!\is_string($instant) || $instant === '') {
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
        // %.6F et non %.6f : représentation indépendante de la locale, le test
        // relit ces deux nombres avec (float).
        $output->writeln(sprintf('FENETRE %.6F %.6F', $debut, microtime(true)));
    }
}
