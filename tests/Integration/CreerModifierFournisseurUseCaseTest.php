<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerModifierTiersCommande;
use App\Application\UseCase\CreerModifierFournisseurUseCase;
use App\Domain\Entity\Fournisseur;
use App\Domain\Exception\SimilariteDetecteeException;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * UC-M2-03 — création et modification d'un FOURNISSEUR, contre la vraie
 * base. Même patron d'isolation que `CreerModifierClientUseCaseTest`.
 *
 * Vérification exhaustive hors périmètre : Tâche 11.
 */
final class CreerModifierFournisseurUseCaseTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private CreerModifierFournisseurUseCase $useCase;

    private int $compteur = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->useCase = self::getContainer()->get(CreerModifierFournisseurUseCase::class);

        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testUneCreationNominaleEnregistreLeFournisseurEtAudite(): void
    {
        $commande = new CreerModifierTiersCommande(
            idTiers: null,
            nom: $this->nomJetable(),
            numeroIfu: '9876543210',
            telephone: '0708091011',
            email: null,
            codeClient: null,
            observations: 'Fournisseur fiable, livraisons régulières.',
        );

        $resultat = $this->useCase->execute(null, $commande, 'testeur.uc-m2-03-fournisseur');

        self::assertInstanceOf(Fournisseur::class, $resultat->tiers);
        self::assertNotNull($resultat->tiers->getIdFournisseur());
        self::assertSame($commande->nom, $resultat->tiers->getNomFournisseur());
        self::assertSame('Fournisseur fiable, livraisons régulières.', $resultat->tiers->getObservations());

        $lignesAudit = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Entite = ? AND IDEntite = ? ORDER BY IDAudit ASC',
            ['Fournisseur', $resultat->tiers->getIdFournisseur()],
        );
        self::assertCount(1, $lignesAudit);
        self::assertSame('CREATION', $lignesAudit[0]['Action']);
        self::assertSame('SYMFONY', $lignesAudit[0]['Application']);
    }

    public function testUneModificationNominaleAuditeMODIFICATION(): void
    {
        $fournisseur = $this->creerFournisseurJetable();

        $commande = new CreerModifierTiersCommande(
            idTiers: $fournisseur->getIdFournisseur(),
            nom: 'Nom fournisseur modifié',
            numeroIfu: $fournisseur->getNumeroIfu(),
            telephone: $fournisseur->getTelephone(),
            email: null,
            codeClient: null,
            observations: 'Observation modifiée',
        );

        $resultat = $this->useCase->execute($fournisseur, $commande, 'testeur.uc-m2-03-fournisseur');

        self::assertSame('Nom fournisseur modifié', $resultat->tiers->getNomFournisseur());

        $lignesAudit = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Entite = ? AND IDEntite = ? ORDER BY IDAudit ASC',
            ['Fournisseur', $fournisseur->getIdFournisseur()],
        );
        self::assertCount(2, $lignesAudit);
        self::assertSame('MODIFICATION', $lignesAudit[1]['Action']);
    }

    /**
     * RG-REF-07 côté fournisseur : même contrôle non bloquant que côté
     * client, sur `Fournisseur.NomFourniseur` (faute d'orthographe figée).
     */
    public function testUneCreationAvecUnNomSimilaireEstRefuseeSansConfirmation(): void
    {
        $existant = $this->creerFournisseurJetable('Distribution Générale du Bénin');

        // Un caractère retiré (pas un espace de fin : MySQL ignore les
        // espaces de fin dans une comparaison VARCHAR par défaut — un simple
        // `nom . ' '` rendrait la requête de vérification ci-dessous
        // faussement positive contre la ligne EXISTANTE plutôt que de
        // prouver l'absence d'insertion).
        $commande = new CreerModifierTiersCommande(
            idTiers: null,
            nom: 'Distribution Générale du Béni',
            numeroIfu: null,
            telephone: null,
            email: null,
            codeClient: null,
            observations: null,
        );

        try {
            $this->useCase->execute(null, $commande, 'testeur.uc-m2-03-fournisseur');
            self::fail('SimilariteDetecteeException attendue.');
        } catch (SimilariteDetecteeException $exception) {
            self::assertSame(
                sprintf('Un tiers au nom similaire existe déjà : %s. Créer quand même ?', $existant->getNomFournisseur()),
                $exception->getMessage(),
            );
        }

        $fournisseur = $this->connection->fetchAssociative(
            'SELECT IDFournisseur FROM Fournisseur WHERE NomFourniseur = ?',
            [$commande->nom],
        );
        self::assertFalse($fournisseur, 'Aucun fournisseur ne doit avoir été inséré tant que la similarité n\'est pas confirmée.');
    }

    public function testUneCreationAvecUnNomSimilaireEstAcceptéeApresConfirmation(): void
    {
        $this->creerFournisseurJetable('Comptoir Général des Matériaux');

        $commande = new CreerModifierTiersCommande(
            idTiers: null,
            nom: 'Comptoir Général des Matériau',
            numeroIfu: null,
            telephone: null,
            email: null,
            codeClient: null,
            observations: null,
            confirmerMalgreSimilarite: true,
        );

        $resultat = $this->useCase->execute(null, $commande, 'testeur.uc-m2-03-fournisseur');

        self::assertNotNull($resultat->tiers->getIdFournisseur());
    }

    /**
     * Revue finale de branche M2 (finding Important I-2) : l'entrée d'audit
     * de la modification doit porter `AnciennesValeurs` (état AVANT
     * mutation), pas seulement `NouvellesValeurs`.
     */
    public function testUneModificationAuditeLesAnciennesValeurs(): void
    {
        $fournisseur = $this->creerFournisseurJetable();
        $nomOrigine = $fournisseur->getNomFournisseur();
        $observationsOrigine = $fournisseur->getObservations();

        $commande = new CreerModifierTiersCommande(
            idTiers: $fournisseur->getIdFournisseur(),
            nom: $nomOrigine,
            numeroIfu: $fournisseur->getNumeroIfu(),
            telephone: $fournisseur->getTelephone(),
            email: null,
            codeClient: null,
            observations: 'Observation I-2 après modification',
        );

        $this->useCase->execute($fournisseur, $commande, 'testeur.uc-m2-03-fournisseur-i2');

        $lignesAudit = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Entite = ? AND IDEntite = ? ORDER BY IDAudit ASC',
            ['Fournisseur', $fournisseur->getIdFournisseur()],
        );
        self::assertCount(2, $lignesAudit, 'CREATION (via creerFournisseurJetable) puis MODIFICATION.');
        self::assertSame('MODIFICATION', $lignesAudit[1]['Action']);

        self::assertNotNull($lignesAudit[1]['AnciennesValeurs'], 'I-2 : AnciennesValeurs ne doit pas être vide en MODIFICATION.');
        $anciennesValeurs = json_decode((string) $lignesAudit[1]['AnciennesValeurs'], true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame($nomOrigine, $anciennesValeurs['nomFournisseur']);
        self::assertSame($observationsOrigine, $anciennesValeurs['observations']);

        $nouvellesValeurs = json_decode((string) $lignesAudit[1]['NouvellesValeurs'], true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('Observation I-2 après modification', $nouvellesValeurs['observations']);
    }

    private function nomJetable(): string
    {
        return sprintf('Fournisseur jetable UC-M2-03 %s %02d', substr(uniqid(), -8), $this->compteur++);
    }

    private function creerFournisseurJetable(?string $nom = null): Fournisseur
    {
        $commande = new CreerModifierTiersCommande(
            idTiers: null,
            nom: $nom ?? $this->nomJetable(),
            numeroIfu: null,
            telephone: null,
            email: null,
            codeClient: null,
            observations: null,
        );

        return $this->useCase->execute(null, $commande, 'testeur.uc-m2-03-fournisseur')->tiers;
    }
}
