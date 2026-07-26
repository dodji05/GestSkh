<?php

declare(strict_types=1);

namespace App\Tests\Architecture;

use App\Infrastructure\Audit\Action;
use App\Infrastructure\Audit\AuditTrail;
use Doctrine\DBAL\Exception as DbalException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A-05 / A-06 (docs/Lot3/12_Plan_de_Tests.md) : la connexion applicative par
 * défaut (`skh_app`, cf. .env.test.local — créée par la Tâche 1 de M7) ne
 * dispose que de SELECT/INSERT sur AuditLog et MouvementStock, au niveau des
 * GRANTs MySQL réels — pas d'une vérification applicative. On le prouve en
 * tentant réellement l'UPDATE/DELETE via la connexion Doctrine du kernel de
 * test (donc avec les identifiants `skh_app` réellement utilisés par
 * l'application) et en vérifiant que MySQL refuse (erreur 1142 « command
 * denied »), pas seulement qu'une exception quelconque a été levée.
 *
 * RG-AUD-07 : AuditTrail::construire() ne doit jamais journaliser un mot de
 * passe, même hashé — vérifié ici en prouvant que le filtre est sélectif
 * (retire exactement `password`/`motDePasse`, conserve le reste).
 */
final class AuditImmutabilityTest extends KernelTestCase
{
    public function testA05UpdateOnAuditLogIsDeniedByMysqlGrants(): void
    {
        self::bootKernel();
        $connection = self::getContainer()->get('doctrine')->getConnection();

        try {
            $connection->executeStatement("UPDATE AuditLog SET Motif = 'test' WHERE IDAudit = 1");
            self::fail('A-05 : la connexion applicative (skh_app) a pu exécuter un UPDATE sur AuditLog — les GRANTs MySQL ne protègent plus l\'immuabilité.');
        } catch (DbalException $exception) {
            self::assertStringContainsStringIgnoringCase(
                'command denied',
                $exception->getMessage(),
                'A-05 : l\'exception doit provenir d\'un refus de privilège MySQL (1142 « command denied »), pas d\'une autre cause (ex. erreur de syntaxe).',
            );
        }
    }

    public function testA06DeleteOnMouvementStockIsDeniedByMysqlGrants(): void
    {
        self::bootKernel();
        $connection = self::getContainer()->get('doctrine')->getConnection();

        try {
            $connection->executeStatement('DELETE FROM MouvementStock WHERE IDMouvement = 1');
            self::fail('A-06 : la connexion applicative (skh_app) a pu exécuter un DELETE sur MouvementStock — les GRANTs MySQL ne protègent plus l\'immuabilité.');
        } catch (DbalException $exception) {
            self::assertStringContainsStringIgnoringCase(
                'command denied',
                $exception->getMessage(),
                'A-06 : l\'exception doit provenir d\'un refus de privilège MySQL (1142 « command denied »), pas d\'une autre cause (ex. erreur de syntaxe).',
            );
        }
    }

    public function testRgAud07PasswordFieldsAreNeverLoggedButOtherFieldsSurvive(): void
    {
        $auditTrail = new AuditTrail();

        $auditLog = $auditTrail->construire(
            action: Action::MODIFICATION,
            utilisateur: 'testeur',
            application: 'SYMFONY',
            anciennesValeurs: [
                'password' => 'ancien-hash-1',
                'motDePasse' => 'ancien-hash-2',
                'email' => 'avant@example.com',
            ],
            nouvellesValeurs: [
                'password' => 'nouveau-hash-1',
                'motDePasse' => 'nouveau-hash-2',
                'nom' => 'Dupont',
            ],
        );

        $anciennesValeurs = $auditLog->getAnciennesValeurs();
        $nouvellesValeurs = $auditLog->getNouvellesValeurs();

        self::assertArrayNotHasKey('password', $anciennesValeurs, 'RG-AUD-07 : "password" ne doit jamais survivre dans anciennesValeurs.');
        self::assertArrayNotHasKey('motDePasse', $anciennesValeurs, 'RG-AUD-07 : "motDePasse" ne doit jamais survivre dans anciennesValeurs.');
        self::assertArrayNotHasKey('password', $nouvellesValeurs, 'RG-AUD-07 : "password" ne doit jamais survivre dans nouvellesValeurs.');
        self::assertArrayNotHasKey('motDePasse', $nouvellesValeurs, 'RG-AUD-07 : "motDePasse" ne doit jamais survivre dans nouvellesValeurs.');

        self::assertArrayHasKey('email', $anciennesValeurs, 'RG-AUD-07 : le filtre ne doit retirer que les clés sensibles, pas vider tout le tableau — "email" doit survivre.');
        self::assertSame('avant@example.com', $anciennesValeurs['email']);

        self::assertArrayHasKey('nom', $nouvellesValeurs, 'RG-AUD-07 : le filtre ne doit retirer que les clés sensibles, pas vider tout le tableau — "nom" doit survivre.');
        self::assertSame('Dupont', $nouvellesValeurs['nom']);
    }
}
