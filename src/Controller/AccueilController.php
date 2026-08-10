<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Tâche 4 (plan UI, coquille de navigation) — écran d'accueil post-connexion.
 *
 * AUCUNE logique métier : ni chiffres, ni liste de documents récents (CLAUDE.md
 * règle 3). L'authentification est garantie par la règle générique
 * `access_control: { path: ^/, roles: IS_AUTHENTICATED_FULLY }` de
 * `security.yaml` — pas de `denyAccessUnlessGranted()` supplémentaire ici.
 */
final class AccueilController extends AbstractController
{
    #[Route('/', name: 'app_accueil', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('accueil/index.html.twig');
    }
}
