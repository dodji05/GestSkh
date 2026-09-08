<?php

declare(strict_types=1);

namespace App\Infrastructure\Repository;

use App\Domain\Entity\BonLivraison;
use App\Domain\Entity\Client;
use App\Domain\Entity\Commande;
use App\Domain\Entity\Magasin;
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
     * Liste de gestion (UI, pas UC-M4-08 qui a son propre écran de
     * recherche avancée `RechercheVenteController`) : tous les BC visibles
     * des types indiqués, triés du plus récent au plus ancien. `VD` exclu
     * par défaut (Cas 3, déjà soldé et auto-régularisé à la création — voir
     * la spec de ce lot).
     *
     * Pagination (demande du porteur de projet, 2026-08-27 — même patron que
     * `rechercherDocumentsVente()`/`RechercheVenteController::liste()`) :
     * `$limite`/`$offset` sont appliqués AU NIVEAU SQL (`setMaxResults()`/
     * `setFirstResult()`), AVANT le filtrage PHP par `estVisiblePar()` —
     * borne le nombre de lignes chargées, et donc le nombre de requêtes N+1
     * exécutées ensuite par l'appelant (`EtatCommandeCalculateur::etatLivraison()`,
     * une par commande `ALC` affichée).
     *
     * CORRECTIF (04/09/2026, demande du porteur de projet) : le cloisonnement
     * est appliqué EN SQL (`WHERE`), pas en PHP après coup — nécessaire pour
     * une pagination numérotée fiable (`compterVisiblesPar()` ci-dessous
     * doit compter exactement ce que `LIMIT`/`OFFSET` pagine). Même patron
     * que `BonLivraisonRepository::listerTousVisiblesPar()`. `estVisiblePar()`
     * reste utilisée ailleurs (vérifications au cas par cas hors liste
     * paginée), mais n'intervient plus dans ce chemin.
     *
     * @param list<string> $typesInclus
     *
     * @return list<Commande>
     */
    public function listerToutesVisiblesPar(
        PerimetreMagasin $perimetre,
        array $typesInclus = ['ALC', 'SBC'],
        ?int $limite = null,
        ?int $offset = null,
        ?\DateTimeImmutable $dateDebut = null,
        ?\DateTimeImmutable $dateFin = null,
    ): array {
        if (!$perimetre->estAdministrateur && [] === $perimetre->idsMagasinsVisibles) {
            return [];
        }

        // N+1 (demande du porteur de projet, 2026-08-27) : les 3 templates
        // consommateurs (`liste-gestion`/`livraison-sans-bc`/`vente-directe`)
        // affichent `commande.client.nom` sur CHAQUE ligne — sans ce
        // `leftJoin`/`addSelect`, chaque accès déclenche une requête de
        // chargement paresseux séparée sur le proxy `Client` (une par
        // commande affichée). `leftJoin` (pas `join`) : `Commande.client`
        // est `nullable: false` en pratique mais rien ne l'impose au niveau
        // SQL/legacy, ne pas exclure une commande orpheline par erreur.
        $qb = $this->createQueryBuilder('c')
            ->leftJoin('c.client', 'cl')
            ->addSelect('cl')
            ->andWhere('c.type IN (:types)')
            ->setParameter('types', $typesInclus)
            ->orderBy('c.dateCommande', 'DESC')
            ->addOrderBy('c.idCommande', 'DESC');

        if (null !== $dateDebut) {
            $qb->andWhere('c.dateCommande >= :dateDebut')
                ->setParameter('dateDebut', $dateDebut);
        }

        if (null !== $dateFin) {
            $qb->andWhere('c.dateCommande <= :dateFin')
                ->setParameter('dateFin', $dateFin);
        }

        $this->appliquerCloisonnementSql($qb, $perimetre, 'c');

        if (null !== $limite) {
            $qb->setMaxResults($limite);
        }

        if (null !== $offset) {
            $qb->setFirstResult($offset);
        }

        /** @var list<Commande> $commandes */
        $commandes = $qb->getQuery()->getResult();

        return array_values($commandes);
    }

    /**
     * Nombre total de commandes visibles par le périmètre, MÊME filtre que
     * `listerToutesVisiblesPar()` (types, cloisonnement) — pagination
     * numérotée (`CommandeController::liste()`/`VenteDirecteController::liste()`/
     * `LivraisonSansBonCommandeController::liste()`).
     *
     * @param list<string> $typesInclus
     */
    public function compterVisiblesPar(
        PerimetreMagasin $perimetre,
        array $typesInclus = ['ALC', 'SBC'],
        ?\DateTimeImmutable $dateDebut = null,
        ?\DateTimeImmutable $dateFin = null,
    ): int {
        if (!$perimetre->estAdministrateur && [] === $perimetre->idsMagasinsVisibles) {
            return 0;
        }

        $qb = $this->createQueryBuilder('c')
            ->select('COUNT(DISTINCT c.idCommande)')
            ->andWhere('c.type IN (:types)')
            ->setParameter('types', $typesInclus);

        if (null !== $dateDebut) {
            $qb->andWhere('c.dateCommande >= :dateDebut')
                ->setParameter('dateDebut', $dateDebut);
        }

        if (null !== $dateFin) {
            $qb->andWhere('c.dateCommande <= :dateFin')
                ->setParameter('dateFin', $dateFin);
        }

        $this->appliquerCloisonnementSql($qb, $perimetre, 'c');

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * Fragment WHERE de cloisonnement partagé par `listerToutesVisiblesPar()`/
     * `compterVisiblesPar()`/`listerCandidatesEtatLivraisonVisiblesPar()`/
     * `compterCandidatesEtatLivraisonVisiblesPar()` — magasin d'en-tête OU
     * document `commun` avec au moins une ligne du périmètre (`EXISTS` sur
     * `LigneCde`/`Produit`). N'ajoute rien si administrateur (voit tout).
     */
    private function appliquerCloisonnementSql(
        \Doctrine\ORM\QueryBuilder $qb,
        PerimetreMagasin $perimetre,
        string $alias,
    ): void {
        if ($perimetre->estAdministrateur) {
            return;
        }

        $qb->andWhere(
            $qb->expr()->orX(
                sprintf('%s.idMagasin IN (:idsMagasinsVisibles)', $alias),
                $qb->expr()->andX(
                    sprintf('%s.commun = true', $alias),
                    sprintf(
                        'EXISTS ('
                            .'SELECT 1 FROM App\Domain\Entity\LigneCde lc '
                            .'JOIN lc.produit p '
                            .'WHERE lc.commande = %s AND p.magasin IN (:idsMagasinsVisibles)'
                            .')',
                        $alias,
                    ),
                ),
            ),
        )->setParameter('idsMagasinsVisibles', $perimetre->idsMagasinsVisibles);
    }

    /**
     * Sous-menus "Bons de commande" par état de livraison (Cas 1 `ALC`
     * uniquement — spec 2026-08-28-sous-menus-commandes-par-etat-livraison-design.md
     * §1). Charge TOUTES les commandes ALC candidates visibles (`type='ALC'`),
     * filtrées par date et cloisonnement SQL — SANS pagination ici.
     *
     * CORRECTIF (04/09/2026, demande du porteur de projet — pagination
     * numérotée) : l'état de livraison n'est PAS une colonne, c'est un
     * CALCUL (`EtatCommandeCalculateur::etatLivraison()`) — compter/paginer
     * PAR état exige donc de connaître l'état de TOUTES les candidates, pas
     * seulement d'une page bornée par `LIMIT`. Le calcul reste néanmoins
     * O(1) requêtes (`etatsLivraisonPour()`, batché), donc PAS de N+1
     * réintroduit — seul le nombre de lignes chargées/hydratées augmente
     * (accepté : volumes réalistes de commandes, pas de millions de lignes).
     * C'est l'APPELANT (`CommandeController::listeParEtat()`) qui calcule
     * l'état de chaque commande, filtre par `$etat`, compte le total et
     * découpe la page à afficher.
     *
     * @return list<Commande>
     */
    public function listerCandidatesEtatLivraisonVisiblesPar(
        PerimetreMagasin $perimetre,
        ?\DateTimeImmutable $dateDebut,
        ?\DateTimeImmutable $dateFin,
    ): array {
        if (!$perimetre->estAdministrateur && [] === $perimetre->idsMagasinsVisibles) {
            return [];
        }

        $qb = $this->createQueryBuilder('c')
            ->leftJoin('c.client', 'cl')
            ->addSelect('cl')
            ->andWhere('c.type = :type')
            ->setParameter('type', 'ALC')
            ->orderBy('c.dateCommande', 'DESC')
            ->addOrderBy('c.idCommande', 'DESC');

        if (null !== $dateDebut) {
            $qb->andWhere('c.dateCommande >= :dateDebut')
                ->setParameter('dateDebut', $dateDebut);
        }

        if (null !== $dateFin) {
            $qb->andWhere('c.dateCommande <= :dateFin')
                ->setParameter('dateFin', $dateFin);
        }

        $this->appliquerCloisonnementSql($qb, $perimetre, 'c');

        /** @var list<Commande> $commandes */
        $commandes = $qb->getQuery()->getResult();

        return array_values($commandes);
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

    /**
     * UC-M4-08 : recherche/consultation des documents de vente, filtres tous
     * optionnels — patron exact de `EntreeStockRepository::rechercherHistorique()`
     * (M3) pour la construction conditionnelle du `QueryBuilder`.
     *
     * Cloisonnement : PAS de filtre `IN` SQL sur `Commande.IDMagasin`, pour
     * la même raison que `listerNonSolderesVisiblesPar()`/
     * `listerEnAttenteDeRegularisationVisiblesPar()` ci-dessus — un document
     * `commun` doit rester visible en entier par les deux magasiniers
     * concernés, pas seulement celui du magasin de `Commande.IDMagasin`
     * (CLAUDE.md § Cloisonnement par magasin). Même stratégie reprise à
     * l'identique : retour anticipé `[]` si l'utilisateur non-admin n'a aucun
     * magasin visible, puis filtrage post-requête en PHP via `estVisiblePar()`
     * (déjà factorisée plus haut dans ce fichier) plutôt qu'une nouvelle
     * implémentation du même calcul.
     *
     * `$magasin` (filtre explicite optionnel choisi par l'utilisateur) reste
     * une comparaison scalaire directe sur `Commande.IDMagasin` — FK logique
     * (bigint, sans relation Doctrine réelle, Dictionnaire A.1), même patron
     * que `EntreeStock.IDMagasin`.
     *
     * `$numBonLivraisonOuFacture` : `Commande` ne porte aucune relation
     * inverse `OneToMany` vers `BonLivraison` (seul `BonLivraison.commande`,
     * `ManyToOne`, existe — cf. entités) : jointure DQL explicite
     * `BonLivraison::class WITH b.commande = c`, recherche sur
     * `NumBonLivraison` OU `NumFacture` avec le MÊME paramètre (un seul champ
     * de recherche libre côté écran, pas deux) — `->distinct()` évite les
     * doublons de `Commande` si plusieurs BL du même document matchent (cas
     * `NumFacture` partagé entre plusieurs BL, ou commande à BL multiples
     * Cas 1).
     *
     * Fix I-2 (revue finale whole-branch, sous-lot ⑤) — `$limite`/`$offset`
     * appliqués ICI, au niveau de la requête (`setMaxResults()`/
     * `setFirstResult()`), et non en tronquant le tableau PHP après coup :
     * `RechercheVenteController::liste()` exécute ensuite, PAR commande
     * retournée, plusieurs requêtes N+1 (état livraison) — limiter le
     * nombre de lignes chargées ici est ce qui borne réellement ce coût,
     * pas un simple `array_slice()` a posteriori qui laisserait le N+1
     * s'exécuter sur des milliers de lignes avant d'en jeter la plupart.
     *
     * LIMITE CONNUE : pour un utilisateur non-administrateur, la visibilité
     * des documents `commun` est réévaluée en PHP APRÈS la requête (boucle
     * `estVisiblePar()` plus bas) — un document `commun` peut donc être
     * écarté après coup, ce qui fait qu'une page peut légitimement renvoyer
     * MOINS de `$limite` lignes que demandé sans que ce soit la dernière
     * page. Alternative écartée : déplacer le cloisonnement `commun` en SQL
     * (jointure sur les lignes + produits) — changement plus large du
     * cloisonnement existant, hors périmètre de ce fix (qui ne doit AJOUTER
     * que de la pagination, pas réviser la stratégie de cloisonnement).
     * `$limite` est volontairement demandé en léger surplus par l'appelant
     * (`+1`) pour détecter l'existence d'une page suivante malgré cette
     * limite — voir `RechercheVenteController::liste()`.
     *
     * @return list<Commande>
     */
    public function rechercherDocumentsVente(
        ?Client $client,
        ?Magasin $magasin,
        ?\DateTimeImmutable $dateDebut,
        ?\DateTimeImmutable $dateFin,
        ?string $numeroBonCommande,
        ?string $numBonLivraisonOuFacture,
        ?PerimetreMagasin $perimetre = null,
        ?int $limite = null,
        ?int $offset = null,
    ): array {
        if (null !== $perimetre && !$perimetre->estAdministrateur && [] === $perimetre->idsMagasinsVisibles) {
            return [];
        }

        $qb = $this->createQueryBuilder('c')
            ->distinct()
            ->leftJoin('c.client', 'cl')
            ->addSelect('cl')
            ->orderBy('c.dateCommande', 'DESC')
            ->addOrderBy('c.idCommande', 'DESC');

        $this->appliquerFiltresRechercheVente($qb, $client, $magasin, $dateDebut, $dateFin, $numeroBonCommande, $numBonLivraisonOuFacture);

        if (null !== $perimetre) {
            $this->appliquerCloisonnementSql($qb, $perimetre, 'c');
        }

        if (null !== $limite) {
            $qb->setMaxResults($limite);
        }

        if (null !== $offset) {
            $qb->setFirstResult($offset);
        }

        /** @var list<Commande> */
        return $qb->getQuery()->getResult();
    }

    /**
     * Compte total de documents visibles pour les MÊMES filtres que
     * `rechercherDocumentsVente()` (nécessaire pour une pagination
     * numérotée précise — CORRECTIF 08/09/2026, demande du porteur de
     * projet : l'ancien mécanisme "limite+1" ne permettait qu'un
     * précédent/suivant, pas un nombre total de pages). Cloisonnement
     * appliqué en SQL (`appliquerCloisonnementSql()`), pas en PHP après
     * coup, pour que ce COUNT() reste exact.
     */
    public function compterDocumentsVente(
        ?Client $client,
        ?Magasin $magasin,
        ?\DateTimeImmutable $dateDebut,
        ?\DateTimeImmutable $dateFin,
        ?string $numeroBonCommande,
        ?string $numBonLivraisonOuFacture,
        ?PerimetreMagasin $perimetre = null,
    ): int {
        if (null !== $perimetre && !$perimetre->estAdministrateur && [] === $perimetre->idsMagasinsVisibles) {
            return 0;
        }

        $qb = $this->createQueryBuilder('c')
            ->select('COUNT(DISTINCT c.idCommande)');

        $this->appliquerFiltresRechercheVente($qb, $client, $magasin, $dateDebut, $dateFin, $numeroBonCommande, $numBonLivraisonOuFacture);

        if (null !== $perimetre) {
            $this->appliquerCloisonnementSql($qb, $perimetre, 'c');
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * Fragment de filtres partagé par `rechercherDocumentsVente()` et
     * `compterDocumentsVente()` — les deux DOIVENT appliquer exactement les
     * mêmes critères, sous peine d'un total de pages incohérent avec les
     * lignes réellement affichées.
     */
    private function appliquerFiltresRechercheVente(
        \Doctrine\ORM\QueryBuilder $qb,
        ?Client $client,
        ?Magasin $magasin,
        ?\DateTimeImmutable $dateDebut,
        ?\DateTimeImmutable $dateFin,
        ?string $numeroBonCommande,
        ?string $numBonLivraisonOuFacture,
    ): void {
        if (null !== $client) {
            $qb->andWhere('c.client = :client')
                ->setParameter('client', $client);
        }

        if (null !== $magasin) {
            $qb->andWhere('c.idMagasin = :idMagasin')
                ->setParameter('idMagasin', $magasin->getIdMagasin());
        }

        if (null !== $dateDebut) {
            $qb->andWhere('c.dateCommande >= :dateDebut')
                ->setParameter('dateDebut', $dateDebut);
        }

        if (null !== $dateFin) {
            $qb->andWhere('c.dateCommande <= :dateFin')
                ->setParameter('dateFin', $dateFin);
        }

        if (null !== $numeroBonCommande) {
            $qb->andWhere('c.numeroBonCommande = :numeroBonCommande')
                ->setParameter('numeroBonCommande', $numeroBonCommande);
        }

        if (null !== $numBonLivraisonOuFacture) {
            $qb->leftJoin(BonLivraison::class, 'b', 'WITH', 'b.commande = c')
                ->andWhere('b.numBonLivraison = :numBonLivraisonOuFacture OR b.numFacture = :numBonLivraisonOuFacture')
                ->setParameter('numBonLivraisonOuFacture', $numBonLivraisonOuFacture);
        }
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

    /**
     * Cas 1 (`ALC`) : nombre de commandes déjà enregistrées pour ce magasin
     * sur ce mois — alimente `GenerateurNumeroBonCommandeCas1` (séquence du
     * numéro auto-généré). Filtre sur `SaisiLe` (date réelle
     * d'enregistrement), PAS `DateCommande` (saisie utilisateur,
     * potentiellement antidatée) — même choix que `SaisiLe` utilisé partout
     * ailleurs pour l'horodatage technique (`InventaireRepository::compterPourMagasinEtAnnee()`
     * utilise le même champ sur `Inventaire`).
     */
    public function compterPourMagasinEtMois(string $idMagasin, int $annee, int $mois): int
    {
        $debut = new \DateTimeImmutable(sprintf('%d-%02d-01 00:00:00', $annee, $mois));
        $fin = $debut->modify('+1 month');

        return (int) $this->createQueryBuilder('c')
            ->select('COUNT(c.idCommande)')
            ->andWhere('c.idMagasin = :idMagasin')
            ->andWhere('c.saisiLe >= :debut')
            ->andWhere('c.saisiLe < :fin')
            ->setParameter('idMagasin', $idMagasin)
            ->setParameter('debut', $debut)
            ->setParameter('fin', $fin)
            ->getQuery()
            ->getSingleScalarResult();
    }
}
