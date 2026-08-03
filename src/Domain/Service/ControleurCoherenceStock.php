<?php

declare(strict_types=1);

namespace App\Domain\Service;

use App\Infrastructure\Repository\MouvementStockRepository;
use App\Infrastructure\Repository\ProduitRepository;
use App\Infrastructure\Repository\StockRepository;

/**
 * Contrôle a posteriori (RG-STK-15) : signale, ne corrige JAMAIS
 * automatiquement. La correction, humaine, passe par
 * GestionnaireStock::creerCompensation() ou un inventaire (M6).
 */
final class ControleurCoherenceStock
{
    public function __construct(
        private readonly MouvementStockRepository $mouvementStockRepository,
        private readonly StockRepository $stockRepository,
        private readonly ProduitRepository $produitRepository,
    ) {
    }

    /** @return list<AnomalieCoherence> */
    public function verifier(): array
    {
        $anomalies = [];

        foreach ($this->produitRepository->findAll() as $produit) {
            $mouvements = $this->mouvementStockRepository->historiqueParProduit($produit);

            if ($mouvements === []) {
                continue;
            }

            $precedent = null;
            foreach ($mouvements as $mouvement) {
                if ($precedent !== null && $mouvement->getStockAvant() !== $precedent->getStockApres()) {
                    $anomalies[] = new AnomalieCoherence(
                        produit: $produit,
                        type: 'CHAINE_ROMPUE',
                        detail: sprintf(
                            'Mouvement #%s : StockAvant=%s ne correspond pas à StockAprès=%s du mouvement #%s.',
                            $mouvement->getIdMouvement(),
                            $mouvement->getStockAvant(),
                            $precedent->getStockApres(),
                            $precedent->getIdMouvement(),
                        ),
                    );
                }

                $precedent = $mouvement;
            }

            $stockAttendu = $precedent->getStockApres();
            $stock = $this->stockRepository->trouverParProduit($produit);
            $stockReel = $stock?->getQuantiteEnStock() ?? '0';

            if ($stockReel !== $stockAttendu) {
                $anomalies[] = new AnomalieCoherence(
                    produit: $produit,
                    type: 'SOLDE_DIVERGENT',
                    detail: sprintf(
                        'Stock.QtéEnStock=%s ne correspond pas au dernier StockAprès=%s (mouvement #%s).',
                        $stockReel,
                        $stockAttendu,
                        $precedent->getIdMouvement(),
                    ),
                );
            }
        }

        return $anomalies;
    }
}
