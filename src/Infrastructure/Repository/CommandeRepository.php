<?php

declare(strict_types=1);

namespace App\Infrastructure\Repository;

use App\Domain\Entity\Client;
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
    /**
     * UC-M4-02/03 (Cas 2 `SBC`) : bons de commande auto-générés en attente de
     * régularisation (numéro PROVISOIRE `BC-{date}-BL-{numBL}`), visibles par
     * l'utilisateur — état `AUTO_EN_ATTENTE_REGULARISATION`
     * (`docs/Lot1/03_Etats_Documents.md` §1.1).
     *
     * Filtre sur le TRIPLET exact de flags `Esttraite=1 AND EstCompleted=0
     * AND EstRegularise=0` — piège documenté et volontairement évité : filtrer
     * uniquement sur `EstRegularise=0` serait FAUX, les commandes Cas 1
     * (`ALC`, état `ENREGISTREE`) ont AUSSI `EstRegularise=0` par défaut (ce
     * flag n'a de sens que pour les BC auto-générés du Cas 2, mais sa valeur
     * par défaut ne le distingue pas des autres types à lui seul). Le triplet
     * de flags est la définition NORMATIVE de cet état ; `type='SBC'` est
     * ajouté en défense en profondeur (seul type produisant cette combinaison
     * en pratique), documenté comme tel — le triplet de flags reste
     * prioritaire si les deux venaient à diverger.
     *
     * Cloisonnement : même patron exact que `listerNonSolderesVisiblesPar()`
     * (retour anticipé `[]`, visibilité évaluée en PHP via `estVisiblePar()`
     * pour couvrir les documents `commun` — CLAUDE.md § Cloisonnement par
     * magasin) — seul le filtre SQL diffère (état de régularisation au lieu
     * du solde livré/commandé).
     *
     * @return list<Commande>
     */
    public function listerEnAttenteDeRegularisationVisiblesPar(PerimetreMagasin $perimetre): array
    {
        if (!$perimetre->estAdministrateur && [] === $perimetre->idsMagasinsVisibles) {
            return [];
        }

        /** @var list<Commande> $commandes */
        $commandes = $this->createQueryBuilder('c')
            ->andWhere('c.estTraitee = true')
            ->andWhere('c.estCompleted = false')
            ->andWhere('c.estRegularise = false')
            ->andWhere('c.type = :type')
            ->setParameter('type', 'SBC')
            ->orderBy('c.dateCommande', 'DESC')
            ->getQuery()
            ->getResult();

        $enAttente = [];
        foreach ($commandes as $commande) {
            if ($this->estVisiblePar($commande, $perimetre)) {
                $enAttente[] = $commande;
            }
        }

        return $enAttente;
    }

    /**
     * RG-VTE-10 : détecte si le `numero` de bon de commande saisi lors d'une
     * régularisation existe déjà pour le même `$client`, tous statuts de
     * commande confondus (la matrice ne restreint pas la recherche du
     * doublon à un sous-ensemble d'états). `$excludeIdCommande` exclut la
     * commande EN COURS de régularisation elle-même de la recherche : sans
     * cette exclusion, une resoumission (ex. après confirmation d'une AUTRE
     * alerte, ou double-clic) détecterait la commande comme son propre
     * doublon dès qu'elle porte déjà ce `NuméroBonCommande` — faux positif
     * documenté, à éviter (brief Tâche 1).
     */
    public function existeNumeroPourClient(string $numero, Client $client, string $excludeIdCommande): bool
    {
        $resultat = $this->createQueryBuilder('c')
            ->select('c.idCommande')
            ->andWhere('c.numeroBonCommande = :numero')
            ->andWhere('c.client = :client')
            ->andWhere('c.idCommande != :excludeIdCommande')
            ->setParameter('numero', $numero)
            ->setParameter('client', $client)
            ->setParameter('excludeIdCommande', $excludeIdCommande)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return null !== $resultat;
    }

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
