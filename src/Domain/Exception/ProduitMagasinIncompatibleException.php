<?php

declare(strict_types=1);

namespace App\Domain\Exception;

use App\Domain\Entity\Magasin;

/**
 * RG-APP-05 : une ligne d'entrée de stock ne peut porter que sur un produit du
 * magasin de l'entrée — évite qu'un mouvement `LIVRAISON`/`APPROVISIONNEMENT`
 * (`MouvementStock.IDMagasin` vient toujours du produit, CLAUDE.md) ne parte
 * dans le mauvais magasin.
 */
final class ProduitMagasinIncompatibleException extends \DomainException
{
    /*
     * RG-INV-04 (M6) : « Ce produit appartient au magasin {X}. » — comparé
     * mot pour mot à la matrice des règles (docs/Lot2/07_Matrice_Regles_Metier.md),
     * ce texte est IDENTIQUE à celui déjà porté par `pour()` ci-dessous
     * (RG-APP-05), et DIFFÈRE de `pourVente()` (RG-VTE-04, qui ajoute
     * l'invite « Cochez "document commun"... », option qui n'existe pas
     * pour un inventaire — un inventaire porte sur un seul magasin, RG-INV-01).
     * CLAUDE.md règle 8 interdit de réutiliser SILENCIEUSEMENT un message
     * écrit pour un autre contexte s'il diffère — ici il ne diffère pas :
     * pas de nouvelle factory `pourInventaire()`, RG-INV-04 réutilise donc
     * `pour()` directement (M3, RG-APP-05), documenté ici pour que la
     * décision soit explicite plutôt que silencieuse.
     */
    public static function pour(Magasin $magasin): self
    {
        return new self(sprintf(
            'Ce produit appartient au magasin %s.',
            $magasin->getNomMagasin() ?? '?',
        ));
    }

    /**
     * RG-VTE-04 : un produit d'un magasin ne peut pas figurer sur un document
     * de vente d'un autre magasin, sauf document marqué « commun » (CLAUDE.md
     * § Cloisonnement par magasin) — message distinct de `pour()` (M3,
     * RG-APP-05) qui invite explicitement à cocher la case « document
     * commun », option qui n'existe pas côté entrée de stock.
     */
    public static function pourVente(Magasin $magasin): self
    {
        return new self(sprintf(
            'Ce produit appartient au magasin %s. Cochez "document commun" pour mélanger les magasins.',
            $magasin->getNomMagasin() ?? '?',
        ));
    }

    /**
     * UC-M4-01 (Tâche 2) : défense en profondeur pour un `idProduit`
     * inconnu (produit supprimé entre le chargement du formulaire et la
     * soumission, ou requête forgée) porté par la PREMIÈRE ligne du bon de
     * commande — celle qui détermine le magasin du document (décision
     * #1bis). `pourVente(Magasin $magasin)` ne convient pas ici : il n'y a,
     * par construction, encore AUCUN magasin déterminé à ce stade (c'est
     * précisément ce que la résolution de la première ligne échoue à
     * produire). Même famille de défaut que `pourVente()` (référence produit
     * incohérente sur le document) — regroupée dans la même classe
     * d'exception plutôt qu'une nouvelle, RG-VTE-04 n'ayant pas de message
     * dédié pour ce cas précis dans la matrice (CLAUDE.md règle 8 : signalé
     * plutôt qu'inventé silencieusement).
     */
    public static function produitIntrouvable(): self
    {
        return new self('Produit introuvable.');
    }
}
