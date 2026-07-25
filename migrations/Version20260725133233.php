<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * M0 — création des 4 tables nouvelles.
 *
 * Le DDL ci-dessous a été produit par `doctrine:migrations:diff` puis relu et
 * complété à la main sur trois points que l'ORM ne sait pas exprimer :
 *
 *  1. les contraintes de clé étrangère portent des noms LISIBLES
 *     (`fk_mouvementstock_produit` plutôt que `FK_A1036E5C429B6720`) : le schéma
 *     est partagé avec les DBA de l'application WinDev pendant la cohabitation,
 *     et c'est ce nom qui apparaît dans les messages d'erreur MySQL. Ce
 *     renommage est sans effet sur `migrations:diff` : le comparateur DBAL
 *     apparie les clés étrangères par STRUCTURE, pas par nom
 *     (Doctrine\DBAL\Schema\Comparator::compareTables) ;
 *  2. les contraintes CHECK, que Doctrine ne modélise pas du tout ;
 *  3. `SaisiLe` / `DateAction` en DATETIME(3) — via le type applicatif
 *     `datetime_immutable_ms`
 *     (App\Infrastructure\Doctrine\Type\DateTimeImmutableMillisecondType).
 *
 * Les noms d'INDEX, eux, sont comparés par nom : ils sont donc déclarés dans les
 * attributs #[ORM\Index] / #[ORM\UniqueConstraint] des entités, pas inventés ici.
 */
final class Version20260725133233 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'M0 — création des 4 tables nouvelles (MouvementStock, AuditLog, Inventaire, LigneInventaire) en utf8mb4';
    }

    public function up(Schema $schema): void
    {
        // --- AuditLog -------------------------------------------------------
        // AnciennesValeurs / NouvellesValeurs : LONGTEXT et NON pas JSON natif.
        // Dictionnaire B.4 + CLAUDE.md règle 7 : l'application WinDev écrit aussi
        // dans cette table ; une colonne JSON native rejetterait en dur toute
        // écriture non strictement valide. La sémantique JSON est garantie
        // applicativement (App\Domain\Entity\AuditLog).
        // DateAction : DATETIME(3) — le « Quand » de la piste d'audit est daté à
        // la milliseconde (Lot3/11_Matrice_Tracabilite).
        $this->addSql('CREATE TABLE AuditLog ('
            . 'IDAudit BIGINT UNSIGNED AUTO_INCREMENT NOT NULL, '
            . 'DateAction DATETIME(3) NOT NULL, '
            . 'Utilisateur VARCHAR(180) NOT NULL, '
            . 'SessionId VARCHAR(64) DEFAULT NULL, '
            . 'Action VARCHAR(40) NOT NULL, '
            . 'Entite VARCHAR(50) DEFAULT NULL, '
            . 'IDEntite BIGINT DEFAULT NULL, '
            . 'NumDocument VARCHAR(50) DEFAULT NULL, '
            . 'IDMagasin BIGINT DEFAULT NULL, '
            . 'Motif VARCHAR(255) DEFAULT NULL, '
            . 'AnciennesValeurs LONGTEXT DEFAULT NULL, '
            . 'NouvellesValeurs LONGTEXT DEFAULT NULL, '
            . 'Application VARCHAR(10) NOT NULL, '
            . 'INDEX idx_auditlog_dateaction (DateAction), '
            . 'INDEX idx_auditlog_entite_identite (Entite, IDEntite), '
            . 'INDEX idx_auditlog_utilisateur (Utilisateur), '
            . 'INDEX idx_auditlog_action (Action), '
            . 'INDEX idx_auditlog_numdocument (NumDocument), '
            . 'PRIMARY KEY (IDAudit)'
            . ') DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');

        // --- Inventaire -----------------------------------------------------
        $this->addSql('CREATE TABLE Inventaire ('
            . 'IDInventaire BIGINT UNSIGNED AUTO_INCREMENT NOT NULL, '
            . 'NumInventaire VARCHAR(50) NOT NULL, '
            . 'Statut VARCHAR(20) NOT NULL, '
            . 'DateInventaire DATE NOT NULL, '
            . 'Commentaire LONGTEXT DEFAULT NULL, '
            . 'SaisiPar VARCHAR(180) NOT NULL, '
            . 'SaisiLe DATETIME NOT NULL, '
            . 'ValidePar VARCHAR(180) DEFAULT NULL, '
            . 'ValideLe DATETIME DEFAULT NULL, '
            . 'IDMagasin BIGINT NOT NULL, '
            . 'INDEX idx_inventaire_magasin (IDMagasin), '
            . 'UNIQUE INDEX uniq_inventaire_numinventaire (NumInventaire), '
            . 'PRIMARY KEY (IDInventaire)'
            . ') DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');

        // --- LigneInventaire ------------------------------------------------
        // IDInventaire est BIGINT UNSIGNED : il doit être du même type que la PK
        // référencée (Inventaire.IDInventaire), sinon MySQL refuse la FK.
        // IDProduit reste BIGINT SIGNÉ : il référence Produit.IDProduit, colonne
        // legacy à structure figée.
        $this->addSql('CREATE TABLE LigneInventaire ('
            . 'IDLigneInventaire BIGINT UNSIGNED AUTO_INCREMENT NOT NULL, '
            . 'Référence VARCHAR(20) DEFAULT NULL, '
            . 'Libellé VARCHAR(100) DEFAULT NULL, '
            . 'QtéThéorique BIGINT NOT NULL, '
            . 'QtéComptée BIGINT DEFAULT NULL, '
            . 'Écart BIGINT DEFAULT NULL, '
            . 'Commentaire LONGTEXT DEFAULT NULL, '
            . 'IDInventaire BIGINT UNSIGNED NOT NULL, '
            . 'IDProduit BIGINT NOT NULL, '
            . 'INDEX idx_ligneinventaire_inventaire (IDInventaire), '
            . 'INDEX idx_ligneinventaire_produit (IDProduit), '
            . 'PRIMARY KEY (IDLigneInventaire)'
            . ') DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');

        // --- MouvementStock -------------------------------------------------
        // IDMagasin : BIGINT (dictionnaire B.1) — dénormalisé depuis
        // Produit.IDMagasin, sans FK réelle (le magasin d'un mouvement vient
        // TOUJOURS du produit, jamais de l'en-tête du document).
        // Sens : CHAR(1), pas VARCHAR(1).
        // SaisiLe : DATETIME(3).
        $this->addSql('CREATE TABLE MouvementStock ('
            . 'IDMouvement BIGINT UNSIGNED AUTO_INCREMENT NOT NULL, '
            . 'IDMagasin BIGINT NOT NULL, '
            . 'TypeMouvement VARCHAR(30) NOT NULL, '
            . 'Sens CHAR(1) NOT NULL, '
            . 'Quantité BIGINT NOT NULL, '
            . 'Origine VARCHAR(10) NOT NULL, '
            . 'Application VARCHAR(10) NOT NULL, '
            . 'TypeDocumentSource VARCHAR(20) NOT NULL, '
            . 'IDDocumentSource BIGINT DEFAULT NULL, '
            . 'IDLigneDocumentSource BIGINT DEFAULT NULL, '
            . 'NumDocumentSource VARCHAR(50) DEFAULT NULL, '
            . 'TypeTiers VARCHAR(15) DEFAULT NULL, '
            . 'IDTiers BIGINT DEFAULT NULL, '
            . 'NomTiers VARCHAR(200) DEFAULT NULL, '
            . 'StockAvant BIGINT NOT NULL, '
            . 'StockAprès BIGINT NOT NULL, '
            . 'PrixUnitaire NUMERIC(15, 2) DEFAULT NULL, '
            . 'Commentaire LONGTEXT DEFAULT NULL, '
            . 'SaisiPar VARCHAR(180) NOT NULL, '
            . 'SaisiLe DATETIME(3) NOT NULL, '
            . 'IDProduit BIGINT NOT NULL, '
            . 'IDMouvementCompense BIGINT UNSIGNED DEFAULT NULL, '
            . 'INDEX idx_mouvementstock_produit (IDProduit), '
            . 'INDEX idx_mouvementstock_produit_saisile (IDProduit, SaisiLe), '
            . 'INDEX idx_mouvementstock_magasin_saisile (IDMagasin, SaisiLe), '
            . 'INDEX idx_mouvementstock_typedoc_iddoc (TypeDocumentSource, IDDocumentSource), '
            . 'INDEX idx_mouvementstock_typemouvement (TypeMouvement), '
            . 'INDEX idx_mouvementstock_saisile (SaisiLe), '
            . 'INDEX idx_mouvementstock_application (Application), '
            . 'INDEX idx_mouvementstock_mouvementcompense (IDMouvementCompense), '
            . 'PRIMARY KEY (IDMouvement), '
            // Invariants du dictionnaire B.1, posés au niveau SGBD pour valoir
            // aussi pour les écritures WinDev : la quantité est toujours
            // strictement positive (c'est `Sens` qui porte la direction), et
            // `Sens` ne prend que 'E' (entrée) ou 'S' (sortie).
            . 'CONSTRAINT chk_mouvementstock_quantite_positive CHECK (Quantité > 0), '
            . "CONSTRAINT chk_mouvementstock_sens CHECK (Sens IN ('E','S'))"
            . ') DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');

        // --- Clés étrangères (noms lisibles, cf. en-tête de classe) ----------
        $this->addSql('ALTER TABLE Inventaire ADD CONSTRAINT fk_inventaire_magasin FOREIGN KEY (IDMagasin) REFERENCES Magasin (IDMagasin)');
        $this->addSql('ALTER TABLE LigneInventaire ADD CONSTRAINT fk_ligneinventaire_inventaire FOREIGN KEY (IDInventaire) REFERENCES Inventaire (IDInventaire) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE LigneInventaire ADD CONSTRAINT fk_ligneinventaire_produit FOREIGN KEY (IDProduit) REFERENCES Produit (IDProduit) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE MouvementStock ADD CONSTRAINT fk_mouvementstock_produit FOREIGN KEY (IDProduit) REFERENCES Produit (IDProduit) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE MouvementStock ADD CONSTRAINT fk_mouvementstock_mouvementcompense FOREIGN KEY (IDMouvementCompense) REFERENCES MouvementStock (IDMouvement)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE Inventaire DROP FOREIGN KEY fk_inventaire_magasin');
        $this->addSql('ALTER TABLE LigneInventaire DROP FOREIGN KEY fk_ligneinventaire_inventaire');
        $this->addSql('ALTER TABLE LigneInventaire DROP FOREIGN KEY fk_ligneinventaire_produit');
        $this->addSql('ALTER TABLE MouvementStock DROP FOREIGN KEY fk_mouvementstock_produit');
        $this->addSql('ALTER TABLE MouvementStock DROP FOREIGN KEY fk_mouvementstock_mouvementcompense');
        $this->addSql('DROP TABLE LigneInventaire');
        $this->addSql('DROP TABLE Inventaire');
        $this->addSql('DROP TABLE AuditLog');
        $this->addSql('DROP TABLE MouvementStock');
    }
}
