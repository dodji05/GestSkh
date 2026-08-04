<?php

declare(strict_types=1);

namespace App\Domain\Exception;

/** UC-M1-03 : refus de changement de mot de passe pour une raison métier. */
final class MotDePasseInvalideException extends \DomainException
{
    public static function ancienIncorrect(): self
    {
        return new self('L\'ancien mot de passe est incorrect.');
    }

    public static function identiqueAAncien(): self
    {
        return new self('Le nouveau mot de passe doit être différent de l\'ancien.');
    }
}
