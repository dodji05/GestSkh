<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Command\CreerModifierProduitCommande;
use App\Application\UseCase\CreerModifierProduitUseCase;
use App\Application\UseCase\GenererCodesBarresManquantsUseCase;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Produit;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * UC-M2-06 (docs/Lot2/05_SFD_Specifications_Fonctionnelles.md,
 * docs/00_REVISION_v2.6_Regeneration_Codes_Barres_Doublons.md §1) —
 * rattrapage des codes-barres manquants ou en doublon, contre la vraie base
 * et la vraie table `AuditLog`.
 *
 * ISOLATION — même patron que `TransfererProduitsUseCaseTest` : chaque test
 * s'exécute dans une transaction DBAL ouverte par setUp() et annulée par
 * tearDown().
 *
 * Les produits sans code / en doublon sont fabriqués en contournant
 * DÉLIBÉRÉMENT `CreerModifierProduitUseCase` après création (celui-ci
 * attribue toujours un code unique et valide, RG-REF-14) : on force ensuite
 * `codeBarreProduit` (à `null`, ou à une valeur partagée) directement sur
 * l'entité, pour simuler les 64 produits sans code / 114 doublons constatés
 * sur les données legacy.
 *
 * Vérification exhaustive hors périmètre : Tâche 10.
 */
final class GenererCodesBarresManquantsUseCaseTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private GenererCodesBarresManquantsUseCase $useCase;

    private CreerModifierProduitUseCase $creerProduitUseCase;

    private Magasin $magasin1;

    private int $compteur = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->useCase = self::getContainer()->get(GenererCodesBarresManquantsUseCase::class);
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
     * `listerCandidats()` sépare bien les deux ensembles : un produit sans
     * code apparaît dans `sansCodeBarre`, un groupe de deux produits partageant
     * un code apparaît dans `groupesEnDoublon` — et un produit à code valide et
     * unique n'apparaît dans AUCUN des deux (RG-REF-14).
     */
    public function testListerCandidatsSepareProduitsSansCodeEtGroupesDeDoublon(): void
    {
        $sansCode = $this->creerProduitSansCodeBarre();
        [$plusAncien, $plusRecent] = $this->creerDoublon();
        $valide = $this->creerProduitJetable();

        $candidats = $this->useCase->listerCandidats();

        $idsSansCode = array_map(static fn (Produit $p): string => (string) $p->getIdProduit(), $candidats->sansCodeBarre);
        self::assertContains((string) $sansCode->getIdProduit(), $idsSansCode);
        self::assertNotContains((string) $valide->getIdProduit(), $idsSansCode);

        $groupe = $this->trouverGroupePourCode($candidats->groupesEnDoublon, (string) $plusAncien->getCodeBarreProduit());
        self::assertNotNull($groupe, 'Le groupe de doublon doit être listé.');
        self::assertCount(2, $groupe->produits);
        $idsDuGroupe = array_map(static fn (Produit $p): string => (string) $p->getIdProduit(), $groupe->produits);
        self::assertContains((string) $plusAncien->getIdProduit(), $idsDuGroupe);
        self::assertContains((string) $plusRecent->getIdProduit(), $idsDuGroupe, 'Le plus récent (SaisiLe) doit être en dernière position (ordre du groupe), toujours présent dans les produits listés.');

        foreach ($candidats->groupesEnDoublon as $g) {
            foreach ($g->produits as $p) {
                self::assertNotSame((string) $valide->getIdProduit(), (string) $p->getIdProduit(), 'RG-REF-14 : un produit à code valide et unique ne doit jamais apparaître.');
            }
        }
    }

    /**
     * Un produit sans code-barre reçoit un EAN-13 conforme (préfixe '2', 13
     * chiffres, clé valide) lors de l'exécution, et l'audit MODIFICATION
     * porte l'ancien (null) et le nouveau code.
     */
    public function testExecuteAttribueUnCodeUniqueAUnProduitSansCode(): void
    {
        $produit = $this->creerProduitSansCodeBarre();

        $resultat = $this->useCase->execute([(string) $produit->getIdProduit()], 'testeur.uc-m2-06');

        self::assertCount(1, $resultat->produitsRegeneres);
        self::assertMatchesRegularExpression('/^2\d{12}$/', (string) $produit->getCodeBarreProduit());

        $ligneProduit = $this->connection->fetchAssociative(
            'SELECT code_barre_produit FROM Produit WHERE IDProduit = ?',
            [$produit->getIdProduit()],
        );
        self::assertNotFalse($ligneProduit);
        self::assertSame($produit->getCodeBarreProduit(), $ligneProduit['code_barre_produit']);

        $lignesAudit = $this->connection->fetchAllAssociative(
            'SELECT * FROM AuditLog WHERE Entite = ? AND IDEntite = ? ORDER BY IDAudit ASC',
            ['Produit', $produit->getIdProduit()],
        );
        $derniere = $lignesAudit[count($lignesAudit) - 1];
        self::assertSame('MODIFICATION', $derniere['Action']);
        self::assertSame('Rattrapage code-barre', $derniere['Motif']);
        self::assertSame('SYMFONY', $derniere['Application']);

        $anciennesValeurs = json_decode((string) $derniere['AnciennesValeurs'], true, flags: \JSON_THROW_ON_ERROR);
        $nouvellesValeurs = json_decode((string) $derniere['NouvellesValeurs'], true, flags: \JSON_THROW_ON_ERROR);
        self::assertNull($anciennesValeurs['codeBarreProduit']);
        self::assertSame($produit->getCodeBarreProduit(), $nouvellesValeurs['codeBarreProduit']);

        // RG-REF-12 : la clé de contrôle n'est pas seulement au bon FORMAT
        // (regex ci-dessus), elle doit être mathématiquement correcte.
        // Recalcul INDÉPENDANT dans le test (implémentation propre de
        // l'algorithme EAN-13, sans appeler GenerateurCodeBarreEan13::
        // calculerCle() ni aucun autre code de production) — sinon ce test ne
        // prouverait rien de plus que « le service est cohérent avec
        // lui-même ».
        $code = (string) $produit->getCodeBarreProduit();
        self::assertSame(
            (int) $code[12],
            $this->calculerCleEan13Independamment(substr($code, 0, 12)),
            'La clé de contrôle EAN-13 du code attribué doit être mathématiquement valide (RG-REF-12).',
        );
    }

    /**
     * Révision v2.6 (docs/00_REVISION_v2.6_Regeneration_Codes_Barres_Doublons.md) :
     * pour un doublon, LES DEUX produits reçoivent un nouveau code —
     * plus aucun des deux ne conserve le code partagé.
     */
    public function testExecuteRegenereLesDeuxMembresDUnGroupeDeDoublon(): void
    {
        [$plusAncien, $plusRecent] = $this->creerDoublon();
        $codePartageInitial = $plusAncien->getCodeBarreProduit();

        $resultat = $this->useCase->execute(
            [(string) $plusAncien->getIdProduit(), (string) $plusRecent->getIdProduit()],
            'testeur.uc-m2-06',
        );

        self::assertCount(2, $resultat->produitsRegeneres, 'Les deux membres du groupe doivent être régénérés.');

        $ligneAncien = $this->connection->fetchAssociative('SELECT code_barre_produit FROM Produit WHERE IDProduit = ?', [$plusAncien->getIdProduit()]);
        self::assertNotFalse($ligneAncien);
        self::assertNotSame($codePartageInitial, $ligneAncien['code_barre_produit'], 'Le plus ancien doit lui aussi avoir reçu un NOUVEAU code.');
        self::assertMatchesRegularExpression('/^2\d{12}$/', (string) $ligneAncien['code_barre_produit']);

        $ligneRecent = $this->connection->fetchAssociative('SELECT code_barre_produit FROM Produit WHERE IDProduit = ?', [$plusRecent->getIdProduit()]);
        self::assertNotFalse($ligneRecent);
        self::assertNotSame($codePartageInitial, $ligneRecent['code_barre_produit'], 'Le plus récent doit avoir reçu un NOUVEAU code.');
        self::assertMatchesRegularExpression('/^2\d{12}$/', (string) $ligneRecent['code_barre_produit']);

        self::assertNotSame(
            $ligneAncien['code_barre_produit'],
            $ligneRecent['code_barre_produit'],
            'Les deux nouveaux codes doivent être distincts l\'un de l\'autre (unicité, RG-REF-12/13).',
        );
    }

    /**
     * Révision v2.6 : un groupe de TROIS produits partageant le même code —
     * les TROIS reçoivent un nouveau code, plus aucun ne conserve l'ancien
     * ni ne partage de code entre eux (élimine l'ancien « état
     * transitoire » de v2.1).
     */
    public function testExecuteSurUnGroupeDeTroisRegenereLesTrois(): void
    {
        $codePartage = $this->genererCodePartageDeterministe();

        $t0 = $this->creerProduitJetable();
        $t0->setCodeBarreProduit($codePartage);
        $t0->setSaisiLe(new \DateTimeImmutable('-3 days'));

        $t1 = $this->creerProduitJetable();
        $t1->setCodeBarreProduit($codePartage);
        $t1->setSaisiLe(new \DateTimeImmutable('-2 days'));

        $t2 = $this->creerProduitJetable();
        $t2->setCodeBarreProduit($codePartage);
        $t2->setSaisiLe(new \DateTimeImmutable('-1 days'));

        $this->entityManager->flush();

        $resultat = $this->useCase->execute(
            [(string) $t0->getIdProduit(), (string) $t1->getIdProduit(), (string) $t2->getIdProduit()],
            'testeur.uc-m2-06',
        );

        self::assertCount(3, $resultat->produitsRegeneres, 'Les trois membres du groupe doivent être régénérés.');

        $ligneT0 = $this->connection->fetchAssociative('SELECT code_barre_produit FROM Produit WHERE IDProduit = ?', [$t0->getIdProduit()]);
        $ligneT1 = $this->connection->fetchAssociative('SELECT code_barre_produit FROM Produit WHERE IDProduit = ?', [$t1->getIdProduit()]);
        $ligneT2 = $this->connection->fetchAssociative('SELECT code_barre_produit FROM Produit WHERE IDProduit = ?', [$t2->getIdProduit()]);

        self::assertNotSame($codePartage, $ligneT0['code_barre_produit']);
        self::assertNotSame($codePartage, $ligneT1['code_barre_produit']);
        self::assertNotSame($codePartage, $ligneT2['code_barre_produit']);

        $codes = [$ligneT0['code_barre_produit'], $ligneT1['code_barre_produit'], $ligneT2['code_barre_produit']];
        self::assertSame($codes, array_unique($codes), 'Les trois nouveaux codes doivent être distincts les uns des autres.');
    }

    /**
     * Un identifiant soumis qui ne correspond à AUCUN candidat éligible
     * (produit à code déjà valide et unique) est silencieusement ignoré —
     * pas d'exception, pas de modification.
     */
    public function testExecuteIgnoreUnIdentifiantNonEligible(): void
    {
        $valide = $this->creerProduitJetable();
        $codeAvant = $valide->getCodeBarreProduit();

        $resultat = $this->useCase->execute([(string) $valide->getIdProduit()], 'testeur.uc-m2-06');

        self::assertCount(0, $resultat->produitsRegeneres);

        $ligne = $this->connection->fetchAssociative('SELECT code_barre_produit FROM Produit WHERE IDProduit = ?', [$valide->getIdProduit()]);
        self::assertSame($codeAvant, $ligne['code_barre_produit']);
    }

    /**
     * Génération sélective ou en masse : sur un lot mêlant un produit sans
     * code et le candidat éligible d'un doublon, les DEUX sont régénérés
     * dans la même exécution (une seule transaction, CLAUDE.md règle 5).
     */
    public function testExecuteEnMasseRegenereLesDeuxTypesDeCandidatsEnsemble(): void
    {
        $sansCode = $this->creerProduitSansCodeBarre();
        [, $plusRecent] = $this->creerDoublon();

        $resultat = $this->useCase->execute(
            [(string) $sansCode->getIdProduit(), (string) $plusRecent->getIdProduit()],
            'testeur.uc-m2-06',
        );

        self::assertCount(2, $resultat->produitsRegeneres);
    }

    private function referenceJetable(): string
    {
        return sprintf('T5%s%02d', substr(uniqid(), -12), $this->compteur++);
    }

    private function creerProduitJetable(): Produit
    {
        $commande = new CreerModifierProduitCommande(
            idProduit: null,
            reference: $this->referenceJetable(),
            libelle: 'Produit jetable UC-M2-06',
            description: null,
            idMagasin: $this->magasin1->getIdMagasin(),
        );

        return $this->creerProduitUseCase->execute(null, $commande, 'testeur.uc-m2-06')->produit;
    }

    private function creerProduitSansCodeBarre(): Produit
    {
        $produit = $this->creerProduitJetable();
        $produit->setCodeBarreProduit(null);
        $this->entityManager->flush();

        return $produit;
    }

    /**
     * @return array{0: Produit, 1: Produit} [plus ancien, plus récent]
     */
    private function creerDoublon(): array
    {
        $codePartage = $this->genererCodePartageDeterministe();

        $plusAncien = $this->creerProduitJetable();
        $plusAncien->setCodeBarreProduit($codePartage);
        $plusAncien->setSaisiLe(new \DateTimeImmutable('-2 days'));

        $plusRecent = $this->creerProduitJetable();
        $plusRecent->setCodeBarreProduit($codePartage);
        $plusRecent->setSaisiLe(new \DateTimeImmutable('-1 hours'));

        $this->entityManager->flush();

        return [$plusAncien, $plusRecent];
    }

    /**
     * Code-barre '2' + 12 chiffres jetables (format RG-REF-12, clé de
     * contrôle non nécessairement valide — non pertinent ici : ce code est
     * utilisé comme simple valeur PARTAGÉE de test, jamais régénéré par
     * l'algorithme lui-même).
     */
    private function genererCodePartageDeterministe(): string
    {
        return '2'.str_pad((string) ((++$this->compteur) + 900000000), 12, '0', STR_PAD_LEFT);
    }

    /**
     * @param list<\App\Application\Result\GroupeDoublonCodeBarre> $groupes
     */
    private function trouverGroupePourCode(array $groupes, string $codeBarre): ?\App\Application\Result\GroupeDoublonCodeBarre
    {
        foreach ($groupes as $groupe) {
            if ($groupe->codeBarre === $codeBarre) {
                return $groupe;
            }
        }

        return null;
    }

    /**
     * Implémentation INDÉPENDANTE (écrite pour ce test, jamais appelée par le
     * code de production) de l'algorithme de clé de contrôle EAN-13 standard
     * (norme GS1) : poids alternés 1/3 sur les 12 premiers chiffres (position
     * 0 = poids 1), clé = (10 - somme mod 10) mod 10. Volontairement écrite
     * différemment de `GenerateurCodeBarreEan13::calculerCle()` (boucle
     * `for` sur l'index plutôt que `str_split()`/`foreach`) pour que la
     * vérification ne soit pas un simple copier-coller du code de prod.
     */
    private function calculerCleEan13Independamment(string $corps12Chiffres): int
    {
        $somme = 0;

        for ($position = 0; $position < 12; ++$position) {
            $poids = 0 === $position % 2 ? 1 : 3;
            $somme += ((int) $corps12Chiffres[$position]) * $poids;
        }

        return (10 - $somme % 10) % 10;
    }
}
