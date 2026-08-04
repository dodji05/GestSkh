<?php

declare(strict_types=1);

namespace App\Application\Command;

use App\Application\Validation\MotDePasseValide;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * DTO de saisie du formulaire UC-M1-03 (changement de mot de passe).
 *
 * Objet de formulaire, jamais l'entité `User` : celle-ci ne doit porter aucun
 * mot de passe en clair, même transitoirement dans une propriété validée
 * (brief Tâche 3). Pure donnée, aucune vérification métier ici — la
 * comparaison au mot de passe actuel et le contrôle « nouveau ≠ ancien » se
 * font dans ChangerMotDePasseUseCase, seul endroit connaissant le hash
 * courant de l'utilisateur.
 */
final class ChangerMotDePasseCommande
{
    public function __construct(
        #[Assert\NotBlank(message: 'L\'ancien mot de passe est obligatoire.')]
        public readonly string $ancienMotDePasse,
        #[MotDePasseValide]
        public readonly string $nouveauMotDePasse,
        #[Assert\NotBlank(message: 'La confirmation du nouveau mot de passe est obligatoire.')]
        public readonly string $confirmationNouveauMotDePasse,
    ) {
    }

    /**
     * Contrôle de saisie (la confirmation retape le nouveau mot de passe) —
     * pas une règle métier : elle ne protège que contre une faute de frappe,
     * indépendamment de ce que vaut le mot de passe actuel de l'utilisateur.
     */
    #[Assert\IsTrue(message: 'La confirmation ne correspond pas au nouveau mot de passe.')]
    public function isConfirmationValide(): bool
    {
        return $this->nouveauMotDePasse === $this->confirmationNouveauMotDePasse;
    }
}
