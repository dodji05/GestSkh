<?php

declare(strict_types=1);

namespace App\Infrastructure\Repository;

use App\Domain\Entity\BonLivraison;
use App\Domain\Entity\Client;
use App\Domain\Entity\Commande;
use App\Domain\Service\PerimetreMagasin;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

use function array_values;

class BonLivraisonRepository extends ServiceEntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        private readonly LigneBLRepository $ligneBLRepository,
    ) {
        parent::__construct($registry, BonLivraison::class);
    }

    /**
     * Écran de gestion des bons de livraison (spec 2026-08-29-ecran-gestion-bons-livraison-design.md
     * §3) : tous les BL des 3 cas (ALC/SBC/VD), triés du plus récent au plus
     * ancien par date de livraison, visibles selon le périmètre magasin de
     * l'appelant.
     *
     * `leftJoin`/`addSelect` sur `commande`/`commande.client` (N+1, même
     * raisonnement que `CommandeRepository::listerToutesVisiblesPar()`) : le
     * tableau affiche `commande.numeroBonCommande` et `commande.client.nom`
     * sur CHAQUE ligne — sans ce join, chaque accès déclenche une requête de
     * chargement paresseux séparée par ligne affichée.
     *
     * CORRECTIF (04/09/2026) : contrairement à `CommandeRepository::
     * listerToutesVisiblesPar()` (limite/offset SQL puis filtrage PHP,
     * compromis documenté et accepté là-bas), le cloisonnement est ici
     * appliqué EN SQL, dans le `WHERE` — demande explicite du porteur de
     * projet suite à une pagination incomplète constatée pour un
     * magasinier (`BonLivraisonController::liste()`). Le cas `commun`
     * ligne-à-ligne est exprimé via un `EXISTS` sur `LigneBL`/`Produit`,
     * pas via `estVisiblePar()` (qui reste utilisée ailleurs, pour les
     * vérifications au cas par cas hors liste paginée — annulation, etc.).
     *
     * @return list<BonLivraison>
     */
    public function listerTousVisiblesPar(
        PerimetreMagasin $perimetre,
        ?\DateTimeImmutable $dateDebut,
        ?\DateTimeImmutable $dateFin,
        ?int $limite = null,
        ?int $offset = null,
        ?Client $client = null,
        ?string $produit = null,
        bool $sansFacture = false,
    ): array {
        if (!$perimetre->estAdministrateur && [] === $perimetre->idsMagasinsVisibles) {
            return [];
        }

        $qb = $this->createQueryBuilder('b')
            ->leftJoin('b.commande', 'c')
            ->addSelect('c')
            ->leftJoin('c.client', 'cl')
            ->addSelect('cl')
            ->orderBy('b.dateLivraison', 'DESC')
            ->addOrderBy('b.idBonLivraison', 'DESC');

        $this->appliquerCloisonnementSql($qb, $perimetre);
        $this->appliquerFiltresSql($qb, $client, $produit, $sansFacture);

        if (null !== $dateDebut) {
            $qb->andWhere('b.dateLivraison >= :dateDebut')
                ->setParameter('dateDebut', $dateDebut);
        }

        if (null !== $dateFin) {
            $qb->andWhere('b.dateLivraison <= :dateFin')
                ->setParameter('dateFin', $dateFin);
        }

        if (null !== $limite) {
            $qb->setMaxResults($limite);
        }

        if (null !== $offset) {
            $qb->setFirstResult($offset);
        }

        /** @var list<BonLivraison> $bonsLivraison */
        $bonsLivraison = $qb->getQuery()->getResult();

        return array_values($bonsLivraison);
    }

    /**
     * Nombre total de BL visibles par le périmètre, MÊME filtre (dates,
     * cloisonnement) que `listerTousVisiblesPar()` — pagination numérotée
     * (`BonLivraisonController::liste()`).
     */
    public function compterVisiblesPar(
        PerimetreMagasin $perimetre,
        ?\DateTimeImmutable $dateDebut,
        ?\DateTimeImmutable $dateFin,
        ?Client $client = null,
        ?string $produit = null,
        bool $sansFacture = false,
    ): int {
        if (!$perimetre->estAdministrateur && [] === $perimetre->idsMagasinsVisibles) {
            return 0;
        }

        $qb = $this->createQueryBuilder('b')
            ->select('COUNT(DISTINCT b.idBonLivraison)')
            ->leftJoin('b.commande', 'c');

        $this->appliquerCloisonnementSql($qb, $perimetre);
        $this->appliquerFiltresSql($qb, $client, $produit, $sansFacture);

        if (null !== $dateDebut) {
            $qb->andWhere('b.dateLivraison >= :dateDebut')
                ->setParameter('dateDebut', $dateDebut);
        }

        if (null !== $dateFin) {
            $qb->andWhere('b.dateLivraison <= :dateFin')
                ->setParameter('dateFin', $dateFin);
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * Filtres optionnels de la liste (client, produit, BL sans facture),
     * partagés par `listerTousVisiblesPar()`/`compterVisiblesPar()`. Suppose
     * la jointure `c` (commande) déjà posée sur `$qb`. Le filtre produit
     * passe par un `EXISTS` (pas de jointure sur les lignes : pas de doublon
     * de BL), les jokers LIKE saisis sont échappés (littéraux).
     */
    private function appliquerFiltresSql(QueryBuilder $qb, ?Client $client, ?string $produit, bool $sansFacture): void
    {
        if (null !== $client) {
            $qb->andWhere('c.client = :filtreClient')
                ->setParameter('filtreClient', $client);
        }

        $produit = null === $produit ? '' : trim($produit);
        if ('' !== $produit) {
            $qb->andWhere(
                'EXISTS ('
                    .'SELECT 1 FROM App\Domain\Entity\LigneBL lbf '
                    .'JOIN lbf.produit pf '
                    .'WHERE lbf.bonLivraison = b AND (pf.reference LIKE :filtreProduit OR pf.libelle LIKE :filtreProduit)'
                    .')',
            )->setParameter('filtreProduit', '%'.addcslashes($produit, '%_\\').'%');
        }

        if ($sansFacture) {
            $qb->andWhere("(b.numFacture IS NULL OR TRIM(b.numFacture) = '')");
        }
    }

    /**
     * Fragment WHERE de cloisonnement partagé par `listerTousVisiblesPar()`/
     * `compterVisiblesPar()` — magasin d'en-tête OU document `commun` avec
     * au moins une ligne du périmètre (`EXISTS` sur `LigneBL`/`Produit`).
     * N'ajoute rien si administrateur (voit tout).
     */
    private function appliquerCloisonnementSql(\Doctrine\ORM\QueryBuilder $qb, PerimetreMagasin $perimetre): void
    {
        if ($perimetre->estAdministrateur) {
            return;
        }

        $qb->andWhere(
            $qb->expr()->orX(
                'b.idMagasin IN (:idsMagasinsVisibles)',
                $qb->expr()->andX(
                    'b.commun = true',
                    'EXISTS ('
                        .'SELECT 1 FROM App\Domain\Entity\LigneBL lbl '
                        .'JOIN lbl.produit p '
                        .'WHERE lbl.bonLivraison = b AND p.magasin IN (:idsMagasinsVisibles)'
                        .')',
                ),
            ),
        )->setParameter('idsMagasinsVisibles', $perimetre->idsMagasinsVisibles);
    }

    /**
     * Visibilité d'un BL par périmètre magasin — même logique que
     * `CommandeRepository::estVisiblePar()`, mais directement sur les champs
     * propres du BL (`IDMagasin`/`commun` déjà renseignés à la création,
     * copiés depuis la Commande — inutile de la retraverser). Le cas
     * `commun` ligne-à-ligne reprend le même filtrage déjà fait dans
     * `BonLivraisonController::annuler()` : visible si au moins une
     * `LigneBL` porte un produit du périmètre de l'appelant.
     */
    private function estVisiblePar(BonLivraison $bonLivraison, PerimetreMagasin $perimetre): bool
    {
        if ($perimetre->estAdministrateur) {
            return true;
        }

        if ($perimetre->peutVoirMagasin((string) $bonLivraison->getIdMagasin())) {
            return true;
        }

        if (true !== $bonLivraison->isCommun()) {
            return false;
        }

        foreach ($this->ligneBLRepository->trouverParBonLivraison($bonLivraison) as $ligne) {
            $magasin = $ligne->getProduit()?->getMagasin();

            if (null !== $magasin && $perimetre->peutVoirMagasin((string) $magasin->getIdMagasin())) {
                return true;
            }
        }

        return false;
    }

    /**
     * RG-VTE-22 : unicité du numéro de bon de livraison — patron identique à
     * `EntreeStockRepository::rechercherParRefLivraison()` (M3). L'appelant
     * (Tâche 3) décide si le résultat trouvé est un doublon
     * (`NumeroBonLivraisonExistantException::dejaUtilise()`).
     */
    public function rechercherParNumero(string $numBonLivraison): ?BonLivraison
    {
        return $this->createQueryBuilder('b')
            ->andWhere('b.numBonLivraison = :numBonLivraison')
            ->setParameter('numBonLivraison', $numBonLivraison)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Fix N+1 (`EtatCommandeCalculateur::etatLivraison()` appelée en boucle
     * par `CommandeController::liste()`/`listeParEtat()`) : identifiants des
     * commandes de `$commandes` ayant AU MOINS un `BonLivraison`, en UNE
     * requête (`DISTINCT IDENTITY(b.commande) IN (:commandes)`) plutôt qu'un
     * `findBy(['commande' => $commande])` par commande affichée.
     *
     * @param list<Commande> $commandes
     *
     * @return list<string>
     */
    public function idsCommandesAvecLivraison(array $commandes): array
    {
        if ([] === $commandes) {
            return [];
        }

        $lignes = $this->createQueryBuilder('b')
            ->select('DISTINCT IDENTITY(b.commande) AS idCommande')
            ->andWhere('b.commande IN (:commandes)')
            ->setParameter('commandes', $commandes)
            ->getQuery()
            ->getArrayResult();

        return array_map(static fn (array $ligne): string => (string) $ligne['idCommande'], $lignes);
    }

    /**
     * Fix I-2 (revue finale whole-branch, sous-lot ④) — RG-VTE-27 dit que
     * `Commande.RefBonLivraison` porte le numéro du DERNIER BL ÉMIS. Après
     * une annulation pure (T14, `ModifierAnnulerBonLivraisonUseCase`), il
     * faut retrouver le BL restant le plus récent de la commande pour
     * reporter ce numéro (ou `null` s'il n'en reste aucun) — voir le
     * docblock du use case pour la décision (a)/(b)/(c).
     *
     * `IDBonLivraison` (BIGINT AUTO_INCREMENT) donne l'ordre d'INSERTION
     * réel, contrairement à `SaisiLe` (nullable, et deux BL peuvent partager
     * la même date sans ordre garanti) : tri par identifiant DESC, même
     * raisonnement que `GestionnaireStockConcurrenceTest` sur `IDMouvement`.
     */
    /**
     * Fix N+1 (18/09/2026, demande du porteur de projet) : équivalent
     * batché de `trouverLePlusRecentPourCommande()` pour un ÉCRAN DE LISTE
     * (`VenteDirecteController::liste()`) — 1 requête au lieu d'une par
     * commande affichée.
     *
     * ATTENTION — n'utiliser que pour des commandes garanties à AU PLUS UN
     * bon de livraison chacune (Cas 3 `VD`, seul appelant actuel : un BL
     * annulé supprime en cascade son BC auto-généré, `Commande::estAutoGenereeModifiable()`,
     * donc jamais plus d'un BL vivant par commande `VD`). Pour une commande
     * pouvant avoir plusieurs BL (Cas 1 `ALC`), cette méthode ne garantit
     * PAS de ne garder que le plus récent — utiliser
     * `trouverLePlusRecentPourCommande()` au cas par cas dans ce cas-là.
     *
     * @param list<Commande> $commandes
     *
     * @return array<string, BonLivraison> [idCommande => BonLivraison]
     */
    public function trouverParCommandes(array $commandes): array
    {
        if ([] === $commandes) {
            return [];
        }

        $bonsLivraison = $this->createQueryBuilder('b')
            ->andWhere('b.commande IN (:commandes)')
            ->setParameter('commandes', $commandes)
            ->getQuery()
            ->getResult();

        $parCommande = [];
        foreach ($bonsLivraison as $bonLivraison) {
            $commande = $bonLivraison->getCommande();
            if (null !== $commande) {
                $parCommande[(string) $commande->getIdCommande()] = $bonLivraison;
            }
        }

        return $parCommande;
    }

    public function trouverLePlusRecentPourCommande(Commande $commande): ?BonLivraison
    {
        return $this->createQueryBuilder('b')
            ->andWhere('b.commande = :commande')
            ->setParameter('commande', $commande)
            ->orderBy('b.idBonLivraison', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * RG-VTE-12 : nombre de bons de livraison rattachés à ce BC — un ALC
     * peut être livré plusieurs fois (Σ livré ≤ Σ commandé par produit,
     * CLAUDE.md), le décompte doit donc rester un NOMBRE, pas un booléen
     * d'existence, pour produire le message exact de la matrice.
     */
    public function compterPourCommande(Commande $commande): int
    {
        return (int) $this->createQueryBuilder('b')
            ->select('COUNT(b.idBonLivraison)')
            ->andWhere('b.commande = :commande')
            ->setParameter('commande', $commande)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Compteur pour `GenerateurNumeroBonLivraisonAuto` (04/09/2026, demande
     * du porteur de projet) — nombre de BL déjà créés pour ce magasin, sur
     * cette année/ce mois, TOUS TYPES confondus (ALC/SBC/VD partagent le
     * même compteur, décision confirmée). Comptage sur `SaisiLe` (date de
     * création réelle du BL), pas `DateLivraison` (pouvant être antidatée
     * par l'utilisateur) — même principe que `GenerateurNumeroBonCommandeAuto`,
     * qui utilise toujours la date système, jamais une date saisie.
     */
    public function compterPourMagasinEtMois(string $idMagasin, int $annee, int $mois): int
    {
        // `YEAR()`/`MONTH()` ne sont pas des fonctions DQL enregistrées dans
        // cette configuration ORM — bornes de date explicites à la place
        // (portable, pas de dépendance à une extension DQL tierce).
        $debut = new \DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $annee, $mois));
        $fin = $debut->modify('first day of next month');

        return (int) $this->createQueryBuilder('b')
            ->select('COUNT(b.idBonLivraison)')
            ->andWhere('b.idMagasin = :idMagasin')
            ->andWhere('b.saisiLe >= :debut')
            ->andWhere('b.saisiLe < :fin')
            ->setParameter('idMagasin', $idMagasin)
            ->setParameter('debut', $debut)
            ->setParameter('fin', $fin)
            ->getQuery()
            ->getSingleScalarResult();
    }
}
