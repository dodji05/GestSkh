<?php

declare(strict_types=1);

namespace App\Controller\Vente;

use App\Domain\Entity\BonLivraison;
use App\Domain\Entity\Commande;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\User;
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
     */
    #[Route('/ventes/recherche', name: 'vente_recherche_liste', methods: ['GET'])]
    public function liste(
        Request $request,
        CommandeRepository $commandeRepository,
        LigneCdeRepository $ligneCdeRepository,
        LigneBLRepository $ligneBLRepository,
        BonLivraisonRepository $bonLivraisonRepository,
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

        $client = null !== $idClientFiltre ? $clientRepository->find($idClientFiltre) : null;
        $magasin = null !== $idMagasinFiltre ? $magasinRepository->find($idMagasinFiltre) : null;

        $commandes = $commandeRepository->rechercherDocumentsVente(
            client: $client,
            magasin: $magasin,
            dateDebut: $this->parseDateDebutDeJournee($filtreDateDebut),
            dateFin: $this->parseFinDeJournee($filtreDateFin),
            numeroBonCommande: $numeroBonCommandeFiltre,
            numBonLivraisonOuFacture: $numBlOuFactureFiltre,
            perimetre: $perimetre,
        );

        $lignesResultat = [];
        foreach ($commandes as $commande) {
            $lignesResultat[] = [
                'commande' => $commande,
                'axeLivraison' => $this->axeLivraison($commande, $ligneCdeRepository, $ligneBLRepository, $bonLivraisonRepository),
                'axeRegularisation' => $this->axeRegularisation($commande),
            ];
        }

        $magasinsVisibles = $this->magasinsVisiblesPar($perimetre, $magasinRepository);

        $magasinsParId = [];
        foreach ($magasinsVisibles as $magasinVisible) {
            $magasinsParId[(string) $magasinVisible->getIdMagasin()] = $magasinVisible;
        }

        return $this->render('vente/recherche/liste.html.twig', [
            'lignesResultat' => $lignesResultat,
            'clients' => $clientRepository->findBy([], ['nom' => 'ASC']),
            'magasins' => $magasinsVisibles,
            'magasinsParId' => $magasinsParId,
            'filtreIdClient' => $idClientFiltre,
            'filtreIdMagasin' => $idMagasinFiltre,
            'filtreNumeroBonCommande' => $numeroBonCommandeFiltre,
            'filtreNumBlOuFacture' => $numBlOuFactureFiltre,
            'filtreDateDebut' => $filtreDateDebut,
            'filtreDateFin' => $filtreDateFin,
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
     */
    #[Route('/ventes/recherche/{id}', name: 'vente_recherche_detail', methods: ['GET'])]
    public function detail(
        string $id,
        CommandeRepository $commandeRepository,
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

        $auditLogsFusionnes = $auditLogRepository->trouverParEntiteEtId('Commande', (string) $commande->getIdCommande());

        $blsAvecDetails = [];
        foreach ($bonsLivraison as $bonLivraison) {
            $idBonLivraison = (string) $bonLivraison->getIdBonLivraison();

            $blsAvecDetails[] = [
                'bonLivraison' => $bonLivraison,
                'lignes' => $ligneBLRepository->trouverParBonLivraison($bonLivraison),
                'mouvements' => $mouvementStockRepository->trouverParDocumentSource('BON_LIVRAISON', $idBonLivraison),
            ];

            $auditLogsFusionnes = [
                ...$auditLogsFusionnes,
                ...$auditLogRepository->trouverParEntiteEtId('BonLivraison', $idBonLivraison),
            ];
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
            'axeLivraison' => $this->axeLivraison($commande, $ligneCdeRepository, $ligneBLRepository, $bonLivraisonRepository),
            'axeRegularisation' => $this->axeRegularisation($commande),
            'lignesCommande' => $lignesCommande,
            'blsAvecDetails' => $blsAvecDetails,
            'auditLogsFusionnes' => $auditLogsFusionnes,
        ]);
    }

    /**
     * Axe LIVRAISON (`docs/Lot1/03_Etats_Documents.md` §1.1) :
     * `ENREGISTREE` / `PARTIELLEMENT_LIVREE` / `TOTALEMENT_LIVREE`.
     *
     * Réutilise EXACTEMENT la même agrégation que la méthode privée
     * `CommandeRepository::estNonSoldee()` (Tâche 1, per produit distinct de
     * la commande : `quantiteCommandeeParProduit()` vs
     * `quantiteLivreeParProduit()`, toutes deux publiques sur
     * `LigneCdeRepository`/`LigneBLRepository`) — mais `estNonSoldee()` est
     * privée et ne distingue pas ENREGISTREE de PARTIELLEMENT_LIVREE (elle
     * ne répond qu'à « au moins un produit non soldé ? », pas « existe-t-il
     * seulement un BL ? »), donc ne peut pas être appelée telle quelle pour
     * ce calcul d'affichage à 3 valeurs. Aucune modification de
     * `CommandeRepository` (fondations Tâche 1, gelées pour cette tâche) :
     * ce calcul vit ici, dans le contrôleur, comme pur assemblage
     * d'affichage (CLAUDE.md règle 3 — ce n'est pas une règle RG-VTE
     * nouvelle, juste la mise en forme des trois états déjà DÉFINIS par la
     * doc à partir de données déjà exposées).
     */
    private function axeLivraison(
        Commande $commande,
        LigneCdeRepository $ligneCdeRepository,
        LigneBLRepository $ligneBLRepository,
        BonLivraisonRepository $bonLivraisonRepository,
    ): string {
        $bonsLivraison = $bonLivraisonRepository->findBy(['commande' => $commande]);

        if ([] === $bonsLivraison) {
            return 'ENREGISTREE';
        }

        $lignes = $ligneCdeRepository->findBy(['commande' => $commande]);

        $produitsDejaVus = [];
        $touteslesLignesSoldees = true;

        foreach ($lignes as $ligne) {
            $produit = $ligne->getProduit();

            if (null === $produit) {
                continue;
            }

            $idProduit = $produit->getIdProduit();

            if (isset($produitsDejaVus[$idProduit])) {
                continue;
            }

            $produitsDejaVus[$idProduit] = true;

            $commandee = $ligneCdeRepository->quantiteCommandeeParProduit($commande, $produit);
            $livree = $ligneBLRepository->quantiteLivreeParProduit($commande, $produit);

            if ($livree < $commandee) {
                $touteslesLignesSoldees = false;
            }
        }

        return $touteslesLignesSoldees ? 'TOTALEMENT_LIVREE' : 'PARTIELLEMENT_LIVREE';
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
