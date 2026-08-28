<?php

declare(strict_types=1);

namespace App\Controller\Edition;

use App\Domain\Entity\BonLivraison;
use App\Domain\Entity\Commande;
use App\Domain\Entity\EntreeStock;
use App\Domain\Entity\Inventaire;
use App\Domain\Entity\Produit;
use App\Domain\Entity\User;
use App\Domain\Service\PerimetreMagasinResolver;
use App\Infrastructure\Audit\Action;
use App\Infrastructure\Audit\AuditTrail;
use App\Infrastructure\Audit\AuditWriter;
use App\Infrastructure\Repository\BonLivraisonRepository;
use App\Infrastructure\Repository\CommandeRepository;
use App\Infrastructure\Repository\EntreeStockRepository;
use App\Infrastructure\Repository\InventaireRepository;
use App\Infrastructure\Repository\LigneBLRepository;
use App\Infrastructure\Repository\LigneCdeRepository;
use App\Infrastructure\Repository\LigneEntreStockRepository;
use App\Infrastructure\Repository\LigneInventaireRepository;
use App\Infrastructure\Repository\MagasinRepository;
use App\Infrastructure\Repository\ProduitRepository;
use App\Infrastructure\Repository\StockRepository;
use Dompdf\Dompdf;
use Dompdf\Options;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * UC-M8-01 — impression PDF des 4 documents métier (BC, BL, entrée de
 * stock, inventaire). Contrôleur volontairement MÉCANIQUE (CLAUDE.md règle
 * 3) : résolution par ID, cloisonnement (réutilisation STRICTE des
 * repositories/méthodes déjà écrits pour les écrans de détail existants,
 * aucune règle RG-* réinventée ici), rendu d'un template HTML dédié,
 * conversion PDF via `Dompdf`, audit `Action::IMPRESSION`. Ne touche JAMAIS
 * `Stock`/`MouvementStock` en écriture (CLAUDE.md règle 4).
 *
 * Permission : PAS de permission dédiée. Décision documentée (brief Tâche 2,
 * Constat de départ du plan M8) : la matrice des permissions
 * (docs/Lot3/10_Securite.md §2) n'exige aucune restriction stricte sur
 * l'impression — les 3 rôles y ont accès dès lors qu'ils sont connectés.
 * L'authentification (pas l'autorisation fine) est déjà garantie par le
 * pare-feu applicatif : `config/packages/security.yaml` §access_control
 * impose `IS_AUTHENTICATED_FULLY` sur `^/` (donc sur `/editions/...`) sans
 * exception PUBLIC_ACCESS pour ce préfixe — un utilisateur non connecté est
 * déjà redirigé vers `/login` avant d'atteindre ce contrôleur. Ajouter une
 * permission dédiée (ex. réutiliser `CONSULTER_DOCUMENTS_VENTE`) aurait en
 * outre le défaut sémantique de ne pas couvrir les 3 autres documents
 * (entrée de stock, inventaire) sous un seul nom cohérent — plutôt que
 * d'inventer une permission `IMPRIMER_*` non demandée par la matrice, ce
 * contrôleur s'appuie sur le cloisonnement par magasin (déjà strict,
 * `estVisiblePar()`/`peutVoirMagasin()`) comme SEULE barrière au-delà de
 * l'authentification, à l'identique de ce que ferait une permission ouverte
 * aux 3 rôles.
 *
 * Audit : `AuditTrail::construire()` suivi d'un `AuditWriter::enregistrer()`
 * (nouveau, `App\Infrastructure\Audit\AuditWriter` — simple `persist()`/
 * `flush()`, PAS le patron `beginTransaction()`/`commit()`/`rollBack()`
 * réservé aux opérations MÉTIER à écritures multiples liées, CLAUDE.md
 * règle 5). Le brief de la Tâche 2 suggérait un `persist()`/`flush()`
 * directement dans ce contrôleur (même famille que
 * `CreerInventaireUseCase::journaliserCreation()`, sans transaction métier à
 * englober ici) — mais `tests/Architecture/ArchitectureRulesTest.php`
 * (AR-01/AR-02, déjà présents dans la suite) interdisent STRICTEMENT à tout
 * contrôleur d'injecter le gestionnaire d'entités Doctrine ou d'appeler la
 * méthode de flush de ce dernier, même pour une écriture d'audit triviale.
 * `AuditWriter` (même patron que `SecurityAuditSubscriber`, hors
 * `src/Controller`) porte ce `persist()`/`flush()` à la place du
 * contrôleur, qui ne voit donc plus jamais ce type Doctrine.
 */
final class ImpressionController extends AbstractController
{
    /**
     * Mise en page provisoire (voir docblock des 4 templates) : dompdf sans
     * ressources distantes (`isRemoteEnabled = false`), CSS inline dans
     * chaque template. Facteur commun à ce stade uniquement l'instanciation
     * de `Dompdf`/`Options` — pas de sur-ingénierie pour 4 usages
     * quasi identiques (brief), le rendu HTML lui-même reste dans 4
     * templates distincts, un par type de document.
     */
    private function nouveauDompdf(): Dompdf
    {
        $options = new Options();
        $options->set('isRemoteEnabled', false);

        return new Dompdf($options);
    }

    #[Route('/editions/bon-commande/{id}/imprimer', name: 'edition_imprimer_bon_commande', methods: ['GET'])]
    public function imprimerBonCommande(
        string $id,
        CommandeRepository $commandeRepository,
        LigneCdeRepository $ligneCdeRepository,
        MagasinRepository $magasinRepository,
        PerimetreMagasinResolver $perimetreMagasinResolver,
        AuditTrail $auditTrail,
        AuditWriter $auditWriter,
    ): Response {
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

        $lignes = $ligneCdeRepository->findBy(['commande' => $commande], ['idLigneCommande' => 'ASC']);
        $magasin = null !== $commande->getIdMagasin() ? $magasinRepository->find($commande->getIdMagasin()) : null;

        $dompdf = $this->nouveauDompdf();
        $dompdf->loadHtml($this->renderView('edition/impression/bon-commande.html.twig', [
            'commande' => $commande,
            'lignes' => $lignes,
            'magasin' => $magasin,
        ]));
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        // Ronde de correction 1 (revue finale) : marquer readOnly le
        // document ET chaque ligne chargée AVANT l'appel à `enregistrer()`
        // ci-dessous — même patron que `StockRepository::trouverEtatStockPourMagasins()`,
        // cf. docblock d'`AuditWriter::markReadOnly()`.
        $auditWriter->markReadOnly($commande);
        foreach ($lignes as $ligne) {
            $auditWriter->markReadOnly($ligne);
        }

        $entree = $auditTrail->construire(
            action: Action::IMPRESSION,
            utilisateur: $utilisateur->getUserIdentifier(),
            application: 'SYMFONY',
            entite: 'Commande',
            idEntite: (string) $commande->getIdCommande(),
            numDocument: $commande->getNumeroBonCommande(),
            idMagasin: $commande->getIdMagasin(),
        );
        $auditWriter->enregistrer($entree);

        return new Response($dompdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="bon-commande-'.($commande->getNumeroBonCommande() ?? $commande->getIdCommande()).'.pdf"',
        ]);
    }

    #[Route('/editions/bon-livraison/{id}/imprimer', name: 'edition_imprimer_bon_livraison', methods: ['GET'])]
    public function imprimerBonLivraison(
        string $id,
        BonLivraisonRepository $bonLivraisonRepository,
        CommandeRepository $commandeRepository,
        LigneBLRepository $ligneBLRepository,
        MagasinRepository $magasinRepository,
        PerimetreMagasinResolver $perimetreMagasinResolver,
        AuditTrail $auditTrail,
        AuditWriter $auditWriter,
    ): Response {
        $bonLivraison = $bonLivraisonRepository->find($id);

        if (!$bonLivraison instanceof BonLivraison) {
            throw $this->createNotFoundException('Bon de livraison introuvable.');
        }

        $commande = $bonLivraison->getCommande();

        if (!$commande instanceof Commande) {
            throw $this->createNotFoundException('Bon de livraison introuvable.');
        }

        /** @var User $utilisateur */
        $utilisateur = $this->getUser();
        $perimetre = $perimetreMagasinResolver->pour($utilisateur);

        if (!$commandeRepository->estVisiblePar($commande, $perimetre)) {
            throw $this->createNotFoundException('Bon de livraison introuvable.');
        }

        $lignes = $ligneBLRepository->trouverParBonLivraison($bonLivraison);
        $magasin = null !== $bonLivraison->getIdMagasin() ? $magasinRepository->find($bonLivraison->getIdMagasin()) : null;

        $dompdf = $this->nouveauDompdf();
        $dompdf->loadHtml($this->renderView('edition/impression/bon-livraison.html.twig', [
            'bonLivraison' => $bonLivraison,
            'commande' => $commande,
            'lignes' => $lignes,
            'magasin' => $magasin,
        ]));
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        // Ronde de correction 1 (revue finale) — même patron que ci-dessus :
        // cf. docblock d'`AuditWriter::markReadOnly()`. `$commande` est
        // également chargée en lecture ici (résolution du BL) : marquée
        // readOnly elle aussi pour éviter le même défaut sur Commande.
        $auditWriter->markReadOnly($bonLivraison);
        $auditWriter->markReadOnly($commande);
        foreach ($lignes as $ligne) {
            $auditWriter->markReadOnly($ligne);
        }

        $entree = $auditTrail->construire(
            action: Action::IMPRESSION,
            utilisateur: $utilisateur->getUserIdentifier(),
            application: 'SYMFONY',
            entite: 'BonLivraison',
            idEntite: (string) $bonLivraison->getIdBonLivraison(),
            numDocument: $bonLivraison->getNumBonLivraison(),
            idMagasin: $bonLivraison->getIdMagasin(),
        );
        $auditWriter->enregistrer($entree);

        return new Response($dompdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="bon-livraison-'.($bonLivraison->getNumBonLivraison() ?? $bonLivraison->getIdBonLivraison()).'.pdf"',
        ]);
    }

    #[Route('/editions/entree-stock/{id}/imprimer', name: 'edition_imprimer_entree_stock', methods: ['GET'])]
    public function imprimerEntreeStock(
        string $id,
        EntreeStockRepository $entreeStockRepository,
        LigneEntreStockRepository $ligneEntreStockRepository,
        MagasinRepository $magasinRepository,
        PerimetreMagasinResolver $perimetreMagasinResolver,
        AuditTrail $auditTrail,
        AuditWriter $auditWriter,
    ): Response {
        $entreeStock = $entreeStockRepository->find($id);

        if (!$entreeStock instanceof EntreeStock) {
            throw $this->createNotFoundException('Entrée de stock introuvable.');
        }

        /** @var User $utilisateur */
        $utilisateur = $this->getUser();
        $perimetre = $perimetreMagasinResolver->pour($utilisateur);

        if (!$perimetre->peutVoirMagasin((string) $entreeStock->getIdMagasin())) {
            throw $this->createNotFoundException('Entrée de stock introuvable.');
        }

        $lignes = $ligneEntreStockRepository->trouverParEntree($entreeStock);
        $magasin = null !== $entreeStock->getIdMagasin() ? $magasinRepository->find($entreeStock->getIdMagasin()) : null;

        $dompdf = $this->nouveauDompdf();
        $dompdf->loadHtml($this->renderView('edition/impression/entree-stock.html.twig', [
            'entreeStock' => $entreeStock,
            'lignes' => $lignes,
            'magasin' => $magasin,
        ]));
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        // Ronde de correction 1 (revue finale) — même patron : cf. docblock
        // d'`AuditWriter::markReadOnly()`.
        $auditWriter->markReadOnly($entreeStock);
        foreach ($lignes as $ligne) {
            $auditWriter->markReadOnly($ligne);
        }

        $entree = $auditTrail->construire(
            action: Action::IMPRESSION,
            utilisateur: $utilisateur->getUserIdentifier(),
            application: 'SYMFONY',
            entite: 'EntreeStock',
            idEntite: (string) $entreeStock->getIdEntreeStock(),
            numDocument: $entreeStock->getRefLivraison(),
            idMagasin: $entreeStock->getIdMagasin(),
        );
        $auditWriter->enregistrer($entree);

        return new Response($dompdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="entree-stock-'.($entreeStock->getRefLivraison() ?? $entreeStock->getIdEntreeStock()).'.pdf"',
        ]);
    }

    /**
     * Pas de vérification de statut ici — le template affiche déjà le
     * statut réel en en-tête (`templates/edition/impression/inventaire.html.twig`,
     * « Statut : {{ inventaire.statut }} »), un inventaire `EN_COURS`
     * imprimé s'auto-identifie donc comme non finalisé ; bloquer
     * l'impression retirerait la possibilité d'utiliser ce PDF comme
     * feuille de comptage papier. Choix examiné et confirmé par la revue
     * finale (ronde de correction 1) — gap déjà signalé par la Tâche 5,
     * volontairement laissé tel quel.
     */
    #[Route('/editions/inventaire/{id}/imprimer', name: 'edition_imprimer_inventaire', methods: ['GET'])]
    public function imprimerInventaire(
        string $id,
        InventaireRepository $inventaireRepository,
        LigneInventaireRepository $ligneInventaireRepository,
        PerimetreMagasinResolver $perimetreMagasinResolver,
        AuditTrail $auditTrail,
        AuditWriter $auditWriter,
    ): Response {
        $inventaire = $inventaireRepository->find($id);

        if (!$inventaire instanceof Inventaire) {
            throw $this->createNotFoundException('Inventaire introuvable.');
        }

        /** @var User $utilisateur */
        $utilisateur = $this->getUser();
        $perimetre = $perimetreMagasinResolver->pour($utilisateur);

        $idMagasin = $inventaire->getMagasin()?->getIdMagasin();

        if (null === $idMagasin || !$perimetre->peutVoirMagasin($idMagasin)) {
            throw $this->createNotFoundException('Inventaire introuvable.');
        }

        $lignes = $ligneInventaireRepository->trouverParInventaire($inventaire);

        $dompdf = $this->nouveauDompdf();
        $dompdf->loadHtml($this->renderView('edition/impression/inventaire.html.twig', [
            'inventaire' => $inventaire,
            'lignes' => $lignes,
        ]));
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        // Ronde de correction 1 (revue finale) — même patron : cf. docblock
        // d'`AuditWriter::markReadOnly()`.
        $auditWriter->markReadOnly($inventaire);
        foreach ($lignes as $ligne) {
            $auditWriter->markReadOnly($ligne);
        }

        $entree = $auditTrail->construire(
            action: Action::IMPRESSION,
            utilisateur: $utilisateur->getUserIdentifier(),
            application: 'SYMFONY',
            entite: 'Inventaire',
            idEntite: (string) $inventaire->getIdInventaire(),
            numDocument: $inventaire->getNumInventaire(),
            idMagasin: $idMagasin,
        );
        $auditWriter->enregistrer($entree);

        return new Response($dompdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="inventaire-'.($inventaire->getNumInventaire() ?? $inventaire->getIdInventaire()).'.pdf"',
        ]);
    }

    /**
     * Impression PDF d'une sélection libre de produits (demande du porteur
     * de projet, 2026-08-28) — DIFFÈRE des 4 impressions ci-dessus sur deux
     * points, tous deux assumés et documentés dans la spec de ce lot
     * (docs/superpowers/specs/2026-08-28-produits-stock-mouvements-impression-design.md
     * §3) :
     * - POST (pas GET) : la sélection vient du corps de la requête
     *   (`ids_produits`), pas d'un `{id}` unique dans l'URL.
     * - AUCUN audit `Action::IMPRESSION` : il n'y a pas de document source
     *   unique (`IDDocumentSource`) sur lequel l'accrocher, juste une
     *   sélection ad hoc de produits — écart délibéré par rapport au patron
     *   des 4 impressions de documents.
     *
     * Cloisonnement : jamais confiance aux IDs postés — chaque produit
     * résolu est revérifié contre le périmètre magasin de l'utilisateur ;
     * un produit hors périmètre est silencieusement exclu (jamais une
     * fuite d'information sur son existence).
     */
    #[Route('/editions/produits/imprimer', name: 'edition_imprimer_produits', methods: ['POST'])]
    public function imprimerProduits(
        Request $request,
        ProduitRepository $produitRepository,
        StockRepository $stockRepository,
        PerimetreMagasinResolver $perimetreMagasinResolver,
    ): Response {
        if (!$this->isCsrfTokenValid('produits-imprimer', (string) $request->request->get('_csrf_token'))) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }

        $ids = array_map(strval(...), array_keys($request->request->all('ids_produits')));

        if ([] === $ids) {
            $this->addFlash('warning', 'Sélectionnez au moins un produit avant d\'imprimer.');

            return $this->redirectToRoute('produit_liste');
        }

        $produitsCandidats = $produitRepository->trouverParIdentifiants($ids);

        /** @var User $utilisateur */
        $utilisateur = $this->getUser();
        $perimetre = $perimetreMagasinResolver->pour($utilisateur);

        $produits = array_values(array_filter(
            $produitsCandidats,
            static function (Produit $produit) use ($perimetre): bool {
                $idMagasin = $produit->getMagasin()?->getIdMagasin();

                return null !== $idMagasin && $perimetre->peutVoirMagasin($idMagasin);
            },
        ));

        if ([] === $produits) {
            $this->addFlash('warning', 'Aucun produit valide sélectionné.');

            return $this->redirectToRoute('produit_liste');
        }

        // Revue finale (finding mineur #3) : `trouverParIdentifiants()` trie
        // par IDProduit ASC, la liste à l'écran est triée par référence ASC —
        // ré-aligner l'ordre du PDF sur l'écran.
        usort($produits, static fn (Produit $a, Produit $b): int => ($a->getReference() ?? '') <=> ($b->getReference() ?? ''));

        $stocks = $stockRepository->trouverQuantitesParProduits($produits);

        $dompdf = $this->nouveauDompdf();
        $dompdf->loadHtml($this->renderView('edition/impression/produits.html.twig', [
            'produits' => $produits,
            'stocks' => $stocks,
            'dateImpression' => new \DateTimeImmutable(),
        ]));
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        return new Response($dompdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="liste-produits.pdf"',
        ]);
    }
}
