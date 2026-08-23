<?php

declare(strict_types=1);

namespace App\Application\UseCase;

use App\Domain\Entity\Commande;
use App\Domain\Exception\CommandeADesLivraisonsException;
use App\Infrastructure\Audit\Action;
use App\Infrastructure\Audit\AuditTrail;
use App\Infrastructure\Repository\BonLivraisonRepository;
use App\Infrastructure\Repository\LigneCdeRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * RG-VTE-12 — suppression d'un bon de commande (Cas 1 `ALC` ou Cas 2
 * `SBC`), tant qu'aucun bon de livraison n'y est rattaché.
 *
 * Contrôle de permission (`Permission::SUPPRIMER_COMMANDE_SANS_BL`) fait
 * par le contrôleur, jamais ici (CLAUDE.md règle 3, même philosophie que
 * `SupprimerProduitUseCase`).
 *
 * `wrapInTransaction()` — PAS le patron manuel `beginTransaction()`/
 * `commit()`/`rollBack()` de `CreerCommandeUseCase`/`ModifierCommandeUseCase` :
 * cette action n'a jamais besoin de réafficher un formulaire dans la MÊME
 * requête après un refus (le contrôleur fait un flash + redirection, comme
 * `ProduitController::supprimer()`) — même patron exact que
 * `SupprimerProduitUseCase`.
 */
final class SupprimerCommandeUseCase
{
    /** CLAUDE.md règle 7 : toute écriture Symfony est signée SYMFONY. */
    private const APPLICATION = 'SYMFONY';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly BonLivraisonRepository $bonLivraisonRepository,
        private readonly LigneCdeRepository $ligneCdeRepository,
        private readonly AuditTrail $auditTrail,
    ) {
    }

    /**
     * @throws CommandeADesLivraisonsException RG-VTE-12 : rien n'est écrit
     *                                          si un ou plusieurs BL sont
     *                                          rattachés.
     */
    public function execute(Commande $commande, string $utilisateur): void
    {
        $this->entityManager->wrapInTransaction(function () use ($commande, $utilisateur): void {
            // Fix N-2 (revue finale, TOCTOU RG-VTE-12) : le COUNT() ci-dessous
            // n'était pas protégé — un BL validé et committé par une AUTRE
            // transaction (y compris WinDev, CLAUDE.md règle 7, cohabitation)
            // entre ce COUNT() et le remove() aurait pu passer la garde,
            // supprimant la commande (CASCADE sur son BL) alors que RG-VTE-12
            // l'interdit. Verrou posé AVANT le comptage, à l'intérieur de
            // cette même transaction (`wrapInTransaction()` en ouvre une
            // automatiquement) — même patron `PESSIMISTIC_WRITE` que
            // `StockRepository::trouverOuCreerEtVerrouillerPourProduit()`.
            $this->entityManager->lock($commande, LockMode::PESSIMISTIC_WRITE);

            // Le comptage est vérifié AVANT tout remove() : un total > 0 ne
            // doit rien écrire, ni suppression ni audit — même garde-fou que
            // SupprimerProduitUseCase::execute() pour RG-REF-06.
            $nombreLivraisons = $this->bonLivraisonRepository->compterPourCommande($commande);

            if ($nombreLivraisons > 0) {
                throw CommandeADesLivraisonsException::pour($nombreLivraisons);
            }

            // Snapshot AVANT suppression physique (RG-AUD-04, en-tête +
            // lignes) : une fois la commande supprimée, plus rien ne peut
            // être relu depuis la base.
            $lignesAudit = [];
            foreach ($this->ligneCdeRepository->findBy(['commande' => $commande]) as $ligne) {
                $lignesAudit[(string) $ligne->getProduit()?->getIdProduit()] = $ligne->getQuantite();
            }

            $anciennesValeurs = [
                'idClient' => $commande->getClient()?->getIdClient(),
                'type' => $commande->getType(),
                'numeroBonCommande' => $commande->getNumeroBonCommande(),
                'dateCommande' => $commande->getDateCommande()?->format('Y-m-d'),
                'commun' => $commande->isCommun(),
                'lignes' => $lignesAudit,
            ];

            $entree = $this->auditTrail->construire(
                action: Action::SUPPRESSION,
                utilisateur: $utilisateur,
                application: self::APPLICATION,
                entite: 'Commande',
                idEntite: $commande->getIdCommande(),
                numDocument: $commande->getNumeroBonCommande(),
                idMagasin: $commande->getIdMagasin(),
                anciennesValeurs: $anciennesValeurs,
            );

            $this->entityManager->persist($entree);
            $this->entityManager->flush();

            // Cascade base sur LigneCde déjà en place (dictionnaire des
            // données) — pas de suppression manuelle des lignes nécessaire.
            $this->entityManager->remove($commande);
            $this->entityManager->flush();
        });
    }
}
