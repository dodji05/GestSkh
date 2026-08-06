<?php

declare(strict_types=1);

namespace App\Application\UseCase;

use App\Application\Command\ModifierMagasinierCommande;
use App\Domain\Entity\Magasinier;
use Doctrine\ORM\EntityManagerInterface;

/**
 * UC-M2-04 — modification d'un `Magasinier` (nom, prénom, téléphone, type,
 * activation). Contrôle de permission (`Permission::GERER_MAGASINS`, admin
 * seul) fait par le contrôleur, jamais ici (CLAUDE.md règle 3).
 *
 * `Magasinier implements Audited` DÉJÀ (`src/Domain/Entity/Magasinier.php`,
 * M0/M7) : l'étage 2 de l'audit (`AuditableEntityListener::onFlush`, M7)
 * journalise AUTOMATIQUEMENT toute MODIFICATION dès le `flush()` ci-dessous,
 * sans action de ce use case. Appeler `AuditTrail::construire()` ici en plus
 * produirait un DOUBLE audit (une entrée automatique de l'étage 2 + une
 * entrée manuelle pour le même changement) — c'est donc VOLONTAIREMENT
 * absent, symétrique à la décision M5 documentée sur `GestionnaireStock`
 * (« Stock n'implémente pas Audited pour éviter le doublon » — ici c'est
 * l'inverse : l'entité implémente `Audited`, donc c'est ce use case qui
 * s'efface).
 *
 * `wrapInTransaction()` reste obligatoire malgré l'absence d'écriture
 * d'audit explicite (AR-06, CLAUDE.md règle 5 — une opération métier reste
 * une transaction unique).
 */
final class ModifierMagasinierUseCase
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @param Magasinier $magasinier fiche à modifier, déjà chargée par le
     *                                contrôleur (simple accès en lecture par
     *                                identifiant, pas une règle métier — pas
     *                                de création possible, décision #7 du
     *                                plan M2).
     */
    public function execute(Magasinier $magasinier, ModifierMagasinierCommande $commande): Magasinier
    {
        return $this->entityManager->wrapInTransaction(
            function () use ($magasinier, $commande): Magasinier {
                $magasinier->setNom($commande->nom);
                $magasinier->setPrenom($commande->prenom);
                $magasinier->setTelephone($commande->telephone);
                $magasinier->setType($commande->type);
                $magasinier->setEstActive($commande->estActive);

                $this->entityManager->persist($magasinier);
                $this->entityManager->flush();

                return $magasinier;
            },
        );
    }
}
