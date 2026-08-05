<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * M1 — ajout du cloisonnement par magasin à la table `user`.
 *
 * EXCEPTION À CLAUDE.md RÈGLE #1 (structure figée) : `user` (Dictionnaire A.15,
 * table CIBLE Symfony — pas une table WinDev legacy) reçoit une colonne pour
 * porter le cloisonnement par magasin, une exigence fonctionnelle non
 * négociable pour la sécurité de l'application. Le BESOIN lui-même est posé
 * par docs/Lot3/10_Securite.md §2 et docs/00_AVENANT_Revision_v2.md §3 —
 * **mais ces deux sections décrivent littéralement le mécanisme INVERSE**
 * (« table de configuration applicative, `user` ne pouvant recevoir de
 * colonne »), rejeté ici au profit d'une colonne directe. Décision explicite
 * du porteur de projet (voir CLAUDE.md règle #1, qui documente la même
 * réserve) ; les deux documents cités restent à mettre à jour.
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
