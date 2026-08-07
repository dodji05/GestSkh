<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerModifierProduitCommande;
use App\Application\Command\LigneEntreeStockCommande;
use App\Application\Command\SaisirEntreeStockCommande;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Application\UseCase\ModifierAnnulerEntreeStockUseCase;
use App\Application\UseCase\SaisirEntreeStockUseCase;
use App\Domain\Entity\EntreeStock;
use App\Domain\Entity\Fournisseur;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Exception\AnnulationEntreeImpossibleException;
use App\Domain\Exception\LigneRequiseException;
use App\Domain\Service\DemandeMouvement;
use App\Domain\Service\GestionnaireStock;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * UC-M3-02 (Tâche 3 du plan M3) — modifier ou annuler une entrée de stock
 * validée, contre la vraie base, le vrai `GestionnaireStock` et la vraie
 * table `AuditLog`. Première mise en œuvre réelle, dans le projet, du
 * patron « snapshot → annulation → suppression physique → [recréation] »
 * documenté par CLAUDE.md pour le BL (M4, pas encore construit).
 *
 * ISOLATION — même patron que `SaisirEntreeStockUseCaseTest` : chaque test
 * s'exécute dans une transaction DBAL ouverte par setUp() et annulée par
 * tearDown().
 *
 * Couverture exhaustive hors périmètre (Tâche 6 dédiée) : ce fichier prouve
 * le socle — cas nominal T22 (annulation pure), cas nominal T21
 * (modification), et RG-APP-07 (refus, stock déjà insuffisant).
 */
final class ModifierAnnulerEntreeStockUseCaseTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private SaisirEntreeStockUseCase $saisirUseCase;

    private ModifierAnnulerEntreeStockUseCase $useCase;

    private CreerModifierProduitUseCase $creerProduitUseCase;

    private GestionnaireStock $gestionnaireStock;

    private Magasin $magasin1;

    private Fournisseur $fournisseur;

    private int $compteur = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->saisirUseCase = self::getContainer()->get(SaisirEntreeStockUseCase::class);
        $this->useCase = self::getContainer()->get(ModifierAnnulerEntreeStockUseCase::class);
        $this->creerProduitUseCase = self::getContainer()->get(CreerModifierProduitUseCase::class);
        $this->gestionnaireStock = self::getContainer()->get(GestionnaireStock::class);

        $this->connection->beginTransaction();

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        $this->magasin1 = $magasin1;

        $fournisseur = new Fournisseur();
        $fournisseur->setNomFournisseur('Fournisseur de test UC-M3-02');
        $this->entityManager->persist($fournisseur);
        $this->entityManager->flush();
        $this->fournisseur = $fournisseur;
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    /**
     * T22 — annulation pure : le stock revient à son niveau d'avant
     * l'entrée, l'entrée et sa ligne sont physiquement supprimées, un
     * mouvement ANNULATION_APPROVISIONNEMENT (sens S) est écrit avec le
     * NumDocumentSource de l'entrée d'origine, et un audit SUPPRESSION
     * capture le snapshot complet.
     */
    public function testUneAnnulationPureRestockeEtSupprimeLEntree(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $refLivraison = $this->refLivraisonJetable();

        $entreeStock = $this->saisirEntree($produit, $refLivraison, '25');
        $idEntree = $entreeStock->getIdEntreeStock();

        $stockApresSaisie = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame('25', (string) $stockApresSaisie);

        $resultat = $this->useCase->execute($entreeStock, null, 'testeur.uc-m3-02');

        self::assertNull($resultat->nouvelleEntreeStock, 'T22 : aucune nouvelle entrée ne doit être créée.');

        $stockApresAnnulation = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame('0', (string) $stockApresAnnulation, 'Le stock doit revenir à son niveau initial.');

        $entreeEncore = $this->connection->fetchAssociative(
            'SELECT `IDEntréeStock` FROM `EntréeStock` WHERE `IDEntréeStock` = ?',
            [$idEntree],
        );
        self::assertFalse($entreeEncore, 'L\'entrée doit avoir été physiquement supprimée.');

        $lignesEncore = $this->connection->fetchAllAssociative(
            'SELECT * FROM LigneEntreStock WHERE `IDEntréeStock` = ?',
            [$idEntree],
        );
        self::assertCount(0, $lignesEncore, 'Les lignes doivent avoir été physiquement supprimées.');

        $mouvementsAnnulation = $this->connection->fetchAllAssociative(
            'SELECT * FROM MouvementStock WHERE IDProduit = ? AND TypeMouvement = ?',
            [$produit->getIdProduit(), 'ANNULATION_APPROVISIONNEMENT'],
        );
        self::assertCount(1, $mouvementsAnnulation);
        self::assertSame('S', $mouvementsAnnulation[0]['Sens']);
        self::assertSame('25', (string) $mouvementsAnnulation[0]['Quantité']);
        self::assertSame('SYMFONY', $mouvementsAnnulation[0]['Application'], 'CLAUDE.md règle 7 : signé SYMFONY.');
        self::assertSame(
            $refLivraison,
            $mouvementsAnnulation[0]['NumDocumentSource'],
            'NumDocumentSource doit survivre à la suppression du document (CLAUDE.md).',
        );
        // I-1 (revue finale M3) : `Origine` doit rester dans le domaine
        // contractuel MANUEL/AUTO/MIGRATION.
        self::assertSame('MANUEL', $mouvementsAnnulation[0]['Origine']);
        // I-2 (revue finale M3) : le fournisseur doit être figé sur le
        // mouvement d'annulation AVANT la suppression physique de l'entrée
        // — seule trace exploitable côté stock une fois l'entrée disparue.
        self::assertSame('FOURNISSEUR', $mouvementsAnnulation[0]['TypeTiers']);
        self::assertSame($this->fournisseur->getIdFournisseur(), (string) $mouvementsAnnulation[0]['IDTiers']);
        self::assertSame($this->fournisseur->getNomFournisseur(), $mouvementsAnnulation[0]['NomTiers']);

        $auditsSuppression = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Entite = ? AND IDEntite = ? AND Action = ?',
            ['EntreeStock', $idEntree, 'SUPPRESSION'],
        );
        self::assertCount(1, $auditsSuppression, 'Exactement une entrée SUPPRESSION doit capturer le snapshot.');
        self::assertNotNull($auditsSuppression[0]['AnciennesValeurs'], 'Le snapshot doit être non vide.');
        self::assertStringContainsString($refLivraison, (string) $auditsSuppression[0]['AnciennesValeurs']);
    }

    /**
     * T21 — modification : l'ancienne entrée disparaît, une nouvelle est
     * recréée avec les nouvelles valeurs (même référence de livraison
     * réutilisée sans conflit d'unicité), et le stock net reflète les DEUX
     * mouvements (annulation de l'ancienne quantité, puis approvisionnement
     * de la nouvelle) dans la MÊME transaction.
     */
    public function testUneModificationRecreeLEntreeAvecLesNouvellesValeurs(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $refLivraison = $this->refLivraisonJetable();
        $autreFournisseur = new Fournisseur();
        $autreFournisseur->setNomFournisseur('Second fournisseur UC-M3-02');
        $this->entityManager->persist($autreFournisseur);
        $this->entityManager->flush();

        $entreeStock = $this->saisirEntree($produit, $refLivraison, '10');
        $ancienId = $entreeStock->getIdEntreeStock();

        $nouvellesValeurs = new SaisirEntreeStockCommande(
            idMagasin: $this->magasin1->getIdMagasin(),
            idFournisseur: $autreFournisseur->getIdFournisseur(),
            refLivraison: $refLivraison,
            dateAppro: new \DateTimeImmutable('2026-02-01'),
            lignes: [new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: '18')],
        );

        $resultat = $this->useCase->execute($entreeStock, $nouvellesValeurs, 'testeur.uc-m3-02');

        self::assertNotNull($resultat->nouvelleEntreeStock, 'T21 : une nouvelle entrée doit être créée.');
        $nouvelId = $resultat->nouvelleEntreeStock->getIdEntreeStock();
        self::assertNotSame($ancienId, $nouvelId, 'La nouvelle entrée doit porter un IDENTIFIANT différent (recréation, pas UPDATE).');
        self::assertSame($refLivraison, $resultat->nouvelleEntreeStock->getRefLivraison(), 'RefLivraison réutilisée sans conflit.');
        self::assertSame($autreFournisseur->getIdFournisseur(), $resultat->nouvelleEntreeStock->getFournisseur()?->getIdFournisseur());

        $ancienneEncore = $this->connection->fetchAssociative(
            'SELECT `IDEntréeStock` FROM `EntréeStock` WHERE `IDEntréeStock` = ?',
            [$ancienId],
        );
        self::assertFalse($ancienneEncore, 'L\'ancienne entrée doit avoir été physiquement supprimée.');

        $nouvelleLigne = $this->connection->fetchAssociative(
            'SELECT * FROM LigneEntreStock WHERE `IDEntréeStock` = ?',
            [$nouvelId],
        );
        self::assertNotFalse($nouvelleLigne);
        self::assertSame('18', (string) $nouvelleLigne['Quantité']);

        // Stock final : 0 (initial) + 10 (saisie d'origine) - 10 (annulation) + 18 (nouvel approvisionnement) = 18.
        $stockFinal = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame('18', (string) $stockFinal);

        $mouvementApprovisionnement = $this->connection->fetchAllAssociative(
            'SELECT * FROM MouvementStock WHERE IDProduit = ? AND TypeMouvement = ? AND IDDocumentSource = ?',
            [$produit->getIdProduit(), 'APPROVISIONNEMENT', $nouvelId],
        );
        self::assertCount(1, $mouvementApprovisionnement, 'Le nouveau mouvement doit référencer la NOUVELLE entrée.');
        self::assertSame('18', (string) $mouvementApprovisionnement[0]['Quantité']);
    }

    /**
     * RG-APP-07 — le stock du produit a été réduit par un mouvement
     * intermédiaire (une livraison, ici simulée directement via
     * `GestionnaireStock`) sous la quantité de la ligne à annuler : refus
     * avec le message exact, RIEN n'est écrit (ni snapshot, ni mouvement, ni
     * suppression).
     */
    public function testUneAnnulationEstRefuseeSiLeStockNeSuffitPlus(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $refLivraison = $this->refLivraisonJetable();

        $entreeStock = $this->saisirEntree($produit, $refLivraison, '10');
        $idEntree = $entreeStock->getIdEntreeStock();

        // Simule une livraison de 6 unités entre-temps : il ne reste que 4 en
        // stock, insuffisant pour absorber le retrait de 10 qu'exigerait
        // l'annulation de l'entrée.
        $this->gestionnaireStock->enregistrerMouvements([
            new DemandeMouvement(
                produit: $produit,
                sens: 'S',
                quantite: '6',
                typeMouvement: 'LIVRAISON',
                origine: 'TEST',
                application: 'SYMFONY',
                typeDocumentSource: 'BON_LIVRAISON',
            ),
        ]);

        try {
            $this->useCase->execute($entreeStock, null, 'testeur.uc-m3-02');
            self::fail('AnnulationEntreeImpossibleException attendue.');
        } catch (AnnulationEntreeImpossibleException $exception) {
            self::assertSame(
                sprintf(
                    "Impossible d'annuler : %s n'a plus que %s en stock sur %s à retirer. Utilisez une compensation.",
                    $produit->getReference(),
                    '4',
                    '10',
                ),
                $exception->getMessage(),
            );
        }

        $entreeEncore = $this->connection->fetchAssociative(
            'SELECT `IDEntréeStock` FROM `EntréeStock` WHERE `IDEntréeStock` = ?',
            [$idEntree],
        );
        self::assertNotFalse($entreeEncore, 'RG-APP-07 refusée : l\'entrée ne doit PAS avoir été supprimée.');

        $auditsSuppression = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Entite = ? AND IDEntite = ? AND Action = ?',
            ['EntreeStock', $idEntree, 'SUPPRESSION'],
        );
        self::assertCount(0, $auditsSuppression, 'Aucun snapshot ne doit avoir été écrit (rien n\'est écrit, décision #7).');

        $mouvementsAnnulation = $this->connection->fetchAllAssociative(
            'SELECT * FROM MouvementStock WHERE IDProduit = ? AND TypeMouvement = ?',
            [$produit->getIdProduit(), 'ANNULATION_APPROVISIONNEMENT'],
        );
        self::assertCount(0, $mouvementsAnnulation, 'Aucun mouvement d\'annulation ne doit avoir été écrit.');

        $stock = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame('4', (string) $stock, 'Le stock ne doit pas avoir bougé davantage.');
    }

    /**
     * T21 (complément Tâche 6) — mêmes vérifications que
     * `testUneModificationRecreeLEntreeAvecLesNouvellesValeurs`, mais avec
     * DEUX lignes (deux produits) plutôt qu'une seule, pour prouver que le
     * mécanisme scale, et avec la vérification EXPLICITE de la continuité de
     * `IDDocumentSource`/`NumDocumentSource` à travers la suppression : les
     * mouvements `ANNULATION_APPROVISIONNEMENT` doivent porter
     * `IDDocumentSource = ancienId` (l'entrée disparue) et les mouvements
     * `APPROVISIONNEMENT` de la recréation `IDDocumentSource = nouvelId` —
     * ce que ni `testUneModificationRecreeLEntreeAvecLesNouvellesValeurs`
     * (une seule ligne, ne vérifie pas le mouvement d'annulation) ni T22
     * (pas de recréation) ne couvrent.
     */
    public function testUneModificationAvecPlusieursLignesRecreeTousLesMouvementsEtLIdentifiantDeDocumentSource(): void
    {
        $produitA = $this->creerProduitJetable($this->magasin1);
        $produitB = $this->creerProduitJetable($this->magasin1);
        $refLivraison = $this->refLivraisonJetable();

        $commandeInitiale = new SaisirEntreeStockCommande(
            idMagasin: $this->magasin1->getIdMagasin(),
            idFournisseur: $this->fournisseur->getIdFournisseur(),
            refLivraison: $refLivraison,
            dateAppro: new \DateTimeImmutable('2026-01-15'),
            lignes: [
                new LigneEntreeStockCommande(idProduit: $produitA->getIdProduit(), quantite: '7'),
                new LigneEntreeStockCommande(idProduit: $produitB->getIdProduit(), quantite: '9'),
            ],
        );
        $entreeStock = $this->saisirUseCase->execute($commandeInitiale, 'testeur.uc-m3-02')->entreeStock;
        $ancienId = $entreeStock->getIdEntreeStock();

        $nouvellesValeurs = new SaisirEntreeStockCommande(
            idMagasin: $this->magasin1->getIdMagasin(),
            idFournisseur: $this->fournisseur->getIdFournisseur(),
            refLivraison: $refLivraison,
            dateAppro: new \DateTimeImmutable('2026-02-01'),
            lignes: [
                new LigneEntreeStockCommande(idProduit: $produitA->getIdProduit(), quantite: '3'),
                new LigneEntreeStockCommande(idProduit: $produitB->getIdProduit(), quantite: '12'),
            ],
        );

        $resultat = $this->useCase->execute($entreeStock, $nouvellesValeurs, 'testeur.uc-m3-02');
        $nouvelId = $resultat->nouvelleEntreeStock?->getIdEntreeStock();
        self::assertNotNull($nouvelId);
        self::assertNotSame($ancienId, $nouvelId);

        $nouvellesLignes = $this->connection->fetchAllAssociative(
            'SELECT * FROM LigneEntreStock WHERE `IDEntréeStock` = ?',
            [$nouvelId],
        );
        self::assertCount(2, $nouvellesLignes, 'Les DEUX lignes de la recréation doivent être présentes.');

        // Un mouvement ANNULATION_APPROVISIONNEMENT par ancienne ligne,
        // rattaché à l'ANCIENNE entrée (IDDocumentSource = ancienId), avec la
        // référence de livraison capturée AVANT suppression (NumDocumentSource).
        foreach ([['produit' => $produitA, 'quantite' => '7'], ['produit' => $produitB, 'quantite' => '9']] as $attendu) {
            $mouvementsAnnulation = $this->connection->fetchAllAssociative(
                'SELECT * FROM MouvementStock WHERE IDProduit = ? AND TypeMouvement = ? AND IDDocumentSource = ?',
                [$attendu['produit']->getIdProduit(), 'ANNULATION_APPROVISIONNEMENT', $ancienId],
            );
            self::assertCount(
                1,
                $mouvementsAnnulation,
                sprintf('Un mouvement ANNULATION_APPROVISIONNEMENT rattaché à l\'ANCIENNE entrée (%s) est attendu pour %s.', $ancienId, $attendu['produit']->getReference()),
            );
            self::assertSame($attendu['quantite'], (string) $mouvementsAnnulation[0]['Quantité']);
            self::assertSame('S', $mouvementsAnnulation[0]['Sens']);
            self::assertSame(
                $refLivraison,
                $mouvementsAnnulation[0]['NumDocumentSource'],
                'NumDocumentSource doit survivre à la suppression du document (CLAUDE.md).',
            );
        }

        // Un mouvement APPROVISIONNEMENT par nouvelle ligne, rattaché à la
        // NOUVELLE entrée (IDDocumentSource = nouvelId) — la même
        // NumDocumentSource (RefLivraison réutilisée) prouve la continuité à
        // travers la suppression/recréation.
        foreach ([['produit' => $produitA, 'quantite' => '3'], ['produit' => $produitB, 'quantite' => '12']] as $attendu) {
            $mouvementsAppro = $this->connection->fetchAllAssociative(
                'SELECT * FROM MouvementStock WHERE IDProduit = ? AND TypeMouvement = ? AND IDDocumentSource = ?',
                [$attendu['produit']->getIdProduit(), 'APPROVISIONNEMENT', $nouvelId],
            );
            self::assertCount(
                1,
                $mouvementsAppro,
                sprintf('Un mouvement APPROVISIONNEMENT rattaché à la NOUVELLE entrée (%s) est attendu pour %s.', $nouvelId, $attendu['produit']->getReference()),
            );
            self::assertSame($attendu['quantite'], (string) $mouvementsAppro[0]['Quantité']);
            self::assertSame('E', $mouvementsAppro[0]['Sens']);
            self::assertSame($refLivraison, $mouvementsAppro[0]['NumDocumentSource']);
        }

        // Stock net par produit : 0 initial + ancienne quantité - ancienne
        // quantité (annulation) + nouvelle quantité (recréation).
        $stockA = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produitA->getIdProduit()]);
        self::assertSame('3', (string) $stockA);
        $stockB = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produitB->getIdProduit()]);
        self::assertSame('12', (string) $stockB);
    }

    /**
     * Snapshot d'audit `SUPPRESSION` (Tâche 6) — le brief exige une
     * vérification du contenu JSON COMPLET (en-tête + TOUTES les lignes), pas
     * seulement de sa présence (`testUneAnnulationPureRestockeEtSupprimeLEntree`
     * ne vérifie qu'un `assertStringContainsString` sur la RefLivraison). Ici
     * on décode le JSON et on vérifie chaque champ de l'en-tête et les DEUX
     * lignes de l'entrée, snapshotées AVANT la suppression physique.
     */
    public function testLeSnapshotDauditSuppressionContientLenTeteEtToutesLesLignesEnJson(): void
    {
        $produitA = $this->creerProduitJetable($this->magasin1);
        $produitB = $this->creerProduitJetable($this->magasin1);
        $refLivraison = $this->refLivraisonJetable();

        $commande = new SaisirEntreeStockCommande(
            idMagasin: $this->magasin1->getIdMagasin(),
            idFournisseur: $this->fournisseur->getIdFournisseur(),
            refLivraison: $refLivraison,
            dateAppro: new \DateTimeImmutable('2026-03-10'),
            lignes: [
                new LigneEntreeStockCommande(idProduit: $produitA->getIdProduit(), quantite: '5'),
                new LigneEntreeStockCommande(idProduit: $produitB->getIdProduit(), quantite: '8'),
            ],
        );
        $entreeStock = $this->saisirUseCase->execute($commande, 'testeur.uc-m3-02')->entreeStock;
        $idEntree = $entreeStock->getIdEntreeStock();

        $this->useCase->execute($entreeStock, null, 'testeur.uc-m3-02');

        $audit = $this->connection->fetchAssociative(
            'SELECT * FROM AuditLog WHERE Entite = ? AND IDEntite = ? AND Action = ?',
            ['EntreeStock', $idEntree, 'SUPPRESSION'],
        );
        self::assertNotFalse($audit, 'Un audit SUPPRESSION doit exister.');
        self::assertSame('testeur.uc-m3-02', $audit['Utilisateur']);
        self::assertSame('SYMFONY', $audit['Application']);
        self::assertSame($refLivraison, $audit['NumDocument'], 'Le numéro de document doit être capturé dans l\'audit lui-même.');
        self::assertSame($this->magasin1->getIdMagasin(), (string) $audit['IDMagasin']);

        $snapshot = json_decode((string) $audit['AnciennesValeurs'], true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($snapshot);

        self::assertSame($this->fournisseur->getIdFournisseur(), (string) $snapshot['idFournisseur'], 'En-tête : fournisseur.');
        self::assertSame($refLivraison, $snapshot['refLivraison'], 'En-tête : RefLivraison.');
        self::assertSame('2026-03-10', $snapshot['dateAppro'], 'En-tête : date d\'approvisionnement.');
        self::assertSame($this->magasin1->getIdMagasin(), (string) $snapshot['idMagasin'], 'En-tête : magasin.');

        self::assertIsArray($snapshot['lignes']);
        self::assertCount(2, $snapshot['lignes'], 'Le snapshot doit capturer TOUTES les lignes, pas seulement la première.');

        $lignesParProduit = [];
        foreach ($snapshot['lignes'] as $ligne) {
            $lignesParProduit[(string) $ligne['idProduit']] = $ligne;
        }

        self::assertArrayHasKey((string) $produitA->getIdProduit(), $lignesParProduit);
        self::assertSame('5', (string) $lignesParProduit[(string) $produitA->getIdProduit()]['quantite']);
        self::assertSame($produitA->getReference(), $lignesParProduit[(string) $produitA->getIdProduit()]['reference']);

        self::assertArrayHasKey((string) $produitB->getIdProduit(), $lignesParProduit);
        self::assertSame('8', (string) $lignesParProduit[(string) $produitB->getIdProduit()]['quantite']);
        self::assertSame($produitB->getReference(), $lignesParProduit[(string) $produitB->getIdProduit()]['reference']);
    }

    /**
     * RG-APP-07 (complément Tâche 6) — le refus doit laisser l'entrée
     * INTACTE, pas seulement présente : ses lignes doivent elles aussi être
     * encore là, avec leurs quantités d'origine, ce que
     * `testUneAnnulationEstRefuseeSiLeStockNeSuffitPlus` ne vérifie pas
     * (il s'arrête à la présence de l'en-tête).
     */
    public function testUneAnnulationRefuseeNeToucheAucuneLigneDeLEntree(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $refLivraison = $this->refLivraisonJetable();

        $entreeStock = $this->saisirEntree($produit, $refLivraison, '10');
        $idEntree = $entreeStock->getIdEntreeStock();

        $this->gestionnaireStock->enregistrerMouvements([
            new DemandeMouvement(
                produit: $produit,
                sens: 'S',
                quantite: '6',
                typeMouvement: 'LIVRAISON',
                origine: 'TEST',
                application: 'SYMFONY',
                typeDocumentSource: 'BON_LIVRAISON',
            ),
        ]);

        try {
            $this->useCase->execute($entreeStock, null, 'testeur.uc-m3-02');
            self::fail('AnnulationEntreeImpossibleException attendue.');
        } catch (AnnulationEntreeImpossibleException) {
            // Attendu — c'est l'état final qui nous intéresse ici.
        }

        $lignesEncore = $this->connection->fetchAllAssociative(
            'SELECT * FROM LigneEntreStock WHERE `IDEntréeStock` = ?',
            [$idEntree],
        );
        self::assertCount(1, $lignesEncore, 'La ligne de l\'entrée refusée ne doit pas avoir bougé.');
        self::assertSame('10', (string) $lignesEncore[0]['Quantité'], 'La quantité d\'origine doit être inchangée.');
    }

    /**
     * I-3 (revue finale M3, scénario d'échec T21, le plus grave) : sur
     * l'écran de modification, l'utilisateur vide toutes les lignes et
     * soumet. AVANT le correctif, le use case déroulait intégralement :
     * RG-APP-07 OK → snapshot → annulation (déstockage RÉEL) → suppression
     * physique → recréation d'un en-tête SANS AUCUNE LIGNE, transaction
     * committée, aucune erreur. Après le correctif : `executeCoeur()` (appelé
     * par l'étape 5, recréation) refuse AVANT toute écriture propre à la
     * recréation, mais la transaction ENGLOBANTE (snapshot + annulation +
     * suppression déjà exécutés) doit être intégralement annulée (CLAUDE.md
     * règle 5, tout ou rien) : l'entrée d'origine, son stock et sa ligne
     * doivent ressortir INCHANGÉS.
     */
    public function testUneModificationSansAucuneLigneEstRefuseeEtNAnnuleRienDefinitivement(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $refLivraison = $this->refLivraisonJetable();

        $entreeStock = $this->saisirEntree($produit, $refLivraison, '25');
        $idEntree = $entreeStock->getIdEntreeStock();

        $stockApresSaisie = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame('25', (string) $stockApresSaisie);

        $nouvellesValeurs = new SaisirEntreeStockCommande(
            idMagasin: $this->magasin1->getIdMagasin(),
            idFournisseur: $this->fournisseur->getIdFournisseur(),
            refLivraison: $refLivraison,
            dateAppro: new \DateTimeImmutable('2026-02-01'),
            lignes: [],
        );

        try {
            $this->useCase->execute($entreeStock, $nouvellesValeurs, 'testeur.uc-m3-02');
            self::fail('LigneRequiseException attendue.');
        } catch (LigneRequiseException $exception) {
            self::assertSame('Une entrée doit comporter au moins une ligne.', $exception->getMessage());
        }

        // Rien n'a bougé : ni le stock (pas de déstockage réel), ni
        // l'entrée d'origine (pas de suppression physique persistée), ni sa
        // ligne — le rollback de la transaction englobante a tout défait.
        $stockApresTentative = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame('25', (string) $stockApresTentative, 'I-3/T21 : le stock ne doit pas avoir bougé (rollback intégral).');

        $entreeEncore = $this->connection->fetchAssociative(
            'SELECT `IDEntréeStock` FROM `EntréeStock` WHERE `IDEntréeStock` = ?',
            [$idEntree],
        );
        self::assertNotFalse($entreeEncore, 'I-3/T21 : l\'entrée d\'origine ne doit PAS avoir été supprimée définitivement.');

        $lignesEncore = $this->connection->fetchAllAssociative(
            'SELECT * FROM LigneEntreStock WHERE `IDEntréeStock` = ?',
            [$idEntree],
        );
        self::assertCount(1, $lignesEncore, 'I-3/T21 : la ligne d\'origine ne doit pas avoir disparu.');
        self::assertSame('25', (string) $lignesEncore[0]['Quantité']);

        $mouvementsAnnulation = $this->connection->fetchAllAssociative(
            'SELECT * FROM MouvementStock WHERE IDProduit = ? AND TypeMouvement = ?',
            [$produit->getIdProduit(), 'ANNULATION_APPROVISIONNEMENT'],
        );
        self::assertCount(0, $mouvementsAnnulation, 'I-3/T21 : aucun mouvement d\'annulation ne doit subsister après rollback.');

        $auditsSuppression = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Entite = ? AND IDEntite = ? AND Action = ?',
            ['EntreeStock', $idEntree, 'SUPPRESSION'],
        );
        self::assertCount(0, $auditsSuppression, 'I-3/T21 : aucun snapshot SUPPRESSION ne doit subsister après rollback.');
    }

    private function saisirEntree(Produit $produit, string $refLivraison, string $quantite): EntreeStock
    {
        $commande = new SaisirEntreeStockCommande(
            idMagasin: $this->magasin1->getIdMagasin(),
            idFournisseur: $this->fournisseur->getIdFournisseur(),
            refLivraison: $refLivraison,
            dateAppro: new \DateTimeImmutable('2026-01-15'),
            lignes: [new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: $quantite)],
        );

        return $this->saisirUseCase->execute($commande, 'testeur.uc-m3-02')->entreeStock;
    }

    private function refLivraisonJetable(): string
    {
        return sprintf('T3M%s%02d', substr(uniqid(), -12), $this->compteur++);
    }

    private function creerProduitJetable(Magasin $magasin): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('T3MP%s%02d', substr(uniqid(), -9), $this->compteur++),
            libelle: 'Produit jetable UC-M3-02',
            description: null,
            idMagasin: $magasin->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.uc-m3-02')->produit;
    }
}
