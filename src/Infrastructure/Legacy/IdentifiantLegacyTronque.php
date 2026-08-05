<?php

declare(strict_types=1);

namespace App\Infrastructure\Legacy;

/**
 * Convention établie (revue Tâche 2, M2) pour TOUTE écriture Symfony dans une
 * colonne `SaisiPar`/`ModifiéPar`/`ModifiePar` **legacy** (les 15 tables
 * existantes, structure figée — CLAUDE.md règle 1), à travers TOUT le
 * projet, pas seulement `Produit`.
 *
 * CONSTAT (docs/Lot1/02_Dictionnaire_Donnees.md) : ces colonnes datent du
 * format WinDev (`NumAgent`, valeurs `'1'`…`'4'`, quelques caractères), pas
 * de l'identifiant utilisateur de la nouvelle application
 * (`User::getUserIdentifier()` = email, `VARCHAR(180)`, jusqu'à 180
 * caractères). Sans troncature, un email suffisamment long provoque une
 * VRAIE erreur SQL non interceptée (`SQLSTATE[22001]`, `1406 Data too long`)
 * — pas un refus de validation gracieux, une panne 500.
 *
 * DÉCISION DU PORTEUR DE PROJET (revue Tâche 2) : ces colonnes legacy
 * redeviennent ce qu'elles étaient à l'époque WinDev — une simple trace
 * courte, PAS la source de vérité de traçabilité. On les tronque plutôt que
 * de les laisser faire échouer l'écriture. `AuditLog.Utilisateur`
 * (`VARCHAR(180)`, table NOUVELLE, construite en M7) reste la référence
 * complète et n'est **JAMAIS** tronqué : c'est LUI l'audit de référence — la
 * traçabilité réelle ne dépend donc pas de ces colonnes legacy.
 *
 * AUCUNE LONGUEUR UNIVERSELLE : chaque appelant DOIT passer la longueur
 * réelle de SA colonne, vérifiée dans le dictionnaire — jamais une
 * constante `40` supposée valable partout. Relevé (docs/Lot1/02, confirmé
 * dans le dump SQL `docs/Lot3/skh_db_*.sql`) :
 *   - VARCHAR(40) : `Produit.SaisiPar`/`ModifiéPar`, `Commande.SaisiPar`/`ModifiéPar`,
 *     `EntréeStock.SaisiPar`, `Client.SaisiPar`/`ModifiéPar`,
 *     `Fournisseur.SaisiPar`/`ModifiéPar`, `Stock.SaisiPar`/`ModifiéPar`,
 *     `BonLivraison.SaisiPar`.
 *   - VARCHAR(50) : `BonLivraison.ModifiePar` — SEULE exception de longueur,
 *     ET faute d'orthographe figée (sans accent, CLAUDE.md « points
 *     d'attention »), à ne pas confondre avec les `ModifiéPar` accentués
 *     des autres tables.
 *
 * NE S'APPLIQUE PAS aux 4 tables NOUVELLES (`MouvementStock`, `AuditLog`,
 * `Inventaire`, `LigneInventaire`) : leurs colonnes `SaisiPar`/`Utilisateur`
 * sont déjà en `VARCHAR(180)`, alignées sur `User.email` — aucune
 * troncature n'y est nécessaire ni souhaitable.
 */
final class IdentifiantLegacyTronque
{
    public static function pour(string $identifiant, int $longueurMaximale): string
    {
        return mb_substr($identifiant, 0, $longueurMaximale);
    }

    private function __construct()
    {
        // Utilitaire statique pur : aucune instance n'a de sens.
    }
}
