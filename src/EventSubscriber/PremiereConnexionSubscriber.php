<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Domain\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * RG-SEC-03 — changement de mot de passe imposé à la première connexion
 * (`User.first_connexion = 1`). Redirige toute requête d'un utilisateur
 * authentifié en première connexion vers le formulaire de changement de mot
 * de passe (UC-M1-03), sauf pour ce formulaire lui-même, la déconnexion, la
 * page de connexion et les assets.
 *
 * Écoute kernel.request SANS priorité explicite : la valeur par défaut (0)
 * s'exécute après le pare-feu (ContextListener/FirewallListener du bundle
 * Security, enregistrés à une priorité strictement positive) — Security::
 * getUser() est donc déjà fiable ici. Voir aussi
 * Symfony\Bundle\SecurityBundle\EventListener\FirewallListener.
 */
final class PremiereConnexionSubscriber implements EventSubscriberInterface
{
    /**
     * Noms de route exclus de la redirection forcée — comparaison sur le NOM
     * de route (fiable), jamais sur un pattern d'URL (fragile, voir brief
     * Tâche 3). `app_login` et `app_logout` viennent de la Tâche 2 (déjà
     * mergée) ; `app_changer_mot_de_passe`, de cette tâche.
     */
    private const ROUTES_EXCLUES = [
        'app_login',
        'app_logout',
        'app_changer_mot_de_passe',
    ];

    public function __construct(
        private readonly Security $security,
        private readonly UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => 'onKernelRequest',
        ];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $route = $event->getRequest()->attributes->get('_route');

        // Aucune route résolue (assets, fichiers publics servis hors routage
        // Symfony) ou route interne Symfony (profiler, web debug toolbar,
        // convention `_` : voir access_control de security.yaml) : jamais
        // concernées par la redirection forcée.
        if (!\is_string($route) || $route === '' || str_starts_with($route, '_')) {
            return;
        }

        if (\in_array($route, self::ROUTES_EXCLUES, true)) {
            return;
        }

        $user = $this->security->getUser();
        if (!$user instanceof User) {
            return;
        }

        if ($user->isFirstConnexion() !== true) {
            return;
        }

        $event->setResponse(new RedirectResponse(
            $this->urlGenerator->generate('app_changer_mot_de_passe'),
        ));
    }
}
