<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerModifierProduitCommande;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Application\UseCase\TransfererProduitsUseCase;
use App\Domain\Entity\Inventaire;
use App\Domain\Entity\LigneInventaire;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Exception\TransfertProduitRefuseException;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * UC-M2-05 (docs/Lot2/05_SFD_Specifications_Fonctionnelles.md,
 * docs/00_REVISION_v2.1_Transfert_CodesBarres.md §2) — transfert d'un ou
 * plusieurs produits entre magasins, contre la vraie base et la vraie table
 * `AuditLog`.
 *
 * ISOLATION — même patron que `CreerModifierProduitUseCaseTest` : chaque
 * test s'exécute dans une transaction DBAL ouverte par setUp() et annulée par
 * tearDown().
 *
 * Vérification exhaustive (matrice complète, cas de concurrence) hors
 * périmètre : Tâche 10. Cette suite couvre le cas nominal, les deux refus
 * RG-REF-11, le tout-ou-rien du lot, et l'absence de tout mouvement de stock
 * (RG-REF-09).
 */
final class TransfererProduitsUseCaseTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private TransfererProduitsUseCase $useCase;

    private CreerModifierProduitUseCase $creerProduitUseCase;

    private Magasin $magasin1;

    private Magasin $magasin2;

    private int $compteur = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->useCase = self::getContainer()->get(TransfererProduitsUseCase::class);
        $this->creerProduitUseCase = self::getContainer()->get(CreerModifierProduitUseCase::class);

        $this->connection->beginTransaction();

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        $magasin2 = $this->entityManager->getRepository(Magasin::class)->find('2');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        self::assertInstanceOf(Magasin::class, $magasin2, 'Précondition : le magasin 2 doit exister.');
        $this->magasin1 = $magasin1;
        $this->magasin2 = $magasin2;
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    /**
     * Cas nominal : deux produits du magasin 1 sont transférés vers le
     * magasin 2. `Produit.IDMagasin` change réellement, `QtéEnStock` et la
     * chaîne StockAvant/StockAprès ne bougent pas (RG-REF-09 : aucun
     * mouvement de stock), et exactement une entrée d'audit MODIFICATION
     * par produit est produite (RG-REF-10), motif « Transfert de produit ».
     */
    public function testUnTransfertNominalChangeLeMagasinSansMouvementDeStockEtAuditeChaqueProduit(): void
    {
        $premier = $this->creerProduitJetable($this->magasin1);
        $second = $this->creerProduitJetable($this->magasin1);

        $stockAvant = $this->connection->fetchAssociative('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$premier->getIdProduit()]);
        self::assertNotFalse($stockAvant);

        $resultat = $this->useCase->execute([$premier, $second], $this->magasin2, 'testeur.uc-m2-05');

        self::assertCount(2, $resultat->produitsTransferes);
        self::assertSame($this->magasin2->getIdMagasin(), $premier->getMagasin()?->getIdMagasin());
        self::assertSame($this->magasin2->getIdMagasin(), $second->getMagasin()?->getIdMagasin());

        $ligneProduit = $this->connection->fetchAssociative('SELECT IDMagasin FROM Produit WHERE IDProduit = ?', [$premier->getIdProduit()]);
        self::assertNotFalse($ligneProduit);
        self::assertSame($this->magasin2->getIdMagasin(), (string) $ligneProduit['IDMagasin'], 'Produit.IDMagasin doit avoir réellement changé en base.');

        $stockApres = $this->connection->fetchAssociative('SELECT QtéEnStock FROM Stock WHERE IDProduit = ?', [$premier->getIdProduit()]);
        self::assertNotFalse($stockApres);
        self::assertSame($stockAvant['QtéEnStock'], $stockApres['QtéEnStock'], 'RG-REF-09 : QtéEnStock ne doit pas bouger.');

        $mouvements = $this->connection->fetchOne('SELECT COUNT(*) FROM MouvementStock WHERE IDProduit = ?', [$premier->getIdProduit()]);
        self::assertSame(0, (int) $mouvements, 'RG-REF-09 : aucun mouvement de stock ne doit être généré par un transfert.');

        $lignesAudit = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Entite = ? AND IDEntite = ? ORDER BY IDAudit ASC',
            ['Produit', $premier->getIdProduit()],
        );
        self::assertCount(2, $lignesAudit, 'CREATION (via creerProduitJetable) puis MODIFICATION (transfert).');
        self::assertSame('MODIFICATION', $lignesAudit[1]['Action']);
        self::assertSame('Transfert de produit', $lignesAudit[1]['Motif']);
        self::assertSame('SYMFONY', $lignesAudit[1]['Application']);

        $anciennesValeurs = json_decode((string) $lignesAudit[1]['AnciennesValeurs'], true, flags: \JSON_THROW_ON_ERROR);
        $nouvellesValeurs = json_decode((string) $lignesAudit[1]['NouvellesValeurs'], true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame($this->magasin1->getIdMagasin(), (string) $anciennesValeurs['idMagasin']);
        self::assertSame($this->magasin2->getIdMagasin(), (string) $nouvellesValeurs['idMagasin']);
    }

    /**
     * RG-REF-11 : un transfert vers le magasin ACTUEL est refusé — aucune
     * écriture (ni Produit, ni AuditLog).
     *
     * Revue de la Tâche 4 (finding Important) : l'exception doit exposer le
     * produit fautif (`getProduit()`), pour qu'un lot de plusieurs produits
     * puisse être identifié précisément côté contrôleur.
     */
    public function testUnTransfertVersLeMemeMagasinEstRefuse(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);

        try {
            $this->useCase->execute([$produit], $this->magasin1, 'testeur.uc-m2-05');
            self::fail('TransfertProduitRefuseException attendue.');
        } catch (TransfertProduitRefuseException $exception) {
            self::assertSame('Le produit est déjà rattaché à ce magasin.', $exception->getMessage());
            self::assertSame($produit, $exception->getProduit(), 'Le produit fautif doit être exposé par l\'exception.');
        }

        $ligneProduit = $this->connection->fetchAssociative('SELECT IDMagasin FROM Produit WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertNotFalse($ligneProduit);
        self::assertSame($this->magasin1->getIdMagasin(), (string) $ligneProduit['IDMagasin']);

        $lignesAudit = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Entite = ? AND IDEntite = ? ORDER BY IDAudit ASC',
            ['Produit', $produit->getIdProduit()],
        );
        self::assertCount(1, $lignesAudit, 'Seule la CREATION initiale doit être présente, aucune entrée de transfert.');
    }

    /**
     * RG-REF-11 : un produit référencé par une ligne d'un inventaire
     * `Statut = 'EN_COURS'` (chaîne exacte, docs/Lot1/03_Etats_Documents.md
     * §4.1) est refusé, avec le message exact de la matrice des règles
     * portant le numéro d'inventaire.
     */
    public function testUnTransfertDUnProduitEnInventaireEnCoursEstRefuse(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $numeroInventaire = $this->creerInventaireEnCoursPourProduit($produit, $this->magasin1);

        try {
            $this->useCase->execute([$produit], $this->magasin2, 'testeur.uc-m2-05');
            self::fail('TransfertProduitRefuseException attendue.');
        } catch (TransfertProduitRefuseException $exception) {
            self::assertSame(
                sprintf('Le produit figure dans l\'inventaire %s en cours.', $numeroInventaire),
                $exception->getMessage(),
            );
            self::assertSame($produit, $exception->getProduit(), 'Le produit fautif doit être exposé par l\'exception.');
        }

        $ligneProduit = $this->connection->fetchAssociative('SELECT IDMagasin FROM Produit WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertNotFalse($ligneProduit);
        self::assertSame($this->magasin1->getIdMagasin(), (string) $ligneProduit['IDMagasin'], 'Le transfert refusé ne doit rien avoir modifié.');
    }

    /**
     * Tout ou rien : dans un lot de deux produits, si le SECOND échoue
     * (magasin de destination = magasin actuel), le PREMIER — déjà traité
     * par la boucle avant l'exception — ne doit PAS non plus avoir été
     * transféré. `wrapInTransaction()` doit tout annuler.
     *
     * Revue de la Tâche 4 (finding Important) : l'exception doit identifier
     * PRÉCISÉMENT lequel des deux produits du lot a bloqué — ici `$second`,
     * seul déjà présent dans le magasin de destination.
     */
    public function testUnEchecSurUnSeulProduitDuLotAnnuleToutLeLot(): void
    {
        $premier = $this->creerProduitJetable($this->magasin1);
        $second = $this->creerProduitJetable($this->magasin2);

        try {
            // $second est déjà dans magasin2 : ce produit précis échoue
            // RG-REF-11. Peu importe l'ordre de tri interne (par IDProduit) :
            // l'un des deux produits déclenchera le refus.
            $this->useCase->execute([$premier, $second], $this->magasin2, 'testeur.uc-m2-05');
            self::fail('TransfertProduitRefuseException attendue.');
        } catch (TransfertProduitRefuseException $exception) {
            self::assertSame(
                $second,
                $exception->getProduit(),
                'Le produit fautif identifié doit être celui déjà présent dans le magasin de destination.',
            );
        }

        $lignePremier = $this->connection->fetchAssociative('SELECT IDMagasin FROM Produit WHERE IDProduit = ?', [$premier->getIdProduit()]);
        self::assertNotFalse($lignePremier);
        self::assertSame(
            $this->magasin1->getIdMagasin(),
            (string) $lignePremier['IDMagasin'],
            'Tout ou rien : le premier produit du lot ne doit PAS avoir été transféré malgré son propre succès individuel.',
        );

        $lignesAuditPremier = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Entite = ? AND IDEntite = ? ORDER BY IDAudit ASC',
            ['Produit', $premier->getIdProduit()],
        );
        self::assertCount(1, $lignesAuditPremier, 'Aucune entrée de transfert ne doit avoir été écrite pour le premier produit.');
    }

    /**
     * Récapitulatif (avant confirmation) : le stock affiché correspond bien
     * à la ligne Stock réelle du produit, en lecture seule (RG-REF-08/09).
     */
    public function testLeRecapitulatifAfficheLeStockReelDuProduit(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);

        $lignes = $this->useCase->preparerRecapitulatif([$produit], $this->magasin2);

        self::assertCount(1, $lignes);
        self::assertSame($produit, $lignes[0]->produit);
        self::assertNotNull($lignes[0]->stock, 'RG-REF-05 : le produit jetable a une ligne Stock (créée à zéro).');
        self::assertSame('0', $lignes[0]->stock->getQuantiteEnStock());
    }

    /**
     * RG-REF-07 (même patron pour le transfert) : une alerte NON BLOQUANTE
     * est levée quand un produit au libellé similaire existe déjà dans le
     * magasin de DESTINATION — le récapitulatif la porte, mais ce n'est
     * jamais une exception.
     */
    public function testLeRecapitulatifSignaleUneAlerteDeSimilariteNonBloquante(): void
    {
        $libelle = 'Produit Similarite Transfert '.substr(uniqid(), -6);

        $existantDansDestination = $this->creerProduitJetable($this->magasin2, $libelle);
        $aTransferer = $this->creerProduitJetable($this->magasin1, $libelle);

        $lignes = $this->useCase->preparerRecapitulatif([$aTransferer], $this->magasin2);

        self::assertCount(1, $lignes);
        self::assertSame($existantDansDestination->getLibelle(), $lignes[0]->alerteSimilarite);

        // Non bloquant : l'exécution réelle doit réussir malgré l'alerte.
        $resultat = $this->useCase->execute([$aTransferer], $this->magasin2, 'testeur.uc-m2-05');
        self::assertCount(1, $resultat->produitsTransferes);
    }

    private function referenceJetable(): string
    {
        return sprintf('T4%s%02d', substr(uniqid(), -12), $this->compteur++);
    }

    private function creerProduitJetable(Magasin $magasin, ?string $libelle = null): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: $this->referenceJetable(),
            libelle: $libelle ?? 'Produit jetable UC-M2-05',
            description: null,
            idMagasin: $magasin->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.uc-m2-05')->produit;
    }

    private function creerInventaireEnCoursPourProduit(Produit $produit, Magasin $magasin): string
    {
        $inventaire = new Inventaire();
        $inventaire->setNumInventaire('T4-INV-'.substr(uniqid(), -10));
        $inventaire->setMagasin($magasin);
        $inventaire->setStatut('EN_COURS');
        $inventaire->setDateInventaire(new \DateTimeImmutable());
        $inventaire->setSaisiPar('testeur.uc-m2-05');
        $inventaire->setSaisiLe(new \DateTimeImmutable());

        $this->entityManager->persist($inventaire);

        $ligne = new LigneInventaire();
        $ligne->setInventaire($inventaire);
        $ligne->setProduit($produit);
        $ligne->setReference($produit->getReference());
        $ligne->setLibelle($produit->getLibelle());
        $ligne->setQteTheorique('0');

        $this->entityManager->persist($ligne);
        $this->entityManager->flush();

        return (string) $inventaire->getNumInventaire();
    }
}
