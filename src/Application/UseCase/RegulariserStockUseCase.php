<?php

declare(strict_types=1);

namespace App\Application\UseCase;

use App\Application\Command\RegulariserStockCommande;
use App\Domain\Entity\MouvementStock;
use App\Domain\Entity\Produit;
use App\Domain\Exception\CommentaireObligatoireException;
use App\Domain\Exception\ProduitIntrouvableException;
use App\Domain\Exception\QuantiteInvalideException;
use App\Domain\Exception\RegularisationSansEcartException;
use App\Domain\Service\GestionnaireStock;
use App\Infrastructure\Repository\ProduitRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Régularisation manuelle du stock d'un produit (demande du porteur de
 * projet, 2026-12-15, réservée à `Permission::REGULARISER_STOCK`, admin
 * seul — contrôlé par le contrôleur, jamais ici, CLAUDE.md règle 3).
 *
 * Même patron transactionnel manuel que `SaisirEntreeStockUseCase::execute()`
 * (relire son docblock pour la justification complète) : un refus métier
 * ATTENDU (motif vide, nouvelle quantité négative, écart nul) doit laisser
 * l'`EntityManager` utilisable dans la MÊME requête pour que le contrôleur
 * recharge le produit et réaffiche le formulaire — `wrapInTransaction()`
 * fermerait systématiquement l'`EntityManager` sur toute exception, y
 * compris celles-ci.
 */
final class RegulariserStockUseCase
{
    /** CLAUDE.md règle 7 : toute écriture Symfony est signée SYMFONY. */
    private const APPLICATION = 'SYMFONY';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ProduitRepository $produitRepository,
        private readonly GestionnaireStock $gestionnaireStock,
    ) {
    }

    /**
     * @throws ProduitIntrouvableException
     * @throws CommentaireObligatoireException    motif vide
     * @throws QuantiteInvalideException          nouvelle quantité négative
     * @throws RegularisationSansEcartException   nouvelle quantité = actuelle
     */
    public function execute(RegulariserStockCommande $commande, string $utilisateur): MouvementStock
    {
        $connexion = $this->entityManager->getConnection();
        $connexion->beginTransaction();

        try {
            $produit = $this->produitRepository->find((string) $commande->idProduit);

            if (!$produit instanceof Produit) {
                throw ProduitIntrouvableException::pourIdentifiant((string) $commande->idProduit);
            }

            $regularisation = $this->gestionnaireStock->regulariserStock(
                produit: $produit,
                nouvelleQuantite: (string) $commande->nouvelleQuantite,
                motif: (string) $commande->motif,
                saisiPar: $utilisateur,
                application: self::APPLICATION,
            );

            $connexion->commit();

            return $regularisation;
        } catch (
            ProduitIntrouvableException|
            CommentaireObligatoireException|
            QuantiteInvalideException|
            RegularisationSansEcartException $exception
        ) {
            if ($connexion->isTransactionActive()) {
                $connexion->rollBack();
            }

            $this->entityManager->clear();

            throw $exception;
        } catch (\Throwable $exception) {
            if ($connexion->isTransactionActive()) {
                $connexion->rollBack();
            }

            $this->entityManager->close();

            throw $exception;
        }
    }
}
