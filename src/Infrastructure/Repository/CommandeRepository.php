<?php

declare(strict_types=1);

namespace App\Infrastructure\Repository;

use App\Domain\Entity\Commande;
use App\Domain\Service\PerimetreMagasin;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

class CommandeRepository extends ServiceEntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        private readonly LigneCdeRepository $ligneCdeRepository,
        private readonly LigneBLRepository $ligneBLRepository,
    ) {
        parent::__construct($registry, Commande::class);
    }

    /**
     * UC-M4-01 (Cas 1 `ALC`) : commandes non soldées visibles par
     * l'utilisateur — une commande est "non soldée" dès qu'AU MOINS un de ses
     * produits a Σ livré < Σ commandé (CLAUDE.md, contrôle « Σ livré ≤ Σ
     * commandé par couple IDCommande/IDProduit »).
     *
     * Cloisonnement (fix Critical, round 1 de revue de Tâche 3) : même patron
     * que `ProduitRepository::listerVisiblesPar()` (M2) — retour anticipé
     * `[]` si l'utilisateur non-admin n'a aucun magasin visible — **mais**
     * PAS de filtre `IN` sur `Commande.IDMagasin` au niveau SQL : CLAUDE.md
     * (§ Cloisonnement par magasin) exige qu'un document `commun` (produits
     * des deux magasins, `Commande.commun = true`, cf. `CreerCommandeUseCase`
     * décision #1bis) reste visible EN ENTIER par les deux magasiniers
     * concernés, pas seulement celui du magasin de la première ligne
     * (`Commande.IDMagasin`). Un filtre SQL strict sur `IDMagasin` cachait
     * donc ces commandes au second magasinier — bug confirmé, pas théorique
     * (la Tâche 2 crée réellement de telles commandes). La visibilité est
     * donc évaluée en PHP via `estVisiblePar()`, réutilisée par
     * `BonLivraisonController::preparer()` pour l'accès direct par ID.
     *
     * Calcul du solde : PAS de sous-requête SQL agrégée à ce stade — charge
     * toutes les commandes, puis pour chacune, pour chaque produit distinct
     * de ses lignes, compare les deux agrégations
     * `quantiteCommandeeParProduit()`/`quantiteLivreeParProduit()` déjà
     * écrites pour RG-VTE-20 — réutilisation directe plutôt qu'une deuxième
     * implémentation SQL du même calcul. Volume attendu (commandes actives
     * d'un ou deux magasins) : pas de sur-optimisation prématurée, cohérent
     * avec le volume déjà accepté par `EntreeStockRepository::rechercherHistorique()`
     * (M3) qui charge aussi en mémoire sans pagination.
     *
     * @return list<Commande>
     */
    public function listerNonSolderesVisiblesPar(PerimetreMagasin $perimetre): array
    {
        if (!$perimetre->estAdministrateur && [] === $perimetre->idsMagasinsVisibles) {
            return [];
        }

        /** @var list<Commande> $commandes */
        $commandes = $this->createQueryBuilder('c')
            ->orderBy('c.dateCommande', 'DESC')
            ->getQuery()
            ->getResult();

        $nonSoldees = [];
        foreach ($commandes as $commande) {
            if (!$this->estVisiblePar($commande, $perimetre)) {
                continue;
            }

            if ($this->estNonSoldee($commande)) {
                $nonSoldees[] = $commande;
            }
        }

        return $nonSoldees;
    }

    /**
     * Visibilité d'UNE commande pour un utilisateur (fix Critical, round 1) —
     * factorisée pour être réutilisée par `listerNonSolderesVisiblesPar()`
     * (listing) ET par `BonLivraisonController::preparer()` (accès direct
     * par ID), pour que les deux patrons de vérification restent
     * strictement identiques (le gap corrigé ici venait précisément d'une
     * duplication divergente de cette règle entre les deux endroits).
     *
     * Un administrateur voit tout. Un non-admin voit une commande si :
     * - `Commande.IDMagasin` est dans son périmètre (cas normal), OU
     * - `Commande.commun = true` ET au moins une de ses lignes porte un
     *   produit dont le magasin est dans son périmètre (CLAUDE.md,
     *   documents `commun` — visibilité du document ENTIER par les deux
     *   magasiniers concernés).
     *
     * Portée volontairement limitée à la VISIBILITÉ (lecture) : le contrôle
     * ligne-à-ligne à la MODIFICATION d'un document `commun` (chacun ne
     * modifie/supprime que ses propres lignes) est un sujet d'écriture hors
     * périmètre de ce fix, réservé à la Tâche 4 (validation du BL).
     */
    public function estVisiblePar(Commande $commande, PerimetreMagasin $perimetre): bool
    {
        if ($perimetre->estAdministrateur) {
            return true;
        }

        if ($perimetre->peutVoirMagasin((string) $commande->getIdMagasin())) {
            return true;
        }

        if (true !== $commande->isCommun()) {
            return false;
        }

        foreach ($this->ligneCdeRepository->findBy(['commande' => $commande]) as $ligne) {
            $magasin = $ligne->getProduit()?->getMagasin();

            if (null !== $magasin && $perimetre->peutVoirMagasin((string) $magasin->getIdMagasin())) {
                return true;
            }
        }

        return false;
    }

    /**
     * `Commande` n'expose aucune collection `lignes` (pas de relation
     * `OneToMany` mappée, cf. entité) : les lignes sont chargées via
     * `LigneCdeRepository::findBy()` (méthode héritée de
     * `ServiceEntityRepository`, pas une nouvelle méthode custom — respecte
     * la consigne de ne pas toucher `LigneCdeRepository` au-delà de
     * `quantiteCommandeeParProduit()`).
     */
    private function estNonSoldee(Commande $commande): bool
    {
        $produitsDejaVus = [];

        $lignes = $this->ligneCdeRepository->findBy(['commande' => $commande]);

        foreach ($lignes as $ligne) {
            $produit = $ligne->getProduit();
            if (null === $produit) {
                continue;
            }

            $idProduit = $produit->getIdProduit();
            if (isset($produitsDejaVus[$idProduit])) {
                continue;
            }
            $produitsDejaVus[$idProduit] = true;

            $commandee = $this->ligneCdeRepository->quantiteCommandeeParProduit($commande, $produit);
            $livree = $this->ligneBLRepository->quantiteLivreeParProduit($commande, $produit);

            if ($livree < $commandee) {
                return true;
            }
        }

        return false;
    }
}
