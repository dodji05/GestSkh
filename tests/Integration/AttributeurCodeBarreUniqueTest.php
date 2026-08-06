<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerModifierProduitCommande;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use App\Domain\Service\AttributeurCodeBarreUnique;
use App\Domain\Service\GenerateurCodeBarreEan13;
use App\Infrastructure\Repository\ProduitRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * RG-REF-13 : « Unicité du code-barre garantie applicativement avant
 * attribution […] Aucun nouveau doublon » — vérification ciblée de la boucle
 * de retry sur collision de `AttributeurCodeBarreUnique::genererUnique()`,
 * qu'aucun test de `GenererCodesBarresManquantsUseCaseTest` (Tâche 5) n'exerce
 * (docs/Lot2/07_Matrice_Regles_Metier.md ligne RG-REF-13).
 *
 * POURQUOI UN FICHIER DÉDIÉ, ET POURQUOI LA COLLISION EST SIMULÉE (Tâche 10) —
 * `genererUnique()` recalcule `prochainNumeroSequentiel()` à partir du PLUS
 * GRAND code-barre interne actuellement en base (`trouverPlusGrandCodeBarreInterne()`,
 * tri sur colonne zero-paddée donc fiable) à chaque appel. Dans un scénario
 * mono-transaction, ce recalcul s'auto-corrige TOUJOURS : quel que soit l'état
 * préparé avant l'appel, le "prochain" séquentiel calculé n'est par
 * construction jamais déjà pris — il n'existe donc aucune façon d'observer,
 * de bout en bout via l'API publique et un seul thread, une VRAIE collision
 * sans mock. La collision RG-REF-13 protège en réalité contre une VRAIE
 * concurrence (deux transactions lisant le même maximum avant que l'une des
 * deux ne commite) — hors périmètre ici, et déjà outillée pour `GestionnaireStock`
 * par `GestionnaireStockConcurrenceTest`/`ConcurrenceStockTestCommand` (M5,
 * mécanisme différent).
 *
 * Le compromis retenu (documenté dans le rapport de la Tâche 10) : on
 * substitue à `ProduitRepository::trouverPlusGrandCodeBarreInterne()` — SEULE
 * cette unique méthode, via une sous-classe minimale, PAS un mock du service
 * testé ni de la vérification d'unicité elle-même — une lecture VOLONTAIREMENT
 * PÉRIMÉE (un séquentiel figé), pour rejouer fidèlement la fenêtre de course
 * réelle : "au moment où `genererUnique()` a lu le maximum, un autre processus
 * avait déjà écrit le séquentiel suivant". Tout le reste — `rechercherParCodeBarre()`
 * (vérification d'unicité), `GenerateurCodeBarreEan13` (génération/clé de
 * contrôle) et la boucle de retry elle-même — reste RÉEL, contre la vraie
 * base, comme le reste de la suite. Aucun autre test du projet ne fait
 * d'assertion sur cette boucle : ce fichier comble ce trou précis.
 *
 * ISOLATION — même patron que `GenererCodesBarresManquantsUseCaseTest` :
 * chaque test s'exécute dans une transaction DBAL ouverte par setUp() et
 * annulée par tearDown().
 */
final class AttributeurCodeBarreUniqueTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private ProduitRepository $produitRepositoryReel;

    private GenerateurCodeBarreEan13 $generateurCodeBarre;

    private CreerModifierProduitUseCase $creerProduitUseCase;

    private Magasin $magasin1;

    private int $compteur = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->produitRepositoryReel = self::getContainer()->get(ProduitRepository::class);
        $this->generateurCodeBarre = self::getContainer()->get(GenerateurCodeBarreEan13::class);
        $this->creerProduitUseCase = self::getContainer()->get(CreerModifierProduitUseCase::class);

        $this->connection->beginTransaction();

        $magasin1 = $this->entityManager->getRepository(Magasin::class)->find('1');
        self::assertInstanceOf(Magasin::class, $magasin1, 'Précondition : le magasin 1 doit exister.');
        $this->magasin1 = $magasin1;
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    /**
     * RG-REF-13 : quand le premier candidat généré (à partir d'une lecture
     * PÉRIMÉE du maximum — cf. docblock de la classe) collisionne avec un
     * code réellement présent en base, `genererUnique()` NE renvoie PAS ce
     * code : il réessaie avec le séquentiel suivant jusqu'à trouver un code
     * réellement libre (vérifié une seconde fois contre la vraie base après
     * l'appel).
     */
    public function testGenererUniqueReessaieApresUneCollisionEtRenvoieUnCodeReellementLibre(): void
    {
        // 1. Séquentiel réel actuel (avant toute manipulation) : base de
        // calcul du code "occupé" qui va provoquer la collision.
        $dernierCodeReel = $this->produitRepositoryReel->trouverPlusGrandCodeBarreInterne();
        $sequentielActuel = null === $dernierCodeReel ? 0 : (int) substr($dernierCodeReel, 1, 11);

        $sequentielCollision = $sequentielActuel + 1;
        $codeCollision = $this->generateurCodeBarre->genererDepuisSequentiel($sequentielCollision);
        $sequentielAttenduApresRetry = $sequentielCollision + 1;
        $codeAttenduApresRetry = $this->generateurCodeBarre->genererDepuisSequentiel($sequentielAttenduApresRetry);

        // 2. Un produit RÉEL occupe déjà, en base, exactement le code que le
        // prochain appel va tenter en premier.
        $produitOccupant = $this->creerProduitJetable();
        $produitOccupant->setCodeBarreProduit($codeCollision);
        $this->entityManager->flush();

        self::assertNotNull(
            $this->produitRepositoryReel->rechercherParCodeBarre($codeCollision),
            'Précondition : le code de collision doit être réellement en base.',
        );

        // 3. Double minimal : seule `trouverPlusGrandCodeBarreInterne()` est
        // remplacée par une lecture figée AVANT l'insertion ci-dessus
        // ($sequentielActuel, pas $sequentielCollision) — c'est la lecture
        // périmée qui simule la fenêtre de course. `rechercherParCodeBarre()`
        // et tout le reste restent hérités, donc RÉELS.
        $registry = self::getContainer()->get(ManagerRegistry::class);
        $depotPerime = new class($registry, $sequentielActuel, $this->generateurCodeBarre) extends ProduitRepository {
            public function __construct(
                ManagerRegistry $registry,
                private readonly int $sequentielFige,
                private readonly GenerateurCodeBarreEan13 $generateur,
            ) {
                parent::__construct($registry);
            }

            public function trouverPlusGrandCodeBarreInterne(): ?string
            {
                if (0 === $this->sequentielFige) {
                    return null;
                }

                return $this->generateur->genererDepuisSequentiel($this->sequentielFige);
            }
        };

        $attributeur = new AttributeurCodeBarreUnique($depotPerime, $this->generateurCodeBarre);

        // 4. Le premier candidat interne de genererUnique() colllisionne
        // forcément avec $codeCollision (même séquentiel de départ) ; la
        // méthode doit malgré tout renvoyer un code différent et libre.
        $codeObtenu = $attributeur->genererUnique();

        self::assertNotSame($codeCollision, $codeObtenu, 'RG-REF-13 : le code déjà attribué ne doit jamais être renvoyé une seconde fois.');
        self::assertSame($codeAttenduApresRetry, $codeObtenu, 'Après une collision, le retry doit reprendre exactement au séquentiel suivant.');
        self::assertMatchesRegularExpression('/^2\d{12}$/', $codeObtenu);

        self::assertNull(
            $this->produitRepositoryReel->rechercherParCodeBarre($codeObtenu),
            'Le code renvoyé par genererUnique() doit être réellement libre en base.',
        );
    }

    private function referenceJetable(): string
    {
        return sprintf('T10%s%02d', substr(uniqid(), -11), $this->compteur++);
    }

    private function creerProduitJetable(): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: $this->referenceJetable(),
            libelle: 'Produit jetable AttributeurCodeBarreUnique',
            description: null,
            idMagasin: $this->magasin1->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.attributeur-code-barre')->produit;
    }
}
