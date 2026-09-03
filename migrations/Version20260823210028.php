<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Synchronise l'environnement de développement/test avec une colonne qui
 * EXISTE DÉJÀ en base de production : `BonLivraison.NumFactureProfomat`
 * (faute figée dans l'orthographe legacy, même patron que
 * `NomFourniseur`/`DerniereConnexioon` — dictionnaire de données).
 *
 * CORRECTIF (03/09/2026) : la décision initiale du 2026-08-23
 * (docs/00_REVISION_v2.4_Champs_Facture_Proforma_Livraison.md) affirmait à
 * tort qu'aucune colonne equivalente n'existait côté legacy, et cette
 * migration créait une colonne séparée `NumProforma`. Le porteur de projet
 * a signalé que `NumFactureProfomat` existe déjà en production — la
 * colonne a donc été renommée dans cette même migration plutôt que d'en
 * garder deux distinctes. Cette migration N'A JAMAIS TOURNÉ en production
 * (déploiement non encore effectué à cette date) : seuls les
 * environnements de développement/test, dont le dump legacy de référence
 * (docs/skh_db_*.sql) ne porte pas cette colonne, en ont besoin. En
 * production, `NumFactureProfomat` existe déjà nativement — cette
 * migration n'y sera jamais exécutée (marquée "déjà appliquée" dans
 * doctrine_migration_versions au moment du déploiement, voir
 * docs/deploiement_creation_tables_symfony.sql).
 *
 * Ce n'est PAS une nouvelle exception à CLAUDE.md règle #1 : on ne modifie
 * ni n'invente rien côté legacy réel, on fait seulement rattraper à notre
 * copie de développement une colonne qui existe déjà en production.
 *
 * Note d'outillage (inchangée) : `doctrine:migrations:diff` ne détecte PAS
 * ce changement — cause détaillée dans
 * docs/00_REVISION_v2.4_Champs_Facture_Proforma_Livraison.md.
 */
final class Version20260823210028 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajout de BonLivraison.NumFactureProfomat en dev/test (existe déjà en production, dictionnaire A.3)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `BonLivraison` ADD `NumFactureProfomat` VARCHAR(50) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `BonLivraison` DROP COLUMN `NumFactureProfomat`');
    }
}
