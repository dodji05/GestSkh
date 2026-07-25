<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260725133233 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'M0 — création des 4 tables nouvelles (MouvementStock, AuditLog, Inventaire, LigneInventaire) en utf8mb4';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE AuditLog (IDAudit BIGINT AUTO_INCREMENT NOT NULL, DateAction DATETIME NOT NULL, Utilisateur VARCHAR(180) NOT NULL, SessionId VARCHAR(64) DEFAULT NULL, Action VARCHAR(40) NOT NULL, Entite VARCHAR(50) DEFAULT NULL, IDEntite BIGINT DEFAULT NULL, NumDocument VARCHAR(50) DEFAULT NULL, IDMagasin BIGINT DEFAULT NULL, Motif VARCHAR(255) DEFAULT NULL, AnciennesValeurs JSON DEFAULT NULL, NouvellesValeurs JSON DEFAULT NULL, Application VARCHAR(10) NOT NULL, INDEX idx_auditlog_dateaction (DateAction), INDEX idx_auditlog_entite_identite (Entite, IDEntite), INDEX idx_auditlog_utilisateur (Utilisateur), INDEX idx_auditlog_action (Action), INDEX idx_auditlog_numdocument (NumDocument), PRIMARY KEY (IDAudit)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('CREATE TABLE Inventaire (IDInventaire BIGINT AUTO_INCREMENT NOT NULL, NumInventaire VARCHAR(50) NOT NULL, Statut VARCHAR(20) NOT NULL, DateInventaire DATE NOT NULL, Commentaire LONGTEXT DEFAULT NULL, SaisiPar VARCHAR(180) NOT NULL, SaisiLe DATETIME NOT NULL, ValidePar VARCHAR(180) DEFAULT NULL, ValideLe DATETIME DEFAULT NULL, IDMagasin BIGINT NOT NULL, UNIQUE INDEX UNIQ_7CD42330F0E8BD04 (NumInventaire), INDEX IDX_7CD423303F91D420 (IDMagasin), PRIMARY KEY (IDInventaire)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('CREATE TABLE LigneInventaire (IDLigneInventaire BIGINT AUTO_INCREMENT NOT NULL, Référence VARCHAR(20) DEFAULT NULL, Libellé VARCHAR(100) DEFAULT NULL, QtéThéorique BIGINT NOT NULL, QtéComptée BIGINT DEFAULT NULL, Écart BIGINT DEFAULT NULL, Commentaire LONGTEXT DEFAULT NULL, IDInventaire BIGINT NOT NULL, IDProduit BIGINT NOT NULL, INDEX IDX_7668B33B2FD06A25 (IDInventaire), INDEX IDX_7668B33B429B6720 (IDProduit), PRIMARY KEY (IDLigneInventaire)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('CREATE TABLE MouvementStock (IDMouvement BIGINT AUTO_INCREMENT NOT NULL, IDMagasin INT NOT NULL, TypeMouvement VARCHAR(30) NOT NULL, Sens VARCHAR(1) NOT NULL, Quantité BIGINT NOT NULL, Origine VARCHAR(10) NOT NULL, Application VARCHAR(10) NOT NULL, TypeDocumentSource VARCHAR(20) NOT NULL, IDDocumentSource BIGINT DEFAULT NULL, IDLigneDocumentSource BIGINT DEFAULT NULL, NumDocumentSource VARCHAR(50) DEFAULT NULL, TypeTiers VARCHAR(15) DEFAULT NULL, IDTiers BIGINT DEFAULT NULL, NomTiers VARCHAR(200) DEFAULT NULL, StockAvant BIGINT NOT NULL, StockAprès BIGINT NOT NULL, PrixUnitaire NUMERIC(15, 2) DEFAULT NULL, Commentaire LONGTEXT DEFAULT NULL, SaisiPar VARCHAR(180) NOT NULL, SaisiLe DATETIME NOT NULL, IDProduit BIGINT NOT NULL, IDMouvementCompense BIGINT DEFAULT NULL, INDEX IDX_A1036E5C429B6720 (IDProduit), INDEX IDX_A1036E5C21AF6C08 (IDMouvementCompense), INDEX idx_mouvementstock_produit_saisile (IDProduit, SaisiLe), INDEX idx_mouvementstock_magasin_saisile (IDMagasin, SaisiLe), INDEX idx_mouvementstock_typedoc_iddoc (TypeDocumentSource, IDDocumentSource), INDEX idx_mouvementstock_typemouvement (TypeMouvement), INDEX idx_mouvementstock_saisile (SaisiLe), INDEX idx_mouvementstock_application (Application), PRIMARY KEY (IDMouvement), CONSTRAINT chk_mouvementstock_quantite_positive CHECK (Quantité > 0)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('ALTER TABLE Inventaire ADD CONSTRAINT FK_7CD423303F91D420 FOREIGN KEY (IDMagasin) REFERENCES Magasin (IDMagasin)');
        $this->addSql('ALTER TABLE LigneInventaire ADD CONSTRAINT FK_7668B33B2FD06A25 FOREIGN KEY (IDInventaire) REFERENCES Inventaire (IDInventaire) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE LigneInventaire ADD CONSTRAINT FK_7668B33B429B6720 FOREIGN KEY (IDProduit) REFERENCES Produit (IDProduit) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE MouvementStock ADD CONSTRAINT FK_A1036E5C429B6720 FOREIGN KEY (IDProduit) REFERENCES Produit (IDProduit) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE MouvementStock ADD CONSTRAINT FK_A1036E5C21AF6C08 FOREIGN KEY (IDMouvementCompense) REFERENCES MouvementStock (IDMouvement)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE Inventaire DROP FOREIGN KEY FK_7CD423303F91D420');
        $this->addSql('ALTER TABLE LigneInventaire DROP FOREIGN KEY FK_7668B33B2FD06A25');
        $this->addSql('ALTER TABLE LigneInventaire DROP FOREIGN KEY FK_7668B33B429B6720');
        $this->addSql('ALTER TABLE MouvementStock DROP FOREIGN KEY FK_A1036E5C429B6720');
        $this->addSql('ALTER TABLE MouvementStock DROP FOREIGN KEY FK_A1036E5C21AF6C08');
        $this->addSql('DROP TABLE AuditLog');
        $this->addSql('DROP TABLE Inventaire');
        $this->addSql('DROP TABLE LigneInventaire');
        $this->addSql('DROP TABLE MouvementStock');
    }
}
