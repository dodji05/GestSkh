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
 * passe, même hashé — vérifié ici en prouvant que le filtre est à la fois
 * large (insensible à la casse, récursif) et sélectif (conserve tout le reste).
 *
 * RG-AUD-02 : ce filtre ne vaut que si AuditTrail est le SEUL constructeur
 * d'entrées d'audit — vérifié par balayage des sources.
 *
 * Deux invariants du module, jusqu'ici portés par de simples commentaires, sont
 * désormais tenus par des tests : MouvementStock/AuditLog n'implémentent jamais
 * Audited, et aucun `new AuditLog(...)` n'existe hors de AuditTrail.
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

    /**
     * RG-AUD-07, deuxième volet : le filtre doit être insensible à la casse et
     * RÉCURSIF.
     *
     * L'ancienne version comparait par égalité stricte sur une liste fermée
     * (`password`, `motDePasse`, `MotDePasse`) et ne regardait que le premier
     * niveau du tableau. Deux fuites en découlaient, toutes deux couvertes ici :
     *
     *   * un nom de champ voisin mais non listé — `plainPassword`,
     *     `passwordHash`, `NewPassword`, `ancienMotDePasse` — passait tel quel ;
     *   * un secret imbriqué (`['identifiants' => ['password' => '…']]`, forme
     *     naturelle dès qu'une entité est sérialisée en profondeur) n'était
     *     jamais examiné.
     *
     * Les valeurs sont uniques et recherchées dans le JSON complet de l'entrée :
     * une fuite par un chemin non anticipé serait vue malgré tout.
     */
    public function testRgAud07LeFiltreEstInsensibleALaCasseEtRecursif(): void
    {
        $auditTrail = new AuditTrail();

        $auditLog = $auditTrail->construire(
            action: Action::MODIFICATION,
            utilisateur: 'testeur',
            application: 'SYMFONY',
            nouvellesValeurs: [
                // Variantes de nom, jamais couvertes par la liste fermée.
                'plainPassword' => 'secret-plain-01',
                'passwordHash' => 'secret-hash-02',
                'NewPassword' => 'secret-new-03',
                'PASSWORD' => 'secret-majuscules-04',
                'ancienMotDePasse' => 'secret-ancien-05',
                'MOTDEPASSE' => 'secret-majuscules-06',

                // Imbrication : le filtre doit descendre.
                'identifiants' => [
                    'password' => 'secret-imbrique-07',
                    'login' => 'jdupont',
                    'profond' => [
                        'motDePasse' => 'secret-profond-08',
                        'magasin' => 'MAG1',
                    ],
                ],

                // Doit survivre intégralement.
                'nom' => 'Dupont',
                'email' => 'jdupont@example.com',
            ],
        );

        $nouvellesValeurs = $auditLog->getNouvellesValeurs();

        foreach (['plainPassword', 'passwordHash', 'NewPassword', 'PASSWORD', 'ancienMotDePasse', 'MOTDEPASSE'] as $clé) {
            self::assertArrayNotHasKey(
                $clé,
                $nouvellesValeurs,
                \sprintf('RG-AUD-07 : la clé "%s" contient un fragment sensible et ne doit pas survivre, quelle que soit sa casse.', $clé),
            );
        }

        // Imbrication : la branche est conservée, seuls les secrets en sont retirés.
        self::assertArrayHasKey('identifiants', $nouvellesValeurs, 'RG-AUD-07 : le filtre ne doit pas supprimer la branche entière, seulement les clés sensibles qu\'elle contient.');
        self::assertArrayNotHasKey('password', $nouvellesValeurs['identifiants'], 'RG-AUD-07 : un mot de passe imbriqué doit être retiré — l\'ancien filtre ne descendait pas.');
        self::assertSame('jdupont', $nouvellesValeurs['identifiants']['login'], 'RG-AUD-07 : les champs anodins imbriqués doivent survivre.');
        self::assertArrayNotHasKey('motDePasse', $nouvellesValeurs['identifiants']['profond'], 'RG-AUD-07 : la récursion doit atteindre tous les niveaux, pas seulement le deuxième.');
        self::assertSame('MAG1', $nouvellesValeurs['identifiants']['profond']['magasin'], 'RG-AUD-07 : les champs anodins profonds doivent survivre.');

        // Non-régression : le filtre reste sélectif.
        self::assertSame('Dupont', $nouvellesValeurs['nom']);
        self::assertSame('jdupont@example.com', $nouvellesValeurs['email']);

        // Balayage final : aucune des valeurs secrètes ne doit subsister, où que ce soit.
        $contenuIntegral = json_encode($nouvellesValeurs, \JSON_THROW_ON_ERROR);

        for ($i = 1; $i <= 8; ++$i) {
            self::assertStringNotContainsString(
                \sprintf('-0%d', $i),
                $contenuIntegral,
                \sprintf('RG-AUD-07 : la valeur secrète n°%d subsiste dans la piste d\'audit par un chemin non anticipé.', $i),
            );
        }
    }

    /**
     * Les deux tables immuables ne doivent JAMAIS entrer dans le filet de
     * sécurité de l'étage 2 (AuditableEntityListener::onFlush).
     *
     * Auditer l'audit n'a aucun sens — et surtout, cela menacerait
     * l'immuabilité : chaque écriture d'AuditLog en engendrerait une autre,
     * récursivement. L'invariant n'était jusqu'ici porté que par un commentaire
     * de l'interface Audited ; il est désormais vérifié.
     */
    public function testLesEntitesImmuablesNimplemententJamaisAudited(): void
    {
        foreach (['MouvementStock', 'AuditLog'] as $classeCourte) {
            $classe = 'App\\Domain\\Entity\\'.$classeCourte;

            self::assertTrue(class_exists($classe), \sprintf('Pré-requis : la classe %s doit exister — sans quoi le test ne prouve rien.', $classe));

            self::assertNotContains(
                'App\\Domain\\Entity\\Audited',
                class_implements($classe),
                \sprintf(
                    '%s ne doit JAMAIS implémenter Audited : auditer la piste d\'audit elle-même est absurde et menace son immuabilité (CLAUDE.md règle 6).',
                    $classeCourte,
                ),
            );
        }
    }

    /**
     * RG-AUD-02 — AuditTrail::construire() est le point d'entrée UNIQUE de
     * construction d'une entrée d'audit.
     *
     * C'est ce qui rend le filtre de rédaction des mots de passe (RG-AUD-07)
     * infranchissable : un `new AuditLog(...)` posé ailleurs le contournerait
     * intégralement, en silence, sans qu'aucun autre test ne s'en aperçoive.
     *
     * Le balayage ignore commentaires et docblocks : plusieurs fichiers citent
     * légitimement la forme « new AuditLog(...) » dans leur documentation pour
     * rappeler l'interdiction. Les compter comme des violations rendrait le
     * test faux, et la tentation serait alors de les exclure un par un — ce qui
     * finirait par vider la garde de son sens. On compare donc le code réel,
     * tokens à l'appui.
     */
    public function testAucuneConstructionDirecteDAuditLogHorsDeAuditTrail(): void
    {
        $auditTrail = realpath(__DIR__.'/../../src/Infrastructure/Audit/AuditTrail.php');
        self::assertNotFalse($auditTrail, 'Pré-requis : AuditTrail.php doit exister.');

        $fichiers = $this->phpFilesIn(__DIR__.'/../../src');
        self::assertNotEmpty($fichiers, 'Aucun fichier scanné dans src/ — le test ne prouve rien.');

        $violations = [];

        foreach ($fichiers as $fichier) {
            if (realpath($fichier) === $auditTrail) {
                continue;
            }

            if (str_contains($this->codeSansCommentaires($fichier), 'new AuditLog(')) {
                $violations[] = $fichier;
            }
        }

        self::assertSame(
            [],
            $violations,
            "RG-AUD-02 : toute entrée d'audit doit être construite par AuditTrail::construire(), "
            ."seul endroit où le filtre de rédaction des mots de passe s'applique. "
            .'Construction directe détectée dans : '.implode(', ', $violations),
        );
    }

    /**
     * Source du fichier, débarrassée des commentaires et docblocks.
     *
     * Les chaînes de caractères sont conservées : une construction dissimulée
     * dans du code généré à la volée resterait visible.
     */
    private function codeSansCommentaires(string $fichier): string
    {
        $code = '';

        foreach (token_get_all(file_get_contents($fichier)) as $token) {
            if (\is_array($token)) {
                if ($token[0] === \T_COMMENT || $token[0] === \T_DOC_COMMENT) {
                    continue;
                }

                $code .= $token[1];

                continue;
            }

            $code .= $token;
        }

        return $code;
    }

    /**
     * Parcours RÉCURSIF : les modules à venir créeront des sous-répertoires, et
     * un itérateur simple cesserait de les couvrir en silence.
     *
     * @return list<string>
     */
    private function phpFilesIn(string $repertoire): array
    {
        if (!is_dir($repertoire)) {
            return [];
        }

        $fichiers = [];
        $iterateur = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($repertoire, \FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterateur as $fileInfo) {
            if ($fileInfo->isFile() && $fileInfo->getExtension() === 'php') {
                $fichiers[] = $fileInfo->getPathname();
            }
        }

        sort($fichiers);

        return $fichiers;
    }
}
