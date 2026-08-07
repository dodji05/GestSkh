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
     * Cloisonnement : même patron que `ProduitRepository::listerVisiblesPar()`
     * (M2) — retour anticipé `[]` si l'utilisateur non-admin n'a aucun
     * magasin visible, filtre `IN` sur `Commande.IDMagasin` (FK logique
     * bigint, sans relation Doctrine réelle — Dictionnaire A.1, même
     * remarque que `EntreeStock.IDMagasin`) sinon.
     *
     * Calcul du solde : PAS de sous-requête SQL agrégée à ce stade — charge
     * les commandes du périmètre (potentiellement filtrées par magasin), puis
     * pour chacune, pour chaque produit distinct de ses lignes, compare les
     * deux agrégations `quantiteCommandeeParProduit()`/
     * `quantiteLivreeParProduit()` déjà écrites pour RG-VTE-20 — réutilisation
     * directe plutôt qu'une deuxième implémentation SQL du même calcul.
     * Volume attendu (commandes actives d'un ou deux magasins) : pas de
     * sur-optimisation prématurée, cohérent avec le volume déjà accepté par
     * `EntreeStockRepository::rechercherHistorique()` (M3) qui charge aussi
     * en mémoire sans pagination.
     *
     * @return list<Commande>
     */
    public function listerNonSolderesVisiblesPar(PerimetreMagasin $perimetre): array
    {
        if (!$perimetre->estAdministrateur && [] === $perimetre->idsMagasinsVisibles) {
            return [];
        }

        $qb = $this->createQueryBuilder('c')
            ->orderBy('c.dateCommande', 'DESC');

        if (!$perimetre->estAdministrateur) {
            $qb->andWhere('c.idMagasin IN (:idsMagasinsVisibles)')
                ->setParameter('idsMagasinsVisibles', $perimetre->idsMagasinsVisibles);
        }

        /** @var list<Commande> $commandes */
        $commandes = $qb->getQuery()->getResult();

        $nonSoldees = [];
        foreach ($commandes as $commande) {
            if ($this->estNonSoldee($commande)) {
                $nonSoldees[] = $commande;
            }
        }

        return $nonSoldees;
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
