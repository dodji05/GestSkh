<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * M1 — ajout du cloisonnement par magasin à la table `user`.
 *
 * EXCEPTION À CLAUDE.md RÈGLE #1 (structure figée) : La table `user` est une
 * table legacy, mais le cloisonnement par magasin est une EXIGENCE FONCTIONNELLE
 * non négociable pour la sécurité de l'application. Cette exception est
 * explicitement validée dans :
 *   - docs/Lot3/10_Securite.md §2 (« Cloisonnement par magasin »)
 *   - docs/00_AVENANT_Revision_v2.md §3
 *
 * La colonne `IDMagasin` est NULLABLE par défaut pour ne pas affecter les
 * 2 lignes déjà présentes en base (données de test placeholder).
 *
 * Le DDL ci-dessous a été relu à la main : la contrainte de clé étrangère
 * porte un nom LISIBLE (`fk_user_magasin`), conformément au style établi
 * dans Version20260725133233.php.
 */
final class Version20260804141426 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'M1 — ajout du cloisonnement par magasin à la table user';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `user` ADD `IDMagasin` BIGINT DEFAULT NULL');
        $this->addSql('ALTER TABLE `user` ADD CONSTRAINT fk_user_magasin FOREIGN KEY (`IDMagasin`) REFERENCES `Magasin` (`IDMagasin`)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `user` DROP FOREIGN KEY fk_user_magasin');
        $this->addSql('ALTER TABLE `user` DROP COLUMN `IDMagasin`');
    }
}
