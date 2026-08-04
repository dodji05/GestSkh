<?php

declare(strict_types=1);

namespace App\Controller\Security;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

/**
 * Patron officiel Symfony (form_login) : la logique d'authentification elle-même
 * (vérification des identifiants, verrouillage) est déléguée au firewall
 * (security.yaml) — ce contrôleur ne fait qu'afficher le formulaire et exposer
 * la dernière erreur, sans logique métier (CLAUDE.md règle 3).
 */
final class SecurityController extends AbstractController
{
    #[Route('/login', name: 'app_login')]
    public function login(AuthenticationUtils $authenticationUtils): Response
    {
        // UC-M1-01 A1 : message d'erreur générique — ne jamais indiquer quel
        // champ est faux. AuthenticationUtils::getLastAuthenticationError()
        // fournit déjà ce message générique ; on ne l'enrichit pas.
        $error = $authenticationUtils->getLastAuthenticationError();

        $lastUsername = $authenticationUtils->getLastUsername();

        return $this->render('security/login.html.twig', [
            'last_username' => $lastUsername,
            'error' => $error,
        ]);
    }

    /**
     * Jamais exécutée : `logout.path: app_logout` (security.yaml) est un nom
     * de route, pas une URL littérale — Symfony\...\LogoutListener
     * intercepte la requête en amont (kernel.request) dès que la route
     * `app_logout` est résolue, avant tout appel de contrôleur.
     *
     * La route doit exister explicitement ici : le générateur automatique
     * `security.route_loader.logout` (config/routes/security.yaml,
     * `_security_logout`) ne produit une route que si `logout.path`
     * commence par « / » (Symfony\Bundle\SecurityBundle\DependencyInjection\
     * SecurityExtension::createLogoutUrisParameter) — ce qui n'est pas le cas
     * ici, d'où cette route nommée explicitement (patron officiel Symfony
     * `make:auth`).
     */
    #[Route(path: '/logout', name: 'app_logout')]
    public function logout(): never
    {
        throw new \LogicException('Cette méthode ne doit jamais être atteinte : elle est interceptée par le pare-feu (clé "logout" de security.yaml).');
    }
}
