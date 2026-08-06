<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerModifierProduitCommande;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Exception\MagasinObligatoireException;
use App\Domain\Exception\ReferenceInvalideException;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * UC-M2-01 (docs/Lot2/05_SFD_Specifications_Fonctionnelles.md) — création et
 * modification d'un produit, contre la vraie base, le vrai
 * `GestionnaireStock` et la vraie table `AuditLog`.
 *
 * ISOLATION — même patron que `ChangerMotDePasseUseCaseTest`/`GestionnaireStockTest` :
 * chaque test s'exécute dans une transaction DBAL ouverte par setUp() et
 * annulée par tearDown(). `Produit`, `Stock` et `AuditLog` sont tous écrits
 * par ce use case dans une seule transaction Doctrine ; le rollback DBAL de
 * tearDown() les annule ensemble.
 *
 * Vérification exhaustive (matrice complète RG-REF × 96 règles, cas de
 * concurrence sur la génération de code-barre) hors périmètre : Tâche 9.
 */
final class CreerModifierProduitUseCaseTest extends KernelTestCase
{
    private const APPLICATION = 'SYMFONY';

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private CreerModifierProduitUseCase $useCase;

    private Magasin $magasin1;

    private Magasin $magasin2;

    private int $compteurReferences = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->useCase = self::getContainer()->get(CreerModifierProduitUseCase::class);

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
     * Cas nominal de création : la fiche est enregistrée, un EAN-13 à
     * préfixe '2' est généré automatiquement (RG-REF-12), la ligne Stock est
     * créée à zéro (RG-REF-05), et exactement une entrée d'audit CREATION
     * portant le magasin est produite.
     */
    public function testUneCreationNominaleEnregistreLeProduitInitialiseLeStockEtAudite(): void
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: $this->referenceJetable(),
            libelle: 'Produit de test UC-M2-01',
            description: 'Une description quelconque',
            idMagasin: $this->magasin1->getIdMagasin(),
        );

        $resultat = $this->useCase->execute(null, $commande, 'testeur.uc-m2-01');

        self::assertNotNull($resultat->produit->getIdProduit(), 'Le produit doit avoir été réellement inséré.');
        self::assertFalse($resultat->libelleTronque);
        self::assertSame($commande->reference, $resultat->produit->getReference());
        self::assertSame($this->magasin1->getIdMagasin(), $resultat->produit->getMagasin()?->getIdMagasin());

        self::assertMatchesRegularExpression(
            '/^2\d{12}$/',
            (string) $resultat->produit->getCodeBarreProduit(),
            'RG-REF-12 : un EAN-13 à préfixe interne doit avoir été généré automatiquement.',
        );

        $ligneStock = $this->connection->fetchAssociative(
            'SELECT QtéEnStock FROM Stock WHERE IDProduit = ?',
            [$resultat->produit->getIdProduit()],
        );
        self::assertNotFalse($ligneStock, 'RG-REF-05 : la ligne Stock doit avoir été créée à la création du produit.');
        self::assertSame('0', (string) $ligneStock['QtéEnStock'], 'RG-REF-05 : le stock initial doit être à zéro.');

        $lignesAudit = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Entite = ? AND IDEntite = ? ORDER BY IDAudit ASC',
            ['Produit', $resultat->produit->getIdProduit()],
        );
        self::assertCount(1, $lignesAudit, 'Exactement une entrée d\'audit doit être produite à la création.');
        self::assertSame('CREATION', $lignesAudit[0]['Action']);
        self::assertSame('SYMFONY', $lignesAudit[0]['Application'], 'CLAUDE.md règle 7 : signé SYMFONY.');
        self::assertSame($this->magasin1->getIdMagasin(), (string) $lignesAudit[0]['IDMagasin']);

        $nouvellesValeurs = json_decode((string) $lignesAudit[0]['NouvellesValeurs'], true, flags: \JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('idMagasin', $nouvellesValeurs, 'Le magasin doit être journalisé à la CRÉATION.');
    }

    /**
     * RG-REF-03 : la création sans magasin sélectionné est refusée avec le
     * message exact de la matrice des règles, et n'écrit RIEN (ni Produit,
     * ni Stock, ni AuditLog).
     */
    public function testUneCreationSansMagasinEstRefusee(): void
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: $this->referenceJetable(),
            libelle: 'Produit sans magasin',
            description: null,
            idMagasin: null,
        );

        try {
            $this->useCase->execute(null, $commande, 'testeur.uc-m2-01');
            self::fail('MagasinObligatoireException attendue.');
        } catch (MagasinObligatoireException $exception) {
            self::assertSame('Veuillez sélectionner le magasin du produit.', $exception->getMessage());
        }

        $produit = $this->connection->fetchAssociative(
            'SELECT IDProduit FROM Produit WHERE Référence = ?',
            [$commande->reference],
        );
        self::assertFalse($produit, 'Aucun produit ne doit avoir été inséré.');
    }

    /**
     * RG-REF-01 : une référence déjà utilisée par un AUTRE produit est
     * refusée, à la création comme à la modification.
     */
    public function testUneReferenceDejaUtiliseeParUnAutreProduitEstRefusee(): void
    {
        $premier = $this->creerProduitJetable($this->magasin1);

        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: $premier->getReference(),
            libelle: 'Un autre produit',
            description: null,
            idMagasin: $this->magasin1->getIdMagasin(),
        );

        $this->expectException(ReferenceInvalideException::class);
        $this->useCase->execute(null, $commande, 'testeur.uc-m2-01');
    }

    /**
     * Modifier un produit SANS changer sa référence ne doit jamais être
     * refusé comme un doublon (RG-REF-01 ne se déclenche que contre un
     * AUTRE produit) — garde contre une comparaison naïve "référence déjà
     * en base", qui casserait toute modification qui ne change pas la
     * référence.
     */
    public function testModifierUnProduitSansChangerSaReferenceNestPasUnDoublon(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);

        $commande = new CreerModifierProduitCommande(
            idProduit: $produit->getIdProduit(),
            reference: $produit->getReference(),
            libelle: 'Libellé modifié',
            description: 'Description modifiée',
            idMagasin: null,
        );

        $resultat = $this->useCase->execute($produit, $commande, 'testeur.uc-m2-01');

        self::assertSame('Libellé modifié', $resultat->produit->getLibelle());
    }

    /**
     * Cas nominal de modification : le libellé et la description changent,
     * le magasin n'est PAS journalisé (décision #2 — le formulaire de
     * modification ne l'expose jamais), et aucune nouvelle ligne Stock
     * n'est créée (RG-REF-05 : uniquement à la création).
     */
    public function testUneModificationNominaleNAuditePasLeMagasinEtNeReinitialisePasLeStock(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $idProduit = $produit->getIdProduit();

        $comptesStockAvant = $this->connection->fetchOne('SELECT COUNT(*) FROM Stock WHERE IDProduit = ?', [$idProduit]);

        $commande = new CreerModifierProduitCommande(
            idProduit: $idProduit,
            reference: $produit->getReference(),
            libelle: 'Nouveau libellé',
            description: 'Nouvelle description',
            idMagasin: null,
        );

        $this->useCase->execute($produit, $commande, 'testeur.uc-m2-01-modif');

        $comptesStockApres = $this->connection->fetchOne('SELECT COUNT(*) FROM Stock WHERE IDProduit = ?', [$idProduit]);
        self::assertSame($comptesStockAvant, $comptesStockApres, 'RG-REF-05 : aucune ligne Stock supplémentaire ne doit être créée en modification.');

        $lignesAudit = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Entite = ? AND IDEntite = ? ORDER BY IDAudit ASC',
            ['Produit', $idProduit],
        );
        self::assertCount(2, $lignesAudit, 'CREATION (via creerProduitJetable) puis MODIFICATION.');
        self::assertSame('MODIFICATION', $lignesAudit[1]['Action']);

        $nouvellesValeurs = json_decode((string) $lignesAudit[1]['NouvellesValeurs'], true, flags: \JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('idMagasin', $nouvellesValeurs, 'Décision #2 : le magasin ne doit jamais être journalisé en modification.');
        self::assertSame('Nouveau libellé', $nouvellesValeurs['libelle']);
    }

    /**
     * Décision #2 : même si une commande de modification porte malgré tout
     * un `idMagasin` différent de celui du produit (le formulaire réel ne
     * l'expose jamais, mais rien ne garantit qu'un appelant futur du use
     * case respecte cette convention), le magasin du produit ne doit
     * JAMAIS changer en modification — seule la création lit `idMagasin`.
     * Complète `testUneModificationNominaleNAuditePasLeMagasinEtNeReinitialisePasLeStock`,
     * qui n'exerçait le cas qu'avec `idMagasin: null` et ne pouvait donc pas
     * prouver qu'une valeur non nulle serait, elle aussi, ignorée.
     */
    public function testModifierUnProduitAvecUnIdMagasinDifferentNeChangePasSonMagasin(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $magasinOrigine = $produit->getMagasin()?->getIdMagasin();
        self::assertSame($this->magasin1->getIdMagasin(), $magasinOrigine);

        $commande = new CreerModifierProduitCommande(
            idProduit: $produit->getIdProduit(),
            reference: $produit->getReference(),
            libelle: 'Libellé modifié, magasin usurpé',
            description: null,
            idMagasin: $this->magasin2->getIdMagasin(),
        );

        $resultat = $this->useCase->execute($produit, $commande, 'testeur.uc-m2-01');

        self::assertSame(
            $magasinOrigine,
            $resultat->produit->getMagasin()?->getIdMagasin(),
            'Décision #2 : le magasin ne doit jamais changer via le formulaire de modification, même si idMagasin est renseigné.',
        );

        $ligneProduit = $this->connection->fetchAssociative('SELECT IDMagasin FROM Produit WHERE IDProduit = ?', [$produit->getIdProduit()]);
        self::assertNotFalse($ligneProduit);
        self::assertSame($magasinOrigine, (string) $ligneProduit['IDMagasin']);
    }

    /**
     * RG-REF-02 : un libellé de plus de 40 caractères est TRONQUÉ (pas
     * refusé) — `libelleTronque` du résultat le signale, et la valeur
     * persistée est effectivement coupée à 40 caractères exactement.
     */
    public function testUnLibelleDePlusDeQuaranteCaracteresEstTronqueEtSignale(): void
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: $this->referenceJetable(),
            libelle: str_repeat('L', 60),
            description: null,
            idMagasin: $this->magasin1->getIdMagasin(),
        );

        $resultat = $this->useCase->execute(null, $commande, 'testeur.uc-m2-01');

        self::assertTrue($resultat->libelleTronque);
        self::assertSame(40, mb_strlen((string) $resultat->produit->getLibelle()));
        self::assertSame(str_repeat('L', 40), $resultat->produit->getLibelle());
    }

    /**
     * RG-REF-14 : un produit qui possède déjà un code-barre unique et
     * valide n'est jamais remplacé — vérifié en modifiant un produit deux
     * fois de suite : le code attribué à la première modification doit
     * survivre identique à la seconde.
     */
    public function testUnCodeBarreDejaValideNestJamaisRemplaceEnModification(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $codeBarreInitial = $produit->getCodeBarreProduit();
        self::assertNotNull($codeBarreInitial, 'Précondition : la création doit avoir attribué un code-barre.');

        $commande = new CreerModifierProduitCommande(
            idProduit: $produit->getIdProduit(),
            reference: $produit->getReference(),
            libelle: 'Libellé changé, code-barre inchangé',
            description: null,
            idMagasin: null,
        );

        $resultat = $this->useCase->execute($produit, $commande, 'testeur.uc-m2-01');

        self::assertSame($codeBarreInitial, $resultat->produit->getCodeBarreProduit(), 'RG-REF-14 : le code-barre déjà valide ne doit pas être remplacé.');
    }

    /**
     * RG-REF-12/13 : deux créations consécutives reçoivent des codes-barres
     * séquentiels et distincts.
     */
    public function testDeuxCreationsConsecutivesRecoiventDesCodesBarresDistincts(): void
    {
        $premier = $this->creerProduitJetable($this->magasin1);
        $second = $this->creerProduitJetable($this->magasin2);

        self::assertNotSame($premier->getCodeBarreProduit(), $second->getCodeBarreProduit());
        self::assertMatchesRegularExpression('/^2\d{12}$/', (string) $premier->getCodeBarreProduit());
        self::assertMatchesRegularExpression('/^2\d{12}$/', (string) $second->getCodeBarreProduit());
    }

    /**
     * Revue de tâche 2 (finding Important) : `Produit.SaisiPar` est
     * VARCHAR(40) (structure figée), bien plus court que
     * `User::getUserIdentifier()` (email, jusqu'à 180 caractères) — sans
     * troncature, un email un peu long provoquait une vraie erreur SQL non
     * interceptée (SQLSTATE 22001 / 1406). Décision du porteur de projet :
     * tronquer l'identifiant sur ces colonnes legacy (`IdentifiantLegacyTronque`),
     * tout en gardant `AuditLog.Utilisateur` (VARCHAR(180), M7) COMPLET et
     * JAMAIS tronqué — c'est lui la référence de traçabilité, pas SaisiPar.
     */
    public function testUnIdentifiantUtilisateurLongEstTronqueSurProduitMaisPasSurLAudit(): void
    {
        $emailLong = 'un.utilisateur.avec.un.email.professionnel.assez.long@societe-commerciale-exemple.test';
        self::assertGreaterThan(40, mb_strlen($emailLong), 'Précondition : l\'email doit dépasser VARCHAR(40).');

        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: $this->referenceJetable(),
            libelle: 'Produit test troncature identifiant',
            description: null,
            idMagasin: $this->magasin1->getIdMagasin(),
        );

        $resultat = $this->useCase->execute(null, $commande, $emailLong);

        $ligneProduit = $this->connection->fetchAssociative(
            'SELECT SaisiPar FROM Produit WHERE IDProduit = ?',
            [$resultat->produit->getIdProduit()],
        );
        self::assertNotFalse($ligneProduit);
        self::assertSame(
            mb_substr($emailLong, 0, 40),
            $ligneProduit['SaisiPar'],
            'Produit.SaisiPar (VARCHAR(40)) doit contenir l\'identifiant TRONQUÉ, sans erreur SQL.',
        );
        self::assertSame(40, mb_strlen((string) $ligneProduit['SaisiPar']));

        $ligneAudit = $this->connection->fetchAssociative(
            'SELECT Utilisateur FROM AuditLog WHERE Entite = ? AND IDEntite = ? ORDER BY IDAudit ASC LIMIT 1',
            ['Produit', $resultat->produit->getIdProduit()],
        );
        self::assertNotFalse($ligneAudit);
        self::assertSame(
            $emailLong,
            $ligneAudit['Utilisateur'],
            'AuditLog.Utilisateur (VARCHAR(180)) doit rester COMPLET, jamais tronqué — c\'est la référence de traçabilité.',
        );
    }

    /**
     * Revue finale de branche M2 (finding Important I-2) :
     * `docs/Lot1/04_Specification_MouvementStock_Audit_Inventaire.md` exige
     * `AnciennesValeurs` + `NouvellesValeurs` pour toute action MODIFICATION.
     * L'entrée d'audit de la modification doit porter l'état AVANT mutation
     * (référence/libellé/description/code-barre d'origine), distinct du
     * nouvel état.
     */
    public function testUneModificationAuditeLesAnciennesValeurs(): void
    {
        $produit = $this->creerProduitJetable($this->magasin1);
        $referenceOrigine = $produit->getReference();
        $libelleOrigine = $produit->getLibelle();
        $descriptionOrigine = $produit->getDescription();
        $codeBarreOrigine = $produit->getCodeBarreProduit();

        $commande = new CreerModifierProduitCommande(
            idProduit: $produit->getIdProduit(),
            reference: $referenceOrigine,
            libelle: 'Libellé après modification I-2',
            description: 'Description après modification I-2',
            idMagasin: null,
        );

        $this->useCase->execute($produit, $commande, 'testeur.uc-m2-01-i2');

        $lignesAudit = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Entite = ? AND IDEntite = ? ORDER BY IDAudit ASC',
            ['Produit', $produit->getIdProduit()],
        );
        self::assertCount(2, $lignesAudit, 'CREATION (via creerProduitJetable) puis MODIFICATION.');
        self::assertSame('MODIFICATION', $lignesAudit[1]['Action']);

        self::assertNotNull($lignesAudit[1]['AnciennesValeurs'], 'I-2 : AnciennesValeurs ne doit pas être vide en MODIFICATION.');
        $anciennesValeurs = json_decode((string) $lignesAudit[1]['AnciennesValeurs'], true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame($referenceOrigine, $anciennesValeurs['reference']);
        self::assertSame($libelleOrigine, $anciennesValeurs['libelle']);
        self::assertSame($descriptionOrigine, $anciennesValeurs['description']);
        self::assertSame($codeBarreOrigine, $anciennesValeurs['codeBarreProduit']);

        $nouvellesValeurs = json_decode((string) $lignesAudit[1]['NouvellesValeurs'], true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('Libellé après modification I-2', $nouvellesValeurs['libelle']);
        self::assertSame('Description après modification I-2', $nouvellesValeurs['description']);
    }

    private function referenceJetable(): string
    {
        return sprintf('T2%s%02d', substr(uniqid(), -12), $this->compteurReferences++);
    }

    private function creerProduitJetable(Magasin $magasin): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: $this->referenceJetable(),
            libelle: 'Produit jetable UC-M2-01',
            description: null,
            idMagasin: $magasin->getIdMagasin(),
        );

        return $this->useCase->execute(null, $commande, 'testeur.uc-m2-01')->produit;
    }
}
