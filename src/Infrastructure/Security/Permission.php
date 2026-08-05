<?php

declare(strict_types=1);

namespace App\Infrastructure\Security;

/**
 * Permissions applicatives, une valeur par ligne pertinente de la matrice des
 * permissions (docs/Lot3/10_Securite.md §2). Vérifiées par `PermissionVoter`
 * via `isGranted()` — jamais de vérification de rôle ad hoc dans le code métier.
 */
enum Permission: string
{
    case CREER_MODIFIER_PRODUIT = 'CREER_MODIFIER_PRODUIT';
    case SUPPRIMER_PRODUIT = 'SUPPRIMER_PRODUIT';
    case GERER_TIERS = 'GERER_TIERS';
    case GERER_MAGASINS = 'GERER_MAGASINS';
    case SAISIR_ENTREE_STOCK = 'SAISIR_ENTREE_STOCK';
    case MODIFIER_ANNULER_ENTREE_STOCK = 'MODIFIER_ANNULER_ENTREE_STOCK';
    case CREER_COMMANDE = 'CREER_COMMANDE';
    case VENTE_DIRECTE = 'VENTE_DIRECTE';
    case LIVRAISON_SANS_BC = 'LIVRAISON_SANS_BC';
    case VALIDER_BL = 'VALIDER_BL';
    case REGULARISER_COMMANDE = 'REGULARISER_COMMANDE';
    case MODIFIER_BL = 'MODIFIER_BL';
    case ANNULER_BL = 'ANNULER_BL';
    case SUPPRIMER_COMMANDE_SANS_BL = 'SUPPRIMER_COMMANDE_SANS_BL';
    case CREER_COMPENSATION = 'CREER_COMPENSATION';
    case LANCER_CONTROLE_COHERENCE = 'LANCER_CONTROLE_COHERENCE';
    case CREER_SAISIR_INVENTAIRE = 'CREER_SAISIR_INVENTAIRE';
    case VALIDER_INVENTAIRE = 'VALIDER_INVENTAIRE';
    case ANNULER_INVENTAIRE = 'ANNULER_INVENTAIRE';
    case CONSULTER_AUDIT = 'CONSULTER_AUDIT';
    case EXPORTER_DONNEES = 'EXPORTER_DONNEES';
    case GERER_UTILISATEURS = 'GERER_UTILISATEURS';

    /**
     * UC-M2-05 : transfert d'un ou plusieurs produits entre magasins —
     * réservé à l'administrateur seul (décision #1 du plan M2 / question
     * ouverte n°1 de docs/00_REVISION_v2.1_Transfert_CodesBarres.md §4,
     * tranchée par le porteur de projet).
     */
    case TRANSFERER_PRODUIT = 'TRANSFERER_PRODUIT';
}
