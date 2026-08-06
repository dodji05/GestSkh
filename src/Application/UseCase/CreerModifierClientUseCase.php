<?php

declare(strict_types=1);

namespace App\Application\UseCase;

use App\Application\Command\CreerModifierTiersCommande;
use App\Application\Result\CreerModifierTiersResultat;
use App\Domain\Entity\Client;
use App\Domain\Exception\SimilariteDetecteeException;
use App\Domain\Service\DetecteurSimilarite;
use App\Infrastructure\Audit\Action;
use App\Infrastructure\Audit\AuditTrail;
use App\Infrastructure\Legacy\IdentifiantLegacyTronque;
use App\Infrastructure\Repository\ClientRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * UC-M2-03 — création et modification d'un CLIENT. Contrôle de permission
 * (`Permission::GERER_TIERS`, déjà M1) fait par le contrôleur, jamais ici
 * (CLAUDE.md règle 3 — même philosophie que `CreerModifierProduitUseCase`).
 *
 * Champs propres au `Client` (voir `Client`, M0) : `email` et `codeClient`
 * n'existent PAS sur `Fournisseur` — `CreerModifierTiersCommande` les porte
 * quand même (DTO partagé), ce use case est simplement celui des deux qui
 * les lit.
 */
final class CreerModifierClientUseCase
{
    /** CLAUDE.md règle 7 : toute écriture Symfony est signée SYMFONY. */
    private const APPLICATION = 'SYMFONY';

    /**
     * Structure figée : `Client.SaisiPar`/`ModifiéPar` sont VARCHAR(40)
     * (docs/Lot1/02_Dictionnaire_Donnees.md) — voir `IdentifiantLegacyTronque`
     * pour la convention complète.
     */
    private const IDENTIFIANT_LEGACY_LONGUEUR_MAX = 40;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ClientRepository $clientRepository,
        private readonly DetecteurSimilarite $detecteurSimilarite,
        private readonly AuditTrail $auditTrail,
    ) {
    }

    /**
     * @param Client|null $clientExistant `null` = création ; sinon la fiche
     *                                     à modifier, déjà chargée par le
     *                                     contrôleur (simple accès en
     *                                     lecture par identifiant, pas une
     *                                     règle métier).
     *
     * @throws SimilariteDetecteeException RG-REF-07, à la création seulement,
     *                                      tant que `$commande->confirmerMalgreSimilarite`
     *                                      n'est pas positionné.
     *
     * Revue finale de branche M2 (finding Critical C-1) : transaction gérée
     * MANUELLEMENT ici plutôt que via `EntityManagerInterface::wrapInTransaction()`
     * — même patron que `CreerModifierProduitUseCase::execute()`/
     * `TransfererProduitsUseCase::execute()` (par cohérence : `SimilariteDetecteeException`
     * levée sous `wrapInTransaction()` était rattrapée par
     * `TiersController::formulaireClient()` qui réaffiche le formulaire dans
     * la même requête — cas latent de la même classe que C-1, non déclenché
     * aujourd'hui uniquement parce qu'aucun autre appel EntityManager n'a
     * lieu après le catch dans ce chemin précis).
     */
    public function execute(
        ?Client $clientExistant,
        CreerModifierTiersCommande $commande,
        string $utilisateur,
    ): CreerModifierTiersResultat {
        $connexion = $this->entityManager->getConnection();
        $connexion->beginTransaction();

        try {
            $estCreation = null === $clientExistant;
            $client = $clientExistant ?? new Client();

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
                    'nom' => $client->getNom(),
                    'numeroIfu' => $client->getNumeroIfu(),
                    'telephone' => $client->getTelephone(),
                    'email' => $client->getEmail(),
                    'codeClient' => $client->getCodeClient(),
                ];
            }

            if ($estCreation) {
                $client->setSaisiPar($identifiantLegacy);
                $client->setSaisiLe(new \DateTimeImmutable());
            } else {
                $client->setModifiePar($identifiantLegacy);
                $client->setModifieLe(new \DateTimeImmutable());
            }

            $client->setNom($commande->nom);
            $client->setNumeroIfu($commande->numeroIfu);
            $client->setTelephone($commande->telephone);
            $client->setEmail($commande->email);
            $client->setCodeClient($commande->codeClient);

            $this->entityManager->persist($client);
            $this->entityManager->flush();

            $this->journaliser($client, $estCreation, $utilisateur, $anciennesValeurs);

            $connexion->commit();

            return new CreerModifierTiersResultat($client);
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
            $this->clientRepository->listerNoms(),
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
    private function journaliser(Client $client, bool $estCreation, string $utilisateur, ?array $anciennesValeurs = null): void
    {
        $entree = $this->auditTrail->construire(
            action: $estCreation ? Action::CREATION : Action::MODIFICATION,
            utilisateur: $utilisateur,
            application: self::APPLICATION,
            entite: 'Client',
            idEntite: $client->getIdClient(),
            anciennesValeurs: $anciennesValeurs,
            nouvellesValeurs: [
                'nom' => $client->getNom(),
                'numeroIfu' => $client->getNumeroIfu(),
                'telephone' => $client->getTelephone(),
                'email' => $client->getEmail(),
                'codeClient' => $client->getCodeClient(),
            ],
        );

        $this->entityManager->persist($entree);
        $this->entityManager->flush();
    }
}
