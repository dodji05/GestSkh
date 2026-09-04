<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerCommandeCommande;
use App\Application\Command\CreerModifierProduitCommande;
use App\Application\Command\LigneCommandeCommande;
use App\Application\Command\LigneEntreeStockCommande;
use App\Application\Command\SaisirEntreeStockCommande;
use App\Application\UseCase\CreerCommandeUseCase;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Application\UseCase\SaisirEntreeStockUseCase;
use App\Domain\Entity\Client;
use App\Domain\Entity\Commande;
use App\Domain\Entity\Fournisseur;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Priorité #1 du document de dette
 * (docs/superpowers/dette-tests-formulaire-vente-dynamique.md) — le verrou
 * pessimiste anti-TOCTOU RG-VTE-12 de `SupprimerCommandeUseCase` éprouvé sous
 * concurrence RÉELLE (deux vrais sous-processus), même patron et même
 * justification que `GestionnaireStockConcurrenceTest` — lire son docblock
 * de classe avant de modifier ce fichier.
 *
 * Chaque test crée sa PROPRE Commande jetable (committée hors de la
 * transaction DBAL annulable de ce test, car les sous-processus doivent la
 * voir), puis la nettoie explicitement en tearDown() par DELETE direct —
 * Commande/LigneCde/BonLivraison/LigneBL ne portent aucune FK `RESTRICT` ni
 * contrainte d'immuabilité, contrairement à `MouvementStock`.
 *
 * Le PRODUIT, en revanche, est DÉDIÉ et RÉUTILISÉ d'une exécution à l'autre
 * (même patron que `GestionnaireStockConcurrenceTest::produitDedie()`, voir
 * `produitDedie()` ci-dessous pour la justification complète) : une FK
 * `RESTRICT` de `MouvementStock` vers `Produit`, combinée à l'immuabilité de
 * `MouvementStock` (CLAUDE.md règle 6), interdit de supprimer un produit
 * une fois approvisionné — en créer un nouveau à chaque exécution
 * laisserait un résidu `Produit`/`Stock`/`MouvementStock` non borné.
 *
 * Groupe `concurrence-reelle` (voir phpunit.dist.xml) : le timing entre les
 * deux sous-processus est calibré empiriquement sur un matériel prévisible
 * (AVANCE_LIVRAISON ci-dessous) — un runner CI partagé (GitHub Actions) a un
 * ordonnancement CPU trop irrégulier pour que l'assertion de recouvrement
 * des fenêtres soit fiable, un échec n'y prouvant ni que le verrou marche
 * ni qu'il est cassé. Exclu de la CI pour cette raison (04/09/2026), reste
 * exécuté par défaut en local/avant merge.
 */
#[\PHPUnit\Framework\Attributes\Group('concurrence-reelle')]
final class SupprimerCommandeConcurrenceTest extends KernelTestCase
{
    /**
     * Délai laissé aux deux process pour démarrer avant l'instant de départ
     * commun. Chaque sous-processus démarre son propre noyau Symfony
     * (~0,6 s à chaud, cf. GestionnaireStockConcurrenceTest) : un délai trop
     * court ne rendrait pas le test faux, il le rendrait inutile (les
     * process ne se recouvriraient plus), ce que l'assertion de
     * recouvrement transformerait en échec.
     */
    private const DELAI_BARRIERE = 2.5;

    /**
     * Avance donnée au process de LIVRAISON sur son instant de départ,
     * PAR RAPPORT à celui du process de SUPPRESSION — les deux processus
     * restent de VRAIS sous-processus indépendants lancés en parallèle
     * (`start()` sur les deux avant tout `wait()`, comme partout ailleurs) ;
     * seul l'instant cible transmis à `--demarrer-a` diffère très légèrement
     * entre les deux.
     *
     * SANS cette avance (barrière strictement identique, comme
     * GestionnaireStockConcurrenceTest) : la course n'est en réalité JAMAIS
     * disputée. `SupprimerCommandeUseCase::execute()` pose son verrou dès la
     * première requête (un seul SELECT ... FOR UPDATE) alors que
     * `ValiderBonLivraisonUseCase::executeCoeur()` exécute plusieurs
     * allers-retours SQL AVANT son propre point critique (unicité du numéro
     * de BL, résolution du produit, cumul livré/commandé) — la suppression
     * atteint donc systématiquement son verrou en premier. Vérifié
     * empiriquement : 18 lancements consécutifs avec une barrière identique
     * ont tous produit SUPPRESSION_GAGNE, y compris avec un
     * `DELAI_BARRIERE` réduit à 0,15 s — ce n'était pas un problème de
     * barrière (§ Step 3 de la brief) mais un déséquilibre structurel du
     * nombre de requêtes préalables entre les deux chemins de code, que
     * la barrière seule ne peut pas corriger.
     *
     * Cette avance compense ce déséquilibre en RAPPROCHANT le moment où
     * chaque process atteint son propre point critique — sans jamais fixer
     * qui gagne : le résultat observé sur 24 lancements avec cette valeur
     * (8 par palier, 0,09/0,10/0,11 s) est un mélange NON DÉTERMINISTE des
     * deux issues (ni 100 % de l'une, ni 100 % de l'autre), preuve que la
     * course reste réellement disputée à cette échelle — c'est le
     * point d'équilibre choisi, pas un raccourci pour forcer une issue.
     * Une avance plus grande (≥ 0,13 s) fait décrocher l'assertion de
     * recouvrement des fenêtres : la livraison a alors le temps de se
     * terminer intégralement AVANT que la suppression ne démarre — ce ne
     * serait plus de la concurrence réelle, seulement deux appels
     * séquentiels déguisés.
     */
    private const AVANCE_LIVRAISON = 0.10;

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private Magasin $magasin1;

    private Client $client;

    private Fournisseur $fournisseur;

    private int $compteur = 0;

    /** @var list<string> IDCommande créés par ce test, à nettoyer en tearDown() */
    private array $idsCommandesANettoyer = [];

    /** @var list<string> IDClient créés par ce test, à nettoyer en tearDown() */
    private array $idsClientsANettoyer = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        $this->magasin1 = $magasin1;

        // Client : jetable, un par exécution — nettoyé explicitement en
        // tearDown() (aucune contrainte ne l'en empêche une fois la Commande
        // qui le référence déjà supprimée, cf. tearDown()).
        $client = new Client();
        $client->setNom('Client test concurrence suppression '.substr(uniqid(), -8));
        $this->entityManager->persist($client);
        $this->entityManager->flush();
        $this->client = $client;
        $this->idsClientsANettoyer[] = (string) $client->getIdClient();

        // Fournisseur : DÉDIÉ et RÉUTILISÉ, PAS jetable — même raison que
        // `produitDedie()` : `EntréeStock.IDFournisseur` porte une FK vers
        // `Fournisseur` (vérifiée sur `information_schema.KEY_COLUMN_USAGE`),
        // et chaque approvisionnement du produit dédié (`assurerStockSuffisant()`)
        // insère une VRAIE ligne `EntréeStock` — document legacy qu'il n'y a
        // aucune raison de supprimer après coup (pas de mécanisme applicatif
        // pour ça, et ce serait de toute façon un DELETE direct sur un
        // document métier réel). Un fournisseur jetable à chaque exécution
        // resterait donc, lui aussi, RÉFÉRENCÉ pour toujours — même résidu
        // non borné que le Produit jetable initial (constaté empiriquement :
        // 150 lignes `EntréeStock`/fournisseurs accumulées pendant la mise
        // au point de cette tâche).
        $this->fournisseur = $this->fournisseurDedie();
    }

    protected function tearDown(): void
    {
        // Résidu RÉEL (les sous-processus committent pour de vrai) — nettoyé
        // explicitement, PAS par un rollback DBAL (voir docblock de classe).
        // Requêtes simples (SELECT puis DELETE), pas de DELETE ... USING :
        // le but est fonctionnel (ne rien laisser en base sur les tables
        // supprimables), pas la forme.
        //
        // AuditLog N'EST PAS nettoyé ICI, volontairement : l'utilisateur
        // applicatif `skh_app` n'a NI UPDATE NI DELETE sur cette table
        // (immuabilité, CLAUDE.md règle 6 — vérifié empiriquement : un DELETE
        // tenté ici échoue avec SQLSTATE[42000] 1142 « DELETE command denied »,
        // même constat documenté par GestionnaireStockConcurrenceTest pour
        // MouvementStock). Les lignes d'audit créées par ce test (action
        // SUPPRESSION sur Commande, ou LIVRAISON sur BonLivraison) restent
        // donc en base en permanence, comme n'importe quelle trace d'audit
        // réelle — c'est le comportement voulu, pas un résidu de test à
        // corriger.
        foreach ($this->idsCommandesANettoyer as $idCommande) {
            $idsBonLivraison = $this->connection->fetchFirstColumn(
                'SELECT IDBonLivraison FROM BonLivraison WHERE IDCommande = ?',
                [$idCommande],
            );

            foreach ($idsBonLivraison as $idBonLivraison) {
                $this->connection->executeStatement('DELETE FROM LigneBL WHERE IDBonLivraison = ?', [$idBonLivraison]);
            }

            $this->connection->executeStatement('DELETE FROM BonLivraison WHERE IDCommande = ?', [$idCommande]);
            $this->connection->executeStatement('DELETE FROM LigneCde WHERE IDCommande = ?', [$idCommande]);
            $this->connection->executeStatement('DELETE FROM Commande WHERE IDCommande = ?', [$idCommande]);
        }

        // Client : supprimable sans risque UNE FOIS la Commande ci-dessus
        // supprimée — `BonLivraison.IDClient` n'est PAS sous contrainte de
        // clé étrangère (seul `Commande.IDClient` l'est, déjà traité plus
        // haut dans cette boucle). Pas de FK `RESTRICT` ni d'immuabilité ici,
        // contrairement au Fournisseur dédié (voir `fournisseurDedie()`).
        foreach ($this->idsClientsANettoyer as $idClient) {
            $this->connection->executeStatement('DELETE FROM Client WHERE IDClient = ?', [$idClient]);
        }

        parent::tearDown();
    }

    /**
     * Scénario A : suppression contre livraison concurrentes sur la MÊME
     * commande sans aucun BL préexistant. Les deux issues possibles (voir
     * le contexte de la brief) sont TOUTES DEUX acceptées — le gagnant est
     * déterminé par la course, pas par le test (même patron que
     * GestionnaireStockConcurrenceTest::testC02...). L'invariant vérifié
     * après coup est le même dans les deux cas : jamais de BonLivraison
     * orphelin pointant vers une Commande supprimée.
     */
    public function testSuppressionEtLivraisonConcurrentesNeCorrompentJamaisLaBase(): void
    {
        $produit = $this->produitDedie();
        $this->assurerStockSuffisant($produit, 20);
        $commande = $this->creerCommandeJetable($produit, 10);
        $this->idsCommandesANettoyer[] = (string) $commande->getIdCommande();

        $depart = microtime(true) + self::DELAI_BARRIERE;

        $processSuppression = $this->processConsole(['supprimer', (string) $commande->getIdCommande()], $depart);
        $processLivraison = $this->processConsole(
            ['livrer', (string) $commande->getIdCommande(), (string) $produit->getIdProduit(), '5', 'BL-TOCTOU-'.substr(uniqid(), -8)],
            $depart - self::AVANCE_LIVRAISON,
        );

        $processSuppression->start();
        $processLivraison->start();
        $this->attendreLesDeux($processSuppression, $processLivraison);

        $this->assertLesFenetresSeRecouvrent($processSuppression, $processLivraison);

        $commandeEnBase = $this->connection->fetchAssociative('SELECT * FROM Commande WHERE IDCommande = ?', [$commande->getIdCommande()]);
        $bonsLivraisonEnBase = $this->connection->fetchAllAssociative('SELECT * FROM BonLivraison WHERE IDCommande = ?', [$commande->getIdCommande()]);

        if (false === $commandeEnBase) {
            // La suppression a gagné : la Commande n'existe plus. Invariant :
            // AUCUN BonLivraison ne doit exister pour cet IDCommande (la FK
            // l'aurait empêché, mais on le vérifie explicitement).
            self::assertCount(0, $bonsLivraisonEnBase, 'Aucun BonLivraison ne doit référencer une Commande supprimée.');
            self::assertSame(
                Command::SUCCESS,
                $processSuppression->getExitCode(),
                'Le process de suppression doit avoir réussi.'.$this->diagnostic($processSuppression),
            );
            self::assertSame(
                Command::FAILURE,
                $processLivraison->getExitCode(),
                'Le process de livraison doit avoir échoué (FK) si la suppression a gagné.'.$this->diagnostic($processLivraison),
            );
            self::assertStringContainsString('ERREUR_FK', $processLivraison->getOutput());
        } else {
            // La livraison a gagné : la Commande existe encore, avec
            // exactement 1 BonLivraison. La suppression doit avoir été
            // refusée PROPREMENT (RG-VTE-12), pas avec une erreur SQL.
            self::assertCount(1, $bonsLivraisonEnBase, 'Exactement un BonLivraison doit avoir été créé.');
            self::assertSame(
                Command::SUCCESS,
                $processLivraison->getExitCode(),
                'Le process de livraison doit avoir réussi.'.$this->diagnostic($processLivraison),
            );
            self::assertSame(
                Command::FAILURE,
                $processSuppression->getExitCode(),
                'Le process de suppression doit avoir été refusé proprement si la livraison a gagné.'.$this->diagnostic($processSuppression),
            );
            self::assertStringContainsString(
                'REFUS:',
                $processSuppression->getOutput(),
                'Le refus doit être un refus MÉTIER propre (CommandeADesLivraisonsException), pas un crash.',
            );
        }
    }

    /**
     * Produit dédié à ce fichier, RÉUTILISÉ d'une exécution à l'autre (créé
     * au premier passage, simplement retrouvé ensuite) — même patron que
     * `GestionnaireStockConcurrenceTest::produitDedie()`, pour la même
     * raison : `MouvementStock` porte une FK `RESTRICT` vers `Produit`
     * (vérifiée directement sur `information_schema.REFERENTIAL_CONSTRAINTS`)
     * et `MouvementStock` est immuable (CLAUDE.md règle 6, et l'utilisateur
     * applicatif `skh_app` n'a de toute façon ni UPDATE ni DELETE dessus) —
     * un `Produit` livré au moins une fois ne peut donc PLUS jamais être
     * supprimé. Créer un produit jetable à référence unique À CHAQUE
     * exécution (comme une première version de ce fichier le faisait)
     * laisserait un résidu de `Produit`/`Stock`/`MouvementStock` NON BORNÉ
     * — constaté empiriquement : 149 produits `CCT%` accumulés après une
     * seule série de vérifications manuelles de cette tâche. La Commande et
     * le BonLivraison de CE test, eux, restent nettoyés en tearDown()
     * (aucune FK `RESTRICT`/immuabilité ne les concerne).
     */
    private function produitDedie(): Produit
    {
        // VARCHAR(20) (CLAUDE.md, Produit.Référence) — référence tenue en dessous.
        $reference = 'TEST-CONC-SUPPRCDE';
        $produit = $this->entityManager->getRepository(Produit::class)->findOneBy(['reference' => $reference]);

        if ($produit instanceof Produit) {
            return $produit;
        }

        $creerProduitUseCase = self::getContainer()->get(CreerModifierProduitUseCase::class);

        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: $reference,
            libelle: 'Produit test concurrence suppression',
            description: null,
            idMagasin: $this->magasin1->getIdMagasin(),
        );

        return $creerProduitUseCase->execute(null, $commande, 'testeur.concurrence-suppr')->produit;
    }

    /**
     * Fournisseur dédié à ce fichier, RÉUTILISÉ d'une exécution à l'autre —
     * voir le commentaire de `setUp()` : `EntréeStock.IDFournisseur` porte
     * une FK vers `Fournisseur`, et chaque approvisionnement du produit dédié
     * insère une VRAIE ligne `EntréeStock` qu'il n'existe aucune raison
     * fonctionnelle de supprimer après coup — un fournisseur jetable
     * resterait donc, lui aussi, référencé pour toujours.
     */
    private function fournisseurDedie(): Fournisseur
    {
        $nom = 'Fournisseur test concurrence suppression (dédié)';
        $fournisseur = $this->entityManager->getRepository(Fournisseur::class)->findOneBy(['nomFournisseur' => $nom]);

        if ($fournisseur instanceof Fournisseur) {
            return $fournisseur;
        }

        $fournisseur = new Fournisseur();
        $fournisseur->setNomFournisseur($nom);
        $this->entityManager->persist($fournisseur);
        $this->entityManager->flush();

        return $fournisseur;
    }

    /**
     * Complète le stock du produit dédié jusqu'à `$minimum`, par un VRAI
     * mouvement d'approvisionnement (jamais par UPDATE direct — CLAUDE.md
     * règle 4) — SEULEMENT si nécessaire : le produit étant réutilisé d'une
     * exécution à l'autre, son stock ne fait que décroître (livraisons du
     * scénario A) et une seule ligne `MouvementStock` par exécution
     * effectivement nécessaire suffit à le maintenir large, au lieu d'un
     * approvisionnement systématique qui en ajouterait une à chaque fois
     * sans besoin (`MouvementStock` étant lui-même immuable, autant ne pas
     * la faire grossir plus que nécessaire).
     */
    private function assurerStockSuffisant(Produit $produit, int $minimum): void
    {
        $stockActuel = (int) $this->connection->fetchOne(
            'SELECT `QtéEnStock` FROM Stock WHERE IDProduit = ?',
            [$produit->getIdProduit()],
        );

        if ($stockActuel >= $minimum) {
            return;
        }

        $saisirEntreeStockUseCase = self::getContainer()->get(SaisirEntreeStockUseCase::class);

        $commande = new SaisirEntreeStockCommande(
            idMagasin: (string) $produit->getMagasin()?->getIdMagasin(),
            idFournisseur: $this->fournisseur->getIdFournisseur(),
            refLivraison: sprintf('APP-CCT-%s%02d', substr(uniqid(), -8), $this->compteur++),
            dateAppro: new \DateTimeImmutable('2020-01-01'),
            lignes: [new LigneEntreeStockCommande(idProduit: $produit->getIdProduit(), quantite: (string) ($minimum - $stockActuel + 100))],
        );

        $saisirEntreeStockUseCase->execute($commande, 'testeur.concurrence-suppr');
    }

    private function creerCommandeJetable(Produit $produit, int $quantite): Commande
    {
        $creerCommandeUseCase = self::getContainer()->get(CreerCommandeUseCase::class);

        $commandeCommande = new CreerCommandeCommande(
            idClient: $this->client->getIdClient(),
            idMagasin: null,
            commun: false,
            dateCommande: new \DateTimeImmutable('2020-06-15'),
            numeroBonCommande: sprintf('BC-CCT-%s%02d', substr(uniqid(), -8), $this->compteur++),
            lignes: [new LigneCommandeCommande(idProduit: (string) $produit->getIdProduit(), quantite: (string) $quantite)],
        );

        return $creerCommandeUseCase->execute($commandeCommande, 'testeur.concurrence-suppr')->commande;
    }

    /**
     * Sous-processus `php bin/console …` sur l'environnement de test.
     *
     * SHELL_VERBOSITY est explicitement remis à 0 : phpunit.dist.xml (via
     * l'environnement hérité) peut le fixer à −1 (mode silencieux), dont
     * Symfony\Component\Process hérite — le sous-processus n'écrirait alors
     * plus une ligne, et le test n'aurait plus rien à relire (même piège que
     * GestionnaireStockConcurrenceTest::processConsole()).
     *
     * @param list<string> $arguments
     */
    private function processConsole(array $arguments, float $demarrerA): Process
    {
        $process = new Process(
            [
                \PHP_BINARY,
                'bin/console',
                'app:test-support:supprimer-ou-livrer-commande',
                ...$arguments,
                sprintf('--demarrer-a=%.6F', $demarrerA),
            ],
            \dirname(__DIR__, 2),
            ['APP_ENV' => 'test', 'SHELL_VERBOSITY' => '0'],
        );
        $process->setTimeout(20.0);

        return $process;
    }

    private function attendreLesDeux(Process $process1, Process $process2): void
    {
        foreach ([1 => $process1, 2 => $process2] as $rang => $process) {
            try {
                $process->wait();
            } catch (ProcessTimedOutException $exception) {
                self::fail(sprintf('Le process %d ne s\'est pas terminé à temps : %s', $rang, $exception->getMessage()));
            }
        }
    }

    private function assertLesFenetresSeRecouvrent(Process $process1, Process $process2): void
    {
        $fenetre1 = $this->extraireFenetre($process1);
        $fenetre2 = $this->extraireFenetre($process2);

        self::assertNotNull($fenetre1, 'Le process 1 doit avoir publié sa fenêtre.'.$this->diagnostic($process1));
        self::assertNotNull($fenetre2, 'Le process 2 doit avoir publié sa fenêtre.'.$this->diagnostic($process2));

        $recouvrement = $fenetre1[0] < $fenetre2[1] && $fenetre2[0] < $fenetre1[1];
        self::assertTrue(
            $recouvrement,
            sprintf(
                'Les deux fenêtres de transaction doivent se recouvrir (preuve de concurrence réelle) : '
                .'process1=[%.6F, %.6F], process2=[%.6F, %.6F].',
                $fenetre1[0], $fenetre1[1], $fenetre2[0], $fenetre2[1],
            ),
        );
    }

    /**
     * @return array{0: float, 1: float}|null
     */
    private function extraireFenetre(Process $process): ?array
    {
        if (1 !== preg_match('/FENETRE ([\d.]+) ([\d.]+)/', $process->getOutput(), $matches)) {
            return null;
        }

        return [(float) $matches[1], (float) $matches[2]];
    }

    private function diagnostic(Process $process): string
    {
        return sprintf(
            "\nSTDOUT: %s\nSTDERR: %s\nCode de sortie: %s",
            $process->getOutput(),
            $process->getErrorOutput(),
            $process->getExitCode(),
        );
    }
}
