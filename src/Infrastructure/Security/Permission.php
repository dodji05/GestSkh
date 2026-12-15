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
     * Régularisation manuelle du stock d'un produit (saisie d'une nouvelle
     * quantité, écart calculé et journalisé) — réservée à l'administrateur
     * (demande explicite du porteur de projet, 2026-12-15).
     */
    case REGULARISER_STOCK = 'REGULARISER_STOCK';

    /**
     * UC-M2-05 : transfert d'un ou plusieurs produits entre magasins —
     * ouverte à la secrétaire et à l'administrateur (docs/00_REVISION_v2.5_Permission_Transfert_Produit.md).
     * L'implémentation initiale avait retenu « admin seul » par défaut ; la
     * question ouverte n°1 de docs/00_REVISION_v2.1_Transfert_CodesBarres.md
     * §4 n'avait en réalité jamais été tranchée avant cette révision.
     */
    case TRANSFERER_PRODUIT = 'TRANSFERER_PRODUIT';

    /**
     * UC-M2-06 : rattrapage des codes-barres manquants ou en doublon —
     * aucune case existante de la matrice (docs/Lot3/10_Securite.md §2) ne
     * couvre cet écran précis. `CREER_MODIFIER_PRODUIT` (secrétaire + admin)
     * serait trop large : le SFD (docs/Lot2/05_SFD…md, UC-M2-06) dit
     * explicitement « Acteur : administrateur ». Reste admin seul —
     * non concernée par la révision de `TRANSFERER_PRODUIT` ci-dessus
     * (docs/00_REVISION_v2.5_Permission_Transfert_Produit.md §1).
     */
    case GENERER_CODES_BARRES = 'GENERER_CODES_BARRES';

    /**
     * UC-M3-03 : consultation de l'historique des approvisionnements — aucun
     * cas existant ne convient (`SAISIR_ENTREE_STOCK` et
     * `MODIFIER_ANNULER_ENTREE_STOCK` sont réservées secrétaire/admin depuis
     * docs/00_REVISION_v2.7_Retrait_Approvisionnement_Magasinier.md, alors
     * que la consultation reste ouverte aux trois rôles, docs/Lot3/10_Securite.md
     * §2, ligne « Consulter l'historique »). Même patron que
     * `GENERER_CODES_BARRES` ci-dessus (ajoutée sans case pré-existante).
     */
    case CONSULTER_HISTORIQUE_APPROVISIONNEMENTS = 'CONSULTER_HISTORIQUE_APPROVISIONNEMENTS';

    /**
     * UC-M4-08 : recherche/consultation des documents de vente (BC/BL/facture)
     * — écran de lecture seule, ouvert aux trois rôles au même titre que
     * `CONSULTER_HISTORIQUE_APPROVISIONNEMENTS` ci-dessus (docs/Lot3/10_Securite.md
     * §2, ligne « Consulter l'historique »). Même patron : aucun cas existant
     * ne convient (les permissions de vente existantes portent toutes sur de
     * l'écriture).
     */
    case CONSULTER_DOCUMENTS_VENTE = 'CONSULTER_DOCUMENTS_VENTE';
}
