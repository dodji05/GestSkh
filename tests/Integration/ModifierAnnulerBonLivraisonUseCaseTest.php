<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerCommandeCommande;
use App\Application\Command\CreerModifierProduitCommande;
use App\Application\Command\LigneBonLivraisonCommande;
use App\Application\Command\LigneCommandeCommande;
use App\Application\Command\LigneEntreeStockCommande;
use App\Application\Command\LigneLivraisonSansBonCommandeCommande;
use App\Application\Command\LigneVenteDirecteCommande;
use App\Application\Command\RegulariserCommandeCommande;
use App\Application\Command\SaisirEntreeStockCommande;
use App\Application\Command\ValiderBonLivraisonCommande;
use App\Application\Command\ValiderLivraisonSansBonCommandeCommande;
use App\Application\Command\ValiderVenteDirecteCommande;
use App\Application\UseCase\CreerCommandeUseCase;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Application\UseCase\ModifierAnnulerBonLivraisonUseCase;
use App\Application\UseCase\RegulariserCommandeUseCase;
use App\Application\UseCase\SaisirEntreeStockUseCase;
use App\Application\UseCase\ValiderBonLivraisonUseCase;
use App\Application\UseCase\ValiderLivraisonSansBonCommandeUseCase;
use App\Application\UseCase\ValiderVenteDirecteUseCase;
use App\Domain\Entity\BonLivraison;
use App\Domain\Entity\Client;
use App\Domain\Entity\Commande;
use App\Domain\Entity\Fournisseur;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Exception\QuantiteLivreeExcedentaireException;
use App\Domain\Exception\StockInsuffisantException;
use App\Domain\Service\EtatCommandeCalculateur;
use App\Domain\Service\PerimetreMagasin;
use App\Infrastructure\Repository\LigneBLRepository;
use App\Infrastructure\Repository\LigneCdeRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * UC-M4-06/07 (Tâche 5 du sous-lot ④ du module M4) —
 * `ModifierAnnulerBonLivraisonUseCase::execute()` (mécanisme DOCUMENT
 * ENTIER), contre la vraie base, le vrai `GestionnaireStock` et la vraie
 * table `AuditLog`.
 *
 * Patron STRUCTUREL prioritaire : `ModifierAnnulerEntreeStockUseCaseTest`
 * (M3, même mécanisme en 5 étapes : snapshot → annulation → suppression
 * physique → [recréation]). Patron de fixtures BL/Commande :
 * `ValiderBonLivraisonUseCaseTest` (sous-lot ①).
 *
 * ISOLATION — même patron que les deux fichiers cités : chaque test
 * s'exécute dans une transaction DBAL ouverte par setUp() et annulée par
 * tearDown().
 *
 * Couverture (brief Tâche 5) : modification nominale (RG-VTE-30 numéro
 * réutilisé, RG-VTE-28 NumFacture reporté, mouvements
 * ANNULATION_LIVRAISON+LIVRAISON, audit SUPPRESSION+CREATION, solde stock
 * net) · annulation pure T14 (commande redevient non soldée) · RG-VTE-31
 * (dépassement commandé / stock insuffisant, rien modifié) · RG-VTE-33
 * (snapshot toujours écrit puis intégralement annulé si la transaction
 * échoue plus tard) · BL `commun` traité par un ADMINISTRATEUR via ce
 * mécanisme document entier (par opposition à la Tâche 3, ligne à ligne,
 * réservée aux non-admins).
 */
final class ModifierAnnulerBonLivraisonUseCaseTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private ModifierAnnulerBonLivraisonUseCase $useCase;

    private ValiderBonLivraisonUseCase $validerBonLivraisonUseCase;

    private ValiderVenteDirecteUseCase $validerVenteDirecteUseCase;

    private ValiderLivraisonSansBonCommandeUseCase $validerLivraisonSansBonCommandeUseCase;

    private RegulariserCommandeUseCase $regulariserCommandeUseCase;

    private CreerCommandeUseCase $creerCommandeUseCase;

    private CreerModifierProduitUseCase $creerProduitUseCase;

    private SaisirEntreeStockUseCase $saisirEntreeStockUseCase;

    private LigneBLRepository $ligneBLRepository;

    private LigneCdeRepository $ligneCdeRepository;

    private EtatCommandeCalculateur $etatCommandeCalculateur;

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
        $this->useCase = self::getContainer()->get(ModifierAnnulerBonLivraisonUseCase::class);
        $this->validerBonLivraisonUseCase = self::getContainer()->get(ValiderBonLivraisonUseCase::class);
        $this->validerVenteDirecteUseCase = self::getContainer()->get(ValiderVenteDirecteUseCase::class);
        $this->validerLivraisonSansBonCommandeUseCase = self::getContainer()->get(ValiderLivraisonSansBonCommandeUseCase::class);
        $this->regulariserCommandeUseCase = self::getContainer()->get(RegulariserCommandeUseCase::class);
        $this->creerCommandeUseCase = self::getContainer()->get(CreerCommandeUseCase::class);
        $this->creerProduitUseCase = self::getContainer()->get(CreerModifierProduitUseCase::class);
        $this->saisirEntreeStockUseCase = self::getContainer()->get(SaisirEntreeStockUseCase::class);
        $this->ligneBLRepository = self::getContainer()->get(LigneBLRepository::class);
        $this->ligneCdeRepository = self::getContainer()->get(LigneCdeRepository::class);
        $this->etatCommandeCalculateur = self::getContainer()->get(EtatCommandeCalculateur::class);

        $this->connection->beginTransaction();

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        $magasin2 = $this->entityManager->getRepository(Magasin::class)->find('2');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        self::assertInstanceOf(Magasin::class, $magasin2, 'Précondition : le magasin 2 doit exister.');
        $this->magasin1 = $magasin1;
        $this->magasin2 = $magasin2;

        $client = new Client();
        $client->setNom('Client de test UC-M4-06/07 (Tâche 5)');
        $this->entityManager->persist($client);
        $this->entityManager->flush();
        $this->client = $client;

        $fournisseur = new Fournisseur();
        $fournisseur->setNomFournisseur('Fournisseur de test UC-M4-06/07 (Tâche 5)');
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
     * Modification nominale (T13) : l'ancien BL est physiquement supprimé,
     * un nouveau est recréé avec le MÊME NumBonLivraison (RG-VTE-30) et le
     * NumFacture d'origine reporté (RG-VTE-28), les mouvements
     * ANNULATION_LIVRAISON (E)/LIVRAISON (S) et l'audit SUPPRESSION/CREATION
     * sont écrits, et le solde de stock final reflète le solde NET (pas de
     * double-comptage) : `QtéEnStock` final = stock d'avant la TOUTE
     * PREMIÈRE livraison − la nouvelle quantité, PAS
     * `stock juste avant l'appel du use case` + ancienne quantité − nouvelle
     * quantité (les deux formules coïncident numériquement dans ce test
     * mono-produit/mono-ligne, mais seule la première exprime correctement
     * l'invariant : l'annulation restocke intégralement l'ancienne
     * livraison AVANT que la nouvelle ne soit appliquée).
     */
    public function testUneModificationNominaleRecreeLeBLAvecLeMemeNumeroEtLeSoldeDeStockNet(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 30);
        $stockAvantToutePremiereLivraison = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame('30', (string) $stockAvantToutePremiereLivraison);

        $commande = $this->creerCommandeJetable($produit, 20, false);
        $numBonLivraison = $this->numeroJetable('BL');
        $bonLivraison = $this->validerBLJetable($commande, $numBonLivraison, [$produit->getIdProduit() => '15']);
        $ancienId = $bonLivraison->getIdBonLivraison();

        // Champs modifiables (2026-08-27, décision du porteur de projet) :
        // NumFacture est désormais une saisie du formulaire de modification,
        // pas un champ automatiquement reporté — la valeur qui doit se
        // retrouver sur le BL recréé est celle SOUMISE dans `$nouvellesValeurs`
        // ci-dessous, pas une valeur préexistante sur le BL d'origine.
        $numFactureSoumis = 'FACT-'.substr((string) uniqid(), -8);

        $stockApresPremiereLivraison = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame('15', (string) $stockApresPremiereLivraison, '30 - 15 = 15.');

        $nouvellesValeurs = new ValiderBonLivraisonCommande(
            numFacture: $numFactureSoumis,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idCommande: $commande->getIdCommande(),
            numBonLivraison: $numBonLivraison,
            lignes: [new LigneBonLivraisonCommande(idProduit: (string) $produit->getIdProduit(), quantite: '8')],
        );

        $resultat = $this->useCase->execute($bonLivraison, $nouvellesValeurs, 'testeur.uc-m4-06-07-t5');

        self::assertNotNull($resultat->nouveauBonLivraison, 'T13 : une recréation doit avoir eu lieu.');
        $nouvelId = $resultat->nouveauBonLivraison->getIdBonLivraison();
        self::assertNotSame($ancienId, $nouvelId, 'La recréation doit porter un IDENTIFIANT différent (pas un UPDATE).');
        self::assertSame($numBonLivraison, $resultat->nouveauBonLivraison->getNumBonLivraison(), 'RG-VTE-30 : le numéro est réutilisé.');
        self::assertSame($numFactureSoumis, $resultat->nouveauBonLivraison->getNumFacture(), 'Champs modifiables : NumFacture soumis honoré.');

        $ancienEncore = $this->connection->fetchAssociative('SELECT IDBonLivraison FROM BonLivraison WHERE IDBonLivraison = ?', [$ancienId]);
        self::assertFalse($ancienEncore, 'L\'ancien BL doit avoir été physiquement supprimé.');

        $nouveauEnBase = $this->connection->fetchAssociative('SELECT * FROM BonLivraison WHERE IDBonLivraison = ?', [$nouvelId]);
        self::assertNotFalse($nouveauEnBase);
        self::assertSame($numBonLivraison, $nouveauEnBase['NumBonLivraison']);
        self::assertSame($numFactureSoumis, $nouveauEnBase['NumFacture']);

        $nouvelleLigne = $this->connection->fetchAssociative('SELECT * FROM LigneBL WHERE IDBonLivraison = ?', [$nouvelId]);
        self::assertNotFalse($nouvelleLigne);
        self::assertSame('8', (string) $nouvelleLigne['Quantité']);

        $mouvementsAnnulation = $this->connection->fetchAllAssociative(
            'SELECT * FROM MouvementStock WHERE IDProduit = ? AND TypeMouvement = ? AND IDDocumentSource = ?',
            [$produit->getIdProduit(), 'ANNULATION_LIVRAISON', $ancienId],
        );
        self::assertCount(1, $mouvementsAnnulation);
        self::assertSame('E', $mouvementsAnnulation[0]['Sens']);
        self::assertSame('15', (string) $mouvementsAnnulation[0]['Quantité']);
        self::assertSame('SYMFONY', $mouvementsAnnulation[0]['Application'], 'CLAUDE.md règle 7 : signé SYMFONY.');
        self::assertSame('MANUEL', $mouvementsAnnulation[0]['Origine']);
        self::assertSame($numBonLivraison, $mouvementsAnnulation[0]['NumDocumentSource'], 'NumDocumentSource survit à la suppression (CLAUDE.md).');
        self::assertSame('CLIENT', $mouvementsAnnulation[0]['TypeTiers']);
        self::assertSame($this->client->getIdClient(), (string) $mouvementsAnnulation[0]['IDTiers']);
        self::assertSame($this->client->getNom(), $mouvementsAnnulation[0]['NomTiers']);

        $mouvementsLivraison = $this->connection->fetchAllAssociative(
            'SELECT * FROM MouvementStock WHERE IDProduit = ? AND TypeMouvement = ? AND IDDocumentSource = ?',
            [$produit->getIdProduit(), 'LIVRAISON', $nouvelId],
        );
        self::assertCount(1, $mouvementsLivraison);
        self::assertSame('S', $mouvementsLivraison[0]['Sens']);
        self::assertSame('8', (string) $mouvementsLivraison[0]['Quantité']);

        $stockFinal = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame(
            (string) ((int) $stockAvantToutePremiereLivraison - 8),
            (string) $stockFinal,
            'Solde net : stock avant la toute première livraison (30) - nouvelle quantité (8) = 22, sans double-comptage.',
        );

        $auditsSuppression = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Entite = ? AND IDEntite = ? AND Action = ?',
            ['BonLivraison', $ancienId, 'SUPPRESSION'],
        );
        self::assertCount(1, $auditsSuppression, 'Exactement une entrée SUPPRESSION doit capturer le snapshot de l\'ancien BL.');
        self::assertNotNull($auditsSuppression[0]['AnciennesValeurs']);
        self::assertStringContainsString($numBonLivraison, (string) $auditsSuppression[0]['AnciennesValeurs']);

        $auditsCreation = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Entite = ? AND IDEntite = ? AND Action = ?',
            ['BonLivraison', $nouvelId, 'CREATION'],
        );
        self::assertCount(1, $auditsCreation, 'La recréation doit produire une entrée CREATION sur le NOUVEAU BL.');
    }

    /**
     * T14 — annulation pure (`$nouvellesValeurs = null`) : aucun nouveau BL
     * n'est créé, le stock est intégralement restocké (retour au niveau
     * d'avant la livraison originale), et la commande redevient non soldée
     * (RG-VTE-32, état CALCULÉ depuis l'agrégat livré/commandé — pas de
     * colonne à relire directement).
     */
    public function testUneAnnulationPureNeRecreeRienEtRestockeIntegralement(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 20);
        $commande = $this->creerCommandeJetable($produit, 20, false);
        $numBonLivraison = $this->numeroJetable('BL');
        $bonLivraison = $this->validerBLJetable($commande, $numBonLivraison, [$produit->getIdProduit() => '20']);
        $ancienId = $bonLivraison->getIdBonLivraison();

        $stockApresLivraison = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame('0', (string) $stockApresLivraison, 'Livraison totale : 20 - 20 = 0.');

        // Précondition : commande totalement soldée (livré == commandé),
        // donc absente des commandes non soldées AVANT l'annulation.
        $perimetreAdmin = new PerimetreMagasin(estAdministrateur: true, idsMagasinsVisibles: []);
        $idsAvant = array_map(
            static fn (Commande $c): ?string => $c->getIdCommande(),
            $this->etatCommandeCalculateur->commandesNonSoldeesVisiblesPar($perimetreAdmin),
        );
        self::assertNotContains($commande->getIdCommande(), $idsAvant, 'Précondition : la commande est soldée avant l\'annulation.');

        $resultat = $this->useCase->execute($bonLivraison, null, 'testeur.uc-m4-06-07-t5');

        self::assertNull($resultat->nouveauBonLivraison, 'T14 : aucune recréation.');

        $ancienEncore = $this->connection->fetchAssociative('SELECT IDBonLivraison FROM BonLivraison WHERE IDBonLivraison = ?', [$ancienId]);
        self::assertFalse($ancienEncore, 'Le BL doit avoir été physiquement supprimé.');

        $compteurBL = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM BonLivraison WHERE IDCommande = ?', [$commande->getIdCommande()]);
        self::assertSame(0, $compteurBL, 'Aucun BL ne doit subsister sur la commande.');

        $stockApresAnnulation = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame('20', (string) $stockApresAnnulation, 'Le stock doit revenir à son niveau d\'avant la livraison originale.');

        $this->entityManager->clear();
        $commandeRafraichie = $this->entityManager->getRepository(Commande::class)->find($commande->getIdCommande());
        self::assertInstanceOf(Commande::class, $commandeRafraichie);

        self::assertSame(
            0,
            $this->ligneBLRepository->quantiteLivreeParProduit($commandeRafraichie, $produit),
            'Plus rien de livré après annulation.',
        );
        self::assertSame(
            20,
            $this->ligneCdeRepository->quantiteCommandeeParProduit($commandeRafraichie, $produit),
            'La quantité commandée, elle, ne bouge jamais (une annulation de BL ne modifie pas la Commande).',
        );

        $idsApres = array_map(
            static fn (Commande $c): ?string => $c->getIdCommande(),
            $this->etatCommandeCalculateur->commandesNonSoldeesVisiblesPar($perimetreAdmin),
        );
        self::assertContains($commande->getIdCommande(), $idsApres, 'RG-VTE-32 : la commande redevient non soldée (ENREGISTREE/PARTIELLEMENT_LIVREE) après l\'annulation.');
    }

    /**
     * Fix I-4 (revue finale whole-branch, sous-lot ④) — RG-VTE-27 :
     * `RefBonLivraison` doit être remis à `null` après une annulation pure
     * (T14) quand c'était le SEUL BL de la commande — plus aucun « dernier BL
     * émis » à référencer.
     */
    public function testUneAnnulationPureRemetRefBonLivraisonANullQuandAucunBlNeReste(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 20);
        $commande = $this->creerCommandeJetable($produit, 20, false);
        $bonLivraison = $this->validerBLJetable($commande, $this->numeroJetable('BL'), [$produit->getIdProduit() => '20']);

        $this->entityManager->clear();
        $commandeAvant = $this->entityManager->getRepository(Commande::class)->find($commande->getIdCommande());
        self::assertInstanceOf(Commande::class, $commandeAvant);
        self::assertSame($bonLivraison->getNumBonLivraison(), $commandeAvant->getRefBonLivraison(), 'Précondition : RefBonLivraison pointe le BL juste validé.');

        $bonLivraisonAAnnuler = $this->entityManager->getRepository(BonLivraison::class)->find($bonLivraison->getIdBonLivraison());
        self::assertInstanceOf(BonLivraison::class, $bonLivraisonAAnnuler);

        $this->useCase->execute($bonLivraisonAAnnuler, null, 'testeur.uc-m4-06-07-t5');

        $this->entityManager->clear();
        $commandeApres = $this->entityManager->getRepository(Commande::class)->find($commande->getIdCommande());
        self::assertInstanceOf(Commande::class, $commandeApres);
        self::assertNull($commandeApres->getRefBonLivraison(), 'Plus aucun BL sur la commande : RefBonLivraison doit être remis à null (RG-VTE-27, décision (a)/(b), fix I-4).');
    }

    /**
     * Fix I-4 — quand il reste un AUTRE BL sur la commande après
     * l'annulation pure (Cas 1 `ALC`, livraisons multiples), `RefBonLivraison`
     * doit être reporté sur le numéro de ce BL restant, le plus récemment
     * émis — pas laissé à pointer le numéro du BL qui vient d'être
     * physiquement supprimé.
     */
    public function testUneAnnulationPureReporteRefBonLivraisonSurLeBlRestantLePlusRecent(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 20);
        $commande = $this->creerCommandeJetable($produit, 20, false);

        $numBonLivraison1 = $this->numeroJetable('BL');
        $bonLivraison1 = $this->validerBLJetable($commande, $numBonLivraison1, [$produit->getIdProduit() => '5']);

        $this->entityManager->clear();
        $commandeRafraichie = $this->entityManager->getRepository(Commande::class)->find($commande->getIdCommande());
        self::assertInstanceOf(Commande::class, $commandeRafraichie);

        $numBonLivraison2 = $this->numeroJetable('BL');
        $bonLivraison2 = $this->validerBLJetable($commandeRafraichie, $numBonLivraison2, [$produit->getIdProduit() => '5']);

        $this->entityManager->clear();
        $commandeAvant = $this->entityManager->getRepository(Commande::class)->find($commande->getIdCommande());
        self::assertInstanceOf(Commande::class, $commandeAvant);
        self::assertSame($numBonLivraison2, $commandeAvant->getRefBonLivraison(), 'Précondition : RefBonLivraison pointe le second (dernier) BL.');

        $bonLivraison2AAnnuler = $this->entityManager->getRepository(BonLivraison::class)->find($bonLivraison2->getIdBonLivraison());
        self::assertInstanceOf(BonLivraison::class, $bonLivraison2AAnnuler);

        // On annule le SECOND BL (le plus récent) : il doit rester le
        // premier, dont le numéro doit être reporté sur RefBonLivraison.
        $this->useCase->execute($bonLivraison2AAnnuler, null, 'testeur.uc-m4-06-07-t5');

        $this->entityManager->clear();
        $commandeApres = $this->entityManager->getRepository(Commande::class)->find($commande->getIdCommande());
        self::assertInstanceOf(Commande::class, $commandeApres);
        self::assertSame(
            $numBonLivraison1,
            $commandeApres->getRefBonLivraison(),
            'Fix I-4 : RefBonLivraison doit être reporté sur le BL restant (le premier), pas laissé à pointer le second BL supprimé.',
        );

        $compteurBL = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM BonLivraison WHERE IDCommande = ?', [$commande->getIdCommande()]);
        self::assertSame(1, $compteurBL, 'Précondition : un seul BL doit rester (le premier).');
    }

    /**
     * RG-VTE-31 (dépassement du commandé) : les nouvelles quantités, une
     * fois l'ancienne ligne retirée du décompte, dépassent la quantité
     * commandée -> `QuantiteLivreeExcedentaireException`, transaction
     * intégralement annulée : le BL d'origine est INTACT.
     */
    public function testUneModificationQuiDepasseLeCommandeEstRefuseeEtNeModifieRien(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 50);
        $commande = $this->creerCommandeJetable($produit, 20, false);
        $numBonLivraison = $this->numeroJetable('BL');
        $bonLivraison = $this->validerBLJetable($commande, $numBonLivraison, [$produit->getIdProduit() => '15']);
        $ancienId = $bonLivraison->getIdBonLivraison();

        $stockAvantTentative = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);

        $nouvellesValeurs = new ValiderBonLivraisonCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idCommande: $commande->getIdCommande(),
            numBonLivraison: $numBonLivraison,
            // 25 > 20 commandés (le dénombrement RECOMPTE à partir de 0
            // puisque l'ancienne ligne a déjà été supprimée à ce stade).
            lignes: [new LigneBonLivraisonCommande(idProduit: (string) $produit->getIdProduit(), quantite: '25')],
        );

        try {
            $this->useCase->execute($bonLivraison, $nouvellesValeurs, 'testeur.uc-m4-06-07-t5');
            self::fail('QuantiteLivreeExcedentaireException attendue.');
        } catch (QuantiteLivreeExcedentaireException) {
            // Attendu.
        }

        $ancienEncore = $this->connection->fetchAssociative('SELECT * FROM BonLivraison WHERE IDBonLivraison = ?', [$ancienId]);
        self::assertNotFalse($ancienEncore, 'RG-VTE-31 refusée : le BL d\'origine doit être INTACT (rollback complet).');
        self::assertSame($numBonLivraison, $ancienEncore['NumBonLivraison']);

        $ligneEncore = $this->connection->fetchAssociative('SELECT * FROM LigneBL WHERE IDBonLivraison = ?', [$ancienId]);
        self::assertNotFalse($ligneEncore, 'La ligne d\'origine ne doit pas avoir disparu.');
        self::assertSame('15', (string) $ligneEncore['Quantité']);

        $stockApresTentative = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame((string) $stockAvantTentative, (string) $stockApresTentative, 'Le stock ne doit pas avoir bougé.');

        $auditsSuppression = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Entite = ? AND IDEntite = ? AND Action = ?',
            ['BonLivraison', $ancienId, 'SUPPRESSION'],
        );
        self::assertCount(0, $auditsSuppression, 'Aucun snapshot ne doit subsister après rollback.');
    }

    /**
     * RG-VTE-31 (stock insuffisant) : les nouvelles quantités restent DANS
     * la limite commandée mais dépassent le stock physiquement disponible
     * une fois l'ancienne livraison restockée -> `StockInsuffisantException`,
     * transaction intégralement annulée.
     */
    public function testUneModificationAvecStockInsuffisantEstRefuseeEtNeModifieRien(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 15);
        // Commande large : la RG-VTE-20 ne doit PAS être ce qui bloque ici.
        $commande = $this->creerCommandeJetable($produit, 30, false);
        $numBonLivraison = $this->numeroJetable('BL');
        $bonLivraison = $this->validerBLJetable($commande, $numBonLivraison, [$produit->getIdProduit() => '10']);
        $ancienId = $bonLivraison->getIdBonLivraison();

        $stockAvantTentative = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame('5', (string) $stockAvantTentative, '15 - 10 = 5.');

        $nouvellesValeurs = new ValiderBonLivraisonCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idCommande: $commande->getIdCommande(),
            numBonLivraison: $numBonLivraison,
            // 20 <= 30 commandés (RG-VTE-20 passerait), mais après restockage
            // de l'ancienne ligne (+10), le disponible est 15 < 20.
            lignes: [new LigneBonLivraisonCommande(idProduit: (string) $produit->getIdProduit(), quantite: '20')],
        );

        try {
            $this->useCase->execute($bonLivraison, $nouvellesValeurs, 'testeur.uc-m4-06-07-t5');
            self::fail('StockInsuffisantException attendue.');
        } catch (StockInsuffisantException $exception) {
            self::assertSame(
                sprintf('Stock insuffisant pour %s : disponible %s, demandé %s.', $produit->getReference(), '15', '20'),
                $exception->getMessage(),
                'CLAUDE.md règle 8 : message exact de la matrice des règles.',
            );
        }

        $ancienEncore = $this->connection->fetchAssociative('SELECT * FROM BonLivraison WHERE IDBonLivraison = ?', [$ancienId]);
        self::assertNotFalse($ancienEncore, 'RG-VTE-31 refusée : le BL d\'origine doit être INTACT (rollback complet).');

        $ligneEncore = $this->connection->fetchAssociative('SELECT * FROM LigneBL WHERE IDBonLivraison = ?', [$ancienId]);
        self::assertNotFalse($ligneEncore);
        self::assertSame('10', (string) $ligneEncore['Quantité']);

        $stockApresTentative = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame('5', (string) $stockApresTentative, 'Le stock ne doit pas avoir bougé, malgré l\'annulation/restockage tenté puis annulé.');
    }

    /**
     * RG-VTE-33 : le snapshot SUPPRESSION est écrit (flush()) BIEN AVANT
     * l'échec (étape ① de l'algorithme, avant même l'annulation de stock et
     * la suppression physique) — mais comme la transaction ENGLOBANTE
     * échoue plus tard (ici : `StockInsuffisantException` levée pendant la
     * recréation, la toute dernière étape), ce snapshot doit lui aussi être
     * défait par le rollback : AUCUNE trace d'audit orpheline ne doit
     * subsister, exactement comme si l'opération n'avait jamais commencé.
     */
    public function testLeSnapshotEcritTotAvecUnFlushEstAnnuleParUnEchecTardifDeLaTransaction(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 12);
        $commande = $this->creerCommandeJetable($produit, 40, false);
        $numBonLivraison = $this->numeroJetable('BL');
        $bonLivraison = $this->validerBLJetable($commande, $numBonLivraison, [$produit->getIdProduit() => '10']);
        $ancienId = $bonLivraison->getIdBonLivraison();

        // Stock disponible après restockage de l'ancienne ligne : 2 + 10 = 12.
        $nouvellesValeurs = new ValiderBonLivraisonCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idCommande: $commande->getIdCommande(),
            numBonLivraison: $numBonLivraison,
            lignes: [new LigneBonLivraisonCommande(idProduit: (string) $produit->getIdProduit(), quantite: '20')],
        );

        try {
            $this->useCase->execute($bonLivraison, $nouvellesValeurs, 'testeur.uc-m4-06-07-t5');
            self::fail('StockInsuffisantException attendue (échec TARDIF, après le snapshot déjà flush()).');
        } catch (StockInsuffisantException) {
            // Attendu — c'est l'état final, post-rollback, qui nous intéresse.
        }

        $auditsSuppression = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Entite = ? AND IDEntite = ? AND Action = ?',
            ['BonLivraison', $ancienId, 'SUPPRESSION'],
        );
        self::assertCount(0, $auditsSuppression, 'RG-VTE-33 : aucune trace d\'audit orpheline ne doit subsister après le rollback complet, même si le snapshot avait été flush() tôt dans la transaction.');

        $auditsCreation = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Entite = ? AND Action = ?',
            ['BonLivraison', 'CREATION'],
        );
        foreach ($auditsCreation as $audit) {
            self::assertNotSame($ancienId, $audit['NumDocument'] ?? null);
        }

        $mouvementsAnnulation = $this->connection->fetchAllAssociative(
            'SELECT * FROM MouvementStock WHERE IDProduit = ? AND TypeMouvement = ?',
            [$produit->getIdProduit(), 'ANNULATION_LIVRAISON'],
        );
        self::assertCount(0, $mouvementsAnnulation, 'Aucun mouvement d\'annulation ne doit subsister : le rollback a tout défait.');

        $ancienEncore = $this->connection->fetchAssociative('SELECT * FROM BonLivraison WHERE IDBonLivraison = ?', [$ancienId]);
        self::assertNotFalse($ancienEncore, 'Le BL d\'origine doit être toujours présent, intact.');

        $stock = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame('2', (string) $stock, '12 - 10 = 2, inchangé après le rollback.');
    }

    /**
     * BL `commun` (produits des DEUX magasins) traité par ce mécanisme
     * DOCUMENT ENTIER — utilisable par un acteur ADMINISTRATEUR (au
     * contraire de la Tâche 3, `ModifierAnnulerLignesBonLivraisonCommunesUseCase`,
     * réservée au mécanisme ligne à ligne pour les non-admins). Ce use case
     * ne connaît pas le rôle de l'appelant : le test prouve seulement que
     * TOUTES les lignes, des DEUX magasins, sont bien annulées puis
     * recréées par ce mécanisme, sans distinction de magasin.
     */
    public function testUnBLCommunEstTraiteIntegralementParLeMecanismeDocumentEntier(): void
    {
        $produitMagasin1 = $this->creerProduitJetable($this->magasin1);
        $produitMagasin2 = $this->creerProduitJetable($this->magasin2);
        $this->approvisionnerJetable($produitMagasin1, 20);
        $this->approvisionnerJetable($produitMagasin2, 20);

        $commande = $this->creerCommandeJetableMultiLignes(
            [
                ['produit' => $produitMagasin1, 'quantite' => 10],
                ['produit' => $produitMagasin2, 'quantite' => 10],
            ],
            true,
        );
        self::assertTrue($commande->isCommun());

        $numBonLivraison = $this->numeroJetable('BL');
        $bonLivraison = $this->validerBLJetable($commande, $numBonLivraison, [
            $produitMagasin1->getIdProduit() => '10',
            $produitMagasin2->getIdProduit() => '10',
        ]);
        self::assertTrue($bonLivraison->isCommun(), 'Commun HÉRITÉ de la Commande (Décision #3).');
        $ancienId = $bonLivraison->getIdBonLivraison();

        $lignesOrigine = $this->connection->fetchAllAssociative('SELECT * FROM LigneBL WHERE IDBonLivraison = ?', [$ancienId]);
        self::assertCount(2, $lignesOrigine, 'Le BL commun doit porter les DEUX lignes, des deux magasins.');

        $nouvellesValeurs = new ValiderBonLivraisonCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idCommande: $commande->getIdCommande(),
            numBonLivraison: $numBonLivraison,
            lignes: [
                new LigneBonLivraisonCommande(idProduit: (string) $produitMagasin1->getIdProduit(), quantite: '6'),
                new LigneBonLivraisonCommande(idProduit: (string) $produitMagasin2->getIdProduit(), quantite: '7'),
            ],
        );

        // Le use case ne connaît pas le rôle de l'appelant (document entier,
        // TOUJOURS) — un ADMINISTRATEUR est le seul acteur légitime pour ce
        // chemin sur un BL commun (routage réservé au contrôleur, Tâche 4),
        // mais rien ici ne distingue admin/non-admin : c'est le POINT du
        // test, prouver que le mécanisme document entier fonctionne
        // correctement sur un document commun, lignes des deux magasins
        // comprises.
        $resultat = $this->useCase->execute($bonLivraison, $nouvellesValeurs, 'admin.uc-m4-06-07-t5');

        self::assertNotNull($resultat->nouveauBonLivraison);
        self::assertTrue($resultat->nouveauBonLivraison->isCommun(), 'Le nouveau BL doit rester commun.');
        $nouvelId = $resultat->nouveauBonLivraison->getIdBonLivraison();

        $ancienEncore = $this->connection->fetchAssociative('SELECT * FROM BonLivraison WHERE IDBonLivraison = ?', [$ancienId]);
        self::assertFalse($ancienEncore, 'L\'ANCIEN BL commun doit avoir été physiquement supprimé — lignes des DEUX magasins comprises.');

        $ligneAncienneMagasin1 = $this->connection->fetchAllAssociative('SELECT * FROM LigneBL WHERE IDBonLivraison = ?', [$ancienId]);
        self::assertCount(0, $ligneAncienneMagasin1, 'Aucune ligne de l\'ancien BL ne doit subsister — y compris celle du second magasin.');

        $nouvellesLignes = $this->connection->fetchAllAssociative('SELECT * FROM LigneBL WHERE IDBonLivraison = ? ORDER BY IDProduit ASC', [$nouvelId]);
        self::assertCount(2, $nouvellesLignes, 'Le NOUVEAU BL doit porter les DEUX nouvelles lignes, des deux magasins.');

        $quantitesParProduit = [];
        foreach ($nouvellesLignes as $ligne) {
            $quantitesParProduit[(string) $ligne['IDProduit']] = (string) $ligne['Quantité'];
        }
        self::assertSame('6', $quantitesParProduit[(string) $produitMagasin1->getIdProduit()]);
        self::assertSame('7', $quantitesParProduit[(string) $produitMagasin2->getIdProduit()]);

        // Mouvements ANNULATION_LIVRAISON + LIVRAISON pour CHAQUE produit,
        // des DEUX magasins — pas seulement celui du magasin de l'en-tête.
        foreach ([$produitMagasin1, $produitMagasin2] as $produit) {
            $annulation = $this->connection->fetchAllAssociative(
                'SELECT * FROM MouvementStock WHERE IDProduit = ? AND TypeMouvement = ? AND IDDocumentSource = ?',
                [$produit->getIdProduit(), 'ANNULATION_LIVRAISON', $ancienId],
            );
            self::assertCount(1, $annulation, sprintf('Un mouvement d\'annulation attendu pour le produit du magasin %s.', $produit->getMagasin()?->getIdMagasin()));

            $livraison = $this->connection->fetchAllAssociative(
                'SELECT * FROM MouvementStock WHERE IDProduit = ? AND TypeMouvement = ? AND IDDocumentSource = ?',
                [$produit->getIdProduit(), 'LIVRAISON', $nouvelId],
            );
            self::assertCount(1, $livraison, sprintf('Un mouvement de livraison attendu pour le produit du magasin %s.', $produit->getMagasin()?->getIdMagasin()));
        }

        $stockMagasin1 = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produitMagasin1->getIdProduit()]);
        self::assertSame('14', (string) $stockMagasin1, '20 - 6 = 14.');
        $stockMagasin2 = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produitMagasin2->getIdProduit()]);
        self::assertSame('13', (string) $stockMagasin2, '20 - 7 = 13.');

        $auditsSuppression = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Entite = ? AND IDEntite = ? AND Action = ?',
            ['BonLivraison', $ancienId, 'SUPPRESSION'],
        );
        self::assertCount(1, $auditsSuppression);
        $snapshot = json_decode((string) $auditsSuppression[0]['AnciennesValeurs'], true, flags: \JSON_THROW_ON_ERROR);
        self::assertTrue($snapshot['commun'], 'Le snapshot doit capturer commun=true.');
        self::assertCount(2, $snapshot['lignes'], 'Le snapshot doit capturer les DEUX lignes du document commun.');
    }

    // -----------------------------------------------------------------
    // Cascade Commande (spec 2026-08-27-ecran-resume-bl-design.md §4a).
    // -----------------------------------------------------------------

    public function testAnnulerUnBlVenteDirecteSupprimeLaCommandeEtSesLigneCdeEnCascade(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 10);
        $bonLivraison = $this->validerVenteDirecteJetable($produit, 5);
        $idCommande = $bonLivraison->getCommande()?->getIdCommande();
        self::assertNotNull($idCommande);

        $this->useCase->execute($bonLivraison, null, 'testeur.cascade-vd-annuler');

        $commandeApres = $this->connection->fetchAssociative('SELECT * FROM Commande WHERE IDCommande = ?', [$idCommande]);
        self::assertFalse($commandeApres, 'La Commande auto-générée (VD) doit avoir été supprimée en cascade.');

        $lignesCdeApres = $this->connection->fetchAllAssociative('SELECT * FROM LigneCde WHERE IDCommande = ?', [$idCommande]);
        self::assertCount(0, $lignesCdeApres, 'Les LigneCde doivent avoir été supprimées en cascade.');
    }

    public function testAnnulerUnBlSbcNonRegulariseSupprimeLaCommandeEnCascade(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 10);
        $bonLivraison = $this->validerLivraisonSansBonCommandeJetable($produit, 5);
        $idCommande = $bonLivraison->getCommande()?->getIdCommande();
        self::assertNotNull($idCommande);

        $this->useCase->execute($bonLivraison, null, 'testeur.cascade-sbc-annuler');

        $commandeApres = $this->connection->fetchAssociative('SELECT * FROM Commande WHERE IDCommande = ?', [$idCommande]);
        self::assertFalse($commandeApres, 'La Commande auto-générée (SBC non régularisé) doit avoir été supprimée en cascade.');
    }

    public function testAnnulerUnBlSbcRegulariseNeSupprimePasLaCommande(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 10);
        $bonLivraison = $this->validerLivraisonSansBonCommandeJetable($produit, 5);
        $commande = $bonLivraison->getCommande();
        self::assertNotNull($commande);
        $idCommande = $commande->getIdCommande();

        $this->regulariserCommandeUseCase->execute(
            $commande,
            new RegulariserCommandeCommande(numeroBonCommande: 'BC-REEL-'.substr(uniqid(), -8)),
            'testeur.cascade-sbc-regularise',
        );

        $this->useCase->execute($bonLivraison, null, 'testeur.cascade-sbc-regularise-annuler');

        $commandeApres = $this->connection->fetchAssociative('SELECT * FROM Commande WHERE IDCommande = ?', [$idCommande]);
        self::assertNotFalse($commandeApres, 'Une Commande régularisée doit être traitée comme le Cas 1 : jamais supprimée en cascade.');
    }

    public function testAnnulerUnBlAlcNeSupprimePasLaCommande(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 10);
        $commande = $this->creerCommandeJetable($produit, 5, false);
        $idCommande = $commande->getIdCommande();
        $bonLivraison = $this->validerBLJetable($commande, $this->numeroJetable('BL'), [$produit->getIdProduit() => '5']);

        $this->useCase->execute($bonLivraison, null, 'testeur.cascade-alc-annuler');

        $commandeApres = $this->connection->fetchAssociative('SELECT * FROM Commande WHERE IDCommande = ?', [$idCommande]);
        self::assertNotFalse($commandeApres, 'Non-régression : une Commande Cas 1 (ALC) ne doit jamais être supprimée en cascade.');
    }

    public function testModifierUnBlVenteDirecteResynchroniseLesLigneCde(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 20);
        $bonLivraison = $this->validerVenteDirecteJetable($produit, 5);
        $commande = $bonLivraison->getCommande();
        self::assertNotNull($commande);

        $nouvellesValeurs = new ValiderBonLivraisonCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idCommande: $commande->getIdCommande(),
            numBonLivraison: $bonLivraison->getNumBonLivraison(),
            lignes: [new LigneBonLivraisonCommande(idProduit: (string) $produit->getIdProduit(), quantite: '8')],
        );

        $this->useCase->execute($bonLivraison, $nouvellesValeurs, 'testeur.cascade-vd-modifier');

        $ligneCdeApres = $this->connection->fetchAllAssociative('SELECT * FROM LigneCde WHERE IDCommande = ?', [$commande->getIdCommande()]);
        self::assertCount(1, $ligneCdeApres);
        self::assertSame('8', (string) $ligneCdeApres[0]['Quantité'], 'La LigneCde doit refléter la nouvelle quantité livrée (RG-VTE-05).');
    }

    public function testModifierUnBlSbcRegulariseNeTouchePasLesLigneCde(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 20);
        $bonLivraison = $this->validerLivraisonSansBonCommandeJetable($produit, 5);
        $commande = $bonLivraison->getCommande();
        self::assertNotNull($commande);

        $this->regulariserCommandeUseCase->execute(
            $commande,
            new RegulariserCommandeCommande(numeroBonCommande: 'BC-REEL-'.substr(uniqid(), -8)),
            'testeur.cascade-sbc-regularise-modifier',
        );

        $ligneCdeAvant = $this->connection->fetchAllAssociative('SELECT * FROM LigneCde WHERE IDCommande = ?', [$commande->getIdCommande()]);
        self::assertCount(1, $ligneCdeAvant);
        self::assertSame('5', (string) $ligneCdeAvant[0]['Quantité']);

        $nouvellesValeurs = new ValiderBonLivraisonCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idCommande: $commande->getIdCommande(),
            numBonLivraison: $bonLivraison->getNumBonLivraison(),
            lignes: [new LigneBonLivraisonCommande(idProduit: (string) $produit->getIdProduit(), quantite: '2')],
        );

        $this->useCase->execute($bonLivraison, $nouvellesValeurs, 'testeur.cascade-sbc-regularise-modifier');

        $ligneCdeApres = $this->connection->fetchAllAssociative('SELECT * FROM LigneCde WHERE IDCommande = ?', [$commande->getIdCommande()]);
        self::assertCount(1, $ligneCdeApres);
        self::assertSame('5', (string) $ligneCdeApres[0]['Quantité'], 'Une Commande régularisée garde ses LigneCde d\'origine : jamais resynchronisées.');
    }

    /**
     * Client modifiable (2026-08-27, décision explicite du porteur de
     * projet) : le mécanisme annulation/recréation réémet un NOUVEAU
     * mouvement LIVRAISON — celui-ci doit porter le NOUVEAU client, tandis
     * que le mouvement ANNULATION_LIVRAISON déjà émis (restockage de
     * l'ancienne livraison) garde l'ANCIEN client. `Commande.client` est
     * également mis à jour, avec un audit MODIFICATION dédié.
     */
    public function testModifierUnBlChangeLeClientEtLesNouveauxMouvementsPortentLeNouveauClient(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 20);
        $commande = $this->creerCommandeJetable($produit, 10, false);
        $bonLivraison = $this->validerBLJetable($commande, $this->numeroJetable('BL'), [$produit->getIdProduit() => '5']);

        $nouveauClient = new Client();
        $nouveauClient->setNom('Client de remplacement '.substr(uniqid(), -8));
        $this->entityManager->persist($nouveauClient);
        $this->entityManager->flush();

        $nouvellesValeurs = new ValiderBonLivraisonCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idCommande: $commande->getIdCommande(),
            numBonLivraison: $bonLivraison->getNumBonLivraison(),
            lignes: [new LigneBonLivraisonCommande(idProduit: (string) $produit->getIdProduit(), quantite: '5')],
        );

        $resultat = $this->useCase->execute(
            $bonLivraison,
            $nouvellesValeurs,
            'testeur.client-modifiable',
            $nouveauClient->getIdClient(),
        );

        self::assertNotNull($resultat->nouveauBonLivraison);
        self::assertSame($nouveauClient->getIdClient(), $resultat->nouveauBonLivraison->getIdClient());

        $commandeEnBase = $this->connection->fetchAssociative('SELECT IDClient FROM Commande WHERE IDCommande = ?', [$commande->getIdCommande()]);
        self::assertNotFalse($commandeEnBase);
        self::assertSame($nouveauClient->getIdClient(), (string) $commandeEnBase['IDClient'], 'Commande.client doit avoir été mis à jour.');

        // Les DEUX DERNIERS mouvements (par ordre d'insertion) sont ceux
        // produits par CETTE modification — un LIVRAISON initial existe
        // déjà (celui de `validerBLJetable()` à la création du BL).
        $mouvements = $this->connection->fetchAllAssociative(
            "SELECT TypeMouvement, NomTiers FROM MouvementStock WHERE IDProduit = ? AND TypeMouvement IN ('ANNULATION_LIVRAISON', 'LIVRAISON') ORDER BY IDMouvement DESC LIMIT 2",
            [$produit->getIdProduit()],
        );
        self::assertCount(2, $mouvements);
        [$dernierMouvement, $avantDernierMouvement] = $mouvements;
        self::assertSame('LIVRAISON', $dernierMouvement['TypeMouvement']);
        self::assertSame($nouveauClient->getNom(), $dernierMouvement['NomTiers'], 'Le nouveau mouvement de livraison (la modification) porte le NOUVEAU client.');
        self::assertSame('ANNULATION_LIVRAISON', $avantDernierMouvement['TypeMouvement']);
        self::assertSame($this->client->getNom(), $avantDernierMouvement['NomTiers'], 'Le mouvement d\'annulation (restockage de l\'ancienne livraison) garde l\'ANCIEN client.');

        $auditClient = $this->connection->fetchAssociative(
            "SELECT * FROM AuditLog WHERE Entite = 'Commande' AND IDEntite = ? AND Motif = 'Changement de client depuis la modification du bon de livraison'",
            [$commande->getIdCommande()],
        );
        self::assertNotFalse($auditClient, 'Un audit MODIFICATION dédié doit tracer le changement de client.');
    }

    /**
     * Fix C-1 (repris de BonLivraisonModificationControllerTest, spec §5) :
     * `validerVenteDirecteJetable()`/`validerLivraisonSansBonCommandeJetable()`
     * — mêmes fixtures que le use case de création, adaptées à ce fichier.
     */
    private function validerVenteDirecteJetable(Produit $produit, int $quantite): BonLivraison
    {
        $donnees = new ValiderVenteDirecteCommande(
            numFacture: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idClient: $this->client->getIdClient(),
            commun: false,
            numBonLivraison: $this->numeroJetable('BLVD'),
            lignes: [new LigneVenteDirecteCommande(idProduit: (string) $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        return $this->validerVenteDirecteUseCase->execute($donnees, 'testeur.cascade')->bonLivraison;
    }

    private function validerLivraisonSansBonCommandeJetable(Produit $produit, int $quantite): BonLivraison
    {
        $donnees = new ValiderLivraisonSansBonCommandeCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idClient: $this->client->getIdClient(),
            commun: false,
            numBonLivraison: $this->numeroJetable('BLSBC'),
            lignes: [new LigneLivraisonSansBonCommandeCommande(idProduit: (string) $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        return $this->validerLivraisonSansBonCommandeUseCase->execute($donnees, 'testeur.cascade')->bonLivraison;
    }

    private function validerBLJetable(Commande $commande, string $numBonLivraison, array $quantitesParIdProduit): BonLivraison
    {
        $lignes = [];
        foreach ($quantitesParIdProduit as $idProduit => $quantite) {
            $lignes[] = new LigneBonLivraisonCommande(idProduit: (string) $idProduit, quantite: (string) $quantite);
        }

        $donnees = new ValiderBonLivraisonCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idCommande: $commande->getIdCommande(),
            numBonLivraison: $numBonLivraison,
            lignes: $lignes,
        );

        return $this->validerBonLivraisonUseCase->execute($commande, $donnees, 'testeur.uc-m4-06-07-t5')->bonLivraison;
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

        return $this->creerCommandeUseCase->execute($commande, 'testeur.uc-m4-06-07-t5')->commande;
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

        return $this->creerCommandeUseCase->execute($commande, 'testeur.uc-m4-06-07-t5')->commande;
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

        $this->saisirEntreeStockUseCase->execute($commande, 'testeur.uc-m4-06-07-t5');
    }

    private function creerProduitJetable(Magasin $magasin): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: $this->numeroJetable('T5MP'),
            libelle: 'Produit jetable UC-M4-06/07 (Tâche 5)',
            description: null,
            idMagasin: $magasin->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.uc-m4-06-07-t5')->produit;
    }

    private function numeroJetable(string $prefixe): string
    {
        return sprintf('%s-T5%s%02d', $prefixe, substr(uniqid(), -10), $this->compteur++);
    }
}
