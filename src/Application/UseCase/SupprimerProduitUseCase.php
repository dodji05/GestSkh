<?php

declare(strict_types=1);

namespace App\Application\UseCase;

use App\Domain\Entity\Produit;
use App\Domain\Exception\SuppressionProduitImpossibleException;
use App\Domain\Service\GestionnaireStock;
use App\Infrastructure\Audit\Action;
use App\Infrastructure\Audit\AuditTrail;
use App\Infrastructure\Repository\LigneBLRepository;
use App\Infrastructure\Repository\LigneCdeRepository;
use App\Infrastructure\Repository\LigneEntreStockRepository;
use App\Infrastructure\Repository\LigneInventaireRepository;
use App\Infrastructure\Repository\MouvementStockRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * UC-M2-02 — suppression d'un produit (RG-REF-06, matrice des règles §5).
 *
 * Contrôle de permission (`Permission::SUPPRIMER_PRODUIT`) fait par le
 * contrôleur, jamais ici (CLAUDE.md règle 3 — même philosophie que
 * `CreerModifierProduitUseCase`).
 */
final class SupprimerProduitUseCase
{
    /** CLAUDE.md règle 7 : toute écriture Symfony est signée SYMFONY. */
    private const APPLICATION = 'SYMFONY';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly LigneCdeRepository $ligneCdeRepository,
        private readonly LigneBLRepository $ligneBLRepository,
        private readonly LigneEntreStockRepository $ligneEntreStockRepository,
        private readonly LigneInventaireRepository $ligneInventaireRepository,
        private readonly MouvementStockRepository $mouvementStockRepository,
        private readonly GestionnaireStock $gestionnaireStock,
        private readonly AuditTrail $auditTrail,
    ) {
    }

    /**
     * @throws SuppressionProduitImpossibleException RG-REF-06 : le produit
     *                                                est référencé par au
     *                                                moins un document ou un
     *                                                mouvement — rien n'est
     *                                                écrit dans ce cas (ni
     *                                                audit, ni suppression).
     */
    public function execute(Produit $produit, string $utilisateur): void
    {
        $this->entityManager->wrapInTransaction(function () use ($produit, $utilisateur): void {
            // Le comptage est vérifié AVANT tout remove() : un total > 0 ne
            // doit rien écrire, ni suppression ni audit.
            $total = $this->compterReferences($produit);

            if ($total > 0) {
                throw SuppressionProduitImpossibleException::pour($total);
            }

            // Snapshot des champs clés AVANT la suppression physique : une
            // fois le produit supprimé, `getIdProduit()` reste lisible sur
            // l'objet en mémoire, mais plus rien d'autre n'a de sens à
            // relire depuis la base.
            $anciennesValeurs = [
                'reference' => $produit->getReference(),
                'libelle' => $produit->getLibelle(),
                'description' => $produit->getDescription(),
                'codeBarreProduit' => $produit->getCodeBarreProduit(),
                'idMagasin' => $produit->getMagasin()?->getIdMagasin(),
            ];

            $entree = $this->auditTrail->construire(
                action: Action::SUPPRESSION,
                utilisateur: $utilisateur,
                application: self::APPLICATION,
                entite: 'Produit',
                idEntite: $produit->getIdProduit(),
                idMagasin: $produit->getMagasin()?->getIdMagasin(),
                anciennesValeurs: $anciennesValeurs,
            );

            $this->entityManager->persist($entree);
            $this->entityManager->flush();

            // DOIT précéder le remove() du produit : `Stock.IDProduit` porte
            // une contrainte FK réelle (`Stock_ibfk_1`, ON DELETE NO ACTION,
            // vérifié en base) — voir le docblock de
            // GestionnaireStock::supprimerStockDuProduit() pour le détail.
            // CLAUDE.md règle 4 : Stock ne s'écrit (donc ne se supprime) que
            // par GestionnaireStock.
            $this->gestionnaireStock->supprimerStockDuProduit($produit);

            $this->entityManager->remove($produit);
            $this->entityManager->flush();
        });
    }

    /**
     * Somme des cinq comptages de RG-REF-06 : commandes, livraisons, entrées
     * de stock, inventaires, mouvements de stock.
     */
    private function compterReferences(Produit $produit): int
    {
        return $this->ligneCdeRepository->compterParProduit($produit)
            + $this->ligneBLRepository->compterParProduit($produit)
            + $this->ligneEntreStockRepository->compterParProduit($produit)
            + $this->ligneInventaireRepository->compterParProduit($produit)
            + $this->mouvementStockRepository->compterParProduit($produit);
    }
}
