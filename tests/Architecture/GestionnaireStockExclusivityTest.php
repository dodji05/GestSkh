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

    public function testAr03SeulGestionnaireStockEtSonDelegueEcriventQuantiteEnStock(): void
    {
        $gestionnaireStock = realpath(self::GESTIONNAIRE_STOCK);
        $stockRepository = realpath(self::STOCK_REPOSITORY);

        self::assertNotFalse($gestionnaireStock, 'Pré-requis : GestionnaireStock.php doit exister.');
        self::assertNotFalse($stockRepository, 'Pré-requis : StockRepository.php doit exister.');

        $fichiersAutorises = [$gestionnaireStock, $stockRepository];

        $fichiers = $this->phpFilesIn(__DIR__.'/../../src');
        self::assertNotEmpty($fichiers, 'Aucun fichier scanné dans src/ — le test ne prouve rien.');

        $violations = [];

        foreach ($fichiers as $fichier) {
            if (\in_array(realpath($fichier), $fichiersAutorises, true)) {
                continue;
            }

            if (str_contains($this->codeSansCommentaires($fichier), '->setQuantiteEnStock(')) {
                $violations[] = $fichier;
            }
        }

        self::assertSame(
            [],
            $violations,
            'AR-03 (CLAUDE.md règle 4) : seuls GestionnaireStock et son délégué StockRepository '
            .'peuvent écrire Stock::QuantiteEnStock. Appel direct détecté dans : '.implode(', ', $violations),
        );
    }

    public function testAr03SeulGestionnaireStockConstruitDesMouvementStock(): void
    {
        $gestionnaireStock = realpath(self::GESTIONNAIRE_STOCK);
        self::assertNotFalse($gestionnaireStock, 'Pré-requis : GestionnaireStock.php doit exister.');

        $fichiers = $this->phpFilesIn(__DIR__.'/../../src');
        self::assertNotEmpty($fichiers, 'Aucun fichier scanné dans src/ — le test ne prouve rien.');

        $violations = [];

        foreach ($fichiers as $fichier) {
            if (realpath($fichier) === $gestionnaireStock) {
                continue;
            }

            if (str_contains($this->codeSansCommentaires($fichier), 'new MouvementStock(')) {
                $violations[] = $fichier;
            }
        }

        self::assertSame(
            [],
            $violations,
            'AR-03 (CLAUDE.md règle 4) : seul GestionnaireStock peut construire un MouvementStock. '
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
