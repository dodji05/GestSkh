<?php

declare(strict_types=1);

namespace App\Command;

use App\Domain\Service\ControleurCoherenceStock;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:stock:controle-coherence',
    description: 'Contrôle de cohérence du stock (RG-STK-15) — signale, ne corrige jamais',
)]
final class ControleCoherenceStockCommand extends Command
{
    public function __construct(
        private readonly ControleurCoherenceStock $controleurCoherenceStock,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        // Le périmètre réel du contrôle, annoncé AVANT son résultat : la chaîne
        // d'un produit démarre à son premier mouvement (04_Specification §1.4,
        // S7), les produits qui n'en portent aucun sont donc hors périmètre.
        // Ils sont aujourd'hui la grande majorité du référentiel : un « aucun
        // écart détecté » sans ce cadrage laisserait croire à une couverture
        // qui n'existe pas.
        $bilan = $this->controleurCoherenceStock->bilanDesProduits();
        $io->comment(sprintf(
            '%d produit(s) examiné(s) — %d produit(s) sans aucun mouvement, hors périmètre du contrôle.',
            $bilan['examines'],
            $bilan['sansMouvement'],
        ));

        $anomalies = $this->controleurCoherenceStock->verifier();

        if ($anomalies === []) {
            $io->success('Aucun écart détecté.');

            return Command::SUCCESS;
        }

        foreach ($anomalies as $anomalie) {
            $io->warning(sprintf(
                '[%s] Produit %s (réf. %s) : %s',
                $anomalie->type,
                $anomalie->produit->getIdProduit(),
                $anomalie->produit->getReference(),
                $anomalie->detail,
            ));
        }

        $io->error(sprintf('%d anomalie(s) détectée(s) — aucune correction automatique appliquée.', count($anomalies)));

        return Command::FAILURE;
    }
}
