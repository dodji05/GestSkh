<?php

declare(strict_types=1);

namespace App\Application\UseCase;

use App\Domain\Entity\Inventaire;
use App\Domain\Entity\LigneInventaire;
use App\Domain\Entity\Produit;
use App\Domain\Exception\CommentaireObligatoireException;
use App\Domain\Exception\InventaireNonEnCoursException;
use App\Domain\Service\DemandeMouvement;
use App\Domain\Service\GestionnaireStock;
use App\Infrastructure\Audit\Action;
use App\Infrastructure\Audit\AuditTrail;
use App\Infrastructure\Legacy\IdentifiantLegacyTronque;
use App\Infrastructure\Repository\LigneInventaireRepository;
use App\Infrastructure\Repository\StockRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * UC-M6-03 — validation d'un inventaire `EN_COURS` (docs/Lot2/05_SFD).
 *
 * Le use case le plus délicat du module M6 : c'est ici, et seulement ici,
 * qu'un inventaire touche le stock (RG-INV-09) — toutes les tâches
 * précédentes (création, saisie du comptage) sont sans impact stock par
 * construction.
 *
 * Contrôle de permission fait par le contrôleur, jamais ici (CLAUDE.md règle
 * 3). L'`Inventaire` est résolu par le contrôleur AVANT d'appeler
 * `execute()` — même patron que `SaisirComptageUseCase`/`CreerInventaireUseCase`
 * (Tâches 1/2 de ce module).
 *
 * DÉCISION — lecture de `QtéEnStock` sous verrou, SANS passer par
 * `GestionnaireStock` (brief Tâche 3, ambiguïté signalée explicitement,
 * tranchée ici plutôt que bloquée) :
 * RG-INV-06 exige que l'écart soit calculé contre la quantité en stock
 * ACTUELLE, relue SOUS VERROU au moment de la validation — pas contre
 * `LigneInventaire.QtéThéorique`, qui est figée depuis la création
 * (Tâche 2) et peut être obsolète (ventes/réceptions survenues pendant que
 * l'inventaire était `EN_COURS`, le stock n'étant jamais gelé). Ce calcul
 * doit donc se faire AVANT tout appel à `GestionnaireStock::enregistrerMouvements()`
 * (qui ne fait que constater le solde au moment où IL verrouille, pas avant),
 * et avant de savoir si un mouvement sera même nécessaire pour cette ligne
 * (RG-INV-07 peut encore tout refuser). `GestionnaireStock` n'expose aucune
 * méthode « lire sous verrou sans écrire » : ses deux méthodes publiques de
 * verrouillage (`initialiserStock()`, et `enregistrerMouvements()` en
 * interne) créent ou modifient toujours `Stock` en sortie.
 * `StockRepository::trouverOuCreerEtVerrouillerPourProduit()` est appelée
 * directement ici, EN LECTURE (aucun `setQuantiteEnStock()` n'est fait par ce
 * use case — la seule écriture sur `Stock` reste celle, interne, de
 * `GestionnaireStock::enregistrerMouvements()`, appelée juste après). Ce
 * n'est PAS une violation de CLAUDE.md règle 4 : `StockRepository` est déjà
 * le DÉLÉGUÉ nommément autorisé de `GestionnaireStock` pour ce verrouillage
 * (docblock de `trouverOuCreerEtVerrouillerPourProduit()`, et
 * `tests/Architecture/GestionnaireStockExclusivityTest.php::testAr03SeulGestionnaireStockEtSonDelegueEcriventQuantiteEnStock()`
 * l'autorise explicitement comme second fichier habilité à écrire
 * `Stock::QuantiteEnStock` — cette méthode PEUT créer une ligne `Stock` à 0
 * si le produit n'en a encore aucune, RG-STK-14, ce que ce test couvre déjà).
 * Verrouiller deux fois le même produit dans la même transaction (ici, puis
 * de nouveau à l'intérieur d'`enregistrerMouvements()`) est sans risque : une
 * transaction MySQL/InnoDB peut re-acquérir son propre verrou `FOR UPDATE`
 * sans jamais s'auto-bloquer.
 *
 * Patron « lecture seule complète avant toute écriture » de
 * `ModifierAnnulerBonLivraisonUseCase`/RG-APP-07 : la BOUCLE 1 verrouille
 * CHAQUE ligne comptée, calcule son écart, et vérifie RG-INV-07 sur TOUTES
 * les lignes — un refus sur la dernière ligne ne doit laisser AUCUNE écriture
 * métier (`LigneInventaire.Écart`, mouvements, statut de l'inventaire). Seule
 * la BOUCLE 2, une fois la BOUCLE 1 intégralement passée, écrit.
 *
 * CLAUDE.md règle 4 : `GestionnaireStock::enregistrerMouvements()` est
 * appelée UNE SEULE FOIS, avec TOUTES les demandes du lot (RG-INV-09) — le
 * tri/verrouillage par produit est géré en interne, ce use case n'a pas à
 * trier lui-même.
 *
 * Transaction MANUELLE (`beginTransaction()`/`commit()`/`rollBack()`),
 * PLUTÔT que `EntityManagerInterface::wrapInTransaction()` — même patron et
 * même justification que `SaisirComptageUseCase`/`CreerInventaireUseCase` :
 * `wrapInTransaction()` fermerait systématiquement l'EntityManager sur TOUTE
 * exception, y compris les refus métier ATTENDUS de ce use case (RG-INV-07/10),
 * alors que le contrôleur doit pouvoir réafficher le formulaire dans la MÊME
 * requête après un tel refus.
 */
final class ValiderInventaireUseCase
{
    /** RG-REF-11 (UC-M2-05) : chaîne exacte, même constante que partout ailleurs dans le module M6. */
    private const STATUT_EN_COURS = 'EN_COURS';

    private const STATUT_VALIDE = 'VALIDE';

    /** CLAUDE.md règle 7 : toute écriture Symfony est signée SYMFONY. */
    private const APPLICATION = 'SYMFONY';

    /**
     * Origine des mouvements d'ajustement d'inventaire — convention du projet
     * pour toute saisie déclenchée par un utilisateur (`MouvementStock.Origine` :
     * `MANUEL` · `AUTO` · `MIGRATION`), même constante que
     * `ModifierAnnulerBonLivraisonUseCase`.
     */
    private const ORIGINE_MOUVEMENT = 'MANUEL';

    /** `Inventaire.ValidePar` est VARCHAR(180) (même longueur que `SaisiPar`, Tâche 1/2). */
    private const IDENTIFIANT_LEGACY_LONGUEUR_MAX = 180;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly LigneInventaireRepository $ligneInventaireRepository,
        private readonly StockRepository $stockRepository,
        private readonly GestionnaireStock $gestionnaireStock,
        private readonly AuditTrail $auditTrail,
    ) {
    }

    /**
     * @throws InventaireNonEnCoursException  RG-INV-10, l'inventaire n'est
     *                                         plus `EN_COURS`
     * @throws CommentaireObligatoireException RG-INV-07, au moins une ligne
     *                                         en écart n'a pas de commentaire
     */
    public function execute(Inventaire $inventaire, string $utilisateur): void
    {
        $connexion = $this->entityManager->getConnection();
        $connexion->beginTransaction();

        try {
            $this->executeCoeur($inventaire, $utilisateur);

            $connexion->commit();
        } catch (InventaireNonEnCoursException|CommentaireObligatoireException $exception) {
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

    /**
     * Cœur de la validation, SANS gestion de transaction — même patron que
     * les autres use cases du module.
     */
    public function executeCoeur(Inventaire $inventaire, string $utilisateur): void
    {
        $this->exigerUneTransactionOuverte();

        // RG-INV-10 : refus si l'inventaire n'est plus EN_COURS, AVANT toute
        // lecture/écriture supplémentaire.
        if (self::STATUT_EN_COURS !== $inventaire->getStatut()) {
            throw InventaireNonEnCoursException::pour($inventaire);
        }

        $identifiantLegacy = IdentifiantLegacyTronque::pour(
            $utilisateur,
            self::IDENTIFIANT_LEGACY_LONGUEUR_MAX,
        );

        // RG-INV-08 : seules les lignes avec une QtéComptée non NULLE sont
        // traitées — les autres (produits jamais comptés) sont ignorées.
        $lignesComptees = array_values(array_filter(
            $this->ligneInventaireRepository->trouverParInventaire($inventaire),
            static fn (LigneInventaire $ligne): bool => null !== $ligne->getQteComptee(),
        ));

        // BOUCLE 1 — lecture seule (au sens métier : aucune écriture sur
        // LigneInventaire/Stock/MouvementStock) : verrouille chaque produit
        // compté, relit sa QtéEnStock ACTUELLE (RG-INV-06), calcule l'écart
        // et vérifie RG-INV-07. Un refus ICI, sur n'importe quelle ligne, ne
        // doit avoir produit AUCUNE écriture métier — voir le docblock de la
        // classe pour la justification du verrouillage direct via
        // StockRepository.
        $lignesTraitees = [];
        foreach ($lignesComptees as $ligne) {
            $produit = $this->produitDeLaLigne($ligne);

            $stock = $this->stockRepository->trouverOuCreerEtVerrouillerPourProduit($produit);
            $quantiteEnStockActuelle = (int) ($stock->getQuantiteEnStock() ?? '0');
            $quantiteComptee = (int) $ligne->getQteComptee();
            $ecart = $quantiteComptee - $quantiteEnStockActuelle;

            // RG-INV-07 : commentaire obligatoire dès que l'écart est non
            // nul — vide ou absent traités de façon identique (patron
            // `GestionnaireStock::creerCompensation()`, trim() plutôt
            // qu'une simple égalité stricte à null, une chaîne composée
            // uniquement d'espaces n'étant pas un commentaire exploitable).
            if (0 !== $ecart && '' === trim((string) $ligne->getCommentaire())) {
                throw CommentaireObligatoireException::pourEcartInventaire(
                    $ligne->getReference() ?? $produit->getReference() ?? '?',
                    \sprintf('%+d', $ecart),
                );
            }

            $lignesTraitees[] = [$ligne, $produit, $ecart, $quantiteEnStockActuelle];
        }

        // BOUCLE 2 — toutes les lignes ont passé RG-INV-07 : écrit
        // maintenant. `Écart` est mis à jour sur CHAQUE ligne comptée, y
        // compris celles à écart nul (trace), avant le flush. `QtéThéorique`
        // est réécrite avec la valeur relue sous verrou en BOUCLE 1 (T-1,
        // décision du porteur de projet) : docs/Lot1/02_Dictionnaire_Donnees.md
        // (« Écart = QtéComptée − QtéThéorique, calculé À LA VALIDATION ») et
        // docs/Lot1/03_Etats_Documents.md T32 (« la QtéThéorique est
        // recalculée au moment de la validation ») — sans cette réécriture,
        // QtéThéorique reste figée à sa valeur de création (Tâche 2) et
        // devient incohérente avec l'écart réellement calculé et appliqué.
        $demandes = [];
        foreach ($lignesTraitees as [$ligne, $produit, $ecart, $quantiteEnStockActuelle]) {
            /** @var LigneInventaire $ligne */
            /** @var Produit $produit */
            /** @var int $ecart */
            /** @var int $quantiteEnStockActuelle */
            $ligne->setEcart((string) $ecart);
            $ligne->setQteTheorique((string) $quantiteEnStockActuelle);

            if (0 === $ecart) {
                continue;
            }

            $demandes[] = new DemandeMouvement(
                produit: $produit,
                sens: $ecart > 0 ? 'E' : 'S',
                quantite: (string) abs($ecart),
                typeMouvement: 'AJUSTEMENT_INVENTAIRE',
                origine: self::ORIGINE_MOUVEMENT,
                application: self::APPLICATION,
                typeDocumentSource: 'INVENTAIRE',
                idDocumentSource: $inventaire->getIdInventaire(),
                idLigneDocumentSource: $ligne->getIdLigneInventaire(),
                numDocumentSource: $inventaire->getNumInventaire(),
                commentaire: $ligne->getCommentaire(),
                saisiPar: $identifiantLegacy,
            );
        }

        $this->entityManager->flush();

        // RG-INV-09 : UN SEUL appel groupé, avec TOUTES les demandes du lot
        // (CLAUDE.md règle 4) — verrouillage/tri par produit géré en interne.
        // `StockInsuffisantException` (levée en théorie par `GestionnaireStock`/
        // `StockRepository` sous-jacents) est INATTEIGNABLE ici par
        // construction : un écart négatif implique toujours
        // `stockApres = quantiteComptée ≥ 0`, jamais de passage sous zéro —
        // c'est pourquoi elle n'est pas interceptée spécifiquement ci-dessus
        // (`execute()` la laisse remonter via le `catch (\Throwable)` générique).
        $this->gestionnaireStock->enregistrerMouvements($demandes);

        $maintenant = new \DateTimeImmutable();
        $inventaire->setStatut(self::STATUT_VALIDE);
        $inventaire->setValidePar($identifiantLegacy);
        $inventaire->setValideLe($maintenant);

        $this->entityManager->flush();

        // Deux audits distincts, EN PLUS des Action::MOUVEMENT_STOCK
        // automatiques déjà déclenchés en interne par
        // GestionnaireStock::enregistrerMouvements() (brief Tâche 3).
        $this->journaliserValidation($inventaire, $utilisateur, $lignesTraitees);
        $this->journaliserValidationInventaire($inventaire, $utilisateur, $lignesTraitees);
    }

    private function exigerUneTransactionOuverte(): void
    {
        if (!$this->entityManager->getConnection()->isTransactionActive()) {
            throw new \LogicException('ValiderInventaireUseCase::executeCoeur() doit être appelé depuis une transaction déjà ouverte.');
        }
    }

    /**
     * `LigneInventaire.produit` est une FK réelle `nullable: false` : une
     * ligne persistée en base a TOUJOURS un produit. Même style défensif que
     * `ModifierAnnulerBonLivraisonUseCase::produitDeLaLigne()`.
     */
    private function produitDeLaLigne(LigneInventaire $ligne): Produit
    {
        $produit = $ligne->getProduit();

        if (!$produit instanceof Produit) {
            throw new \LogicException(sprintf(
                'La ligne d\'inventaire #%s n\'a pas de produit associé : anomalie de données.',
                $ligne->getIdLigneInventaire() ?? '?',
            ));
        }

        return $produit;
    }

    /**
     * Audit `Action::VALIDATION` — en-tête de l'inventaire.
     *
     * @param list<array{0: LigneInventaire, 1: Produit, 2: int, 3: int}> $lignesTraitees
     */
    private function journaliserValidation(Inventaire $inventaire, string $utilisateur, array $lignesTraitees): void
    {
        $entree = $this->auditTrail->construire(
            action: Action::VALIDATION,
            utilisateur: $utilisateur,
            application: self::APPLICATION,
            entite: 'Inventaire',
            idEntite: $inventaire->getIdInventaire(),
            numDocument: $inventaire->getNumInventaire(),
            idMagasin: $inventaire->getMagasin()?->getIdMagasin(),
            nouvellesValeurs: [
                'statut' => $inventaire->getStatut(),
                'validePar' => $inventaire->getValidePar(),
                'valideLe' => $inventaire->getValideLe()?->format(\DateTimeInterface::ATOM),
                'nombreLignesComptees' => \count($lignesTraitees),
            ],
        );

        $this->entityManager->persist($entree);
        $this->entityManager->flush();
    }

    /**
     * Audit `Action::INVENTAIRE_VALIDATION` — détail des écarts constatés,
     * DISTINCT de l'audit `VALIDATION` ci-dessus (brief Tâche 3, deux entrées
     * demandées).
     *
     * @param list<array{0: LigneInventaire, 1: Produit, 2: int, 3: int}> $lignesTraitees
     */
    private function journaliserValidationInventaire(Inventaire $inventaire, string $utilisateur, array $lignesTraitees): void
    {
        $entree = $this->auditTrail->construire(
            action: Action::INVENTAIRE_VALIDATION,
            utilisateur: $utilisateur,
            application: self::APPLICATION,
            entite: 'Inventaire',
            idEntite: $inventaire->getIdInventaire(),
            numDocument: $inventaire->getNumInventaire(),
            idMagasin: $inventaire->getMagasin()?->getIdMagasin(),
            nouvellesValeurs: [
                'ecarts' => array_map(
                    static fn (array $ligneTraitee): array => [
                        'idLigneInventaire' => $ligneTraitee[0]->getIdLigneInventaire(),
                        'idProduit' => $ligneTraitee[1]->getIdProduit(),
                        'ecart' => $ligneTraitee[2],
                    ],
                    $lignesTraitees,
                ),
            ],
        );

        $this->entityManager->persist($entree);
        $this->entityManager->flush();
    }
}
