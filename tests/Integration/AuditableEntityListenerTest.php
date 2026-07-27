<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Domain\Entity\AuditLog;
use App\Domain\Entity\Magasin;
use App\Domain\Entity\Magasinier;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A-03 (docs/Lot3/12_Plan_de_Tests.md) — l'étage 2 de l'audit, le FILET DE
 * SÉCURITÉ, éprouvé par le vrai listener `onFlush` de Doctrine.
 *
 * Rien n'est simulé ici : aucun double, aucun appel direct à
 * AuditableEntityListener. On modifie une entité et on appelle `flush()` — le
 * listener réel, câblé par le tag `doctrine.event_listener` de services.yaml,
 * doit faire le reste. C'est le seul test qui prouve que ce câblage fonctionne.
 *
 * Les trois règles de l'étage 2 sont couvertes :
 *  1. les INSERTIONS ne sont pas journalisées (choix assumé, pas un oubli) —
 *     vérifié dans chacun des deux tests qui créent une entité ;
 *  2. une MODIFICATION ne journalise QUE le champ modifié, pas l'entité entière ;
 *     une SUPPRESSION journalise au contraire l'instantané intégral ;
 *  3. seules les entités marquées `Audited` sont couvertes — liste blanche
 *     explicite, prouvée par le test négatif sur Magasin.
 *
 * Isolation : chaque test est encadré par une transaction DBAL annulée en fin
 * de parcours. C'est indispensable et non cosmétique — les lignes AuditLog
 * produites par le listener ne pourraient PAS être supprimées après coup
 * (immuabilité, CLAUDE.md règle 6 ; aucun DELETE accordé à `skh_app`). Les
 * entités jetables Magasinier/Magasin disparaissent par le même rollback.
 * En complément, chaque valeur écrite porte un marqueur unique par exécution :
 * la suite reste donc déterministe même si une ligne d'une exécution
 * antérieure avait survécu.
 */
final class AuditableEntityListenerTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
    }

    /**
     * A-03 — une MODIFICATION sur une entité `Audited` produit automatiquement
     * une entrée d'audit ne contenant QUE le champ réellement modifié.
     */
    public function testUneModificationSurUneEntiteAuditeeEstJournaliseeAvecLeSeulChampModifie(): void
    {
        $marqueur = uniqid('A03m-', true);
        $telephoneInitial = '01-'.$marqueur;
        $telephoneModifie = '02-'.$marqueur;

        $this->connection->beginTransaction();

        try {
            $magasinier = new Magasinier();
            $magasinier->setNom('T7-'.$marqueur);
            $magasinier->setPrenom('Prénom-'.$marqueur);
            $magasinier->setTelephone($telephoneInitial);
            $magasinier->setType('MAGASINIER');
            $magasinier->setEstActive(true);

            $this->entityManager->persist($magasinier);
            $this->entityManager->flush();

            $id = $magasinier->getIdMagasinier();
            self::assertNotNull($id, 'Précondition : le magasinier jetable doit avoir été inséré.');

            // Règle 1 de l'étage 2 : la CRÉATION relève de l'étage 1 (Domain
            // Events) et n'est jamais journalisée ici — sinon chaque création
            // métier produirait un doublon systématique.
            self::assertSame(
                0,
                $this->compterEntreesPour('Magasinier', $id),
                'Le filet ne doit PAS journaliser les insertions : c\'est le rôle de l\'étage 1 (doublon sinon).',
            );

            // ---- L'acte testé : une seule propriété modifiée, un seul flush.
            $magasinier->setTelephone($telephoneModifie);
            $this->entityManager->flush();

            self::assertSame(
                $telephoneModifie,
                $this->connection->fetchOne('SELECT `Téléphone` FROM Magasinier WHERE IDMagasinier = ?', [$id]),
                'Précondition : la modification doit avoir réellement atteint la base.',
            );

            $entrees = $this->relireEntreesPour('Magasinier', $id);
            self::assertCount(1, $entrees, 'Une modification doit produire exactement une entrée d\'audit — ni zéro, ni deux.');

            $entree = $entrees[0];
            self::assertSame('MODIFICATION', $entree->getAction(), 'A-03 : Action doit valoir MODIFICATION.');
            self::assertSame('Magasinier', $entree->getEntite(), 'A-03 : Entite doit porter le nom court de la classe.');
            self::assertSame($id, $entree->getIdEntite(), 'A-03 : IDEntite doit désigner la ligne modifiée.');
            self::assertSame('system', $entree->getUtilisateur(), 'A-03 : les actions automatiques sont signées « system » (Dictionnaire B.4).');
            self::assertSame('SYMFONY', $entree->getApplication(), 'CLAUDE.md règle 7 : toute écriture Symfony est signée SYMFONY.');

            // Le cœur du test : un DIFF, pas un instantané. Un assertSame sur le
            // tableau entier prouve d'un coup la clé, la valeur, ET l'absence de
            // tout autre champ — un `assertArrayHasKey` laisserait passer une
            // régression qui journaliserait l'entité complète.
            self::assertSame(
                ['telephone' => $telephoneInitial],
                $entree->getAnciennesValeurs(),
                'A-03 : AnciennesValeurs ne doit contenir QUE le champ modifié, avec sa valeur d\'avant.',
            );
            self::assertSame(
                ['telephone' => $telephoneModifie],
                $entree->getNouvellesValeurs(),
                'A-03 : NouvellesValeurs ne doit contenir QUE le champ modifié, avec sa valeur d\'après.',
            );
        } finally {
            $this->connection->rollBack();
        }
    }

    /**
     * A-03 — une SUPPRESSION sur une entité `Audited` produit un instantané
     * INTÉGRAL de l'état d'origine : la ligne disparaît de la base, un diff ne
     * suffirait pas à reconstituer l'histoire (Matrice de traçabilité §6).
     *
     * Le magasinier créé ici n'est rattaché à aucun Magasin : c'est la seule
     * table qui référence Magasinier (contrainte `Magasin_ibfk_1`), la
     * suppression ne peut donc violer aucune clé étrangère.
     */
    public function testUneSuppressionSurUneEntiteAuditeeEstJournaliseeAvecLInstantaneIntegral(): void
    {
        $marqueur = uniqid('A03s-', true);

        $this->connection->beginTransaction();

        try {
            $magasinier = new Magasinier();
            $magasinier->setNom('T7-'.$marqueur);
            $magasinier->setPrenom('Prénom-'.$marqueur);
            $magasinier->setTelephone('03-'.$marqueur);
            $magasinier->setType('SECRETAIRE');
            $magasinier->setEstActive(true);

            $this->entityManager->persist($magasinier);
            $this->entityManager->flush();

            $id = $magasinier->getIdMagasinier();
            self::assertNotNull($id, 'Précondition : le magasinier jetable doit avoir été inséré.');
            self::assertSame(
                0,
                $this->compterEntreesPour('Magasinier', $id),
                'Le filet ne doit PAS journaliser les insertions.',
            );

            // On repart d'une entité RELUE depuis la base, et non de l'objet
            // encore en mémoire : c'est le cas réel (on supprime une ligne
            // existante), et l'instantané est alors celui des données lues, pas
            // celui d'un objet fraîchement inséré dans le même UnitOfWork.
            $this->entityManager->clear();
            $aSupprimer = $this->entityManager->getRepository(Magasinier::class)->find($id);
            self::assertInstanceOf(Magasinier::class, $aSupprimer);

            // ---- L'acte testé.
            $this->entityManager->remove($aSupprimer);
            $this->entityManager->flush();

            self::assertSame(
                0,
                (int) $this->connection->fetchOne('SELECT COUNT(*) FROM Magasinier WHERE IDMagasinier = ?', [$id]),
                'Précondition : la suppression doit avoir réellement atteint la base.',
            );

            $entrees = $this->relireEntreesPour('Magasinier', $id);
            self::assertCount(1, $entrees, 'Une suppression doit produire exactement une entrée d\'audit.');

            $entree = $entrees[0];
            self::assertSame('SUPPRESSION', $entree->getAction(), 'A-03 : Action doit valoir SUPPRESSION.');
            self::assertSame('Magasinier', $entree->getEntite());
            self::assertSame($id, $entree->getIdEntite());
            self::assertSame('system', $entree->getUtilisateur());
            self::assertSame('SYMFONY', $entree->getApplication());

            self::assertNull(
                $entree->getNouvellesValeurs(),
                'A-03 : une suppression n\'a pas de « valeurs après » — NouvellesValeurs doit rester NULL.',
            );

            $anciennes = $entree->getAnciennesValeurs();
            self::assertIsArray($anciennes);

            // Instantané INTÉGRAL : tous les champs mappés de l'entité, y compris
            // ceux que le test n'a jamais touchés. La colonne `bbb`, volontairement
            // non mappée (Dictionnaire A.12), reste hors du périmètre.
            // ksort des deux côtés : l'ordre des champs dépend des métadonnées
            // Doctrine, il n'a aucune valeur métier — mais les clés, les valeurs
            // et leurs TYPES en ont, d'où assertSame et non assertEquals.
            // `idMagasinier` est un ENTIER dans l'instantané, alors que
            // Magasinier::getIdMagasinier() renvoie une chaîne : l'instantané
            // provient de UnitOfWork::getOriginalEntityData(), qui conserve la
            // valeur telle que produite par DBAL (BigIntType rend un int tant
            // que la valeur tient dans un entier PHP) — la conversion en chaîne
            // n'a lieu qu'à l'affectation de la propriété typée `?string`.
            // Sans conséquence : l'identifiant faisant foi pour la piste
            // d'audit est la colonne IDEntite, vérifiée ci-dessus.
            $attendu = [
                'idMagasinier' => (int) $id,
                'nom' => 'T7-'.$marqueur,
                'prenom' => 'Prénom-'.$marqueur,
                'telephone' => '03-'.$marqueur,
                'type' => 'SECRETAIRE',
                'estActive' => true,
            ];
            ksort($attendu);
            ksort($anciennes);

            self::assertSame(
                $attendu,
                $anciennes,
                'A-03 : AnciennesValeurs doit porter l\'instantané complet de l\'état d\'origine, pas un diff.',
            );
        } finally {
            $this->connection->rollBack();
        }
    }

    /**
     * Le filet est une LISTE BLANCHE : `Magasin` n'implémente pas `Audited`, sa
     * modification ne doit produire strictement aucune entrée d'audit.
     *
     * L'absence est prouvée sur le total de la table, pas seulement sur les
     * lignes portant `Entite = 'Magasin'` : une régression qui journaliserait
     * l'entité sous un autre nom serait tout de même détectée.
     */
    public function testUneEntiteNonMarqueeAuditedNeProduitAucuneEntreeDAudit(): void
    {
        $marqueur = uniqid('A03n-', true);
        $nomInitial = 'T7i-'.substr($marqueur, -12);
        $nomModifie = 'T7m-'.substr($marqueur, -12);

        $this->connection->beginTransaction();

        try {
            // Relevé pris AVANT toute écriture : le test couvre ainsi d'un seul
            // tenant la création ET la modification du Magasin.
            $totalAvant = $this->compterTotalEntrees();

            $magasin = new Magasin();
            $magasin->setNomMagasin($nomInitial);
            $magasin->setEstActive(true);

            $this->entityManager->persist($magasin);
            $this->entityManager->flush();

            $id = $magasin->getIdMagasin();
            self::assertNotNull($id, 'Précondition : le magasin jetable doit avoir été inséré.');

            // ---- L'acte testé.
            $magasin->setNomMagasin($nomModifie);
            $this->entityManager->flush();

            self::assertSame(
                $nomModifie,
                $this->connection->fetchOne('SELECT NomMagasin FROM Magasin WHERE IDMagasin = ?', [$id]),
                'Précondition : la modification doit avoir réellement atteint la base — sans quoi le test ne prouverait rien.',
            );

            self::assertSame(
                $totalAvant,
                $this->compterTotalEntrees(),
                'Le filet ne doit journaliser QUE les entités marquées Audited : ni la création ni la modification d\'un Magasin ne doit faire apparaître la moindre ligne AuditLog, sous quelque nom d\'entité que ce soit.',
            );
            self::assertSame(
                0,
                $this->compterEntreesPour('Magasin', $id),
                'Aucune entrée ne doit référencer ce Magasin.',
            );
        } finally {
            $this->connection->rollBack();
        }
    }

    /**
     * @return list<AuditLog>
     */
    private function relireEntreesPour(string $entite, string $idEntite): array
    {
        // clear() : on relit depuis la base, jamais depuis l'identity map — le
        // listener injecte ses entrées dans l'UnitOfWork, elles y seraient donc
        // encore présentes en mémoire sans preuve d'écriture.
        $this->entityManager->clear();

        return array_values($this->entityManager->getRepository(AuditLog::class)->findBy([
            'entite' => $entite,
            'idEntite' => $idEntite,
        ], ['idAudit' => 'ASC']));
    }

    private function compterEntreesPour(string $entite, string $idEntite): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM AuditLog WHERE Entite = ? AND IDEntite = ?',
            [$entite, $idEntite],
        );
    }

    private function compterTotalEntrees(): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM AuditLog');
    }
}
