<?php

declare(strict_types=1);

namespace App\Infrastructure\Doctrine\Type;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Exception\InvalidFormat;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Doctrine\DBAL\Types\Type;

/**
 * Type Doctrine « DATETIME(3) » — horodatage à la milliseconde.
 *
 * Pourquoi ce type existe : le dictionnaire de données (Partie B) impose
 * `DATETIME(3)` sur `MouvementStock.SaisiLe` et `AuditLog.DateAction`
 * (cf. Lot3/11_Matrice_Tracabilite — le « Quand » de la piste d'audit est
 * daté à la milliseconde). Le type natif `datetime_immutable` de DBAL ne
 * convient pas pour DEUX raisons cumulatives :
 *
 *  1. sa déclaration SQL est `DATETIME` sans précision fractionnaire ;
 *  2. même en forçant `DATETIME(3)` côté DDL, il sérialise la valeur PHP avec
 *     le format `Y-m-d H:i:s` (AbstractPlatform::getDateTimeFormatString()) —
 *     la fraction est donc perdue AVANT d'atteindre MySQL, qui n'enregistre
 *     alors que des `.000`.
 *
 * Ce type corrige les deux points : DDL `DATETIME(3)` et sérialisation en
 * `Y-m-d H:i:s.v` (`v` = 3 chiffres de millisecondes).
 *
 * Note de portabilité : la déclaration SQL est volontairement littérale
 * (`DATETIME(3)`) plutôt que déléguée à la plateforme. Le projet cible
 * exclusivement MySQL 8 (base partagée avec l'application WinDev), et aucune
 * plateforme DBAL n'expose d'API de précision fractionnaire portable.
 *
 * Note DBAL 4 : `requiresSQLCommentHint()` n'existe plus. Le mécanisme de
 * « comment hint » sur les colonnes a été supprimé de doctrine/dbal en 4.0
 * (vérifié sur dbal 4.4.4 : la méthode est absente de `Types\Type`). Déclarer
 * la méthode ici serait du code mort jamais appelé : elle est donc
 * délibérément omise.
 *
 * CONSÉQUENCE CONNUE — faux positif de `doctrine:migrations:diff` :
 * la suppression du comment hint prive l'introspection de tout moyen de
 * reconnaître un type applicatif. En relisant la base, DBAL voit `datetime(3)`
 * et le remappe sur le type natif `datetime_immutable` ; le comparateur constate
 * alors une différence de TYPE avec le mapping (`datetime_immutable_ms`) et
 * génère systématiquement :
 *
 *     ALTER TABLE AuditLog       CHANGE DateAction DateAction DATETIME(3) NOT NULL
 *     ALTER TABLE MouvementStock CHANGE SaisiLe    SaisiLe    DATETIME(3) NOT NULL
 *
 * Ces deux instructions sont des NO-OP (la colonne EST déjà `DATETIME(3)`, cf.
 * `SHOW CREATE TABLE`). Elles doivent être SUPPRIMÉES à la main de toute
 * migration générée — conformément à la règle du projet : aucune sortie de
 * `migrations:diff` n'est appliquée sans relecture.
 */
final class DateTimeImmutableMillisecondType extends Type
{
    /** Nom sous lequel ce type est enregistré (config/packages/doctrine.yaml). */
    public const NAME = 'datetime_immutable_ms';

    /** Format d'écriture : `v` = millisecondes sur 3 chiffres. */
    private const FORMAT_WRITE = 'Y-m-d H:i:s.v';

    /**
     * Format de lecture : `u` (microsecondes) tolère la fraction à 3 chiffres
     * que MySQL renvoie pour un DATETIME(3) (« 2026-01-01 12:00:00.123 »).
     */
    private const FORMAT_READ = 'Y-m-d H:i:s.u';

    /**
     * {@inheritDoc}
     */
    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        return 'DATETIME(3)';
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof \DateTimeImmutable) {
            return $value->format(self::FORMAT_WRITE);
        }

        throw InvalidType::new($value, self::NAME, ['null', \DateTimeImmutable::class]);
    }

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?\DateTimeImmutable
    {
        if ($value === null || $value instanceof \DateTimeImmutable) {
            return $value;
        }

        if (!\is_string($value)) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', \DateTimeImmutable::class]);
        }

        // Une valeur sans fraction (écriture WinDev sur une colonne DATETIME(3),
        // ou donnée héritée) est normalisée à `.000`. On ne peut PAS se contenter
        // d'un second createFromFormat('Y-m-d H:i:s', …) : les champs absents du
        // format sont initialisés depuis l'heure courante — les microsecondes
        // seraient alors celles de « maintenant », pas zéro.
        $normalized = str_contains($value, '.') ? $value : $value . '.000';

        $dateTime = \DateTimeImmutable::createFromFormat(self::FORMAT_READ, $normalized);

        if ($dateTime === false) {
            throw InvalidFormat::new($value, self::NAME, self::FORMAT_READ);
        }

        return $dateTime;
    }
}
