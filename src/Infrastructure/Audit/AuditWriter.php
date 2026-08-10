<?php

declare(strict_types=1);

namespace App\Infrastructure\Audit;

use App\Domain\Entity\AuditLog;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Écriture ponctuelle d'une entrée d'audit DÉJÀ CONSTRUITE
 * (`AuditTrail::construire()`), hors de toute transaction métier — même
 * patron que `SecurityAuditSubscriber` (étage 1 de l'audit,
 * persist()+flush() directs, PAS `wrapInTransaction()` réservé aux
 * opérations métier CLAUDE.md règle 5).
 *
 * Introduit pour `ImpressionController` (UC-M8-01) : `tests/Architecture/ArchitectureRulesTest.php`
 * (AR-01/AR-02, déjà présents dans la suite avant cette tâche) interdisent
 * strictement à TOUT contrôleur d'injecter `EntityManagerInterface` ou
 * d'appeler `->flush(`, y compris pour une écriture d'audit triviale sans
 * transaction métier — le brief de la Tâche 2 suggérait un `persist()`/
 * `flush()` directement dans le contrôleur, ce que ces règles interdisent.
 * Ce petit service, hors `src/Controller`, respecte les deux à la fois : le
 * contrôleur ne voit plus que ce type, jamais `EntityManagerInterface`.
 */
final class AuditWriter
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function enregistrer(AuditLog $entree): void
    {
        $this->entityManager->persist($entree);
        $this->entityManager->flush();
    }

    /**
     * Ronde de correction 1 (revue finale M8) : même patron/root cause que
     * `StockRepository::trouverEtatStockPourMagasins()` (ronde de correction
     * urgente Tâche 5, fix-round-1) — appliqué ici pour `ImpressionController`
     * plutôt que pour un repository, car ce contrôleur n'a précisément
     * qu'un seul point de contact autorisé avec l'`EntityManager` (cet
     * `AuditWriter`, AR-01/AR-02 lui interdisent d'injecter
     * `EntityManagerInterface`) : lui ajouter cette méthode évite de toucher
     * aux 4 repositories de documents (`CommandeRepository`,
     * `BonLivraisonRepository`, `EntreeStockRepository`,
     * `InventaireRepository`) pour un seul usage d'impression.
     *
     * Root cause identique : sous Doctrine ORM 3.6, une colonne `bigint`
     * mappée en PHP `string` peut voir son `originalEntityData` snapshoté en
     * PHP `int` à l'hydratation — `UnitOfWork::computeChangeSets()` compare
     * par référence stricte et planifie un `UPDATE` no-op au prochain
     * `flush()`. Chaque action d'`ImpressionController` charge un document
     * (et ses lignes) en lecture PUIS appelle `enregistrer()` ci-dessus dans
     * la MÊME requête : sans ce correctif, ce `flush()` d'audit émettait un
     * `UPDATE` no-op sur le document ET chacune de ses lignes — CLAUDE.md
     * règle 7 (cohabitation WinDev) : ces `UPDATE` posent des verrous de
     * ligne sur des tables exploitées en parallèle par WinDev, un simple
     * aperçu PDF pouvant ainsi bloquer une transaction WinDev en cours sur
     * le même document. `markReadOnly()` exclut l'entité du calcul de
     * changeset sans la détacher : elle reste utilisable normalement en
     * lecture par l'appelant (rendu du template PDF, déjà fait avant l'appel
     * à cette méthode dans le contrôleur).
     */
    public function markReadOnly(object $entite): void
    {
        $this->entityManager->getUnitOfWork()->markReadOnly($entite);
    }
}
