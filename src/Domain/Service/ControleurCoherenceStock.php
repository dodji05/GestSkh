<?php

declare(strict_types=1);

namespace App\Domain\Service;

use App\Domain\Entity\MouvementStock;
use App\Domain\Entity\Produit;
use App\Infrastructure\Repository\MouvementStockRepository;
use App\Infrastructure\Repository\ProduitRepository;
use App\Infrastructure\Repository\StockRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Contrôle a posteriori (RG-STK-15) : signale, ne corrige JAMAIS
 * automatiquement. La correction, humaine, passe par
 * GestionnaireStock::creerCompensation() ou un inventaire (M6).
 *
 * Les QUATRE vérifications imposées par 04_Specification §1.5, par le contrat
 * d'interopérabilité (14_Contrat §8) et par UC-M5-04, pour chaque produit :
 *
 *   1. I2 / RG-STK-07 — arithmétique de CHAQUE mouvement pris isolément
 *      (StockAprès = StockAvant ± Quantité) : ARITHMETIQUE_INVALIDE ;
 *   2. I3 — continuité de la chaîne (StockAvant = StockAprès du précédent) :
 *      CHAINE_ROMPUE ;
 *   3. Σ(E) − Σ(S) rapporté à la variation de la chaîne : SOMME_DIVERGENTE ;
 *   4. I4 — Stock.QtéEnStock = dernier StockAprès : SOLDE_DIVERGENT.
 *
 * Elles se recoupent, et c'est voulu — la doc en impose explicitement trois
 * (RG-STK-15 : « chaîne / somme / solde »). Le recoupement n'est pas une
 * redondance inutile : 1 et 2 réunies impliquent bien 3 par télescopage, mais 3
 * recalcule le solde par un chemin INDÉPENDANT (les seuls Sens et Quantité) et
 * survivrait donc à une erreur dans le calcul de la chaîne lui-même. Elle donne
 * en outre à l'opérateur le chiffre global, celui qu'il peut rapprocher de son
 * inventaire physique.
 *
 * TRAITEMENT PAR LOTS — verifier() balaie l'intégralité du référentiel produit
 * et PURGE périodiquement l'EntityManager (voir LOT_DE_PURGE). Il est donc
 * réservé au traitement planifié (ControleCoherenceStockCommand) et ne doit
 * jamais être appelé au milieu d'une unité de travail en cours : les entités
 * de l'appelant seraient détachées. En contrepartie, l'empreinte mémoire ne
 * dépend plus du nombre de produits ni de la longueur de leur historique.
 */
final class ControleurCoherenceStock
{
    /**
     * Nombre de produits traités entre deux purges de l'EntityManager. Sans
     * purge, les 1 270 produits ET l'intégralité de leur historique de
     * mouvements s'accumuleraient dans la map d'identité — une charge qui
     * croît sans borne à mesure que l'historique s'allonge après la bascule.
     */
    private const LOT_DE_PURGE = 50;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MouvementStockRepository $mouvementStockRepository,
        private readonly StockRepository $stockRepository,
        private readonly ProduitRepository $produitRepository,
    ) {
    }

    /** @return list<AnomalieCoherence> */
    public function verifier(): array
    {
        $anomalies = [];
        $parcourus = 0;

        // toIterable() plutôt que findAll() : les produits sont hydratés un par
        // un au fil du curseur, jamais tous ensemble.
        foreach ($this->produitRepository->createQueryBuilder('p')->getQuery()->toIterable() as $produit) {
            $mouvements = $this->mouvementStockRepository->historiqueParProduit($produit);

            if ($mouvements !== []) {
                foreach ($this->anomaliesDuProduit($produit, $mouvements) as $anomalie) {
                    $anomalies[] = $anomalie;
                }
            }

            // Purge APRÈS exploitation complète du produit courant : les deux
            // requêtes ci-dessus ont besoin de l'entité vivante. Les produits
            // déjà cités dans une anomalie deviennent détachés — sans
            // conséquence, leurs champs simples (IDProduit, Référence) sont
            // hydratés et restent lisibles par le rapport.
            if (++$parcourus % self::LOT_DE_PURGE === 0) {
                $this->entityManager->clear();
            }
        }

        return $anomalies;
    }

    /**
     * Combien de produits verifier() a réellement examinés, et combien il a
     * laissés de côté faute du moindre mouvement.
     *
     * Méthode SÉPARÉE, et non valeur de retour élargie de verifier() : la
     * signature de celle-ci est contractuelle (IS-10 / IS-11 comparent son
     * retour à une liste d'anomalies). Deux agrégats suffisent ici — un produit
     * est examiné si et seulement s'il porte au moins un mouvement, exactement
     * le critère qui décide, dans verifier(), de le traiter ou de le passer.
     *
     * Ces produits sans mouvement ne sont PAS une anomalie : I3 définit le
     * point de départ de la chaîne d'un produit à son premier mouvement
     * (04_Specification §1.4, S7). Ils sont simplement hors périmètre — ce que
     * le traitement doit dire, plutôt que de les taire.
     *
     * @return array{examines: int, sansMouvement: int}
     */
    public function bilanDesProduits(): array
    {
        $total = (int) $this->produitRepository->createQueryBuilder('p')
            ->select('COUNT(p.idProduit)')
            ->getQuery()
            ->getSingleScalarResult();

        $examines = (int) $this->mouvementStockRepository->createQueryBuilder('m')
            ->select('COUNT(DISTINCT m.produit)')
            ->getQuery()
            ->getSingleScalarResult();

        return [
            'examines' => $examines,
            'sansMouvement' => $total - $examines,
        ];
    }

    /**
     * Les quatre vérifications, sur l'historique complet d'un seul produit.
     *
     * @param list<MouvementStock> $mouvements dans l'ordre d'écriture, non vide
     *
     * @return list<AnomalieCoherence>
     */
    private function anomaliesDuProduit(Produit $produit, array $mouvements): array
    {
        $anomalies = [];
        $precedent = null;
        $sommeAlgebrique = 0;

        foreach ($mouvements as $mouvement) {
            $attenduApres = $this->stockApresAttendu($mouvement);

            // I2 / RG-STK-07 — le mouvement pris ISOLÉMENT. Un mouvement dont
            // l'arithmétique est fausse peut très bien s'enchaîner correctement
            // avec son successeur (qui repart de son StockAprès, faux) : ni la
            // continuité ni le solde final ne le trahiraient.
            if ($mouvement->getStockApres() !== $attenduApres) {
                $anomalies[] = new AnomalieCoherence(
                    produit: $produit,
                    type: 'ARITHMETIQUE_INVALIDE',
                    detail: sprintf(
                        'Mouvement #%s : StockAprès=%s alors que StockAvant=%s %s Quantité=%s donne %s.',
                        $mouvement->getIdMouvement(),
                        $mouvement->getStockApres(),
                        $mouvement->getStockAvant(),
                        $mouvement->getSens() === 'E' ? '+' : '−',
                        $mouvement->getQuantite(),
                        $attenduApres,
                    ),
                );
            }

            // I3 — la continuité, d'un mouvement au suivant.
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

            $sommeAlgebrique += $mouvement->getSens() === 'E'
                ? (int) $mouvement->getQuantite()
                : -(int) $mouvement->getQuantite();

            $precedent = $mouvement;
        }

        $premier = $mouvements[0];
        $stockAttendu = $precedent->getStockApres();

        // Σ(E) − Σ(S), le recoupement global. 14_Contrat §8 et UC-M5-04
        // l'énoncent sous la forme « QtéEnStock = Σ(E) − Σ(S) » ; cette forme
        // suppose que la chaîne parte de zéro (« depuis l'initialisation »,
        // 04_Specification §1.5 : le contrôle ne porte que sur le post-bascule,
        // où le premier mouvement de chaque produit est son INITIALISATION à
        // StockAvant=0). On la compare donc à la VARIATION de la chaîne plutôt
        // qu'à son point d'arrivée : les deux formes coïncident dès que le
        // premier StockAvant vaut 0, mais celle-ci ne signale pas à tort un
        // produit dont l'historique observable commence à un solde non nul.
        $variationChainee = (int) $stockAttendu - (int) $premier->getStockAvant();

        if ($sommeAlgebrique !== $variationChainee) {
            $anomalies[] = new AnomalieCoherence(
                produit: $produit,
                type: 'SOMME_DIVERGENTE',
                detail: sprintf(
                    'Σ(E) − Σ(S) = %d sur %d mouvement(s), alors que la chaîne va de StockAvant=%s '
                    .'(mouvement #%s) à StockAprès=%s (mouvement #%s), soit une variation de %d.',
                    $sommeAlgebrique,
                    \count($mouvements),
                    $premier->getStockAvant(),
                    $premier->getIdMouvement(),
                    $stockAttendu,
                    $precedent->getIdMouvement(),
                    $variationChainee,
                ),
            );
        }

        // I4 — le solde vivant face au terme de la chaîne.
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

        return $anomalies;
    }

    /**
     * StockAprès tel que RG-STK-07 l'impose. Comparaison de CHAÎNES, comme
     * partout ailleurs dans ce service : les colonnes de stock sont des BIGINT,
     * hydratés en chaîne par Doctrine.
     */
    private function stockApresAttendu(MouvementStock $mouvement): string
    {
        $delta = $mouvement->getSens() === 'E'
            ? (int) $mouvement->getQuantite()
            : -(int) $mouvement->getQuantite();

        return (string) ((int) $mouvement->getStockAvant() + $delta);
    }
}
