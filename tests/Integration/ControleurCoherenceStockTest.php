<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Service\AnomalieCoherence;
use App\Domain\Service\ControleurCoherenceStock;
use App\Domain\Service\DemandeMouvement;
use App\Domain\Service\GestionnaireStock;
use App\Infrastructure\Audit\AuditTrail;
use App\Infrastructure\Repository\MouvementStockRepository;
use App\Infrastructure\Repository\ProduitRepository;
use App\Infrastructure\Repository\StockRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Doctrine\Persistence\ObjectRepository;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * IS-10 / IS-11 (docs/Lot3/12_Plan_de_Tests.md §2) —
 * ControleurCoherenceStock::verifier() (RG-STK-15) éprouvé contre la vraie base.
 *
 * IS-10 démontre que sur une base saine, verifier() ne signale rien. IS-11
 * démontre l'inverse en injectant trois corruptions distinctes — un StockAprès,
 * une Quantité, un QtéEnStock — qui couvrent à elles trois les QUATRE types
 * d'anomalie du service (CHAINE_ROMPUE, ARITHMETIQUE_INVALIDE,
 * SOMME_DIVERGENTE, SOLDE_DIVERGENT), et prouve, par comparaison d'un
 * instantané SQL avant/après, que l'appel à verifier() lui-même n'écrit
 * strictement rien (RG-STK-15 : signaler, ne jamais corriger).
 *
 * Une même corruption peut violer PLUSIEURS invariants à la fois : altérer le
 * StockAprès d'un mouvement rompt son arithmétique (I2 / RG-STK-07) ET la
 * continuité avec son successeur (I3). Les scénarios ci-dessous sélectionnent
 * donc les anomalies PAR TYPE plutôt que par rang — le rang dépend de l'ordre
 * interne des contrôles, pas de la règle métier.
 *
 * PROBLÈME PARTICULIER À CE FICHIER — deux connexions, une seule transaction
 * "logique" par test :
 *
 * `skh_app` (l'utilisateur de la connexion applicative normale, celle du
 * conteneur) n'a ni UPDATE ni DELETE sur MouvementStock — restriction réelle
 * posée en M7 (config/packages/doctrine.yaml), pas un bug. Provoquer
 * l'incohérence d'IS-11 exige donc une connexion `root` distincte (même
 * instance MAMP locale, 127.0.0.1:8889).
 *
 * Deux connexions séparées ne peuvent PAS partager une transaction : ce
 * qu'écrit l'une, non validé, reste invisible (et verrouillé) pour l'autre —
 * une deuxième connexion qui tenterait un UPDATE sur une ligne insérée par une
 * transaction encore ouverte ailleurs resterait bloquée. La seule solution
 * propre, déjà validée en pratique par le smoke test jetable de la tâche 4
 * (voir task-4-report.md), est de faire tenir tout le scénario IS-11 —
 * création des mouvements ET injection de l'incohérence ET appel à
 * verifier() — sur UNE SEULE connexion root, dans UNE SEULE transaction
 * ouverte puis annulée. `GestionnaireStock` et `ControleurCoherenceStock` sont
 * donc reconstruits à la main pour ces tests, branchés sur cette connexion
 * root via un `ManagerRegistry` minimal (seule `getManagerForClass()` est
 * réellement appelée par `ServiceEntityRepository` — cf.
 * vendor/doctrine/doctrine-bundle/src/Repository/ServiceEntityRepository.php)
 * plutôt que sur le conteneur applicatif. `AuditTrail`, lui, ne touche jamais
 * la base (il construit une valeur, l'appelant persiste) : il est repris tel
 * quel du conteneur.
 *
 * IS-10, elle, n'a besoin d'aucun privilège root (GestionnaireStock écrit
 * normalement via INSERT, ce que `skh_app` autorise) : elle utilise donc les
 * services normaux du conteneur, dans la transaction de setUp()/tearDown(),
 * exactement comme GestionnaireStockTest.
 *
 * ISOLATION — la transaction de setUp()/tearDown() (connexion applicative)
 * protège IS-10. Les tests IS-11 ouvrent et annulent EUX-MÊMES leur propre
 * transaction root, dans un try/finally, avant que tearDown() ne revienne
 * mesurer les compteurs des tables surveillées sur la connexion applicative.
 * Les deux mécanismes sont indépendants mais également stricts : aucun résidu
 * n'est possible, MouvementStock/AuditLog étant immuables une fois validés.
 */
final class ControleurCoherenceStockTest extends KernelTestCase
{
    private const APPLICATION = 'SYMFONY';
    private const TYPE_DOCUMENT = 'TEST_IS';

    /** Tables dont le contenu doit être identique avant et après chaque test. */
    private const TABLES_SURVEILLEES = ['MouvementStock', 'AuditLog', 'Stock', 'Produit', 'Magasin'];

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private GestionnaireStock $gestionnaireStock;

    private ControleurCoherenceStock $controleurCoherenceStock;

    /** @var array<string, int> */
    private array $comptesAvant;

    private int $compteurReferences = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->gestionnaireStock = self::getContainer()->get(GestionnaireStock::class);
        $this->controleurCoherenceStock = self::getContainer()->get(ControleurCoherenceStock::class);

        // Relevé pris AVANT l'ouverture de la transaction : c'est l'état
        // committé de la base, le seul auquel tearDown() doit pouvoir revenir.
        $this->comptesAvant = $this->relevéDesCompteurs();

        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        self::assertSame(
            $this->comptesAvant,
            $this->relevéDesCompteurs(),
            'Zéro résidu : le test doit rendre la base exactement dans l\'état où il l\'a trouvée. '
            .'MouvementStock et AuditLog étant immuables, un résidu serait DÉFINITIF.',
        );

        parent::tearDown();
    }

    // -----------------------------------------------------------------------
    // IS-10 — base saine : verifier() ne signale rien
    // -----------------------------------------------------------------------

    /**
     * IS-10 — sur une base dont on a VÉRIFIÉ indépendamment (relecture SQL
     * brute, pas via verifier() lui-même) que la chaîne est continue et que le
     * solde vivant correspond au dernier StockAprès, verifier() ne doit
     * signaler AUCUNE anomalie.
     *
     * `ControleurCoherenceStock::verifier()` parcourt TOUS les produits
     * (`ProduitRepository::findAll()`), pas seulement celui de ce test : cette
     * assertion porte donc sur l'état ENTIER de la base de test.
     *
     * SI CE TEST ÉCHOUE EN DÉSIGNANT UN PRODUIT « TEST-CONC-* » — ne cherchez
     * rien dans ControleurCoherenceStock, il fait exactement son travail. Ces
     * produits appartiennent à GestionnaireStockConcurrenceTest, seul test du
     * projet dont les écritures sont RÉELLEMENT validées (ses sous-processus
     * ont leurs propres transactions, hors de portée du test). Une exécution en
     * échec ou interrompue de ce fichier peut y laisser une chaîne rompue
     * DÉFINITIVE, que verifier() signale ici à juste titre. Lire le bloc
     * « CONSÉQUENCE EN CASCADE » de la docstring de
     * tests/Integration/GestionnaireStockConcurrenceTest.php : le correctif est
     * de traiter l'échec de ce fichier-là, puis de supprimer les lignes des
     * produits TEST-CONC-* (MouvementStock, AuditLog, Stock, Produit) via une
     * connexion root — comme le fait déjà IS-11 plus bas, `skh_app` n'ayant ni
     * UPDATE ni DELETE sur MouvementStock.
     */
    public function testIs10SurUneBaseSaineVerifierNeSignaleAucuneAnomalie(): void
    {
        $produit = $this->creerProduitJetable($this->entityManager, '2');

        $this->gestionnaireStock->enregistrerMouvement(new DemandeMouvement(
            produit: $produit,
            sens: 'E',
            quantite: '30',
            typeMouvement: 'INITIALISATION',
            origine: 'MANUEL',
            application: self::APPLICATION,
            typeDocumentSource: self::TYPE_DOCUMENT,
            saisiPar: 'is10',
        ));
        $this->gestionnaireStock->enregistrerMouvement(new DemandeMouvement(
            produit: $produit,
            sens: 'S',
            quantite: '12',
            typeMouvement: 'LIVRAISON',
            origine: 'MANUEL',
            application: self::APPLICATION,
            typeDocumentSource: self::TYPE_DOCUMENT,
            saisiPar: 'is10',
        ));

        // Précondition vérifiée INDÉPENDAMMENT de verifier() : lecture SQL
        // brute de la chaîne et du solde, pas les getters de l'entité restée
        // en mémoire.
        $mouvements = $this->mouvementsDe($produit);
        self::assertCount(2, $mouvements, 'Précondition : deux mouvements doivent avoir été écrits.');
        self::assertSame(
            (string) $mouvements[0]['StockAprès'],
            (string) $mouvements[1]['StockAvant'],
            'Précondition : la chaîne doit être continue avant même d\'appeler verifier().',
        );
        self::assertSame(
            (string) $mouvements[1]['StockAprès'],
            $this->quantiteEnStock($produit),
            'Précondition : le solde vivant doit correspondre au dernier StockAprès avant même d\'appeler verifier().',
        );

        $anomalies = $this->controleurCoherenceStock->verifier();

        self::assertSame(
            [],
            $anomalies,
            'IS-10 : sur une base dont la cohérence est vérifiée indépendamment, verifier() ne doit rien signaler.',
        );
    }

    // -----------------------------------------------------------------------
    // IS-11 — anomalies détectées, jamais corrigées
    // -----------------------------------------------------------------------

    /**
     * IS-11 (volet CHAINE_ROMPUE) — deux mouvements légitimes sont écrits sur
     * une connexion root (créée pour l'occasion), puis le StockAprès du
     * PREMIER est corrompu via un UPDATE brut sur cette même connexion —
     * exactement ce que `skh_app` ne peut pas faire, d'où root. La chaîne est
     * rompue entre les deux mouvements : verifier() doit le détecter, désigner
     * le bon produit, et le type CHAINE_ROMPUE — sans rien écrire lui-même.
     *
     * La même corruption rend AUSSI le premier mouvement arithmétiquement faux
     * (StockAvant=0, E/10, mais StockAprès=11) : ARITHMETIQUE_INVALIDE doit
     * donc être signalé en plus, et sur ce mouvement-là. Les deux volets sont
     * vérifiés — un contrôleur qui ne verrait que la rupture de chaîne
     * laisserait passer un mouvement isolé dont l'arithmétique est fausse.
     */
    public function testIs11UneChaineRompueEstDetecteeSansAucuneEcriture(): void
    {
        $contexte = $this->ouvrirContexteRoot();

        try {
            $connexionRoot = $contexte['connexion'];
            $entityManagerRoot = $contexte['entityManager'];
            $gestionnaireStockRoot = $contexte['gestionnaireStock'];
            $controleurRoot = $contexte['controleur'];

            $produit = $this->creerProduitJetable($entityManagerRoot, '2');
            $idProduit = $produit->getIdProduit();
            self::assertNotNull($idProduit);

            $m1 = $gestionnaireStockRoot->enregistrerMouvement(new DemandeMouvement(
                produit: $produit,
                sens: 'E',
                quantite: '10',
                typeMouvement: 'APPROVISIONNEMENT',
                origine: 'MANUEL',
                application: self::APPLICATION,
                typeDocumentSource: self::TYPE_DOCUMENT,
                saisiPar: 'is11.chaine',
            ));
            $gestionnaireStockRoot->enregistrerMouvement(new DemandeMouvement(
                produit: $produit,
                sens: 'E',
                quantite: '5',
                typeMouvement: 'APPROVISIONNEMENT',
                origine: 'MANUEL',
                application: self::APPLICATION,
                typeDocumentSource: self::TYPE_DOCUMENT,
                saisiPar: 'is11.chaine',
            ));

            // Baseline : deux écritures légitimes et rien d'autre — verifier()
            // ne doit encore rien signaler pour ce produit.
            self::assertSame(
                [],
                $this->anomaliesDuProduit($controleurRoot->verifier(), $idProduit),
                'Précondition : avant toute corruption, verifier() ne doit rien signaler pour ce produit.',
            );

            $idM1 = $m1->getIdMouvement();
            self::assertNotNull($idM1);

            // L'injection elle-même : impossible via la connexion applicative
            // (skh_app n'a pas UPDATE sur MouvementStock) — c'est précisément
            // pour cette ligne que la connexion root existe.
            $connexionRoot->executeStatement(
                'UPDATE MouvementStock SET `StockAprès` = `StockAprès` + 1 WHERE IDMouvement = ?',
                [$idM1],
            );

            // L'UPDATE brut ci-dessus contourne l'ORM : les entités déjà
            // chargées dans la map d'identité de $entityManagerRoot (issues des
            // flush() de enregistrerMouvement()) restent en mémoire avec leurs
            // anciennes valeurs. Sans ce clear(), verifier() réutiliserait ces
            // objets périmés au lieu de relire la ligne corrompue (piège déjà
            // rencontré et documenté dans task-4-report.md, scénario 2).
            $entityManagerRoot->clear();

            $avantMouvements = $this->instantaneMouvements($connexionRoot, $idProduit);
            $avantStock = $this->instantaneStock($connexionRoot, $idProduit);

            $anomalies = $controleurRoot->verifier();

            $apresMouvements = $this->instantaneMouvements($connexionRoot, $idProduit);
            $apresStock = $this->instantaneStock($connexionRoot, $idProduit);

            // RG-STK-15 : verifier() signale, ne corrige JAMAIS. Preuve directe :
            // l'instantané SQL complet des lignes concernées, avant et après
            // l'appel, doit être rigoureusement identique.
            self::assertSame(
                $avantMouvements,
                $apresMouvements,
                'IS-11 / RG-STK-15 : verifier() ne doit écrire AUCUNE ligne de MouvementStock.',
            );
            self::assertSame(
                $avantStock,
                $apresStock,
                'IS-11 / RG-STK-15 : verifier() ne doit écrire AUCUNE ligne de Stock.',
            );

            $anomaliesDuProduit = $this->anomaliesDuProduit($anomalies, $idProduit);

            self::assertNotEmpty(
                $anomaliesDuProduit,
                'IS-11 : la rupture de chaîne doit produire au moins une anomalie pour ce produit.',
            );
            foreach ($anomaliesDuProduit as $anomalie) {
                self::assertSame(
                    $idProduit,
                    $anomalie->produit->getIdProduit(),
                    'IS-11 : toute anomalie remontée ici doit désigner le bon produit.',
                );
            }

            $rupture = $this->anomalieDeType($anomaliesDuProduit, 'CHAINE_ROMPUE');
            self::assertStringContainsString(
                $idM1,
                $rupture->detail,
                'IS-11 : le détail doit citer le mouvement dont le StockAprès a été corrompu.',
            );

            // Second volet de la MÊME corruption : le mouvement corrompu ne
            // respecte plus StockAprès = StockAvant + Quantité (RG-STK-07).
            $arithmetique = $this->anomalieDeType($anomaliesDuProduit, 'ARITHMETIQUE_INVALIDE');
            self::assertStringContainsString(
                $idM1,
                $arithmetique->detail,
                'IS-11 : l\'anomalie arithmétique doit désigner le mouvement corrompu lui-même, pas son successeur.',
            );

            self::assertSame(
                ['ARITHMETIQUE_INVALIDE', 'CHAINE_ROMPUE'],
                $this->typesTries($anomaliesDuProduit),
                'IS-11 : la corruption d\'un StockAprès intermédiaire viole EXACTEMENT deux invariants — '
                .'ni le solde final (la chaîne se termine sur la bonne valeur) ni Σ(E) − Σ(S) ne bougent.',
            );
        } finally {
            $this->fermerContexteRoot($contexte);
        }
    }

    /**
     * IS-11 (volets ARITHMETIQUE_INVALIDE et SOMME_DIVERGENTE) — LE cas que la
     * seule continuité de chaîne ne peut pas voir.
     *
     * Deux mouvements légitimes (E 10 puis E 5), puis la Quantité du SECOND est
     * gonflée de 100 par un UPDATE brut. Les colonnes de stock, elles, ne
     * bougent pas : la chaîne reste parfaitement continue (10 → 10) et le solde
     * vivant reste égal au dernier StockAprès (15). Les deux contrôles
     * historiques du service passeraient donc sans rien dire, sur un mouvement
     * qui affirme pourtant avoir fait entrer 105 unités en n'en ajoutant que 5.
     *
     * Deux invariants tombent, et deux seulement : l'arithmétique du mouvement
     * corrompu (I2 / RG-STK-07) et le recoupement Σ(E) − Σ(S) face à la
     * variation de la chaîne (14_Contrat §8, point 2 ; UC-M5-04).
     */
    public function testIs11UneQuantiteCorrompueEstDetecteeParLArithmetiqueEtParLaSomme(): void
    {
        $contexte = $this->ouvrirContexteRoot();

        try {
            $connexionRoot = $contexte['connexion'];
            $entityManagerRoot = $contexte['entityManager'];
            $gestionnaireStockRoot = $contexte['gestionnaireStock'];
            $controleurRoot = $contexte['controleur'];

            $produit = $this->creerProduitJetable($entityManagerRoot, '2');
            $idProduit = $produit->getIdProduit();
            self::assertNotNull($idProduit);

            $gestionnaireStockRoot->enregistrerMouvement(new DemandeMouvement(
                produit: $produit,
                sens: 'E',
                quantite: '10',
                typeMouvement: 'INITIALISATION',
                origine: 'MANUEL',
                application: self::APPLICATION,
                typeDocumentSource: self::TYPE_DOCUMENT,
                saisiPar: 'is11.somme',
            ));
            $m2 = $gestionnaireStockRoot->enregistrerMouvement(new DemandeMouvement(
                produit: $produit,
                sens: 'E',
                quantite: '5',
                typeMouvement: 'APPROVISIONNEMENT',
                origine: 'MANUEL',
                application: self::APPLICATION,
                typeDocumentSource: self::TYPE_DOCUMENT,
                saisiPar: 'is11.somme',
            ));

            self::assertSame(
                [],
                $this->anomaliesDuProduit($controleurRoot->verifier(), $idProduit),
                'Précondition : avant toute corruption, verifier() ne doit rien signaler pour ce produit.',
            );

            $idM2 = $m2->getIdMouvement();
            self::assertNotNull($idM2);

            // La Quantité SEULE est corrompue : ni StockAvant ni StockAprès ne
            // bougent, c'est ce qui laisse la chaîne et le solde irréprochables.
            $connexionRoot->executeStatement(
                'UPDATE MouvementStock SET `Quantité` = `Quantité` + 100 WHERE IDMouvement = ?',
                [$idM2],
            );

            $entityManagerRoot->clear();

            $avantMouvements = $this->instantaneMouvements($connexionRoot, $idProduit);
            $avantStock = $this->instantaneStock($connexionRoot, $idProduit);

            $anomalies = $controleurRoot->verifier();

            self::assertSame(
                $avantMouvements,
                $this->instantaneMouvements($connexionRoot, $idProduit),
                'IS-11 / RG-STK-15 : verifier() ne doit écrire AUCUNE ligne de MouvementStock.',
            );
            self::assertSame(
                $avantStock,
                $this->instantaneStock($connexionRoot, $idProduit),
                'IS-11 / RG-STK-15 : verifier() ne doit écrire AUCUNE ligne de Stock.',
            );

            $anomaliesDuProduit = $this->anomaliesDuProduit($anomalies, $idProduit);

            self::assertSame(
                ['ARITHMETIQUE_INVALIDE', 'SOMME_DIVERGENTE'],
                $this->typesTries($anomaliesDuProduit),
                'IS-11 : une Quantité corrompue viole l\'arithmétique du mouvement et le recoupement Σ(E) − Σ(S), '
                .'et RIEN D\'AUTRE — la chaîne reste continue et le solde vivant reste juste. Sans ces deux '
                .'contrôles, la corruption passerait entièrement inaperçue.',
            );

            $arithmetique = $this->anomalieDeType($anomaliesDuProduit, 'ARITHMETIQUE_INVALIDE');
            self::assertStringContainsString(
                $idM2,
                $arithmetique->detail,
                'IS-11 : l\'anomalie arithmétique doit désigner le mouvement dont la Quantité a été corrompue.',
            );

            $somme = $this->anomalieDeType($anomaliesDuProduit, 'SOMME_DIVERGENTE');
            self::assertStringContainsString(
                '115',
                $somme->detail,
                'IS-11 : le détail doit donner le Σ(E) − Σ(S) recalculé (10 + 105 = 115).',
            );
            self::assertStringContainsString(
                '15',
                $somme->detail,
                'IS-11 : le détail doit donner la variation réelle de la chaîne (0 → 15).',
            );
        } finally {
            $this->fermerContexteRoot($contexte);
        }
    }

    /**
     * IS-11 (volet SOLDE_DIVERGENT) — un unique mouvement légitime (la chaîne
     * ne peut donc pas être rompue : il n'y a rien à quoi la comparer), puis
     * Stock.QtéEnStock est corrompu via la connexion root. verifier() doit
     * détecter l'écart entre le solde vivant et le dernier StockAprès — sans
     * rien écrire lui-même.
     */
    public function testIs11UnSoldeDivergentEstDetecteSansAucuneEcriture(): void
    {
        $contexte = $this->ouvrirContexteRoot();

        try {
            $connexionRoot = $contexte['connexion'];
            $entityManagerRoot = $contexte['entityManager'];
            $gestionnaireStockRoot = $contexte['gestionnaireStock'];
            $controleurRoot = $contexte['controleur'];

            $produit = $this->creerProduitJetable($entityManagerRoot, '1');
            $idProduit = $produit->getIdProduit();
            self::assertNotNull($idProduit);

            $gestionnaireStockRoot->enregistrerMouvement(new DemandeMouvement(
                produit: $produit,
                sens: 'E',
                quantite: '8',
                typeMouvement: 'INITIALISATION',
                origine: 'MANUEL',
                application: self::APPLICATION,
                typeDocumentSource: self::TYPE_DOCUMENT,
                saisiPar: 'is11.solde',
            ));

            self::assertSame(
                [],
                $this->anomaliesDuProduit($controleurRoot->verifier(), $idProduit),
                'Précondition : avant toute corruption, verifier() ne doit rien signaler pour ce produit.',
            );

            // L'injection : un UPDATE sur Stock, permis à skh_app en temps
            // normal (Stock n'est pas une table protégée comme MouvementStock),
            // mais fait ici via root pour rester cohérent avec le reste du
            // scénario, qui tient tout entier sur une seule connexion/transaction.
            $connexionRoot->executeStatement(
                'UPDATE Stock SET `QtéEnStock` = `QtéEnStock` + 1 WHERE IDProduit = ?',
                [$idProduit],
            );

            // Même piège que le scénario CHAINE_ROMPUE : purger la map
            // d'identité pour que verifier() relise la ligne Stock réellement
            // corrompue plutôt que l'objet resté en mémoire depuis le flush()
            // de enregistrerMouvement().
            $entityManagerRoot->clear();

            $avantMouvements = $this->instantaneMouvements($connexionRoot, $idProduit);
            $avantStock = $this->instantaneStock($connexionRoot, $idProduit);

            $anomalies = $controleurRoot->verifier();

            $apresMouvements = $this->instantaneMouvements($connexionRoot, $idProduit);
            $apresStock = $this->instantaneStock($connexionRoot, $idProduit);

            self::assertSame(
                $avantMouvements,
                $apresMouvements,
                'IS-11 / RG-STK-15 : verifier() ne doit écrire AUCUNE ligne de MouvementStock.',
            );
            self::assertSame(
                $avantStock,
                $apresStock,
                'IS-11 / RG-STK-15 : verifier() ne doit écrire AUCUNE ligne de Stock.',
            );

            $anomaliesDuProduit = $this->anomaliesDuProduit($anomalies, $idProduit);

            self::assertNotEmpty(
                $anomaliesDuProduit,
                'IS-11 : le solde divergent doit produire au moins une anomalie pour ce produit.',
            );
            self::assertSame(
                'SOLDE_DIVERGENT',
                $anomaliesDuProduit[0]->type,
                'IS-11 : le type de l\'anomalie doit être SOLDE_DIVERGENT.',
            );
            self::assertSame(
                $idProduit,
                $anomaliesDuProduit[0]->produit->getIdProduit(),
                'IS-11 : l\'anomalie doit désigner le bon produit.',
            );
            self::assertCount(
                1,
                $anomaliesDuProduit,
                'IS-11 : la corruption ne porte que sur la ligne Stock — le mouvement, lui, reste juste. '
                .'Un seul mouvement rend CHAINE_ROMPUE impossible ; son arithmétique et Σ(E) − Σ(S) sont '
                .'intactes. Exactement une anomalie (SOLDE_DIVERGENT) est donc attendue pour ce produit.',
            );
        } finally {
            $this->fermerContexteRoot($contexte);
        }
    }

    // -----------------------------------------------------------------------
    // Outillage — connexion root et services reconstruits pour IS-11
    // -----------------------------------------------------------------------

    /**
     * Ouvre une connexion DBAL distincte, authentifiée en root, reconstruit
     * un EntityManager dessus (même Configuration ORM que l'application,
     * seule la connexion change), puis GestionnaireStock et
     * ControleurCoherenceStock branchés sur cette connexion via un
     * ManagerRegistry minimal. Démarre la transaction root.
     *
     * Host/port/utilisateur/mot de passe root lus sur MYSQL_ROOT_HOST/
     * MYSQL_ROOT_PORT/MYSQL_ROOT_USER/MYSQL_ROOT_PASSWORD (mêmes noms que
     * bin/provision-skh-app-user.sh), avec les valeurs MAMP locales par
     * défaut (127.0.0.1:8889:root:root) — jamais codées en dur sans
     * échappatoire, pour rester utilisable tel quel en CI (GitHub Actions :
     * MySQL sur le port 3306) sans toucher au code, seulement l'environnement.
     *
     * @return array{connexion: Connection, entityManager: EntityManagerInterface, gestionnaireStock: GestionnaireStock, controleur: ControleurCoherenceStock}
     */
    private function ouvrirContexteRoot(): array
    {
        $connexionRoot = DriverManager::getConnection([
            'driver' => 'pdo_mysql',
            'host' => (getenv('MYSQL_ROOT_HOST') ?: '127.0.0.1'),
            'port' => (int) (getenv('MYSQL_ROOT_PORT') ?: 8889),
            'user' => (getenv('MYSQL_ROOT_USER') ?: 'root'),
            'password' => (getenv('MYSQL_ROOT_PASSWORD') ?: 'root'),
            // La même base que la connexion applicative du test en cours
            // (suffixe _test, éventuellement +TEST_TOKEN sous paratest) — jamais
            // codée en dur, relue sur la connexion applicative déjà ouverte.
            'dbname' => $this->connection->getDatabase(),
            'charset' => 'utf8mb4',
            'serverVersion' => '8.0.32',
        ]);

        $entityManagerRoot = new EntityManager($connexionRoot, $this->entityManager->getConfiguration());

        $registre = new class($entityManagerRoot) implements ManagerRegistry {
            public function __construct(private readonly EntityManagerInterface $manager)
            {
            }

            public function getDefaultConnectionName(): string
            {
                return 'default';
            }

            public function getConnection(?string $name = null): object
            {
                return $this->manager->getConnection();
            }

            public function getConnections(): array
            {
                return ['default' => $this->manager->getConnection()];
            }

            public function getConnectionNames(): array
            {
                return ['default' => 'default'];
            }

            public function getDefaultManagerName(): string
            {
                return 'default';
            }

            public function getManager(?string $name = null): ObjectManager
            {
                return $this->manager;
            }

            public function getManagers(): array
            {
                return ['default' => $this->manager];
            }

            public function resetManager(?string $name = null): ObjectManager
            {
                return $this->manager;
            }

            public function getManagerNames(): array
            {
                return ['default' => 'default'];
            }

            public function getRepository(string $persistentObject, ?string $persistentManagerName = null): ObjectRepository
            {
                // Jamais appelé : ServiceEntityRepository (cf. vendor/doctrine/
                // doctrine-bundle) n'utilise que getManagerForClass() ci-dessous.
                throw new \LogicException('Non utilisé par ce double de test.');
            }

            public function getManagerForClass(string $class): ?ObjectManager
            {
                return $this->manager;
            }
        };

        $stockRepositoryRoot = new StockRepository($registre);

        $gestionnaireStockRoot = new GestionnaireStock(
            $entityManagerRoot,
            $stockRepositoryRoot,
            self::getContainer()->get(AuditTrail::class),
        );

        $controleurRoot = new ControleurCoherenceStock(
            $entityManagerRoot,
            new MouvementStockRepository($registre),
            $stockRepositoryRoot,
            new ProduitRepository($registre),
        );

        $connexionRoot->beginTransaction();

        return [
            'connexion' => $connexionRoot,
            'entityManager' => $entityManagerRoot,
            'gestionnaireStock' => $gestionnaireStockRoot,
            'controleur' => $controleurRoot,
        ];
    }

    /**
     * Annule la transaction root et ferme la connexion — INCONDITIONNELLEMENT
     * (appelé depuis un finally), quel que soit le sort du test. C'est le SEUL
     * nettoyage possible : MouvementStock/AuditLog sont immuables une fois
     * validés (CLAUDE.md règle 6), et root aurait pu, lui, les modifier —
     * raison de plus pour ne jamais valider cette transaction.
     *
     * @param array{connexion: Connection, entityManager: EntityManagerInterface, gestionnaireStock: GestionnaireStock, controleur: ControleurCoherenceStock} $contexte
     */
    private function fermerContexteRoot(array $contexte): void
    {
        $connexionRoot = $contexte['connexion'];

        if ($connexionRoot->isTransactionActive()) {
            $connexionRoot->rollBack();
        }

        $connexionRoot->close();
    }

    /** @return list<array<string, mixed>> */
    private function instantaneMouvements(Connection $connexion, string $idProduit): array
    {
        return $connexion->fetchAllAssociative(
            'SELECT * FROM MouvementStock WHERE IDProduit = ? ORDER BY IDMouvement ASC',
            [$idProduit],
        );
    }

    /** @return array<string, mixed>|false */
    private function instantaneStock(Connection $connexion, string $idProduit): array|false
    {
        return $connexion->fetchAssociative('SELECT * FROM Stock WHERE IDProduit = ?', [$idProduit]);
    }

    /**
     * @param list<AnomalieCoherence> $anomalies
     * @return list<AnomalieCoherence>
     */
    private function anomaliesDuProduit(array $anomalies, string $idProduit): array
    {
        return array_values(array_filter(
            $anomalies,
            static fn (AnomalieCoherence $anomalie): bool => $anomalie->produit->getIdProduit() === $idProduit,
        ));
    }

    /**
     * L'unique anomalie du type demandé — sélection PAR TYPE et non par rang :
     * le rang dépend de l'ordre interne des contrôles, qui n'est pas une règle
     * métier. L'unicité est exigée : deux anomalies du même type sur une seule
     * corruption signaleraient un double signalement.
     *
     * @param list<AnomalieCoherence> $anomalies
     */
    private function anomalieDeType(array $anomalies, string $type): AnomalieCoherence
    {
        $retenues = array_values(array_filter(
            $anomalies,
            static fn (AnomalieCoherence $anomalie): bool => $anomalie->type === $type,
        ));

        self::assertCount(
            1,
            $retenues,
            sprintf('IS-11 : exactement une anomalie de type %s était attendue pour ce produit.', $type),
        );

        return $retenues[0];
    }

    /**
     * Types des anomalies, triés : la comparaison porte sur l'ENSEMBLE des
     * invariants violés, jamais sur l'ordre dans lequel ils sont contrôlés.
     *
     * @param list<AnomalieCoherence> $anomalies
     * @return list<string>
     */
    private function typesTries(array $anomalies): array
    {
        $types = array_map(static fn (AnomalieCoherence $anomalie): string => $anomalie->type, $anomalies);
        sort($types);

        return $types;
    }

    // -----------------------------------------------------------------------
    // Outillage — commun (identique à GestionnaireStockTest, adapté pour
    // accepter l'EntityManager applicatif OU root selon le test)
    // -----------------------------------------------------------------------

    /**
     * Produit jetable rattaché au magasin demandé. Référence unique et courte
     * (Produit.Référence et Stock.Référence sont des VARCHAR(20) uniques).
     */
    private function creerProduitJetable(EntityManagerInterface $entityManager, string $idMagasin): Produit
    {
        $magasin = $entityManager->find(Magasin::class, $idMagasin);
        self::assertInstanceOf(Magasin::class, $magasin, sprintf('Précondition : le magasin %s doit exister.', $idMagasin));

        $reference = sprintf('T8%s%02d', substr(uniqid(), -12), $this->compteurReferences++);

        $produit = new Produit();
        $produit->setReference($reference);
        $produit->setLibelle('Produit jetable IS — '.$reference);
        $produit->setMagasin($magasin);
        $produit->setSaisiPar('tests');

        $entityManager->persist($produit);
        $entityManager->flush();

        self::assertNotNull($produit->getIdProduit(), 'Précondition : le produit jetable doit avoir été inséré.');

        return $produit;
    }

    /**
     * Tous les mouvements du produit, relus en base (connexion applicative)
     * dans l'ordre d'écriture. Réservé à IS-10.
     *
     * @return list<array<string, mixed>>
     */
    private function mouvementsDe(Produit $produit): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT IDMouvement, Sens, `Quantité`, StockAvant, `StockAprès` '
            .'FROM MouvementStock WHERE IDProduit = ? ORDER BY IDMouvement ASC',
            [$produit->getIdProduit()],
        );
    }

    private function quantiteEnStock(Produit $produit): string
    {
        return (string) $this->connection->fetchOne(
            'SELECT `QtéEnStock` FROM Stock WHERE IDProduit = ?',
            [$produit->getIdProduit()],
        );
    }

    private function compterTous(string $table): int
    {
        return (int) $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s', $table));
    }

    /** @return array<string, int> */
    private function relevéDesCompteurs(): array
    {
        $compteurs = [];

        foreach (self::TABLES_SURVEILLEES as $table) {
            $compteurs[$table] = $this->compterTous($table);
        }

        return $compteurs;
    }
}
