<?php

declare(strict_types=1);

namespace App\Application\Result;

use App\Domain\Entity\Produit;

/**
 * Une ligne proposée par `PreparerBonLivraisonUseCase` (UC-M4-01, étape 4) :
 * un produit de la commande dont il reste quelque chose à livrer
 * (RG-VTE-24, `restantALivrer = quantiteCommandee - quantiteLivree > 0`,
 * les couples déjà soldés sont exclus par le use case AVANT construction de
 * cette liste — ce DTO ne porte donc jamais une valeur ≤ 0).
 *
 * `reference`/`libelle` sont ceux du PRODUIT (pas ceux, potentiellement
 * périmés, dénormalisés sur `LigneCde.Référence`/`LigneCde.LibProd` au
 * moment de la commande) : même source que ce que la Tâche 4 devra recopier
 * sur `LigneBL.Référence`/`LigneBL.LibProd` à la validation — cohérent avec
 * `LigneCdeRepository::quantiteCommandeeParProduit()`/
 * `LigneBLRepository::quantiteLivreeParProduit()`, qui raisonnent tous les
 * deux sur le PRODUIT (`IDProduit`), jamais sur une référence dénormalisée.
 *
 * Répertoire `Application/Result`, pas `Application/UseCase` : objet de
 * valeur, pas un service — `ArchitectureRulesTest::testAr06…` exige
 * `wrapInTransaction()` dans CHAQUE fichier de `Application/UseCase`, ce
 * qu'un objet de valeur n'a pas (même raison que `LigneRecapitulatifTransfert`,
 * M2).
 */
final class LignePreparationBonLivraison
{
    public function __construct(
        public readonly Produit $produit,
        public readonly string $reference,
        public readonly string $libelle,
        public readonly int $quantiteCommandee,
        public readonly int $quantiteDejaLivree,
        public readonly int $restantALivrer,
    ) {
    }
}
