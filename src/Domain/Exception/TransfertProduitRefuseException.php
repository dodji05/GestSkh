<?php

declare(strict_types=1);

namespace App\Domain\Exception;

use App\Domain\Entity\Produit;

/**
 * RG-REF-11 : transfert refusé si le magasin de destination est le magasin
 * actuel, ou si le produit figure dans un inventaire en cours.
 *
 * Revue de la Tâche 4 (UC-M2-05) : dans un lot de plusieurs produits,
 * l'utilisateur doit pouvoir identifier LEQUEL a bloqué le transfert — le
 * produit fautif est donc porté par l'exception via `$produit`, un paramètre
 * OPTIONNEL ajouté en dernière position de chaque méthode statique (ne casse
 * aucun appelant existant qui ne le fournirait pas). Le texte de
 * `getMessage()` reste EXACTEMENT celui de la matrice des règles (CLAUDE.md
 * règle 8) — le contexte produit est exposé À CÔTÉ (`getProduit()`), jamais
 * concaténé dans le message lui-même, pour ne pas altérer le texte de
 * référence mot pour mot.
 */
final class TransfertProduitRefuseException extends \DomainException
{
    private ?Produit $produit = null;

    /**
     * Aucun texte exact fourni par la matrice des règles pour ce cas précis
     * (seul le cas « inventaire en cours » en a un) — formulation alignée sur
     * le style des autres messages RG-REF de la même règle.
     */
    public static function versLeMemeMagasin(?Produit $produit = null): self
    {
        $exception = new self('Le produit est déjà rattaché à ce magasin.');
        $exception->produit = $produit;

        return $exception;
    }

    public static function produitEnInventaireEnCours(string $numeroInventaire, ?Produit $produit = null): self
    {
        $exception = new self(sprintf(
            'Le produit figure dans l\'inventaire %s en cours.',
            $numeroInventaire,
        ));
        $exception->produit = $produit;

        return $exception;
    }

    /**
     * Le produit fautif, quand l'appelant l'a fourni (`TransfererProduitsUseCase`
     * le fait systématiquement) — `null` sinon, pour ne pas casser un
     * appelant qui construirait cette exception sans contexte produit.
     */
    public function getProduit(): ?Produit
    {
        return $this->produit;
    }
}
