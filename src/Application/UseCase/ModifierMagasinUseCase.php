<?php

declare(strict_types=1);

namespace App\Application\UseCase;

use App\Application\Command\ModifierMagasinCommande;
use App\Domain\Entity\Magasin;
use App\Infrastructure\Audit\Action;
use App\Infrastructure\Audit\AuditTrail;
use App\Infrastructure\Repository\MagasinierRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * UC-M2-04 — modification d'un `Magasin` (nom, activation, rattachement d'un
 * magasinier). Contrôle de permission (`Permission::GERER_MAGASINS`, admin
 * seul depuis la correction de revue de la Tâche 5 du plan M1) fait par le
 * contrôleur, jamais ici (CLAUDE.md règle 3).
 *
 * `Magasin` N'IMPLÉMENTE PAS `Audited` (contrairement à `Magasinier`, voir
 * `ModifierMagasinierUseCase`) : ce use case journalise donc EXPLICITEMENT
 * via `AuditTrail::construire()`, comme tous les autres use cases de ce
 * module (`entite: 'Magasin'`, `Action::MODIFICATION`). Aucune donnée
 * `SaisiPar`/`ModifiéPar`/`ModifiéLe` à renseigner : ces colonnes n'existent
 * ni sur `Magasin` ni sur `Magasinier` (docs/Lot1/02_Dictionnaire_Donnees.md
 * §A.11/A.12), contrairement à `Client`/`Fournisseur`/`Produit`.
 */
final class ModifierMagasinUseCase
{
    /** CLAUDE.md règle 7 : toute écriture Symfony est signée SYMFONY. */
    private const APPLICATION = 'SYMFONY';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MagasinierRepository $magasinierRepository,
        private readonly AuditTrail $auditTrail,
    ) {
    }

    /**
     * @param Magasin $magasin fiche à modifier, déjà chargée par le
     *                         contrôleur (simple accès en lecture par
     *                         identifiant, pas une règle métier — pas de
     *                         création possible, décision #7 du plan M2).
     */
    public function execute(Magasin $magasin, ModifierMagasinCommande $commande, string $utilisateur): Magasin
    {
        return $this->entityManager->wrapInTransaction(
            function () use ($magasin, $commande, $utilisateur): Magasin {
                $magasinier = null;
                if (null !== $commande->idMagasinier) {
                    $magasinier = $this->magasinierRepository->find($commande->idMagasinier);
                }

                // Revue finale de branche M2 (finding Important I-2) :
                // capture AVANT toute mutation — sinon on capturerait déjà le
                // nouvel état. `ModifierMagasinUseCase` n'a pas de chemin
                // CREATION (décision #7 du plan M2) : l'« avant » existe
                // toujours ici.
                $anciennesValeurs = [
                    'nomMagasin' => $magasin->getNomMagasin(),
                    'estActive' => $magasin->isEstActive(),
                    'idMagasinier' => $magasin->getMagasinier()?->getIdMagasinier(),
                ];

                $magasin->setNomMagasin($commande->nomMagasin);
                $magasin->setEstActive($commande->estActive);
                $magasin->setMagasinier($magasinier);

                $this->entityManager->persist($magasin);
                $this->entityManager->flush();

                $entree = $this->auditTrail->construire(
                    action: Action::MODIFICATION,
                    utilisateur: $utilisateur,
                    application: self::APPLICATION,
                    entite: 'Magasin',
                    idEntite: $magasin->getIdMagasin(),
                    anciennesValeurs: $anciennesValeurs,
                    nouvellesValeurs: [
                        'nomMagasin' => $magasin->getNomMagasin(),
                        'estActive' => $magasin->isEstActive(),
                        'idMagasinier' => $magasin->getMagasinier()?->getIdMagasinier(),
                    ],
                );

                $this->entityManager->persist($entree);
                $this->entityManager->flush();

                return $magasin;
            },
        );
    }
}
