<?php

declare(strict_types=1);

namespace App\Domain\Service;

use App\Infrastructure\Repository\ProduitRepository;

/**
 * RG-REF-12/13 : attribution d'un code-barre EAN-13 interne (préfixe '2')
 * GARANTI unique en base au moment de l'attribution.
 *
 * Factorisé à la Tâche 5 (UC-M2-06, rattrapage des codes-barres manquants ou
 * en doublon) : la boucle "génère depuis le prochain séquentiel, vérifie
 * l'unicité, réessaie sur collision" était dupliquée à l'identique entre
 * `CreerModifierProduitUseCase` (UC-M2-01) et le nouveau use case de
 * rattrapage — factorisation jugée justifiée ici (~30 lignes, algorithme
 * sensible RG-REF-12/13, pas une simple ligne répétée) plutôt que réécrite
 * une seconde fois.
 *
 * Dépend de `ProduitRepository` (Infrastructure) : même choix que
 * `GestionnaireStock` (Domain/Service) — ce répertoire n'est pas une couche
 * "pure" au sens strict, seules les ENTITÉS et les exceptions de domaine le
 * sont (cf. exclusions de `config/services.yaml`).
 */
final class AttributeurCodeBarreUnique
{
    /**
     * Même patron que `MigrerComptesLoginCommand::genererMotDePasseProvisoire()`
     * (M1) : une boucle courte suffit, un échec répété est le signe d'un bug
     * (ou d'une table Produit dans un état incohérent), pas un cas normal —
     * RG-REF-13 prévoit la collision comme un cas limite improbable (E1 de
     * UC-M2-01 et de UC-M2-06).
     */
    private const TENTATIVES_MAX = 5;

    public function __construct(
        private readonly ProduitRepository $produitRepository,
        private readonly GenerateurCodeBarreEan13 $generateurCodeBarre,
    ) {
    }

    /**
     * @throws \RuntimeException après TENTATIVES_MAX collisions consécutives
     *                           — cas limite improbable, pas une exception
     *                           métier ordinaire.
     */
    public function genererUnique(): string
    {
        $sequentiel = $this->prochainNumeroSequentiel();

        for ($tentative = 1; $tentative <= self::TENTATIVES_MAX; ++$tentative) {
            $code = $this->generateurCodeBarre->genererDepuisSequentiel($sequentiel);

            if (null === $this->produitRepository->rechercherParCodeBarre($code)) {
                return $code;
            }

            // RG-REF-13 : collision malgré la vérification préalable — on
            // régénère avec le numéro suivant, dans la même transaction que
            // l'appelant (aucune transaction ouverte ici).
            ++$sequentiel;
        }

        throw new \RuntimeException(sprintf(
            'Échec de génération d\'un code-barre unique après %d tentatives (RG-REF-13) — vérifier l\'état de la table Produit.',
            self::TENTATIVES_MAX,
        ));
    }

    /**
     * RG-REF-14 : un produit qui possède déjà un code-barre unique et valide
     * n'est jamais remplacé. Valide format ET clé de contrôle en réutilisant
     * l'unique méthode PUBLIQUE de `GenerateurCodeBarreEan13` : on régénère
     * le code depuis sa partie séquentielle et on compare — pas de
     * réflexion sur la clé privée `calculerCle()` (contrairement au test
     * unitaire de la Tâche 1, qui a un besoin différent : vérifier
     * l'algorithme lui-même).
     *
     * Ne vérifie PAS l'unicité en base : un code peut être "valide" au sens
     * de ce contrôle (format + clé corrects) tout en étant un doublon —
     * c'est précisément le cas que traite UC-M2-06, en dehors de cette
     * méthode (la détection du doublon se fait par requête, pas ici).
     */
    public function estValide(?string $codeBarre): bool
    {
        if (null === $codeBarre || 1 !== preg_match('/^2\d{12}$/', $codeBarre)) {
            return false;
        }

        $sequentiel = (int) substr($codeBarre, 1, 11);

        return $this->generateurCodeBarre->genererDepuisSequentiel($sequentiel) === $codeBarre;
    }

    private function prochainNumeroSequentiel(): int
    {
        $dernierCode = $this->produitRepository->trouverPlusGrandCodeBarreInterne();

        if (null === $dernierCode) {
            return 1;
        }

        return ((int) substr($dernierCode, 1, 11)) + 1;
    }
}
