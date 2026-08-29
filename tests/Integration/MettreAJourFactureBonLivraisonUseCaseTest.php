<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerCommandeCommande;
use App\Application\Command\CreerModifierProduitCommande;
use App\Application\Command\LigneBonLivraisonCommande;
use App\Application\Command\LigneCommandeCommande;
use App\Application\Command\LigneEntreeStockCommande;
use App\Application\Command\SaisirEntreeStockCommande;
use App\Application\Command\ValiderBonLivraisonCommande;
use App\Application\UseCase\CreerCommandeUseCase;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Application\UseCase\MettreAJourFactureBonLivraisonUseCase;
use App\Application\UseCase\SaisirEntreeStockUseCase;
use App\Application\UseCase\ValiderBonLivraisonUseCase;
use App\Domain\Entity\AuditLog;
use App\Domain\Entity\BonLivraison;
use App\Domain\Entity\Client;
use App\Domain\Entity\Fournisseur;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Exception\NumeroFactureDejaRenseigneException;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class MettreAJourFactureBonLivraisonUseCaseTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private MettreAJourFactureBonLivraisonUseCase $useCase;

    private Magasin $magasin1;

    private Client $client;

    private Fournisseur $fournisseur;

    private int $compteur = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        // `MettreAJourFactureBonLivraisonUseCase` est désormais constructor-
        // injecté par `BonLivraisonController::majFacture()` (Task 4) : le
        // compilateur DI le garde dans le conteneur (service référencé),
        // résolution via DI comme tous les autres tests de ce projet.
        $this->useCase = self::getContainer()->get(MettreAJourFactureBonLivraisonUseCase::class);

        $this->connection->beginTransaction();

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        $this->magasin1 = $magasin1;

        $client = new Client();
        $client->setNom('Client test maj facture '.substr(uniqid(), -8));
        $this->entityManager->persist($client);

        $fournisseur = new Fournisseur();
        $fournisseur->setNomFournisseur('Fournisseur test maj facture '.substr(uniqid(), -8));
        $this->entityManager->persist($fournisseur);

        $this->entityManager->flush();
        $this->client = $client;
        $this->fournisseur = $fournisseur;
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testMetAJourLeNumeroDeFactureEtCreeUneSeuleEntreeAuditLog(): void
    {
        $bl = $this->creerBlSansFacture();
        $idBl = $bl->getIdBonLivraison();
        self::assertNull($bl->getNumFacture(), 'Précondition : pas de facture avant l\'exécution.');

        $comptageAvant = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM AuditLog WHERE Entite = ? AND IDEntite = ?', ['BonLivraison', $idBl]);
        $avantExecution = new \DateTimeImmutable();

        $resultat = $this->useCase->execute($bl, 'FACT-2026-001', 'testeur.maj-facture');

        self::assertSame('FACT-2026-001', $resultat->getNumFacture());

        // Finding 1 (revue finale) : `ModifiePar`/`ModifieLe` (colonnes
        // legacy de traçabilité, CLAUDE.md « points d'attention ») ne
        // doivent pas rester périmées après cette écriture — même règle que
        // `ModifierAnnulerLignesBonLivraisonCommunesUseCase`.
        self::assertSame('testeur.maj-facture', $resultat->getModifiePar());
        self::assertInstanceOf(\DateTimeImmutable::class, $resultat->getModifieLe());
        self::assertGreaterThanOrEqual($avantExecution, $resultat->getModifieLe());

        $this->entityManager->clear();
        $blEnBase = $this->entityManager->getRepository(BonLivraison::class)->find($idBl);
        self::assertInstanceOf(BonLivraison::class, $blEnBase);
        self::assertSame('FACT-2026-001', $blEnBase->getNumFacture());
        self::assertSame('testeur.maj-facture', $blEnBase->getModifiePar(), 'ModifiePar doit être persisté en base, pas seulement en mémoire.');
        self::assertInstanceOf(\DateTimeImmutable::class, $blEnBase->getModifieLe());

        $comptageApres = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM AuditLog WHERE Entite = ? AND IDEntite = ?', ['BonLivraison', $idBl]);
        self::assertSame($comptageAvant + 1, $comptageApres, 'Exactement une entrée AuditLog par mise à jour — pas de double audit.');

        // `ValiderBonLivraisonUseCase` écrit déjà une entrée `CREATION` pour ce
        // même `(Entite, IDEntite)` lors de la validation du BL — filtrer sur
        // `action` cible précisément l'entrée écrite par CE use case.
        $entreeAudit = $this->entityManager->getRepository(AuditLog::class)->findOneBy(['entite' => 'BonLivraison', 'idEntite' => $idBl, 'action' => 'MODIFICATION']);
        self::assertInstanceOf(AuditLog::class, $entreeAudit);
        self::assertSame('MODIFICATION', $entreeAudit->getAction());
        self::assertSame('SYMFONY', $entreeAudit->getApplication());
        self::assertSame(['numFacture' => null], $entreeAudit->getAnciennesValeurs(), 'Ancienne valeur : le BL n\'avait pas de facture avant.');
        self::assertSame(['numFacture' => 'FACT-2026-001'], $entreeAudit->getNouvellesValeurs());
        self::assertSame('Mise à jour du numéro de facture', $entreeAudit->getMotif());
    }

    public function testRefuseSiLeNumeroDeFactureEstDejaRenseigne(): void
    {
        $bl = $this->creerBlAvecFacture('FACT-DEJA-LA');

        $this->expectException(NumeroFactureDejaRenseigneException::class);

        $this->useCase->execute($bl, 'FACT-NOUVELLE', 'testeur.maj-facture');
    }

    public function testAccepteLaMiseAJourSiLeNumeroDeFactureExistantEstUneChaineBlanche(): void
    {
        // `ValiderBonLivraisonCommande::$numFacture` est nullable sans
        // `Assert\NotBlank` (contrairement à `MettreAJourFactureBonLivraisonCommande`) :
        // une chaîne blanche traverse donc la création telle quelle jusqu'à
        // `BonLivraison::$numFacture`, sans passer par `setNumFacture(null)`.
        $bl = $this->creerBl('   ');
        self::assertSame('   ', $bl->getNumFacture(), 'Précondition : le BL doit porter un NumFacture blanc, pas null, pour exercer la branche `trim()` du garde-fou.');

        $resultat = $this->useCase->execute($bl, 'FACT-NOUVELLE', 'testeur.maj-facture');

        self::assertSame('FACT-NOUVELLE', $resultat->getNumFacture());
    }

    private function creerBlSansFacture(): BonLivraison
    {
        return $this->creerBl(null);
    }

    private function creerBlAvecFacture(string $numFacture): BonLivraison
    {
        return $this->creerBl($numFacture);
    }

    private function creerBl(?string $numFacture): BonLivraison
    {
        $creerProduitUseCase = self::getContainer()->get(CreerModifierProduitUseCase::class);
        $creerCommandeUseCase = self::getContainer()->get(CreerCommandeUseCase::class);
        $validerBonLivraisonUseCase = self::getContainer()->get(ValiderBonLivraisonUseCase::class);
        $saisirEntreeStockUseCase = self::getContainer()->get(SaisirEntreeStockUseCase::class);

        $produitCommande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('MJF%s%02d', substr(uniqid(), -8), $this->compteur++),
            libelle: 'Produit test maj facture',
            description: null,
            idMagasin: $this->magasin1->getIdMagasin(),
        );
        $produit = $creerProduitUseCase->execute(null, $produitCommande, 'testeur.maj-facture')->produit;

        // Précondition de `ValiderBonLivraisonUseCase` : le stock doit couvrir
        // les quantités livrées (`GestionnaireStock`, blocage strict). Un
        // approvisionnement préalable est nécessaire — même patron que
        // `BonLivraisonResumeControllerTest::approvisionnerJetable()`.
        $entreeStockCommande = new SaisirEntreeStockCommande(
            idMagasin: $this->magasin1->getIdMagasin(),
            idFournisseur: $this->fournisseur->getIdFournisseur(),
            refLivraison: sprintf('APP-MJF-%s%02d', substr(uniqid(), -8), $this->compteur++),
            dateAppro: new \DateTimeImmutable('2020-06-14'),
            lignes: [new LigneEntreeStockCommande(idProduit: (string) $produit->getIdProduit(), quantite: '5')],
        );
        $saisirEntreeStockUseCase->execute($entreeStockCommande, 'testeur.maj-facture');

        $commandeCommande = new CreerCommandeCommande(
            idClient: $this->client->getIdClient(),
            idMagasin: null,
            commun: false,
            dateCommande: new \DateTimeImmutable('2020-06-15'),
            numeroBonCommande: sprintf('BC-MJF-%s%02d', substr(uniqid(), -8), $this->compteur++),
            lignes: [new LigneCommandeCommande(idProduit: (string) $produit->getIdProduit(), quantite: '5')],
        );
        $commande = $creerCommandeUseCase->execute($commandeCommande, 'testeur.maj-facture')->commande;

        $donnees = new ValiderBonLivraisonCommande(
            numFacture: $numFacture,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2020-06-16'),
            idCommande: $commande->getIdCommande(),
            numBonLivraison: sprintf('BL-MJF-%s%02d', substr(uniqid(), -8), $this->compteur++),
            lignes: [new LigneBonLivraisonCommande(idProduit: (string) $produit->getIdProduit(), quantite: '5')],
        );

        return $validerBonLivraisonUseCase->execute($commande, $donnees, 'testeur.maj-facture')->bonLivraison;
    }
}
