<?php

declare(strict_types=1);

namespace App\Infrastructure\Doctrine;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Retire `doctrine:schema:update` et `doctrine:schema:drop` du conteneur.
 *
 * POURQUOI. La structure des 15 tables legacy est FIGÉE (CLAUDE.md règle 1) et
 * la base est partagée en production avec l'application WinDev (règle 7).
 * `doctrine:schema:update` compare le mapping ORM à la base réelle et propose de
 * « corriger » la seconde — c'est-à-dire de détruire la structure figée.
 * Constaté par `--dump-sql` sur ce dépôt le 2026-07-25, entre autres :
 *
 *     ALTER TABLE Magasinier DROP bbb;                          -- colonne legacy supprimée
 *     ALTER TABLE LigneCde   DROP FOREIGN KEY `LigneCde_ibfk_1`;
 *     ALTER TABLE LigneCde   ADD CONSTRAINT FK_74A0F8EFF0E50D55
 *         FOREIGN KEY (IDCommande) REFERENCES Commande (IDCommande);  -- CASCADE perdu
 *     DROP INDEX WDIDX_BonCommande_NuméroBonCommandeIDClient ON Commande;
 *
 * Cinq clés étrangères legacy portent `ON DELETE CASCADE` (BonLivraison_ibfk_1,
 * LigneBL_ibfk_1/2, LigneCde_ibfk_1/2) ; la commande les recrée SANS ce
 * comportement, sur lequel WinDev s'appuie — régression silencieuse, invisible
 * tant qu'aucune suppression n'a lieu.
 *
 * `schema_filter` NE protège PAS de cela : SchemaTool réélargit délibérément le
 * filtre pour inclure toute table connue de l'ORM (voir le commentaire détaillé
 * dans config/packages/doctrine.yaml).
 *
 * PORTÉE. Cette passe est une garantie au niveau APPLICATIF/CONSOLE : les deux
 * commandes deviennent introuvables (`Command "doctrine:schema:update" is not
 * defined`). Elle est complémentaire — et non substituable — à la restriction
 * de privilèges DDL au niveau de l'utilisateur MySQL, reportée à un module
 * ultérieur (décision validée). Elle est aussi beaucoup moins coûteuse.
 *
 * NON CONCERNÉES : `doctrine:schema:validate`, `doctrine:migrations:*`,
 * `doctrine:mapping:info` et toutes les autres commandes doctrine restent
 * disponibles. `doctrine:schema:create` est laissée en place : elle échoue
 * d'elle-même sur une base dont les tables existent déjà, et n'émet aucun
 * ALTER/DROP.
 */
final class RemoveDangerousSchemaCommandsPass implements CompilerPassInterface
{
    /**
     * Identifiants de service des commandes retirées (doctrine/doctrine-bundle).
     *
     * @var list<string>
     */
    private const COMMANDES_INTERDITES = [
        'doctrine.schema_update_command', // doctrine:schema:update
        'doctrine.schema_drop_command',   // doctrine:schema:drop
    ];

    public function process(ContainerBuilder $container): void
    {
        foreach (self::COMMANDES_INTERDITES as $id) {
            // Garde-fou : l'identifiant peut changer d'une version de
            // doctrine-bundle à l'autre. On ne veut pas casser le build pour ça
            // — le test d'architecture et `console list doctrine` restent les
            // vérifications de référence.
            if ($container->hasDefinition($id)) {
                $container->removeDefinition($id);
            }
        }
    }
}
