<?php

declare(strict_types=1);

namespace App\Domain\Service;

/**
 * RG-REF-12 : tout code-barre est un EAN-13 à préfixe '2' (usage interne),
 * séquentiel, clé de contrôle calculée. Service pur, sans dépendance base :
 * l'unicité applicative (RG-REF-13) et l'attribution sont du ressort de
 * l'appelant, dans la transaction.
 */
final class GenerateurCodeBarreEan13
{
    public function genererDepuisSequentiel(int $numeroSequentiel): string
    {
        // '2' + 11 chiffres zero-paddés + 1 chiffre de clé = 13 chiffres.
        $corps = '2'.str_pad((string) $numeroSequentiel, 11, '0', STR_PAD_LEFT);

        return $corps.(string) $this->calculerCle($corps);
    }

    /**
     * Poids alternés 1/3 sur les 12 premiers chiffres (position 0 = poids 1),
     * clé = (10 - somme mod 10) mod 10 — algorithme EAN-13 standard (norme
     * GS1, pas une invention du projet). Le "mod 10" final gère le cas où
     * "somme mod 10 == 0", qui donnerait sinon une clé de 10 au lieu de 0.
     */
    private function calculerCle(string $corps12Chiffres): int
    {
        $somme = 0;

        foreach (str_split($corps12Chiffres) as $position => $chiffre) {
            // Position 0 (= position GS1 1, impaire) porte le poids 1 ; les
            // positions GS1 paires (index impair ici) portent le poids 3.
            $poids = $position % 2 === 0 ? 1 : 3;
            $somme += ((int) $chiffre) * $poids;
        }

        return (10 - ($somme % 10)) % 10;
    }
}
