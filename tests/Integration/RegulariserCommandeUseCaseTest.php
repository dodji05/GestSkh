<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerCommandeCommande;
use App\Application\Command\CreerModifierProduitCommande;
use App\Application\Command\LigneCommandeCommande;
use App\Application\Command\LigneEntreeStockCommande;
use App\Application\Command\LigneLivraisonSansBonCommandeCommande;
use App\Application\Command\RegulariserCommandeCommande;
use App\Application\Command\SaisirEntreeStockCommande;
use App\Application\Command\ValiderLivraisonSansBonCommandeCommande;
use App\Application\UseCase\CreerCommandeUseCase;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Application\UseCase\RegulariserCommandeUseCase;
use App\Application\UseCase\SaisirEntreeStockUseCase;
use App\Application\UseCase\ValiderLivraisonSansBonCommandeUseCase;
use App\Domain\Entity\Client;
use App\Domain\Entity\Commande;
use App\Domain\Entity\Fournisseur;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Exception\CommandeDejaRegulariseeException;
use App\Domain\Exception\NumeroBonCommandeDoublonException;
use App\Domain\Service\PerimetreMagasin;
use App\Infrastructure\Repository\CommandeRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * UC-M4-04 (Tâche 5 du sous-lot ③ du module M4) —
 * `RegulariserCommandeUseCase::execute()` (Cas 2, `SBC`, CLAUDE.md « Les
 * trois workflows de vente »), contre la vraie base et la vraie table
 * `AuditLog`.
 *
 * Fixtures : une `Commande` SBC en attente de régularisation est obtenue en
 * appelant réellement `ValiderLivraisonSansBonCommandeUseCase::execute()`
 * (patron imposé par le brief), plutôt qu'en construisant l'entité à la
 * main — garantit un état cohérent avec ce que produit réellement le
 * système (numéro provisoire `BC-{d/m/Y}-BL-{numBL}`, `Esttraite=1`,
 * `EstCompleted=0`, `EstRegularise=0`).
 *
 * ISOLATION — transaction DBAL ouverte en setUp(), annulée en tearDown().
 */
final class RegulariserCommandeUseCaseTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private RegulariserCommandeUseCase $useCase;

    private ValiderLivraisonSansBonCommandeUseCase $validerLivraisonUseCase;

    private CreerCommandeUseCase $creerCommandeUseCase;

    private CreerModifierProduitUseCase $creerProduitUseCase;

    private SaisirEntreeStockUseCase $saisirEntreeStockUseCase;

    private CommandeRepository $commandeRepository;

    private ValidatorInterface $validator;

    private Magasin $magasin1;

    private Client $client;

    private Fournisseur $fournisseur;

    private int $compteur = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->useCase = self::getContainer()->get(RegulariserCommandeUseCase::class);
        $this->validerLivraisonUseCase = self::getContainer()->get(ValiderLivraisonSansBonCommandeUseCase::class);
        $this->creerCommandeUseCase = self::getContainer()->get(CreerCommandeUseCase::class);
        $this->creerProduitUseCase = self::getContainer()->get(CreerModifierProduitUseCase::class);
        $this->saisirEntreeStockUseCase = self::getContainer()->get(SaisirEntreeStockUseCase::class);
        $this->commandeRepository = self::getContainer()->get(CommandeRepository::class);
        $this->validator = self::getContainer()->get(ValidatorInterface::class);

        $this->connection->beginTransaction();

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        $this->magasin1 = $magasin1;

        $client = new Client();
        $client->setNom('Client de test T5-M4-REG (sous-lot 3, Tâche 5)');
        $this->entityManager->persist($client);
        $this->entityManager->flush();
        $this->client = $client;

        $fournisseur = new Fournisseur();
        $fournisseur->setNomFournisseur('Fournisseur de test T5-M4-REG (sous-lot 3, Tâche 5)');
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
     * Cas nominal : numéro provisoire remplacé par le vrai numéro,
     * `EstRegularise=1`/`EstCompleted=1`, `DateDeRegularisation` posée à
     * aujourd'hui (DTO sans date explicite), audit `REGULARISATION` avec
     * anciennes/nouvelles valeurs, AUCUN mouvement de stock créé, stock
     * inchangé.
     */
    public function testUneRegularisationNominaleRemplaceLeNumeroEtNeTouchePasAuStock(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 20);
        $commande = $this->creerCommandeSBCEnAttente($produit, 7);

        $numeroProvisoire = $commande->getNumeroBonCommande();
        self::assertNotNull($numeroProvisoire);

        $mouvementsAvant = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM MouvementStock WHERE IDProduit = ?',
            [$produit->getIdProduit()],
        );
        $stockAvant = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);

        $numeroReel = 'BC-REEL-T5-'.substr(uniqid(), -8);
        $donnees = new RegulariserCommandeCommande(numeroBonCommande: $numeroReel);

        $aujourdhui = new \DateTimeImmutable();
        $resultat = $this->useCase->execute($commande, $donnees, 'testeur.uc-m4-04-t5');

        self::assertSame($numeroReel, $resultat->getNumeroBonCommande());

        $ligneCommande = $this->connection->fetchAssociative(
            'SELECT * FROM Commande WHERE IDCommande = ?',
            [$resultat->getIdCommande()],
        );
        self::assertNotFalse($ligneCommande);
        self::assertSame($numeroReel, $ligneCommande['NuméroBonCommande']);
        self::assertSame(1, (int) $ligneCommande['EstRegularise']);
        self::assertSame(1, (int) $ligneCommande['EstCompleted']);
        self::assertNotNull($ligneCommande['DateDeRegularisation']);
        self::assertSame(
            $aujourdhui->format('Y-m-d'),
            (new \DateTimeImmutable((string) $ligneCommande['DateDeRegularisation']))->format('Y-m-d'),
            'Date de régularisation par défaut = aujourd\'hui, DTO sans date explicite.',
        );

        $audits = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Entite = ? AND IDEntite = ? AND Action = ?',
            ['Commande', $resultat->getIdCommande(), 'REGULARISATION'],
        );
        self::assertCount(1, $audits, 'Un audit REGULARISATION doit être créé.');
        self::assertSame('SYMFONY', $audits[0]['Application']);

        $anciennesValeurs = json_decode((string) $audits[0]['AnciennesValeurs'], true, 512, JSON_THROW_ON_ERROR);
        $nouvellesValeurs = json_decode((string) $audits[0]['NouvellesValeurs'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($numeroProvisoire, $anciennesValeurs['numeroBonCommande'], 'Anciennes valeurs = numéro PROVISOIRE.');
        self::assertSame($numeroReel, $nouvellesValeurs['numeroBonCommande'], 'Nouvelles valeurs = numéro RÉEL.');

        $mouvementsApres = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM MouvementStock WHERE IDProduit = ?',
            [$produit->getIdProduit()],
        );
        self::assertSame($mouvementsAvant, $mouvementsApres, 'Aucun MouvementStock créé par la régularisation.');

        $stockApres = $this->connection->fetchOne('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertSame((string) $stockAvant, (string) $stockApres, 'Stock inchangé par la régularisation.');
    }

    /**
     * Cas nominal bis : `dateRegularisation` explicitement fournie au DTO —
     * doit être celle réellement stockée, pas la date du jour.
     */
    public function testUneDateDeRegularisationExpliciteEstRespectee(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 10);
        $commande = $this->creerCommandeSBCEnAttente($produit, 3);

        $dateExplicite = new \DateTimeImmutable('2026-01-15');
        $donnees = new RegulariserCommandeCommande(
            numeroBonCommande: 'BC-REEL-DATE-'.substr(uniqid(), -8),
            dateRegularisation: $dateExplicite,
        );

        $resultat = $this->useCase->execute($commande, $donnees, 'testeur.uc-m4-04-t5');

        self::assertSame('2026-01-15', $resultat->getDateDeRegularisation()?->format('Y-m-d'));
    }

    /**
     * RG-VTE-08 : `numeroBonCommande` vide — refusé par la validation
     * Symfony (`Assert\NotBlank`), PAS une exception du use case. Testé ici
     * directement via le validateur sur le DTO, point d'entrée le plus
     * pertinent pour ce fichier puisque le use case lui-même ne porte aucune
     * validation de forme (elle est posée au niveau du DTO, Tâche 1). Le
     * contrôleur HTTP (Tâche 6) validera ce même DTO via le mécanisme
     * standard Symfony avant d'appeler le use case — non retesté ici pour
     * éviter la duplication, seule la contrainte elle-même est vérifiée.
     */
    public function testUnNumeroDeBonDeCommandeVideEstRefuseParLaValidation(): void
    {
        $donnees = new RegulariserCommandeCommande(numeroBonCommande: '');

        $violations = $this->validator->validate($donnees);

        self::assertGreaterThan(0, \count($violations), 'Un numéro de bon de commande vide doit être refusé par la validation.');
        self::assertSame(
            'Le numéro de bon de commande est obligatoire.',
            $violations[0]->getMessage(),
        );
    }

    /**
     * RG-VTE-09 : un second appel sur une commande déjà régularisée est
     * refusé, avec le message exact portant la date RÉELLE de
     * régularisation ; rien n'est modifié par ce second appel.
     */
    public function testUneCommandeDejaRegulariseeEstRefuseeSansRienModifier(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 15);
        $commande = $this->creerCommandeSBCEnAttente($produit, 5);

        $numeroReel = 'BC-REEL-T5-DEJA-'.substr(uniqid(), -8);
        $donnees = new RegulariserCommandeCommande(numeroBonCommande: $numeroReel);
        $resultat = $this->useCase->execute($commande, $donnees, 'testeur.uc-m4-04-t5');

        $dateAttendue = $resultat->getDateDeRegularisation();
        self::assertNotNull($dateAttendue);

        $auditsAvant = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM AuditLog WHERE Entite = ? AND IDEntite = ? AND Action = ?',
            ['Commande', $resultat->getIdCommande(), 'REGULARISATION'],
        );

        $donneesSecondAppel = new RegulariserCommandeCommande(numeroBonCommande: 'BC-AUTRE-'.substr(uniqid(), -8));

        try {
            $this->useCase->execute($resultat, $donneesSecondAppel, 'testeur.uc-m4-04-t5');
            self::fail('CommandeDejaRegulariseeException attendue.');
        } catch (CommandeDejaRegulariseeException $exception) {
            self::assertSame(
                sprintf('Ce bon de commande a déjà été régularisé le %s.', $dateAttendue->format('d/m/Y')),
                $exception->getMessage(),
            );
        }

        $ligneCommande = $this->connection->fetchAssociative(
            'SELECT * FROM Commande WHERE IDCommande = ?',
            [$resultat->getIdCommande()],
        );
        self::assertNotFalse($ligneCommande);
        self::assertSame($numeroReel, $ligneCommande['NuméroBonCommande'], 'Le numéro ne doit pas avoir changé.');
        self::assertSame(1, (int) $ligneCommande['EstRegularise']);
        self::assertSame(1, (int) $ligneCommande['EstCompleted']);

        $auditsApres = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM AuditLog WHERE Entite = ? AND IDEntite = ? AND Action = ?',
            ['Commande', $resultat->getIdCommande(), 'REGULARISATION'],
        );
        self::assertSame($auditsAvant, $auditsApres, 'Aucun audit supplémentaire ne doit être créé par le second appel refusé.');
    }

    /**
     * Fix Critical (revue whole-branch, sous-lot ③, finding C-1) — défense
     * en profondeur du use case : une `Commande` Cas 1 (`ALC`,
     * `CreerCommandeUseCase`) a `EstRegularise=false` par défaut, comme une
     * `SBC` en attente — mais `Esttraite=false` et `type='ALC'`, donc
     * `estEnAttenteDeRegularisation()` la rejette. Le use case ne doit PAS
     * se contenter de tester `isEstRegularise()` seul (RG-VTE-09) : ici,
     * cette vérification passerait silencieusement, et sans le nouveau
     * contrôle, le numéro de BC RÉEL déjà saisi par le client sur la
     * commande Cas 1 serait écrasé. `\LogicException` attendue (violation
     * d'invariant programmatique, pas un refus métier RG-VTE-09/10), rien
     * modifié.
     */
    public function testUneCommandeCas1AlcEstRefuseeSansRienModifier(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 10);
        $commandeAlc = $this->creerCommandeAlcJetable($produit, 4, 'BC-CLIENT-REEL-T5-ALC-'.substr(uniqid(), -8));

        $numeroAvant = $commandeAlc->getNumeroBonCommande();

        $auditsAvant = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM AuditLog WHERE Entite = ? AND IDEntite = ? AND Action = ?',
            ['Commande', $commandeAlc->getIdCommande(), 'REGULARISATION'],
        );

        $donnees = new RegulariserCommandeCommande(numeroBonCommande: 'BC-USURPATEUR-T5-'.substr(uniqid(), -8));

        try {
            $this->useCase->execute($commandeAlc, $donnees, 'testeur.uc-m4-04-t5');
            self::fail('LogicException attendue : une commande Cas 1 (ALC) n\'est pas éligible à la régularisation.');
        } catch (\LogicException $exception) {
            self::assertStringContainsString((string) $commandeAlc->getIdCommande(), $exception->getMessage());
        }

        $ligneCommande = $this->connection->fetchAssociative(
            'SELECT * FROM Commande WHERE IDCommande = ?',
            [$commandeAlc->getIdCommande()],
        );
        self::assertNotFalse($ligneCommande);
        self::assertSame($numeroAvant, $ligneCommande['NuméroBonCommande'], 'Le numéro de BC RÉEL du client ne doit PAS avoir été écrasé.');
        self::assertSame(0, (int) $ligneCommande['EstRegularise'], 'Une commande Cas 1 ne doit jamais être marquée régularisée par ce use case.');
        self::assertSame(0, (int) $ligneCommande['EstCompleted']);

        $auditsApres = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM AuditLog WHERE Entite = ? AND IDEntite = ? AND Action = ?',
            ['Commande', $commandeAlc->getIdCommande(), 'REGULARISATION'],
        );
        self::assertSame($auditsAvant, $auditsApres, 'Aucun audit de régularisation ne doit être créé sur un refus.');
    }

    /**
     * RG-VTE-10 : un numéro déjà utilisé par le MÊME client est refusé sans
     * confirmation (rien modifié), mais accepté avec
     * `confirmerMalgreDoublon=true`.
     */
    public function testUnNumeroDejaUtiliseParLeMemeClientEstRefuseSaufConfirmation(): void
    {
        $produit1 = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit1, 10);
        $commande1 = $this->creerCommandeSBCEnAttente($produit1, 2);

        $produit2 = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit2, 10);
        $commande2 = $this->creerCommandeSBCEnAttente($produit2, 3);

        $numeroPartage = 'BC-PARTAGE-T5-'.substr(uniqid(), -8);
        $donnees1 = new RegulariserCommandeCommande(numeroBonCommande: $numeroPartage);
        $resultat1 = $this->useCase->execute($commande1, $donnees1, 'testeur.uc-m4-04-t5');
        self::assertSame($numeroPartage, $resultat1->getNumeroBonCommande());

        // Sans confirmation : refus, rien modifié sur commande2.
        $donnees2SansConfirmation = new RegulariserCommandeCommande(numeroBonCommande: $numeroPartage);

        try {
            $this->useCase->execute($commande2, $donnees2SansConfirmation, 'testeur.uc-m4-04-t5');
            self::fail('NumeroBonCommandeDoublonException attendue.');
        } catch (NumeroBonCommandeDoublonException $exception) {
            self::assertSame('Ce numéro existe déjà pour ce client. Continuer ?', $exception->getMessage());
        }

        $ligneCommande2 = $this->connection->fetchAssociative(
            'SELECT * FROM Commande WHERE IDCommande = ?',
            [$commande2->getIdCommande()],
        );
        self::assertNotFalse($ligneCommande2);
        self::assertSame(0, (int) $ligneCommande2['EstRegularise'], 'Commande2 ne doit pas être régularisée après le refus.');
        self::assertNotSame($numeroPartage, $ligneCommande2['NuméroBonCommande']);

        // Avec confirmation : accepté.
        $donnees2AvecConfirmation = new RegulariserCommandeCommande(
            numeroBonCommande: $numeroPartage,
            confirmerMalgreDoublon: true,
        );
        $resultat2 = $this->useCase->execute($commande2, $donnees2AvecConfirmation, 'testeur.uc-m4-04-t5');

        self::assertSame($numeroPartage, $resultat2->getNumeroBonCommande());
        self::assertTrue($resultat2->isEstRegularise());
    }

    /**
     * La commande régularisée disparaît de
     * `listerEnAttenteDeRegularisationVisiblesPar()` après régularisation —
     * elle y était avant (prouvé Tâche 4).
     */
    public function testLaCommandeRegulariseeDisparaitDuListingEnAttente(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $this->approvisionnerJetable($produit, 10);
        $commande = $this->creerCommandeSBCEnAttente($produit, 4);

        $perimetreAdmin = new PerimetreMagasin(estAdministrateur: true, idsMagasinsVisibles: []);
        $enAttenteAvant = $this->commandeRepository->listerEnAttenteDeRegularisationVisiblesPar($perimetreAdmin);
        $idsAvant = array_map(static fn (Commande $c) => $c->getIdCommande(), $enAttenteAvant);
        self::assertContains($commande->getIdCommande(), $idsAvant, 'Précondition : visible avant régularisation.');

        $donnees = new RegulariserCommandeCommande(numeroBonCommande: 'BC-REEL-DISPARAIT-'.substr(uniqid(), -8));
        $resultat = $this->useCase->execute($commande, $donnees, 'testeur.uc-m4-04-t5');

        $this->entityManager->clear();

        $enAttenteApres = $this->commandeRepository->listerEnAttenteDeRegularisationVisiblesPar($perimetreAdmin);
        $idsApres = array_map(static fn (Commande $c) => $c->getIdCommande(), $enAttenteApres);

        self::assertNotContains(
            $resultat->getIdCommande(),
            $idsApres,
            'La commande régularisée ne doit plus apparaître dans le listing "en attente".',
        );
    }

    private function creerCommandeSBCEnAttente(Produit $produit, int $quantite): Commande
    {
        $numBonLivraison = 'BL-T5-REG-'.substr(uniqid(), -8).'-'.$this->compteur++;
        $donnees = new ValiderLivraisonSansBonCommandeCommande(
            numFacture: null,
            numProforma: null,
            dateLivraison: new \DateTimeImmutable('2026-02-01'),
            idClient: $this->client->getIdClient(),
            commun: false,
            numBonLivraison: $numBonLivraison,
            lignes: [new LigneLivraisonSansBonCommandeCommande(idProduit: (string) $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        return $this->validerLivraisonUseCase->execute($donnees, 'testeur.uc-m4-04-t5')->commande;
    }

    private function creerCommandeAlcJetable(Produit $produit, int $quantite, string $numeroBonCommande): Commande
    {
        $donnees = new CreerCommandeCommande(
            idClient: $this->client->getIdClient(),
            idMagasin: null,
            commun: false,
            dateCommande: new \DateTimeImmutable('2026-02-01'),
            numeroBonCommande: $numeroBonCommande,
            lignes: [new LigneCommandeCommande(idProduit: (string) $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        return $this->creerCommandeUseCase->execute($donnees, 'testeur.uc-m4-04-t5')->commande;
    }

    private function creerProduitJetable(Magasin $magasin): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('T5REG%s%02d', substr(uniqid(), -8), $this->compteur++),
            libelle: 'Produit jetable T5 régularisation (sous-lot 3, M4)',
            description: null,
            idMagasin: $magasin->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.uc-m4-04-t5')->produit;
    }

    private function approvisionnerJetable(Produit $produit, int $quantite): void
    {
        $commande = new SaisirEntreeStockCommande(
            idMagasin: (string) $produit->getMagasin()?->getIdMagasin(),
            idFournisseur: $this->fournisseur->getIdFournisseur(),
            refLivraison: 'APP-T5-REG-'.substr(uniqid(), -8).'-'.$this->compteur++,
            dateAppro: new \DateTimeImmutable('2026-01-01'),
            lignes: [new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        $this->saisirEntreeStockUseCase->execute($commande, 'testeur.uc-m4-04-t5');
    }
}
