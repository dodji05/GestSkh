<?php

declare(strict_types=1);

namespace App\Application\UseCase;

use App\Application\Command\ChangerMotDePasseCommande;
use App\Domain\Entity\User;
use App\Domain\Exception\MotDePasseInvalideException;
use App\Infrastructure\Audit\Action;
use App\Infrastructure\Audit\AuditTrail;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * UC-M1-03 — changement de mot de passe, imposé à la première connexion
 * (RG-SEC-03) et possible ensuite. L'ancien mot de passe est toujours exigé
 * et vérifié, y compris à la première connexion (l'« ancien » y est alors le
 * mot de passe provisoire).
 */
final class ChangerMotDePasseUseCase
{
    /** CLAUDE.md règle 7 : toute écriture Symfony est signée SYMFONY. */
    private const APPLICATION = 'SYMFONY';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly AuditTrail $auditTrail,
    ) {
    }

    /**
     * @throws MotDePasseInvalideException si l'ancien mot de passe est
     *                                     incorrect, ou si le nouveau est
     *                                     identique à l'ancien
     */
    public function execute(User $user, ChangerMotDePasseCommande $commande): void
    {
        // AR-06 : wrapInTransaction() sans exception, y compris ici où
        // l'essentiel du travail est une vérification — une règle sans
        // exception se fait respecter plus sûrement qu'une règle à exceptions.
        $this->entityManager->wrapInTransaction(function () use ($user, $commande): void {
            if (!$this->passwordHasher->isPasswordValid($user, $commande->ancienMotDePasse)) {
                throw MotDePasseInvalideException::ancienIncorrect();
            }

            if ($commande->nouveauMotDePasse === $commande->ancienMotDePasse) {
                throw MotDePasseInvalideException::identiqueAAncien();
            }

            $user->setPassword($this->passwordHasher->hashPassword($user, $commande->nouveauMotDePasse));
            $user->setFirstConnexion(false);

            // RG-AUD-07 : aucune valeur de mot de passe, ancienne ou nouvelle,
            // n'est passée à anciennesValeurs/nouvellesValeurs — le filet de
            // AuditTrail::rédigerValeursSensibles() existe, mais ne rien y
            // mettre du tout reste la garantie primaire (brief Tâche 3).
            $entree = $this->auditTrail->construire(
                action: Action::MODIFICATION,
                utilisateur: $user->getUserIdentifier(),
                application: self::APPLICATION,
                entite: 'User',
                idEntite: (string) $user->getId(),
            );

            $this->entityManager->persist($entree);
            $this->entityManager->flush();
        });
    }
}
