<?php

declare(strict_types=1);

namespace App\Application\UseCase;

use App\Application\Result\LigneRecapitulatifTransfert;
use App\Application\Result\TransfertProduitsResultat;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Exception\TransfertProduitRefuseException;
use App\Domain\Service\DetecteurSimilarite;
use App\Infrastructure\Audit\Action;
use App\Infrastructure\Audit\AuditTrail;
use App\Infrastructure\Repository\LigneInventaireRepository;
use App\Infrastructure\Repository\ProduitRepository;
use App\Infrastructure\Repository\StockRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * UC-M2-05 — transfert d'un ou plusieurs produits vers un autre magasin
 * (docs/Lot2/05_SFD_Specifications_Fonctionnelles.md, docs/00_REVISION_v2.1_Transfert_CodesBarres.md
 * §2). Volontairement simple (principe validé) : change `Produit.IDMagasin`
 * directement, SANS passer par `GestionnaireStock` — RG-REF-09 est explicite,
 * un transfert ne génère AUCUN mouvement de stock, `QtéEnStock` et la chaîne
 * StockAvant/StockAprès du produit ne sont pas touchés. Ce n'est donc pas une
 * exception à CLAUDE.md règle 4 (GestionnaireStock, seul écrivain de
 * `Stock`/`MouvementStock`) : cette règle ne porte pas sur `Produit.IDMagasin`
 * lui-même.
 *
 * Contrôle de permission (`Permission::TRANSFERER_PRODUIT`, admin seul) fait
 * par le contrôleur, jamais ici (CLAUDE.md règle 3 — même philosophie que
 * `CreerModifierProduitUseCase`).
 */
final class TransfererProduitsUseCase
{
    /** CLAUDE.md règle 7 : toute écriture Symfony est signée SYMFONY. */
    private const APPLICATION = 'SYMFONY';

    /** RG-REF-10, texte exact du plan et de docs/00_REVISION_v2.1…md §2. */
    private const MOTIF_AUDIT = 'Transfert de produit';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ProduitRepository $produitRepository,
        private readonly StockRepository $stockRepository,
        private readonly LigneInventaireRepository $ligneInventaireRepository,
        private readonly DetecteurSimilarite $detecteurSimilarite,
        private readonly AuditTrail $auditTrail,
    ) {
    }

    /**
     * Récapitulatif affiché AVANT confirmation (SFD §2, « modalités retenues
     * au périmètre ») : le stock qui part avec chaque produit (lecture
     * seule, `StockRepository::trouverParProduit()` — ni verrouillé ni
     * modifié, RG-REF-08/09) et l'alerte non bloquante de similarité de
     * libellé contre le magasin de DESTINATION (même patron que RG-REF-07).
     * N'effectue AUCUN des contrôles bloquants de RG-REF-11 : ceux-ci ne
     * sont vérifiés qu'au moment réel du transfert (`execute()`), produit
     * par produit — ce récapitulatif est un simple affichage informatif.
     *
     * @param list<Produit> $produits
     *
     * @return list<LigneRecapitulatifTransfert>
     */
    public function preparerRecapitulatif(array $produits, Magasin $magasinDestination): array
    {
        return $this->entityManager->wrapInTransaction(
            function () use ($produits, $magasinDestination): array {
                $libellesDestination = $this->produitRepository->trouverLibellesParMagasin($magasinDestination);

                $lignes = [];
                foreach ($produits as $produit) {
                    $lignes[] = new LigneRecapitulatifTransfert(
                        produit: $produit,
                        stock: $this->stockRepository->trouverParProduit($produit),
                        alerteSimilarite: $this->detecteurSimilarite->estSimilaire(
                            (string) $produit->getLibelle(),
                            $libellesDestination,
                        ),
                    );
                }

                return $lignes;
            },
        );
    }

    /**
     * Transfert RÉEL du lot, une seule transaction pour l'ensemble (tout ou
     * rien, SFD §2) : si un seul produit du lot échoue un contrôle
     * RG-REF-11, AUCUN produit du lot n'est transféré, pas même les
     * précédents déjà traités dans cette boucle.
     *
     * Revue de la Tâche 4 (finding Important #1) : transaction gérée
     * MANUELLEMENT ici plutôt que via `EntityManagerInterface::wrapInTransaction()`
     * (contrairement à la convention des autres use cases, `preparerRecapitulatif()`
     * y compris ci-dessus) — déviation délibérée et documentée :
     * `wrapInTransaction()` FERME systématiquement l'EntityManager sur TOUTE
     * exception (protection légitime de Doctrine contre un état mémoire
     * incohérent après un rollback). Mais un refus RG-REF-11 est un cas
     * métier ATTENDU (pas une panne) : le contrôleur doit pouvoir réafficher
     * le récapitulatif dans la MÊME requête après ce refus — impossible si
     * l'EntityManager (partagé par tous les repositories déjà utilisés dans
     * la requête, `ServiceEntityRepository` mettant en cache sa référence dès
     * le premier appel) est fermé. `entityManager->clear()` détache toutes
     * les entités gérées SANS fermer l'EntityManager : tout accès ultérieur
     * (le contrôleur recharge produits/magasin à neuf) revient chercher
     * l'état RÉEL, post-rollback, en base — jamais un état mémoire mutable
     * par `transfererUnProduit()` avant l'échec puis jamais "dé-fait" par un
     * simple ROLLBACK SQL (qui n'affecte que la base, pas les objets PHP).
     * Une erreur véritablement inattendue (panne SGBD…) garde elle la
     * fermeture complète de l'EntityManager — la protection standard de
     * Doctrine reste la bonne réponse dans ce cas.
     *
     * @param list<Produit> $produits
     *
     * @throws TransfertProduitRefuseException RG-REF-11 : magasin de
     *                                          destination = magasin actuel,
     *                                          ou produit dans un inventaire
     *                                          `EN_COURS`.
     */
    public function execute(array $produits, Magasin $magasinDestination, string $utilisateur): TransfertProduitsResultat
    {
        $connexion = $this->entityManager->getConnection();
        $connexion->beginTransaction();

        try {
            // Tri par IDProduit : même convention que le verrouillage Stock
            // M5 (ordre stable des écritures multi-lignes sur la même
            // table). Aucun verrou n'est posé ici (RG-REF-09 : aucun
            // mouvement de stock, donc aucun accès à la table Stock) —
            // l'ordre stable reste une précaution raisonnable contre un
            // interblocage sur des UPDATE Produit concurrents.
            $produitsTries = $this->trierParIdProduit($produits);

            $transferes = [];
            foreach ($produitsTries as $produit) {
                $this->transfererUnProduit($produit, $magasinDestination, $utilisateur);
                $transferes[] = $produit;
            }

            $connexion->commit();

            return new TransfertProduitsResultat($transferes);
        } catch (TransfertProduitRefuseException $exception) {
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

    private function transfererUnProduit(Produit $produit, Magasin $magasinDestination, string $utilisateur): void
    {
        $magasinActuel = $produit->getMagasin();

        if (null !== $magasinActuel && $magasinActuel->getIdMagasin() === $magasinDestination->getIdMagasin()) {
            throw TransfertProduitRefuseException::versLeMemeMagasin($produit);
        }

        $inventaireEnCours = $this->ligneInventaireRepository->trouverInventaireEnCoursPourProduit($produit);

        if (null !== $inventaireEnCours) {
            throw TransfertProduitRefuseException::produitEnInventaireEnCours(
                (string) $inventaireEnCours->getNumInventaire(),
                $produit,
            );
        }

        $ancienIdMagasin = $magasinActuel?->getIdMagasin();

        // RG-REF-09 : modification DIRECTE de Produit.IDMagasin, jamais via
        // GestionnaireStock (qui ne gère que Stock/MouvementStock, pas cette
        // relation). QtéEnStock et la chaîne StockAvant/StockAprès du
        // produit ne sont pas touchés — aucun appel à GestionnaireStock ici.
        $produit->setMagasin($magasinDestination);
        $this->entityManager->flush();

        // RG-REF-10 : une entrée d'audit PAR PRODUIT transféré, dans la
        // même transaction — pas une entrée groupée pour tout le lot.
        $entree = $this->auditTrail->construire(
            action: Action::MODIFICATION,
            utilisateur: $utilisateur,
            application: self::APPLICATION,
            entite: 'Produit',
            idEntite: $produit->getIdProduit(),
            idMagasin: $magasinDestination->getIdMagasin(),
            motif: self::MOTIF_AUDIT,
            anciennesValeurs: ['idMagasin' => $ancienIdMagasin],
            nouvellesValeurs: ['idMagasin' => $magasinDestination->getIdMagasin()],
        );

        $this->entityManager->persist($entree);
        $this->entityManager->flush();
    }

    /**
     * @param list<Produit> $produits
     *
     * @return list<Produit>
     */
    private function trierParIdProduit(array $produits): array
    {
        $tries = $produits;

        usort(
            $tries,
            static fn (Produit $premier, Produit $second): int => (int) $premier->getIdProduit() <=> (int) $second->getIdProduit(),
        );

        return $tries;
    }
}
