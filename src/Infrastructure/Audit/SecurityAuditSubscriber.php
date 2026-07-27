<?php

declare(strict_types=1);

namespace App\Infrastructure\Audit;

use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Component\Security\Http\Event\LogoutEvent;

/**
 * Étage 1 de l'audit — événements de sécurité Symfony (connexion/déconnexion).
 *
 * Contrairement à AuditableEntityListener (étage 2, injecté dans un flush déjà
 * en cours), ces événements ne sont PAS déclenchés pendant un flush Doctrine :
 * chaque poignée fait donc elle-même persist() + flush().
 *
 * Aucun pare-feu n'est configuré aujourd'hui (M1 non développé) : ces
 * événements de security-http ne sont dispatchés par rien pour l'instant.
 * Le sujet est prêt à fonctionner dès que M1 câblera security.yaml, sans
 * modification de ce fichier.
 *
 * Les entrées passent toutes par AuditTrail::construire() (RG-AUD-02) —
 * jamais un `new AuditLog(...)` direct.
 *
 * SessionId : docs/Lot3/11_Matrice_Tracabilite.md en fait la réponse à
 * « depuis quelle machine ? » pour exactement ces événements — c'est le seul
 * identifiant de provenance conservé, la décision de ne PAS journaliser
 * l'adresse IP étant actée (docs/Lot3/10_Securite.md §7). Il est donc renseigné
 * sur les trois poignées. Les trois événements de security-http exposent bien
 * un Request via getRequest() (vérifié dans vendor/, y compris LogoutEvent dont
 * le Request est non-nullable).
 */
final class SecurityAuditSubscriber implements EventSubscriberInterface
{
    /** CLAUDE.md règle 7 : toute écriture Symfony est signée SYMFONY. */
    private const APPLICATION = 'SYMFONY';

    /** Dictionnaire A.14 : échecs de connexion journalisés (CONNEXION + Motif="échec"). */
    private const MOTIF_ECHEC = 'échec';

    private const UTILISATEUR_INCONNU = 'inconnu';

    public function __construct(
        private readonly AuditTrail $auditTrail,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            LoginSuccessEvent::class => 'onLoginSuccess',
            LoginFailureEvent::class => 'onLoginFailure',
            LogoutEvent::class => 'onLogout',
        ];
    }

    public function onLoginSuccess(LoginSuccessEvent $event): void
    {
        $auditLog = $this->auditTrail->construire(
            action: Action::CONNEXION,
            utilisateur: $event->getUser()->getUserIdentifier(),
            application: self::APPLICATION,
            sessionId: $this->extraireSessionId($event->getRequest()),
            motif: null,
        );

        $this->entityManager->persist($auditLog);
        $this->entityManager->flush();
    }

    public function onLoginFailure(LoginFailureEvent $event): void
    {
        $utilisateur = $event->getPassport()?->getBadge(UserBadge::class)?->getUserIdentifier()
            ?? self::UTILISATEUR_INCONNU;

        $auditLog = $this->auditTrail->construire(
            action: Action::CONNEXION,
            utilisateur: $utilisateur,
            application: self::APPLICATION,
            sessionId: $this->extraireSessionId($event->getRequest()),
            motif: self::MOTIF_ECHEC,
        );

        $this->entityManager->persist($auditLog);
        $this->entityManager->flush();
    }

    public function onLogout(LogoutEvent $event): void
    {
        $utilisateur = $event->getToken()?->getUserIdentifier() ?? self::UTILISATEUR_INCONNU;

        $auditLog = $this->auditTrail->construire(
            action: Action::DECONNEXION,
            utilisateur: $utilisateur,
            application: self::APPLICATION,
            sessionId: $this->extraireSessionId($event->getRequest()),
            motif: null,
        );

        $this->entityManager->persist($auditLog);
        $this->entityManager->flush();
    }

    /**
     * Identifiant de session, ou null si la requête n'en porte pas.
     *
     * Deux cas rendent l'absence normale, et aucun ne doit lever d'exception :
     * un pare-feu `stateless: true` (aucune session attachée à la requête —
     * getSession() lèverait alors SessionNotFoundException, d'où la garde
     * hasSession()), et une session attachée mais jamais démarrée, dont
     * getId() renvoie la chaîne vide plutôt que null.
     *
     * On ne démarre JAMAIS de session ici : journaliser ne doit pas provoquer
     * d'effet de bord sur la requête (émission d'un cookie de session sur une
     * route stateless, par exemple).
     */
    private function extraireSessionId(Request $request): ?string
    {
        if (!$request->hasSession()) {
            return null;
        }

        $sessionId = $request->getSession()->getId();

        return $sessionId !== '' ? $sessionId : null;
    }
}
