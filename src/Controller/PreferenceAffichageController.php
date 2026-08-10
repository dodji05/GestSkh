<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Tâche 2 (plan UI, coquille de navigation) — persistance de la préférence
 * d'affichage de la coquille (`disposition` latérale/haute, `reduite`
 * oui/non) posée par la Tâche 1 (`#app-shell`).
 *
 * DÉCISION — session uniquement, PAS de nouvelle colonne de base de données :
 * CLAUDE.md règle 1 fige la structure des 15 tables legacy, et l'exception
 * déjà accordée en M1 (`user.IDMagasin`) répond à un besoin de cloisonnement
 * métier, pas à un confort d'affichage. Une préférence de disposition de menu
 * n'a pas ce statut : elle est stockée dans la session HTTP (`$request->getSession()`),
 * dette assumée et proportionnée — la préférence ne survit pas au-delà de la
 * durée de vie de la session (~60 min d'inactivité, configuration Symfony par
 * défaut du projet) et ne se synchronise pas entre appareils/navigateurs. Pas
 * d'entité, pas de repository, aucun besoin de continuité forte ici.
 *
 * Aucune logique métier (CLAUDE.md règle 3) : validation d'un format d'entrée
 * et écriture en session, rien de plus. Pas d'accès Doctrine (aucune
 * injection du gestionnaire d'entités, aucun appel à sa méthode de
 * synchronisation vers la base — vérifié contre
 * `tests/Architecture/ArchitectureRulesTest.php` AR-01/AR-02 avant d'écrire
 * ce fichier, d'où cette paraphrase volontaire du vocabulaire Doctrine dans
 * ce docblock, même patron que `EtatStockController`), cette action ne
 * touche jamais `Stock`/`MouvementStock` et n'a donc rien à voir avec
 * `GestionnaireStock` (CLAUDE.md règle 4).
 *
 * Permission : `IS_AUTHENTICATED_FULLY` suffit (implicite via `access_control`,
 * même patron que `EtatStockController::etatStock()` — écran de confort ouvert
 * à tout utilisateur authentifié, pas de `denyAccessUnlessGranted()` avec une
 * permission métier dédiée, ce n'est pas une action métier).
 */
final class PreferenceAffichageController extends AbstractController
{
    private const DISPOSITIONS_VALIDES = ['laterale', 'haute'];

    /**
     * Route `POST /preferences/affichage` — appelée en `fetch()` JSON par le
     * JavaScript de la Tâche 3 (Stimulus), PAS par un formulaire HTML classique.
     *
     * CSRF — patron du projet reproduit à l'identique (`isCsrfTokenValid()`,
     * voir `VenteDirecteController::valider()`, `CommandeController::nouveau()`,
     * `RegularisationController::regulariser()` pour la forme habituelle avec
     * `$request->request->get('_csrf_token')`). Ici la requête est un `fetch()`
     * au corps JSON, pas un `POST` de formulaire : `$request->request` serait
     * vide. Le jeton CSRF nommé `'preference-affichage'` est donc transmis
     * DANS LE CORPS JSON lui-même, au même niveau que les autres champs :
     *
     *     { "disposition": "laterale", "reduite": false, "_csrf_token": "…" }
     *
     * lu via `$donnees['_csrf_token'] ?? ''` — PAS via un en-tête HTTP dédié
     * (`X-CSRF-Token`), choix documenté ici car la Tâche 3 doit envoyer le
     * jeton exactement sous cette forme (corps JSON) pour que cette action
     * l'accepte. `isCsrfTokenValid()` ne se soucie que de la valeur du jeton,
     * jamais de sa source : le corps JSON est aussi valide qu'un champ de
     * formulaire classique et plus simple à lire ici que l'en-tête.
     *
     * Jeton invalide/absent → 403 (`createAccessDeniedException()`, même
     * patron que les trois contrôleurs cités ci-dessus). Validation stricte du
     * reste du corps → 400 sans RIEN écrire en session en cas d'échec. Succès
     * → 204 sans corps, l'état vit déjà côté client qui a posé la classe CSS
     * avant l'appel réseau (patron déjà décidé en Tâche 3).
     */
    #[Route('/preferences/affichage', name: 'app_preference_affichage_enregistrer', methods: ['POST'])]
    public function enregistrer(Request $request): Response
    {
        $donnees = json_decode($request->getContent(), true);

        if (!\is_array($donnees)) {
            return new JsonResponse(['erreur' => 'Corps JSON invalide.'], Response::HTTP_BAD_REQUEST);
        }

        if (!$this->isCsrfTokenValid('preference-affichage', (string) ($donnees['_csrf_token'] ?? ''))) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }

        $disposition = $donnees['disposition'] ?? null;
        $reduite = $donnees['reduite'] ?? null;

        if (!\is_string($disposition) || !\in_array($disposition, self::DISPOSITIONS_VALIDES, true)) {
            return new JsonResponse(['erreur' => 'Disposition invalide.'], Response::HTTP_BAD_REQUEST);
        }

        if (!\is_bool($reduite)) {
            return new JsonResponse(['erreur' => 'Valeur "reduite" invalide.'], Response::HTTP_BAD_REQUEST);
        }

        $request->getSession()->set('ui.disposition', $disposition);
        $request->getSession()->set('ui.reduite', $reduite);

        return new Response(null, Response::HTTP_NO_CONTENT);
    }
}
