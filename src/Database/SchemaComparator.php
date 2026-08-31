<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Database;

use PDO;
use PDOStatement;
use RuntimeException;

/**
 * Driver-aware, semantic database schema snapshot.
 *
 * The contract deliberately comes from database metadata rather than comparing
 * CREATE TABLE strings. This makes whitespace, quoting and declaration order
 * irrelevant while retaining types/affinity, nullability, defaults, keys and
 * indexes as release-integrity properties.
 */
final class SchemaComparator
{
    /** @return array<string,array<string,mixed>> */
    public static function capture(PDO $pdo): array
    {
        return match ((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) {
            'sqlite' => self::captureSqlite($pdo),
            'mysql' => self::captureMysql($pdo),
            default => throw new RuntimeException('Unsupported schema comparator driver.'),
        };
    }

    /**
     * @param array<string,array<string,mixed>> $actual
     * @param array<string,array<string,mixed>> $expected
     * @return array<string,array{actual:mixed,expected:mixed}>
     */
    public static function differences(array $actual, array $expected): array
    {
        $differences = [];
        $tables = array_values(array_unique(array_merge(array_keys($actual), array_keys($expected))));
        sort($tables);
        foreach ($tables as $table) {
            $actualTable = $actual[$table] ?? null;
            $expectedTable = $expected[$table] ?? null;
            if ($actualTable !== $expectedTable) {
                $differences[$table] = ['actual' => $actualTable, 'expected' => $expectedTable];
            }
        }
        return $differences;
    }

    public static function sqliteAffinity(string $declaredType): string
    {
        $type = strtoupper($declaredType);
        if (str_contains($type, 'INT')) {
            return 'INTEGER';
        }
        if (str_contains($type, 'CHAR') || str_contains($type, 'CLOB') || str_contains($type, 'TEXT')) {
            return 'TEXT';
        }
        if ($type === '' || str_contains($type, 'BLOB')) {
            return 'BLOB';
        }
        if (str_contains($type, 'REAL') || str_contains($type, 'FLOA') || str_contains($type, 'DOUB')) {
            return 'REAL';
        }
        return 'NUMERIC';
    }

    /** @return array<string,array<string,mixed>> */
    private static function captureSqlite(PDO $pdo): array
    {
        $tables = self::queryAll(
            $pdo,
            "SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name",
            PDO::FETCH_COLUMN,
        );
        $contract = [];
        foreach ($tables as $tableValue) {
            $table = self::identifier((string) $tableValue);
            $columns = [];
            $primaryKey = [];
            foreach (self::queryAll($pdo, 'PRAGMA table_xinfo(' . self::sqliteIdentifier($table) . ')') as $column) {
                $name = (string) $column['name'];
                $pkPosition = (int) $column['pk'];
                $declaredType = self::normalizeType((string) $column['type']);
                $columns[$name] = [
                    'type' => $declaredType,
                    'affinity' => self::sqliteAffinity($declaredType),
                    'nullable' => (int) $column['notnull'] === 0 && $pkPosition === 0,
                    'default' => self::normalizeDefault($column['dflt_value']),
                    'pk_position' => $pkPosition,
                    'hidden' => (int) ($column['hidden'] ?? 0),
                ];
                if ($pkPosition > 0) {
                    $primaryKey[$pkPosition] = $name;
                }
            }
            ksort($columns);
            ksort($primaryKey);

            $indexes = [];
            $unique = [];
            foreach (self::queryAll($pdo, 'PRAGMA index_list(' . self::sqliteIdentifier($table) . ')') as $index) {
                $indexName = (string) $index['name'];
                $indexColumns = [];
                foreach (self::queryAll($pdo, 'PRAGMA index_xinfo(' . self::sqliteIdentifier($indexName) . ')') as $indexColumn) {
                    if ((int) ($indexColumn['key'] ?? 1) !== 1) {
                        continue;
                    }
                    $indexColumns[] = [
                        'name' => $indexColumn['name'] === null ? null : (string) $indexColumn['name'],
                        'expression' => (int) $indexColumn['cid'] === -2,
                        'collation' => $indexColumn['coll'] === null ? null : strtolower((string) $indexColumn['coll']),
                        'descending' => (int) $indexColumn['desc'] === 1,
                    ];
                }
                $origin = (string) $index['origin'];
                $definition = [
                    'name' => $origin === 'c' ? $indexName : '<auto:' . $origin . '>',
                    'unique' => (int) $index['unique'] === 1,
                    'origin' => $origin,
                    'partial' => (int) $index['partial'] === 1,
                    'columns' => $indexColumns,
                    'predicate' => self::sqliteIndexPredicate($pdo, $indexName),
                ];
                $indexes[] = $definition;
                if ($definition['unique'] && $origin !== 'pk') {
                    $unique[] = [
                        'columns' => $indexColumns,
                        'partial' => $definition['partial'],
                        'predicate' => $definition['predicate'],
                    ];
                }
            }
            self::sortDefinitions($indexes);
            self::sortDefinitions($unique);

            $foreignKeyGroups = [];
            foreach (self::queryAll($pdo, 'PRAGMA foreign_key_list(' . self::sqliteIdentifier($table) . ')') as $foreignKey) {
                $id = (int) $foreignKey['id'];
                $foreignKeyGroups[$id] ??= [
                    'table' => (string) $foreignKey['table'],
                    'on_update' => strtoupper((string) $foreignKey['on_update']),
                    'on_delete' => strtoupper((string) $foreignKey['on_delete']),
                    'match' => strtoupper((string) $foreignKey['match']),
                    'columns' => [],
                ];
                $foreignKeyGroups[$id]['columns'][(int) $foreignKey['seq']] = [
                    'from' => (string) $foreignKey['from'],
                    'to' => (string) $foreignKey['to'],
                ];
            }
            $foreignKeys = [];
            foreach ($foreignKeyGroups as $foreignKey) {
                ksort($foreignKey['columns']);
                $foreignKey['columns'] = array_values($foreignKey['columns']);
                $foreignKeys[] = $foreignKey;
            }
            self::sortDefinitions($foreignKeys);

            $contract[$table] = [
                'columns' => $columns,
                'primary_key' => array_values($primaryKey),
                'unique' => $unique,
                'foreign_keys' => $foreignKeys,
                'indexes' => $indexes,
            ];
        }
        ksort($contract);
        return $contract;
    }

    /** @return array<string,array<string,mixed>> */
    private static function captureMysql(PDO $pdo): array
    {
        $tables = self::queryAll(
            $pdo,
            "SELECT table_name,engine,table_collation FROM information_schema.tables
             WHERE table_schema=DATABASE() AND table_type='BASE TABLE' ORDER BY table_name"
        );
        $contract = [];
        foreach ($tables as $tableRow) {
            $table = self::identifier((string) $tableRow['table_name']);
            $statement = $pdo->prepare(
                'SELECT column_name,column_type,data_type,is_nullable,column_default,extra,collation_name,ordinal_position
                 FROM information_schema.columns
                 WHERE table_schema=DATABASE() AND table_name=? ORDER BY ordinal_position'
            );
            $statement->execute([$table]);
            $columns = [];
            foreach (self::fetchAllAndClose($statement) as $column) {
                $columns[(string) $column['column_name']] = [
                    'type' => strtolower(self::normalizeType((string) $column['column_type'])),
                    'affinity' => strtolower((string) $column['data_type']),
                    'nullable' => strtoupper((string) $column['is_nullable']) === 'YES',
                    'default' => self::normalizeDefault($column['column_default']),
                    'extra' => strtolower(trim((string) $column['extra'])),
                    'collation' => $column['collation_name'] === null ? null : strtolower((string) $column['collation_name']),
                ];
            }
            ksort($columns);

            $statement = $pdo->prepare(
                'SELECT index_name,non_unique,seq_in_index,column_name,collation,sub_part,index_type,nullable
                 FROM information_schema.statistics
                 WHERE table_schema=DATABASE() AND table_name=? ORDER BY index_name,seq_in_index'
            );
            $statement->execute([$table]);
            $indexGroups = [];
            foreach (self::fetchAllAndClose($statement) as $index) {
                $name = (string) $index['index_name'];
                $indexGroups[$name] ??= [
                    'unique' => (int) $index['non_unique'] === 0,
                    'type' => strtoupper((string) $index['index_type']),
                    'columns' => [],
                ];
                $indexGroups[$name]['columns'][(int) $index['seq_in_index']] = [
                    'name' => $index['column_name'] === null ? null : (string) $index['column_name'],
                    'collation' => $index['collation'] === null ? null : strtoupper((string) $index['collation']),
                    'prefix_length' => $index['sub_part'] === null ? null : (int) $index['sub_part'],
                    'nullable' => strtoupper((string) $index['nullable']) === 'YES',
                ];
            }
            $primaryKey = [];
            $indexes = [];
            $unique = [];
            foreach ($indexGroups as $name => $index) {
                ksort($index['columns']);
                $index['columns'] = array_values($index['columns']);
                if ($name === 'PRIMARY') {
                    $primaryKey = array_values(array_map(
                        static fn (array $column): string => (string) $column['name'],
                        $index['columns'],
                    ));
                    continue;
                }
                $indexes[] = $index;
                if ($index['unique']) {
                    $unique[] = ['columns' => $index['columns']];
                }
            }
            self::sortDefinitions($indexes);
            self::sortDefinitions($unique);

            $statement = $pdo->prepare(
                'SELECT k.constraint_name,k.ordinal_position,k.column_name,k.referenced_table_name,k.referenced_column_name,
                        r.update_rule,r.delete_rule
                 FROM information_schema.key_column_usage k
                 JOIN information_schema.referential_constraints r
                   ON r.constraint_schema=k.constraint_schema AND r.table_name=k.table_name
                  AND r.constraint_name=k.constraint_name
                 WHERE k.table_schema=DATABASE() AND k.table_name=? AND k.referenced_table_name IS NOT NULL
                 ORDER BY k.constraint_name,k.ordinal_position'
            );
            $statement->execute([$table]);
            $foreignKeyGroups = [];
            foreach (self::fetchAllAndClose($statement) as $foreignKey) {
                $name = (string) $foreignKey['constraint_name'];
                $foreignKeyGroups[$name] ??= [
                    // Constraint names are operational identifiers, not relational semantics.
                    'table' => (string) $foreignKey['referenced_table_name'],
                    'on_update' => self::normalizeReferentialAction((string) $foreignKey['update_rule']),
                    'on_delete' => self::normalizeReferentialAction((string) $foreignKey['delete_rule']),
                    'columns' => [],
                ];
                $foreignKeyGroups[$name]['columns'][(int) $foreignKey['ordinal_position']] = [
                    'from' => (string) $foreignKey['column_name'],
                    'to' => (string) $foreignKey['referenced_column_name'],
                ];
            }
            $foreignKeys = [];
            foreach ($foreignKeyGroups as $foreignKey) {
                ksort($foreignKey['columns']);
                $foreignKey['columns'] = array_values($foreignKey['columns']);
                $foreignKeys[] = $foreignKey;
            }
            self::sortDefinitions($foreignKeys);

            $contract[$table] = [
                'table_options' => [
                    'engine' => strtoupper((string) $tableRow['engine']),
                    'charset' => strtolower(strtok((string) $tableRow['table_collation'], '_') ?: ''),
                    'collation' => strtolower((string) $tableRow['table_collation']),
                ],
                'columns' => $columns,
                'primary_key' => $primaryKey,
                'unique' => $unique,
                'foreign_keys' => $foreignKeys,
                'indexes' => $indexes,
            ];
        }
        ksort($contract);
        return $contract;
    }

    private static function sqliteIndexPredicate(PDO $pdo, string $index): ?string
    {
        $statement = $pdo->prepare("SELECT sql FROM sqlite_master WHERE type='index' AND name=?");
        $statement->execute([$index]);
        $sql = self::fetchColumnAndClose($statement);
        if (!is_string($sql) || preg_match('/\bWHERE\b(.*)\z/is', $sql, $match) !== 1) {
            return null;
        }
        return self::normalizeSqlFragment((string) $match[1]);
    }

    /** @param list<array<string,mixed>> $definitions */
    private static function sortDefinitions(array &$definitions): void
    {
        usort($definitions, static fn (array $left, array $right): int =>
            json_encode($left, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
            <=> json_encode($right, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
        );
    }

    private static function normalizeType(string $type): string
    {
        return strtoupper(trim((string) preg_replace('/\s+/', ' ', $type)));
    }

    private static function normalizeDefault(mixed $default): mixed
    {
        if (!is_string($default)) {
            return $default;
        }
        $default = trim($default);
        while (strlen($default) > 1 && $default[0] === '(' && $default[strlen($default) - 1] === ')') {
            $default = trim(substr($default, 1, -1));
        }
        return preg_match('/^(?:CURRENT_TIMESTAMP|CURRENT_DATE|CURRENT_TIME|NULL)$/i', $default) === 1
            ? strtoupper($default)
            : $default;
    }

    private static function normalizeReferentialAction(string $action): string
    {
        $action = strtoupper(trim($action));
        // MySQL and MariaDB implement NO ACTION as the same immediate check as
        // RESTRICT, while historical and current engines expose different labels.
        return $action === 'NO ACTION' ? 'RESTRICT' : $action;
    }

    /** @return array<int,mixed> */
    private static function queryAll(PDO $pdo, string $sql, int $mode = PDO::FETCH_ASSOC): array
    {
        $statement = $pdo->query($sql);
        return self::fetchAllAndClose($statement, $mode);
    }

    /** @return array<int,mixed> */
    private static function fetchAllAndClose(PDOStatement $statement, int $mode = PDO::FETCH_ASSOC): array
    {
        try {
            return $statement->fetchAll($mode);
        } finally {
            $statement->closeCursor();
        }
    }

    private static function fetchColumnAndClose(PDOStatement $statement): mixed
    {
        try {
            return $statement->fetchColumn();
        } finally {
            $statement->closeCursor();
        }
    }

    private static function normalizeSqlFragment(string $sql): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $sql));
    }

    private static function identifier(string $identifier): string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $identifier) !== 1) {
            throw new RuntimeException('Unsafe schema identifier: ' . $identifier);
        }
        return $identifier;
    }

    private static function sqliteIdentifier(string $identifier): string
    {
        return '"' . str_replace('"', '""', self::identifier($identifier)) . '"';
    }
}
