<?php

declare(strict_types=1);

namespace App\Application\UseCase;

use App\Application\Command\RegulariserCommandeCommande;
use App\Domain\Entity\Commande;
use App\Domain\Exception\CommandeDejaRegulariseeException;
use App\Domain\Exception\NumeroBonCommandeDoublonException;
use App\Infrastructure\Audit\Action;
use App\Infrastructure\Audit\AuditTrail;
use App\Infrastructure\Legacy\IdentifiantLegacyTronque;
use App\Infrastructure\Repository\CommandeRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * UC-M4-04 — régularisation d'un bon de commande (Cas 2, `SBC`) : la
 * `Commande` auto-générée avec un numéro PROVISOIRE
 * (`BC-{date}-BL-{numBL}`, `EstRegularise=0`) reçoit le véritable numéro de
 * BC du client et la date de régularisation (SFD UC-M4-02/03).
 *
 * Aucune logique métier dans le contrôleur (CLAUDE.md règle 3) : la
 * résolution de la `Commande` par ID et le contrôle de cloisonnement
 * (`estVisiblePar()`) restent posés par le contrôleur AVANT d'appeler
 * `execute()` — même patron que `BonLivraisonController::preparer()` — la
 * `Commande` est donc reçue déjà chargée et déjà vérifiée ici, ce use case
 * ne refait aucun de ces deux contrôles.
 *
 * **Aucun appel à `GestionnaireStock`** (CLAUDE.md règle 4) : la
 * régularisation ne modifie ni ne lit `Stock`/`MouvementStock` — invariant
 * confirmé par la SFD (« Aucun impact stock, aucun mouvement »), à la
 * différence de la création/validation d'un document de vente.
 *
 * Transaction gérée MANUELLEMENT (`beginTransaction()`/`commit()`/
 * `rollBack()`), PAS via `EntityManagerInterface::wrapInTransaction()` —
 * même patron et même justification que `ValiderLivraisonSansBonCommandeUseCase`/
 * `ValiderVenteDirecteUseCase`/`CreerModifierClientUseCase` :
 * `wrapInTransaction()` fermerait l'EntityManager sur les refus métier
 * ATTENDUS (RG-VTE-09/10), alors que le contrôleur doit pouvoir réafficher
 * le formulaire dans la MÊME requête après un tel refus (RG-VTE-10) ou
 * afficher directement l'erreur (RG-VTE-09).
 */
final class RegulariserCommandeUseCase
{
    /** CLAUDE.md règle 7 : toute écriture Symfony est signée SYMFONY. */
    private const APPLICATION = 'SYMFONY';

    /**
     * `Commande.SaisiPar`/`ModifiéPar` : VARCHAR(40)
     * (docs/Lot1/02_Dictionnaire_Donnees.md, confirmé par
     * `IdentifiantLegacyTronque`) — même longueur que `CreerCommandeUseCase`/
     * `ValiderLivraisonSansBonCommandeUseCase` pour cette même colonne.
     */
    private const IDENTIFIANT_LEGACY_LONGUEUR_MAX = 40;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly CommandeRepository $commandeRepository,
        private readonly AuditTrail $auditTrail,
    ) {
    }

    /**
     * @throws CommandeDejaRegulariseeException RG-VTE-09, AVANT toute
     *                                           écriture.
     * @throws NumeroBonCommandeDoublonException RG-VTE-10, tant que
     *                                            `$donnees->confirmerMalgreDoublon`
     *                                            n'est pas positionné.
     */
    public function execute(Commande $commande, RegulariserCommandeCommande $donnees, string $utilisateur): Commande
    {
        $connexion = $this->entityManager->getConnection();
        $connexion->beginTransaction();

        try {
            $resultat = $this->executeCoeur($commande, $donnees, $utilisateur);

            $connexion->commit();

            return $resultat;
        } catch (CommandeDejaRegulariseeException|NumeroBonCommandeDoublonException $exception) {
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
     * Cœur de la régularisation, SANS gestion de transaction — l'appelant
     * DOIT déjà avoir une transaction ouverte sur la même connexion (même
     * garde-fou que `ValiderLivraisonSansBonCommandeUseCase`/
     * `ValiderVenteDirecteUseCase`/`CreerCommandeUseCase`).
     */
    private function executeCoeur(Commande $commande, RegulariserCommandeCommande $donnees, string $utilisateur): Commande
    {
        $this->exigerUneTransactionOuverte();

        // RG-VTE-09 : un BC déjà régularisé ne peut pas l'être à nouveau —
        // contrôle bloquant, AVANT toute écriture.
        if (true === $commande->isEstRegularise()) {
            // Défense en profondeur : `DateDeRegularisation` est nullable en
            // base et le workflow Symfony pose toujours cette date de façon
            // cohérente avec `EstRegularise` — mais une donnée LEGACY (WinDev,
            // cohabitation CLAUDE.md) pourrait en théorie porter
            // `EstRegularise=1` avec `DateDeRegularisation` NULL. Fallback pour
            // éviter un TypeError non catché sur le paramètre non-nullable de
            // `dejaRegularisee()` — ce n'est pas un cas normal du workflow.
            throw CommandeDejaRegulariseeException::dejaRegularisee($commande->getDateDeRegularisation() ?? new \DateTimeImmutable());
        }

        // Fix Critical (revue whole-branch, sous-lot ③, finding C-1) :
        // défense en profondeur — le contrôleur (`RegularisationController::regulariser()`)
        // vérifie déjà `Commande::estEnAttenteDeRegularisation()` avant
        // d'appeler `execute()`, mais ce use case ne fait jamais une
        // confiance aveugle au contrôleur (même philosophie que
        // `exigerUneTransactionOuverte()` ci-dessous). Le contrôle
        // `isEstRegularise()` (RG-VTE-09) ci-dessus reste PREMIER et
        // INCHANGÉ pour continuer à produire son message métier dédié sur
        // son propre cas (BC déjà régularisé) ; celui-ci couvre les AUTRES
        // violations de la précondition « BC en attente » (SFD UC-M4-04,
        // RG-VTE-08) qu'`isEstRegularise()` seul ne détecte pas — typiquement
        // une commande Cas 1 (`ALC`), dont `EstRegularise` vaut aussi `false`
        // par défaut. Ne devrait jamais se produire en pratique (le
        // contrôleur bloque déjà en amont) — `\LogicException`, pas une
        // exception métier dédiée : c'est une violation d'invariant
        // programmatique, pas un refus métier attendu de l'utilisateur.
        if (!$commande->estEnAttenteDeRegularisation()) {
            throw new \LogicException(sprintf(
                'RegulariserCommandeUseCase::executeCoeur() : la commande #%s n\'est pas un BC en attente de régularisation (précondition RG-VTE-08/UC-M4-04 non satisfaite) — le contrôleur doit bloquer ce cas en amont.',
                (string) $commande->getIdCommande(),
            ));
        }

        // RG-VTE-10 : alerte NON bloquante — un numéro déjà utilisé par ce
        // MÊME client bloque la soumission tant que l'utilisateur n'a pas
        // coché la case de confirmation (patron RG-REF-07).
        if (!$donnees->confirmerMalgreDoublon) {
            $client = $commande->getClient();

            if (null !== $client && $this->commandeRepository->existeNumeroPourClient(
                $donnees->numeroBonCommande,
                $client,
                (string) $commande->getIdCommande(),
            )) {
                throw NumeroBonCommandeDoublonException::pour();
            }
        }

        // Capture AVANT mutation, pour l'audit (même patron I-2,
        // `CreerModifierClientUseCase::journaliser()`).
        $numeroBonCommandeAncien = $commande->getNumeroBonCommande();

        // DTO : `dateRegularisation` nullable — défaut à AUJOURD'HUI si
        // absent (décision actée dans le docblock de
        // `RegulariserCommandeCommande`, Tâche 1), JAMAIS un rejet pour date
        // manquante.
        $dateRegularisation = $donnees->dateRegularisation ?? new \DateTimeImmutable();

        $identifiantLegacy = IdentifiantLegacyTronque::pour($utilisateur, self::IDENTIFIANT_LEGACY_LONGUEUR_MAX);

        $commande->setNumeroBonCommande($donnees->numeroBonCommande);
        $commande->setDateDeRegularisation($dateRegularisation);
        $commande->setEstRegularise(true);
        $commande->setEstCompleted(true);
        $commande->setModifiePar($identifiantLegacy);
        $commande->setModifieLe(new \DateTimeImmutable());

        // Aucun appel à GestionnaireStock (CLAUDE.md règle 4) : aucun impact
        // stock, aucun mouvement — invariant confirmé par la SFD.

        $this->entityManager->flush();

        $this->journaliser($commande, $utilisateur, $numeroBonCommandeAncien, $dateRegularisation);

        return $commande;
    }

    private function exigerUneTransactionOuverte(): void
    {
        if (!$this->entityManager->getConnection()->isTransactionActive()) {
            throw new \LogicException('RegulariserCommandeUseCase::executeCoeur() doit être appelé depuis une transaction déjà ouverte.');
        }
    }

    private function journaliser(
        Commande $commande,
        string $utilisateur,
        ?string $numeroBonCommandeAncien,
        \DateTimeImmutable $dateRegularisation,
    ): void {
        $entree = $this->auditTrail->construire(
            action: Action::REGULARISATION,
            utilisateur: $utilisateur,
            application: self::APPLICATION,
            entite: 'Commande',
            idEntite: $commande->getIdCommande(),
            numDocument: $commande->getNumeroBonCommande(),
            idMagasin: $commande->getIdMagasin(),
            anciennesValeurs: [
                'numeroBonCommande' => $numeroBonCommandeAncien,
            ],
            nouvellesValeurs: [
                'numeroBonCommande' => $commande->getNumeroBonCommande(),
                'dateDeRegularisation' => $dateRegularisation->format('Y-m-d'),
            ],
        );

        $this->entityManager->persist($entree);
        $this->entityManager->flush();
    }
}
