<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Service\DemandeMouvement;
use App\Domain\Service\GestionnaireStock;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * C-01 à C-03 (docs/Lot3/12_Plan_de_Tests.md §2) — le verrouillage pessimiste de
 * GestionnaireStock éprouvé sous concurrence RÉELLE.
 *
 * POURQUOI DE VRAIS SOUS-PROCESSUS. Un test mono-processus, même muni de
 * plusieurs connexions Doctrine, ne prouverait rien ici : PHP étant synchrone,
 * la « deuxième » transaction n'existerait qu'une fois la première rendue à
 * l'appelant. Le seul moyen d'avoir deux transactions VRAIMENT simultanées en
 * course sur la même ligne verrouillée est de lancer deux interpréteurs PHP
 * distincts, chacun avec sa connexion MySQL. D'où la commande
 * app:test-support:enregistrer-mouvement (tâche 5), qui n'existe que pour cela.
 *
 * BARRIÈRE DE DÉPART. Le démarrage du noyau Symfony (~0,6 s) écrase de deux
 * ordres de grandeur le travail en base (~10 ms). Deux process lancés coup sur
 * coup se recouvriraient donc rarement : le premier aurait souvent validé sa
 * transaction avant même que le second ait fini de démarrer, et le test serait
 * vert sans avoir jamais mis quoi que ce soit en concurrence. Les deux process
 * reçoivent donc le MÊME instant de départ (--demarrer-a) : ils démarrent,
 * ouvrent leur connexion, puis attendent cet instant pour ouvrir leur
 * transaction. Chaque process publie ensuite sa fenêtre de transaction
 * (« FENETRE début fin ») et CHAQUE scénario vérifie que les deux fenêtres se
 * RECOUVRENT — c'est la preuve, mesurée et non supposée, que la concurrence a
 * réellement eu lieu, et que le verrou a donc bien fait son office.
 *
 * RÉSIDU EN BASE, ASSUMÉ. Contrairement à tous les autres tests du projet, ce
 * fichier ne peut pas s'exécuter dans une transaction annulée : les
 * sous-processus valident POUR DE VRAI, leurs transactions échappant par nature
 * au test. Les mouvements et entrées d'audit créés ici restent donc en base,
 * exactement comme ceux de n'importe quel usage légitime de GestionnaireStock
 * (et de toute façon irréversibles : MouvementStock et AuditLog sont immuables,
 * CLAUDE.md règle 6). Pour que le résidu reste borné et que le fichier soit
 * rejouable à l'infini, les scénarios travaillent sur des produits DÉDIÉS,
 * réutilisés d'une exécution à l'autre (référence stable, créés au premier
 * passage) et ramenés à leur stock de départ par un vrai mouvement avant chaque
 * scénario : Produit et Stock ne grossissent pas, seuls MouvementStock et
 * AuditLog s'allongent.
 *
 * CONSÉQUENCE EN CASCADE, À CONNAÎTRE AVANT DE DÉBOGUER AILLEURS. Les quatre
 * produits de ce fichier sont RÉELS, PERMANENTS et PARTAGÉS entre exécutions :
 * ils portent les références TEST-CONC-C01, TEST-CONC-C02, TEST-CONC-C03A et
 * TEST-CONC-C03B. Tant que le code de production est correct, ils laissent une
 * chaîne de mouvements cohérente. Mais si une régression fait échouer C-01, C-02
 * ou C-03 — ou si une exécution est interrompue en cours de route — la chaîne de
 * ces produits peut rester DÉFINITIVEMENT rompue (MouvementStock est immuable :
 * rien ne peut la réparer après coup).
 *
 * Or ControleurCoherenceStock::verifier() balaie TOUS les produits de la base.
 * Un tel résidu fait donc échouer, EN PLUS, le test IS-10 de
 * ControleurCoherenceStockTest — qui exige que verifier() ne signale rien.
 * Cet échec-là n'est pas un défaut du contrôleur de cohérence : c'est le
 * symptôme, à distance, de l'échec constaté ici. Le premier à corriger est
 * celui de ce fichier ; IS-10 redeviendra vert une fois les lignes des quatre
 * produits TEST-CONC-* supprimées (MouvementStock, AuditLog, Stock, Produit,
 * via une connexion root — `skh_app` n'a ni UPDATE ni DELETE sur
 * MouvementStock) et une exécution saine rejouée.
 *
 * Groupe `concurrence-reelle` (voir phpunit.dist.xml) : même patron que
 * `SupprimerCommandeConcurrenceTest` — timing entre sous-processus calibré
 * sur un matériel prévisible, exclu de la CI (runner partagé, ordonnancement
 * trop irrégulier), exécuté par défaut en local/avant merge.
 */
#[\PHPUnit\Framework\Attributes\Group('concurrence-reelle')]
final class GestionnaireStockConcurrenceTest extends KernelTestCase
{
    private const APPLICATION = 'SYMFONY';
    private const TYPE_DOCUMENT = 'TEST_CONCURRENCE';

    /** Magasin de rattachement des produits dédiés (celui des autres tests d'intégration). */
    private const MAGASIN = '2';

    /**
     * Délai laissé aux deux process pour démarrer avant l'instant de départ
     * commun. Généreux au regard du démarrage mesuré (~0,6 s à chaud) : un
     * délai trop court ne rendrait pas le test faux, il le rendrait inutile
     * (les process ne se recouvriraient plus), ce que l'assertion de
     * recouvrement transformerait en échec.
     */
    private const DELAI_BARRIERE = 2.5;

    /** Au-delà, le process est réputé bloqué (interblocage, verrou non relâché…). */
    private const TIMEOUT_PROCESS = 20.0;

    /**
     * Durée maximale admise pour une transaction. Sert de garde-fou C-03 :
     * innodb_lock_wait_timeout vaut 50 s par défaut, un blocage sur verrou se
     * verrait donc bien au-delà de cette borne.
     */
    private const DUREE_MAX_TRANSACTION = 5.0;

    /** Nombre de passes croisées de C-03 (voir le commentaire du test). */
    private const PASSES_C03 = 4;

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private GestionnaireStock $gestionnaireStock;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->gestionnaireStock = self::getContainer()->get(GestionnaireStock::class);

        // Préchauffage du conteneur applicatif AVANT toute barrière : si le
        // premier sous-processus devait reconstruire le cache, il partirait avec
        // plusieurs secondes de retard sur l'autre et le recouvrement serait
        // manqué — pour une raison sans aucun rapport avec la concurrence.
        $prechauffage = $this->processConsole(['list', '--raw']);
        $prechauffage->setTimeout(120.0);
        $prechauffage->run();

        self::assertTrue(
            $prechauffage->isSuccessful(),
            "Précondition : bin/console doit être exécutable depuis le test.\n".$prechauffage->getErrorOutput(),
        );
    }

    // -----------------------------------------------------------------------
    // C-01 — deux livraisons simultanées, stock suffisant pour les deux
    // -----------------------------------------------------------------------

    /**
     * C-01 — deux livraisons concurrentes d'un même produit, dont le stock
     * permet largement les deux : les deux doivent réussir, et la chaîne
     * StockAvant/StockAprès rester continue.
     *
     * L'ordre de sérialisation est indécidable par nature (c'est le verrou qui
     * tranche la course, pas le test) : on ne vérifie donc pas « le process 1
     * passe avant le process 2 » mais la PROPRIÉTÉ qui doit tenir quel que soit
     * le vainqueur — deux mouvements, enchaînés sans trou, et un solde final
     * égal à stockInitial − q1 − q2. C'est exactement ce qu'une survente
     * (deux mouvements partis du même StockAvant) briserait.
     */
    public function testC01DeuxLivraisonsSimultaneesSEnchainentSansPerdreDeMouvement(): void
    {
        $produit = $this->produitDedie('C01');
        $this->amenerLeStockA($produit, 100);

        $repereMouvements = $this->dernierIdMouvement();
        $idProduit = (string) $produit->getIdProduit();
        $depart = microtime(true) + self::DELAI_BARRIERE;

        $process1 = $this->processConsole($this->argumentsLot([$idProduit.':S:30:LIVRAISON'], $depart));
        $process2 = $this->processConsole($this->argumentsLot([$idProduit.':S:20:LIVRAISON'], $depart));

        // start() sur les DEUX avant le moindre wait() : un start()+wait() suivi
        // d'un second start()+wait() serait un test séquentiel déguisé, qui ne
        // dirait rien du verrouillage.
        $process1->start();
        $process2->start();
        $this->attendreLesDeux($process1, $process2);

        self::assertSame(
            Command::SUCCESS,
            $process1->getExitCode(),
            'C-01 : le stock suffit aux deux livraisons, le premier process doit réussir.'.$this->diagnostic($process1),
        );
        self::assertSame(
            Command::SUCCESS,
            $process2->getExitCode(),
            'C-01 : le stock suffit aux deux livraisons, le second process doit réussir.'.$this->diagnostic($process2),
        );

        $this->assertLesFenetresSeRecouvrent($process1, $process2, 'C-01');

        // Tout ce qui suit est relu en base : la sortie des sous-processus dit
        // ce qu'ils croient avoir fait, la base dit ce qui a été fait.
        $nouveaux = $this->mouvementsDepuis($produit, $repereMouvements);

        self::assertCount(
            2,
            $nouveaux,
            'C-01 : deux livraisons concurrentes doivent produire exactement deux mouvements.',
        );

        $quantites = array_map(static fn (array $ligne): string => (string) $ligne['Quantité'], $nouveaux);
        sort($quantites, SORT_NUMERIC);
        self::assertSame(['20', '30'], $quantites, 'C-01 : les deux quantités demandées doivent se retrouver, une fois chacune.');

        self::assertSame('100', (string) $nouveaux[0]['StockAvant'], 'C-01 : le premier servi part du stock initial.');
        self::assertSame(
            (string) $nouveaux[0]['StockAprès'],
            (string) $nouveaux[1]['StockAvant'],
            'C-01 : chaîne continue — le second servi doit partir du solde laissé par le premier. '
            .'Deux mouvements partant du même StockAvant signeraient une survente : le verrou n\'aurait pas tenu.',
        );
        self::assertSame('50', (string) $nouveaux[1]['StockAprès'], 'C-01 : 100 − 30 − 20 = 50.');

        self::assertSame(
            '50',
            $this->quantiteEnStock($produit),
            'C-01 : le solde final doit valoir stockInitial − 30 − 20, quel que soit l\'ordre de passage.',
        );
    }

    // -----------------------------------------------------------------------
    // C-02 — deux livraisons simultanées dont une seule est finançable
    // -----------------------------------------------------------------------

    /**
     * C-02 — stock à 10, deux livraisons de 8 lancées en même temps : une seule
     * peut passer. C'est LE scénario de survente.
     *
     * Sans verrou, les deux transactions liraient 10, jugeraient chacune la
     * sortie possible, et le stock finirait à −6 (ou à 2 avec un mouvement
     * perdu). Le test exige donc, en relisant la base : exactement UN mouvement
     * nouveau, un stock final à 2, et — côté process — exactement un SUCCESS et
     * un FAILURE portant le message de refus de la matrice des règles.
     */
    public function testC02DeuxLivraisonsDeHuitSurUnStockDeDixNEnLaissentPasserQuUne(): void
    {
        $produit = $this->produitDedie('C02');
        $this->amenerLeStockA($produit, 10);

        $repereMouvements = $this->dernierIdMouvement();
        $idProduit = (string) $produit->getIdProduit();
        $depart = microtime(true) + self::DELAI_BARRIERE;

        $process1 = $this->processConsole($this->argumentsLot([$idProduit.':S:8:LIVRAISON'], $depart));
        $process2 = $this->processConsole($this->argumentsLot([$idProduit.':S:8:LIVRAISON'], $depart));

        $process1->start();
        $process2->start();
        $this->attendreLesDeux($process1, $process2);

        $this->assertLesFenetresSeRecouvrent($process1, $process2, 'C-02');

        $codes = [$process1->getExitCode(), $process2->getExitCode()];
        sort($codes);

        self::assertSame(
            [Command::SUCCESS, Command::FAILURE],
            $codes,
            'C-02 : exactement un process doit réussir et l\'autre être refusé — ni deux succès (survente), '
            .'ni deux refus.'.$this->diagnostic($process1).$this->diagnostic($process2),
        );

        // Le perdant est déterminé par la course, pas par le test.
        $refuse = $process1->getExitCode() === Command::FAILURE ? $process1 : $process2;
        $accepte = $process1->getExitCode() === Command::FAILURE ? $process2 : $process1;

        self::assertStringContainsString(
            sprintf('REFUS: Stock insuffisant pour %s : disponible 2, demandé 8.', $produit->getReference()),
            $refuse->getOutput(),
            'C-02 : le refus doit porter le message exact de la matrice des règles (RG-STK-05, CLAUDE.md règle 8), '
            .'avec le stock RELU SOUS VERROU après le passage de l\'autre process — 2, et non 10.',
        );
        self::assertStringContainsString(
            'OK ',
            $accepte->getOutput(),
            'C-02 : le process gagnant doit avoir annoncé son mouvement.',
        );

        $nouveaux = $this->mouvementsDepuis($produit, $repereMouvements);

        self::assertCount(
            1,
            $nouveaux,
            'C-02 : un seul mouvement doit avoir été écrit — deux signeraient une survente, zéro un refus de trop.',
        );
        self::assertSame('8', (string) $nouveaux[0]['Quantité']);
        self::assertSame('S', (string) $nouveaux[0]['Sens']);
        self::assertSame('10', (string) $nouveaux[0]['StockAvant']);
        self::assertSame('2', (string) $nouveaux[0]['StockAprès']);

        self::assertSame(
            '2',
            $this->quantiteEnStock($produit),
            'C-02 / RG-STK-05 : le stock final doit valoir 2 — jamais −6, jamais 10.',
        );
    }

    // -----------------------------------------------------------------------
    // C-03 — deux lots croisés sur les mêmes produits : aucun interblocage
    // -----------------------------------------------------------------------

    /**
     * C-03 — deux lots portant les mêmes deux produits dans l'ordre INVERSE
     * l'un de l'autre : aucun interblocage, les deux lots s'appliquent.
     *
     * C'est la garantie de RG-STK-08 : les produits d'un lot sont verrouillés
     * dans l'ordre croissant de IDProduit, jamais dans l'ordre d'arrivée des
     * lignes. Une implémentation qui verrouillerait dans l'ordre d'arrivée
     * conduirait ici au cas d'école : le process 1 tient A et attend B pendant
     * que le process 2 tient B et attend A. InnoDB tuerait l'un des deux
     * (« Deadlock found when trying to get lock »), ou, si la détection était
     * désactivée, les deux attendraient jusqu'à innodb_lock_wait_timeout.
     *
     * Les deux lots passent par un SEUL appel à enregistrerMouvements() de deux
     * lignes : c'est le chemin de verrouillage groupé
     * (verrouillerStocksTriesParProduit) qui est éprouvé ici, celui qu'un test
     * à une ligne par process ne toucherait pas.
     *
     * Le scénario est rejoué plusieurs fois. Un interblocage est un phénomène de
     * fenêtre : il ne se produit que si les deux transactions prennent leur
     * PREMIER verrou avant que l'une n'ait pris le second. Cette fenêtre dure
     * quelques millisecondes ; la répéter augmente d'autant la probabilité de la
     * toucher si la protection venait à disparaître.
     *
     * Le test ne se contente pas d'un code de sortie : il vérifie aussi que la
     * DURÉE de chaque transaction reste très en deçà d'innodb_lock_wait_timeout
     * (50 s par défaut) — un blocage sur verrou, même finalement résolu, serait
     * visible là.
     */
    public function testC03DeuxLotsCroisesSurLesMemesProduitsNeSInterbloquentJamais(): void
    {
        $produitA = $this->produitDedie('C03A');
        $produitB = $this->produitDedie('C03B');

        $idA = (string) $produitA->getIdProduit();
        $idB = (string) $produitB->getIdProduit();

        self::assertNotSame($idA, $idB, 'Précondition : C-03 exige deux produits distincts.');

        for ($passe = 1; $passe <= self::PASSES_C03; ++$passe) {
            $this->amenerLeStockA($produitA, 100);
            $this->amenerLeStockA($produitB, 100);

            $repere = $this->dernierIdMouvement();
            $depart = microtime(true) + self::DELAI_BARRIERE;

            // Ordres délibérément inverses l'un de l'autre.
            $process1 = $this->processConsole($this->argumentsLot(
                [$idA.':S:7:LIVRAISON', $idB.':S:11:LIVRAISON'],
                $depart,
            ));
            $process2 = $this->processConsole($this->argumentsLot(
                [$idB.':S:13:LIVRAISON', $idA.':S:5:LIVRAISON'],
                $depart,
            ));

            $process1->start();
            $process2->start();
            $this->attendreLesDeux($process1, $process2, sprintf('C-03, passe %d', $passe));

            $contexte = sprintf(' (C-03, passe %d)', $passe);

            self::assertSame(
                Command::SUCCESS,
                $process1->getExitCode(),
                'C-03 : le lot [A, B] doit s\'appliquer intégralement.'.$contexte.$this->diagnostic($process1),
            );
            self::assertSame(
                Command::SUCCESS,
                $process2->getExitCode(),
                'C-03 : le lot [B, A] doit s\'appliquer intégralement.'.$contexte.$this->diagnostic($process2),
            );

            foreach ([$process1, $process2] as $rang => $process) {
                $sortie = $process->getOutput().$process->getErrorOutput();

                self::assertStringNotContainsStringIgnoringCase(
                    'Deadlock',
                    $sortie,
                    sprintf(
                        'C-03 : InnoDB a détecté un interblocage sur le process %d%s — l\'ordre de verrouillage '
                        .'trié par IDProduit (RG-STK-08) ne protège plus.',
                        $rang + 1,
                        $contexte,
                    ),
                );
                self::assertStringNotContainsStringIgnoringCase(
                    'Lock wait timeout',
                    $sortie,
                    sprintf('C-03 : le process %d a attendu un verrou jusqu\'à expiration%s.', $rang + 1, $contexte),
                );

                [$debut, $fin] = $this->fenetreDeTransaction($process);
                self::assertLessThan(
                    self::DUREE_MAX_TRANSACTION,
                    $fin - $debut,
                    sprintf(
                        'C-03 : la transaction du process %d a duré %.3F s%s — bien au-delà du temps de travail '
                        .'attendu (quelques millisecondes), signe d\'une attente sur verrou.',
                        $rang + 1,
                        $fin - $debut,
                        $contexte,
                    ),
                );
            }

            $this->assertLesFenetresSeRecouvrent($process1, $process2, sprintf('C-03, passe %d', $passe));

            // L'absence d'interblocage ne suffit pas : les deux lots doivent
            // s'être appliqués en entier, sans ligne perdue en chemin.
            self::assertSame(
                '88',
                $this->quantiteEnStock($produitA),
                'C-03 : produit A — 100 − 7 − 5 = 88, les deux lots doivent avoir porté.'.$contexte,
            );
            self::assertSame(
                '76',
                $this->quantiteEnStock($produitB),
                'C-03 : produit B — 100 − 11 − 13 = 76, les deux lots doivent avoir porté.'.$contexte,
            );

            foreach ([[$produitA, 100, 88], [$produitB, 100, 76]] as [$produit, $initial, $final]) {
                $nouveaux = $this->mouvementsDepuis($produit, $repere);

                self::assertCount(
                    2,
                    $nouveaux,
                    sprintf('C-03 : le produit %s doit avoir reçu une ligne de chaque lot.%s', $produit->getReference(), $contexte),
                );
                self::assertSame((string) $initial, (string) $nouveaux[0]['StockAvant'], 'C-03 : chaîne — départ du stock rétabli.'.$contexte);
                self::assertSame(
                    (string) $nouveaux[0]['StockAprès'],
                    (string) $nouveaux[1]['StockAvant'],
                    'C-03 : chaîne continue entre les deux lots concurrents.'.$contexte,
                );
                self::assertSame((string) $final, (string) $nouveaux[1]['StockAprès'], 'C-03 : solde final de la chaîne.'.$contexte);
            }
        }
    }

    // -----------------------------------------------------------------------
    // Outillage — sous-processus
    // -----------------------------------------------------------------------

    /**
     * @param list<string> $lignes lignes « IDProduit:Sens:Quantité[:Type] » du lot
     *
     * @return list<string>
     */
    private function argumentsLot(array $lignes, float $depart): array
    {
        return [
            'app:test-support:enregistrer-mouvement',
            ...$lignes,
            sprintf('--demarrer-a=%.6F', $depart),
        ];
    }

    /**
     * Sous-processus `php bin/console …` sur l'environnement de test.
     *
     * SHELL_VERBOSITY est explicitement remis à 0 : phpunit.dist.xml le fixe à
     * −1 (mode silencieux) dans $_SERVER, dont Symfony\Component\Process hérite
     * — le sous-processus n'écrirait alors plus une ligne, et le test n'aurait
     * plus rien à relire.
     *
     * @param list<string> $arguments
     */
    private function processConsole(array $arguments): Process
    {
        $process = new Process(
            [\PHP_BINARY, 'bin/console', ...$arguments],
            \dirname(__DIR__, 2),
            ['APP_ENV' => 'test', 'SHELL_VERBOSITY' => '0'],
        );
        $process->setTimeout(self::TIMEOUT_PROCESS);

        return $process;
    }

    /**
     * Attend la fin des deux process — les DEUX ayant déjà été démarrés.
     * Un dépassement de délai est en soi le symptôme que C-03 cherche : il est
     * donc converti en échec explicite, jamais laissé remonter en erreur brute.
     */
    private function attendreLesDeux(Process $process1, Process $process2, string $contexte = ''): void
    {
        foreach ([1 => $process1, 2 => $process2] as $rang => $process) {
            try {
                $process->wait();
            } catch (ProcessTimedOutException) {
                self::fail(sprintf(
                    'Le process %d ne s\'est pas terminé en %.0F s%s — blocage sur verrou ou interblocage non résolu.%s',
                    $rang,
                    self::TIMEOUT_PROCESS,
                    $contexte === '' ? '' : ' ('.$contexte.')',
                    $this->diagnostic($process),
                ));
            }
        }
    }

    /**
     * Fenêtre [début, fin] de la transaction d'un process, telle qu'il l'a
     * mesurée lui-même.
     *
     * @return array{float, float}
     */
    private function fenetreDeTransaction(Process $process): array
    {
        $trouve = preg_match('/^FENETRE (\d+\.\d+) (\d+\.\d+)$/m', $process->getOutput(), $captures);

        self::assertSame(
            1,
            $trouve,
            'Le process doit publier sa fenêtre de transaction (ligne « FENETRE début fin »).'.$this->diagnostic($process),
        );

        return [(float) $captures[1], (float) $captures[2]];
    }

    /**
     * Vérifie que les deux transactions ont bien été ouvertes EN MÊME TEMPS.
     *
     * Sans ce contrôle, un scénario où le premier process aurait tout validé
     * avant que le second n'ouvre sa transaction passerait toutes les autres
     * assertions — en n'ayant rien démontré du verrouillage. C'est la garantie
     * que ces tests ne sont pas des tests séquentiels déguisés.
     */
    private function assertLesFenetresSeRecouvrent(Process $process1, Process $process2, string $scenario): void
    {
        [$debut1, $fin1] = $this->fenetreDeTransaction($process1);
        [$debut2, $fin2] = $this->fenetreDeTransaction($process2);

        self::assertTrue(
            $debut1 < $fin2 && $debut2 < $fin1,
            sprintf(
                '%s : les deux transactions ne se sont pas recouvertes (process 1 : %.6F → %.6F, '
                .'process 2 : %.6F → %.6F). Elles se sont succédé sans jamais être en concurrence : '
                .'le scénario n\'éprouve alors plus le verrouillage. Barrière de départ à revoir.',
                $scenario,
                $debut1,
                $fin1,
                $debut2,
                $fin2,
            ),
        );
    }

    private function diagnostic(Process $process): string
    {
        return sprintf(
            "\n--- Commande : %s\n--- Sortie standard :\n%s\n--- Sortie d'erreur :\n%s",
            $process->getCommandLine(),
            $process->getOutput(),
            $process->getErrorOutput(),
        );
    }

    // -----------------------------------------------------------------------
    // Outillage — jeu de données
    // -----------------------------------------------------------------------

    /**
     * Produit dédié au scénario, réutilisé d'une exécution à l'autre : créé au
     * premier passage, simplement retrouvé ensuite. La référence est stable et
     * tient dans le VARCHAR(20) de Produit.Référence (et de Stock.Référence).
     */
    private function produitDedie(string $scenario): Produit
    {
        $reference = 'TEST-CONC-'.$scenario;
        $depot = $this->entityManager->getRepository(Produit::class);
        $produit = $depot->findOneBy(['reference' => $reference]);

        if ($produit instanceof Produit) {
            return $produit;
        }

        $magasin = $this->entityManager->getRepository(Magasin::class)->find(self::MAGASIN);
        self::assertInstanceOf(Magasin::class, $magasin, sprintf('Précondition : le magasin %s doit exister.', self::MAGASIN));

        $produit = new Produit();
        $produit->setReference($reference);
        $produit->setLibelle('Produit de test de concurrence '.$scenario);
        $produit->setMagasin($magasin);
        $produit->setSaisiPar('tests');

        $this->entityManager->persist($produit);
        $this->entityManager->flush();

        self::assertNotNull($produit->getIdProduit(), 'Précondition : le produit dédié doit avoir été inséré.');

        return $produit;
    }

    /**
     * Ramène le produit au stock voulu par un VRAI mouvement — jamais par un
     * UPDATE direct : GestionnaireStock est le seul composant autorisé à écrire
     * dans Stock (CLAUDE.md règle 4), y compris pour préparer un test.
     *
     * L'écriture est validée (et non annulée) : les sous-processus, qui ont
     * leur propre connexion, ne verraient rien d'une transaction restée
     * ouverte ici — ils resteraient même bloqués sur le verrou de la ligne.
     *
     * clear() PRÉALABLE, indispensable : entre deux passes, ce sont les
     * sous-processus qui ont fait bouger la ligne Stock. L'EntityManager du
     * test, lui, en garde une copie de la passe précédente ; or Doctrine, quand
     * une requête ramène une entité DÉJÀ gérée, rend l'instance en mémoire sans
     * en réécrire les champs — y compris sous SELECT … FOR UPDATE, où la valeur
     * lue par MySQL est pourtant bien la plus récente. Sans ce vidage, la
     * préparation repartirait donc du solde périmé. En production la question
     * ne se pose pas (un EntityManager neuf par requête) ; ici, c'est le prix
     * d'un test qui laisse d'autres process écrire sous ses pieds.
     */
    private function amenerLeStockA(Produit $produit, int $cible): void
    {
        $this->entityManager->clear();
        $produit = $this->entityManager->getRepository(Produit::class)->find($produit->getIdProduit());
        self::assertInstanceOf(Produit::class, $produit, 'Précondition : le produit dédié doit être relisible.');

        $actuel = (int) $this->quantiteEnStock($produit);

        if ($actuel !== $cible) {
            $ecart = $cible - $actuel;

            $this->entityManager->wrapInTransaction(function () use ($produit, $ecart): void {
                $this->gestionnaireStock->enregistrerMouvement(new DemandeMouvement(
                    produit: $produit,
                    sens: $ecart > 0 ? 'E' : 'S',
                    quantite: (string) abs($ecart),
                    typeMouvement: $ecart > 0 ? 'INITIALISATION' : 'AJUSTEMENT',
                    origine: 'MANUEL',
                    application: self::APPLICATION,
                    typeDocumentSource: self::TYPE_DOCUMENT,
                    saisiPar: 'preparation-concurrence',
                ));
            });
        }

        self::assertSame(
            (string) $cible,
            $this->quantiteEnStock($produit),
            'Précondition : la préparation doit avoir porté le stock à la valeur attendue.',
        );
    }

    // -----------------------------------------------------------------------
    // Outillage — relecture en base
    // -----------------------------------------------------------------------

    private function dernierIdMouvement(): string
    {
        return (string) $this->connection->fetchOne('SELECT COALESCE(MAX(IDMouvement), 0) FROM MouvementStock');
    }

    /**
     * Mouvements du produit écrits APRÈS le repère, dans l'ordre d'écriture.
     *
     * IDMouvement est un AUTO_INCREMENT alloué à l'INSERT, lequel a
     * nécessairement lieu après l'obtention du verrou : l'ordre des
     * identifiants est donc l'ordre de sérialisation réel des transactions,
     * celui-là même dont on vérifie la continuité.
     *
     * @return list<array<string, mixed>>
     */
    private function mouvementsDepuis(Produit $produit, string $repere): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT IDMouvement, Sens, `Quantité`, StockAvant, `StockAprès` '
            .'FROM MouvementStock WHERE IDProduit = ? AND IDMouvement > ? ORDER BY IDMouvement ASC',
            [$produit->getIdProduit(), $repere],
        );
    }

    private function quantiteEnStock(Produit $produit): string
    {
        return (string) $this->connection->fetchOne(
            'SELECT `QtéEnStock` FROM Stock WHERE IDProduit = ?',
            [$produit->getIdProduit()],
        );
    }
}
