<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerInventaireCommande;
use App\Application\Command\CreerModifierProduitCommande;
use App\Application\Command\LigneComptageCommande;
use App\Application\Command\LigneInventaireCommande;
use App\Application\Command\SaisirComptageCommande;
use App\Application\UseCase\CreerInventaireUseCase;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Application\UseCase\SaisirComptageUseCase;
use App\Domain\Entity\Inventaire;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Exception\InventaireNonEnCoursException;
use App\Domain\Exception\QuantiteInvalideException;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * UC-M6-02 (Tâche 2 du plan M6) — saisie de comptage, contre la vraie base.
 * Patron de fixtures et d'isolation transactionnelle : `SaisirEntreeStockUseCaseTest`
 * (M3) / `CreerInventaireUseCaseTest` (M6, même tâche) — l'inventaire de
 * fixture est construit via le VRAI `CreerInventaireUseCase`, pas
 * manuellement, pour rester au plus près du flux réel.
 */
final class SaisirComptageUseCaseTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private SaisirComptageUseCase $useCase;

    private CreerInventaireUseCase $creerInventaireUseCase;

    private CreerModifierProduitUseCase $creerProduitUseCase;

    private Magasin $magasin;

    private int $compteur = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->useCase = self::getContainer()->get(SaisirComptageUseCase::class);
        $this->creerInventaireUseCase = self::getContainer()->get(CreerInventaireUseCase::class);
        $this->creerProduitUseCase = self::getContainer()->get(CreerModifierProduitUseCase::class);

        $this->connection->beginTransaction();

        $magasin = new Magasin();
        $magasin->setNomMagasin(sprintf('Magasin jetable UC-M6-02 %s', substr(uniqid(), -8)));
        $magasin->setEstActive(true);
        $this->entityManager->persist($magasin);
        $this->entityManager->flush();
        $this->magasin = $magasin;
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    /**
     * Cas nominal : `QtéComptée`/`Commentaire` sont mis à jour pour chaque
     * ligne soumise. Zéro est une quantité VALIDE (RG-INV-05). Aucun
     * mouvement de stock n'est produit (CLAUDE.md règle 4).
     */
    public function testUneSaisieNominaleMetAJourQteCompteeEtCommentaire(): void
    {
        $inventaire = $this->creerInventaireDeuxLignes();
        $lignes = $this->connection->fetchAllAssociative(
            'SELECT IDLigneInventaire, IDProduit FROM LigneInventaire WHERE IDInventaire = ? ORDER BY IDLigneInventaire ASC',
            [$inventaire->getIdInventaire()],
        );
        self::assertCount(2, $lignes);

        $donnees = new SaisirComptageCommande(lignes: [
            new LigneComptageCommande(
                idLigneInventaire: (string) $lignes[0]['IDLigneInventaire'],
                quantiteComptee: '17',
                commentaire: 'RAS',
            ),
            new LigneComptageCommande(
                idLigneInventaire: (string) $lignes[1]['IDLigneInventaire'],
                quantiteComptee: '0',
                commentaire: null,
            ),
        ]);

        $this->useCase->execute($inventaire, $donnees, 'testeur.uc-m6-02');

        $apres = $this->connection->fetchAllAssociative(
            'SELECT IDLigneInventaire, QtéComptée, Commentaire FROM LigneInventaire WHERE IDInventaire = ? ORDER BY IDLigneInventaire ASC',
            [$inventaire->getIdInventaire()],
        );
        self::assertSame('17', (string) $apres[0]['QtéComptée']);
        self::assertSame('RAS', $apres[0]['Commentaire']);
        self::assertSame('0', (string) $apres[1]['QtéComptée'], 'RG-INV-05 : zéro est une quantité comptée valide.');
        self::assertNull($apres[1]['Commentaire']);

        $mouvements = $this->connection->fetchOne(
            'SELECT COUNT(*) FROM MouvementStock WHERE TypeDocumentSource = ?',
            ['INVENTAIRE'],
        );
        self::assertSame(0, (int) $mouvements, 'Une saisie de comptage ne doit jamais mouvementer le stock.');
    }

    /**
     * Fix round 1, Finding 2 — décision porteur de projet : un appel réussi
     * à `execute()` journalise une entrée `Action::MODIFICATION` (un audit
     * par lot de lignes comptées, pas par ligne).
     */
    public function testUneSaisieReussieProduitUneEntreeDAuditModification(): void
    {
        $inventaire = $this->creerInventaireDeuxLignes();
        $lignes = $this->connection->fetchAllAssociative(
            'SELECT IDLigneInventaire FROM LigneInventaire WHERE IDInventaire = ? ORDER BY IDLigneInventaire ASC',
            [$inventaire->getIdInventaire()],
        );

        $avant = (int) $this->connection->fetchOne(
            "SELECT COUNT(*) FROM AuditLog WHERE Entite = 'Inventaire' AND IDEntite = ? AND Action = 'MODIFICATION'",
            [$inventaire->getIdInventaire()],
        );
        self::assertSame(0, $avant);

        $donnees = new SaisirComptageCommande(lignes: [
            new LigneComptageCommande(idLigneInventaire: (string) $lignes[0]['IDLigneInventaire'], quantiteComptee: '12', commentaire: null),
        ]);

        $this->useCase->execute($inventaire, $donnees, 'testeur.uc-m6-02');

        $apres = $this->connection->fetchAssociative(
            "SELECT Utilisateur, Application, NumDocument, IDMagasin FROM AuditLog WHERE Entite = 'Inventaire' AND IDEntite = ? AND Action = 'MODIFICATION'",
            [$inventaire->getIdInventaire()],
        );
        self::assertNotFalse($apres, 'Une entrée AuditLog Action::MODIFICATION doit exister après un comptage réussi.');
        self::assertSame('testeur.uc-m6-02', $apres['Utilisateur']);
        self::assertSame('SYMFONY', $apres['Application']);
        self::assertSame($inventaire->getNumInventaire(), $apres['NumDocument']);
        self::assertSame($inventaire->getMagasin()?->getIdMagasin(), (string) $apres['IDMagasin']);
    }

    /**
     * Fix round 1, Finding 1 (RG-INV-05) — une quantité comptée non
     * numérique (ex. "abc") doit être refusée PROPREMENT par
     * `QuantiteInvalideException`, AVANT toute écriture — pas d'exception
     * DBAL brute issue d'un cast silencieux `(int) "abc" === 0` qui aurait
     * laissé passer la validation à tort.
     */
    public function testUneQuantiteNonNumeriqueEstRefuseeProprement(): void
    {
        $inventaire = $this->creerInventaireDeuxLignes();
        $lignes = $this->connection->fetchAllAssociative(
            'SELECT IDLigneInventaire FROM LigneInventaire WHERE IDInventaire = ? ORDER BY IDLigneInventaire ASC',
            [$inventaire->getIdInventaire()],
        );

        $donnees = new SaisirComptageCommande(lignes: [
            new LigneComptageCommande(idLigneInventaire: (string) $lignes[0]['IDLigneInventaire'], quantiteComptee: 'abc', commentaire: null),
        ]);

        try {
            $this->useCase->execute($inventaire, $donnees, 'testeur.uc-m6-02');
            self::fail('QuantiteInvalideException attendue pour une quantité non numérique.');
        } catch (QuantiteInvalideException $exception) {
            self::assertSame('La quantité comptée ne peut pas être négative.', $exception->getMessage());
        }

        $apres = $this->connection->fetchAssociative(
            'SELECT QtéComptée FROM LigneInventaire WHERE IDLigneInventaire = ?',
            [$lignes[0]['IDLigneInventaire']],
        );
        self::assertNotFalse($apres);
        self::assertNull($apres['QtéComptée'], 'Refus propre : rien ne doit avoir été écrit.');

        $auditCount = (int) $this->connection->fetchOne(
            "SELECT COUNT(*) FROM AuditLog WHERE Entite = 'Inventaire' AND IDEntite = ? AND Action = 'MODIFICATION'",
            [$inventaire->getIdInventaire()],
        );
        self::assertSame(0, $auditCount, 'Aucun audit ne doit être créé sur un refus métier.');
    }

    /**
     * RG-INV-05 : une quantité négative sur UNE SEULE des lignes soumises
     * refuse l'ENSEMBLE de la saisie (contrôle sur toutes les lignes avant
     * toute écriture, patron RG-APP-07) — la ligne valide n'est pas non plus
     * mise à jour.
     */
    public function testUneQuantiteNegativeRefuseToutesLesLignesSoumises(): void
    {
        $inventaire = $this->creerInventaireDeuxLignes();
        $lignes = $this->connection->fetchAllAssociative(
            'SELECT IDLigneInventaire FROM LigneInventaire WHERE IDInventaire = ? ORDER BY IDLigneInventaire ASC',
            [$inventaire->getIdInventaire()],
        );

        $donnees = new SaisirComptageCommande(lignes: [
            new LigneComptageCommande(idLigneInventaire: (string) $lignes[0]['IDLigneInventaire'], quantiteComptee: '10', commentaire: null),
            new LigneComptageCommande(idLigneInventaire: (string) $lignes[1]['IDLigneInventaire'], quantiteComptee: '-1', commentaire: null),
        ]);

        try {
            $this->useCase->execute($inventaire, $donnees, 'testeur.uc-m6-02');
            self::fail('QuantiteInvalideException attendue.');
        } catch (QuantiteInvalideException $exception) {
            self::assertSame('La quantité comptée ne peut pas être négative.', $exception->getMessage());
        }

        $apres = $this->connection->fetchAllAssociative(
            'SELECT QtéComptée FROM LigneInventaire WHERE IDInventaire = ? ORDER BY IDLigneInventaire ASC',
            [$inventaire->getIdInventaire()],
        );
        self::assertNull($apres[0]['QtéComptée'], 'Refus global : la première ligne (valide) ne doit pas non plus avoir été écrite.');
        self::assertNull($apres[1]['QtéComptée']);
    }

    /**
     * RG-INV-10 : un inventaire qui n'est plus EN_COURS refuse toute saisie
     * de comptage, message exact, rien n'est écrit.
     */
    public function testUneSaisieSurUnInventaireNonEnCoursEstRefusee(): void
    {
        $inventaire = $this->creerInventaireDeuxLignes();
        $inventaire->setStatut('VALIDE');
        $this->entityManager->flush();

        $lignes = $this->connection->fetchAllAssociative(
            'SELECT IDLigneInventaire FROM LigneInventaire WHERE IDInventaire = ? ORDER BY IDLigneInventaire ASC',
            [$inventaire->getIdInventaire()],
        );

        $donnees = new SaisirComptageCommande(lignes: [
            new LigneComptageCommande(idLigneInventaire: (string) $lignes[0]['IDLigneInventaire'], quantiteComptee: '5', commentaire: null),
        ]);

        try {
            $this->useCase->execute($inventaire, $donnees, 'testeur.uc-m6-02');
            self::fail('InventaireNonEnCoursException attendue.');
        } catch (InventaireNonEnCoursException $exception) {
            self::assertSame('Un inventaire validé ne peut pas être modifié.', $exception->getMessage());
        }

        $apres = $this->connection->fetchAssociative(
            'SELECT QtéComptée FROM LigneInventaire WHERE IDLigneInventaire = ?',
            [$lignes[0]['IDLigneInventaire']],
        );
        self::assertNotFalse($apres);
        self::assertNull($apres['QtéComptée']);
    }

    /**
     * Défense en profondeur (IDOR) : une `idLigneInventaire` d'un AUTRE
     * inventaire soumise dans la commande est rejetée par une
     * `\LogicException` — ce n'est pas un refus métier documenté par la
     * matrice, c'est une violation d'invariant programmatique (formulaire
     * trafiqué), voir le docblock de `SaisirComptageUseCase::resoudreLigneDeCetInventaire()`.
     */
    public function testUneLigneDUnAutreInventaireEstRejeteeParDefenseEnProfondeur(): void
    {
        $inventaireA = $this->creerInventaireDeuxLignes();
        $inventaireB = $this->creerInventaireDeuxLignes();

        $ligneDeB = $this->connection->fetchAssociative(
            'SELECT IDLigneInventaire FROM LigneInventaire WHERE IDInventaire = ? LIMIT 1',
            [$inventaireB->getIdInventaire()],
        );
        self::assertNotFalse($ligneDeB);

        $donnees = new SaisirComptageCommande(lignes: [
            new LigneComptageCommande(idLigneInventaire: (string) $ligneDeB['IDLigneInventaire'], quantiteComptee: '5', commentaire: null),
        ]);

        $this->expectException(\LogicException::class);

        $this->useCase->execute($inventaireA, $donnees, 'testeur.uc-m6-02');
    }

    /**
     * Crée, via le vrai `CreerInventaireUseCase`, un inventaire EN_COURS
     * portant deux lignes sur deux produits jetables du magasin de test —
     * un magasin DIFFÉRENT à chaque appel (RG-INV-02 : un seul EN_COURS par
     * magasin), pour permettre d'appeler cette méthode plusieurs fois dans
     * un même test (`testUneLigneDUnAutreInventaireEstRejeteeParDefenseEnProfondeur()`).
     */
    private function creerInventaireDeuxLignes(): Inventaire
    {
        $magasin = new Magasin();
        $magasin->setNomMagasin(sprintf('Magasin jetable UC-M6-02 %s', substr(uniqid(), -8)));
        $magasin->setEstActive(true);
        $this->entityManager->persist($magasin);
        $this->entityManager->flush();

        $produit1 = $this->creerProduitJetable($magasin);
        $produit2 = $this->creerProduitJetable($magasin);

        return $this->creerInventaireUseCase->execute(
            new CreerInventaireCommande(
                idMagasin: $magasin->getIdMagasin(),
                date: null,
                commentaire: null,
                lignes: [
                    new LigneInventaireCommande(idProduit: $produit1->getIdProduit()),
                    new LigneInventaireCommande(idProduit: $produit2->getIdProduit()),
                ],
            ),
            'testeur.uc-m6-02',
        );
    }

    private function creerProduitJetable(Magasin $magasin): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: sprintf('T6P%s%02d', substr(uniqid(), -10), $this->compteur++),
            libelle: 'Produit jetable UC-M6-02',
            description: null,
            idMagasin: $magasin->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.uc-m6-02')->produit;
    }
}
