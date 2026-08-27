<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerCommandeCommande;
use App\Application\Command\CreerModifierProduitCommande;
use App\Application\Command\LigneBonLivraisonCommande;
use App\Application\Command\LigneCommandeCommande;
use App\Application\Command\LigneEntreeStockCommande;
use App\Application\Command\LigneLivraisonSansBonCommandeCommande;
use App\Application\Command\SaisirEntreeStockCommande;
use App\Application\Command\ValiderLivraisonSansBonCommandeCommande;
use App\Application\UseCase\CreerCommandeUseCase;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Application\UseCase\ModifierAnnulerLignesBonLivraisonCommunesUseCase;
use App\Application\UseCase\SaisirEntreeStockUseCase;
use App\Application\UseCase\ValiderBonLivraisonUseCase;
use App\Application\UseCase\ValiderLivraisonSansBonCommandeUseCase;
use App\Domain\Entity\BonLivraison;
use App\Domain\Entity\Client;
use App\Domain\Entity\Commande;
use App\Domain\Entity\Fournisseur;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Exception\ProduitMagasinIncompatibleException;
use App\Domain\Exception\QuantiteLivreeExcedentaireException;
use App\Domain\Exception\StockInsuffisantException;
use App\Domain\Service\PerimetreMagasin;
use App\Infrastructure\Repository\LigneBLRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * UC-M4-06/07 (Tâche 6 du sous-lot ④ du module M4) —
 * `ModifierAnnulerLignesBonLivraisonCommunesUseCase::execute()` (mécanisme
 * LIGNE À LIGNE, réservé aux BL `commun` traités par un non-administrateur),
 * contre la vraie base, le vrai `GestionnaireStock` et la vraie table
 * `AuditLog`.
 *
 * Patron STRUCTUREL de fixtures BL/Commande : `ModifierAnnulerBonLivraisonUseCaseTest`
 * (Tâche 5, même sous-lot). Patron pour créer un BL `commun` avec deux
 * magasins : `creerCommandeJetableMultiLignes()` (repris tel quel).
 *
 * ISOLATION — même patron que les fichiers cités : chaque test s'exécute
 * dans une transaction DBAL ouverte par setUp() et annulée par tearDown().
 *
 * Couverture (brief Tâche 6) : cas nominal (lignes de l'AUTRE magasin
 * intactes, aucun mouvement pour son produit, en-tête intact, audit limité
 * au périmètre) · annulation de la portion (y compris l'état dégénéré
 * zéro-ligne après annulation des deux portions) · RG-VTE-20/21 rejouées
 * seulement sur le périmètre · défense en profondeur
 * `ProduitMagasinIncompatibleException` (idProduit de l'autre magasin
 * soumis par contournement) · `\LogicException` si aucune ligne du
 * périmètre.
 */
final class ModifierAnnulerLignesBonLivraisonCommunesUseCaseTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private ModifierAnnulerLignesBonLivraisonCommunesUseCase $useCase;

    private ValiderBonLivraisonUseCase $validerBonLivraisonUseCase;

    private ValiderLivraisonSansBonCommandeUseCase $validerLivraisonSansBonCommandeUseCase;

    private CreerCommandeUseCase $creerCommandeUseCase;

    private CreerModifierProduitUseCase $creerProduitUseCase;

    private SaisirEntreeStockUseCase $saisirEntreeStockUseCase;

    private LigneBLRepository $ligneBLRepository;

    private Magasin $magasin1;

    private Magasin $magasin2;

    private Client $client;

    private Fournisseur $fournisseur;

    private int $compteur = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->useCase = self::getContainer()->get(ModifierAnnulerLignesBonLivraisonCommunesUseCase::class);
        $this->validerBonLivraisonUseCase = self::getContainer()->get(ValiderBonLivraisonUseCase::class);
        $this->validerLivraisonSansBonCommandeUseCase = self::getContainer()->get(ValiderLivraisonSansBonCommandeUseCase::class);
        $this->creerCommandeUseCase = self::getContainer()->get(CreerCommandeUseCase::class);
        $this->creerProduitUseCase = self::getContainer()->get(CreerModifierProduitUseCase::class);
        $this->saisirEntreeStockUseCase = self::getContainer()->get(SaisirEntreeStockUseCase::class);
        $this->ligneBLRepository = self::getContainer()->get(LigneBLRepository::class);

        $this->connection->beginTransaction();

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        $magasin2 = $this->entityManager->getRepository(Magasin::class)->find('2');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        self::assertInstanceOf(Magasin::class, $magasin2, 'Précondition : le magasin 2 doit exister.');
        $this->magasin1 = $magasin1;
        $this->magasin2 = $magasin2;

        $client = new Client();
        $client->setNom('Client de test UC-M4-06/07 (Tâche 6)');
        $this->entityManager->persist($client);
        $this->entityManager->flush();
        $this->client = $client;

        $fournisseur = new Fournisseur();
        $fournisseur->setNomFournisseur('Fournisseur de test UC-M4-06/07 (Tâche 6)');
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
     * Cas nominal : un non-admin du magasin 1 modifie SES lignes sur un BL
     * `commun`. Les lignes du magasin 2 doivent rester EXACTEMENT intactes
     * (même IDLigneBonLivraison, aucun nouveau mouvement), l'en-tête
     * BonLivraison n'est ni supprimé ni recréé, et l'audit ne mentionne que
     * le produit du magasin 1.
     */
    public function testCasNominalNeTouchePasAuxLignesDeLAutreMagasin(): void
    {
        $produit1 = $this->creerProduitJetable($this->magasin1);
        $produit2 = $this->creerProduitJetable($this->magasin2);
        $this->approvisionnerJetable($produit1, 20);
        $this->approvisionnerJetable($produit2, 20);

        $commande = $this->creerCommandeJetableMultiLignes([
            ['produit' => $produit1, 'quantite' => 10],
            ['produit' => $produit2, 'quantite' => 10],
        ], true);
        self::assertTrue($commande->isCommun());

        $numBonLivraison = $this->numeroJetable('BL');
        $bonLivraison = $this->validerBLJetable($commande, $numBonLivraison, [
            $produit1->getIdProduit() => '10',
            $produit2->getIdProduit() => '10',
        ]);
        self::assertTrue($bonLivraison->isCommun());
        $idBonLivraison = $bonLivraison->getIdBonLivraison();

        $ligneMagasin2Avant = $this->connection->fetchAssociative(
            'SELECT * FROM LigneBL WHERE IDBonLivraison = ? AND IDProduit = ?',
            [$idBonLivraison, $produit2->getIdProduit()],
        );
        self::assertNotFalse($ligneMagasin2Avant);
        $idLigneMagasin2Avant = $ligneMagasin2Avant['IDLigneBonLivraison'];

        $mouvementsMagasin2Avant = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM MouvementStock WHERE IDProduit = ?',
            [$produit2->getIdProduit()],
        );

        $perimetreMagasin1 = new PerimetreMagasin(estAdministrateur: false, idsMagasinsVisibles: [(string) $this->magasin1->getIdMagasin()]);

        $nouvellesLignes = [new LigneBonLivraisonCommande(idProduit: (string) $produit1->getIdProduit(), quantite: '6')];

        $resultat = $this->useCase->execute($bonLivraison, $perimetreMagasin1, $nouvellesLignes, 'magasinier1.uc-m4-06-07-t6');

        self::assertSame($idBonLivraison, $resultat->bonLivraison->getIdBonLivraison(), 'Le use case renvoie le MÊME en-tête, jamais recréé.');

        $enTeteEncore = $this->connection->fetchAssociative('SELECT * FROM BonLivraison WHERE IDBonLivraison = ?', [$idBonLivraison]);
        self::assertNotFalse($enTeteEncore, 'L\'en-tête BonLivraison doit rester en base, même IDBonLivraison.');
        self::assertTrue((bool) $enTeteEncore['commun'], 'Le document reste commun.');

        // Lignes du magasin 2 : identiques (même identifiant), pas touchées.
        $ligneMagasin2Apres = $this->connection->fetchAssociative(
            'SELECT * FROM LigneBL WHERE IDBonLivraison = ? AND IDProduit = ?',
            [$idBonLivraison, $produit2->getIdProduit()],
        );
        self::assertNotFalse($ligneMagasin2Apres, 'La ligne du magasin 2 doit toujours exister.');
        self::assertSame($idLigneMagasin2Avant, $ligneMagasin2Apres['IDLigneBonLivraison'], 'Même identifiant : pas supprimée/recréée.');
        self::assertSame('10', (string) $ligneMagasin2Apres['Quantité'], 'Quantité du magasin 2 inchangée.');

        $mouvementsMagasin2Apres = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM MouvementStock WHERE IDProduit = ?',
            [$produit2->getIdProduit()],
        );
        self::assertSame($mouvementsMagasin2Avant, $mouvementsMagasin2Apres, 'Aucun nouveau mouvement pour le produit du magasin 2.');

        $stockMagasin2 = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit2->getIdProduit()]);
        self::assertSame('10', (string) $stockMagasin2, 'Stock du magasin 2 inchangé (20 - 10 livrés = 10).');

        // Lignes du magasin 1 : modifiées (nouvelle quantité). Le mécanisme
        // recrée la ligne (suppression + persist) : on vérifie donc le
        // comportement réel plutôt que de présumer l'identifiant.
        $lignesMagasin1Apres = $this->connection->fetchAllAssociative(
            'SELECT * FROM LigneBL WHERE IDBonLivraison = ? AND IDProduit = ?',
            [$idBonLivraison, $produit1->getIdProduit()],
        );
        self::assertCount(1, $lignesMagasin1Apres, 'Une seule ligne pour le produit du magasin 1 après recréation.');
        self::assertSame('6', (string) $lignesMagasin1Apres[0]['Quantité'], 'Nouvelle quantité appliquée.');

        $stockMagasin1 = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit1->getIdProduit()]);
        self::assertSame('14', (string) $stockMagasin1, '20 - 6 = 14 (restockage puis nouvelle livraison).');

        $annulationMagasin1 = $this->connection->fetchAllAssociative(
            'SELECT * FROM MouvementStock WHERE IDProduit = ? AND TypeMouvement = ? AND IDDocumentSource = ?',
            [$produit1->getIdProduit(), 'ANNULATION_LIVRAISON', $idBonLivraison],
        );
        self::assertCount(1, $annulationMagasin1);
        self::assertSame('10', (string) $annulationMagasin1[0]['Quantité']);

        // Deux mouvements LIVRAISON portent ce IDDocumentSource : celui de
        // la livraison ORIGINALE (validerBLJetable, qté 10, IDBonLivraison
        // ne change jamais dans ce mécanisme) et le NOUVEAU (qté 6, émis par
        // le use case sous test) — on vérifie donc le dernier, par ordre
        // d'IDMouvement croissant.
        $livraisonMagasin1 = $this->connection->fetchAllAssociative(
            'SELECT * FROM MouvementStock WHERE IDProduit = ? AND TypeMouvement = ? AND IDDocumentSource = ? ORDER BY IDMouvement ASC',
            [$produit1->getIdProduit(), 'LIVRAISON', $idBonLivraison],
        );
        self::assertCount(2, $livraisonMagasin1, 'Livraison originale (10) + nouvelle livraison recréée (6).');
        self::assertSame('10', (string) $livraisonMagasin1[0]['Quantité'], 'Mouvement de la livraison originale (validerBLJetable).');
        self::assertSame('6', (string) $livraisonMagasin1[1]['Quantité'], 'Nouveau mouvement émis par le use case sous test.');

        // Audit : SUPPRESSION + CREATION ne mentionnent QUE le produit du
        // magasin 1, jamais celui du magasin 2.
        $auditsSuppression = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Entite = ? AND IDEntite = ? AND Action = ?',
            ['BonLivraison', $idBonLivraison, 'SUPPRESSION'],
        );
        self::assertCount(1, $auditsSuppression);
        $snapshotSuppression = (string) $auditsSuppression[0]['AnciennesValeurs'];
        self::assertStringContainsString((string) $produit1->getIdProduit(), $snapshotSuppression);
        self::assertStringNotContainsString('"idProduit":'.$produit2->getIdProduit(), $snapshotSuppression);
        $decodeSuppression = json_decode($snapshotSuppression, true, flags: \JSON_THROW_ON_ERROR);
        self::assertCount(1, $decodeSuppression['lignes'], 'Une seule ligne snapshotée : uniquement le périmètre.');
        self::assertSame((string) $produit1->getIdProduit(), (string) $decodeSuppression['lignes'][0]['idProduit']);

        // Deux entrées CREATION portent ce IDEntite : celle de la validation
        // originale (ValiderBonLivraisonUseCase, à la création du BL) et
        // celle émise par ce use case après recréation des lignes du
        // périmètre — on vérifie la dernière (IDAudit croissant).
        $auditsCreation = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Entite = ? AND IDEntite = ? AND Action = ? ORDER BY IDAudit ASC',
            ['BonLivraison', $idBonLivraison, 'CREATION'],
        );
        self::assertCount(2, $auditsCreation, 'Création originale du BL + création émise par ce use case.');
        $snapshotCreation = (string) $auditsCreation[1]['NouvellesValeurs'];
        self::assertStringContainsString((string) $produit1->getIdProduit(), $snapshotCreation);
        self::assertStringNotContainsString((string) $produit2->getIdProduit(), $snapshotCreation);
    }

    /**
     * Annulation de la portion (T14 ligne à ligne) : `$nouvellesLignesDuPerimetre = []`
     * supprime et restocke uniquement les lignes du magasin 1 ; les lignes
     * du magasin 2 restent totalement intactes, l'en-tête persiste. Second
     * appel séparé qui annule aussi la portion du magasin 2 : le
     * BonLivraison doit rester en base, dégénéré à zéro ligne (point ouvert
     * du docblock de la classe sous test, tranché explicitement en Tâche 3).
     */
    public function testAnnulationDeLaPortionRestockeSansToucherAuMagasinDeLAutre(): void
    {
        $produit1 = $this->creerProduitJetable($this->magasin1);
        $produit2 = $this->creerProduitJetable($this->magasin2);
        $this->approvisionnerJetable($produit1, 15);
        $this->approvisionnerJetable($produit2, 15);

        $commande = $this->creerCommandeJetableMultiLignes([
            ['produit' => $produit1, 'quantite' => 10],
            ['produit' => $produit2, 'quantite' => 10],
        ], true);

        $numBonLivraison = $this->numeroJetable('BL');
        $bonLivraison = $this->validerBLJetable($commande, $numBonLivraison, [
            $produit1->getIdProduit() => '10',
            $produit2->getIdProduit() => '10',
        ]);
        $idBonLivraison = $bonLivraison->getIdBonLivraison();

        $perimetreMagasin1 = new PerimetreMagasin(estAdministrateur: false, idsMagasinsVisibles: [(string) $this->magasin1->getIdMagasin()]);

        $resultat = $this->useCase->execute($bonLivraison, $perimetreMagasin1, [], 'magasinier1.uc-m4-06-07-t6');
        self::assertSame($idBonLivraison, $resultat->bonLivraison->getIdBonLivraison());

        $lignesMagasin1 = $this->connection->fetchAllAssociative('SELECT * FROM LigneBL WHERE IDBonLivraison = ? AND IDProduit = ?', [$idBonLivraison, $produit1->getIdProduit()]);
        self::assertCount(0, $lignesMagasin1, 'La ligne du magasin 1 doit avoir disparu (annulation pure).');

        $lignesMagasin2 = $this->connection->fetchAllAssociative('SELECT * FROM LigneBL WHERE IDBonLivraison = ? AND IDProduit = ?', [$idBonLivraison, $produit2->getIdProduit()]);
        self::assertCount(1, $lignesMagasin2, 'La ligne du magasin 2 doit rester intacte.');
        self::assertSame('10', (string) $lignesMagasin2[0]['Quantité']);

        $stockMagasin1 = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit1->getIdProduit()]);
        self::assertSame('15', (string) $stockMagasin1, 'Restockage intégral (15 - 10 + 10 = 15).');
        $stockMagasin2 = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit2->getIdProduit()]);
        self::assertSame('5', (string) $stockMagasin2, 'Stock du magasin 2 inchangé (15 - 10 = 5).');

        $enTeteEncore = $this->connection->fetchAssociative('SELECT * FROM BonLivraison WHERE IDBonLivraison = ?', [$idBonLivraison]);
        self::assertNotFalse($enTeteEncore, 'L\'en-tête doit persister après annulation d\'une seule portion.');

        // Second appel : le magasin 2 annule aussi sa portion -> BL dégénéré
        // à zéro ligne, mais l'en-tête reste en base (décision documentée).
        $perimetreMagasin2 = new PerimetreMagasin(estAdministrateur: false, idsMagasinsVisibles: [(string) $this->magasin2->getIdMagasin()]);
        $this->entityManager->refresh($bonLivraison);
        $resultat2 = $this->useCase->execute($bonLivraison, $perimetreMagasin2, [], 'magasinier2.uc-m4-06-07-t6');
        self::assertSame($idBonLivraison, $resultat2->bonLivraison->getIdBonLivraison());

        $compteurLignes = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM LigneBL WHERE IDBonLivraison = ?', [$idBonLivraison]);
        self::assertSame(0, $compteurLignes, 'Plus aucune ligne : les deux portions ont été annulées.');

        $enTeteApresDegenerescence = $this->connection->fetchAssociative('SELECT * FROM BonLivraison WHERE IDBonLivraison = ?', [$idBonLivraison]);
        self::assertNotFalse($enTeteApresDegenerescence, 'L\'en-tête doit persister, même dégénéré à zéro ligne (point ouvert tranché en Tâche 3).');

        $stockMagasin2Final = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit2->getIdProduit()]);
        self::assertSame('15', (string) $stockMagasin2Final, 'Restockage intégral du magasin 2 aussi.');
    }

    /**
     * RG-VTE-20, rejouée SEULEMENT sur le périmètre : la nouvelle quantité
     * du magasin 1 dépasse le commandé pour CE produit -> exception, rien
     * modifié (ni magasin 1 ni magasin 2).
     */
    public function testDepassementDuCommandeSurLePerimetreNeModifieRien(): void
    {
        $produit1 = $this->creerProduitJetable($this->magasin1);
        $produit2 = $this->creerProduitJetable($this->magasin2);
        $this->approvisionnerJetable($produit1, 50);
        $this->approvisionnerJetable($produit2, 50);

        $commande = $this->creerCommandeJetableMultiLignes([
            ['produit' => $produit1, 'quantite' => 10],
            ['produit' => $produit2, 'quantite' => 10],
        ], true);

        $numBonLivraison = $this->numeroJetable('BL');
        $bonLivraison = $this->validerBLJetable($commande, $numBonLivraison, [
            $produit1->getIdProduit() => '8',
            $produit2->getIdProduit() => '8',
        ]);
        $idBonLivraison = $bonLivraison->getIdBonLivraison();

        $perimetreMagasin1 = new PerimetreMagasin(estAdministrateur: false, idsMagasinsVisibles: [(string) $this->magasin1->getIdMagasin()]);

        // 15 > 10 commandés.
        $nouvellesLignes = [new LigneBonLivraisonCommande(idProduit: (string) $produit1->getIdProduit(), quantite: '15')];

        try {
            $this->useCase->execute($bonLivraison, $perimetreMagasin1, $nouvellesLignes, 'magasinier1.uc-m4-06-07-t6');
            self::fail('QuantiteLivreeExcedentaireException attendue.');
        } catch (QuantiteLivreeExcedentaireException) {
            // Attendu.
        }

        $ligneMagasin1 = $this->connection->fetchAssociative('SELECT * FROM LigneBL WHERE IDBonLivraison = ? AND IDProduit = ?', [$idBonLivraison, $produit1->getIdProduit()]);
        self::assertNotFalse($ligneMagasin1, 'La ligne du magasin 1 d\'origine doit être intacte (rollback complet).');
        self::assertSame('8', (string) $ligneMagasin1['Quantité']);

        $ligneMagasin2 = $this->connection->fetchAssociative('SELECT * FROM LigneBL WHERE IDBonLivraison = ? AND IDProduit = ?', [$idBonLivraison, $produit2->getIdProduit()]);
        self::assertNotFalse($ligneMagasin2, 'La ligne du magasin 2 est totalement hors du chemin, doit rester intacte.');
        self::assertSame('8', (string) $ligneMagasin2['Quantité']);

        $stockMagasin1 = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit1->getIdProduit()]);
        self::assertSame('42', (string) $stockMagasin1, 'Stock inchangé : 50 - 8 = 42.');

        $auditsSuppression = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Entite = ? AND IDEntite = ? AND Action = ?',
            ['BonLivraison', $idBonLivraison, 'SUPPRESSION'],
        );
        self::assertCount(0, $auditsSuppression, 'Aucun snapshot ne doit subsister après rollback.');
    }

    /**
     * RG-VTE-21 (stock insuffisant), rejouée seulement sur le périmètre :
     * la nouvelle quantité du magasin 1 reste dans la limite commandée mais
     * dépasse le stock disponible une fois la ligne restockée -> exception,
     * rien modifié.
     */
    public function testStockInsuffisantSurLePerimetreNeModifieRien(): void
    {
        $produit1 = $this->creerProduitJetable($this->magasin1);
        $produit2 = $this->creerProduitJetable($this->magasin2);
        $this->approvisionnerJetable($produit1, 12);
        $this->approvisionnerJetable($produit2, 12);

        $commande = $this->creerCommandeJetableMultiLignes([
            ['produit' => $produit1, 'quantite' => 30],
            ['produit' => $produit2, 'quantite' => 30],
        ], true);

        $numBonLivraison = $this->numeroJetable('BL');
        $bonLivraison = $this->validerBLJetable($commande, $numBonLivraison, [
            $produit1->getIdProduit() => '10',
            $produit2->getIdProduit() => '10',
        ]);
        $idBonLivraison = $bonLivraison->getIdBonLivraison();

        $stockMagasin1Avant = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit1->getIdProduit()]);
        self::assertSame('2', (string) $stockMagasin1Avant, '12 - 10 = 2.');

        $perimetreMagasin1 = new PerimetreMagasin(estAdministrateur: false, idsMagasinsVisibles: [(string) $this->magasin1->getIdMagasin()]);

        // 20 <= 30 commandés (RG-VTE-20 passerait), mais après restockage
        // (+10) le disponible est 12 < 20.
        $nouvellesLignes = [new LigneBonLivraisonCommande(idProduit: (string) $produit1->getIdProduit(), quantite: '20')];

        try {
            $this->useCase->execute($bonLivraison, $perimetreMagasin1, $nouvellesLignes, 'magasinier1.uc-m4-06-07-t6');
            self::fail('StockInsuffisantException attendue.');
        } catch (StockInsuffisantException $exception) {
            self::assertSame(
                sprintf('Stock insuffisant pour %s : disponible %s, demandé %s.', $produit1->getReference(), '12', '20'),
                $exception->getMessage(),
                'CLAUDE.md règle 8 : message exact de la matrice des règles.',
            );
        }

        $ligneMagasin1 = $this->connection->fetchAssociative('SELECT * FROM LigneBL WHERE IDBonLivraison = ? AND IDProduit = ?', [$idBonLivraison, $produit1->getIdProduit()]);
        self::assertNotFalse($ligneMagasin1);
        self::assertSame('10', (string) $ligneMagasin1['Quantité']);

        $stockMagasin1Apres = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit1->getIdProduit()]);
        self::assertSame('2', (string) $stockMagasin1Apres, 'Stock inchangé après rollback.');

        $ligneMagasin2 = $this->connection->fetchAssociative('SELECT * FROM LigneBL WHERE IDBonLivraison = ? AND IDProduit = ?', [$idBonLivraison, $produit2->getIdProduit()]);
        self::assertNotFalse($ligneMagasin2, 'La ligne du magasin 2 reste intacte.');
    }

    /**
     * Défense en profondeur : un `idProduit` du magasin 2 soumis dans
     * `$nouvellesLignesDuPerimetre` par un utilisateur du magasin 1
     * (formulaire trafiqué / tentative de contournement) doit être rejeté,
     * rien modifié.
     */
    public function testUnProduitDeLAutreMagasinSoumisParContournementEstRejete(): void
    {
        $produit1 = $this->creerProduitJetable($this->magasin1);
        $produit2 = $this->creerProduitJetable($this->magasin2);
        $this->approvisionnerJetable($produit1, 20);
        $this->approvisionnerJetable($produit2, 20);

        $commande = $this->creerCommandeJetableMultiLignes([
            ['produit' => $produit1, 'quantite' => 10],
            ['produit' => $produit2, 'quantite' => 10],
        ], true);

        $numBonLivraison = $this->numeroJetable('BL');
        $bonLivraison = $this->validerBLJetable($commande, $numBonLivraison, [
            $produit1->getIdProduit() => '10',
            $produit2->getIdProduit() => '10',
        ]);
        $idBonLivraison = $bonLivraison->getIdBonLivraison();

        $perimetreMagasin1 = new PerimetreMagasin(estAdministrateur: false, idsMagasinsVisibles: [(string) $this->magasin1->getIdMagasin()]);

        // Tentative de contournement : idProduit du magasin 2, envoyé par
        // un utilisateur cantonné au magasin 1.
        $nouvellesLignes = [new LigneBonLivraisonCommande(idProduit: (string) $produit2->getIdProduit(), quantite: '5')];

        try {
            $this->useCase->execute($bonLivraison, $perimetreMagasin1, $nouvellesLignes, 'magasinier1.uc-m4-06-07-t6');
            self::fail('ProduitMagasinIncompatibleException attendue.');
        } catch (ProduitMagasinIncompatibleException $exception) {
            self::assertSame(
                sprintf('Ce produit appartient au magasin %s. Cochez "document commun" pour mélanger les magasins.', $this->magasin2->getNomMagasin()),
                $exception->getMessage(),
                'CLAUDE.md règle 8 : message exact.',
            );
        }

        $ligneMagasin1 = $this->connection->fetchAssociative('SELECT * FROM LigneBL WHERE IDBonLivraison = ? AND IDProduit = ?', [$idBonLivraison, $produit1->getIdProduit()]);
        self::assertNotFalse($ligneMagasin1, 'La ligne du magasin 1 (bien dans le périmètre, mais snapshotée puis supprimée en étape ①/③) doit avoir été restaurée par le rollback.');
        self::assertSame('10', (string) $ligneMagasin1['Quantité']);

        $ligneMagasin2 = $this->connection->fetchAssociative('SELECT * FROM LigneBL WHERE IDBonLivraison = ? AND IDProduit = ?', [$idBonLivraison, $produit2->getIdProduit()]);
        self::assertNotFalse($ligneMagasin2, 'La ligne du magasin 2 doit rester intacte : jamais dans le périmètre, jamais touchée.');
        self::assertSame('10', (string) $ligneMagasin2['Quantité']);

        $stockMagasin1 = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit1->getIdProduit()]);
        self::assertSame('10', (string) $stockMagasin1, 'Stock du magasin 1 inchangé après rollback (20 - 10 = 10).');
        $stockMagasin2 = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit2->getIdProduit()]);
        self::assertSame('10', (string) $stockMagasin2, 'Stock du magasin 2 jamais touché.');
    }

    /**
     * Défense en profondeur : AUCUNE ligne du BL n'est dans le périmètre de
     * l'utilisateur -> `\LogicException`, rien modifié. Construit un BL
     * mono-magasin (magasin 1) et appelle le use case avec un périmètre
     * limité au magasin 2, pour simuler un utilisateur totalement hors
     * champ (cas anormal documenté par le use case comme censé être
     * empêché en amont par le contrôleur/cloisonnement).
     */
    public function testAucuneLigneDansLePerimetreLeveUneLogicException(): void
    {
        $produit1 = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit1, 20);

        $commande = $this->creerCommandeJetable($produit1, 10, false);
        $numBonLivraison = $this->numeroJetable('BL');
        $bonLivraison = $this->validerBLJetable($commande, $numBonLivraison, [$produit1->getIdProduit() => '10']);
        $idBonLivraison = $bonLivraison->getIdBonLivraison();

        $perimetreMagasin2 = new PerimetreMagasin(estAdministrateur: false, idsMagasinsVisibles: [(string) $this->magasin2->getIdMagasin()]);

        try {
            $this->useCase->execute($bonLivraison, $perimetreMagasin2, [], 'magasinier2.uc-m4-06-07-t6');
            self::fail('\LogicException attendue.');
        } catch (\LogicException $exception) {
            self::assertStringContainsString($numBonLivraison, $exception->getMessage());
        }

        $ligneEncore = $this->connection->fetchAssociative('SELECT * FROM LigneBL WHERE IDBonLivraison = ? AND IDProduit = ?', [$idBonLivraison, $produit1->getIdProduit()]);
        self::assertNotFalse($ligneEncore, 'La branche \Throwable ferme l\'EntityManager (close()) mais ne doit pas avoir modifié la base : rollback attendu.');
        self::assertSame('10', (string) $ligneEncore['Quantité']);

        $auditsSuppression = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Entite = ? AND IDEntite = ? AND Action = ?',
            ['BonLivraison', $idBonLivraison, 'SUPPRESSION'],
        );
        self::assertCount(0, $auditsSuppression, 'Aucun audit ne doit avoir été écrit : la \LogicException est levée AVANT le snapshot.');
    }

    /**
     * Cascade Commande, mode ligne-à-ligne (spec
     * 2026-08-27-ecran-resume-bl-design.md §4b) : un BL `commun` Cas 2 (SBC
     * non régularisé) modifié par UN SEUL magasinier (ses lignes
     * uniquement) doit resynchroniser les LigneCde à partir de TOUTES les
     * LigneBL actuelles (les deux magasins), pas seulement celles du
     * périmètre de l'acteur.
     */
    public function testModifierSesLignesSurUnBlCommunSbcResynchroniseLesLigneCdeAvecTouteLIntegraliteDuBl(): void
    {
        $produit1 = $this->creerProduitJetable($this->magasin1);
        $produit2 = $this->creerProduitJetable($this->magasin2);
        $this->approvisionnerJetable($produit1, 20);
        $this->approvisionnerJetable($produit2, 20);

        $donnees = new ValiderLivraisonSansBonCommandeCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idClient: $this->client->getIdClient(),
            commun: true,
            numBonLivraison: $this->numeroJetable('BLSBC-COMMUN'),
            lignes: [
                new LigneLivraisonSansBonCommandeCommande(idProduit: (string) $produit1->getIdProduit(), quantite: '10'),
                new LigneLivraisonSansBonCommandeCommande(idProduit: (string) $produit2->getIdProduit(), quantite: '10'),
            ],
        );
        $bonLivraison = $this->validerLivraisonSansBonCommandeUseCase->execute($donnees, 'testeur.resync-lal')->bonLivraison;
        $commande = $bonLivraison->getCommande();
        self::assertNotNull($commande);
        self::assertTrue($bonLivraison->isCommun());

        $perimetreMagasin1 = new PerimetreMagasin(estAdministrateur: false, idsMagasinsVisibles: [(string) $this->magasin1->getIdMagasin()]);

        $this->useCase->execute(
            $bonLivraison,
            $perimetreMagasin1,
            [new LigneBonLivraisonCommande(idProduit: (string) $produit1->getIdProduit(), quantite: '6')],
            'testeur.resync-lal',
        );

        $lignesCdeApres = $this->connection->fetchAllAssociative(
            'SELECT * FROM LigneCde WHERE IDCommande = ? ORDER BY IDProduit',
            [$commande->getIdCommande()],
        );
        self::assertCount(2, $lignesCdeApres, 'Les LigneCde doivent refléter les DEUX magasins, pas seulement celui modifié.');

        $quantitesParProduit = [];
        foreach ($lignesCdeApres as $ligne) {
            $quantitesParProduit[(string) $ligne['IDProduit']] = (string) $ligne['Quantité'];
        }
        self::assertSame('6', $quantitesParProduit[(string) $produit1->getIdProduit()], 'Ligne du magasin modifié : nouvelle quantité.');
        self::assertSame('10', $quantitesParProduit[(string) $produit2->getIdProduit()], 'Ligne de l\'AUTRE magasin : inchangée mais toujours présente dans le resync.');
    }

    /**
     * Preuve directe du PRÉ-resync (`preResynchroniserLigneCdeDuPerimetre()`,
     * Tâche 5, anticipation proactive du bug corrigé en Tâche 3 sur
     * `ModifierAnnulerBonLivraisonUseCase`) : sur un BL `commun` Cas 3 (VD,
     * auto-régularisé), une AUGMENTATION de la quantité de ses propres
     * lignes (8 -> 15, strictement supérieure à l'ancienne quantité
     * commandée/livrée) ne doit PAS lever `QuantiteLivreeExcedentaireException`.
     * Sans le pré-resync (LigneCde resynchronisées seulement APRÈS
     * `recreerLignes()`), RG-VTE-20 comparerait la nouvelle quantité à
     * l'ANCIENNE LigneCde (8) et rejetterait à tort une augmentation
     * pourtant légitime sur un BC auto-généré/auto-régularisé qui doit
     * suivre le BL.
     */
    public function testAugmenterSesLignesSurUnBlCommunVdNeLevePasQuantiteLivreeExcedentaireGraceAuPreResync(): void
    {
        $produit1 = $this->creerProduitJetable($this->magasin1);
        $produit2 = $this->creerProduitJetable($this->magasin2);
        $this->approvisionnerJetable($produit1, 30);
        $this->approvisionnerJetable($produit2, 30);

        $donnees = new \App\Application\Command\ValiderVenteDirecteCommande(
            numFacture: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idClient: $this->client->getIdClient(),
            commun: true,
            numBonLivraison: $this->numeroJetable('BLVD-COMMUN'),
            lignes: [
                new \App\Application\Command\LigneVenteDirecteCommande(idProduit: (string) $produit1->getIdProduit(), quantite: '8'),
                new \App\Application\Command\LigneVenteDirecteCommande(idProduit: (string) $produit2->getIdProduit(), quantite: '8'),
            ],
        );
        $validerVenteDirecteUseCase = self::getContainer()->get(\App\Application\UseCase\ValiderVenteDirecteUseCase::class);
        $bonLivraison = $validerVenteDirecteUseCase->execute($donnees, 'testeur.preresync-lal')->bonLivraison;
        $commande = $bonLivraison->getCommande();
        self::assertNotNull($commande);
        self::assertTrue($bonLivraison->isCommun());
        self::assertTrue($commande->estAutoGenereeModifiable(), 'Précondition : le Cas 3 (VD) auto-régularisé doit rester modifiable via ce mécanisme.');

        $perimetreMagasin1 = new PerimetreMagasin(estAdministrateur: false, idsMagasinsVisibles: [(string) $this->magasin1->getIdMagasin()]);

        // Augmentation 8 -> 15 sur les SEULES lignes du magasin 1 : sans le
        // pré-resync, RG-VTE-20 comparerait 15 à l'ancienne LigneCde (8) et
        // lèverait QuantiteLivreeExcedentaireException à tort.
        $this->useCase->execute(
            $bonLivraison,
            $perimetreMagasin1,
            [new LigneBonLivraisonCommande(idProduit: (string) $produit1->getIdProduit(), quantite: '15')],
            'testeur.preresync-lal',
        );

        $ligneBLApres = $this->connection->fetchAssociative(
            'SELECT * FROM LigneBL WHERE IDBonLivraison = ? AND IDProduit = ?',
            [$bonLivraison->getIdBonLivraison(), $produit1->getIdProduit()],
        );
        self::assertNotFalse($ligneBLApres);
        self::assertSame('15', (string) $ligneBLApres['Quantité'], 'La nouvelle quantité augmentée doit être persistée.');

        $ligneCdeApres = $this->connection->fetchAssociative(
            'SELECT * FROM LigneCde WHERE IDCommande = ? AND IDProduit = ?',
            [$commande->getIdCommande(), $produit1->getIdProduit()],
        );
        self::assertNotFalse($ligneCdeApres);
        self::assertSame('15', (string) $ligneCdeApres['Quantité'], 'La LigneCde doit avoir suivi la nouvelle quantité livrée (resync post-recréation).');
    }

    /**
     * Finding Important #4.1 (revue finale whole-branch) — test de
     * concurrence sur le verrou pessimiste `Commande` ajouté par le fix
     * Important #1. Même patron de simulation que le fix I-2 documenté sur
     * `ModifierAnnulerBonLivraisonUseCase::execute()` : une écriture SQL
     * DIRECTE, via la connexion DBAL, CONTOURNE volontairement
     * l'EntityManager pour simuler le COMMIT d'une AUTRE session — invisible
     * à l'objet PHP `$commande` déjà chargé en mémoire (via l'association
     * `$bonLivraison->getCommande()`), exactement comme le contrôleur le
     * chargerait avant l'ouverture de la transaction de ce use case.
     *
     * Contrairement à `GestionnaireStockConcurrenceTest` (vrais
     * sous-processus, nécessaires pour la concurrence RÉELLE sur un verrou
     * de LIGNE `Stock`), une seule connexion suffit ici : il ne s'agit pas
     * de prouver qu'un VRAI verrou bloque un VRAI second processus, mais que
     * la RELECTURE sous verrou pessimiste RAFRAÎCHIT bien l'entité depuis la
     * base (`EntityManager::find()` avec un `LockMode`, cf. commentaire du
     * fix) plutôt que de réutiliser silencieusement l'objet PHP périmé déjà
     * présent dans l'identity map — c'est exactement le mécanisme que le fix
     * Important #1 ajoute.
     *
     * Scénario : BL `commun` Cas 2 (SBC) non régularisé, deux magasins.
     * Après validation, une régularisation CONCURRENTE de la Commande est
     * simulée (SQL direct). Le magasinier 1 modifie ensuite SA portion : la
     * LigneBL doit changer (le mécanisme ligne à ligne reste inconditionnel
     * sur les lignes), mais les LigneCde ne doivent PAS être resynchronisées
     * — la relecture sous verrou doit avoir vu `EstRegularise = true` et
     * donc traité la commande comme le Cas 1 (jamais touchée).
     */
    public function testLeVerrouPessimisteSurCommandeDetecteUneRegularisationConcurrenteEtNeResynchronisePasLesLigneCde(): void
    {
        $produit1 = $this->creerProduitJetable($this->magasin1);
        $produit2 = $this->creerProduitJetable($this->magasin2);
        $this->approvisionnerJetable($produit1, 20);
        $this->approvisionnerJetable($produit2, 20);

        $donnees = new ValiderLivraisonSansBonCommandeCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idClient: $this->client->getIdClient(),
            commun: true,
            numBonLivraison: $this->numeroJetable('BLSBC-TOCTOU'),
            lignes: [
                new LigneLivraisonSansBonCommandeCommande(idProduit: (string) $produit1->getIdProduit(), quantite: '10'),
                new LigneLivraisonSansBonCommandeCommande(idProduit: (string) $produit2->getIdProduit(), quantite: '10'),
            ],
        );
        $bonLivraison = $this->validerLivraisonSansBonCommandeUseCase->execute($donnees, 'testeur.toctou')->bonLivraison;
        $commande = $bonLivraison->getCommande();
        self::assertNotNull($commande);
        self::assertTrue($commande->estAutoGenereeModifiable(), 'Précondition : SBC non régularisé, encore modifiable/cascadable.');

        $ligneCdeAvant = $this->connection->fetchAllAssociative(
            'SELECT * FROM LigneCde WHERE IDCommande = ? ORDER BY IDProduit',
            [$commande->getIdCommande()],
        );
        self::assertCount(2, $ligneCdeAvant);

        // Régularisation CONCURRENTE simulée : commit d'une AUTRE session,
        // contourne volontairement l'EntityManager.
        $this->connection->executeStatement(
            'UPDATE Commande SET EstRegularise = 1 WHERE IDCommande = ?',
            [$commande->getIdCommande()],
        );

        // Précondition du test : l'objet PHP déjà chargé reste PÉRIMÉ tant
        // qu'il n'est pas explicitement relu — sans le fix, c'est CET objet
        // (retourné par `$bonLivraison->getCommande()` dans le use case) que
        // `estAutoGenereeModifiable()` testerait, à tort.
        self::assertFalse($commande->isEstRegularise(), 'L\'entité PHP en mémoire doit rester périmée avant relecture sous verrou (précondition du scénario de course).');

        $perimetreMagasin1 = new PerimetreMagasin(estAdministrateur: false, idsMagasinsVisibles: [(string) $this->magasin1->getIdMagasin()]);

        $this->useCase->execute(
            $bonLivraison,
            $perimetreMagasin1,
            [new LigneBonLivraisonCommande(idProduit: (string) $produit1->getIdProduit(), quantite: '6')],
            'magasinier1.toctou',
        );

        // La LigneBL a bien changé : le mécanisme ligne à ligne lui-même
        // reste inconditionnel.
        $ligneBLApres = $this->connection->fetchAssociative(
            'SELECT * FROM LigneBL WHERE IDBonLivraison = ? AND IDProduit = ?',
            [$bonLivraison->getIdBonLivraison(), $produit1->getIdProduit()],
        );
        self::assertNotFalse($ligneBLApres);
        self::assertSame('6', (string) $ligneBLApres['Quantité'], 'La ligne du BL doit avoir été modifiée normalement.');

        // Les LigneCde, elles, doivent être restées EXACTEMENT comme avant :
        // la commande vient d'être régularisée (vue par la relecture sous
        // verrou), donc traitée comme le Cas 1 — jamais resynchronisée.
        $ligneCdeApres = $this->connection->fetchAllAssociative(
            'SELECT * FROM LigneCde WHERE IDCommande = ? ORDER BY IDProduit',
            [$commande->getIdCommande()],
        );
        self::assertSame(
            $ligneCdeAvant,
            $ligneCdeApres,
            'Sans le fix Important #1, la commande venant d\'être régularisée aurait quand même été resynchronisée (LigneCde écrasées) car le use case aurait utilisé l\'objet Commande PÉRIMÉ (EstRegularise encore false en mémoire).',
        );
    }

    /**
     * Finding Important #4.2 (revue finale whole-branch) — test de
     * non-régression, garde-fou direct pour le bug corrigé par le fix
     * Important #1 : sur un BL `commun` Cas 2 (SBC) DÉJÀ régularisé (même en
     * concurrence avec le formulaire ouvert), une ANNULATION ligne à ligne
     * de la portion d'un magasinier ne doit JAMAIS toucher aux `LigneCde` de
     * la commande — contrairement au cas auto-généré non régularisé
     * (`testAnnulationDeLaPortionRestockeSansToucherAuMagasinDeLAutre` ne
     * couvre que la partie LigneBL/stock ; ce test-ci vérifie spécifiquement
     * le pont vers `LigneCde`, jamais exercé par les tests existants pour
     * une annulation régularisée).
     *
     * Aurait ÉCHOUÉ avant le fix Important #1 : sans la relecture sous
     * verrou pessimiste, le use case aurait utilisé l'objet `Commande`
     * périmé (`EstRegularise` encore `false` en mémoire), traité la
     * commande comme encore auto-générée modifiable, et appelé
     * `resynchroniserLigneCde()` — qui aurait alors RECONSTRUIT les
     * `LigneCde` à partir des SEULES `LigneBL` restantes après annulation de
     * la portion du magasin 1 (donc SANS la ligne du magasin 1),
     * détruisant silencieusement la vraie quantité commandée par le client
     * pour ce produit.
     */
    public function testSurUneCommandeSbcDejaRegulariseeLAnnulationLigneALigneNeTouchePasLesLigneCde(): void
    {
        $produit1 = $this->creerProduitJetable($this->magasin1);
        $produit2 = $this->creerProduitJetable($this->magasin2);
        $this->approvisionnerJetable($produit1, 20);
        $this->approvisionnerJetable($produit2, 20);

        $donnees = new ValiderLivraisonSansBonCommandeCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idClient: $this->client->getIdClient(),
            commun: true,
            numBonLivraison: $this->numeroJetable('BLSBC-GARDE'),
            lignes: [
                new LigneLivraisonSansBonCommandeCommande(idProduit: (string) $produit1->getIdProduit(), quantite: '10'),
                new LigneLivraisonSansBonCommandeCommande(idProduit: (string) $produit2->getIdProduit(), quantite: '10'),
            ],
        );
        $bonLivraison = $this->validerLivraisonSansBonCommandeUseCase->execute($donnees, 'testeur.garde-sbc')->bonLivraison;
        $commande = $bonLivraison->getCommande();
        self::assertNotNull($commande);
        self::assertTrue($commande->estAutoGenereeModifiable(), 'Précondition avant régularisation.');

        $ligneCdeAvant = $this->connection->fetchAllAssociative(
            'SELECT * FROM LigneCde WHERE IDCommande = ? ORDER BY IDProduit',
            [$commande->getIdCommande()],
        );
        self::assertCount(2, $ligneCdeAvant);

        // Régularisation — CONCURRENTE (SQL direct, même patron que le test
        // de concurrence ci-dessus) : simule le vrai scénario multi-requête
        // (formulaire ouvert par le magasinier 1 pendant qu'un autre
        // utilisateur régularise la commande).
        $this->connection->executeStatement(
            'UPDATE Commande SET EstRegularise = 1 WHERE IDCommande = ?',
            [$commande->getIdCommande()],
        );

        $perimetreMagasin1 = new PerimetreMagasin(estAdministrateur: false, idsMagasinsVisibles: [(string) $this->magasin1->getIdMagasin()]);

        // Annulation PURE de la portion du magasin 1 (liste vide).
        $this->useCase->execute(
            $bonLivraison,
            $perimetreMagasin1,
            [],
            'magasinier1.garde-sbc-regularise',
        );

        $lignesBLMagasin1Apres = $this->connection->fetchAllAssociative(
            'SELECT * FROM LigneBL WHERE IDBonLivraison = ? AND IDProduit = ?',
            [$bonLivraison->getIdBonLivraison(), $produit1->getIdProduit()],
        );
        self::assertCount(0, $lignesBLMagasin1Apres, 'La LigneBL du magasin 1 doit avoir disparu (annulation pure de sa portion).');

        // Les LigneCde, elles, doivent rester EXACTEMENT comme avant : la
        // commande est régularisée, jamais resynchronisée, même après une
        // annulation de portion. C'est le scénario qui aurait échoué avant
        // le fix Important #1.
        $ligneCdeApres = $this->connection->fetchAllAssociative(
            'SELECT * FROM LigneCde WHERE IDCommande = ? ORDER BY IDProduit',
            [$commande->getIdCommande()],
        );
        self::assertSame(
            $ligneCdeAvant,
            $ligneCdeApres,
            'La LigneCde du produit du magasin 1 (encore commandée par le VRAI client) ne doit JAMAIS disparaître à cause d\'une annulation de livraison sur une commande déjà régularisée.',
        );
    }

    private function validerBLJetable(Commande $commande, string $numBonLivraison, array $quantitesParIdProduit): BonLivraison
    {
        $lignes = [];
        foreach ($quantitesParIdProduit as $idProduit => $quantite) {
            $lignes[] = new LigneBonLivraisonCommande(idProduit: (string) $idProduit, quantite: (string) $quantite);
        }

        $donnees = new \App\Application\Command\ValiderBonLivraisonCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idCommande: $commande->getIdCommande(),
            numBonLivraison: $numBonLivraison,
            lignes: $lignes,
        );

        return $this->validerBonLivraisonUseCase->execute($commande, $donnees, 'testeur.uc-m4-06-07-t6')->bonLivraison;
    }

    private function creerCommandeJetable(Produit $produit, int $quantite, bool $commun): Commande
    {
        $commande = new CreerCommandeCommande(
            idClient: $this->client->getIdClient(),
            idMagasin: null,
            commun: $commun,
            dateCommande: new \DateTimeImmutable('2026-02-01'),
            numeroBonCommande: $this->numeroJetable('BC'),
            lignes: [new LigneCommandeCommande(idProduit: (string) $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        return $this->creerCommandeUseCase->execute($commande, 'testeur.uc-m4-06-07-t6')->commande;
    }

    /**
     * @param list<array{produit: Produit, quantite: int}> $lignes
     */
    private function creerCommandeJetableMultiLignes(array $lignes, bool $commun): Commande
    {
        $commande = new CreerCommandeCommande(
            idClient: $this->client->getIdClient(),
            idMagasin: null,
            commun: $commun,
            dateCommande: new \DateTimeImmutable('2026-02-01'),
            numeroBonCommande: $this->numeroJetable('BC'),
            lignes: array_map(
                static fn (array $ligne): LigneCommandeCommande => new LigneCommandeCommande(
                    idProduit: (string) $ligne['produit']->getIdProduit(),
                    quantite: (string) $ligne['quantite'],
                ),
                $lignes,
            ),
        );

        return $this->creerCommandeUseCase->execute($commande, 'testeur.uc-m4-06-07-t6')->commande;
    }

    private function approvisionnerJetable(Produit $produit, int $quantite): void
    {
        $commande = new SaisirEntreeStockCommande(
            idMagasin: $produit->getMagasin()?->getIdMagasin(),
            idFournisseur: $this->fournisseur->getIdFournisseur(),
            refLivraison: $this->numeroJetable('APP'),
            dateAppro: new \DateTimeImmutable('2026-01-01'),
            lignes: [new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        $this->saisirEntreeStockUseCase->execute($commande, 'testeur.uc-m4-06-07-t6');
    }

    private function creerProduitJetable(Magasin $magasin): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: $this->numeroJetable('T6MP'),
            libelle: 'Produit jetable UC-M4-06/07 (Tâche 6)',
            description: null,
            idMagasin: $magasin->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.uc-m4-06-07-t6')->produit;
    }

    private function numeroJetable(string $prefixe): string
    {
        return sprintf('%s-T6%s%02d', $prefixe, substr(uniqid(), -10), $this->compteur++);
    }
}
