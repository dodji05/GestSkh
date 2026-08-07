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
