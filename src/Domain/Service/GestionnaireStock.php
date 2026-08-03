<?php

declare(strict_types=1);

namespace App\Domain\Service;

use App\Domain\Entity\MouvementStock;
use App\Domain\Entity\Produit;
use App\Domain\Exception\CommentaireObligatoireException;
use App\Domain\Exception\QuantiteInvalideException;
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
     * RG-STK-11 : correction d'un mouvement erroné par contre-passation.
     * Le mouvement d'origine n'est ni modifié ni supprimé.
     */
    public function creerCompensation(
        MouvementStock $mouvementErrone,
        string $commentaire,
        string $saisiPar,
        string $application,
    ): MouvementStock {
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
        $this->journaliser($compensation, Action::AJUSTEMENT);

        return $compensation;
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

    private function journaliser(MouvementStock $mouvement, Action $action): void
    {
        $entree = $this->auditTrail->construire(
            action: $action,
            utilisateur: $mouvement->getSaisiPar(),
            application: $mouvement->getApplication(),
            entite: 'MouvementStock',
            idEntite: $mouvement->getIdMouvement(),
            numDocument: $mouvement->getNumDocumentSource(),
            idMagasin: $mouvement->getIdMagasin(),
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
