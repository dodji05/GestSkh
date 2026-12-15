<?php

declare(strict_types=1);

namespace App\Domain\Service;

use App\Domain\Entity\MouvementStock;
use App\Domain\Entity\Produit;
use App\Domain\Entity\Stock;
use App\Domain\Exception\CommentaireObligatoireException;
use App\Domain\Exception\QuantiteInvalideException;
use App\Domain\Exception\RegularisationSansEcartException;
use App\Domain\Exception\StockInsuffisantException;
use App\Infrastructure\Audit\Action;
use App\Infrastructure\Audit\AuditTrail;
use App\Infrastructure\Repository\StockRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Point de passage UNIQUE de toute variation de Stock/MouvementStock
 * (CLAUDE.md règle #4 ; Architecture métier §3 : "le composant le plus
 * critique du système"). Vérifié par
 * tests/Architecture/GestionnaireStockExclusivityTest.php (AR-03).
 *
 * Ne gère PAS sa propre transaction (CLAUDE.md règle #5 ; Architecture §6) :
 * appelé depuis le wrapInTransaction() du service applicatif appelant.
 */
final class GestionnaireStock
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly StockRepository $stockRepository,
        private readonly AuditTrail $auditTrail,
    ) {
    }

    /**
     * Enregistre un lot de mouvements. Les produits distincts du lot sont
     * verrouillés une seule fois chacun, triés par IDProduit, avant toute
     * écriture (RG-STK-08, anti-interblocage C-03) — jamais verrouillés dans
     * l'ordre d'arrivée des lignes.
     *
     * @param list<DemandeMouvement> $demandes
     * @return list<MouvementStock>
     */
    public function enregistrerMouvements(array $demandes): array
    {
        if ($demandes === []) {
            return [];
        }

        // Après la sortie à vide : un lot vide n'écrit rien et n'a donc besoin
        // d'aucune transaction.
        $this->exigerUneTransactionOuverte();

        // Contrôles de FORME, faits avant le moindre aller-retour en base : ils
        // ne dépendent d'aucun état concurrent (contrairement au contrôle de
        // stock suffisant, qui n'a de sens que sous verrou). Une demande mal
        // formée est rejetée sans avoir posé un seul verrou.
        foreach ($demandes as $demande) {
            $this->validerSens($demande->sens);
            $this->validerQuantite($demande->quantite);
        }

        $stocksParIdProduit = $this->verrouillerStocksTriesParProduit($demandes);

        $mouvements = [];
        foreach ($demandes as $demande) {
            $idProduit = $demande->produit->getIdProduit();
            $stock = $stocksParIdProduit[$idProduit];
            $stockAvant = $stock->getQuantiteEnStock() ?? '0';
            $stockApres = $this->calculerStockApres($stockAvant, $demande->sens, $demande->quantite);

            if ($demande->sens === 'S' && (int) $stockApres < 0) {
                throw StockInsuffisantException::pour($demande->produit, $stockAvant, $demande->quantite);
            }

            $mouvement = new MouvementStock(
                produit: $demande->produit,
                idMagasin: $this->idMagasinDuProduit($demande->produit),
                typeMouvement: $demande->typeMouvement,
                sens: $demande->sens,
                quantite: $demande->quantite,
                origine: $demande->origine,
                application: $demande->application,
                typeDocumentSource: $demande->typeDocumentSource,
                stockAvant: $stockAvant,
                stockApres: $stockApres,
                saisiPar: $demande->saisiPar,
                saisiLe: new \DateTimeImmutable(),
                idDocumentSource: $demande->idDocumentSource,
                idLigneDocumentSource: $demande->idLigneDocumentSource,
                numDocumentSource: $demande->numDocumentSource,
                typeTiers: $demande->typeTiers,
                idTiers: $demande->idTiers,
                nomTiers: $demande->nomTiers,
                commentaire: $demande->commentaire,
            );

            $this->entityManager->persist($mouvement);
            $stock->setQuantiteEnStock($stockApres);

            $mouvements[] = $mouvement;
            // Un même produit peut apparaître sur plusieurs lignes de ce lot :
            // la ligne suivante doit repartir du nouveau solde.
            $stocksParIdProduit[$idProduit] = $stock;
        }

        $this->entityManager->flush();

        foreach ($mouvements as $mouvement) {
            $this->journaliser($mouvement, Action::MOUVEMENT_STOCK);
        }

        return $mouvements;
    }

    public function enregistrerMouvement(DemandeMouvement $demande): MouvementStock
    {
        return $this->enregistrerMouvements([$demande])[0];
    }

    /**
     * RG-REF-05 : la création d'un produit crée sa ligne de stock à zéro.
     * Enveloppe fine sur StockRepository (déjà le seul chemin « créer à 0 »
     * du projet) — préserve CLAUDE.md règle #4 : aucun autre service
     * n'appelle StockRepository directement pour créer une ligne Stock.
     */
    public function initialiserStock(Produit $produit): Stock
    {
        return $this->stockRepository->trouverOuCreerEtVerrouillerPourProduit($produit);
    }

    /**
     * Supprime la ligne Stock du produit, si elle existe.
     *
     * Nécessaire à SupprimerProduitUseCase (RG-REF-06, UC-M2-02) :
     * `Stock.IDProduit` porte une contrainte FK réelle vers `Produit`
     * (`Stock_ibfk_1`, `ON DELETE NO ACTION` — vérifié en base, équivalent à
     * RESTRICT sous InnoDB). RG-REF-05 crée systématiquement la ligne Stock à
     * la création d'un produit : un produit créé par cette application a donc
     * TOUJOURS une ligne Stock, et sa suppression échouerait avec une erreur
     * SQL 1451 si cette ligne n'était pas retirée d'abord. RG-REF-06 ne porte
     * que sur les cinq tables de documents/mouvements (LigneCde, LigneBL,
     * LigneEntreStock, LigneInventaire, MouvementStock) — Stock n'entre pas
     * dans ce comptage, c'est une conséquence mécanique de la suppression,
     * pas une référence qui la bloquerait.
     *
     * CLAUDE.md règle 4 : Stock ne s'écrit (et donc ne se supprime) que par
     * GestionnaireStock — d'où cette méthode plutôt qu'un remove() direct
     * dans le use case appelant.
     */
    public function supprimerStockDuProduit(Produit $produit): void
    {
        $this->exigerUneTransactionOuverte();

        $stock = $this->stockRepository->trouverParProduit($produit);

        if (null !== $stock) {
            $this->entityManager->remove($stock);
            $this->entityManager->flush();
        }
    }

    /**
     * RG-STK-11 : correction d'un mouvement erroné par contre-passation.
     * Le mouvement d'origine n'est ni modifié ni supprimé.
     */
    public function creerCompensation(
        MouvementStock $mouvementErrone,
        string $commentaire,
        string $saisiPar,
        string $application,
    ): MouvementStock {
        $this->exigerUneTransactionOuverte();

        if (trim($commentaire) === '') {
            throw CommentaireObligatoireException::pourCompensation();
        }

        $sensInverse = $mouvementErrone->getSens() === 'E' ? 'S' : 'E';
        $produit = $mouvementErrone->getProduit();

        $stocksParIdProduit = $this->verrouillerStocksTriesParProduit([
            new DemandeMouvement(
                produit: $produit,
                sens: $sensInverse,
                quantite: $mouvementErrone->getQuantite(),
                typeMouvement: 'COMPENSATION',
                origine: 'MANUEL',
                application: $application,
                typeDocumentSource: $mouvementErrone->getTypeDocumentSource(),
                idDocumentSource: $mouvementErrone->getIdDocumentSource(),
                idLigneDocumentSource: $mouvementErrone->getIdLigneDocumentSource(),
                numDocumentSource: $mouvementErrone->getNumDocumentSource(),
                nomTiers: $mouvementErrone->getNomTiers(),
            ),
        ]);

        $stock = $stocksParIdProduit[$produit->getIdProduit()];
        $stockAvant = $stock->getQuantiteEnStock() ?? '0';
        $stockApres = $this->calculerStockApres($stockAvant, $sensInverse, $mouvementErrone->getQuantite());

        if ($sensInverse === 'S' && (int) $stockApres < 0) {
            throw StockInsuffisantException::pour($produit, $stockAvant, $mouvementErrone->getQuantite());
        }

        $compensation = new MouvementStock(
            produit: $produit,
            idMagasin: $this->idMagasinDuProduit($produit),
            typeMouvement: 'COMPENSATION',
            sens: $sensInverse,
            quantite: $mouvementErrone->getQuantite(),
            origine: 'MANUEL',
            application: $application,
            typeDocumentSource: $mouvementErrone->getTypeDocumentSource(),
            stockAvant: $stockAvant,
            stockApres: $stockApres,
            saisiPar: $saisiPar,
            saisiLe: new \DateTimeImmutable(),
            // La compensation reprend la RÉFÉRENCE DOCUMENTAIRE du mouvement
            // corrigé, et pas seulement son type. 14_Contrat §4 range
            // NumDocumentSource et NomTiers parmi les « champs à ne jamais
            // omettre » : NumDocumentSource est précisément ce qui survit à la
            // suppression du document (CLAUDE.md, modification d'un BL validé).
            // Une contre-passation qui annoncerait un type de document sans
            // numéro lisible serait illisible dans une reconstitution
            // d'historique (11_Matrice_Tracabilite).
            idDocumentSource: $mouvementErrone->getIdDocumentSource(),
            idLigneDocumentSource: $mouvementErrone->getIdLigneDocumentSource(),
            numDocumentSource: $mouvementErrone->getNumDocumentSource(),
            nomTiers: $mouvementErrone->getNomTiers(),
            mouvementCompense: $mouvementErrone,
            commentaire: $commentaire,
        );

        $this->entityManager->persist($compensation);
        $stock->setQuantiteEnStock($stockApres);
        $this->entityManager->flush();

        // AJUSTEMENT, et non MOUVEMENT_STOCK : une compensation est une
        // correction, elle se retrouve à ce titre dans la piste d'audit
        // (04_Specification §3.1 « AJUSTEMENT / COMPENSATION » ;
        // 11_Matrice_Tracabilite §"Compensation" ; SFD UC-M5-03).
        //
        // Le commentaire obligatoire de RG-STK-11 est repris en Motif : le
        // POURQUOI est l'une des réponses que la piste d'audit doit garantir
        // (04_Specification §3.1), et une interrogation de traçabilité porte
        // sur AuditLog — le laisser dans le seul MouvementStock.Commentaire
        // reviendrait à le rendre invisible là où on le cherche.
        $this->journaliser($compensation, Action::AJUSTEMENT, $commentaire);

        return $compensation;
    }

    /**
     * Régularisation manuelle du stock d'un produit (demande du porteur de
     * projet, 2026-12-15, réservée à `Permission::REGULARISER_STOCK` —
     * admin seul) : l'utilisateur saisit la NOUVELLE quantité en stock
     * (pas un écart), l'écart est calculé ici, jamais saisi. Même patron que
     * `creerCompensation()` (verrou, motif obligatoire, `Action::REGULARISATION`
     * en audit avec le motif en `Motif`) — mais sans mouvement d'origine à
     * contre-passer : c'est une correction directe du solde, pas la
     * réparation d'un mouvement erroné précis.
     *
     * `TypeMouvement='REGULARISATION_STOCK'` : seul moyen de distinguer ces
     * mouvements des mouvements ordinaires dans `MouvementStock` — c'est sur
     * cette valeur que l'écran d'historique (réservé au même rôle) filtre.
     */
    public function regulariserStock(
        Produit $produit,
        string $nouvelleQuantite,
        string $motif,
        string $saisiPar,
        string $application,
    ): MouvementStock {
        $this->exigerUneTransactionOuverte();

        if (trim($motif) === '') {
            throw CommentaireObligatoireException::pourRegularisationStock();
        }

        // RG-STK-05 : le stock ne peut jamais devenir négatif — vérifié sur
        // la NOUVELLE quantité directement (pas seulement sur `stockApres`
        // via `calculerStockApres()`, inutilisé ici puisque la nouvelle
        // quantité EST déjà le solde final, pas un delta à appliquer).
        if (!ctype_digit($nouvelleQuantite)) {
            throw QuantiteInvalideException::pourRegularisationStock();
        }

        // Un seul produit concerné : pas besoin du tri anti-interblocage de
        // `verrouillerStocksTriesParProduit()` (réservé aux lots de
        // plusieurs produits, RG-STK-08) — un verrou direct suffit.
        $stock = $this->stockRepository->trouverOuCreerEtVerrouillerPourProduit($produit);
        $stockAvant = $stock->getQuantiteEnStock() ?? '0';
        $ecart = (int) $nouvelleQuantite - (int) $stockAvant;

        if (0 === $ecart) {
            throw RegularisationSansEcartException::pour($produit);
        }

        $sens = $ecart > 0 ? 'E' : 'S';
        $quantite = (string) abs($ecart);

        $regularisation = new MouvementStock(
            produit: $produit,
            idMagasin: $this->idMagasinDuProduit($produit),
            typeMouvement: 'REGULARISATION_STOCK',
            sens: $sens,
            quantite: $quantite,
            origine: 'MANUEL',
            application: $application,
            typeDocumentSource: 'REGULARISATION_STOCK',
            stockAvant: $stockAvant,
            stockApres: $nouvelleQuantite,
            saisiPar: $saisiPar,
            saisiLe: new \DateTimeImmutable(),
            commentaire: $motif,
        );

        $this->entityManager->persist($regularisation);
        $stock->setQuantiteEnStock($nouvelleQuantite);
        $this->entityManager->flush();

        $this->journaliser($regularisation, Action::REGULARISATION, $motif);

        return $regularisation;
    }

    /**
     * @param list<DemandeMouvement> $demandes
     * @return array<string, \App\Domain\Entity\Stock> indexé par IDProduit
     */
    private function verrouillerStocksTriesParProduit(array $demandes): array
    {
        $produitsParId = [];
        foreach ($demandes as $demande) {
            $produitsParId[$demande->produit->getIdProduit()] = $demande->produit;
        }

        // RG-STK-08 / C-03 : ordre de verrouillage identique quel que soit
        // l'ordre d'arrivée des lignes — condition nécessaire et suffisante
        // pour qu'aucun interblocage ne soit possible entre deux transactions
        // concurrentes portant sur les mêmes produits.
        //
        // SORT_NUMERIC, et surtout pas SORT_STRING : IDProduit est un BIGINT.
        // Un tri lexicographique donnerait 10, 100, 2, 9 — un ordre total
        // déterministe, donc suffisant entre deux transactions Symfony, mais
        // DIFFÉRENT de celui de WinDev. Or le contrat d'interopérabilité
        // (14_Contrat_Interoperabilite_WinDev §3, étape 3) impose aux DEUX
        // applications « l'ordre croissant de IDProduit » : c'est un ordre
        // numérique, et il n'est anti-interblocage que s'il est le même des
        // deux côtés. Les deux applications écrivant sur la même base
        // (CLAUDE.md règle #7), deux ordres qui se croisent rouvriraient
        // exactement l'interblocage que cette étape existe pour supprimer.
        ksort($produitsParId, SORT_NUMERIC);

        $stocks = [];
        foreach ($produitsParId as $idProduit => $produit) {
            $stocks[$idProduit] = $this->stockRepository->trouverOuCreerEtVerrouillerPourProduit($produit);
        }

        return $stocks;
    }

    /**
     * Garde-fou de CLAUDE.md règle 5. Le docblock de cette classe dit depuis
     * toujours qu'elle est appelée depuis une transaction déjà ouverte ; rien
     * ne le vérifiait.
     *
     * L'oubli d'un wrapInTransaction() par un appelant à venir (M3, M4, M6) est
     * silencieux et dévastateur : DBAL est en autocommit par défaut, chaque
     * instruction serait donc validée séparément. Le SELECT … FOR UPDATE
     * relâcherait son verrou à la fin de sa propre instruction — c'est-à-dire
     * AVANT l'écriture qu'il protège — et le mouvement, la mise à jour du stock
     * et l'entrée d'audit se retrouveraient dans trois transactions distinctes,
     * dont deux peuvent survivre à l'échec de la troisième. Aucun test existant
     * ne l'aurait vu : ils ouvrent tous leur transaction.
     *
     * Ce garde-fou CONSTATE la transaction, il ne l'ouvre pas : la gestion
     * transactionnelle appartient au service applicatif appelant (Architecture
     * §6), et une transaction ouverte ici ne pourrait pas englober le document
     * dont ces mouvements sont la conséquence.
     */
    private function exigerUneTransactionOuverte(): void
    {
        if (!$this->entityManager->getConnection()->isTransactionActive()) {
            throw new \LogicException('GestionnaireStock doit être appelé depuis une transaction déjà ouverte (CLAUDE.md règle 5).');
        }
    }

    private function calculerStockApres(string $stockAvant, string $sens, string $quantite): string
    {
        $delta = $sens === 'E' ? (int) $quantite : -(int) $quantite;

        return (string) ((int) $stockAvant + $delta);
    }

    private function validerQuantite(string $quantite): void
    {
        if (!ctype_digit($quantite) || (int) $quantite <= 0) {
            throw QuantiteInvalideException::doitEtreStrictementPositive();
        }
    }

    /**
     * Volet « Sens ∈ {E, S} » de RG-STK-06. Doublait jusqu'ici la seule
     * contrainte SQL chk_mouvementstock_sens : le contrôle existait, mais ne se
     * déclenchait qu'au flush, sous la forme d'une erreur SQL illisible.
     *
     * Pas de QuantiteInvalideException ici (son message parle de quantité), ni
     * de nouveau message dans la matrice des règles : `Sens` n'est jamais saisi
     * par un utilisateur, il est déduit de l'action métier par le service
     * appelant. Un sens invalide est donc un défaut de programmation, pas une
     * faute de saisie — d'où l'InvalidArgumentException, qui s'adresse au
     * développeur appelant et non à l'opérateur.
     */
    private function validerSens(string $sens): void
    {
        if ($sens !== 'E' && $sens !== 'S') {
            throw new \InvalidArgumentException('Le sens doit être "E" ou "S".');
        }
    }

    private function idMagasinDuProduit(Produit $produit): string
    {
        $magasin = $produit->getMagasin();

        if ($magasin === null) {
            // RG-STK-12 : le magasin d'un mouvement est TOUJOURS celui du
            // produit. Anomalie de données, pas une situation à deviner.
            throw new \LogicException(sprintf(
                'Le produit %s n\'a pas de magasin : impossible de déterminer le magasin du mouvement (RG-STK-12).',
                $produit->getIdProduit() ?? '?',
            ));
        }

        return $magasin->getIdMagasin();
    }

    /**
     * $motif reste null pour un mouvement ordinaire : celui-ci n'a pas de
     * « pourquoi » propre, il est la conséquence d'une opération métier déjà
     * journalisée par ailleurs. Seule une CORRECTION porte une justification
     * (RG-STK-11) — inventer un motif pour les autres remplirait la colonne de
     * paraphrases sans valeur de traçabilité.
     */
    private function journaliser(MouvementStock $mouvement, Action $action, ?string $motif = null): void
    {
        $entree = $this->auditTrail->construire(
            action: $action,
            utilisateur: $mouvement->getSaisiPar(),
            application: $mouvement->getApplication(),
            entite: 'MouvementStock',
            idEntite: $mouvement->getIdMouvement(),
            numDocument: $mouvement->getNumDocumentSource(),
            idMagasin: $mouvement->getIdMagasin(),
            motif: $motif,
            nouvellesValeurs: [
                'typeMouvement' => $mouvement->getTypeMouvement(),
                'sens' => $mouvement->getSens(),
                'quantite' => $mouvement->getQuantite(),
                'stockAvant' => $mouvement->getStockAvant(),
                'stockApres' => $mouvement->getStockApres(),
            ],
        );

        $this->entityManager->persist($entree);
        $this->entityManager->flush();
    }
}
