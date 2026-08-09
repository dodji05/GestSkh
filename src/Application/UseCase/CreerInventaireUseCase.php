<?php

declare(strict_types=1);

namespace App\Application\UseCase;

use App\Application\Command\CreerInventaireCommande;
use App\Domain\Entity\Inventaire;
use App\Domain\Entity\LigneInventaire;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Exception\InventaireEnCoursException;
use App\Domain\Exception\MagasinObligatoireException;
use App\Domain\Exception\ProduitDejaDansInventaireException;
use App\Domain\Exception\ProduitMagasinIncompatibleException;
use App\Domain\Service\GenerateurNumeroInventaire;
use App\Infrastructure\Audit\Action;
use App\Infrastructure\Audit\AuditTrail;
use App\Infrastructure\Legacy\IdentifiantLegacyTronque;
use App\Infrastructure\Repository\InventaireRepository;
use App\Infrastructure\Repository\MagasinRepository;
use App\Infrastructure\Repository\ProduitRepository;
use App\Infrastructure\Repository\StockRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * UC-M6-01 — création d'un inventaire (docs/Lot2/05_SFD).
 * Patron EXACT de `SaisirEntreeStockUseCase` (M3) : transaction MANUELLE
 * (`beginTransaction()`/`commit()`/`rollBack()`+`clear()` sur exception
 * métier ATTENDUE, `close()` sur `\Throwable` inattendue), PLUTÔT que
 * `EntityManagerInterface::wrapInTransaction()` (même patron et même
 * justification que `SaisirEntreeStockUseCase::execute()` : `wrapInTransaction()`
 * ferme systématiquement l'EntityManager sur TOUTE exception, y compris les
 * refus métier ATTENDUS de ce use case, alors que le contrôleur doit pouvoir
 * réafficher le formulaire dans la MÊME requête après un tel refus) —
 * en-tête persisté PUIS lignes, audit `Action::CREATION` — voir le docblock
 * de `SaisirEntreeStockUseCase::execute()` pour la justification complète du
 * choix `clear()` vs `close()`.
 *
 * Contrôle de permission fait par le contrôleur, jamais ici (CLAUDE.md règle
 * 3 — même philosophie que tous les autres use cases du projet).
 *
 * CLAUDE.md règle 4 : AUCUN appel à `GestionnaireStock` — une création
 * d'inventaire ne mouvemente jamais le stock, elle se contente de LIRE
 * `Stock.QtéEnStock` (lecture simple, sans verrou — `StockRepository::trouverParProduit()`)
 * pour figer `QtéThéorique` au moment de l'ajout de chaque ligne. RG-INV-06
 * recalculera de toute façon cette quantité sous verrou à la validation
 * (Tâche 3, hors périmètre) : cette lecture-ci n'a donc pas besoin d'être
 * transactionnellement sûre.
 */
final class CreerInventaireUseCase
{
    /** CLAUDE.md règle 7 : toute écriture Symfony est signée SYMFONY. */
    private const APPLICATION = 'SYMFONY';

    /**
     * `Inventaire.SaisiPar` est VARCHAR(180) (Task 1, confirmé sur
     * l'entité) — DIFFÉRENT des 40/50 habituels des tables legacy
     * (`IdentifiantLegacyTronque`, docblock de la classe : les 4 tables
     * NOUVELLES du projet, dont `Inventaire`, sont alignées sur
     * `User.email`, VARCHAR(180), aucune troncature agressive nécessaire).
     * La troncature reste appliquée par défense en profondeur (identifiant
     * exotique dépassant 180 caractères), pas parce qu'elle est attendue en
     * pratique.
     */
    private const IDENTIFIANT_LEGACY_LONGUEUR_MAX = 180;

    /** RG-REF-11 (UC-M2-05, LigneInventaireRepository) : chaîne exacte. */
    private const STATUT_EN_COURS = 'EN_COURS';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MagasinRepository $magasinRepository,
        private readonly ProduitRepository $produitRepository,
        private readonly StockRepository $stockRepository,
        private readonly InventaireRepository $inventaireRepository,
        private readonly GenerateurNumeroInventaire $generateurNumeroInventaire,
        private readonly AuditTrail $auditTrail,
    ) {
    }

    /**
     * @throws MagasinObligatoireException         RG-INV-01, magasin manquant
     *                                              ou inconnu (message
     *                                              réutilisé de
     *                                              `pourEntreeStock()`, la
     *                                              matrice n'a pas de
     *                                              message dédié pour
     *                                              RG-INV-01 — voir docblock
     *                                              de `CreerInventaireCommande`)
     * @throws InventaireEnCoursException          RG-INV-02, un inventaire
     *                                              `EN_COURS` existe déjà
     *                                              pour ce magasin
     * @throws ProduitMagasinIncompatibleException RG-INV-04, produit hors du
     *                                              magasin de l'inventaire
     *                                              (mode sélection), ou
     *                                              `idProduit` inconnu
     *                                              (défense en profondeur,
     *                                              `produitIntrouvable()`)
     * @throws ProduitDejaDansInventaireException  RG-INV-03, `idProduit`
     *                                              soumis deux fois en mode
     *                                              sélection
     */
    public function execute(CreerInventaireCommande $commande, string $utilisateur): Inventaire
    {
        $connexion = $this->entityManager->getConnection();
        $connexion->beginTransaction();

        try {
            $inventaire = $this->executeCoeur($commande, $utilisateur);

            $connexion->commit();

            return $inventaire;
        } catch (
            MagasinObligatoireException|
            InventaireEnCoursException|
            ProduitMagasinIncompatibleException|
            ProduitDejaDansInventaireException $exception
        ) {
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
     * Cœur de la création, SANS gestion de transaction — l'appelant DOIT
     * déjà avoir une transaction ouverte sur la même connexion (même patron
     * que `SaisirEntreeStockUseCase::executeCoeur()`).
     */
    public function executeCoeur(CreerInventaireCommande $commande, string $utilisateur): Inventaire
    {
        $this->exigerUneTransactionOuverte();

        $magasin = $this->resoudreMagasinObligatoire($commande->idMagasin);

        // RG-INV-02 : un seul inventaire EN_COURS par magasin, AVANT toute
        // écriture. Le numéro de l'inventaire existant est relu séparément
        // (`existeEnCoursPour()` ne renvoie qu'un booléen, patron Task 1)
        // uniquement pour composer le message d'erreur.
        if ($this->inventaireRepository->existeEnCoursPour($magasin)) {
            throw InventaireEnCoursException::pour($magasin, $this->numeroInventaireEnCoursPour($magasin));
        }

        // Détermine la liste des produits à peupler : lignes vides/absentes
        // = tout le magasin ; lignes non vides = sélection explicite.
        // RG-INV-04 n'est vérifiée qu'en mode sélection : `trouverParMagasin()`
        // garantit déjà la cohérence magasin↔produit en mode « tout le
        // magasin », une vérification y serait redondante.
        $produits = [] === $commande->lignes
            ? $this->produitRepository->trouverParMagasin($magasin)
            : $this->resoudreProduitsSelectionnes($commande->lignes, $magasin);

        $maintenant = new \DateTimeImmutable();
        $numeroInventaire = $this->generateurNumeroInventaire->generer($magasin, $maintenant);

        $identifiantLegacy = IdentifiantLegacyTronque::pour(
            $utilisateur,
            self::IDENTIFIANT_LEGACY_LONGUEUR_MAX,
        );

        $inventaire = new Inventaire();
        $inventaire->setNumInventaire($numeroInventaire);
        $inventaire->setMagasin($magasin);
        $inventaire->setStatut(self::STATUT_EN_COURS);
        // Absence de `$commande->date` = aujourd'hui (décision documentée
        // ici, `DateInventaire` étant NOT NULL en base — pas de contrainte
        // fonctionnelle contraire dans la matrice pour imposer une saisie
        // obligatoire de cette date).
        $inventaire->setDateInventaire($commande->date ?? new \DateTimeImmutable($maintenant->format('Y-m-d')));
        $inventaire->setCommentaire($commande->commentaire);
        $inventaire->setSaisiPar($identifiantLegacy);
        $inventaire->setSaisiLe($maintenant);

        $this->entityManager->persist($inventaire);
        $this->entityManager->flush();

        foreach ($produits as $produit) {
            $ligne = new LigneInventaire();
            $ligne->setInventaire($inventaire);
            $ligne->setProduit($produit);
            // Champs figés au moment de la saisie, patron « champs figés »
            // (CLAUDE.md, « points d'attention du schéma legacy »), même
            // logique que `LigneEntreStock::setReference()/setLibelle()`.
            $ligne->setReference($produit->getReference());
            $ligne->setLibelle($produit->getLibelle());
            // Lecture SIMPLE, SANS verrou (brief Tâche 2) : `0` si aucune
            // ligne `Stock` n'existe encore pour ce produit — même
            // traitement du `null` que partout ailleurs dans le projet
            // (`StockRepository::trouverParProduit()` retourne `null` pour
            // un produit jamais mouvementé, ex. `GestionnaireStock` qui crée
            // la ligne à 0 avant verrou, RG-STK-14).
            $stock = $this->stockRepository->trouverParProduit($produit);
            $ligne->setQteTheorique($stock?->getQuantiteEnStock() ?? '0');

            $this->entityManager->persist($ligne);
        }

        $this->entityManager->flush();

        $this->journaliserCreation($inventaire, $utilisateur, $produits);

        return $inventaire;
    }

    private function exigerUneTransactionOuverte(): void
    {
        if (!$this->entityManager->getConnection()->isTransactionActive()) {
            throw new \LogicException('CreerInventaireUseCase::executeCoeur() doit être appelé depuis une transaction déjà ouverte.');
        }
    }

    private function resoudreMagasinObligatoire(?string $idMagasin): Magasin
    {
        if (null === $idMagasin || '' === $idMagasin) {
            throw MagasinObligatoireException::pourEntreeStock();
        }

        $magasin = $this->magasinRepository->find($idMagasin);

        if (!$magasin instanceof Magasin) {
            throw MagasinObligatoireException::pourEntreeStock();
        }

        return $magasin;
    }

    /**
     * @param list<\App\Application\Command\LigneInventaireCommande> $lignes
     *
     * @return list<Produit>
     */
    private function resoudreProduitsSelectionnes(array $lignes, Magasin $magasin): array
    {
        $produitsParId = [];

        foreach ($lignes as $ligne) {
            $produit = $this->produitRepository->find($ligne->idProduit);

            // RG-INV-04 : produit hors du magasin de l'inventaire, ou
            // idProduit inconnu (défense en profondeur — même traitement,
            // patron `SaisirEntreeStockUseCase::executeCoeur()` pour
            // RG-APP-05, "pas un silence" comme le demande le brief).
            if (!$produit instanceof Produit || $produit->getMagasin()?->getIdMagasin() !== $magasin->getIdMagasin()) {
                throw ProduitMagasinIncompatibleException::pour($magasin);
            }

            // RG-INV-03 : une sélection explicite pourrait en théorie
            // contenir deux fois le même idProduit si le formulaire est
            // soumis en double — défense contre CE cas précis (brief Tâche
            // 2), la duplication n'étant, par construction, pas possible en
            // mode « tout le magasin ». Vérifiée APRÈS RG-INV-04 : un
            // idProduit invalide doit produire son propre refus avant tout
            // contrôle d'unicité.
            if (isset($produitsParId[$ligne->idProduit])) {
                throw ProduitDejaDansInventaireException::pour($produit);
            }

            $produitsParId[$ligne->idProduit] = $produit;
        }

        return array_values($produitsParId);
    }

    /**
     * RG-INV-02 : relit le numéro de l'inventaire EN_COURS déjà existant
     * pour ce magasin, uniquement pour composer le message d'erreur
     * (`InventaireEnCoursException::pour()` l'exige). Pas de méthode dédiée
     * sur `InventaireRepository` (Tâche 1, fichier non modifiable) :
     * requête posée directement ici via l'EntityManager, même filtre exact
     * (`Statut = 'EN_COURS'`, RG-REF-11) que `existeEnCoursPour()`.
     */
    private function numeroInventaireEnCoursPour(Magasin $magasin): string
    {
        $inventaireEnCours = $this->entityManager->createQueryBuilder()
            ->select('i')
            ->from(Inventaire::class, 'i')
            ->andWhere('i.magasin = :magasin')
            ->andWhere('i.statut = :statut')
            ->setParameter('magasin', $magasin)
            ->setParameter('statut', self::STATUT_EN_COURS)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $inventaireEnCours instanceof Inventaire ? ($inventaireEnCours->getNumInventaire() ?? '?') : '?';
    }

    /**
     * @param list<Produit> $produits
     */
    private function journaliserCreation(Inventaire $inventaire, string $utilisateur, array $produits): void
    {
        $entree = $this->auditTrail->construire(
            action: Action::CREATION,
            utilisateur: $utilisateur,
            application: self::APPLICATION,
            entite: 'Inventaire',
            idEntite: $inventaire->getIdInventaire(),
            numDocument: $inventaire->getNumInventaire(),
            idMagasin: $inventaire->getMagasin()?->getIdMagasin(),
            nouvellesValeurs: [
                'statut' => $inventaire->getStatut(),
                'dateInventaire' => $inventaire->getDateInventaire()?->format('Y-m-d'),
                'nombreProduits' => \count($produits),
                'produits' => array_map(static fn (Produit $produit): ?string => $produit->getIdProduit(), $produits),
            ],
        );

        $this->entityManager->persist($entree);
        $this->entityManager->flush();
    }
}
