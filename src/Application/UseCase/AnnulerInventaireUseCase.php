<?php

declare(strict_types=1);

namespace App\Application\UseCase;

use App\Domain\Entity\Inventaire;
use App\Domain\Exception\InventaireNonEnCoursException;
use App\Infrastructure\Audit\Action;
use App\Infrastructure\Audit\AuditTrail;
use Doctrine\ORM\EntityManagerInterface;

/**
 * UC-M6-04 — annulation d'un inventaire `EN_COURS` (docs/Lot2/05_SFD).
 *
 * Le plus simple des quatre use cases du module M6 : contrairement au
 * mécanisme de modification d'un BL validé (CLAUDE.md, « modification d'un
 * BL validé »), rien ici n'a jamais touché le stock — un inventaire
 * `EN_COURS` n'a par construction produit AUCUN mouvement (voir le docblock
 * de `SaisirComptageUseCase`) — il n'y a donc RIEN à compenser. Les lignes
 * sont CONSERVÉES (RG-INV-11), pas supprimées.
 *
 * Contrôle de permission fait par le contrôleur, jamais ici (CLAUDE.md règle
 * 3). L'`Inventaire` est résolu par le contrôleur AVANT d'appeler
 * `execute()` — même patron que les autres use cases du module.
 *
 * CLAUDE.md règle 4 : AUCUN appel à `GestionnaireStock` — invariant confirmé
 * par le brief Tâche 3 (« sans impact stock »).
 *
 * Transaction MANUELLE (`beginTransaction()`/`commit()`/`rollBack()`),
 * PLUTÔT que `EntityManagerInterface::wrapInTransaction()` — même patron et
 * même justification que `ValiderInventaireUseCase`/`SaisirComptageUseCase`/`CreerInventaireUseCase` :
 * `wrapInTransaction()` fermerait systématiquement l'EntityManager sur TOUTE
 * exception, y compris le refus métier ATTENDU RG-INV-10/11, alors que le
 * contrôleur doit pouvoir réafficher l'écran dans la MÊME requête après un
 * tel refus.
 */
final class AnnulerInventaireUseCase
{
    /** RG-REF-11 (UC-M2-05) : chaîne exacte, même constante que partout ailleurs dans le module M6. */
    private const STATUT_EN_COURS = 'EN_COURS';

    private const STATUT_ANNULE = 'ANNULE';

    /** CLAUDE.md règle 7 : toute écriture Symfony est signée SYMFONY. */
    private const APPLICATION = 'SYMFONY';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly AuditTrail $auditTrail,
    ) {
    }

    /**
     * @throws InventaireNonEnCoursException RG-INV-10/11, l'inventaire n'est
     *                                        plus `EN_COURS` (déjà `VALIDE`
     *                                        ou déjà `ANNULE`)
     */
    public function execute(Inventaire $inventaire, string $utilisateur): void
    {
        $connexion = $this->entityManager->getConnection();
        $connexion->beginTransaction();

        try {
            $this->executeCoeur($inventaire, $utilisateur);

            $connexion->commit();
        } catch (InventaireNonEnCoursException $exception) {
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
     * Cœur de l'annulation, SANS gestion de transaction — même patron que
     * les autres use cases du module.
     */
    public function executeCoeur(Inventaire $inventaire, string $utilisateur): void
    {
        $this->exigerUneTransactionOuverte();

        // RG-INV-10/11 : refus si l'inventaire n'est plus EN_COURS (déjà
        // VALIDE ou déjà ANNULE — même message pour les deux, décision déjà
        // actée en Tâche 1, cf. docblock d'InventaireNonEnCoursException),
        // AVANT toute écriture.
        if (self::STATUT_EN_COURS !== $inventaire->getStatut()) {
            throw InventaireNonEnCoursException::pour($inventaire);
        }

        $inventaire->setStatut(self::STATUT_ANNULE);

        $this->entityManager->flush();

        $this->journaliserAnnulation($inventaire, $utilisateur);
    }

    private function exigerUneTransactionOuverte(): void
    {
        if (!$this->entityManager->getConnection()->isTransactionActive()) {
            throw new \LogicException('AnnulerInventaireUseCase::executeCoeur() doit être appelé depuis une transaction déjà ouverte.');
        }
    }

    private function journaliserAnnulation(Inventaire $inventaire, string $utilisateur): void
    {
        $entree = $this->auditTrail->construire(
            action: Action::ANNULATION,
            utilisateur: $utilisateur,
            application: self::APPLICATION,
            entite: 'Inventaire',
            idEntite: $inventaire->getIdInventaire(),
            numDocument: $inventaire->getNumInventaire(),
            idMagasin: $inventaire->getMagasin()?->getIdMagasin(),
            nouvellesValeurs: [
                'statut' => $inventaire->getStatut(),
            ],
        );

        $this->entityManager->persist($entree);
        $this->entityManager->flush();
    }
}
