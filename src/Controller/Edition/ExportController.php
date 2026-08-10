<?php

declare(strict_types=1);

namespace App\Controller\Edition;

use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Entity\User;
use App\Domain\Service\PerimetreMagasin;
use App\Domain\Service\PerimetreMagasinResolver;
use App\Infrastructure\Audit\Action;
use App\Infrastructure\Audit\AuditTrail;
use App\Infrastructure\Audit\AuditWriter;
use App\Infrastructure\Repository\MagasinRepository;
use App\Infrastructure\Repository\MouvementStockRepository;
use App\Infrastructure\Repository\ProduitRepository;
use App\Infrastructure\Repository\StockRepository;
use App\Infrastructure\Security\Permission;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * UC-M8-02 — export tabulaire (CSV) de l'état de stock et des mouvements de
 * stock. Contrôleur volontairement MÉCANIQUE (CLAUDE.md règle 3) :
 * résolution/filtrage/formatage CSV/audit uniquement — aucune règle
 * métier. Lecture seule stricte (CLAUDE.md règle 4) : ni `GestionnaireStock`
 * ni écriture sur `Stock`/`MouvementStock`, uniquement les repositories déjà
 * figés par la Tâche 1 (`StockRepository::trouverEtatStockPourMagasins()`,
 * `MouvementStockRepository::rechercherParPeriode()`).
 *
 * Permission : `Permission::EXPORTER_DONNEES`, déjà câblée `ROLE_ADMIN` seul
 * (Tâche 1, `PermissionVoter`) — non modifiée ici. Conséquence pratique :
 * `$perimetre->estAdministrateur` sera TOUJOURS vrai pour un appelant qui
 * franchit `denyAccessUnlessGranted()` ci-dessous, puisque seul
 * `ROLE_ADMIN` détient cette permission aujourd'hui. On implémente
 * néanmoins le filtrage par périmètre EXACTEMENT comme les autres
 * contrôleurs cloisonnés (`magasinsVisiblesPar()`, `peutVoirMagasin()`) —
 * jamais un raccourci silencieux « admin only » — pour qu'un changement
 * futur de la matrice des permissions (ex. ouverture aux magasiniers) ne
 * laisse pas un cloisonnement cassé par supposition implicite.
 *
 * Audit : `Action::EXPORT` via `AuditTrail::construire()` +
 * `AuditWriter::enregistrer()` — même patron que `ImpressionController`
 * (Tâche 2, `Action::IMPRESSION`) : `tests/Architecture/ArchitectureRulesTest.php`
 * (AR-01/AR-02) interdit à tout contrôleur d'injecter
 * le gestionnaire d'entités Doctrine ou d'appeler la méthode de flush de ce dernier, y compris pour une
 * écriture d'audit triviale hors transaction métier. Le périmètre exporté
 * (filtres appliqués + nombre de lignes) est journalisé dans
 * `nouvellesValeurs`.
 *
 * Encodage CSV : séparateur `;` (convention FR/Excel FR, la virgule étant
 * le séparateur décimal — cf. brief). La connexion Doctrine est en
 * `charset=utf8mb4` explicite (`.env` / `.env.local`) : MySQL convertit
 * donc déjà, côté serveur, les colonnes historiques stockées en latin1 vers
 * de l'UTF-8 valide au moment de la lecture — aucune conversion `iconv`
 * n'est nécessaire côté PHP, les chaînes reçues sont déjà de l'UTF-8
 * correct. Le VRAI problème d'encodage constaté en testant l'ouverture
 * directe (double-clic) d'un CSV UTF-8 dans Excel sous Windows est
 * différent : Excel, sans indice explicite, présume un encodage ANSI/latin1
 * pour un CSV et affiche les caractères accentués sous forme de charabia
 * MÊME si le fichier est un UTF-8 parfaitement valide. Le correctif standard
 * est l'ajout d'un BOM UTF-8 (`\xEF\xBB\xBF`) en tête de flux, avant le
 * premier `fputcsv()` — c'est ce que fait `ecrireEnTeteBom()` ci-dessous.
 */
final class ExportController extends AbstractController
{
    #[Route('/editions/export/stock', name: 'edition_export_stock', methods: ['GET'])]
    public function exporterStock(
        Request $request,
        StockRepository $stockRepository,
        MagasinRepository $magasinRepository,
        PerimetreMagasinResolver $perimetreMagasinResolver,
        AuditTrail $auditTrail,
        AuditWriter $auditWriter,
    ): StreamedResponse {
        $this->denyAccessUnlessGranted(Permission::EXPORTER_DONNEES);

        /** @var User $utilisateur */
        $utilisateur = $this->getUser();
        $perimetre = $perimetreMagasinResolver->pour($utilisateur);

        $idMagasinFiltre = $this->valeurOuNullQuery($request, 'id_magasin');
        $magasinsPourExport = $this->resoudreMagasinsPourExport(
            $idMagasinFiltre,
            $perimetre,
            $magasinRepository,
        );

        $lignesStock = $stockRepository->trouverEtatStockPourMagasins($magasinsPourExport);

        $reponse = new StreamedResponse(function () use ($lignesStock): void {
            $handle = fopen('php://output', 'w');
            $this->ecrireEnTeteBom($handle);
            fputcsv($handle, ['Référence', 'Libellé', 'Magasin', 'Quantité en stock'], ';', escape: '');

            foreach ($lignesStock as $stock) {
                $produit = $stock->getProduit();

                fputcsv($handle, [
                    $produit?->getReference(),
                    $produit?->getLibelle(),
                    $produit?->getMagasin()?->getNomMagasin(),
                    $stock->getQuantiteEnStock(),
                ], ';', escape: '');
            }

            fclose($handle);
        });
        $reponse->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $reponse->headers->set('Content-Disposition', 'attachment; filename="etat-stock-'.(new \DateTimeImmutable())->format('Y-m-d').'.csv"');

        $entree = $auditTrail->construire(
            action: Action::EXPORT,
            utilisateur: $utilisateur->getUserIdentifier(),
            application: 'SYMFONY',
            entite: 'Stock',
            idMagasin: $idMagasinFiltre,
            nouvellesValeurs: [
                'export' => 'etat_stock',
                'filtre_id_magasin' => $idMagasinFiltre,
                'nombre_lignes' => count($lignesStock),
            ],
        );
        $auditWriter->enregistrer($entree);

        return $reponse;
    }

    #[Route('/editions/export/mouvements', name: 'edition_export_mouvements', methods: ['GET'])]
    public function exporterMouvements(
        Request $request,
        MouvementStockRepository $mouvementStockRepository,
        MagasinRepository $magasinRepository,
        ProduitRepository $produitRepository,
        PerimetreMagasinResolver $perimetreMagasinResolver,
        AuditTrail $auditTrail,
        AuditWriter $auditWriter,
    ): StreamedResponse {
        $this->denyAccessUnlessGranted(Permission::EXPORTER_DONNEES);

        /** @var User $utilisateur */
        $utilisateur = $this->getUser();
        $perimetre = $perimetreMagasinResolver->pour($utilisateur);

        $filtreDateDebut = (string) $request->query->get('date_debut', '');
        $filtreDateFin = (string) $request->query->get('date_fin', '');
        $idMagasinFiltre = $this->valeurOuNullQuery($request, 'id_magasin');
        $idProduitFiltre = $this->valeurOuNullQuery($request, 'id_produit');

        $magasinsPourExport = $this->resoudreMagasinsPourExport(
            $idMagasinFiltre,
            $perimetre,
            $magasinRepository,
        );

        $produit = null !== $idProduitFiltre ? $produitRepository->find($idProduitFiltre) : null;

        $mouvements = $mouvementStockRepository->rechercherParPeriode(
            dateDebut: $this->parseDateDebutDeJournee($filtreDateDebut),
            dateFin: $this->parseFinDeJournee($filtreDateFin),
            magasinsVisibles: $magasinsPourExport,
            produit: $produit instanceof Produit ? $produit : null,
        );

        // Libellés de magasin pour l'affichage : résolus sur l'ENSEMBLE du
        // périmètre visible (pas seulement `$magasinsPourExport`, qui peut
        // être réduit à un seul magasin par le filtre) — ce sont deux
        // usages différents du même périmètre, l'un pour la requête, l'autre
        // pour le nommage des lignes du résultat.
        $magasinsParId = [];
        foreach ($this->magasinsVisiblesPar($perimetre, $magasinRepository) as $magasinVisible) {
            $magasinsParId[(string) $magasinVisible->getIdMagasin()] = $magasinVisible;
        }

        $reponse = new StreamedResponse(function () use ($mouvements, $magasinsParId): void {
            $handle = fopen('php://output', 'w');
            $this->ecrireEnTeteBom($handle);
            fputcsv($handle, ['Date', 'Type', 'Sens', 'Quantité', 'Produit', 'Magasin', 'Document source'], ';', escape: '');

            foreach ($mouvements as $mouvement) {
                $produitMouvement = $mouvement->getProduit();
                $magasinMouvement = $magasinsParId[$mouvement->getIdMagasin()] ?? null;

                fputcsv($handle, [
                    $mouvement->getSaisiLe()->format('Y-m-d H:i:s'),
                    $mouvement->getTypeMouvement(),
                    $mouvement->getSens(),
                    $mouvement->getQuantite(),
                    trim($produitMouvement->getReference().' - '.$produitMouvement->getLibelle(), ' -'),
                    $magasinMouvement?->getNomMagasin() ?? $mouvement->getIdMagasin(),
                    $mouvement->getNumDocumentSource(),
                ], ';', escape: '');
            }

            fclose($handle);
        });
        $reponse->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $reponse->headers->set('Content-Disposition', 'attachment; filename="mouvements-stock-'.(new \DateTimeImmutable())->format('Y-m-d').'.csv"');

        $entree = $auditTrail->construire(
            action: Action::EXPORT,
            utilisateur: $utilisateur->getUserIdentifier(),
            application: 'SYMFONY',
            entite: 'MouvementStock',
            idMagasin: $idMagasinFiltre,
            nouvellesValeurs: [
                'export' => 'mouvements_stock',
                'filtre_date_debut' => '' !== $filtreDateDebut ? $filtreDateDebut : null,
                'filtre_date_fin' => '' !== $filtreDateFin ? $filtreDateFin : null,
                'filtre_id_magasin' => $idMagasinFiltre,
                'filtre_id_produit' => $idProduitFiltre,
                'nombre_lignes' => count($mouvements),
            ],
        );
        $auditWriter->enregistrer($entree);

        return $reponse;
    }

    /**
     * BOM UTF-8 en tête de flux — cf. docblock de la classe : correctif
     * pour l'ouverture directe d'un CSV UTF-8 dans Excel Windows, qui sinon
     * présume un encodage ANSI et affiche les caractères accentués sous
     * forme de charabia.
     *
     * @param resource $handle
     */
    private function ecrireEnTeteBom($handle): void
    {
        fwrite($handle, "\xEF\xBB\xBF");
    }

    /**
     * Résout la liste des magasins sur lesquels porte l'export : le
     * périmètre complet de l'utilisateur, restreint au magasin
     * explicitement sélectionné le cas échéant — et ce magasin doit
     * lui-même faire partie du périmètre visible (même patron que
     * `EntreeStockController::verifierPerimetre()` : `createNotFoundException()`,
     * jamais un 403, pour ne pas confirmer l'existence d'un magasin hors
     * périmètre à l'appelant).
     *
     * @return list<Magasin>
     */
    private function resoudreMagasinsPourExport(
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
     * (`src/Controller/Inventaire/InventaireController.php:390`), reproduit
     * ici plutôt que factorisé : deux usages seulement, extraire un service
     * partagé pour ça serait de la sur-ingénierie (brief).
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
     * Même patron que `EntreeStockController::valeurOuNullQuery()`.
     */
    private function valeurOuNullQuery(Request $request, string $champ): ?string
    {
        $valeur = $request->query->get($champ);

        return null === $valeur || '' === $valeur ? null : (string) $valeur;
    }

    /**
     * Même patron que `EntreeStockController::parseDateDebutDeJournee()`.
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
     * Même patron que `EntreeStockController::parseFinDeJournee()` —
     * `date_fin` interprété comme la toute fin de la journée (23:59:59).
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
