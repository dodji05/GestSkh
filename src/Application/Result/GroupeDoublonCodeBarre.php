<?php

declare(strict_types=1);

namespace App\Application\Result;

use App\Domain\Entity\Produit;

/**
 * UC-M2-06 : un groupe de produits qui PARTAGENT le même code-barre
 * (`Produit.codeBarreProduit`, doublon). `$produits` est trié du plus ANCIEN
 * au plus RÉCENT (`Produit.SaisiLe` croissant, `ProduitRepository::trouverGroupesCodeBarresEnDoublon()`) :
 * seul le DERNIER élément (`produitEligible()`) reçoit un nouveau code lors
 * du rattrapage — les autres conservent le code partagé TEL QUEL, y compris
 * entre eux si le groupe compte plus de deux produits (état transitoire
 * accepté par la doc : « seul le plus récent... reçoit un nouveau code »,
 * pas « tous sauf le plus ancien »).
 */
final class GroupeDoublonCodeBarre
{
    /**
     * @param list<Produit> $produits trié SaisiLe croissant, au moins 2 éléments
     */
    public function __construct(
        public readonly string $codeBarre,
        public readonly array $produits,
    ) {
    }

    /**
     * Le produit le plus récent du groupe (dernier de `$produits`) — seul
     * éligible à la régénération de son code-barre.
     */
    public function produitEligible(): Produit
    {
        return $this->produits[count($this->produits) - 1];
    }
}
