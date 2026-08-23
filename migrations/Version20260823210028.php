<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Ajout de `BonLivraison.NumProforma` (numéro de facture proforma du BL).
 *
 * EXCEPTION À CLAUDE.md RÈGLE #1 (structure figée) : `BonLivraison`
 * (Dictionnaire A.3) est une table LEGACY WinDev, partagée en cohabitation
 * avec l'application WinDev en production (CLAUDE.md règle #7). Cette
 * exception est DISTINCTE de celle de Version20260804141426.php
 * (`user.IDMagasin`), qui portait sur une table CIBLE Symfony et non sur
 * une table legacy. Ici, c'est bien une table figée du schéma legacy qui
 * reçoit une colonne — décision explicite du porteur de projet
 * (2026-08-23), voir
 * docs/00_REVISION_v2.4_Champs_Facture_Proforma_Livraison.md.
 *
 * La colonne `NumProforma` est NULLABLE : l'application WinDev ne la
 * remplira jamais (NULL de son côté), donc aucun impact sur son
 * fonctionnement existant.
 *
 * Note d'outillage : `doctrine:migrations:diff` ne détecte PAS ce
 * changement. Cause vérifiée dans le code source de doctrine/migrations
 * 3.9.7 (`Generator\DiffGenerator::createToSchema()`) : le filtre DBAL
 * `schema_filter` de config/packages/doctrine.yaml (via
 * `Configuration::getSchemaAssetsFilter()`) est réappliqué explicitement
 * au schéma « to » (dérivé du mapping ORM), qui DROP toute table ne
 * matchant pas le filtre — dont `BonLivraison` — avant la comparaison.
 * Autrement dit, `migrations:diff` NARROWS les deux côtés de la
 * comparaison au filtre (contrairement au commentaire de doctrine.yaml,
 * qui décrit un réélargissement propre à `Doctrine\ORM\Tools\SchemaTool`,
 * utilisé par `doctrine:schema:update` — pas par `migrations:diff`, qui
 * vient du paquet `doctrine/migrations` et a sa propre logique,
 * indépendante de `SchemaTool`). Ce DDL a donc été écrit à la main, en ne
 * reprenant QUE le changement demandé (aucun autre écart de schéma
 * inclus).
 */
final class Version20260823210028 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajout de BonLivraison.NumProforma (exception validée à la structure figée)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `BonLivraison` ADD `NumProforma` VARCHAR(50) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `BonLivraison` DROP COLUMN `NumProforma`');
    }
}
