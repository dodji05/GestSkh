<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerCommandeCommande;
use App\Application\Command\CreerModifierProduitCommande;
use App\Application\Command\LigneBonLivraisonCommande;
use App\Application\Command\LigneCommandeCommande;
use App\Application\Command\LigneEntreeStockCommande;
use App\Application\Command\ModifierCommandeCommande;
use App\Application\Command\SaisirEntreeStockCommande;
use App\Application\Command\ValiderBonLivraisonCommande;
use App\Application\UseCase\CreerCommandeUseCase;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Application\UseCase\ModifierCommandeUseCase;
use App\Application\UseCase\SaisirEntreeStockUseCase;
use App\Application\UseCase\ValiderBonLivraisonUseCase;
use App\Domain\Entity\Client;
use App\Domain\Entity\Commande;
use App\Domain\Entity\Fournisseur;
use App\Domain\Entity\LigneCde;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Exception\CommandeDejaLivreeException;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Task 6 (docs/superpowers/plans/2026-08-22-confirmation-bl-et-modification-bc.md) —
 * `ModifierCommandeUseCase` : modification intégrale d'un BC tant qu'aucun
 * BL n'y est associé. Pas de mécanisme snapshot/annulation/recréation
 * (contrairement à un BL validé) : une commande seule ne touche jamais le
 * stock, une simple mise à jour en place suffit
 * (docs/superpowers/specs/2026-08-22-confirmation-bl-et-modification-bc-design.md, §3).
 *
 * ISOLATION — même patron que `CreerCommandeUseCaseTest`.
 */
final class ModifierCommandeUseCaseTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private ModifierCommandeUseCase $useCase;

    private CreerCommandeUseCase $creerCommandeUseCase;

    private CreerModifierProduitUseCase $creerProduitUseCase;

    private ValiderBonLivraisonUseCase $validerBonLivraisonUseCase;

    private SaisirEntreeStockUseCase $saisirEntreeStockUseCase;

    private Magasin $magasin1;

    private Client $client;

    private Fournisseur $fournisseur;

    private int $compteur = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->useCase = self::getContainer()->get(ModifierCommandeUseCase::class);
        $this->creerCommandeUseCase = self::getContainer()->get(CreerCommandeUseCase::class);
        $this->creerProduitUseCase = self::getContainer()->get(CreerModifierProduitUseCase::class);
        $this->validerBonLivraisonUseCase = self::getContainer()->get(ValiderBonLivraisonUseCase::class);
        $this->saisirEntreeStockUseCase = self::getContainer()->get(SaisirEntreeStockUseCase::class);

        $this->connection->beginTransaction();

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        $this->magasin1 = $magasin1;

        $client = new Client();
        $client->setNom('Client de test ModifierCommandeUseCase');
        $this->entityManager->persist($client);
        $this->entityManager->flush();
        $this->client = $client;

        $fournisseur = new Fournisseur();
        $fournisseur->setNomFournisseur('Fournisseur de test ModifierCommandeUseCase');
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

    public function testModifieTousLesChampsEtRemplaceIntegralementLesLignes(): void
    {
        $produitA = $this->creerProduitJetable();
        $produitB = $this->creerProduitJetable();

        $commande = $this->creerCommandeUseCase->execute(
            new CreerCommandeCommande(
                idClient: $this->client->getIdClient(),
                idMagasin: null,
                commun: false,
                dateCommande: new \DateTimeImmutable('2026-08-01'),
                numeroBonCommande: 'BC-ORIGINAL',
                lignes: [new LigneCommandeCommande(idProduit: $produitA->getIdProduit(), quantite: '5')],
            ),
            'testeur.modif-nominal',
        )->commande;

        $autreClient = new Client();
        $autreClient->setNom('Autre client');
        $this->entityManager->persist($autreClient);
        $this->entityManager->flush();

        $resultat = $this->useCase->execute(
            $commande,
            new ModifierCommandeCommande(
                idCommande: (string) $commande->getIdCommande(),
                idClient: $autreClient->getIdClient(),
                commun: false,
                dateCommande: new \DateTimeImmutable('2026-08-10'),
                numeroBonCommande: 'BC-MODIFIE',
                lignes: [new LigneCommandeCommande(idProduit: $produitB->getIdProduit(), quantite: '9')],
            ),
            'testeur.modif-nominal',
        );

        self::assertSame($commande->getIdCommande(), $resultat->commande->getIdCommande(), 'Même commande mise à jour, pas une nouvelle.');
        self::assertSame($autreClient->getIdClient(), $resultat->commande->getClient()?->getIdClient());
        self::assertSame('BC-MODIFIE', $resultat->commande->getNumeroBonCommande());
        self::assertSame('2026-08-10', $resultat->commande->getDateCommande()?->format('Y-m-d'));

        $auditModification = $this->connection->fetchAssociative(
            'SELECT * FROM AuditLog WHERE Entite = ? AND IDEntite = ? AND Action = ? ORDER BY DateAction DESC LIMIT 1',
            ['Commande', $commande->getIdCommande(), 'MODIFICATION'],
        );
        self::assertNotFalse($auditModification, 'Une entrée AuditLog MODIFICATION doit avoir été écrite.');
        self::assertSame('SYMFONY', $auditModification['Application']);
        self::assertSame('BC-MODIFIE', $auditModification['NumDocument']);

        // I-1 (revue finale sous-lot ①) : l'audit MODIFICATION doit
        // journaliser l'état AVANT modification, pas seulement le nouveau —
        // sinon impossible de reconstituer ce qui a changé.
        $anciennesValeurs = json_decode((string) $auditModification['AnciennesValeurs'], true);
        self::assertIsArray($anciennesValeurs);
        self::assertSame('BC-ORIGINAL', $anciennesValeurs['numeroBonCommande']);

        $lignes = $this->connection->fetchAllAssociative(
            'SELECT IDProduit, Quantité FROM LigneCde WHERE IDCommande = ?',
            [$commande->getIdCommande()],
        );
        self::assertCount(1, $lignes, 'Les anciennes lignes doivent avoir été remplacées, pas cumulées.');
        self::assertSame($produitB->getIdProduit(), (string) $lignes[0]['IDProduit']);
        self::assertSame(9, (int) $lignes[0]['Quantité']);
    }

    public function testUnNumeroVideALaModificationEstRegenere(): void
    {
        $produit = $this->creerProduitJetable();

        $commande = $this->creerCommandeUseCase->execute(
            new CreerCommandeCommande(
                idClient: $this->client->getIdClient(),
                idMagasin: null,
                commun: false,
                dateCommande: new \DateTimeImmutable('2026-08-01'),
                numeroBonCommande: 'BC-A-REMPLACER',
                lignes: [new LigneCommandeCommande(idProduit: $produit->getIdProduit(), quantite: '4')],
            ),
            'testeur.modif-numero-vide',
        )->commande;

        $resultat = $this->useCase->execute(
            $commande,
            new ModifierCommandeCommande(
                idCommande: (string) $commande->getIdCommande(),
                idClient: $this->client->getIdClient(),
                commun: false,
                dateCommande: new \DateTimeImmutable('2026-08-01'),
                numeroBonCommande: null,
                lignes: [new LigneCommandeCommande(idProduit: $produit->getIdProduit(), quantite: '4')],
            ),
            'testeur.modif-numero-vide',
        );

        // Le numéro auto-généré est basé sur la date SYSTÈME au moment de
        // l'exécution (`GenerateurNumeroBonCommandeCas1::generer($idMagasin, $maintenant)`,
        // appelé avec "maintenant" par `ModifierCommandeUseCase`, jamais avec
        // `dateCommande` qui reste une date métier saisissable/antidatée) —
        // PAS la date de la commande ci-dessus (2026-08-01, fixe). Regex
        // année/mois calculée dynamiquement pour ne pas casser au
        // changement de mois (même correctif que `CommandeListeRenduControllerTest`).
        $anneeMoisAttendu = (new \DateTimeImmutable())->format('Y-m');
        self::assertMatchesRegularExpression('/^BC-1-'.$anneeMoisAttendu.'-\d{4}$/', (string) $resultat->commande->getNumeroBonCommande());
    }

    public function testRefuseLaModificationSiUnBonDeLivraisonExisteDeja(): void
    {
        $produit = $this->creerProduitJetable();
        $this->approvisionnerJetable($produit, 20);

        $commande = $this->creerCommandeUseCase->execute(
            new CreerCommandeCommande(
                idClient: $this->client->getIdClient(),
                idMagasin: null,
                commun: false,
                dateCommande: new \DateTimeImmutable('2026-08-01'),
                numeroBonCommande: 'BC-DEJA-LIVRE',
                lignes: [new LigneCommandeCommande(idProduit: $produit->getIdProduit(), quantite: '10')],
            ),
            'testeur.modif-refus',
        )->commande;

        $this->validerBonLivraisonUseCase->execute(
            $commande,
            new ValiderBonLivraisonCommande(
                numFacture: null,
                numProforma: null,
                dateLivraison: new \DateTimeImmutable('2026-02-01'),
                idCommande: (string) $commande->getIdCommande(),
                numBonLivraison: 'BL-MODIF-REFUS-'.substr(uniqid(), -8),
                lignes: [new LigneBonLivraisonCommande(idProduit: $produit->getIdProduit(), quantite: '10')],
            ),
            'testeur.modif-refus',
        );

        $this->expectException(CommandeDejaLivreeException::class);

        $this->useCase->execute(
            $commande,
            new ModifierCommandeCommande(
                idCommande: (string) $commande->getIdCommande(),
                idClient: $this->client->getIdClient(),
                commun: false,
                dateCommande: new \DateTimeImmutable('2026-08-01'),
                numeroBonCommande: 'BC-TENTATIVE-MODIF',
                lignes: [new LigneCommandeCommande(idProduit: $produit->getIdProduit(), quantite: '3')],
            ),
            'testeur.modif-refus',
        );
    }

    /**
     * I-2 (revue finale sous-lot ①) : garde-fou de TYPE — un BC de Cas 2
     * (`SBC`) ou Cas 3 (`VD`) ne doit jamais être modifiable par ce use case
     * (régularisation réservée à `REGULARISER_COMMANDE`). `CreerCommandeUseCase`
     * force toujours `ALC` (Cas 1) : on construit donc la commande
     * MANUELLEMENT ici, même patron que
     * `CommandeRepositoryCompterTest::creerCommandeJetable()`.
     */
    public function testRefuseLaModificationSiLeTypeNestPasAlc(): void
    {
        $produit = $this->creerProduitJetable();

        $commande = new Commande();
        $commande->setType('SBC');
        $commande->setClient($this->client);
        $commande->setIdMagasin($this->magasin1->getIdMagasin());
        $commande->setDateCommande(new \DateTimeImmutable('2026-08-01'));
        $commande->setNumeroBonCommande('BC-SBC-NON-MODIFIABLE');
        $commande->setSaisiPar('testeur.modif-type');
        $commande->setSaisiLe(new \DateTimeImmutable());
        $commande->setModifiePar('testeur.modif-type');
        $commande->setModifieLe(new \DateTimeImmutable());
        $commande->setEstTraitee(false);
        $commande->setEstCompleted(false);
        $commande->setEstRegularise(false);

        $this->entityManager->persist($commande);
        $this->entityManager->flush();

        $ligneCde = new LigneCde();
        $ligneCde->setCommande($commande);
        $ligneCde->setProduit($produit);
        $ligneCde->setReference($produit->getReference());
        $ligneCde->setLibProd($produit->getLibelle());
        $ligneCde->setQuantite(2);
        $this->entityManager->persist($ligneCde);
        $this->entityManager->flush();

        $this->expectException(CommandeDejaLivreeException::class);

        $this->useCase->execute(
            $commande,
            new ModifierCommandeCommande(
                idCommande: (string) $commande->getIdCommande(),
                idClient: $this->client->getIdClient(),
                commun: false,
                dateCommande: new \DateTimeImmutable('2026-08-01'),
                numeroBonCommande: 'BC-TENTATIVE-TYPE',
                lignes: [new LigneCommandeCommande(idProduit: $produit->getIdProduit(), quantite: '3')],
            ),
            'testeur.modif-type',
        );
    }

    private function creerProduitJetable(): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('T4MOD%s%02d', substr(uniqid(), -9), $this->compteur++),
            libelle: 'Produit modification BC',
            description: null,
            idMagasin: $this->magasin1->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.modif-produit')->produit;
    }

    /**
     * Approvisionnement RÉEL via `SaisirEntreeStockUseCase` — même patron
     * que `ValiderBonLivraisonUseCaseTest`/`CommandeRepositoryRechercheTest`.
     * `IDProduit` ne porte qu'un index NON unique sur `Stock`
     * (`WDIDX_Stock_IDProduit`) : un `INSERT ... ON DUPLICATE KEY UPDATE`
     * brut n'aurait rien dédupliqué contre la ligne à 0 déjà créée par
     * `CreerModifierProduitUseCase::execute()`
     * (`GestionnaireStock::initialiserStock()`, RG-REF-05) et aurait
     * produit une SECONDE ligne `Stock` pour le même produit — violant au
     * passage CLAUDE.md règle 4 (`GestionnaireStock` seul écrivain de
     * `Stock`).
     */
    private function approvisionnerJetable(Produit $produit, int $quantite): void
    {
        $commande = new SaisirEntreeStockCommande(
            idMagasin: $produit->getMagasin()?->getIdMagasin(),
            idFournisseur: $this->fournisseur->getIdFournisseur(),
            refLivraison: 'APP-T6MOD-'.substr(uniqid(), -8).'-'.$this->compteur++,
            dateAppro: new \DateTimeImmutable('2026-01-01'),
            lignes: [new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        $this->saisirEntreeStockUseCase->execute($commande, 'testeur.modif-appro');
    }
}
