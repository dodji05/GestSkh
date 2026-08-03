<?php

declare(strict_types=1);

namespace App\Domain\Service;

use App\Domain\Entity\Produit;

/**
 * Une ligne à écrire, passée à GestionnaireStock. Pure donnée : aucune
 * validation ici (elle a lieu dans GestionnaireStock, au moment où le verrou
 * est déjà posé — valider avant serait une fausse sécurité en environnement
 * concurrent).
 */
final class DemandeMouvement
{
    public function __construct(
        public readonly Produit $produit,
        public readonly string $sens,
        public readonly string $quantite,
        public readonly string $typeMouvement,
        public readonly string $origine,
        public readonly string $application,
        public readonly string $typeDocumentSource,
        public readonly ?string $idDocumentSource = null,
        public readonly ?string $idLigneDocumentSource = null,
        public readonly ?string $numDocumentSource = null,
        public readonly ?string $typeTiers = null,
        public readonly ?string $idTiers = null,
        public readonly ?string $nomTiers = null,
        public readonly ?string $commentaire = null,
        public readonly string $saisiPar = 'system',
    ) {
    }
}
