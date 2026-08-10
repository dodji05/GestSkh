<?php

declare(strict_types=1);

namespace App\Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * AR-03 (CLAUDE.md règle 4) : GestionnaireStock est le SEUL composant
 * autorisé à écrire dans Stock et MouvementStock. Aucune exception, y
 * compris pour les commandes console.
 *
 * StockRepository::trouverOuCreerEtVerrouillerPourProduit() est son unique
 * délégué pour le verrouillage/la création de la ligne Stock — c'est donc le
 * seul autre fichier autorisé à appeler ->setQuantiteEnStock(). Aucun fichier
 * ne doit construire directement un MouvementStock en dehors de
 * GestionnaireStock.
 *
 * TROISIÈME VOLET — L'ORM N'EST PAS LE SEUL CHEMIN. Les deux premiers contrôles
 * ne voient que les écritures passant par les entités. Un `executeStatement()`,
 * un QueryBuilder `->update(Stock::class)` ou un INSERT brut contourneraient
 * l'un comme l'autre, et avec eux le verrou pessimiste, la chaîne
 * StockAvant/StockAprès et la piste d'audit. Le risque n'est pas théorique pour
 * `Stock` : contrairement à MouvementStock et AuditLog, dont l'immuabilité est
 * garantie au niveau MySQL (GRANTs de `skh_app`, cf. bin/provision-skh-app-user.sh
 * et config/packages/doctrine.yaml), `skh_app` DÉTIENT le droit UPDATE sur
 * Stock. Pour cette table, ce test est la seule barrière qui existe.
 *
 * PÉRIMÈTRE — src/ ET tests/. « Aucune exception » vaut aussi pour le code de
 * test : un fixture qui amorcerait un stock par un UPDATE direct produirait des
 * chaînes de mouvements incohérentes en base (MouvementStock est immuable :
 * définitivement). Les rares fichiers de test qui ont un besoin LÉGITIME de SQL
 * brut sur ces tables sont autorisés un par un, chemin par chemin, avec le
 * motif — jamais par une exclusion en bloc de tests/.
 *
 * Même technique que RG-AUD-02 (tests/Architecture/AuditImmutabilityTest.php) :
 * balayage des sources hors commentaires/docblocks via token_get_all(), pour
 * qu'une mention légitime de ces motifs dans une explication en prose (par
 * exemple dans les docblocks de GestionnaireStock lui-même) ne produise pas
 * un faux positif.
 */
final class GestionnaireStockExclusivityTest extends TestCase
{
    private const GESTIONNAIRE_STOCK = __DIR__.'/../../src/Domain/Service/GestionnaireStock.php';
    private const STOCK_REPOSITORY = __DIR__.'/../../src/Infrastructure/Repository/StockRepository.php';

    /**
     * Ce fichier ÉNONCE les motifs interdits : il les contient donc tous, en
     * clair, par construction. Il ne peut pas être son propre contre-exemple —
     * et il n'ouvre aucune connexion à la base.
     */
    private const CE_FICHIER = __FILE__;

    /**
     * IS-11 injecte une incohérence (StockAprès ou Quantité d'un mouvement,
     * QtéEnStock d'une ligne Stock) pour vérifier que ControleurCoherenceStock
     * la détecte — corruption « côté WinDev » simulée. Cette
     * corruption ne peut pas être produite par le chemin applicatif — c'est tout
     * son intérêt — et passe donc par une connexion root, dans une transaction
     * systématiquement annulée.
     */
    private const TEST_COHERENCE = __DIR__.'/../Integration/ControleurCoherenceStockTest.php';

    /**
     * A-05 vérifie que les GRANTs MySQL REFUSENT l'UPDATE/DELETE sur
     * MouvementStock et AuditLog : les instructions qu'il contient sont là pour
     * échouer, et le test échoue si elles réussissent.
     */
    private const TEST_IMMUTABILITE = __DIR__.'/../Architecture/AuditImmutabilityTest.php';

    /**
     * Tâche 6 (M8) — teste `EtatStockController::rapportCoherence()` via
     * HTTP réel : une anomalie SOLDE_DIVERGENT doit être RÉELLEMENT présente
     * en base pour que l'écran ait quelque chose à afficher (même motif que
     * TEST_COHERENCE ci-dessus, réduit au seul UPDATE Stock.QtéEnStock — le
     * seul des quatre types d'anomalie qui ne nécessite pas de connexion
     * root, `skh_app` ayant des grants complets sur `Stock`, contrairement à
     * `MouvementStock`). Corruption faite via la connexion applicative,
     * dans la transaction de test annulée en `tearDown()` — aucun résidu
     * possible.
     */
    private const TEST_ETAT_STOCK = __DIR__.'/../Integration/EtatStockControllerTest.php';

    /**
     * DML brut visant Stock ou MouvementStock, backticks tolérés
     * (`UPDATE `Stock``), casse et saut de ligne entre le verbe et la table
     * tolérés (`/i`, `\s+`). Un lint, pas un analyseur : il attrape la forme
     * qu'un développeur écrit réellement, et c'est suffisant pour qu'aucune
     * écriture brute ne passe par inadvertance.
     */
    private const MOTIF_DML = '/\b(?:UPDATE|INSERT\s+INTO|DELETE\s+FROM)\s+`?(?:MouvementStock|Stock)`?\b/i';

    /**
     * DQL/QueryBuilder ->update(Entity::class) : un UPDATE de masse qui ne
     * passe JAMAIS par ->setQuantiteEnStock() ni par `new MouvementStock(` —
     * invisible aux deux premiers volets, et tout aussi invisible au motif SQL
     * ci-dessus puisqu'aucune chaîne « UPDATE Stock » n'apparaît dans le code
     * source : Doctrine compile le SQL au moment de l'exécution.
     */
    private const MOTIF_UPDATE_QUERYBUILDER = '/->update\s*\(\s*(?:\\\\?App\\\\Domain\\\\Entity\\\\)?'
        .'(?:MouvementStock|Stock)::class/';

    public function testAr03SeulGestionnaireStockEtSonDelegueEcriventQuantiteEnStock(): void
    {
        $fichiersAutorises = $this->cheminsReels(
            self::GESTIONNAIRE_STOCK,
            self::STOCK_REPOSITORY,
            self::CE_FICHIER,
        );

        $violations = $this->fichiersContenant(
            $fichiersAutorises,
            static fn (string $code): bool => str_contains($code, '->setQuantiteEnStock('),
        );

        self::assertSame(
            [],
            $violations,
            'AR-03 (CLAUDE.md règle 4) : seuls GestionnaireStock et son délégué StockRepository '
            .'peuvent écrire Stock::QuantiteEnStock. Appel direct détecté dans : '.implode(', ', $violations),
        );
    }

    public function testAr03SeulGestionnaireStockConstruitDesMouvementStock(): void
    {
        $fichiersAutorises = $this->cheminsReels(self::GESTIONNAIRE_STOCK, self::CE_FICHIER);

        $violations = $this->fichiersContenant(
            $fichiersAutorises,
            static fn (string $code): bool => str_contains($code, 'new MouvementStock('),
        );

        self::assertSame(
            [],
            $violations,
            'AR-03 (CLAUDE.md règle 4) : seul GestionnaireStock peut construire un MouvementStock. '
            .'Construction directe détectée dans : '.implode(', ', $violations),
        );
    }

    /**
     * Le volet « en dessous de l'ORM » : aucune écriture SQL brute sur Stock ni
     * sur MouvementStock, où que ce soit, hors des fichiers autorisés nommément.
     */
    public function testAr03AucuneEcritureBruteEnDehorsDesFichiersAutorises(): void
    {
        $fichiersAutorises = $this->cheminsReels(
            self::GESTIONNAIRE_STOCK,
            self::STOCK_REPOSITORY,
            self::CE_FICHIER,
            self::TEST_COHERENCE,
            self::TEST_IMMUTABILITE,
            self::TEST_ETAT_STOCK,
        );

        $violations = $this->fichiersContenant(
            $fichiersAutorises,
            static fn (string $code): bool => preg_match(self::MOTIF_DML, $code) === 1
                || preg_match(self::MOTIF_UPDATE_QUERYBUILDER, $code) === 1,
        );

        self::assertSame(
            [],
            $violations,
            'AR-03 (CLAUDE.md règle 4) : écriture SQL brute (ou DQL de masse) sur Stock ou MouvementStock '
            .'détectée dans : '.implode(', ', $violations).'. Le stock ne s\'écrit que par GestionnaireStock — '
            .'un UPDATE direct contourne le verrou pessimiste, la chaîne StockAvant/StockAprès et la piste '
            .'d\'audit. Rappel : `skh_app` détient bien le droit UPDATE sur Stock, la base ne s\'y opposera pas.',
        );
    }

    /**
     * Balaie src/ et tests/, et rend les fichiers — hors autorisés — dont le
     * code (commentaires retirés) satisfait le prédicat.
     *
     * @param list<string> $fichiersAutorises chemins réels
     * @param callable(string): bool $estUneViolation
     *
     * @return list<string>
     */
    private function fichiersContenant(array $fichiersAutorises, callable $estUneViolation): array
    {
        $fichiers = [
            ...$this->phpFilesIn(__DIR__.'/../../src'),
            ...$this->phpFilesIn(__DIR__.'/../../tests'),
        ];

        self::assertNotEmpty($fichiers, 'Aucun fichier scanné dans src/ ni tests/ — le test ne prouve rien.');

        $violations = [];

        foreach ($fichiers as $fichier) {
            if (\in_array(realpath($fichier), $fichiersAutorises, true)) {
                continue;
            }

            if ($estUneViolation($this->codeSansCommentaires($fichier))) {
                $violations[] = $fichier;
            }
        }

        return $violations;
    }

    /**
     * Chemins réels des fichiers autorisés. L'existence de chacun est vérifiée :
     * un fichier renommé sans mise à jour de cette liste transformerait
     * silencieusement une autorisation en balayage — ou, pire, l'inverse.
     *
     * @return list<string>
     */
    private function cheminsReels(string ...$chemins): array
    {
        $reels = [];

        foreach ($chemins as $chemin) {
            $reel = realpath($chemin);
            self::assertNotFalse($reel, sprintf('Pré-requis : %s doit exister.', $chemin));
            $reels[] = $reel;
        }

        return $reels;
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
