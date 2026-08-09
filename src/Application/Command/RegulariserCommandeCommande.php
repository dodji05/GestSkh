<?php

declare(strict_types=1);

namespace App\Application\Command;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * DTO de saisie du formulaire de régularisation (UC-M4-02/03, Cas 2 `SBC`,
 * Tâche 3 de ce sous-lot) : un BC en attente (`Esttraite=1, EstCompleted=0,
 * EstRegularise=0`, numéro provisoire `BC-{date}-BL-{numBL}`) reçoit le
 * véritable numéro de BC du client et la date de régularisation
 * (SFD UC-M4-02/03 : « Saisie du véritable numéro de bon de commande...
 * et de la date de régularisation »).
 *
 * `numeroBonCommande` : `Assert\NotBlank` — message RG-VTE-08 exact
 * (`docs/Lot2/07_Matrice_Regles_Metier.md`, CLAUDE.md règle 8) : « Le numéro
 * de bon de commande est obligatoire. » Contrainte de forme simple posée au
 * niveau du DTO ; RG-VTE-09 (déjà régularisé) et RG-VTE-10 (doublon) restent
 * des règles métier avec accès base, levées par le use case
 * (`CommandeDejaRegulariseeException`/`NumeroBonCommandeDoublonException`).
 * Pas de `Assert\Length` ici : la colonne cible (`Commande.NuméroBonCommande`,
 * VARCHAR(50)) reçoit directement la saisie utilisateur du numéro RÉEL de BC
 * du client, sans gabarit de préfixe/suffixe appliqué dessus (à la
 * différence de `numBonLivraison` dans `ValiderLivraisonSansBonCommandeCommande`,
 * qui lui EST inséré dans un gabarit avant stockage) — une borne de 50
 * suffirait de toute façon à couvrir toute valeur acceptée par la colonne,
 * Doctrine/le SGBD refuseraient un dépassement en sql_mode strict ; pas
 * ajoutée pour éviter une contrainte redondante non demandée par le brief.
 *
 * `dateRegularisation` : `?\DateTimeImmutable`, SANS contrainte `Assert`
 * rendant la saisie obligatoire — DÉCISION (la SFD ne tranche pas
 * explicitement entre saisie obligatoire et défaut applicatif, elle dit
 * seulement qu'elle est saisie) : le use case (Tâche 3, hors périmètre de
 * cette tâche de fondations) devra appliquer un défaut à AUJOURD'HUI si
 * `null`, plutôt que de rejeter la soumission. Justification : la
 * régularisation est un acte administratif quasi-toujours effectué le jour
 * même où le vrai numéro de BC est communiqué par le client (contrairement à
 * `DateCommande`/`DateLivraison` qui peuvent légitimement être antidatées) ;
 * imposer une saisie obligatoire ajouterait une friction UX non demandée par
 * la matrice des règles (RG-VTE-08/09/10 ne mentionnent aucun message
 * d'erreur pour une date manquante, contrairement à `numeroBonCommande` qui
 * en a un dédié) . Ce choix est documenté ici pour que la Tâche 3 l'applique
 * sans le retrancher.
 *
 * `confirmerMalgreDoublon` : RG-VTE-10, alerte NON bloquante (⚠️) — même
 * mécanisme que `CreerModifierTiersCommande::$confirmerMalgreSimilarite`
 * (M2, cf. docblock de `SimilariteDetecteeException`) : une première
 * soumission avec un doublon détecté lève `NumeroBonCommandeDoublonException`
 * et réaffiche le formulaire ; une seconde soumission avec cette case cochée
 * contourne le contrôle et enregistre normalement.
 */
final class RegulariserCommandeCommande
{
    public function __construct(
        #[Assert\NotBlank(message: 'Le numéro de bon de commande est obligatoire.')]
        public readonly string $numeroBonCommande,
        public readonly ?\DateTimeImmutable $dateRegularisation = null,
        public readonly bool $confirmerMalgreDoublon = false,
    ) {
    }
}
