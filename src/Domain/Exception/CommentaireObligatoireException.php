<?php

declare(strict_types=1);

namespace App\Domain\Exception;

/** RG-STK-11 : toute compensation exige un commentaire. */
final class CommentaireObligatoireException extends \DomainException
{
    public static function pourCompensation(): self
    {
        return new self('Un commentaire est obligatoire pour une compensation.');
    }
}
