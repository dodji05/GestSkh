<?php

declare(strict_types=1);

namespace App\Controller\Vente;

use App\Domain\Entity\AuditLog;
use App\Domain\Entity\BonLivraison;
use App\Domain\Entity\Commande;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\MouvementStock;
use App\Domain\Entity\User;
use App\Domain\Service\EtatCommandeCalculateur;
use App\Domain\Service\PerimetreMagasin;
use App\Domain\Service\PerimetreMagasinResolver;
use App\Infrastructure\Repository\AuditLogRepository;
use App\Infrastructure\Repository\BonLivraisonRepository;
use App\Infrastructure\Repository\ClientRepository;
use App\Infrastructure\Repository\CommandeRepository;
use App\Infrastructure\Repository\LigneBLRepository;
use App\Infrastructure\Repository\LigneCdeRepository;
use App\Infrastructure\Repository\MagasinRepository;
use App\Infrastructure\Repository\MouvementStockRepository;
use App\Infrastructure\Security\Permission;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * UC-M4-08 — recherche et consultation des documents de vente (Commande +
 * BonLivraison liés). Écran de LECTURE SEULE strict (brief Tâche 2,
 * CLAUDE.md règle 3) : aucune transaction, aucun `persist()`/`flush()`,
 * aucun appel à `GestionnaireStock`, aucune règle RG-VTE. Ce contrôleur ne
 * fait qu'extraire des filtres, résoudre des entités, appeler des
 * repositories déjà écrits (Tâche 1) et assembler l'affichage — même
 * séparation de responsabilité que `EntreeStockController::historique()`
 * (M3), patron répliqué ici à l'identique pour la partie filtres/rendu.
 *
 * Les « deux axes d'état » (livraison / régularisation, `docs/Lot1/03_Etats_Documents.md`
 * §1.1) affichés à côté de chaque `Commande` sont un CALCUL D'AFFICHAGE, pas
 * une nouvelle règle métier : voir `axeLivraison()`/`axeRegularisation()`
 * ci-dessous, qui documentent précisément quelle logique déjà écrite ils
 * réutilisent plutôt que réinventent.
 *
 * `IsGranted` (attribut) volontairement PAS utilisé — même raison que
 * partout ailleurs dans ce module (enum backed → `TypeError` sur l'attribut) :
 * `denyAccessUnlessGranted()` avec l'INSTANCE de l'enum.
 */
final class RechercheVenteController extends AbstractController
{
    /**
     * Fix I-2 (revue finale whole-branch, sous-lot ⑤) — taille de page fixe
     * choisie pour cet écran, valeur raisonnable citée par le brief de
     * revue (pas de justification métier plus fine disponible à ce stade,
     * signalée comme telle plutôt que devinée).
     */
    private const TAILLE_PAGE = 50;

    /**
     * UC-M4-08 : recherche des documents de vente, filtres tous optionnels
     * combinables (patron `EntreeStockController::historique()`) — client,
     * magasin, période, n° de BC, n° de BL/facture.
     *
     * `CommandeRepository::rechercherDocumentsVente()` (Tâche 1) applique
     * déjà le cloisonnement par magasin (retour anticipé `[]`, puis
     * `estVisiblePar()` en PHP pour couvrir les documents `commun` — CLAUDE.md
     * § Cloisonnement par magasin) : ce contrôleur se contente de résoudre le
     * `PerimetreMagasin` de l'utilisateur et de le transmettre, sans
     * dupliquer la logique de visibilité.
     *
     * Fix I-1 (revue finale whole-branch, sous-lot ⑤) : l'axe LIVRAISON
     * n'est plus calculé ici (ex-méthode privée `axeLivraison()`, logique
     * métier dans un contrôleur, CLAUDE.md règle 3) mais délégué à
     * `EtatCommandeCalculateur::etatLivraison()` (Domain\Service).
     *
     * Fix I-2 (revue finale whole-branch, sous-lot ⑤) : pagination simple
     * par page (`?page=`, taille fixe `self::TAILLE_PAGE`), appliquée AU
     * NIVEAU DE LA REQUÊTE (`CommandeRepository::rechercherDocumentsVente()`
     * — `setMaxResults()`/`setFirstResult()`) pour borner le nombre de
     * commandes chargées, et donc le nombre de requêtes N+1 exécutées
     * ci-dessous par `etatLivraison()` (une agrégation par produit distinct
     * de chaque commande affichée). `self::TAILLE_PAGE + 1` lignes sont
     * demandées pour détecter, sans requête `COUNT()` séparée, l'existence
     * d'une page suivante (la ligne surnuméraire est retirée avant
     * affichage) — voir le docblock du repository pour la limite connue de
     * cette approche sur les documents `commun` d'un non-administrateur.
     */
    #[Route('/ventes/recherche', name: 'vente_recherche_liste', methods: ['GET'])]
    public function liste(
        Request $request,
        CommandeRepository $commandeRepository,
        EtatCommandeCalculateur $etatCommandeCalculateur,
        ClientRepository $clientRepository,
        MagasinRepository $magasinRepository,
        PerimetreMagasinResolver $perimetreMagasinResolver,
    ): Response {
        $this->denyAccessUnlessGranted(Permission::CONSULTER_DOCUMENTS_VENTE);

        /** @var User $utilisateur */
        $utilisateur = $this->getUser();
        $perimetre = $perimetreMagasinResolver->pour($utilisateur);

        $idClientFiltre = $this->valeurOuNullQuery($request, 'client');
        $idMagasinFiltre = $this->valeurOuNullQuery($request, 'magasin');
        $numeroBonCommandeFiltre = $this->valeurOuNullQuery($request, 'numero_bon_commande');
        $numBlOuFactureFiltre = $this->valeurOuNullQuery($request, 'num_bl_ou_facture');
        $filtreDateDebut = (string) $request->query->get('date_debut', '');
        $filtreDateFin = (string) $request->query->get('date_fin', '');

        $page = max(1, (int) $request->query->get('page', '1'));
        $offset = ($page - 1) * self::TAILLE_PAGE;

        $client = null !== $idClientFiltre ? $clientRepository->find($idClientFiltre) : null;
        $magasin = null !== $idMagasinFiltre ? $magasinRepository->find($idMagasinFiltre) : null;

        $dateDebut = $this->parseDateDebutDeJournee($filtreDateDebut);
        $dateFin = $this->parseFinDeJournee($filtreDateFin);

        $commandes = $commandeRepository->rechercherDocumentsVente(
            client: $client,
            magasin: $magasin,
            dateDebut: $dateDebut,
            dateFin: $dateFin,
            numeroBonCommande: $numeroBonCommandeFiltre,
            numBonLivraisonOuFacture: $numBlOuFactureFiltre,
            perimetre: $perimetre,
            limite: self::TAILLE_PAGE,
            offset: $offset,
        );

        $total = $commandeRepository->compterDocumentsVente(
            client: $client,
            magasin: $magasin,
            dateDebut: $dateDebut,
            dateFin: $dateFin,
            numeroBonCommande: $numeroBonCommandeFiltre,
            numBonLivraisonOuFacture: $numBlOuFactureFiltre,
            perimetre: $perimetre,
        );
        $nombrePages = max(1, (int) ceil($total / self::TAILLE_PAGE));

        // Fix N+1 (08/09/2026, demande du porteur de projet) : un seul appel
        // batché (`etatsLivraisonPour()`, 3 requêtes fixes au total) au lieu
        // d'un `etatLivraison()` par commande affichée (2+ requêtes par
        // appel) — même patron que `CommandeController::liste()`.
        $etatsLivraison = $etatCommandeCalculateur->etatsLivraisonPour($commandes);

        $lignesResultat = [];
        foreach ($commandes as $commande) {
            $lignesResultat[] = [
                'commande' => $commande,
                'axeLivraison' => $etatsLivraison[(string) $commande->getIdCommande()],
            ];
        }

        return $this->render('vente/recherche/liste.html.twig', [
            'lignesResultat' => $lignesResultat,
            'clients' => $clientRepository->findBy([], ['nom' => 'ASC']),
            'magasins' => $this->magasinsVisiblesPar($perimetre, $magasinRepository),
            'filtreIdClient' => $idClientFiltre,
            'filtreIdMagasin' => $idMagasinFiltre,
            'filtreNumeroBonCommande' => $numeroBonCommandeFiltre,
            'filtreNumBlOuFacture' => $numBlOuFactureFiltre,
            'filtreDateDebut' => $filtreDateDebut,
            'filtreDateFin' => $filtreDateFin,
            'page' => $page,
            'nombrePages' => $nombrePages,
        ]);
    }

    /**
     * UC-M4-08 : détail d'un document de vente — en-tête `Commande`, ses
     * `LigneCde`, tous les `BonLivraison` liés (une commande Cas 1 `ALC`
     * peut en avoir PLUSIEURS, contrairement à Cas 2/3 qui n'en ont qu'un
     * seul, brief) chacun avec ses `LigneBL` et ses mouvements de stock, et
     * la piste d'audit fusionnée chronologiquement (Commande + tous les BL
     * liés).
     *
     * Accès direct par ID → même patron que `BonLivraisonController::preparer()`
     * / `EntreeStockController::verifierPerimetre()` : `createNotFoundException()`
     * (jamais 403) si la commande n'existe pas OU si `estVisiblePar()` renvoie
     * faux — ne jamais confirmer l'existence d'une commande hors périmètre.
     *
     * Fix C-1 (revue finale whole-branch, sous-lot ⑤) — un `BonLivraison`
     * modifié ou annulé (`ModifierAnnulerBonLivraisonUseCase`, sous-lot ④)
     * est supprimé PHYSIQUEMENT et, en cas de modification, recréé avec un
     * NOUVEL `IDBonLivraison` (même `NumBonLivraison`, RG-VTE-30). Chercher
     * les mouvements/audit UNIQUEMENT par `IDBonLivraison` ACTUEL (comme
     * avant ce fix) ne remontait donc que la DERNIÈRE incarnation d'un BL
     * modifié, et RIEN DU TOUT pour un BL entièrement annulé (T14, aucun
     * survivant). `docs/Lot3/11_Matrice_Tracabilite.md` §3-4 : la
     * reconstitution se fait par le NUMÉRO (`NumDocumentSource`/
     * `NumDocument`, conservé même après suppression physique — CLAUDE.md,
     * « Les mouvements conservent NumDocumentSource : l'histoire survit à la
     * suppression du document »), pas par l'ID technique. Pour chaque BL
     * SURVIVANT, ce fix cherche donc AUSSI par son `NumBonLivraison`
     * (`trouverParNumDocumentSource()`/`trouverParEntiteEtNumDocument()`,
     * nouvelles méthodes des deux repositories) et fusionne avec la
     * recherche par ID existante, dédupliquée par identifiant technique
     * (`IDMouvement`/`IDAudit`) — un mouvement/une entrée d'audit peut
     * apparaître dans les deux résultats quand `IDDocumentSource`/`IDEntite`
     * ET `NumDocumentSource`/`NumDocument` correspondent tous deux au BL
     * actuel (cas normal, non modifié).
     *
     * CAS T14 (BL entièrement annulé, aucun survivant pour ce numéro) : la
     * boucle ci-dessous itère les BL SURVIVANTS, donc ne peut par
     * construction couvrir ce cas — `AuditLogRepository::trouverNumerosBonLivraisonSupprimesPourCommande()`
     * est utilisée en secours pour retrouver TOUS les numéros de BL jamais
     * supprimés pour cette commande (requête sur `AuditLog.AnciennesValeurs`,
     * voir son docblock pour la justification de NE PAS utiliser
     * `Commande.RefBonLivraison` — suggestion initiale du brief de revue,
     * mais vérifiée insuffisante : ce champ est remis à `null` par le fix
     * I-4 du sous-lot ④ précisément quand le dernier BL restant est annulé
     * purement, le cas où il serait le plus utile). Chaque numéro NON
     * couvert par un BL survivant (donc pas déjà traité par la boucle
     * ci-dessous) obtient sa propre entrée « historique » dans
     * `blsAvecDetails` (sans `BonLivraison` vivant à afficher, seulement ses
     * mouvements/audit reconstitués par numéro).
     *
     * LIMITE RESTANTE, documentée (voir aussi le docblock de la méthode du
     * repository) : ne couvre que les suppressions journalisées par
     * `AuditTrail::construire()` (tout le code Symfony de ce module) — un
     * scénario de cohabitation WinDev hors contrat resterait invisible.
     * Aucun changement de schéma nécessaire (CLAUDE.md règle 1) : la colonne
     * `AuditLog.AnciennesValeurs` existe déjà.
     */
    #[Route('/ventes/recherche/{id}', name: 'vente_recherche_detail', methods: ['GET'])]
    public function detail(
        string $id,
        CommandeRepository $commandeRepository,
        EtatCommandeCalculateur $etatCommandeCalculateur,
        LigneCdeRepository $ligneCdeRepository,
        LigneBLRepository $ligneBLRepository,
        BonLivraisonRepository $bonLivraisonRepository,
        MouvementStockRepository $mouvementStockRepository,
        AuditLogRepository $auditLogRepository,
        PerimetreMagasinResolver $perimetreMagasinResolver,
    ): Response {
        $this->denyAccessUnlessGranted(Permission::CONSULTER_DOCUMENTS_VENTE);

        $commande = $commandeRepository->find($id);

        if (!$commande instanceof Commande) {
            throw $this->createNotFoundException('Commande introuvable.');
        }

        /** @var User $utilisateur */
        $utilisateur = $this->getUser();
        $perimetre = $perimetreMagasinResolver->pour($utilisateur);

        if (!$commandeRepository->estVisiblePar($commande, $perimetre)) {
            throw $this->createNotFoundException('Commande introuvable.');
        }

        $lignesCommande = $ligneCdeRepository->findBy(['commande' => $commande], ['idLigneCommande' => 'ASC']);

        /** @var list<BonLivraison> $bonsLivraison */
        $bonsLivraison = $bonLivraisonRepository->findBy(['commande' => $commande], ['idBonLivraison' => 'ASC']);

        /** @var list<AuditLog> $auditLogsFusionnes */
        $auditLogsFusionnes = $auditLogRepository->trouverParEntiteEtId('Commande', (string) $commande->getIdCommande());

        // Mouvements de stock réservés à l'administrateur (demande du
        // porteur de projet, 2026-08-30 — même patron que le masquage de la
        // Piste d'audit) : les deux requêtes MouvementStock par BL
        // (trouverParDocumentSource + trouverParNumDocumentSource) ne sont
        // JAMAIS exécutées pour magasinier/secrétaire, pas seulement
        // masquées côté template — piège N+1 explicitement signalé par le
        // porteur de projet, une commande à plusieurs BL n'a aucune raison
        // de payer ces requêtes pour un rôle qui ne verra jamais le résultat.
        $estAdministrateur = $perimetre->estAdministrateur;

        $blsAvecDetails = [];
        /** @var array<string, true> $numerosDejaTraites */
        $numerosDejaTraites = [];

        foreach ($bonsLivraison as $bonLivraison) {
            $idBonLivraison = (string) $bonLivraison->getIdBonLivraison();
            $numBonLivraison = $bonLivraison->getNumBonLivraison();

            $mouvements = $estAdministrateur
                ? $mouvementStockRepository->trouverParDocumentSource('BON_LIVRAISON', $idBonLivraison)
                : [];
            if (null !== $numBonLivraison) {
                if ($estAdministrateur) {
                    $mouvements = $this->fusionnerMouvements(
                        $mouvements,
                        $mouvementStockRepository->trouverParNumDocumentSource('BON_LIVRAISON', $numBonLivraison),
                    );
                }
                $numerosDejaTraites[$numBonLivraison] = true;
            }

            $blsAvecDetails[] = [
                'bonLivraison' => $bonLivraison,
                'lignes' => $ligneBLRepository->trouverParBonLivraison($bonLivraison),
                'mouvements' => $mouvements,
            ];

            $auditLogsFusionnes = $this->fusionnerAudit(
                $auditLogsFusionnes,
                $auditLogRepository->trouverParEntiteEtId('BonLivraison', $idBonLivraison),
            );

            if (null !== $numBonLivraison) {
                $auditLogsFusionnes = $this->fusionnerAudit(
                    $auditLogsFusionnes,
                    $auditLogRepository->trouverParEntiteEtNumDocument('BonLivraison', $numBonLivraison),
                );
            }
        }

        // Fix C-1 : numéros de BL entièrement annulés (T14, aucun BL
        // survivant pour ce numéro précis) — voir le docblock de la méthode
        // pour la justification de cette source (AuditLog.AnciennesValeurs)
        // plutôt que Commande.RefBonLivraison.
        $numerosHistoriques = $auditLogRepository->trouverNumerosBonLivraisonSupprimesPourCommande((string) $commande->getIdCommande());

        foreach ($numerosHistoriques as $numeroHistorique) {
            if (isset($numerosDejaTraites[$numeroHistorique])) {
                // Déjà couvert par un BL survivant portant ce numéro
                // (modification T13 : ancien supprimé, nouveau recréé avec
                // le MÊME numéro, déjà fusionné plus haut).
                continue;
            }
            $numerosDejaTraites[$numeroHistorique] = true;

            $mouvementsHistoriques = $estAdministrateur
                ? $mouvementStockRepository->trouverParNumDocumentSource('BON_LIVRAISON', $numeroHistorique)
                : [];
            $auditHistorique = $auditLogRepository->trouverParEntiteEtNumDocument('BonLivraison', $numeroHistorique);

            $blsAvecDetails[] = [
                'bonLivraison' => null,
                'numBonLivraisonHistorique' => $numeroHistorique,
                'lignes' => [],
                'mouvements' => $mouvementsHistoriques,
            ];

            $auditLogsFusionnes = $this->fusionnerAudit($auditLogsFusionnes, $auditHistorique);
        }

        // Fusion chronologique (patron `docs/Lot3/11_Matrice_Tracabilite.md`
        // §4.1) : un seul tri global sur `DateAction`, PAS des sections
        // séparées Commande/BL — `trouverParEntiteEtId()` renvoie déjà
        // chaque sous-liste triée ASC, mais la concaténation ci-dessus ne
        // l'est plus dès qu'il y a plus d'un BL (ou un BL antérieur à un
        // événement d'audit de la Commande, ex: régularisation postérieure à
        // une modification de BL) : `usort()` stable sur PHP 8+ (tri stable
        // garanti depuis PHP 8.0) préserve l'ordre relatif des entrées de
        // même horodatage exact.
        usort(
            $auditLogsFusionnes,
            static fn ($a, $b): int => $a->getDateAction() <=> $b->getDateAction(),
        );

        return $this->render('vente/recherche/detail.html.twig', [
            'commande' => $commande,
            'axeLivraison' => $etatCommandeCalculateur->etatLivraison($commande),
            'axeRegularisation' => $this->axeRegularisation($commande),
            'lignesCommande' => $lignesCommande,
            'blsAvecDetails' => $blsAvecDetails,
            'auditLogsFusionnes' => $auditLogsFusionnes,
        ]);
    }

    /**
     * Fix C-1 : fusion de deux listes de `MouvementStock` (recherche par ID
     * actuel + recherche par numéro, qui remonte aussi les incarnations
     * passées d'un BL modifié/annulé), dédupliquée par `IDMouvement` — un
     * même mouvement peut être renvoyé par les deux recherches quand le BL
     * n'a jamais été modifié (ID et numéro pointent la même incarnation).
     * Re-triée par `IDMouvement` (patron `trouverParDocumentSource()`/
     * `trouverParNumDocumentSource()`, toutes deux déjà triées ASC
     * individuellement, mais pas forcément la concaténation).
     *
     * @param list<MouvementStock> $a
     * @param list<MouvementStock> $b
     *
     * @return list<MouvementStock>
     */
    private function fusionnerMouvements(array $a, array $b): array
    {
        $parId = [];
        foreach ([...$a, ...$b] as $mouvement) {
            $parId[(string) $mouvement->getIdMouvement()] = $mouvement;
        }

        $fusionnes = array_values($parId);
        usort($fusionnes, static fn (MouvementStock $x, MouvementStock $y): int => $x->getIdMouvement() <=> $y->getIdMouvement());

        return $fusionnes;
    }

    /**
     * Fix C-1 : même principe que `fusionnerMouvements()` ci-dessus, pour
     * les entrées `AuditLog`, dédupliquées par `IDAudit`. Le tri
     * chronologique global final reste fait une seule fois, par l'appelant
     * (`detail()`, sur `DateAction`) — cette méthode ne fait que fusionner
     * et dédupliquer, pas trier par date.
     *
     * @param list<AuditLog> $a
     * @param list<AuditLog> $b
     *
     * @return list<AuditLog>
     */
    private function fusionnerAudit(array $a, array $b): array
    {
        $parId = [];
        foreach ([...$a, ...$b] as $auditLog) {
            $parId[(string) $auditLog->getIdAudit()] = $auditLog;
        }

        return array_values($parId);
    }

    /**
     * Axe RÉGULARISATION (`docs/Lot1/03_Etats_Documents.md` §1.1) :
     * `AUTO_EN_ATTENTE_REGULARISATION` / `REGULARISEE` / `SANS_OBJET`.
     *
     * Réutilise `Commande::estEnAttenteDeRegularisation()` (méthode déjà
     * existante sur l'entité, triplet de flags `Esttraite=1 AND
     * EstCompleted=0 AND EstRegularise=0 AND type='SBC'`, même définition
     * que `CommandeRepository::listerEnAttenteDeRegularisationVisiblesPar()`)
     * et `Commande::isEstRegularise()` — aucune nouvelle règle, seul
     * l'agencement en un troisième état (`SANS_OBJET`) est ajouté ici.
     *
     * « Sans objet » pour tout type autre que `SBC`/`VD` — en particulier
     * Cas 1 (`ALC`) : CLAUDE.md § Les trois workflows de vente, cet axe
     * n'existe QUE pour les BC auto-générés (Cas 2/3). `SLC` (valeur
     * historique morte, remplacée par `VD` le 28/04/2025, « jamais
     * réécrite ») est traité comme `ALC` ici : aucune commande active de ce
     * type ne devrait recevoir de nouvelle donnée, mais si une ligne legacy
     * subsiste elle n'a pas plus cet axe qu'une commande `ALC` — mieux vaut
     * `SANS_OBJET` qu'un état de régularisation halluciné.
     */
    private function axeRegularisation(Commande $commande): string
    {
        if (!in_array($commande->getType(), ['SBC', 'VD'], true)) {
            return 'SANS_OBJET';
        }

        if (true === $commande->isEstRegularise()) {
            return 'REGULARISEE';
        }

        if ($commande->estEnAttenteDeRegularisation()) {
            return 'AUTO_EN_ATTENTE_REGULARISATION';
        }

        return 'SANS_OBJET';
    }

    /**
     * Liste des magasins sélectionnables dans le formulaire de filtre :
     * tous pour un administrateur, uniquement ceux du périmètre sinon — même
     * patron que `EntreeStockController::magasinsVisiblesPar()`.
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

    /**
     * `date_debut` interprété comme le tout début de la journée (00:00:00) —
     * même patron que `EntreeStockController::parseDateDebutDeJournee()`.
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
     * `date_fin` interprété comme la toute fin de la journée (23:59:59) —
     * même patron que `EntreeStockController::parseFinDeJournee()`.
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

    /**
     * Même patron que `EntreeStockController::valeurOuNullQuery()` :
     * lecture d'un paramètre de query string (GET), jamais du corps POST —
     * cet écran n'a d'ailleurs aucun corps POST (lecture seule stricte).
     */
    private function valeurOuNullQuery(Request $request, string $champ): ?string
    {
        $valeur = $request->query->get($champ);

        return null === $valeur || '' === $valeur ? null : (string) $valeur;
    }
}
