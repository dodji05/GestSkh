<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Domain\Entity\AuditLog;
use App\Infrastructure\Audit\Action;
use App\Infrastructure\Audit\AuditTrail;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A-02 / A-11 / A-09 (docs/Lot3/12_Plan_de_Tests.md) — AuditTrail bout en bout,
 * jusqu'à la base et retour.
 *
 * A-02/A-11 : une entrée d'audit doit répondre, une fois RELUE DEPUIS LA BASE
 * (et non depuis l'objet encore en mémoire), aux huit questions d'audit de la
 * Matrice de traçabilité §6 : qui, quoi, quand, où, pourquoi, depuis quelle
 * machine, anciennes valeurs, nouvelles valeurs.
 *
 * A-09 : l'audit vit dans la MÊME transaction que l'opération métier qu'il
 * accompagne (CLAUDE.md règle 5). Si l'opération est annulée, la piste d'audit
 * doit l'être aussi — sans quoi la base contiendrait la trace d'un événement
 * qui n'a jamais eu lieu.
 *
 * Nettoyage : AuditLog est immuable (CLAUDE.md règle 6) et le compte applicatif
 * `skh_app` n'a ni UPDATE ni DELETE dessus (cf. AuditImmutabilityTest). Aucune
 * ligne écrite ici ne pourrait donc être supprimée après coup : chaque test est
 * intégralement encadré par une transaction DBAL annulée en fin de parcours —
 * même technique que CharsetRoundTripTest. La base reste vierge après la suite.
 */
final class AuditTrailTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private AuditTrail $auditTrail;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->auditTrail = self::getContainer()->get(AuditTrail::class);
    }

    /**
     * A-02 / A-11 — les huit questions de la Matrice de traçabilité §6.
     *
     * Toutes les valeurs optionnelles de construire() sont renseignées : le test
     * n'a de valeur que si aucune question ne reste sans réponse « par défaut ».
     */
    public function testLesHuitQuestionsDAuditSontLisiblesSurLEntreeRelueDepuisLaBase(): void
    {
        $marqueur = uniqid('A02-', true);

        $this->connection->beginTransaction();

        try {
            $auditLog = $this->auditTrail->construire(
                action: Action::CREATION,
                utilisateur: 'magasinier.test',
                application: 'SYMFONY',
                sessionId: 'sess-'.$marqueur,
                entite: 'BonLivraison',
                idEntite: '4242',
                numDocument: 'BL-2026-000123',
                idMagasin: '1',
                motif: 'Création du bon de livraison — '.$marqueur,
                anciennesValeurs: ['statut' => 'BROUILLON', 'quantité' => 5],
                nouvellesValeurs: ['statut' => 'VALIDÉ', 'quantité' => 7],
            );

            // Horodatage attendu : posé par construire(), pas par le test — on le
            // capture avant l'aller-retour pour pouvoir le comparer au retour.
            $horodatageAttendu = $auditLog->getDateAction()->format('Y-m-d H:i:s.v');

            $this->entityManager->persist($auditLog);
            $this->entityManager->flush();

            $id = $auditLog->getIdAudit();
            self::assertNotNull($id, 'Précondition : l\'entrée doit avoir reçu un identifiant au flush.');

            // clear() : sans cela, find() renverrait l'objet encore en mémoire et
            // le test ne prouverait rien de l'aller-retour en base.
            $this->entityManager->clear();

            $relu = $this->entityManager->getRepository(AuditLog::class)->find($id);
            self::assertInstanceOf(AuditLog::class, $relu, 'L\'entrée doit être relisible depuis la base.');

            // Question 1 — QUI ? (Utilisateur)
            self::assertSame('magasinier.test', $relu->getUtilisateur(), 'Question « qui ? » : Utilisateur doit être relu tel quel.');

            // Question 2 — QUOI ? (Action + Entite + IDEntite + NumDocument)
            self::assertSame('CREATION', $relu->getAction(), 'Question « quoi ? » : Action.');
            self::assertSame('BonLivraison', $relu->getEntite(), 'Question « quoi ? » : Entite.');
            self::assertSame('4242', $relu->getIdEntite(), 'Question « quoi ? » : IDEntite.');
            self::assertSame('BL-2026-000123', $relu->getNumDocument(), 'Question « quoi ? » : NumDocument.');

            // Question 3 — QUAND ? (DateAction, à la milliseconde)
            self::assertSame(
                $horodatageAttendu,
                $relu->getDateAction()->format('Y-m-d H:i:s.v'),
                'Question « quand ? » : DateAction doit revenir de la base à la milliseconde près.',
            );

            // Question 4 — OÙ ? (IDMagasin)
            self::assertSame('1', $relu->getIdMagasin(), 'Question « où ? » : IDMagasin.');

            // Question 5 — POURQUOI ? (Motif)
            self::assertSame('Création du bon de livraison — '.$marqueur, $relu->getMotif(), 'Question « pourquoi ? » : Motif.');

            // Question 6 — DEPUIS QUELLE MACHINE ? (SessionId ; l'IP n'est pas
            // collectée — décision validée, Matrice §6.)
            self::assertSame('sess-'.$marqueur, $relu->getSessionId(), 'Question « depuis quelle machine ? » : SessionId.');

            // Question 7 — ANCIENNES VALEURS ? (JSON)
            self::assertSame(
                ['statut' => 'BROUILLON', 'quantité' => 5],
                $relu->getAnciennesValeurs(),
                'Question « anciennes valeurs ? » : AnciennesValeurs doit revenir décodé à l\'identique (clés accentuées et types compris).',
            );

            // Question 8 — NOUVELLES VALEURS ? (JSON)
            self::assertSame(
                ['statut' => 'VALIDÉ', 'quantité' => 7],
                $relu->getNouvellesValeurs(),
                'Question « nouvelles valeurs ? » : NouvellesValeurs doit revenir décodé à l\'identique.',
            );

            // Hors des huit questions, mais non négociable : CLAUDE.md règle 7.
            self::assertSame('SYMFONY', $relu->getApplication(), 'Toute écriture Symfony doit être signée SYMFONY (cohabitation WinDev).');
        } finally {
            $this->connection->rollBack();
        }
    }

    /**
     * A-09 — un rollback ne laisse aucune entrée d'audit résiduelle.
     *
     * Le test prouve d'abord que la ligne existe RÉELLEMENT dans la transaction
     * (sans quoi un `flush()` silencieusement inopérant ferait passer le test
     * sans rien démontrer), puis prouve son absence après annulation par trois
     * chemins indépendants : l'ORM, le motif unique, et l'identifiant attribué.
     */
    public function testA09UnRollbackNeLaisseAucuneEntreeDAuditResiduelle(): void
    {
        $motif = 'Rollback — '.uniqid('A09-', true);

        $this->connection->beginTransaction();

        $auditLog = $this->auditTrail->construire(
            action: Action::CREATION,
            utilisateur: 'magasinier.test',
            application: 'SYMFONY',
            entite: 'BonLivraison',
            idEntite: '4243',
            motif: $motif,
        );

        $this->entityManager->persist($auditLog);
        $this->entityManager->flush();

        // L'identifiant est attribué par l'AUTO_INCREMENT MySQL dès l'INSERT,
        // donc AVANT le commit : on peut le capturer ici et le réutiliser après
        // annulation pour vérifier qu'il ne désigne rien.
        $id = $auditLog->getIdAudit();
        self::assertNotNull($id, 'Précondition : l\'INSERT doit avoir eu lieu (identifiant attribué) avant le rollback.');

        self::assertSame(
            1,
            (int) $this->connection->fetchOne('SELECT COUNT(*) FROM AuditLog WHERE Motif = ?', [$motif]),
            'Précondition : la ligne doit exister DANS la transaction — sinon le test ne prouverait rien de l\'annulation.',
        );

        $this->connection->rollBack();

        $this->entityManager->clear();

        self::assertNull(
            $this->entityManager->getRepository(AuditLog::class)->find($id),
            'A-09 : après rollback, l\'entrée d\'audit ne doit plus être relisible par son identifiant.',
        );

        self::assertSame(
            0,
            (int) $this->connection->fetchOne('SELECT COUNT(*) FROM AuditLog WHERE Motif = ?', [$motif]),
            'A-09 : aucune ligne portant le motif de ce test ne doit subsister après rollback.',
        );

        self::assertSame(
            0,
            (int) $this->connection->fetchOne('SELECT COUNT(*) FROM AuditLog WHERE IDAudit = ?', [$id]),
            'A-09 : l\'identifiant consommé par l\'AUTO_INCREMENT ne doit désigner aucune ligne après rollback.',
        );
    }
}
