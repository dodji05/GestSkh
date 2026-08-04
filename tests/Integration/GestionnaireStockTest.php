<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Domain\Entity\Magasin;
use App\Domain\Entity\MouvementStock;
use App\Domain\Entity\Produit;
use App\Domain\Entity\Stock;
use App\Domain\Exception\CommentaireObligatoireException;
use App\Domain\Exception\QuantiteInvalideException;
use App\Domain\Exception\StockInsuffisantException;
use App\Domain\Service\DemandeMouvement;
use App\Domain\Service\GestionnaireStock;
use App\Infrastructure\Audit\AuditTrail;
use App\Infrastructure\Repository\StockRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * IS-01 à IS-09 (docs/Lot3/12_Plan_de_Tests.md §2) — GestionnaireStock éprouvé
 * bout en bout, contre la vraie base, avec les vrais verrous.
 *
 * Rien n'est simulé : le service vient du conteneur, les écritures atteignent
 * réellement MySQL, et toutes les vérifications relisent la base en SQL brut
 * plutôt que l'objet resté en mémoire — un `flush()` silencieusement inopérant
 * ne pourrait pas faire passer un test d'ici.
 *
 * ISOLATION — chaque test s'exécute intégralement dans une transaction DBAL
 * ouverte par setUp() et ANNULÉE par tearDown(). Ce n'est pas cosmétique :
 * MouvementStock et AuditLog sont immuables (CLAUDE.md règle 6), aucune ligne
 * écrite ici ne pourrait être supprimée après coup. Le rollback est donc le
 * SEUL nettoyage possible. tearDown() le prouve en relevant, avant et après,
 * les compteurs des cinq tables que ces scénarios peuvent atteindre : la base
 * doit être rigoureusement dans l'état où le test l'a trouvée.
 *
 * GestionnaireStock ne gère pas sa propre transaction (Architecture §6) : la
 * transaction du test tient exactement le rôle du wrapInTransaction() du
 * service applicatif appelant en production.
 *
 * Les produits sont créés à la volée (référence unique par exécution) plutôt
 * qu'empruntés au jeu de données réel : les scénarios partent ainsi d'un état
 * connu et ne dépendent d'aucune donnée de production. Seul le test d'ordre de
 * verrouillage fait exception, et pour une raison précise expliquée sur place.
 */
final class GestionnaireStockTest extends KernelTestCase
{
    private const APPLICATION = 'SYMFONY';
    private const TYPE_DOCUMENT = 'TEST_IS';

    /** Tables dont le contenu doit être identique avant et après chaque test. */
    private const TABLES_SURVEILLEES = ['MouvementStock', 'AuditLog', 'Stock', 'Produit', 'Magasin'];

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private GestionnaireStock $gestionnaireStock;

    /** @var array<string, int> */
    private array $comptesAvant;

    private int $compteurReferences = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->gestionnaireStock = self::getContainer()->get(GestionnaireStock::class);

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
    // IS-01 / IS-02 — les deux mouvements élémentaires
    // -----------------------------------------------------------------------

    /**
     * IS-01 — approvisionnement de 10 unités : QtéEnStock +10, exactement UN
     * mouvement de sens E, et StockAprès = StockAvant + 10.
     *
     * Le produit est amorcé à 50 (et non laissé à 0) pour que « +10 » soit une
     * VARIATION vérifiable et non une simple initialisation.
     */
    public function testIs01UnApprovisionnementDeDixAugmenteLeStockDeDix(): void
    {
        $produit = $this->creerProduitJetable('2');
        $this->amorcerStock($produit, '50');

        $stockAvantOperation = $this->quantiteEnStock($produit);
        $mouvementsAvant = $this->compterMouvements($produit);
        self::assertSame('50', $stockAvantOperation, 'Précondition : l\'amorçage doit avoir porté le stock à 50.');

        $mouvement = $this->gestionnaireStock->enregistrerMouvement(new DemandeMouvement(
            produit: $produit,
            sens: 'E',
            quantite: '10',
            typeMouvement: 'APPROVISIONNEMENT',
            origine: 'MANUEL',
            application: self::APPLICATION,
            typeDocumentSource: self::TYPE_DOCUMENT,
            saisiPar: 'is01',
        ));

        self::assertSame(
            $mouvementsAvant + 1,
            $this->compterMouvements($produit),
            'IS-01 : un approvisionnement doit produire EXACTEMENT un mouvement — ni zéro, ni deux.',
        );

        $ligne = $this->dernierMouvement($produit);
        self::assertSame('E', $ligne['Sens'], 'IS-01 : un approvisionnement est une entrée.');
        self::assertSame('10', (string) $ligne['Quantité'], 'IS-01 : Quantité est toujours positive, la direction est portée par Sens.');
        self::assertSame('50', (string) $ligne['StockAvant'], 'IS-01 : StockAvant doit refléter l\'état d\'avant l\'opération.');
        self::assertSame('60', (string) $ligne['StockAprès'], 'IS-01 : StockAprès = StockAvant + 10, calculé et jamais saisi.');
        self::assertSame(
            (string) $ligne['IDMouvement'],
            $mouvement->getIdMouvement(),
            'Le mouvement rendu par le service doit être celui qui vient d\'être écrit en base.',
        );

        self::assertSame(
            '60',
            $this->quantiteEnStock($produit),
            'IS-01 : QtéEnStock doit avoir augmenté de 10 (50 → 60).',
        );
    }

    /**
     * IS-02 — livraison de 4 unités : QtéEnStock −4, exactement UN mouvement de
     * sens S, et chaîne continue avec le mouvement précédent.
     */
    public function testIs02UneLivraisonDeQuatreDiminueLeStockDeQuatre(): void
    {
        $produit = $this->creerProduitJetable('2');
        $this->amorcerStock($produit, '30');

        $mouvementsAvant = $this->compterMouvements($produit);

        $this->gestionnaireStock->enregistrerMouvement(new DemandeMouvement(
            produit: $produit,
            sens: 'S',
            quantite: '4',
            typeMouvement: 'LIVRAISON',
            origine: 'MANUEL',
            application: self::APPLICATION,
            typeDocumentSource: self::TYPE_DOCUMENT,
            saisiPar: 'is02',
        ));

        self::assertSame(
            $mouvementsAvant + 1,
            $this->compterMouvements($produit),
            'IS-02 : une livraison doit produire exactement un mouvement.',
        );

        $mouvements = $this->mouvementsDe($produit);
        self::assertCount(2, $mouvements, 'Précondition : l\'amorçage puis la livraison, soit deux mouvements en tout.');

        [$amorce, $livraison] = $mouvements;

        self::assertSame('S', $livraison['Sens'], 'IS-02 : une livraison est une sortie.');
        self::assertSame('4', (string) $livraison['Quantité']);
        self::assertSame('30', (string) $livraison['StockAvant']);
        self::assertSame('26', (string) $livraison['StockAprès']);

        // La continuité de la chaîne, explicitement : le StockAvant de la
        // livraison EST le StockAprès du mouvement qui la précède.
        self::assertSame(
            (string) $amorce['StockAprès'],
            (string) $livraison['StockAvant'],
            'IS-02 : chaîne continue — StockAvant doit reprendre le StockAprès du mouvement précédent.',
        );

        self::assertSame('26', $this->quantiteEnStock($produit), 'IS-02 : QtéEnStock doit avoir diminué de 4 (30 → 26).');
    }

    // -----------------------------------------------------------------------
    // IS-03 / IS-04 — l'intégrité de la chaîne dans la durée
    // -----------------------------------------------------------------------

    /**
     * IS-03 — 20 opérations pseudo-aléatoires sur un même produit : le stock
     * final doit valoir Σ(E) − Σ(S) sur TOUS les mouvements, et coïncider avec
     * le StockAprès du dernier d'entre eux.
     *
     * La suite est produite par un générateur congruentiel à graine fixe : les
     * quantités et les sens sont irréguliers, mais le scénario est rigoureusement
     * reproductible d'une exécution à l'autre — un échec est donc rejouable.
     * (Générateur local plutôt que mt_srand() : aucun état global touché.)
     */
    public function testIs03VingtOperationsLaissentLeStockEgalALaSommeAlgebriqueDesMouvements(): void
    {
        $produit = $this->creerProduitJetable('2');
        $this->amorcerStock($produit, '200');

        $tirage = $this->generateurPseudoAleatoire(20260804);
        $stockCourant = 200;

        for ($i = 0; $i < 20; ++$i) {
            [$sens, $quantite] = $this->prochaineOperation($tirage, $stockCourant);
            $stockCourant += $sens === 'E' ? $quantite : -$quantite;

            $this->gestionnaireStock->enregistrerMouvement(new DemandeMouvement(
                produit: $produit,
                sens: $sens,
                quantite: (string) $quantite,
                typeMouvement: $sens === 'E' ? 'APPROVISIONNEMENT' : 'LIVRAISON',
                origine: 'MANUEL',
                application: self::APPLICATION,
                typeDocumentSource: self::TYPE_DOCUMENT,
                saisiPar: 'is03',
            ));
        }

        $mouvements = $this->mouvementsDe($produit);
        self::assertCount(21, $mouvements, 'Précondition : l\'amorçage plus les 20 opérations du scénario.');

        // Σ(E) − Σ(S), recalculé depuis les lignes relues en base : c'est la
        // définition métier du stock, indépendante de la colonne StockAprès.
        $sommeAlgebrique = 0;
        foreach ($mouvements as $ligne) {
            $sommeAlgebrique += $ligne['Sens'] === 'E' ? (int) $ligne['Quantité'] : -(int) $ligne['Quantité'];
        }

        $dernier = $mouvements[array_key_last($mouvements)];

        self::assertSame(
            (string) $sommeAlgebrique,
            $this->quantiteEnStock($produit),
            'IS-03 : QtéEnStock doit valoir Σ(E) − Σ(S) sur l\'intégralité des mouvements du produit.',
        );
        self::assertSame(
            (string) $sommeAlgebrique,
            (string) $dernier['StockAprès'],
            'IS-03 : le StockAprès du dernier mouvement doit lui aussi valoir Σ(E) − Σ(S).',
        );
        self::assertSame(
            (string) $stockCourant,
            $this->quantiteEnStock($produit),
            'IS-03 : le stock en base doit coïncider avec le solde attendu par le scénario.',
        );
    }

    /**
     * IS-04 — chaîne StockAvant/StockAprès sur 50 mouvements, sans la moindre
     * rupture.
     *
     * Les 50 mouvements sont produits par un MÉLANGE d'appels unitaires et de
     * lots multi-lignes portant plusieurs fois le même produit : la continuité
     * doit tenir aussi bien d'un appel à l'autre qu'À L'INTÉRIEUR d'un même lot,
     * cas où le service doit repartir du solde issu de la ligne précédente et
     * non de celui lu sous verrou au début du lot.
     */
    public function testIs04LaChaineResteContinueSurCinquanteMouvements(): void
    {
        $produit = $this->creerProduitJetable('2');
        $this->amorcerStock($produit, '500');

        $tirage = $this->generateurPseudoAleatoire(20260805);
        $stockCourant = 500;
        $produits = 1; // l'amorçage compte pour un mouvement
        $taillesDeLot = [1, 3, 1, 5, 2, 4, 1, 6, 2, 3];
        $indexLot = 0;

        while ($produits < 50) {
            $taille = min($taillesDeLot[$indexLot % \count($taillesDeLot)], 50 - $produits);
            ++$indexLot;

            $demandes = [];
            for ($i = 0; $i < $taille; ++$i) {
                [$sens, $quantite] = $this->prochaineOperation($tirage, $stockCourant);
                $stockCourant += $sens === 'E' ? $quantite : -$quantite;

                $demandes[] = new DemandeMouvement(
                    produit: $produit,
                    sens: $sens,
                    quantite: (string) $quantite,
                    typeMouvement: $sens === 'E' ? 'APPROVISIONNEMENT' : 'LIVRAISON',
                    origine: 'MANUEL',
                    application: self::APPLICATION,
                    typeDocumentSource: self::TYPE_DOCUMENT,
                    saisiPar: 'is04',
                );
            }

            $this->gestionnaireStock->enregistrerMouvements($demandes);
            $produits += $taille;
        }

        $mouvements = $this->mouvementsDe($produit);
        self::assertCount(50, $mouvements, 'Précondition : le scénario doit avoir produit exactement 50 mouvements.');

        self::assertSame(
            '0',
            (string) $mouvements[0]['StockAvant'],
            'IS-04 : la chaîne d\'un produit neuf démarre à 0 (RG-STK-14).',
        );

        foreach ($mouvements as $rang => $ligne) {
            $attenduApres = $ligne['Sens'] === 'E'
                ? (int) $ligne['StockAvant'] + (int) $ligne['Quantité']
                : (int) $ligne['StockAvant'] - (int) $ligne['Quantité'];

            self::assertSame(
                (string) $attenduApres,
                (string) $ligne['StockAprès'],
                sprintf('IS-04 : mouvement n°%d — StockAprès doit valoir StockAvant ± Quantité.', $rang + 1),
            );

            if ($rang === 0) {
                continue;
            }

            self::assertSame(
                (string) $mouvements[$rang - 1]['StockAprès'],
                (string) $ligne['StockAvant'],
                sprintf(
                    'IS-04 : rupture de chaîne entre les mouvements n°%d et n°%d — StockAvant doit reprendre '
                    .'exactement le StockAprès précédent, sans trou.',
                    $rang,
                    $rang + 1,
                ),
            );
        }

        self::assertSame(
            (string) $mouvements[49]['StockAprès'],
            $this->quantiteEnStock($produit),
            'IS-04 : au terme de la chaîne, QtéEnStock doit valoir le StockAprès du dernier mouvement.',
        );
    }

    // -----------------------------------------------------------------------
    // IS-05 / IS-06 — le stock ne peut jamais devenir négatif (RG-STK-05)
    // -----------------------------------------------------------------------

    /**
     * IS-05 — une livraison supérieure au stock est refusée : message exact,
     * AUCUN mouvement créé, stock rigoureusement inchangé.
     */
    public function testIs05UneLivraisonSuperieureAuStockEstRefuseeSansRienEcrire(): void
    {
        $produit = $this->creerProduitJetable('2');
        $this->amorcerStock($produit, '10');

        $mouvementsAvant = $this->compterMouvements($produit);
        $totalMouvementsAvant = $this->compterTous('MouvementStock');

        $capturee = null;

        try {
            $this->gestionnaireStock->enregistrerMouvement(new DemandeMouvement(
                produit: $produit,
                sens: 'S',
                quantite: '11',
                typeMouvement: 'LIVRAISON',
                origine: 'MANUEL',
                application: self::APPLICATION,
                typeDocumentSource: self::TYPE_DOCUMENT,
                saisiPar: 'is05',
            ));
        } catch (StockInsuffisantException $exception) {
            $capturee = $exception;
        }

        self::assertInstanceOf(
            StockInsuffisantException::class,
            $capturee,
            'IS-05 / RG-STK-05 : le blocage est strict — une sortie qui rendrait le stock négatif doit être refusée.',
        );
        self::assertSame(
            sprintf('Stock insuffisant pour %s : disponible 10, demandé 11.', $produit->getReference()),
            $capturee->getMessage(),
            'IS-05 : le message doit être celui de la matrice des règles, mot pour mot (CLAUDE.md règle 8).',
        );

        self::assertSame(
            $mouvementsAvant,
            $this->compterMouvements($produit),
            'IS-05 : un refus ne doit laisser AUCUN mouvement sur le produit.',
        );
        self::assertSame(
            $totalMouvementsAvant,
            $this->compterTous('MouvementStock'),
            'IS-05 : un refus ne doit ajouter aucune ligne à MouvementStock, sous quelque produit que ce soit.',
        );
        self::assertSame(
            '10',
            $this->quantiteEnStock($produit),
            'IS-05 : le stock doit être rigoureusement inchangé après le refus.',
        );
    }

    /**
     * IS-06 — annulation d'une entrée dont la marchandise a déjà été vendue.
     *
     * Le produit est approvisionné de 10 puis livré de 8 : il n'en reste que 2.
     * Annuler l'approvisionnement reviendrait à sortir les 10 unités d'origine,
     * dont 8 ne sont plus là. Refus, avec le produit ET les deux quantités
     * lisibles dans le message.
     */
    public function testIs06LAnnulationDUneEntreeDejaVendueEstRefuseeAvecProduitEtQuantites(): void
    {
        $produit = $this->creerProduitJetable('2');
        $this->amorcerStock($produit, '10');

        $this->gestionnaireStock->enregistrerMouvement(new DemandeMouvement(
            produit: $produit,
            sens: 'S',
            quantite: '8',
            typeMouvement: 'LIVRAISON',
            origine: 'MANUEL',
            application: self::APPLICATION,
            typeDocumentSource: self::TYPE_DOCUMENT,
            saisiPar: 'is06',
        ));

        self::assertSame('2', $this->quantiteEnStock($produit), 'Précondition : 10 entrés, 8 vendus, 2 restants.');

        $mouvementsAvant = $this->compterMouvements($produit);
        $capturee = null;

        try {
            $this->gestionnaireStock->enregistrerMouvement(new DemandeMouvement(
                produit: $produit,
                sens: 'S',
                quantite: '10',
                typeMouvement: 'ANNULATION_APPROVISIONNEMENT',
                origine: 'MANUEL',
                application: self::APPLICATION,
                typeDocumentSource: self::TYPE_DOCUMENT,
                saisiPar: 'is06',
            ));
        } catch (StockInsuffisantException $exception) {
            $capturee = $exception;
        }

        self::assertInstanceOf(
            StockInsuffisantException::class,
            $capturee,
            'IS-06 : annuler une entrée dont la marchandise est partie doit être refusé, comme toute sortie excédentaire.',
        );
        self::assertSame(
            sprintf('Stock insuffisant pour %s : disponible 2, demandé 10.', $produit->getReference()),
            $capturee->getMessage(),
            'IS-06 : même message que RG-STK-05, mot pour mot.',
        );

        // Le plan de tests exige explicitement que le message soit ACTIONNABLE :
        // l'opérateur doit y lire de quel produit il s'agit, ce qu'il reste, et
        // ce qui était demandé.
        self::assertStringContainsString((string) $produit->getReference(), $capturee->getMessage(), 'IS-06 : le message doit nommer le produit.');
        self::assertStringContainsString('2', $capturee->getMessage(), 'IS-06 : le message doit indiquer la quantité disponible.');
        self::assertStringContainsString('10', $capturee->getMessage(), 'IS-06 : le message doit indiquer la quantité demandée.');

        self::assertSame(
            $mouvementsAvant,
            $this->compterMouvements($produit),
            'IS-06 : le refus ne doit créer aucun mouvement.',
        );
        self::assertSame('2', $this->quantiteEnStock($produit), 'IS-06 : le stock reste inchangé après le refus.');
    }

    // -----------------------------------------------------------------------
    // IS-07 — compensation (RG-STK-11)
    // -----------------------------------------------------------------------

    /**
     * IS-07 — la compensation d'un mouvement erroné crée un mouvement INVERSE,
     * le rattache au mouvement d'origine, et laisse ce dernier rigoureusement
     * intact (CLAUDE.md règle 6 : MouvementStock est immuable, toute correction
     * passe par une contre-passation).
     *
     * L'intégrité du mouvement d'origine est prouvée par comparaison de la LIGNE
     * SQL ENTIÈRE avant/après — toutes colonnes confondues, y compris celles que
     * le test n'a jamais nommées. Une régression qui modifierait un seul octet
     * du mouvement d'origine serait détectée ici, ce qu'une poignée d'assertions
     * sur quelques getters ne garantirait pas.
     *
     * Le volet audit est le second enjeu du test : une compensation se journalise
     * en AJUSTEMENT et non en MOUVEMENT_STOCK (04_Specification §3.1,
     * 11_Matrice_Tracabilite §"Compensation"). La distinction n'a de sens que si
     * les deux entrées coexistent : on vérifie donc l'action des DEUX.
     */
    public function testIs07UneCompensationInverseLeMouvementSansJamaisLeToucher(): void
    {
        $produit = $this->creerProduitJetable('2');
        $this->amorcerStock($produit, '40');

        // Référence documentaire COMPLÈTE et non nulle, délibérément : c'est ce
        // qui rend non vide l'assertion de report sur la compensation, plus bas.
        // Avec des champs laissés à null, un service qui les oublierait tous
        // passerait le test sans rien démontrer.
        $errone = $this->gestionnaireStock->enregistrerMouvement(new DemandeMouvement(
            produit: $produit,
            sens: 'E',
            quantite: '7',
            typeMouvement: 'APPROVISIONNEMENT',
            origine: 'SAISIE',
            application: self::APPLICATION,
            typeDocumentSource: 'BON_ENTREE',
            idDocumentSource: '4242',
            idLigneDocumentSource: '77',
            numDocumentSource: 'BE-IS07',
            nomTiers: 'Fournisseur IS-07',
            saisiPar: 'is07.saisie',
        ));

        $idErrone = $errone->getIdMouvement();
        self::assertNotNull($idErrone, 'Précondition : le mouvement erroné doit avoir été écrit.');
        self::assertSame('47', $this->quantiteEnStock($produit), 'Précondition : 40 + 7 = 47.');

        // Instantané SQL intégral du mouvement d'origine, pris avant compensation.
        $avant = $this->ligneMouvementComplete($idErrone);

        $commentaire = 'Erreur de saisie sur le bon d\'entrée BE-IS07.';

        $compensation = $this->gestionnaireStock->creerCompensation(
            $errone,
            $commentaire,
            'is07.correcteur',
            self::APPLICATION,
        );

        $idCompensation = $compensation->getIdMouvement();
        self::assertNotNull($idCompensation, 'La compensation doit avoir été écrite.');
        self::assertNotSame($idErrone, $idCompensation, 'La compensation est un NOUVEAU mouvement, pas une réécriture.');

        // ---- Le mouvement inverse.
        $ligneCompensation = $this->ligneMouvementComplete($idCompensation);
        self::assertSame('S', $ligneCompensation['Sens'], 'IS-07 : la compensation d\'une entrée est une sortie.');
        self::assertSame('7', (string) $ligneCompensation['Quantité'], 'IS-07 : la compensation reprend la quantité d\'origine.');
        self::assertSame('COMPENSATION', $ligneCompensation['TypeMouvement']);
        self::assertSame('47', (string) $ligneCompensation['StockAvant'], 'IS-07 : la compensation part du stock courant.');
        self::assertSame('40', (string) $ligneCompensation['StockAprès'], 'IS-07 : la compensation ramène le stock à sa valeur d\'avant l\'erreur.');
        self::assertSame(
            $idErrone,
            (string) $ligneCompensation['IDMouvementCompense'],
            'IS-07 : IDMouvementCompense doit désigner le mouvement corrigé.',
        );
        self::assertSame(
            $idErrone,
            $compensation->getMouvementCompense()?->getIdMouvement(),
            'IS-07 : le lien doit aussi être lisible côté objet (getMouvementCompense()).',
        );
        self::assertSame('40', $this->quantiteEnStock($produit), 'IS-07 : le stock revient à 40.');

        // ---- La référence documentaire, reportée sur la compensation.
        // 14_Contrat §4 range NumDocumentSource et NomTiers parmi les « champs
        // à ne jamais omettre ». Une contre-passation qui annoncerait le TYPE du
        // document sans son NUMÉRO serait illisible dans une reconstitution
        // d'historique — d'autant que NumDocumentSource est justement le champ
        // conçu pour survivre à la suppression du document.
        self::assertSame(
            'BON_ENTREE',
            $ligneCompensation['TypeDocumentSource'],
            'IS-07 : la compensation reprend le type de document du mouvement corrigé.',
        );
        self::assertSame(
            'BE-IS07',
            $ligneCompensation['NumDocumentSource'],
            'IS-07 / 14_Contrat §4 : NumDocumentSource ne doit jamais être omis — le numéro lisible du '
            .'document survit à la suppression de celui-ci, c\'est toute sa raison d\'être.',
        );
        self::assertSame(
            'Fournisseur IS-07',
            $ligneCompensation['NomTiers'],
            'IS-07 / 14_Contrat §4 : NomTiers ne doit jamais être omis — c\'est le nom figé au moment du mouvement.',
        );
        self::assertSame(
            '4242',
            (string) $ligneCompensation['IDDocumentSource'],
            'IS-07 : la compensation pointe le même document que le mouvement corrigé.',
        );
        self::assertSame(
            '77',
            (string) $ligneCompensation['IDLigneDocumentSource'],
            'IS-07 : la compensation pointe la même ligne de document que le mouvement corrigé.',
        );

        // ---- Le mouvement d'origine, intact, octet pour octet.
        self::assertSame(
            $avant,
            $this->ligneMouvementComplete($idErrone),
            'IS-07 / CLAUDE.md règle 6 : le mouvement d\'origine est IMMUABLE — aucune de ses colonnes '
            .'ne doit avoir bougé, pas même celles qui ne sont pas nommées par ce test.',
        );

        // La même vérification par un chemin indépendant : relecture ORM après
        // vidage complet de l'identity map (sans clear(), find() rendrait l'objet
        // resté en mémoire et ne prouverait rien de la base).
        $this->entityManager->clear();
        $relu = $this->entityManager->getRepository(MouvementStock::class)->find($idErrone);
        self::assertInstanceOf(MouvementStock::class, $relu);
        self::assertSame('E', $relu->getSens(), 'IS-07 : le sens du mouvement d\'origine ne change pas.');
        self::assertSame('7', $relu->getQuantite());
        self::assertSame('40', $relu->getStockAvant());
        self::assertSame('47', $relu->getStockApres());
        self::assertSame('APPROVISIONNEMENT', $relu->getTypeMouvement());
        self::assertSame('BE-IS07', $relu->getNumDocumentSource());
        self::assertSame('is07.saisie', $relu->getSaisiPar());
        self::assertNull($relu->getMouvementCompense(), 'IS-07 : c\'est la compensation qui pointe vers l\'origine, jamais l\'inverse.');

        // ---- Le volet audit : AJUSTEMENT pour la compensation, MOUVEMENT_STOCK
        // pour le mouvement d'origine. Les deux, sinon la distinction n'est pas
        // prouvée — un service qui journaliserait TOUT en AJUSTEMENT passerait
        // une vérification portant sur la seule compensation.
        self::assertSame(
            ['MOUVEMENT_STOCK'],
            $this->actionsAuditPourMouvement($idErrone),
            'IS-07 : un mouvement ordinaire se journalise en MOUVEMENT_STOCK, et une seule fois.',
        );
        self::assertSame(
            ['AJUSTEMENT'],
            $this->actionsAuditPourMouvement($idCompensation),
            'IS-07 : une compensation est une CORRECTION — elle se journalise en AJUSTEMENT '
            .'(04_Specification §3.1, 11_Matrice_Tracabilite §"Compensation"), pas en MOUVEMENT_STOCK.',
        );

        // Le POURQUOI, dans l'audit et pas seulement dans le mouvement. La piste
        // d'audit doit répondre à « Pourquoi (Motif) » (04_Specification §3.1) ;
        // une interrogation de traçabilité porte sur AuditLog, où le commentaire
        // obligatoire de RG-STK-11 doit donc se retrouver — l'enfouir dans le
        // seul MouvementStock.Commentaire reviendrait à le rendre invisible là
        // où on le cherche.
        self::assertSame(
            [$commentaire],
            $this->motifsAuditPourMouvement($idCompensation),
            'IS-07 / RG-STK-11 : le commentaire obligatoire de la compensation doit être repris en Motif '
            .'dans l\'entrée d\'audit AJUSTEMENT.',
        );
        self::assertSame(
            [null],
            $this->motifsAuditPourMouvement($idErrone),
            'IS-07 : un mouvement ordinaire n\'a pas de motif propre — il est la conséquence d\'une opération '
            .'métier journalisée par ailleurs. Le Motif reste vide, il ne se remplit pas de paraphrases.',
        );
    }

    // -----------------------------------------------------------------------
    // CLAUDE.md règle 5 — GestionnaireStock exige une transaction déjà ouverte
    // -----------------------------------------------------------------------

    /**
     * RÈGLE 5 — appelé hors de toute transaction, GestionnaireStock refuse
     * d'écrire, sur les DEUX points d'entrée qui écrivent (enregistrerMouvements
     * et creerCompensation).
     *
     * Pourquoi ce test ne ressemble à aucun autre du fichier : il est le seul à
     * devoir s'exécuter SANS la transaction de setUp(). Celle-ci est donc
     * annulée en cours de route, une fois la préparation faite — c'est
     * exactement le filet qu'on retire pour éprouver ce que fait le service
     * quand il n'est plus là.
     *
     * Ce que le garde-fou empêche : DBAL est en autocommit par défaut. Sans lui,
     * un appelant à venir qui oublierait son wrapInTransaction() verrait le
     * SELECT … FOR UPDATE relâcher son verrou à la fin de sa propre instruction,
     * donc AVANT l'écriture qu'il protège, et le mouvement, la mise à jour du
     * stock et l'entrée d'audit atterrir dans trois transactions distinctes.
     * Rien n'échouerait ; les garanties de concurrence de tout le module
     * disparaîtraient en silence. Aucun test existant ne pouvait le voir : ils
     * ouvrent tous leur transaction.
     *
     * tearDown() reste valable : le refus intervient avant la moindre écriture,
     * les compteurs doivent donc être rigoureusement inchangés.
     */
    public function testRegle5UnAppelHorsDeTouteTransactionEstRefuseSansRienEcrire(): void
    {
        // Préparation, elle, faite DANS la transaction de setUp().
        $produit = $this->creerProduitJetable('2');
        $this->amorcerStock($produit, '5');

        $errone = $this->gestionnaireStock->enregistrerMouvement(new DemandeMouvement(
            produit: $produit,
            sens: 'E',
            quantite: '3',
            typeMouvement: 'APPROVISIONNEMENT',
            origine: 'MANUEL',
            application: self::APPLICATION,
            typeDocumentSource: self::TYPE_DOCUMENT,
            saisiPar: 'regle5',
        ));

        $demande = new DemandeMouvement(
            produit: $produit,
            sens: 'E',
            quantite: '1',
            typeMouvement: 'APPROVISIONNEMENT',
            origine: 'MANUEL',
            application: self::APPLICATION,
            typeDocumentSource: self::TYPE_DOCUMENT,
            saisiPar: 'regle5',
        );

        // On retire le filet.
        $this->connection->rollBack();
        self::assertFalse(
            $this->connection->isTransactionActive(),
            'Précondition : ce test n\'a de sens que si plus aucune transaction n\'est ouverte.',
        );

        $totalMouvementsAvant = $this->compterTous('MouvementStock');
        $totalStocksAvant = $this->compterTous('Stock');
        $totalAuditAvant = $this->compterTous('AuditLog');

        $message = 'GestionnaireStock doit être appelé depuis une transaction déjà ouverte (CLAUDE.md règle 5).';

        $surMouvement = null;

        try {
            $this->gestionnaireStock->enregistrerMouvement($demande);
        } catch (\LogicException $exception) {
            $surMouvement = $exception;
        }

        self::assertInstanceOf(
            \LogicException::class,
            $surMouvement,
            'RÈGLE 5 : enregistrerMouvements() doit refuser d\'écrire hors de toute transaction.',
        );
        // La classe EXACTE, et non une sous-classe : les exceptions du domaine
        // (StockInsuffisantException, CommentaireObligatoireException) héritent
        // de \DomainException, donc de \LogicException. Sans cette précision, un
        // refus métier survenu pour une tout autre raison passerait ici.
        self::assertSame(\LogicException::class, $surMouvement::class);
        self::assertSame($message, $surMouvement->getMessage());

        $surCompensation = null;

        try {
            $this->gestionnaireStock->creerCompensation($errone, 'Correction.', 'regle5', self::APPLICATION);
        } catch (\LogicException $exception) {
            $surCompensation = $exception;
        }

        self::assertInstanceOf(
            \LogicException::class,
            $surCompensation,
            'RÈGLE 5 : creerCompensation() doit refuser d\'écrire hors de toute transaction.',
        );
        self::assertSame(\LogicException::class, $surCompensation::class);
        self::assertSame($message, $surCompensation->getMessage());

        // Le lot VIDE, lui, reste licite : il n'écrit rien, il n'a donc besoin
        // d'aucune transaction. C'est la raison pour laquelle le garde-fou est
        // placé APRÈS la sortie à vide, et non avant.
        self::assertSame(
            [],
            $this->gestionnaireStock->enregistrerMouvements([]),
            'RÈGLE 5 : un lot vide n\'écrit rien et ne doit exiger aucune transaction.',
        );

        self::assertSame($totalMouvementsAvant, $this->compterTous('MouvementStock'), 'RÈGLE 5 : aucun mouvement écrit.');
        self::assertSame($totalStocksAvant, $this->compterTous('Stock'), 'RÈGLE 5 : aucune ligne Stock créée ni modifiée.');
        self::assertSame($totalAuditAvant, $this->compterTous('AuditLog'), 'RÈGLE 5 : aucune entrée d\'audit écrite.');
    }

    // -----------------------------------------------------------------------
    // IS-08 — document `commun`
    // -----------------------------------------------------------------------

    /**
     * IS-08 — un même lot portant des produits de MAGASINS DIFFÉRENTS (cas du
     * document `commun`) : chaque mouvement porte le magasin de SON produit.
     *
     * RG-STK-12 / CLAUDE.md : « MouvementStock.IDMagasin vient toujours du
     * produit, jamais de l'en-tête du document ». Le lot est délibérément unique :
     * si le service retenait un magasin d'en-tête, ou simplement le magasin du
     * premier produit rencontré, les deux mouvements porteraient la même valeur.
     */
    public function testIs08ChaqueMouvementDUnLotCommunPorteLeMagasinDeSonProduit(): void
    {
        $produitMagasin1 = $this->creerProduitJetable('1');
        $produitMagasin2 = $this->creerProduitJetable('2');

        self::assertNotSame(
            $produitMagasin1->getMagasin()?->getIdMagasin(),
            $produitMagasin2->getMagasin()?->getIdMagasin(),
            'Précondition : le scénario n\'a de sens qu\'avec deux produits de magasins RÉELLEMENT différents.',
        );

        $mouvements = $this->gestionnaireStock->enregistrerMouvements([
            new DemandeMouvement(
                produit: $produitMagasin1,
                sens: 'E',
                quantite: '5',
                typeMouvement: 'APPROVISIONNEMENT',
                origine: 'SAISIE',
                application: self::APPLICATION,
                typeDocumentSource: 'BON_ENTREE',
                numDocumentSource: 'BE-IS08-COMMUN',
                saisiPar: 'is08',
            ),
            new DemandeMouvement(
                produit: $produitMagasin2,
                sens: 'E',
                quantite: '3',
                typeMouvement: 'APPROVISIONNEMENT',
                origine: 'SAISIE',
                application: self::APPLICATION,
                typeDocumentSource: 'BON_ENTREE',
                numDocumentSource: 'BE-IS08-COMMUN',
                saisiPar: 'is08',
            ),
        ]);

        self::assertCount(2, $mouvements, 'Précondition : un mouvement par ligne du lot.');

        $ligne1 = $this->dernierMouvement($produitMagasin1);
        $ligne2 = $this->dernierMouvement($produitMagasin2);

        self::assertSame(
            '1',
            (string) $ligne1['IDMagasin'],
            'IS-08 / RG-STK-12 : le mouvement du produit du magasin 1 doit porter le magasin 1.',
        );
        self::assertSame(
            '2',
            (string) $ligne2['IDMagasin'],
            'IS-08 / RG-STK-12 : le mouvement du produit du magasin 2 doit porter le magasin 2 — '
            .'jamais un magasin commun repris de l\'en-tête du document.',
        );
        self::assertNotSame(
            (string) $ligne1['IDMagasin'],
            (string) $ligne2['IDMagasin'],
            'IS-08 : deux lignes du même document commun ne peuvent pas porter le même magasin '
            .'si leurs produits n\'appartiennent pas au même magasin.',
        );

        // Le numéro de document, lui, est bien commun aux deux lignes : c'est
        // précisément ce qui fait de ce lot un document `commun`.
        self::assertSame('BE-IS08-COMMUN', $ligne1['NumDocumentSource']);
        self::assertSame('BE-IS08-COMMUN', $ligne2['NumDocumentSource']);
    }

    // -----------------------------------------------------------------------
    // IS-09 — premier mouvement d'un produit sans ligne Stock (RG-STK-14)
    // -----------------------------------------------------------------------

    /**
     * IS-09 — le premier mouvement d'un produit dépourvu de ligne Stock : la
     * ligne est créée à 0, puis le mouvement s'applique normalement à partir de
     * cette valeur.
     */
    public function testIs09LePremierMouvementCreeLaLigneStockAZeroPuisSApplique(): void
    {
        $produit = $this->creerProduitJetable('2');

        self::assertSame(
            0,
            (int) $this->connection->fetchOne('SELECT COUNT(*) FROM Stock WHERE IDProduit = ?', [$produit->getIdProduit()]),
            'Précondition : le produit ne doit avoir AUCUNE ligne Stock — sinon le test ne démontre rien.',
        );

        $this->gestionnaireStock->enregistrerMouvement(new DemandeMouvement(
            produit: $produit,
            sens: 'E',
            quantite: '10',
            typeMouvement: 'INITIALISATION',
            origine: 'MANUEL',
            application: self::APPLICATION,
            typeDocumentSource: self::TYPE_DOCUMENT,
            saisiPar: 'is09',
        ));

        $ligneStock = $this->connection->fetchAssociative(
            'SELECT `Référence`, `QtéEnStock` FROM Stock WHERE IDProduit = ?',
            [$produit->getIdProduit()],
        );

        self::assertIsArray($ligneStock, 'IS-09 / RG-STK-14 : la ligne Stock doit avoir été créée.');
        self::assertSame(
            $produit->getReference(),
            $ligneStock['Référence'],
            'IS-09 : la ligne Stock reprend la référence du produit.',
        );
        self::assertSame('10', (string) $ligneStock['QtéEnStock'], 'IS-09 : puis le mouvement s\'applique : 0 + 10.');

        $mouvement = $this->dernierMouvement($produit);
        self::assertSame(
            '0',
            (string) $mouvement['StockAvant'],
            'IS-09 : la ligne est créée à 0 AVANT le mouvement — StockAvant doit valoir 0, jamais NULL.',
        );
        self::assertSame('10', (string) $mouvement['StockAprès']);
        self::assertSame(
            1,
            $this->compterMouvements($produit),
            'IS-09 : la création de la ligne Stock n\'est pas un mouvement — un seul mouvement doit exister.',
        );
    }

    // -----------------------------------------------------------------------
    // RG-STK-06 — forme de la demande
    // -----------------------------------------------------------------------

    /**
     * RG-STK-06 — toute quantité de mouvement est un entier strictement positif.
     *
     * Zéro, négatif, décimal, textuel, vide, entouré d'espaces, signé : tout ce
     * qui n'est pas une suite de chiffres valant plus de zéro est refusé, avec
     * le message exact de la matrice des règles. Aucune ligne n'est écrite : le
     * contrôle de forme précède la pose du moindre verrou.
     */
    public function testRgStk06UneQuantiteNonEntiereOuNonPositiveEstRefusee(): void
    {
        $produit = $this->creerProduitJetable('2');

        $quantitesInvalides = ['0', '-1', '-10', '3.5', '2,5', 'abc', '', ' 5', '5 ', '+5', '1e3'];
        $totalMouvementsAvant = $this->compterTous('MouvementStock');
        $totalStocksAvant = $this->compterTous('Stock');

        foreach ($quantitesInvalides as $quantite) {
            $capturee = null;

            try {
                $this->gestionnaireStock->enregistrerMouvement(new DemandeMouvement(
                    produit: $produit,
                    sens: 'E',
                    quantite: $quantite,
                    typeMouvement: 'APPROVISIONNEMENT',
                    origine: 'MANUEL',
                    application: self::APPLICATION,
                    typeDocumentSource: self::TYPE_DOCUMENT,
                    saisiPar: 'rgstk06',
                ));
            } catch (QuantiteInvalideException $exception) {
                $capturee = $exception;
            }

            self::assertInstanceOf(
                QuantiteInvalideException::class,
                $capturee,
                sprintf('RG-STK-06 : la quantité « %s » doit être refusée.', $quantite),
            );
            self::assertSame(
                'La quantité doit être supérieure à zéro.',
                $capturee->getMessage(),
                'RG-STK-06 : message de la matrice des règles, mot pour mot (CLAUDE.md règle 8).',
            );
        }

        self::assertSame(
            $totalMouvementsAvant,
            $this->compterTous('MouvementStock'),
            'RG-STK-06 : une demande mal formée ne doit produire aucun mouvement.',
        );
        self::assertSame(
            $totalStocksAvant,
            $this->compterTous('Stock'),
            'RG-STK-06 : une demande mal formée est rejetée AVANT toute écriture — pas même une ligne Stock à 0.',
        );
    }

    /**
     * RG-STK-06, volet « Sens ∈ {E, S} » — un sens invalide est un défaut de
     * programmation (le sens est déduit de l'action métier, jamais saisi) : il
     * remonte en InvalidArgumentException, et non en exception du domaine.
     *
     * Le contrôle doit se déclencher AVANT le flush : sans lui, la seule barrière
     * serait la contrainte SQL chk_mouvementstock_sens, qui se manifesterait par
     * une erreur SQL illisible en fin de transaction.
     */
    public function testRgStk06UnSensAutreQueEOuSEstRefuseAvantToutAccesEnBase(): void
    {
        $produit = $this->creerProduitJetable('2');

        $totalMouvementsAvant = $this->compterTous('MouvementStock');
        $totalStocksAvant = $this->compterTous('Stock');

        foreach (['X', 'e', 's', '', 'ES', 'entrée'] as $sens) {
            $capturee = null;

            try {
                $this->gestionnaireStock->enregistrerMouvement(new DemandeMouvement(
                    produit: $produit,
                    sens: $sens,
                    quantite: '5',
                    typeMouvement: 'APPROVISIONNEMENT',
                    origine: 'MANUEL',
                    application: self::APPLICATION,
                    typeDocumentSource: self::TYPE_DOCUMENT,
                    saisiPar: 'rgstk06',
                ));
            } catch (\InvalidArgumentException $exception) {
                $capturee = $exception;
            }

            self::assertInstanceOf(
                \InvalidArgumentException::class,
                $capturee,
                sprintf('RG-STK-06 : le sens « %s » doit être refusé.', $sens),
            );
            self::assertSame('Le sens doit être "E" ou "S".', $capturee->getMessage());
        }

        self::assertSame($totalMouvementsAvant, $this->compterTous('MouvementStock'), 'Aucun mouvement ne doit avoir été écrit.');
        self::assertSame(
            $totalStocksAvant,
            $this->compterTous('Stock'),
            'Le sens est contrôlé avant la pose du verrou : aucune ligne Stock ne doit avoir été créée.',
        );
    }

    // -----------------------------------------------------------------------
    // RG-STK-11 — commentaire obligatoire sur une compensation
    // -----------------------------------------------------------------------

    /**
     * RG-STK-11 — une compensation sans commentaire est refusée. Un commentaire
     * réduit à des blancs ne vaut pas commentaire : sans quoi la règle serait
     * contournable par un simple espace, et la piste d'audit perdrait le POURQUOI
     * de la correction (Matrice de traçabilité §6, question 5).
     */
    public function testRgStk11UneCompensationSansCommentaireEstRefusee(): void
    {
        $produit = $this->creerProduitJetable('2');
        $this->amorcerStock($produit, '20');

        $errone = $this->gestionnaireStock->enregistrerMouvement(new DemandeMouvement(
            produit: $produit,
            sens: 'E',
            quantite: '4',
            typeMouvement: 'APPROVISIONNEMENT',
            origine: 'MANUEL',
            application: self::APPLICATION,
            typeDocumentSource: self::TYPE_DOCUMENT,
            saisiPar: 'rgstk11',
        ));

        $mouvementsAvant = $this->compterMouvements($produit);
        $stockAvant = $this->quantiteEnStock($produit);

        foreach (['', ' ', '   ', "\t", "\n", " \t\n "] as $commentaire) {
            $capturee = null;

            try {
                $this->gestionnaireStock->creerCompensation($errone, $commentaire, 'rgstk11', self::APPLICATION);
            } catch (CommentaireObligatoireException $exception) {
                $capturee = $exception;
            }

            self::assertInstanceOf(
                CommentaireObligatoireException::class,
                $capturee,
                sprintf('RG-STK-11 : le commentaire « %s » ne vaut pas commentaire.', addcslashes($commentaire, "\t\n")),
            );
            self::assertSame(
                'Un commentaire est obligatoire pour une compensation.',
                $capturee->getMessage(),
                'RG-STK-11 : message de la matrice des règles, mot pour mot.',
            );
        }

        self::assertSame(
            $mouvementsAvant,
            $this->compterMouvements($produit),
            'RG-STK-11 : une compensation refusée ne doit créer aucun mouvement.',
        );
        self::assertSame(
            $stockAvant,
            $this->quantiteEnStock($produit),
            'RG-STK-11 : une compensation refusée ne doit pas toucher au stock.',
        );
    }

    // -----------------------------------------------------------------------
    // Non-régression : ordre de verrouillage NUMÉRIQUE (RG-STK-08 / C-03)
    // -----------------------------------------------------------------------

    /**
     * NON-RÉGRESSION — les produits d'un lot sont verrouillés dans l'ordre
     * croissant NUMÉRIQUE de IDProduit, jamais dans l'ordre lexicographique.
     *
     * Pourquoi ce test existe : le tri a un temps été fait en ordre
     * lexicographique (10, 100, 2, 9). C'est un ordre total déterministe — donc
     * suffisant entre deux transactions Symfony — mais DIFFÉRENT de celui de
     * WinDev. Or le contrat d'interopérabilité (14_Contrat §3, étape 3) impose
     * aux DEUX applications, qui écrivent sur la même base (CLAUDE.md règle 7),
     * « l'ordre croissant de IDProduit », un ordre numérique. Deux ordres qui se
     * croisent rouvrent exactement l'interblocage que cette étape supprime. Le
     * défaut est donc invisible en tests mono-application : seule la comparaison
     * à l'ordre attendu par WinDev le révèle.
     *
     * Pourquoi des produits RÉELS et non les produits jetables des autres tests :
     * ces derniers reçoivent des identifiants consécutifs de l'AUTO_INCREMENT,
     * tous de même longueur (1370, 1371, 1372…). Or, sur des nombres de MÊME
     * nombre de chiffres, tri lexicographique et tri numérique COÏNCIDENT : un
     * tel test passerait indifféremment avec SORT_STRING et ne prouverait rien.
     * Il faut des identifiants de longueurs différentes — d'où la sélection en
     * base d'un identifiant à 1, 2 et 3 chiffres, et la vérification explicite,
     * ci-dessous, que les deux tris les ordonnent bien DIFFÉREMMENT.
     *
     * Observation : StockRepository est doublé par un espion qui note l'ordre
     * d'appel de trouverOuCreerEtVerrouillerPourProduit() puis délègue au vrai
     * repository. Les verrous sont donc réellement posés ; on observe simplement
     * dans quel ordre. C'est une preuve directe, là où un contrôle indirect sur
     * les chaînes de stock resterait vert quel que soit l'ordre de verrouillage.
     */
    public function testNonRegressionLesProduitsSontVerrouillesDansLOrdreNumeriqueDesIdentifiants(): void
    {
        [$idCourt, $idMoyen, $idLong] = $this->identifiantsDeLongueursDifferentes();

        // Garde-fou du test lui-même : si les trois identifiants retenus étaient
        // rangés dans le même ordre par les deux tris, le test ne pourrait plus
        // échouer sur une régression et deviendrait une assertion vide.
        $ordreNumerique = [$idCourt, $idMoyen, $idLong];
        sort($ordreNumerique, SORT_NUMERIC);
        $ordreLexicographique = [$idCourt, $idMoyen, $idLong];
        sort($ordreLexicographique, SORT_STRING);

        self::assertNotSame(
            $ordreNumerique,
            $ordreLexicographique,
            'Les identifiants retenus doivent être ordonnés DIFFÉREMMENT par les deux tris — sinon ce test '
            .'passerait aussi bien avec SORT_STRING qu\'avec SORT_NUMERIC et ne démontrerait rien.',
        );

        $depot = $this->entityManager->getRepository(Produit::class);
        $produits = [];
        foreach ([$idCourt, $idMoyen, $idLong] as $id) {
            $produit = $depot->find($id);
            self::assertInstanceOf(Produit::class, $produit, sprintf('Précondition : le produit %s doit exister.', $id));
            $produits[$id] = $produit;
        }

        $espion = $this->espionDeVerrouillage();
        $gestionnaireEspionne = new GestionnaireStock(
            $this->entityManager,
            $espion,
            self::getContainer()->get(AuditTrail::class),
        );

        // Ordre de soumission volontairement désordonné pour les DEUX tris : ni
        // l'ordre numérique ni l'ordre lexicographique ne s'y retrouvent déjà,
        // le service est donc contraint de trier réellement.
        $demandes = [];
        foreach ([$idLong, $idCourt, $idMoyen] as $id) {
            $demandes[] = new DemandeMouvement(
                produit: $produits[$id],
                sens: 'E',
                quantite: '1',
                typeMouvement: 'APPROVISIONNEMENT',
                origine: 'MANUEL',
                application: self::APPLICATION,
                typeDocumentSource: self::TYPE_DOCUMENT,
                saisiPar: 'non-regression-verrous',
            );
        }

        $stocksAvant = [];
        foreach ($produits as $id => $produit) {
            $stocksAvant[$id] = (int) $this->quantiteEnStock($produit);
        }

        $gestionnaireEspionne->enregistrerMouvements($demandes);

        self::assertSame(
            $ordreNumerique,
            $espion->produitsVerrouilles,
            'RG-STK-08 / C-03 : les produits doivent être verrouillés dans l\'ordre croissant NUMÉRIQUE de '
            .'IDProduit — celui qu\'impose le contrat d\'interopérabilité WinDev (14_Contrat §3). '
            .'L\'ordre observé est l\'ordre lexicographique : un tri en SORT_STRING rouvrirait le risque '
            .'d\'interblocage entre les deux applications.',
        );

        // La correction fonctionnelle, en complément de l'ordre : chaque produit
        // repart bien de SON propre solde.
        foreach ($produits as $id => $produit) {
            $ligne = $this->dernierMouvement($produit);
            self::assertSame(
                (string) $stocksAvant[$id],
                (string) $ligne['StockAvant'],
                sprintf('Produit %s : StockAvant doit être le solde propre du produit.', $id),
            );
            self::assertSame((string) ($stocksAvant[$id] + 1), (string) $ligne['StockAprès']);
            self::assertSame((string) ($stocksAvant[$id] + 1), $this->quantiteEnStock($produit));
        }
    }

    // -----------------------------------------------------------------------
    // Outillage
    // -----------------------------------------------------------------------

    /**
     * Espion de verrouillage : note l'ordre des produits verrouillés, puis
     * délègue au vrai StockRepository — les verrous réels sont bien posés.
     */
    private function espionDeVerrouillage(): StockRepository
    {
        $registry = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $registry);

        return new class($registry) extends StockRepository {
            /** @var list<string> */
            public array $produitsVerrouilles = [];

            public function trouverOuCreerEtVerrouillerPourProduit(Produit $produit): Stock
            {
                $this->produitsVerrouilles[] = (string) $produit->getIdProduit();

                return parent::trouverOuCreerEtVerrouillerPourProduit($produit);
            }
        };
    }

    /**
     * Trois identifiants de produits existants à 1, 2 et 3 chiffres, choisis
     * pour que les tris numérique et lexicographique divergent : le plus GRAND
     * identifiant à un chiffre (9 sur un jeu dense) passe après « 10 » et « 100 »
     * en ordre lexicographique, mais avant en ordre numérique.
     *
     * @return array{string, string, string}
     */
    private function identifiantsDeLongueursDifferentes(): array
    {
        $court = $this->connection->fetchOne('SELECT MAX(IDProduit) FROM Produit WHERE IDProduit BETWEEN 1 AND 9');
        $moyen = $this->connection->fetchOne('SELECT MIN(IDProduit) FROM Produit WHERE IDProduit BETWEEN 10 AND 99');
        $long = $this->connection->fetchOne('SELECT MIN(IDProduit) FROM Produit WHERE IDProduit BETWEEN 100 AND 999');

        self::assertNotNull($court, 'Précondition : il faut un produit dont l\'identifiant tient sur 1 chiffre.');
        self::assertNotNull($moyen, 'Précondition : il faut un produit dont l\'identifiant tient sur 2 chiffres.');
        self::assertNotNull($long, 'Précondition : il faut un produit dont l\'identifiant tient sur 3 chiffres.');

        return [(string) $court, (string) $moyen, (string) $long];
    }

    /**
     * Produit jetable rattaché au magasin demandé. Référence unique et courte
     * (Produit.Référence et Stock.Référence sont des VARCHAR(20) uniques).
     */
    private function creerProduitJetable(string $idMagasin): Produit
    {
        $magasin = $this->entityManager->getRepository(Magasin::class)->find($idMagasin);
        self::assertInstanceOf(Magasin::class, $magasin, sprintf('Précondition : le magasin %s doit exister.', $idMagasin));

        $reference = sprintf('T7%s%02d', substr(uniqid(), -12), $this->compteurReferences++);

        $produit = new Produit();
        $produit->setReference($reference);
        $produit->setLibelle('Produit jetable IS — '.$reference);
        $produit->setMagasin($magasin);
        $produit->setSaisiPar('tests');

        $this->entityManager->persist($produit);
        $this->entityManager->flush();

        self::assertNotNull($produit->getIdProduit(), 'Précondition : le produit jetable doit avoir été inséré.');

        return $produit;
    }

    /**
     * Amène le produit au stock voulu — par un vrai mouvement d'initialisation,
     * jamais par un UPDATE direct : GestionnaireStock est le seul composant
     * autorisé à écrire dans Stock (CLAUDE.md règle 4), y compris pour amorcer
     * un test.
     */
    private function amorcerStock(Produit $produit, string $quantite): void
    {
        $this->gestionnaireStock->enregistrerMouvement(new DemandeMouvement(
            produit: $produit,
            sens: 'E',
            quantite: $quantite,
            typeMouvement: 'INITIALISATION',
            origine: 'MANUEL',
            application: self::APPLICATION,
            typeDocumentSource: self::TYPE_DOCUMENT,
            saisiPar: 'amorcage',
        ));

        self::assertSame(
            $quantite,
            $this->quantiteEnStock($produit),
            'Précondition : l\'amorçage doit avoir porté le stock à la valeur demandée.',
        );
    }

    /**
     * Prochaine opération du scénario pseudo-aléatoire, garantie de ne jamais
     * rendre le stock négatif (le refus est testé ailleurs — ici on éprouve la
     * chaîne, pas le blocage).
     *
     * @param callable(int): int $tirage
     * @return array{string, int}
     */
    private function prochaineOperation(callable $tirage, int $stockCourant): array
    {
        $sens = $tirage(2) === 0 ? 'E' : 'S';
        $quantite = 1 + $tirage(30);

        if ($sens === 'S') {
            $quantite = min($quantite, $stockCourant);

            if ($quantite < 1) {
                return ['E', 1 + $tirage(30)];
            }
        }

        return [$sens, $quantite];
    }

    /**
     * Générateur congruentiel linéaire à graine explicite : irrégulier mais
     * strictement reproductible, et sans toucher à l'état global du processus
     * (contrairement à mt_srand()).
     *
     * @return callable(int): int
     */
    private function generateurPseudoAleatoire(int $graine): callable
    {
        $etat = $graine;

        return static function (int $borne) use (&$etat): int {
            $etat = ($etat * 1103515245 + 12345) & 0x7FFFFFFF;

            return intdiv($etat, 65536) % $borne;
        };
    }

    /** @return array<string, mixed> */
    private function ligneMouvementComplete(string $idMouvement): array
    {
        $ligne = $this->connection->fetchAssociative('SELECT * FROM MouvementStock WHERE IDMouvement = ?', [$idMouvement]);
        self::assertIsArray($ligne, sprintf('Le mouvement %s doit être lisible en base.', $idMouvement));

        return $ligne;
    }

    /**
     * Tous les mouvements du produit, relus en base dans l'ordre d'écriture.
     *
     * @return list<array<string, mixed>>
     */
    private function mouvementsDe(Produit $produit): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT IDMouvement, Sens, `Quantité`, StockAvant, `StockAprès`, IDMagasin, TypeMouvement, NumDocumentSource '
            .'FROM MouvementStock WHERE IDProduit = ? ORDER BY IDMouvement ASC',
            [$produit->getIdProduit()],
        );
    }

    /** @return array<string, mixed> */
    private function dernierMouvement(Produit $produit): array
    {
        $mouvements = $this->mouvementsDe($produit);
        self::assertNotEmpty($mouvements, 'Le produit doit porter au moins un mouvement.');

        return $mouvements[array_key_last($mouvements)];
    }

    /**
     * Actions d'audit associées à un mouvement, dans l'ordre d'écriture.
     *
     * @return list<string>
     */
    private function actionsAuditPourMouvement(string $idMouvement): array
    {
        return array_map(
            static fn (array $ligne): string => (string) $ligne['Action'],
            $this->connection->fetchAllAssociative(
                'SELECT Action FROM AuditLog WHERE Entite = ? AND IDEntite = ? ORDER BY IDAudit ASC',
                ['MouvementStock', $idMouvement],
            ),
        );
    }

    /**
     * Motifs des entrées d'audit associées à un mouvement, dans l'ordre
     * d'écriture. Les NULL sont conservés tels quels : « pas de motif » est une
     * information, pas un vide à masquer.
     *
     * @return list<string|null>
     */
    private function motifsAuditPourMouvement(string $idMouvement): array
    {
        return array_map(
            static fn (array $ligne): ?string => $ligne['Motif'],
            $this->connection->fetchAllAssociative(
                'SELECT Motif FROM AuditLog WHERE Entite = ? AND IDEntite = ? ORDER BY IDAudit ASC',
                ['MouvementStock', $idMouvement],
            ),
        );
    }

    private function quantiteEnStock(Produit $produit): string
    {
        return (string) $this->connection->fetchOne(
            'SELECT `QtéEnStock` FROM Stock WHERE IDProduit = ?',
            [$produit->getIdProduit()],
        );
    }

    private function compterMouvements(Produit $produit): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM MouvementStock WHERE IDProduit = ?',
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
