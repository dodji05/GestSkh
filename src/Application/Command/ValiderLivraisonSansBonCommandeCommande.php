<?php

declare(strict_types=1);

namespace App\Application\Command;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * DTO de saisie du formulaire UC-M4-02/03 (Cas 2 `SBC` : livraison sans bon
 * de commande — le BL est saisi directement, le BC est auto-généré avec un
 * numéro PROVISOIRE (`BC-{date}-BL-{numBL}`), `EstRegularise=0`, et sera
 * présenté ultérieurement à la régularisation — CLAUDE.md « Les trois
 * workflows de vente »). Patron directement dupliqué de
 * `ValiderVenteDirecteCommande` (sous-lot ②, Cas 3 `VD`) : mêmes champs
 * (`idClient`, `commun`, `numBonLivraison`, `lignes`), même générateur de
 * numéro de BC (`GenerateurNumeroBonCommandeAuto::genererDepuisBL()`,
 * réutilisé tel quel — seul le use case décide ensuite de laisser
 * `EstRegularise=0` au lieu de l'auto-régulariser). Seule différence
 * fonctionnelle avec le Cas 3 : ce BC reste en attente de régularisation
 * (Tâche 3 de ce sous-lot), il n'est jamais auto-régularisé dans la même
 * transaction.
 *
 * `idClient` : SANS `Assert\NotBlank` — RG-VTE-01 (« Veuillez sélectionner
 * un client. ») est une règle métier avec message dédié
 * (`ClientObligatoireException::pourCommande()`), levée par le use case —
 * même décision que `ValiderVenteDirecteCommande::$idClient`.
 *
 * `commun` : nullable, même patron que `ValiderVenteDirecteCommande::$commun`
 * — aucune valeur par défaut PHP imposée au DTO, le use case décide.
 *
 * `numBonLivraison` : FACULTATIF (CORRECTIF 04/09/2026 — contredit la
 * décision antérieure `Assert\NotBlank`, voir `ValiderBonLivraisonCommande`
 * pour le contexte complet). Si absent/vide, le use case génère un numéro
 * via `GenerateurNumeroBonLivraisonAuto` (format `BL-{magasin}-SBC-{année}-{mois}-{séquence}`).
 *
 * `numBonLivraison` : `Assert\Length(max: self::NUM_BON_LIVRAISON_LONGUEUR_MAX)`
 * posée ICI DÈS LA CRÉATION de ce DTO — et non comme correctif après coup —
 * leçon directement tirée du fix I-2 du sous-lot ② (revue finale de
 * branche). Calcul revérifié sur ce sous-lot (ne pas supposer que la borne
 * du sous-lot ② tient toujours) : `Commande.NuméroBonCommande` est
 * `VARCHAR(50)` (`src/Domain/Entity/Commande.php`, inchangé), et
 * `GenerateurNumeroBonCommandeAuto::genererDepuisBL()` encapsule
 * `numBonLivraison` dans le même gabarit `BC-{d/m/Y}-BL-{numBonLivraison}`
 * pour les deux Cas (2 et 3) — le générateur ne distingue pas son appelant.
 * Le préfixe fixe `BC-` (3) + date `d/m/Y` (10) + `-BL-` (4) = 17
 * caractères ; `NUM_BON_LIVRAISON_LONGUEUR_MAX = 50 - 17 = 33` — borne
 * identique à celle du sous-lot ②, calcul indépendant qui aboutit à la
 * même valeur car la colonne cible et le gabarit n'ont pas changé. PAS de
 * troncature silencieuse : refus en amont si dépassement.
 *
 * `lignes` : sans contrainte `Assert` — RG-VTE-01 (au moins une ligne) et
 * RG-VTE-02 (quantité par ligne) restent des règles métier levées par le use
 * case, même décision que `ValiderVenteDirecteCommande::$lignes` — le
 * document dont l'absence de lignes casserait la validité fonctionnelle est
 * le BL saisi par l'utilisateur (`LigneRequiseException::pourBonLivraison()`),
 * pas le BC auto-généré.
 *
 * `numFacture`/`numProforma` : `Assert\Length(max: 50)` (fix I-2, revue
 * finale whole-branch) — `BonLivraison.NumFacture`/`NumProforma` sont
 * `VARCHAR(50)` (Dictionnaire A.3) et ne portaient ici AUCUNE limite de
 * longueur serveur ; même patron que `numBonLivraison` sur ce point.
 */
final class ValiderLivraisonSansBonCommandeCommande
{
    /**
     * `50` (VARCHAR de `Commande.NuméroBonCommande`) moins `17` (longueur
     * fixe du gabarit `BC-{d/m/Y}-BL-` produit par
     * `GenerateurNumeroBonCommandeAuto::genererDepuisBL()`) — voir docblock
     * de la classe. Valeur identique à `ValiderVenteDirecteCommande::NUM_BON_LIVRAISON_LONGUEUR_MAX`
     * (même gabarit, même colonne cible), recalculée indépendamment ici et
     * non copiée sans vérification.
     */
    private const NUM_BON_LIVRAISON_LONGUEUR_MAX = 33;

    /**
     * @param list<LigneLivraisonSansBonCommandeCommande> $lignes
     */
    public function __construct(
        public readonly ?string $idClient,
        public readonly ?bool $commun,
        #[Assert\Length(
            max: self::NUM_BON_LIVRAISON_LONGUEUR_MAX,
            maxMessage: 'Le numéro de bon de livraison ne peut pas dépasser {{ limit }} caractères.',
        )]
        public readonly ?string $numBonLivraison,
        #[Assert\Length(max: 50, maxMessage: 'Le numéro de facture ne peut pas dépasser {{ limit }} caractères.')]
        public readonly ?string $numFacture,
        #[Assert\Length(max: 50, maxMessage: 'Le numéro proforma ne peut pas dépasser {{ limit }} caractères.')]
        public readonly ?string $numProforma,
        #[Assert\NotBlank(message: 'Veuillez indiquer la date de livraison.')]
        public readonly ?\DateTimeImmutable $dateLivraison,
        public readonly array $lignes,
    ) {
    }
}
