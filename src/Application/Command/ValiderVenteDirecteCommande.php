<?php

declare(strict_types=1);

namespace App\Application\Command;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * DTO de saisie du formulaire UC-M4-02/03 (Cas 3 `VD` : vente directe — le
 * BL est saisi directement, le BC est auto-généré ET auto-régularisé dans
 * la même transaction, jamais présenté à la régularisation — CLAUDE.md
 * « Les trois workflows de vente »). Patron directement inspiré de
 * `ValiderBonLivraisonCommande` (sous-lot ①), adapté : ici il n'y a pas de
 * `idCommande` (aucun BC préexistant, à la différence du Cas 1), le BC
 * étant créé par le use case lui-même à partir de ce même DTO.
 *
 * `idClient` : SANS `Assert\NotBlank` — RG-VTE-01 (« Veuillez sélectionner
 * un client. ») est une règle métier avec message dédié
 * (`ClientObligatoireException::pourCommande()`), levée par le use case —
 * même décision que `CreerCommandeCommande::$idClient` (Tâche 1, brief).
 *
 * `commun` : nullable, même patron que `CreerCommandeCommande::$commun` —
 * aucune valeur par défaut PHP imposée au DTO, le use case décide (colonne
 * nullable en base, `Commande.commun`/`BonLivraison.commun`).
 *
 * `numBonLivraison` : FACULTATIF (CORRECTIF 04/09/2026 — contredit la
 * décision antérieure `Assert\NotBlank`, voir `ValiderBonLivraisonCommande`
 * pour le contexte complet). Si absent/vide, le use case génère un numéro
 * via `GenerateurNumeroBonLivraisonAuto` AVANT de l'encapsuler dans le
 * numéro de BC provisoire (`GenerateurNumeroBonCommandeAuto::genererDepuisBL()`)
 * — le format généré (`BL-{magasin}-VD-{année}-{mois}-{séquence}`) reste
 * largement sous la borne `NUM_BON_LIVRAISON_LONGUEUR_MAX` ci-dessous.
 * RG-VTE-22 (unicité) reste vérifiée dans les deux cas (saisi ou généré).
 *
 * `numBonLivraison` : `Assert\Length(max: self::NUM_BON_LIVRAISON_LONGUEUR_MAX)`
 * (fix I-2, revue finale whole-branch du sous-lot ②) — `BonLivraison.NumBonLivraison`
 * accepte jusqu'à VARCHAR(50) (Dictionnaire A.3) et ne portait ici AUCUNE
 * limite de longueur serveur (le `maxlength="50"` du template est
 * purement client). Or `GenerateurNumeroBonCommandeAuto::genererDepuisBL()`
 * encapsule ce numéro dans `BC-{d/m/Y}-BL-{numBonLivraison}` —
 * `Commande.NuméroBonCommande` est VARCHAR(50) (`src/Domain/Entity/Commande.php`),
 * DONC un `numBonLivraison` de 50 caractères déborderait la colonne cible
 * (exception 500 en sql_mode strict, troncature silencieuse sinon — ce qui
 * casserait la correspondance BC↔BL ET l'argument d'unicité documenté dans
 * le docblock du générateur, qui dérive l'unicité du BC de celle du
 * numBL). Le préfixe fixe `BC-` (3) + date `d/m/Y` (10) + `-BL-` (4) = 17
 * caractères ; `NUM_BON_LIVRAISON_LONGUEUR_MAX = 50 - 17 = 33` est donc la
 * borne MAXIMALE qui garantit que le numéro de BC généré ne dépasse JAMAIS
 * 50 caractères, quel que soit le numéro de BL saisi — PAS de troncature,
 * refus en amont à la place. Ce correctif se propage utilement au
 * sous-lot ③ (Cas 2/`SBC`) qui réutilisera le même générateur avec le même
 * gabarit de numéro.
 *
 * `lignes` : sans contrainte `Assert` — RG-VTE-01 (au moins une ligne) et
 * RG-VTE-02 (quantité par ligne) restent des règles métier levées par le
 * use case. Choix documenté (brief Tâche 1) entre
 * `LigneRequiseException::pourCommande()` et `::pourBonLivraison()` pour ce
 * cas hybride : **`pourBonLivraison()` retenue**. Justification : le SFD
 * (UC-M4-02/03, scénario nominal) décrit l'étape 1 comme « Client, date,
 * lignes LIVRÉES » — l'utilisateur saisit un bon de livraison, jamais un
 * bon de commande (le BC auto-généré n'a par construction aucune ligne
 * saisie par l'utilisateur ; ses lignes sont dérivées de celles du BL,
 * `GenerateurNumeroBonCommandeAuto` ne s'occupant que du numéro). Le
 * document dont "lignes" absentes casserait la validité fonctionnelle est
 * donc le BL, pas le BC — message « Un bon de livraison doit comporter au
 * moins une ligne. » plus juste que son équivalent BC ici.
 *
 * `numFacture` : `Assert\Length(max: 50)` (fix I-2, revue finale
 * whole-branch) — `BonLivraison.NumFacture` est `VARCHAR(50)`
 * (Dictionnaire A.3) et ne portait ici AUCUNE limite de longueur serveur ;
 * même patron que `numBonLivraison` sur ce point. Ce DTO n'a pas de
 * `numProforma` (champ absent du formulaire Cas 3, non applicable ici).
 */
final class ValiderVenteDirecteCommande
{
    /**
     * Fix I-2 : `50` (VARCHAR de `Commande.NuméroBonCommande`) moins `17`
     * (longueur fixe du gabarit `BC-{d/m/Y}-BL-` produit par
     * `GenerateurNumeroBonCommandeAuto::genererDepuisBL()`) — voir docblock
     * de la classe.
     */
    private const NUM_BON_LIVRAISON_LONGUEUR_MAX = 33;

    /**
     * @param list<LigneVenteDirecteCommande> $lignes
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
        #[Assert\NotBlank(message: 'Veuillez indiquer la date de livraison.')]
        public readonly ?\DateTimeImmutable $dateLivraison,
        public readonly array $lignes,
    ) {
    }
}
