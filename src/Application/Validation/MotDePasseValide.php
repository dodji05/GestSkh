<?php

declare(strict_types=1);

namespace App\Application\Validation;

use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Constraints\Compound;
use Symfony\Component\Validator\Constraints\PasswordStrength;

/**
 * Contrainte de mot de passe réutilisable (Tâche 3, décision #5 de la matrice
 * des règles métier — politique de mot de passe, docs/Lot3/10_Securite.md §3) :
 * longueur minimale 10 caractères + force minimale MEDIUM.
 *
 * Portée volontairement à un `Compound` dédié plutôt que dupliquée en deux
 * attributs sur chaque champ concerné : la Tâche 6 (commande de migration)
 * doit appliquer EXACTEMENT la même règle au mot de passe provisoire généré
 * que celle imposée à un utilisateur qui saisit son propre mot de passe — un
 * seul point de vérité évite qu'elles divergent avec le temps.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
final class MotDePasseValide extends Compound
{
    protected function getConstraints(array $options): array
    {
        return [
            new Assert\Length(min: 10),
            new PasswordStrength(minScore: PasswordStrength::STRENGTH_MEDIUM),
        ];
    }
}
