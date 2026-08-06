<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerModifierTiersCommande;
use App\Application\UseCase\CreerModifierClientUseCase;
use App\Domain\Entity\Client;
use App\Domain\Exception\SimilariteDetecteeException;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * UC-M2-03 (docs/Lot2/05_SFD_Specifications_Fonctionnelles.md) — création et
 * modification d'un CLIENT, contre la vraie base et la vraie table
 * `AuditLog`.
 *
 * ISOLATION — même patron que `CreerModifierProduitUseCaseTest` : chaque
 * test s'exécute dans une transaction DBAL ouverte par setUp() et annulée
 * par tearDown().
 *
 * Vérification exhaustive (matrice complète, cas de concurrence) hors
 * périmètre : Tâche 11.
 */
final class CreerModifierClientUseCaseTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private CreerModifierClientUseCase $useCase;

    private int $compteur = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->useCase = self::getContainer()->get(CreerModifierClientUseCase::class);

        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testUneCreationNominaleEnregistreLeClientEtAudite(): void
    {
        $commande = new CreerModifierTiersCommande(
            idTiers: null,
            nom: $this->nomJetable(),
            numeroIfu: '1234567890',
            telephone: '0102030405',
            email: 'client@exemple.test',
            codeClient: 'CL-001',
            observations: null,
        );

        $resultat = $this->useCase->execute(null, $commande, 'testeur.uc-m2-03-client');

        self::assertInstanceOf(Client::class, $resultat->tiers);
        self::assertNotNull($resultat->tiers->getIdClient());
        self::assertSame($commande->nom, $resultat->tiers->getNom());
        self::assertSame('CL-001', $resultat->tiers->getCodeClient());

        $lignesAudit = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Entite = ? AND IDEntite = ? ORDER BY IDAudit ASC',
            ['Client', $resultat->tiers->getIdClient()],
        );
        self::assertCount(1, $lignesAudit);
        self::assertSame('CREATION', $lignesAudit[0]['Action']);
        self::assertSame('SYMFONY', $lignesAudit[0]['Application'], 'CLAUDE.md règle 7 : signé SYMFONY.');
    }

    public function testUneModificationNominaleAuditeMODIFICATION(): void
    {
        $client = $this->creerClientJetable();

        $commande = new CreerModifierTiersCommande(
            idTiers: $client->getIdClient(),
            nom: 'Nom modifié',
            numeroIfu: $client->getNumeroIfu(),
            telephone: '0000000000',
            email: $client->getEmail(),
            codeClient: $client->getCodeClient(),
            observations: null,
        );

        $resultat = $this->useCase->execute($client, $commande, 'testeur.uc-m2-03-client');

        self::assertSame('Nom modifié', $resultat->tiers->getNom());

        $lignesAudit = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Entite = ? AND IDEntite = ? ORDER BY IDAudit ASC',
            ['Client', $client->getIdClient()],
        );
        self::assertCount(2, $lignesAudit, 'CREATION (via creerClientJetable) puis MODIFICATION.');
        self::assertSame('MODIFICATION', $lignesAudit[1]['Action']);
    }

    /**
     * RG-REF-07 : un nom fortement similaire à un client déjà existant est
     * refusé une première fois, avec le message exact de la matrice des
     * règles, et n'écrit RIEN.
     */
    public function testUneCreationAvecUnNomSimilaireEstRefuseeSansConfirmation(): void
    {
        $existant = $this->creerClientJetable('Établissements Kouassi et Frères');

        $commande = new CreerModifierTiersCommande(
            idTiers: null,
            nom: 'Établissements Kouassi et Frère',
            numeroIfu: null,
            telephone: null,
            email: null,
            codeClient: null,
            observations: null,
        );

        try {
            $this->useCase->execute(null, $commande, 'testeur.uc-m2-03-client');
            self::fail('SimilariteDetecteeException attendue.');
        } catch (SimilariteDetecteeException $exception) {
            self::assertSame(
                sprintf('Un tiers au nom similaire existe déjà : %s. Créer quand même ?', $existant->getNom()),
                $exception->getMessage(),
            );
        }

        $client = $this->connection->fetchAssociative('SELECT IDClient FROM Client WHERE Nom = ?', [$commande->nom]);
        self::assertFalse($client, 'Aucun client ne doit avoir été inséré tant que la similarité n\'est pas confirmée.');
    }

    /**
     * RG-REF-07 : la même saisie, avec `confirmerMalgreSimilarite` positionné,
     * enregistre normalement malgré la similarité détectée.
     */
    public function testUneCreationAvecUnNomSimilaireEstAcceptéeApresConfirmation(): void
    {
        $this->creerClientJetable('Établissements Traoré et Frères');

        $commande = new CreerModifierTiersCommande(
            idTiers: null,
            nom: 'Établissements Traoré et Frère',
            numeroIfu: null,
            telephone: null,
            email: null,
            codeClient: null,
            observations: null,
            confirmerMalgreSimilarite: true,
        );

        $resultat = $this->useCase->execute(null, $commande, 'testeur.uc-m2-03-client');

        self::assertNotNull($resultat->tiers->getIdClient());
        self::assertSame($commande->nom, $resultat->tiers->getNom());
    }

    /**
     * RG-REF-07 est une aide au dédoublonnage à la CRÉATION seulement (SFD
     * UC-M2-03) : modifier un client existant sans changer son nom ne doit
     * jamais déclencher l'alerte, même si son propre nom est trivialement
     * "similaire à lui-même".
     */
    public function testLaModificationNeDeclenchePasLAlerteDeSimilarite(): void
    {
        $client = $this->creerClientJetable('Nom stable pour modification');

        $commande = new CreerModifierTiersCommande(
            idTiers: $client->getIdClient(),
            nom: $client->getNom(),
            numeroIfu: null,
            telephone: '0102030405',
            email: null,
            codeClient: null,
            observations: null,
        );

        $resultat = $this->useCase->execute($client, $commande, 'testeur.uc-m2-03-client');

        self::assertSame('0102030405', $resultat->tiers->getTelephone());
    }

    /**
     * Revue finale de branche M2 (finding Important I-2) : l'entrée d'audit
     * de la modification doit porter `AnciennesValeurs` (état AVANT
     * mutation), pas seulement `NouvellesValeurs`.
     */
    public function testUneModificationAuditeLesAnciennesValeurs(): void
    {
        $client = $this->creerClientJetable();
        $nomOrigine = $client->getNom();
        $telephoneOrigine = $client->getTelephone();

        $commande = new CreerModifierTiersCommande(
            idTiers: $client->getIdClient(),
            nom: $nomOrigine,
            numeroIfu: $client->getNumeroIfu(),
            telephone: '0999999999',
            email: $client->getEmail(),
            codeClient: $client->getCodeClient(),
            observations: null,
        );

        $this->useCase->execute($client, $commande, 'testeur.uc-m2-03-client-i2');

        $lignesAudit = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Entite = ? AND IDEntite = ? ORDER BY IDAudit ASC',
            ['Client', $client->getIdClient()],
        );
        self::assertCount(2, $lignesAudit, 'CREATION (via creerClientJetable) puis MODIFICATION.');
        self::assertSame('MODIFICATION', $lignesAudit[1]['Action']);

        self::assertNotNull($lignesAudit[1]['AnciennesValeurs'], 'I-2 : AnciennesValeurs ne doit pas être vide en MODIFICATION.');
        $anciennesValeurs = json_decode((string) $lignesAudit[1]['AnciennesValeurs'], true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame($nomOrigine, $anciennesValeurs['nom']);
        self::assertSame($telephoneOrigine, $anciennesValeurs['telephone']);

        $nouvellesValeurs = json_decode((string) $lignesAudit[1]['NouvellesValeurs'], true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('0999999999', $nouvellesValeurs['telephone']);
    }

    private function nomJetable(): string
    {
        return sprintf('Client jetable UC-M2-03 %s %02d', substr(uniqid(), -8), $this->compteur++);
    }

    private function creerClientJetable(?string $nom = null): Client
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

        return $this->useCase->execute(null, $commande, 'testeur.uc-m2-03-client')->tiers;
    }
}
