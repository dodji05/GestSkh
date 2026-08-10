<?php

declare(strict_types=1);

namespace App\Controller\Edition;

use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Entity\User;
use App\Domain\Service\ControleurCoherenceStock;
use App\Domain\Service\PerimetreMagasin;
use App\Domain\Service\PerimetreMagasinResolver;
use App\Infrastructure\Repository\MagasinRepository;
use App\Infrastructure\Repository\MouvementStockRepository;
use App\Infrastructure\Repository\ProduitRepository;
use App\Infrastructure\Repository\StockRepository;
use App\Infrastructure\Security\Permission;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * UC-M8-03 — écrans HTML de consultation : état de stock courant, mouvements
 * d'une période, rapport de cohérence. Contrôleur volontairement MÉCANIQUE
 * (CLAUDE.md règle 3) : résolution/filtrage/rendu uniquement, aucune règle
 * métier. Lecture seule stricte (CLAUDE.md règle 4) : jamais de
 * `GestionnaireStock`, jamais d'écriture sur `Stock`/`MouvementStock`.
 *
 * `etatStock()` et `mouvementsPeriode()` : AUCUNE permission dédiée
 * (`docs/Lot3/10_Securite.md`, ligne « Consulter stock et mouvements »
 * donne `●` aux trois rôles sans restriction) — patron déjà établi par
 * `ImpressionController` (Tâche 2) pour ce type d'écran de consultation
 * ouvert à tous : simple `IS_AUTHENTICATED_FULLY` (implicite, `access_control`),
 * pas de `denyAccessUnlessGranted()`. Le cloisonnement par magasin reste
 * appliqué sur les DONNÉES affichées, même en l'absence de toute
 * restriction de rôle sur l'écran lui-même — même patron `magasinsVisiblesPar()`
 * que `InventaireController`/`ExportController`.
 *
 * `rapportCoherence()` : `Permission::LANCER_CONTROLE_COHERENCE`, déjà
 * câblée `ROLE_ADMIN` seul (M5, `PermissionVoter`) — réutilisée telle
 * quelle, aucune permission nouvelle créée ici. Ce contrôleur invoque
 * directement `ControleurCoherenceStock::verifier()` (M5, service déjà
 * complet) : PAS d'injection du gestionnaire d'entités Doctrine ici, le
 * service le porte lui-même en interne (`tests/Architecture/ArchitectureRulesTest.php`
 * AR-01/AR-02 interdisent à tout contrôleur d'injecter ce type ou d'appeler
 * sa méthode de synchronisation vers la base, même en commentaire — d'où
 * cette paraphrase volontaire du vocabulaire Doctrine dans ce docblock,
 * même patron que `ImpressionController`/`ExportController`, Tâches 2/3).
 *
 * CONTRAINTE CRITIQUE — `ControleurCoherenceStock::verifier()` PURGE
 * périodiquement la carte d'identité Doctrine sous-jacente (voir son propre
 * docblock : « réservé au traitement planifié... ne doit jamais être
 * appelé au milieu d'une unité de travail en cours »). Dans `rapportCoherence()`
 * ci-dessous, cet appel est LA SEULE opération de lecture d'entités faite par
 * l'action : aucune autre entité Doctrine n'est chargée avant ni après —
 * l'identité de l'utilisateur courant, si besoin, est capturée AVANT l'appel,
 * jamais après. Les `Produit` portés par les `AnomalieCoherence` retournées
 * peuvent être détachés par une purge intermédiaire : seuls leurs champs
 * simples déjà hydratés (`getIdProduit()`, `getReference()`) sont accédés
 * dans le contrôleur et dans le template `coherence.html.twig` — jamais une
 * relation paresseuse (ex. `getMagasin()`), qui lèverait une erreur Doctrine
 * sur une entité détachée. Vérifié concrètement en injectant une anomalie de
 * test avant de committer.
 *
 * Pas d'audit ajouté ici : le SFD (UC-M8-03) ne mentionne aucune action
 * d'audit dédiée pour ces trois écrans de consultation, contrairement à
 * UC-M8-01/02 (impression/export). Un audit par analogie serait cohérent
 * mais n'est pas exigé par la matrice — volontairement omis, signalé plutôt
 * que tranché unilatéralement (brief, section Contraintes).
 */
final class EtatStockController extends AbstractController
{
    /**
     * UC-M8-03 (1/3) — état de stock courant, filtré par magasin (sélecteur
     * optionnel restreint au périmètre visible).
     */
    #[Route('/editions/etats/stock', name: 'edition_etat_stock', methods: ['GET'])]
    public function etatStock(
        Request $request,
        StockRepository $stockRepository,
        MagasinRepository $magasinRepository,
        PerimetreMagasinResolver $perimetreMagasinResolver,
    ): Response {
        /** @var User $utilisateur */
        $utilisateur = $this->getUser();
        $perimetre = $perimetreMagasinResolver->pour($utilisateur);

        $idMagasinFiltre = $this->valeurOuNullQuery($request, 'id_magasin');
        $magasinsInterroges = $this->resoudreMagasinsFiltres($idMagasinFiltre, $perimetre, $magasinRepository);

        return $this->render('edition/etats/stock.html.twig', [
            'lignesStock' => $stockRepository->trouverEtatStockPourMagasins($magasinsInterroges),
            'magasins' => $this->magasinsVisiblesPar($perimetre, $magasinRepository),
            'idMagasinFiltre' => $idMagasinFiltre,
        ]);
    }

    /**
     * UC-M8-03 (2/3) — mouvements d'une période, mêmes filtres
     * (période/magasin/produit) que `ExportController::exporterMouvements()`.
     */
    #[Route('/editions/etats/mouvements', name: 'edition_etat_mouvements', methods: ['GET'])]
    public function mouvementsPeriode(
        Request $request,
        MouvementStockRepository $mouvementStockRepository,
        MagasinRepository $magasinRepository,
        ProduitRepository $produitRepository,
        PerimetreMagasinResolver $perimetreMagasinResolver,
    ): Response {
        /** @var User $utilisateur */
        $utilisateur = $this->getUser();
        $perimetre = $perimetreMagasinResolver->pour($utilisateur);

        $filtreDateDebut = (string) $request->query->get('date_debut', '');
        $filtreDateFin = (string) $request->query->get('date_fin', '');
        $idMagasinFiltre = $this->valeurOuNullQuery($request, 'id_magasin');
        $idProduitFiltre = $this->valeurOuNullQuery($request, 'id_produit');

        $magasinsInterroges = $this->resoudreMagasinsFiltres($idMagasinFiltre, $perimetre, $magasinRepository);

        $produit = null !== $idProduitFiltre ? $produitRepository->find($idProduitFiltre) : null;

        $mouvements = $mouvementStockRepository->rechercherParPeriode(
            dateDebut: $this->parseDateDebutDeJournee($filtreDateDebut),
            dateFin: $this->parseFinDeJournee($filtreDateFin),
            magasinsVisibles: $magasinsInterroges,
            produit: $produit instanceof Produit ? $produit : null,
        );

        // Libellés de magasin pour l'affichage : résolus sur l'ENSEMBLE du
        // périmètre visible (même patron qu'ExportController::exporterMouvements()),
        // pas seulement `$magasinsInterroges` qui peut être réduit à un
        // magasin par le filtre.
        $magasinsParId = [];
        foreach ($this->magasinsVisiblesPar($perimetre, $magasinRepository) as $magasinVisible) {
            $magasinsParId[(string) $magasinVisible->getIdMagasin()] = $magasinVisible;
        }

        return $this->render('edition/etats/mouvements.html.twig', [
            'mouvements' => $mouvements,
            'magasinsParId' => $magasinsParId,
            'magasins' => $this->magasinsVisiblesPar($perimetre, $magasinRepository),
            'idMagasinFiltre' => $idMagasinFiltre,
            'idProduitFiltre' => $idProduitFiltre,
            'filtreDateDebut' => $filtreDateDebut,
            'filtreDateFin' => $filtreDateFin,
        ]);
    }

    /**
     * UC-M8-03 (3/3) — rapport de cohérence, même canal de contrôle que
     * `ControleCoherenceStockCommand` (console), déclenché ici depuis l'écran
     * HTTP. Voir le docblock de la classe pour la contrainte critique sur
     * l'usage de `ControleurCoherenceStock::verifier()` dans cette action :
     * aucune autre lecture d'entité Doctrine n'a lieu ici, avant ou après cet
     * appel.
     */
    #[Route('/editions/etats/coherence', name: 'edition_etat_coherence', methods: ['GET'])]
    public function rapportCoherence(ControleurCoherenceStock $controleurCoherenceStock): Response
    {
        $this->denyAccessUnlessGranted(Permission::LANCER_CONTROLE_COHERENCE);

        // Même ordre que ControleCoherenceStockCommand::execute() : le bilan
        // de périmètre est calculé AVANT verifier(), puis verifier() est le
        // dernier accès à des entités Doctrine de cette requête.
        $bilan = $controleurCoherenceStock->bilanDesProduits();
        $anomalies = $controleurCoherenceStock->verifier();

        return $this->render('edition/etats/coherence.html.twig', [
            'bilan' => $bilan,
            'anomalies' => $anomalies,
        ]);
    }

    /**
     * Résout la liste des magasins interrogés : le périmètre complet de
     * l'utilisateur, restreint au magasin explicitement sélectionné le cas
     * échéant — même patron que
     * `ExportController::resoudreMagasinsPourExport()`. `createNotFoundException()`,
     * jamais un 403, pour ne pas confirmer l'existence d'un magasin hors
     * périmètre à l'appelant (IDOR).
     *
     * @return list<Magasin>
     */
    private function resoudreMagasinsFiltres(
        ?string $idMagasinFiltre,
        PerimetreMagasin $perimetre,
        MagasinRepository $magasinRepository,
    ): array {
        if (null === $idMagasinFiltre) {
            return $this->magasinsVisiblesPar($perimetre, $magasinRepository);
        }

        $magasin = $magasinRepository->find($idMagasinFiltre);

        if (!$magasin instanceof Magasin || !$perimetre->peutVoirMagasin((string) $magasin->getIdMagasin())) {
            throw $this->createNotFoundException('Magasin introuvable.');
        }

        return [$magasin];
    }

    /**
     * Même patron que `InventaireController::magasinsVisiblesPar()`
     * (`src/Controller/Inventaire/InventaireController.php:390`) et
     * `ExportController::magasinsVisiblesPar()` — reproduit ici plutôt que
     * factorisé (trois usages seulement, même justification que Tâche 3).
     *
     * @return list<Magasin>
     */
    private function magasinsVisiblesPar(PerimetreMagasin $perimetre, MagasinRepository $magasinRepository): array
    {
        if ($perimetre->estAdministrateur) {
            return $magasinRepository->findBy([], ['nomMagasin' => 'ASC']);
        }

        if ([] === $perimetre->idsMagasinsVisibles) {
            return [];
        }

        return $magasinRepository->findBy(['idMagasin' => $perimetre->idsMagasinsVisibles], ['nomMagasin' => 'ASC']);
    }

    private function valeurOuNullQuery(Request $request, string $champ): ?string
    {
        $valeur = $request->query->get($champ);

        return null === $valeur || '' === $valeur ? null : (string) $valeur;
    }

    /**
     * Même patron que `ExportController::parseDateDebutDeJournee()`.
     */
    private function parseDateDebutDeJournee(string $valeur): ?\DateTimeImmutable
    {
        if ('' === $valeur) {
            return null;
        }

        try {
            return new \DateTimeImmutable($valeur.' 00:00:00');
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * Même patron que `ExportController::parseFinDeJournee()` — `date_fin`
     * interprété comme la toute fin de la journée (23:59:59).
     */
    private function parseFinDeJournee(string $valeur): ?\DateTimeImmutable
    {
        if ('' === $valeur) {
            return null;
        }

        try {
            return new \DateTimeImmutable($valeur.' 23:59:59');
        } catch (\Exception) {
            return null;
        }
    }
}
