<?php

declare(strict_types=1);

namespace App\Domain\Service;

/**
 * RG-REF-07 : une alerte de similarité est proposée avant création d'un
 * client ou d'un fournisseur — non bloquant (⚠️), simple confirmation
 * proposée à l'utilisateur : « Un tiers au nom similaire existe déjà :
 * {nom}. Créer quand même ? ». Service pur, sans dépendance base : la
 * recherche des noms existants est du ressort de l'appelant.
 */
final class DetecteurSimilarite
{
    private const SEUIL_POURCENTAGE = 70.0;

    /**
     * Retourne le premier nom existant jugé similaire à $nomPropose
     * (similar_text(), seuil >= 70 %), ou null si aucun ne l'est.
     *
     * @param iterable<string> $nomsExistants
     */
    public function estSimilaire(string $nomPropose, iterable $nomsExistants): ?string
    {
        foreach ($nomsExistants as $nomExistant) {
            similar_text($nomPropose, $nomExistant, $pourcentage);

            if ($pourcentage >= self::SEUIL_POURCENTAGE) {
                return $nomExistant;
            }
        }

        return null;
    }
}
