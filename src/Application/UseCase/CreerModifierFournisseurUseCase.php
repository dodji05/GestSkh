<?php

declare(strict_types=1);

namespace App\Application\UseCase;

use App\Application\Command\CreerModifierTiersCommande;
use App\Application\Result\CreerModifierTiersResultat;
use App\Domain\Entity\Fournisseur;
use App\Domain\Exception\SimilariteDetecteeException;
use App\Domain\Service\DetecteurSimilarite;
use App\Infrastructure\Audit\Action;
use App\Infrastructure\Audit\AuditTrail;
use App\Infrastructure\Legacy\IdentifiantLegacyTronque;
use App\Infrastructure\Repository\FournisseurRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * UC-M2-03 — création et modification d'un FOURNISSEUR. Contrôle de
 * permission (`Permission::GERER_TIERS`, déjà M1) fait par le contrôleur,
 * jamais ici (CLAUDE.md règle 3 — même philosophie que `CreerModifierClientUseCase`).
 *
 * Champ propre au `Fournisseur` (voir `Fournisseur`, M0) : `observations`
 * n'existe PAS sur `Client` — `CreerModifierTiersCommande` le porte quand
 * même (DTO partagé), ce use case est simplement celui des deux qui le lit.
 * `Fournisseur.NomFourniseur` : faute d'orthographe figée du dictionnaire
 * (CLAUDE.md « points d'attention »), jamais corrigée ici.
 */
final class CreerModifierFournisseurUseCase
{
    /** CLAUDE.md règle 7 : toute écriture Symfony est signée SYMFONY. */
    private const APPLICATION = 'SYMFONY';

    /**
     * Structure figée : `Fournisseur.SaisiPar`/`ModifiéPar` sont VARCHAR(40)
     * (docs/Lot1/02_Dictionnaire_Donnees.md) — voir `IdentifiantLegacyTronque`
     * pour la convention complète.
     */
    private const IDENTIFIANT_LEGACY_LONGUEUR_MAX = 40;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly FournisseurRepository $fournisseurRepository,
        private readonly DetecteurSimilarite $detecteurSimilarite,
        private readonly AuditTrail $auditTrail,
    ) {
    }

    /**
     * @param Fournisseur|null $fournisseurExistant `null` = création ; sinon
     *                                               la fiche à modifier,
     *                                               déjà chargée par le
     *                                               contrôleur.
     *
     * @throws SimilariteDetecteeException RG-REF-07, à la création seulement,
     *                                      tant que `$commande->confirmerMalgreSimilarite`
     *                                      n'est pas positionné.
     *
     * Revue finale de branche M2 (finding Critical C-1) : transaction gérée
     * MANUELLEMENT ici plutôt que via `EntityManagerInterface::wrapInTransaction()`
     * — même patron que `CreerModifierClientUseCase::execute()`, par
     * cohérence (cas latent de la même classe que C-1 sur
     * `TiersController::formulaireFournisseur()`).
     */
    public function execute(
        ?Fournisseur $fournisseurExistant,
        CreerModifierTiersCommande $commande,
        string $utilisateur,
    ): CreerModifierTiersResultat {
        $connexion = $this->entityManager->getConnection();
        $connexion->beginTransaction();

        try {
            $estCreation = null === $fournisseurExistant;
            $fournisseur = $fournisseurExistant ?? new Fournisseur();

            if ($estCreation) {
                $this->verifierSimilariteSaufConfirmation($commande);
            }

            $identifiantLegacy = IdentifiantLegacyTronque::pour(
                $utilisateur,
                self::IDENTIFIANT_LEGACY_LONGUEUR_MAX,
            );

            $anciennesValeurs = null;
            if (!$estCreation) {
                // Revue finale de branche M2 (finding Important I-2) :
                // capture AVANT toute mutation.
                $anciennesValeurs = [
                    'nomFournisseur' => $fournisseur->getNomFournisseur(),
                    'numeroIfu' => $fournisseur->getNumeroIfu(),
                    'telephone' => $fournisseur->getTelephone(),
                    'observations' => $fournisseur->getObservations(),
                ];
            }

            if ($estCreation) {
                $fournisseur->setSaisiPar($identifiantLegacy);
                $fournisseur->setSaisiLe(new \DateTimeImmutable());
            } else {
                $fournisseur->setModifiePar($identifiantLegacy);
                $fournisseur->setModifieLe(new \DateTimeImmutable());
            }

            $fournisseur->setNomFournisseur($commande->nom);
            $fournisseur->setNumeroIfu($commande->numeroIfu);
            $fournisseur->setTelephone($commande->telephone);
            $fournisseur->setObservations($commande->observations);

            $this->entityManager->persist($fournisseur);
            $this->entityManager->flush();

            $this->journaliser($fournisseur, $estCreation, $utilisateur, $anciennesValeurs);

            $connexion->commit();

            return new CreerModifierTiersResultat($fournisseur);
        } catch (SimilariteDetecteeException $exception) {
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

    private function verifierSimilariteSaufConfirmation(CreerModifierTiersCommande $commande): void
    {
        if ($commande->confirmerMalgreSimilarite) {
            return;
        }

        $nomSimilaire = $this->detecteurSimilarite->estSimilaire(
            $commande->nom,
            $this->fournisseurRepository->listerNoms(),
        );

        if (null !== $nomSimilaire) {
            throw SimilariteDetecteeException::pour($nomSimilaire);
        }
    }

    /**
     * @param array<string, mixed>|null $anciennesValeurs revue finale de
     *                                                     branche M2 (I-2) :
     *                                                     état AVANT
     *                                                     mutation ; `null` à
     *                                                     la création.
     */
    private function journaliser(Fournisseur $fournisseur, bool $estCreation, string $utilisateur, ?array $anciennesValeurs = null): void
    {
        $entree = $this->auditTrail->construire(
            action: $estCreation ? Action::CREATION : Action::MODIFICATION,
            utilisateur: $utilisateur,
            application: self::APPLICATION,
            entite: 'Fournisseur',
            idEntite: $fournisseur->getIdFournisseur(),
            anciennesValeurs: $anciennesValeurs,
            nouvellesValeurs: [
                'nomFournisseur' => $fournisseur->getNomFournisseur(),
                'numeroIfu' => $fournisseur->getNumeroIfu(),
                'telephone' => $fournisseur->getTelephone(),
                'observations' => $fournisseur->getObservations(),
            ],
        );

        $this->entityManager->persist($entree);
        $this->entityManager->flush();
    }
}
