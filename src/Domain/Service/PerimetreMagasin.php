<?php

declare(strict_types=1);

namespace App\Domain\Service;

/**
 * DTO encapsulant le périmètre magasin d'un utilisateur : admin (tous les magasins)
 * ou limité à son magasin assigné (RG-MAG-01/02, CLAUDE.md § Cloisonnement par magasin).
 */
final class PerimetreMagasin
{
    /**
     * @param list<string> $idsMagasinsVisibles IDMagasin de tous les magasins visibles,
     *                                           vide si aucun (état transitoire, ne doit pas planter)
     */
    public function __construct(
        public readonly bool $estAdministrateur,
        public readonly array $idsMagasinsVisibles,
    ) {
    }

    /**
     * Détermine si l'utilisateur peut voir (consulter, modifier, supprimer) un magasin donné.
     */
    public function peutVoirMagasin(string $idMagasin): bool
    {
        return $this->estAdministrateur || in_array($idMagasin, $this->idsMagasinsVisibles, true);
    }
}
