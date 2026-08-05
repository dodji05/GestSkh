<?php

declare(strict_types=1);

namespace App\Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * UC-M1-02 (CLAUDE.md règle 7 + brief Tâche 7) : `Login` (authentification
 * legacy) est en lecture seule hors migration. Seul `MigrerComptesLoginCommand`
 * peut appeler les quatre setters suivants :
 *
 * - `setMotDePasse(`  (neutralisation par NULL à la migration)
 * - `setCompteActif(`
 * - `setAdministrateur(`
 * - `setRole(`
 *
 * `setDerniereConnexion(`, `setUtilisateur(`, `setNumAgent(`, `setCodeAgent(`
 * ne sont pas interdits (aucune écriture prévue nulle part, mais pas un axiome
 * métier comme pour MouvementStock — inutile de sur-contraindre au-delà de
 * ce que UC-M1-02 exige réellement).
 *
 * Même technique que AR-03 (tests/Architecture/GestionnaireStockExclusivityTest.php) :
 * balayage des sources hors commentaires/docblocks via token_get_all(), pour
 * qu'une mention légitime de ces motifs dans une explication en prose (par
 * exemple dans les docblocks de Login) ne produise pas un faux positif.
 *
 * PÉRIMÈTRE — src/ ET tests/. Aucun fichier ne doit appeler ces quatre setters
 * hors MigrerComptesLoginCommand. Les tests d'intégration qui auraient un
 * besoin LÉGITIME de modifier Login de manière directe n'existent pas à ce
 * stade (Login est legacy, immuable en production) ; une exception future
 * serait autorisée un par un, chemin par chemin, avec le motif.
 *
 * Exception (Tâche 11, M1) : `tests/Integration/MigrerComptesLoginCommandTest.php`
 * appelle les quatre setters dans `creerLoginJetable()`, pour construire des
 * comptes `Login` ACTIFS jetables (`CompteActif = true`) — aucune fixture de
 * ce type n'existe en base (les 4 comptes réels y sont tous `CompteActif = 0`)
 * et la commande testée exige précisément un compte actif, avec un `Role` et
 * un `Administrateur` déterminés, pour exercer son flux interactif. C'est la
 * première (et jusqu'ici seule) écriture directe légitime hors de la
 * commande elle-même — exactement le cas anticipé par le paragraphe
 * ci-dessus.
 */
final class LoginExclusivityTest extends TestCase
{
    private const MIGRER_COMPTES_COMMAND = __DIR__.'/../../src/Command/MigrerComptesLoginCommand.php';

    private const MIGRER_COMPTES_COMMAND_TEST = __DIR__.'/../../tests/Integration/MigrerComptesLoginCommandTest.php';

    /**
     * Ce fichier ÉNONCE les motifs interdits : il les contient donc tous, en
     * clair, par construction. Il ne peut pas être son propre contre-exemple —
     * et il n'ouvre aucune connexion à la base.
     */
    private const CE_FICHIER = __FILE__;

    /**
     * Setters de Login qui ne doivent être appelés que dans
     * MigrerComptesLoginCommand (UC-M1-02).
     *
     * @var list<string>
     */
    private const SETTERS_INTERDITS = [
        '->setMotDePasse(',
        '->setCompteActif(',
        '->setAdministrateur(',
        '->setRole(',
    ];

    public function testUcM102SeulMigrerComptesLoginCommandModifieLogin(): void
    {
        $fichiersAutorises = $this->cheminsReels(
            self::MIGRER_COMPTES_COMMAND,
            self::MIGRER_COMPTES_COMMAND_TEST,
            self::CE_FICHIER,
        );

        foreach (self::SETTERS_INTERDITS as $setter) {
            $violations = $this->fichiersContenant(
                $fichiersAutorises,
                static fn (string $code): bool => str_contains($code, $setter),
            );

            self::assertSame(
                [],
                $violations,
                sprintf(
                    'UC-M1-02 (brief Tâche 7) : seul MigrerComptesLoginCommand peut appeler %s sur Login. '
                    .'Appel direct détecté dans : %s',
                    $setter,
                    implode(', ', $violations),
                ),
            );
        }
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
