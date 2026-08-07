<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerModifierProduitCommande;
use App\Application\Command\LigneEntreeStockCommande;
use App\Application\Command\SaisirEntreeStockCommande;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Application\UseCase\SaisirEntreeStockUseCase;
use App\Domain\Entity\Fournisseur;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Exception\FournisseurIntrouvableException;
use App\Domain\Exception\LigneRequiseException;
use App\Domain\Exception\MagasinObligatoireException;
use App\Domain\Exception\ProduitMagasinIncompatibleException;
use App\Domain\Exception\QuantiteInvalideException;
use App\Domain\Exception\RefLivraisonDejaUtiliseeException;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * UC-M3-01 (docs/Lot2/05_SFD, Tâche 2 du plan M3) — saisie d'une entrée de
 * stock, contre la vraie base, le vrai `GestionnaireStock` et la vraie table
 * `AuditLog`. Premier flux complet du projet où saisir un document métier
 * fait réellement bouger le stock.
 *
 * ISOLATION — même patron que `CreerModifierProduitUseCaseTest` : chaque test
 * s'exécute dans une transaction DBAL ouverte par setUp() et annulée par
 * tearDown(). `EntreeStock`, `LigneEntreStock`, `Stock`, `MouvementStock` et
 * `AuditLog` sont tous écrits par ce use case dans une seule transaction
 * Doctrine ; le rollback DBAL de tearDown() les annule ensemble.
 *
 * Couverture exhaustive de la matrice RG-APP hors périmètre (Tâche 5 dédiée) :
 * ce fichier prouve seulement le cas nominal, RG-APP-02/03/05 et
 * l'agrégation automatique des lignes (décision #3).
 */
final class SaisirEntreeStockUseCaseTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private SaisirEntreeStockUseCase $useCase;

    private CreerModifierProduitUseCase $creerProduitUseCase;

    private Magasin $magasin1;

    private Magasin $magasin2;

    private Fournisseur $fournisseur;

    private int $compteur = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->useCase = self::getContainer()->get(SaisirEntreeStockUseCase::class);
        $this->creerProduitUseCase = self::getContainer()->get(CreerModifierProduitUseCase::class);

        $this->connection->beginTransaction();

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        $magasin2 = $this->entityManager->getRepository(Magasin::class)->find('2');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        self::assertInstanceOf(Magasin::class, $magasin2, 'Précondition : le magasin 2 doit exister.');
        $this->magasin1 = $magasin1;
        $this->magasin2 = $magasin2;

        $fournisseur = new Fournisseur();
        $fournisseur->setNomFournisseur('Fournisseur de test UC-M3-01');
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
     * Cas nominal : l'entrée et sa ligne sont enregistrées, le stock du
     * produit augmente de la quantité saisie, un mouvement APPROVISIONNEMENT
     * (sens E) est écrit, et deux entrées d'audit distinctes sont produites
     * (CREATION sur EntreeStock, MOUVEMENT_STOCK sur le mouvement).
     */
    public function testUneSaisieNominaleEnregistreLEntreeLaLigneEtLeMouvementDeStock(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);

        $stockAvant = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame('0', (string) $stockAvant);

        $commande = new SaisirEntreeStockCommande(
            idMagasin: $this->magasin1->getIdMagasin(),
            idFournisseur: $this->fournisseur->getIdFournisseur(),
            refLivraison: $this->refLivraisonJetable(),
            dateAppro: new \DateTimeImmutable('2026-01-15'),
            lignes: [new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: '25')],
        );

        $resultat = $this->useCase->execute($commande, 'testeur.uc-m3-01');

        self::assertNotNull($resultat->entreeStock->getIdEntreeStock());
        self::assertSame($commande->refLivraison, $resultat->entreeStock->getRefLivraison());
        self::assertSame($this->magasin1->getIdMagasin(), $resultat->entreeStock->getIdMagasin());

        $ligne = $this->connection->fetchAssociative(
            'SELECT * FROM LigneEntreStock WHERE `IDEntréeStock` = ?',
            [$resultat->entreeStock->getIdEntreeStock()],
        );
        self::assertNotFalse($ligne, 'La ligne doit avoir été insérée.');
        self::assertSame('25', (string) $ligne['Quantité']);
        self::assertSame($produit->getReference(), $ligne['Référence'], 'Référence figée au moment de la saisie.');
        self::assertSame($produit->getLibelle(), $ligne['Libellé'], 'Libellé figé au moment de la saisie.');

        $stockApres = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame('25', (string) $stockApres);

        $mouvements = $this->connection->fetchAllAssociative(
            'SELECT * FROM MouvementStock WHERE IDProduit = ? AND TypeDocumentSource = ?',
            [$produit->getIdProduit(), 'ENTREE_STOCK'],
        );
        self::assertCount(1, $mouvements);
        self::assertSame('E', $mouvements[0]['Sens']);
        self::assertSame('APPROVISIONNEMENT', $mouvements[0]['TypeMouvement']);
        self::assertSame('25', (string) $mouvements[0]['Quantité']);
        self::assertSame('SYMFONY', $mouvements[0]['Application'], 'CLAUDE.md règle 7 : signé SYMFONY.');
        self::assertSame($commande->refLivraison, $mouvements[0]['NumDocumentSource']);
        // I-1 (revue finale M3) : `Origine` doit rester dans le domaine
        // contractuel MANUEL/AUTO/MIGRATION (docs/Lot3/14_Contrat_Interoperabilite_WinDev.md),
        // conformément au scénario S1 de la spécification MouvementStock.
        self::assertSame('MANUEL', $mouvements[0]['Origine']);
        // I-2 (revue finale M3) : TypeTiers/IDTiers/NomTiers = FOURNISSEUR/{id}/{nom},
        // scénario S1 (Approvisionnement, T20) de la spécification.
        self::assertSame('FOURNISSEUR', $mouvements[0]['TypeTiers']);
        self::assertSame($this->fournisseur->getIdFournisseur(), (string) $mouvements[0]['IDTiers']);
        self::assertSame($this->fournisseur->getNomFournisseur(), $mouvements[0]['NomTiers']);

        $auditsEntree = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Entite = ? AND IDEntite = ?',
            ['EntreeStock', $resultat->entreeStock->getIdEntreeStock()],
        );
        self::assertCount(1, $auditsEntree, 'Exactement une entrée CREATION doit être produite sur EntreeStock.');
        self::assertSame('CREATION', $auditsEntree[0]['Action']);
        self::assertSame('SYMFONY', $auditsEntree[0]['Application']);

        $auditsMouvement = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Entite = ? AND Action = ?',
            ['MouvementStock', 'MOUVEMENT_STOCK'],
        );
        self::assertNotEmpty($auditsMouvement, 'GestionnaireStock doit journaliser MOUVEMENT_STOCK automatiquement.');
    }

    /**
     * RG-APP-02 : magasin manquant, message exact, aucune écriture.
     */
    public function testUneSaisieSansMagasinEstRefusee(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);

        $commande = new SaisirEntreeStockCommande(
            idMagasin: null,
            idFournisseur: $this->fournisseur->getIdFournisseur(),
            refLivraison: $this->refLivraisonJetable(),
            dateAppro: new \DateTimeImmutable('2026-01-15'),
            lignes: [new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: '5')],
        );

        try {
            $this->useCase->execute($commande, 'testeur.uc-m3-01');
            self::fail('MagasinObligatoireException attendue.');
        } catch (MagasinObligatoireException $exception) {
            self::assertSame('Veuillez sélectionner un magasin.', $exception->getMessage());
        }

        $entree = $this->connection->fetchAssociative(
            'SELECT `IDEntréeStock` FROM `EntréeStock` WHERE RefLivraison = ?',
            [$commande->refLivraison],
        );
        self::assertFalse($entree, 'Aucune entrée ne doit avoir été insérée.');
    }

    /**
     * RG-APP-03 : une référence de livraison déjà utilisée est refusée,
     * message exact, aucune nouvelle écriture.
     */
    public function testUneRefLivraisonDejaUtiliseeEstRefusee(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $refLivraison = $this->refLivraisonJetable();

        $premiere = new SaisirEntreeStockCommande(
            idMagasin: $this->magasin1->getIdMagasin(),
            idFournisseur: $this->fournisseur->getIdFournisseur(),
            refLivraison: $refLivraison,
            dateAppro: new \DateTimeImmutable('2026-01-15'),
            lignes: [new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: '3')],
        );
        $this->useCase->execute($premiere, 'testeur.uc-m3-01');

        $seconde = new SaisirEntreeStockCommande(
            idMagasin: $this->magasin1->getIdMagasin(),
            idFournisseur: $this->fournisseur->getIdFournisseur(),
            refLivraison: $refLivraison,
            dateAppro: new \DateTimeImmutable('2026-01-16'),
            lignes: [new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: '7')],
        );

        try {
            $this->useCase->execute($seconde, 'testeur.uc-m3-01');
            self::fail('RefLivraisonDejaUtiliseeException attendue.');
        } catch (RefLivraisonDejaUtiliseeException $exception) {
            self::assertSame('Cette référence de livraison existe déjà.', $exception->getMessage());
        }

        $entrees = $this->connection->fetchAllAssociative(
            'SELECT `IDEntréeStock` FROM `EntréeStock` WHERE RefLivraison = ?',
            [$refLivraison],
        );
        self::assertCount(1, $entrees, 'La seconde saisie ne doit avoir rien inséré.');
    }

    /**
     * RG-APP-05 : un produit du MAUVAIS magasin est refusé, message exact
     * (nom du magasin de l'entrée), et rien n'est écrit — ni l'entrée, ni la
     * ligne, ni le mouvement (tout ou rien, CLAUDE.md règle 5).
     */
    public function testUnProduitDUnAutreMagasinEstRefuse(): void
    {
        $produitMagasin2 = $this->creerProduitJetable($this->magasin2);
        $refLivraison = $this->refLivraisonJetable();

        $commande = new SaisirEntreeStockCommande(
            idMagasin: $this->magasin1->getIdMagasin(),
            idFournisseur: $this->fournisseur->getIdFournisseur(),
            refLivraison: $refLivraison,
            dateAppro: new \DateTimeImmutable('2026-01-15'),
            lignes: [new LigneEntreeStockCommande(idProduit: $produitMagasin2->getIdProduit(), quantite: '10')],
        );

        try {
            $this->useCase->execute($commande, 'testeur.uc-m3-01');
            self::fail('ProduitMagasinIncompatibleException attendue.');
        } catch (ProduitMagasinIncompatibleException $exception) {
            self::assertSame(
                sprintf('Ce produit appartient au magasin %s.', $this->magasin1->getNomMagasin()),
                $exception->getMessage(),
            );
        }

        $entree = $this->connection->fetchAssociative(
            'SELECT `IDEntréeStock` FROM `EntréeStock` WHERE RefLivraison = ?',
            [$refLivraison],
        );
        self::assertFalse($entree, 'RG-APP-05 refusée : rien ne doit avoir été inséré (tout ou rien).');

        $stock = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produitMagasin2->getIdProduit()]);
        self::assertSame('0', (string) $stock, 'Le stock du produit ne doit pas avoir bougé.');
    }

    /**
     * Décision #3 : deux lignes portant le même idProduit sont agrégées
     * (quantités sommées) AVANT toute validation — une seule LigneEntreStock
     * et un seul mouvement de stock, portant la quantité totale.
     */
    public function testDeuxLignesDuMemeProduitSontAgregeesEnUneSeuleLigneEtUnSeulMouvement(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);

        $commande = new SaisirEntreeStockCommande(
            idMagasin: $this->magasin1->getIdMagasin(),
            idFournisseur: $this->fournisseur->getIdFournisseur(),
            refLivraison: $this->refLivraisonJetable(),
            dateAppro: new \DateTimeImmutable('2026-01-15'),
            lignes: [
                new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: '4'),
                new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: '6'),
            ],
        );

        $resultat = $this->useCase->execute($commande, 'testeur.uc-m3-01');

        $lignes = $this->connection->fetchAllAssociative(
            'SELECT * FROM LigneEntreStock WHERE `IDEntréeStock` = ?',
            [$resultat->entreeStock->getIdEntreeStock()],
        );
        self::assertCount(1, $lignes, 'Décision #3 : une seule ligne agrégée doit être insérée.');
        self::assertSame('10', (string) $lignes[0]['Quantité'], 'La quantité doit être la somme (4 + 6).');

        $mouvements = $this->connection->fetchAllAssociative(
            'SELECT * FROM MouvementStock WHERE IDProduit = ? AND TypeDocumentSource = ?',
            [$produit->getIdProduit(), 'ENTREE_STOCK'],
        );
        self::assertCount(1, $mouvements, 'Un seul mouvement doit être écrit pour le produit agrégé.');
        self::assertSame('10', (string) $mouvements[0]['Quantité']);

        $stock = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame('10', (string) $stock);
    }

    /**
     * RG-APP-04 : une quantité nulle (après agrégation, décision #3) est
     * refusée avec le message exact de la matrice des règles, et rien n'est
     * écrit — ni l'entrée, ni la ligne, ni le mouvement, ni le stock. Ce
     * contrôle est propre à `SaisirEntreeStockUseCase::executeCoeur()`
     * (`QuantiteInvalideException::pourEntreeStock()`, distincte du message
     * générique `GestionnaireStock::validerQuantite()`) : jusqu'ici aucun
     * test ne l'exerçait, ni via l'agrégation ni directement.
     */
    public function testUneQuantiteNulleEstRefusee(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $refLivraison = $this->refLivraisonJetable();

        $commande = new SaisirEntreeStockCommande(
            idMagasin: $this->magasin1->getIdMagasin(),
            idFournisseur: $this->fournisseur->getIdFournisseur(),
            refLivraison: $refLivraison,
            dateAppro: new \DateTimeImmutable('2026-01-15'),
            lignes: [new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: '0')],
        );

        try {
            $this->useCase->execute($commande, 'testeur.uc-m3-01');
            self::fail('QuantiteInvalideException attendue.');
        } catch (QuantiteInvalideException $exception) {
            self::assertSame('La quantité reçue doit être supérieure à zéro.', $exception->getMessage());
        }

        $entree = $this->connection->fetchAssociative(
            'SELECT `IDEntréeStock` FROM `EntréeStock` WHERE RefLivraison = ?',
            [$refLivraison],
        );
        self::assertFalse($entree, 'RG-APP-04 refusée : aucune entrée ne doit avoir été insérée.');

        $stock = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame('0', (string) $stock, 'Le stock du produit ne doit pas avoir bougé.');
    }

    /**
     * E3 : une exception survenant EN COURS de la boucle de lignes (donc
     * après que la première ligne a déjà été validée, sa `LigneEntreStock`
     * persistée en mémoire, et l'`EntreeStock` déjà flushée en base sur la
     * connexion transactionnelle) doit entraîner un rollback INTÉGRAL —
     * aucune trace de l'entrée, d'aucune ligne, d'aucun mouvement, ni de
     * changement de stock, pour AUCUN des deux produits. Les tests
     * RG-APP-03/05 existants échouent tous AVANT toute écriture ; celui-ci
     * est le seul à prouver le rollback d'une écriture déjà flushée
     * (`EntreeStock`) au moment de l'échec.
     */
    public function testUnEchecEnCoursDeBoucleEntraineUnRollbackIntegral(): void
    {
        $produitValide = $this->creerProduitJetable($this->magasin1);
        $produitQuantiteInvalide = $this->creerProduitJetable($this->magasin1);
        $refLivraison = $this->refLivraisonJetable();

        $commande = new SaisirEntreeStockCommande(
            idMagasin: $this->magasin1->getIdMagasin(),
            idFournisseur: $this->fournisseur->getIdFournisseur(),
            refLivraison: $refLivraison,
            dateAppro: new \DateTimeImmutable('2026-01-15'),
            lignes: [
                new LigneEntreeStockCommande(idProduit: $produitValide->getIdProduit(), quantite: '15'),
                new LigneEntreeStockCommande(idProduit: $produitQuantiteInvalide->getIdProduit(), quantite: '0'),
            ],
        );

        try {
            $this->useCase->execute($commande, 'testeur.uc-m3-01');
            self::fail('QuantiteInvalideException attendue (deuxième ligne).');
        } catch (QuantiteInvalideException) {
            // Attendu — l'objet du test est l'état de la base après coup.
        }

        $entree = $this->connection->fetchAssociative(
            'SELECT `IDEntréeStock` FROM `EntréeStock` WHERE RefLivraison = ?',
            [$refLivraison],
        );
        self::assertFalse($entree, 'E3 : l\'EntreeStock, pourtant déjà flushée avant l\'échec, doit avoir été annulée par le rollback.');

        foreach ([$produitValide, $produitQuantiteInvalide] as $produit) {
            $lignes = $this->connection->fetchAllAssociative(
                'SELECT * FROM LigneEntreStock le INNER JOIN `EntréeStock` es ON es.`IDEntréeStock` = le.`IDEntréeStock` WHERE es.RefLivraison = ? AND le.IDProduit = ?',
                [$refLivraison, $produit->getIdProduit()],
            );
            self::assertCount(0, $lignes, 'E3 : aucune LigneEntreStock ne doit subsister, y compris pour la ligne valide.');

            $mouvements = $this->connection->fetchAllAssociative(
                'SELECT * FROM MouvementStock WHERE IDProduit = ? AND NumDocumentSource = ?',
                [$produit->getIdProduit(), $refLivraison],
            );
            self::assertCount(0, $mouvements, 'E3 : aucun MouvementStock ne doit avoir été écrit, y compris pour la ligne valide.');

            $stock = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
            self::assertSame('0', (string) $stock, 'E3 : le stock ne doit pas avoir bougé, y compris pour la ligne valide.');
        }

        $auditsEntree = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Entite = ? AND NumDocument = ?',
            ['EntreeStock', $refLivraison],
        );
        self::assertCount(0, $auditsEntree, 'E3 : aucune écriture d\'audit CREATION ne doit subsister.');
    }

    /**
     * I-3 (revue finale M3, scénario d'échec T20) : toutes les lignes sont
     * vides (le contrôleur les a déjà filtrées avant d'atteindre le use
     * case, `extraireLignes()` ignore silencieusement les lignes vierges) —
     * `$commande->lignes` arrive donc VIDE ici. AVANT le correctif, cela
     * créait un en-tête `EntréeStock` orphelin qui consommait définitivement
     * la RefLivraison. Après le correctif : refus propre, RIEN n'est écrit.
     */
    public function testUneSaisieSansAucuneLigneEstRefusee(): void
    {
        $refLivraison = $this->refLivraisonJetable();

        $commande = new SaisirEntreeStockCommande(
            idMagasin: $this->magasin1->getIdMagasin(),
            idFournisseur: $this->fournisseur->getIdFournisseur(),
            refLivraison: $refLivraison,
            dateAppro: new \DateTimeImmutable('2026-01-15'),
            lignes: [],
        );

        try {
            $this->useCase->execute($commande, 'testeur.uc-m3-01');
            self::fail('LigneRequiseException attendue.');
        } catch (LigneRequiseException $exception) {
            self::assertSame('Une entrée doit comporter au moins une ligne.', $exception->getMessage());
        }

        $entree = $this->connection->fetchAssociative(
            'SELECT `IDEntréeStock` FROM `EntréeStock` WHERE RefLivraison = ?',
            [$refLivraison],
        );
        self::assertFalse($entree, 'I-3 : aucun en-tête orphelin ne doit avoir été inséré — la RefLivraison doit rester réutilisable.');
    }

    /**
     * M-1 (revue finale M3) : un identifiant de fournisseur non vide mais
     * inexistant en base (formulaire trafiqué, fournisseur supprimé entre le
     * chargement du formulaire et la soumission) est refusé au lieu de créer
     * silencieusement une entrée SANS fournisseur.
     */
    public function testUnFournisseurInexistantEstRefuse(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $refLivraison = $this->refLivraisonJetable();

        $commande = new SaisirEntreeStockCommande(
            idMagasin: $this->magasin1->getIdMagasin(),
            idFournisseur: '999999999',
            refLivraison: $refLivraison,
            dateAppro: new \DateTimeImmutable('2026-01-15'),
            lignes: [new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: '5')],
        );

        try {
            $this->useCase->execute($commande, 'testeur.uc-m3-01');
            self::fail('FournisseurIntrouvableException attendue.');
        } catch (FournisseurIntrouvableException $exception) {
            self::assertSame('Fournisseur, magasin et date sont obligatoires.', $exception->getMessage());
        }

        $entree = $this->connection->fetchAssociative(
            'SELECT `IDEntréeStock` FROM `EntréeStock` WHERE RefLivraison = ?',
            [$refLivraison],
        );
        self::assertFalse($entree, 'M-1 : aucune entrée ne doit avoir été insérée.');
    }

    private function refLivraisonJetable(): string
    {
        return sprintf('T3%s%02d', substr(uniqid(), -12), $this->compteur++);
    }

    private function creerProduitJetable(Magasin $magasin): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('T3P%s%02d', substr(uniqid(), -10), $this->compteur++),
            libelle: 'Produit jetable UC-M3-01',
            description: null,
            idMagasin: $magasin->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.uc-m3-01')->produit;
    }
}
