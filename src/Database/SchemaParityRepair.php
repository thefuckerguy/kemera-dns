<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Database;

use PDO;
use RuntimeException;
use Throwable;

/**
 * REG-02 forward repair.
 *
 * SQLite is rebuilt from the packaged canonical schema because ALTER TABLE
 * cannot add the missing foreign keys or normalize declarations. MySQL uses
 * targeted ALTER TABLE statements and never follows the SQLite rename path.
 */
final class SchemaParityRepair
{
    public static function apply(PDO $pdo, string $sqliteSchemaPath, string $mysqlSchemaPath): void
    {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            self::applySqlite($pdo, $sqliteSchemaPath);
            return;
        }
        if ($driver === 'mysql') {
            self::applyMysql($pdo, $mysqlSchemaPath);
            return;
        }
        throw new RuntimeException('REG-02 repair does not support database driver ' . $driver . '.');
    }

    private static function applySqlite(PDO $pdo, string $schemaPath): void
    {
        if ($pdo->inTransaction()) {
            throw new RuntimeException('REG-02 SQLite repair requires its own transaction boundary.');
        }
        $schema = file_get_contents($schemaPath);
        if (!is_string($schema) || trim($schema) === '') {
            throw new RuntimeException('REG-02 canonical SQLite schema is unavailable.');
        }

        $canonical = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $canonical->exec('PRAGMA foreign_keys=ON');
        $canonical->exec($schema);
        $expected = SchemaComparator::capture($canonical);
        $actual = SchemaComparator::capture($pdo);
        if (SchemaComparator::differences($actual, $expected) === []) {
            return;
        }

        $canonicalTables = self::sqliteObjects($canonical, 'table');
        $canonicalIndexes = self::sqliteObjects($canonical, 'index');
        $tablesToRebuild = [];
        foreach ($canonicalTables as $table => $_object) {
            if (!isset($actual[$table])) {
                continue;
            }
            if (!self::sameTableStructure($actual[$table], $expected[$table])) {
                $tablesToRebuild[] = $table;
            }
        }

        $customIndexes = self::customIndexes($pdo, $actual, $expected, $canonicalIndexes, $tablesToRebuild);
        $triggers = self::sqliteTriggers($pdo, $tablesToRebuild);
        $rowCounts = [];
        foreach (array_keys($actual) as $table) {
            $rowCounts[$table] = self::rowCount($pdo, $table);
        }
        $sequences = self::sqliteSequences($pdo, $tablesToRebuild);
        $foreignKeysWereEnabled = (int) $pdo->query('PRAGMA foreign_keys')->fetchColumn() === 1;

        // SQLite only accepts a foreign_keys mode change outside a transaction.
        $pdo->exec('PRAGMA foreign_keys=OFF');
        if ((int) $pdo->query('PRAGMA foreign_keys')->fetchColumn() !== 0) {
            throw new RuntimeException('REG-02 could not enter the SQLite rebuild mode.');
        }

        $committed = false;
        try {
            $pdo->exec('BEGIN IMMEDIATE');

            foreach ($canonicalTables as $table => $object) {
                if (isset($actual[$table])) {
                    continue;
                }
                $pdo->exec((string) $object['sql']);
                $rowCounts[$table] = 0;
            }

            foreach ($tablesToRebuild as $table) {
                self::rebuildSqliteTable(
                    $pdo,
                    $table,
                    (string) $canonicalTables[$table]['sql'],
                    $actual[$table],
                    $expected[$table],
                    $rowCounts[$table],
                    $sequences[$table] ?? null,
                );
            }

            self::synchronizeCanonicalIndexes($pdo, $canonicalIndexes);
            foreach ($customIndexes as $sql) {
                $pdo->exec($sql);
            }
            foreach ($triggers as $sql) {
                $pdo->exec($sql);
            }

            foreach ($rowCounts as $table => $expectedRows) {
                if (isset($expected[$table]) && self::rowCount($pdo, $table) !== $expectedRows) {
                    throw new RuntimeException('REG-02 row-count mismatch after rebuilding ' . $table . '.');
                }
            }
            $foreignKeyErrors = $pdo->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_ASSOC);
            if ($foreignKeyErrors !== []) {
                throw new RuntimeException(
                    'REG-02 foreign-key compatibility check failed: '
                    . json_encode(array_slice($foreignKeyErrors, 0, 10), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
                );
            }
            self::assertCanonicalContract(SchemaComparator::capture($pdo), $expected);
            $pdo->exec('COMMIT');
            $committed = true;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->exec('ROLLBACK');
            }
            throw $exception;
        } finally {
            if (!$committed && $pdo->inTransaction()) {
                $pdo->exec('ROLLBACK');
            }
            $pdo->exec('PRAGMA foreign_keys=' . ($foreignKeysWereEnabled ? 'ON' : 'OFF'));
        }

        if ($foreignKeysWereEnabled && (int) $pdo->query('PRAGMA foreign_keys')->fetchColumn() !== 1) {
            throw new RuntimeException('REG-02 did not restore SQLite foreign key enforcement.');
        }
    }

    /**
     * @param array<string,mixed> $actual
     * @param array<string,mixed> $expected
     */
    private static function rebuildSqliteTable(
        PDO $pdo,
        string $table,
        string $canonicalSql,
        array $actual,
        array $expected,
        int $expectedRows,
        ?int $sequence,
    ): void {
        $actualColumns = array_keys((array) $actual['columns']);
        $expectedColumns = array_keys((array) $expected['columns']);
        $extraColumns = array_values(array_diff($actualColumns, $expectedColumns));
        if ($extraColumns !== []) {
            throw new RuntimeException(
                'REG-02 refuses to discard non-canonical columns from ' . $table . ': ' . implode(', ', $extraColumns)
            );
        }

        $temporary = '__reg02_new_' . $table;
        if (strlen($temporary) > 120) {
            $temporary = '__reg02_new_' . substr(hash('sha256', $table), 0, 24);
        }
        $createSql = preg_replace(
            '/\ACREATE\s+TABLE\s+(?:(?:IF\s+NOT\s+EXISTS)\s+)?(?:"[^"]+"|`[^`]+`|\[[^\]]+\]|[^\s(]+)/i',
            'CREATE TABLE ' . self::sqliteIdentifier($temporary),
            trim($canonicalSql),
            1,
        );
        if (!is_string($createSql) || $createSql === trim($canonicalSql)) {
            throw new RuntimeException('REG-02 could not rewrite canonical CREATE TABLE for ' . $table . '.');
        }
        $pdo->exec($createSql);

        $targetColumns = [];
        $sourceExpressions = [];
        foreach ($expected['columns'] as $column => $definition) {
            $targetColumns[] = self::sqliteIdentifier((string) $column);
            if (isset($actual['columns'][$column])) {
                $sourceExpressions[] = self::sqliteIdentifier((string) $column);
                continue;
            }
            if ($definition['default'] !== null) {
                $sourceExpressions[] = (string) $definition['default'];
                continue;
            }
            if ($definition['nullable'] || $expectedRows === 0) {
                $sourceExpressions[] = 'NULL';
                continue;
            }
            throw new RuntimeException(
                'REG-02 cannot synthesize required column ' . $table . '.' . $column . ' for existing rows.'
            );
        }

        if ($expectedRows > 0) {
            $pdo->exec(
                'INSERT INTO ' . self::sqliteIdentifier($temporary)
                . ' (' . implode(',', $targetColumns) . ') SELECT '
                . implode(',', $sourceExpressions) . ' FROM ' . self::sqliteIdentifier($table)
            );
        }
        if (self::rowCount($pdo, $temporary) !== $expectedRows) {
            throw new RuntimeException('REG-02 copy count mismatch for ' . $table . '.');
        }
        $foreignKeyErrors = $pdo->query(
            'PRAGMA foreign_key_check(' . self::sqliteIdentifier($temporary) . ')'
        )->fetchAll(PDO::FETCH_ASSOC);
        if ($foreignKeyErrors !== []) {
            throw new RuntimeException(
                'REG-02 data in ' . $table . ' is incompatible with canonical foreign keys: '
                . json_encode(array_slice($foreignKeyErrors, 0, 10), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
            );
        }

        $pdo->exec('DROP TABLE ' . self::sqliteIdentifier($table));
        $pdo->exec(
            'ALTER TABLE ' . self::sqliteIdentifier($temporary) . ' RENAME TO ' . self::sqliteIdentifier($table)
        );
        if ($sequence !== null && str_contains(strtoupper($canonicalSql), 'AUTOINCREMENT')) {
            $statement = $pdo->prepare('UPDATE sqlite_sequence SET seq=? WHERE name=?');
            $statement->execute([$sequence, $table]);
            if ($statement->rowCount() === 0) {
                $pdo->prepare('INSERT INTO sqlite_sequence (name,seq) VALUES (?,?)')->execute([$table, $sequence]);
            }
        }
    }

    /** @param array<string,array{table:string,sql:string}> $canonicalIndexes */
    private static function synchronizeCanonicalIndexes(PDO $pdo, array $canonicalIndexes): void
    {
        foreach ($canonicalIndexes as $name => $index) {
            $statement = $pdo->prepare("SELECT tbl_name,sql FROM sqlite_master WHERE type='index' AND name=?");
            $statement->execute([$name]);
            $existing = $statement->fetch(PDO::FETCH_ASSOC);
            if ($existing !== false) {
                if (
                    (string) $existing['tbl_name'] === $index['table']
                    && self::normalizeSql((string) $existing['sql']) === self::normalizeSql($index['sql'])
                ) {
                    continue;
                }
                $pdo->exec('DROP INDEX ' . self::sqliteIdentifier($name));
            }
            $pdo->exec($index['sql']);
        }
    }

    /**
     * @param array<string,array<string,mixed>> $actual
     * @param array<string,array<string,mixed>> $expected
     * @param array<string,array{table:string,sql:string}> $canonicalIndexes
     * @param list<string> $tablesToRebuild
     * @return list<string>
     */
    private static function customIndexes(
        PDO $pdo,
        array $actual,
        array $expected,
        array $canonicalIndexes,
        array $tablesToRebuild,
    ): array {
        if ($tablesToRebuild === []) {
            return [];
        }
        $tableSet = array_fill_keys($tablesToRebuild, true);
        $rows = $pdo->query(
            "SELECT name,tbl_name,sql FROM sqlite_master
             WHERE type='index' AND sql IS NOT NULL ORDER BY name"
        )->fetchAll(PDO::FETCH_ASSOC);
        $preserve = [];
        foreach ($rows as $row) {
            $name = (string) $row['name'];
            $table = (string) $row['tbl_name'];
            if (!isset($tableSet[$table]) || isset($canonicalIndexes[$name])) {
                continue;
            }
            $definition = null;
            foreach ((array) ($actual[$table]['indexes'] ?? []) as $index) {
                if (($index['name'] ?? null) === $name) {
                    $definition = $index;
                    break;
                }
            }
            if ($definition === null || self::duplicatesCanonicalIndex($definition, $expected[$table] ?? [])) {
                continue;
            }
            $preserve[] = (string) $row['sql'];
        }
        return $preserve;
    }

    /** @param array<string,mixed> $index @param array<string,mixed> $canonicalTable */
    private static function duplicatesCanonicalIndex(array $index, array $canonicalTable): bool
    {
        $signature = self::indexSignature($index);
        foreach ((array) ($canonicalTable['indexes'] ?? []) as $candidate) {
            if (self::indexSignature($candidate) === $signature) {
                return true;
            }
        }
        if (($index['unique'] ?? false) === true) {
            foreach ((array) ($canonicalTable['unique'] ?? []) as $candidate) {
                if (
                    ($candidate['columns'] ?? null) === ($index['columns'] ?? null)
                    && ($candidate['partial'] ?? false) === ($index['partial'] ?? false)
                    && ($candidate['predicate'] ?? null) === ($index['predicate'] ?? null)
                ) {
                    return true;
                }
            }
        }
        return false;
    }

    /** @param array<string,mixed> $index */
    private static function indexSignature(array $index): string
    {
        return json_encode([
            'unique' => (bool) ($index['unique'] ?? false),
            'partial' => (bool) ($index['partial'] ?? false),
            'columns' => $index['columns'] ?? [],
            'predicate' => $index['predicate'] ?? null,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /** @param list<string> $tables @return list<string> */
    private static function sqliteTriggers(PDO $pdo, array $tables): array
    {
        if ($tables === []) {
            return [];
        }
        $set = array_fill_keys($tables, true);
        $triggers = [];
        foreach ($pdo->query(
            "SELECT tbl_name,sql FROM sqlite_master WHERE type='trigger' AND sql IS NOT NULL ORDER BY name"
        )->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (isset($set[(string) $row['tbl_name']])) {
                $triggers[] = (string) $row['sql'];
            }
        }
        return $triggers;
    }

    /** @param list<string> $tables @return array<string,int> */
    private static function sqliteSequences(PDO $pdo, array $tables): array
    {
        if ($tables === [] || (int) $pdo->query(
            "SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='sqlite_sequence'"
        )->fetchColumn() === 0) {
            return [];
        }
        $set = array_fill_keys($tables, true);
        $sequences = [];
        foreach ($pdo->query('SELECT name,seq FROM sqlite_sequence')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (isset($set[(string) $row['name']])) {
                $sequences[(string) $row['name']] = (int) $row['seq'];
            }
        }
        return $sequences;
    }

    /** @return array<string,array{table:string,sql:string}> */
    private static function sqliteObjects(PDO $pdo, string $type): array
    {
        if (!in_array($type, ['table', 'index'], true)) {
            throw new RuntimeException('Unsupported SQLite object type.');
        }
        $statement = $pdo->prepare(
            "SELECT name,tbl_name,sql FROM sqlite_master
             WHERE type=? AND name NOT LIKE 'sqlite_%' AND sql IS NOT NULL ORDER BY rowid"
        );
        $statement->execute([$type]);
        $objects = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $name = self::identifier((string) $row['name']);
            $objects[$name] = [
                'table' => self::identifier((string) $row['tbl_name']),
                'sql' => (string) $row['sql'],
            ];
        }
        return $objects;
    }

    /** @param array<string,mixed> $actual @param array<string,mixed> $expected */
    private static function sameTableStructure(array $actual, array $expected): bool
    {
        foreach (['columns', 'primary_key', 'unique', 'foreign_keys'] as $property) {
            if (($actual[$property] ?? null) !== ($expected[$property] ?? null)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Canonical indexes must all exist; unrelated operator-created indexes may
     * remain as safe extensions and therefore do not block a data-preserving repair.
     *
     * @param array<string,array<string,mixed>> $actual
     * @param array<string,array<string,mixed>> $expected
     */
    private static function assertCanonicalContract(array $actual, array $expected): void
    {
        foreach ($expected as $table => $expectedTable) {
            if (!isset($actual[$table])) {
                throw new RuntimeException('REG-02 canonical table is missing after repair: ' . $table . '.');
            }
            foreach (['columns', 'primary_key', 'foreign_keys'] as $property) {
                if ($actual[$table][$property] !== $expectedTable[$property]) {
                    throw new RuntimeException('REG-02 canonical ' . $property . ' mismatch after repair: ' . $table . '.');
                }
            }
            foreach ($expectedTable['unique'] as $unique) {
                if (!in_array($unique, $actual[$table]['unique'], true)) {
                    throw new RuntimeException('REG-02 canonical UNIQUE mismatch after repair: ' . $table . '.');
                }
            }
            foreach ($expectedTable['indexes'] as $index) {
                if (!in_array($index, $actual[$table]['indexes'], true)) {
                    throw new RuntimeException('REG-02 canonical index mismatch after repair: ' . $table . '.');
                }
            }
        }
    }

    private static function applyMysql(PDO $pdo, string $schemaPath): void
    {
        if (!is_file($schemaPath)) {
            throw new RuntimeException('REG-02 canonical MySQL schema is unavailable.');
        }
        $foreignKeys = [
            ['device_upgrade_orders', 'economic_action_id', 'economic_actions', 'action_id', 'fk_device_upgrade_economic_action', 'SET NULL'],
            ['traffic_addon_orders', 'economic_action_id', 'economic_actions', 'action_id', 'fk_traffic_addon_economic_action', 'SET NULL'],
            ['subscription_renewal_orders', 'economic_action_id', 'economic_actions', 'action_id', 'fk_subscription_renewal_economic_action', 'SET NULL'],
            ['promo_redemptions', 'economic_action_id', 'economic_actions', 'action_id', 'fk_redemption_economic_action', 'SET NULL'],
            ['email_verification_codes', 'user_id', 'users', 'id', 'fk_email_codes_user', 'CASCADE'],
            ['tickets', 'assignee_admin_id', 'admins', 'id', 'fk_tickets_assignee', 'SET NULL'],
        ];

        // Complete all compatibility checks before the first auto-committing DDL.
        foreach ($foreignKeys as [$table, $column, $referencedTable, $referencedColumn]) {
            self::assertMysqlColumn($pdo, $table, $column);
            self::assertMysqlColumn($pdo, $referencedTable, $referencedColumn);
            $orphans = (int) $pdo->query(
                'SELECT COUNT(*) FROM ' . self::mysqlIdentifier($table) . ' child LEFT JOIN '
                . self::mysqlIdentifier($referencedTable) . ' parent ON parent.' . self::mysqlIdentifier($referencedColumn)
                . '=child.' . self::mysqlIdentifier($column)
                . ' WHERE child.' . self::mysqlIdentifier($column) . ' IS NOT NULL AND parent.'
                . self::mysqlIdentifier($referencedColumn) . ' IS NULL'
            )->fetchColumn();
            if ($orphans !== 0) {
                throw new RuntimeException(
                    'REG-02 MySQL foreign-key compatibility failed for ' . $table . '.' . $column . ': ' . $orphans . ' orphan rows.'
                );
            }
        }

        // 0.3.46 used a portable signed BIGINT, while the canonical MySQL user
        // identity is BIGINT UNSIGNED. Normalize it before adding the FK.
        $emailOwnerType = $pdo->prepare(
            'SELECT column_type,is_nullable FROM information_schema.columns
             WHERE table_schema=DATABASE() AND table_name=? AND column_name=?'
        );
        $emailOwnerType->execute(['email_verification_codes', 'user_id']);
        $emailOwnerDefinition = $emailOwnerType->fetch(PDO::FETCH_ASSOC);
        if (
            !is_array($emailOwnerDefinition)
            || strtolower((string) $emailOwnerDefinition['column_type']) !== 'bigint unsigned'
            || strtoupper((string) $emailOwnerDefinition['is_nullable']) !== 'YES'
        ) {
            $pdo->exec('ALTER TABLE email_verification_codes MODIFY COLUMN user_id BIGINT UNSIGNED NULL');
        }

        foreach ($foreignKeys as [$table, $column, $referencedTable, $referencedColumn, $constraint, $onDelete]) {
            if (self::mysqlForeignKeyExists($pdo, $table, $column, $referencedTable, $referencedColumn, $onDelete)) {
                continue;
            }
            $sameName = $pdo->prepare(
                'SELECT COUNT(*) FROM information_schema.table_constraints
                 WHERE constraint_schema=DATABASE() AND constraint_name=?'
            );
            $sameName->execute([$constraint]);
            if ((int) $sameName->fetchColumn() !== 0) {
                throw new RuntimeException('REG-02 MySQL constraint name collision: ' . $constraint . '.');
            }
            $pdo->exec(
                'ALTER TABLE ' . self::mysqlIdentifier($table)
                . ' ADD CONSTRAINT ' . self::mysqlIdentifier($constraint)
                . ' FOREIGN KEY (' . self::mysqlIdentifier($column) . ') REFERENCES '
                . self::mysqlIdentifier($referencedTable) . ' (' . self::mysqlIdentifier($referencedColumn) . ')'
                . ' ON DELETE ' . $onDelete
            );
        }

        $index = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.statistics
             WHERE table_schema=DATABASE() AND table_name=? AND index_name=?'
        );
        $index->execute(['operational_heartbeats', 'idx_operational_heartbeats_updated']);
        if ((int) $index->fetchColumn() === 0) {
            $pdo->exec(
                'CREATE INDEX idx_operational_heartbeats_updated ON operational_heartbeats (updated_at)'
            );
        }
    }

    private static function assertMysqlColumn(PDO $pdo, string $table, string $column): void
    {
        $statement = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.columns
             WHERE table_schema=DATABASE() AND table_name=? AND column_name=?'
        );
        $statement->execute([$table, $column]);
        if ((int) $statement->fetchColumn() !== 1) {
            throw new RuntimeException('REG-02 MySQL prerequisite is missing: ' . $table . '.' . $column . '.');
        }
    }

    private static function mysqlForeignKeyExists(
        PDO $pdo,
        string $table,
        string $column,
        string $referencedTable,
        string $referencedColumn,
        string $onDelete,
    ): bool {
        $statement = $pdo->prepare(
            'SELECT COUNT(*)
             FROM information_schema.key_column_usage k
             JOIN information_schema.referential_constraints r
               ON r.constraint_schema=k.constraint_schema AND r.table_name=k.table_name
              AND r.constraint_name=k.constraint_name
             WHERE k.table_schema=DATABASE() AND k.table_name=? AND k.column_name=?
               AND k.referenced_table_name=? AND k.referenced_column_name=? AND r.delete_rule=?'
        );
        $statement->execute([$table, $column, $referencedTable, $referencedColumn, $onDelete]);
        return (int) $statement->fetchColumn() > 0;
    }

    private static function rowCount(PDO $pdo, string $table): int
    {
        return (int) $pdo->query('SELECT COUNT(*) FROM ' . self::sqliteIdentifier($table))->fetchColumn();
    }

    private static function normalizeSql(string $sql): string
    {
        return strtolower(trim((string) preg_replace('/\s+/', ' ', $sql)));
    }

    private static function identifier(string $identifier): string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $identifier) !== 1) {
            throw new RuntimeException('Unsafe REG-02 schema identifier: ' . $identifier);
        }
        return $identifier;
    }

    private static function sqliteIdentifier(string $identifier): string
    {
        return '"' . str_replace('"', '""', self::identifier($identifier)) . '"';
    }

    private static function mysqlIdentifier(string $identifier): string
    {
        return '`' . str_replace('`', '``', self::identifier($identifier)) . '`';
    }
}
