<?php

declare(strict_types=1);

namespace App\Application\UseCase;

use App\Application\Command\SaisirComptageCommande;
use App\Domain\Entity\Inventaire;
use App\Domain\Entity\LigneInventaire;
use App\Domain\Exception\InventaireNonEnCoursException;
use App\Domain\Exception\QuantiteInvalideException;
use App\Infrastructure\Audit\Action;
use App\Infrastructure\Audit\AuditTrail;
use App\Infrastructure\Repository\LigneInventaireRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * UC-M6-02 — saisie du comptage d'un inventaire `EN_COURS` (docs/Lot2/05_SFD).
 *
 * Contrôle de permission fait par le contrôleur, jamais ici (CLAUDE.md règle
 * 3). L'`Inventaire` est résolu et son cloisonnement déjà vérifié par le
 * contrôleur AVANT d'appeler `execute()` — même patron que
 * `ValiderBonLivraisonUseCase::execute(Commande $commande, ...)` (M4) : évite
 * deux chemins de résolution divergents pour l'entité racine.
 *
 * CLAUDE.md règle 4 : AUCUN appel à `GestionnaireStock` — la saisie d'un
 * comptage ne mouvemente jamais le stock (le stock n'est pas gelé pendant un
 * inventaire, les ventes continuent normalement ; seule la VALIDATION,
 * RG-INV-06/09, Tâche 3, hors périmètre, génère des mouvements
 * `AJUSTEMENT`).
 *
 * Patron « lecture seule avant toute écriture » de
 * `ModifierAnnulerEntreeStockUseCase` (RG-APP-07) : RG-INV-10 puis RG-INV-05
 * sont vérifiées sur TOUTES les lignes soumises AVANT la moindre écriture —
 * un refus sur la dernière ligne ne doit pas laisser les premières
 * partiellement enregistrées.
 *
 * Transaction MANUELLE (`beginTransaction()`/`commit()`/`rollBack()`),
 * PLUTÔT que `EntityManagerInterface::wrapInTransaction()` — même patron et
 * même justification que `SaisirEntreeStockUseCase::execute()`, même si ce
 * use case est fonctionnellement « moins critique » que la validation
 * (brief Tâche 2) : la cohérence du patron dans tout le projet prime, et
 * `wrapInTransaction()` fermerait l'EntityManager sur un refus métier
 * ATTENDU (RG-INV-10/RG-INV-05), empêchant le contrôleur de réafficher le
 * formulaire dans la même requête.
 *
 * DÉCISION — audit `Action::MODIFICATION` ajouté (ronde de correction 1,
 * Tâche 2, décision explicite du porteur de projet, question posée
 * directement — pas d'interprétation) :
 * - La version initiale de ce use case n'auditait rien, au motif que la
 *   matrice des règles (docs/Lot2/07_Matrice_Regles_Metier.md, RG-INV-05 à
 *   RG-INV-12) ne mentionne aucune action d'audit pour la SAISIE de
 *   comptage elle-même. Le porteur de projet a tranché l'inverse : cette
 *   absence casserait l'invariant EMPIRIQUE du projet (tous les autres use
 *   cases écrivains journalisent), quand bien même la matrice ne l'impose
 *   pas explicitement pour ce cas précis.
 * - Un appel à `execute()` = un lot de lignes comptées = UNE entrée
 *   `Action::MODIFICATION`, pas un audit par ligne individuelle — même si
 *   un comptage reste un BROUILLON re-saisissable tant que l'inventaire est
 *   `EN_COURS` (RG-INV-08), chaque re-saisie produit sa propre entrée
 *   d'audit, patron `CreerInventaireUseCase::journaliserCreation()`.
 * - `LigneInventaire`/`Inventaire` N'IMPLÉMENTENT PAS `App\Domain\Entity\Audited`
 *   (Task 1, fichiers non modifiables par cette tâche) : le filet de
 *   sécurité `AuditableEntityListener` (étage 2, onFlush) ne les couvre
 *   toujours pas — c'est pourquoi cet audit est explicite (étage 1), comme
 *   pour `CreerInventaireUseCase`.
 */
final class SaisirComptageUseCase
{
    /** RG-REF-11 (UC-M2-05) : chaîne exacte, même constante que partout ailleurs dans le module M6. */
    private const STATUT_EN_COURS = 'EN_COURS';

    /** CLAUDE.md règle 7 : toute écriture Symfony est signée SYMFONY. */
    private const APPLICATION = 'SYMFONY';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly LigneInventaireRepository $ligneInventaireRepository,
        private readonly AuditTrail $auditTrail,
    ) {
    }

    /**
     * @throws InventaireNonEnCoursException RG-INV-10, l'inventaire n'est
     *                                        plus `EN_COURS`
     * @throws QuantiteInvalideException     RG-INV-05, au moins une ligne
     *                                        soumise porte une quantité
     *                                        strictement négative
     */
    public function execute(Inventaire $inventaire, SaisirComptageCommande $donnees, string $utilisateur): void
    {
        $connexion = $this->entityManager->getConnection();
        $connexion->beginTransaction();

        try {
            $this->executeCoeur($inventaire, $donnees, $utilisateur);

            $connexion->commit();
        } catch (InventaireNonEnCoursException|QuantiteInvalideException $exception) {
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
     * Cœur de la saisie, SANS gestion de transaction — même patron que
     * `SaisirEntreeStockUseCase::executeCoeur()`.
     */
    public function executeCoeur(Inventaire $inventaire, SaisirComptageCommande $donnees, string $utilisateur): void
    {
        $this->exigerUneTransactionOuverte();

        // RG-INV-10 : refus si l'inventaire n'est plus EN_COURS (VALIDE ou
        // ANNULE, même message pour les deux — décision déjà actée en Tâche
        // 1, cf. docblock d'`InventaireNonEnCoursException`), AVANT toute
        // écriture.
        if (self::STATUT_EN_COURS !== $inventaire->getStatut()) {
            throw InventaireNonEnCoursException::pour($inventaire);
        }

        // Résolution + RG-INV-05, sur TOUTES les lignes, AVANT toute
        // écriture (patron RG-APP-07) : un refus sur une ligne quelconque ne
        // doit laisser AUCUNE autre ligne partiellement enregistrée.
        $lignesAMettreAJour = [];

        foreach ($donnees->lignes as $ligneCommande) {
            $ligneInventaire = $this->resoudreLigneDeCetInventaire($inventaire, $ligneCommande->idLigneInventaire);

            // Une saisie non numérique (ex. "abc") doit être refusée
            // PROPREMENT ici, AVANT le cast : `(int) "abc" === 0` passerait
            // sinon à tort la validation RG-INV-05 (zéro est valide) et la
            // chaîne brute non numérique atteindrait la colonne `bigint`
            // (finding « fix round 1 »). Même message que la borne
            // négative : la matrice ne distingue pas les deux cas pour
            // RG-INV-05, `pourComptageInventaire()` est le seul message
            // disponible pour une quantité comptée invalide.
            if (!is_numeric($ligneCommande->quantiteComptee)) {
                throw QuantiteInvalideException::pourComptageInventaire();
            }

            $quantiteComptee = (int) $ligneCommande->quantiteComptee;

            if ($quantiteComptee < 0) {
                throw QuantiteInvalideException::pourComptageInventaire();
            }

            $lignesAMettreAJour[] = [$ligneInventaire, $quantiteComptee, $ligneCommande->commentaire];
        }

        foreach ($lignesAMettreAJour as [$ligneInventaire, $quantiteComptee, $commentaire]) {
            /** @var LigneInventaire $ligneInventaire */
            $ligneInventaire->setQteComptee((string) $quantiteComptee);
            $ligneInventaire->setCommentaire($commentaire);
        }

        $this->entityManager->flush();

        // CLAUDE.md règle 4 : AUCUN appel à GestionnaireStock — voir le
        // docblock de la classe.

        $this->journaliserComptage($inventaire, $utilisateur, $lignesAMettreAJour);
    }

    private function exigerUneTransactionOuverte(): void
    {
        if (!$this->entityManager->getConnection()->isTransactionActive()) {
            throw new \LogicException('SaisirComptageUseCase::executeCoeur() doit être appelé depuis une transaction déjà ouverte.');
        }
    }

    /**
     * Résout une `LigneInventaire` par son identifiant ET vérifie qu'elle
     * appartient bien à CET inventaire — défense en profondeur contre un
     * IDOR (identifiant d'une ligne d'un AUTRE inventaire soumis dans le
     * formulaire), même famille de contrôle que le `\LogicException` de
     * `RegulariserCommandeUseCase::executeCoeur()` : ce n'est pas un refus
     * métier attendu de l'utilisateur (aucune règle RG-INV ne le documente),
     * c'est une violation d'invariant programmatique — le contrôleur normal
     * ne peut pas produire ce cas, seul un formulaire trafiqué le peut.
     */
    private function resoudreLigneDeCetInventaire(Inventaire $inventaire, string $idLigneInventaire): LigneInventaire
    {
        $ligne = $this->ligneInventaireRepository->find($idLigneInventaire);

        if (!$ligne instanceof LigneInventaire) {
            throw new \LogicException(sprintf(
                'SaisirComptageUseCase::executeCoeur() : la ligne d\'inventaire #%s est introuvable.',
                $idLigneInventaire,
            ));
        }

        if ($ligne->getInventaire()?->getIdInventaire() !== $inventaire->getIdInventaire()) {
            throw new \LogicException(sprintf(
                'SaisirComptageUseCase::executeCoeur() : la ligne d\'inventaire #%s n\'appartient pas à l\'inventaire #%s.',
                $idLigneInventaire,
                (string) $inventaire->getIdInventaire(),
            ));
        }

        return $ligne;
    }

    /**
     * Audit `Action::MODIFICATION` — un appel à `execute()` (un lot de
     * lignes comptées) = UNE entrée d'audit, pas un audit par ligne
     * individuelle (décision porteur de projet, ronde de correction 1).
     * Même patron que `CreerInventaireUseCase::journaliserCreation()` :
     * appelée APRÈS le `flush()` métier, dans la même transaction manuelle
     * déjà ouverte.
     *
     * @param list<array{0: LigneInventaire, 1: int, 2: ?string}> $lignesComptees
     */
    private function journaliserComptage(Inventaire $inventaire, string $utilisateur, array $lignesComptees): void
    {
        $entree = $this->auditTrail->construire(
            action: Action::MODIFICATION,
            utilisateur: $utilisateur,
            application: self::APPLICATION,
            entite: 'Inventaire',
            idEntite: $inventaire->getIdInventaire(),
            numDocument: $inventaire->getNumInventaire(),
            idMagasin: $inventaire->getMagasin()?->getIdMagasin(),
            nouvellesValeurs: [
                'nombreLignesComptees' => \count($lignesComptees),
                'lignes' => array_map(
                    static fn (array $ligne): array => [
                        'idLigneInventaire' => $ligne[0]->getIdLigneInventaire(),
                        'qteComptee' => $ligne[1],
                    ],
                    $lignesComptees,
                ),
            ],
        );

        $this->entityManager->persist($entree);
        $this->entityManager->flush();
    }
}
