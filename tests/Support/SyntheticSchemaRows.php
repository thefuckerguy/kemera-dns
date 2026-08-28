<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Tests\Support;

use PDO;
use RuntimeException;

/** Creates constraint-compatible synthetic rows for schema migration tests. */
final class SyntheticSchemaRows
{
    private static int $serial = 610000;

    /** @param list<string> $tables */
    public static function seed(PDO $pdo, array $tables): void
    {
        $visiting = [];
        foreach ($tables as $table) {
            self::seedTable($pdo, $table, $visiting);
        }

        // These are the six relationships REG-02 adds. They are absent from the
        // pre-repair metadata, so exercise them explicitly with compatible data.
        $actionId = $pdo->query('SELECT action_id FROM economic_actions ORDER BY action_id LIMIT 1')->fetchColumn();
        $userId = $pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        $adminId = $pdo->query('SELECT id FROM admins ORDER BY id LIMIT 1')->fetchColumn();
        if (!is_string($actionId) || $userId === false || $adminId === false) {
            throw new RuntimeException('REG-02 synthetic relationship parents were not created.');
        }
        foreach (['device_upgrade_orders', 'traffic_addon_orders', 'subscription_renewal_orders', 'promo_redemptions'] as $table) {
            $pdo->exec(
                'UPDATE ' . self::quoted($table) . ' SET economic_action_id=' . $pdo->quote($actionId)
                . ' WHERE economic_action_id IS NULL'
            );
        }
        $pdo->exec('UPDATE email_verification_codes SET user_id=' . (int) $userId . ' WHERE user_id IS NULL');
        $pdo->exec('UPDATE tickets SET assignee_admin_id=' . (int) $adminId . ' WHERE assignee_admin_id IS NULL');

        $foreignKeyErrors = $pdo->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_ASSOC);
        if ($foreignKeyErrors !== []) {
            throw new RuntimeException(
                'Synthetic schema rows are not FK-compatible: '
                . json_encode($foreignKeyErrors, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
            );
        }
    }

    /** @param array<string,bool> $visiting */
    private static function seedTable(PDO $pdo, string $table, array &$visiting): void
    {
        $table = self::identifier($table);
        if ((int) $pdo->query('SELECT COUNT(*) FROM ' . self::quoted($table))->fetchColumn() > 0) {
            return;
        }
        if (isset($visiting[$table])) {
            throw new RuntimeException('Synthetic schema dependency cycle at ' . $table . '.');
        }
        $visiting[$table] = true;

        $columns = [];
        foreach ($pdo->query('PRAGMA table_xinfo(' . self::quoted($table) . ')')->fetchAll(PDO::FETCH_ASSOC) as $column) {
            $columns[(string) $column['name']] = $column;
        }
        if ($columns === []) {
            throw new RuntimeException('Synthetic schema table is missing: ' . $table . '.');
        }

        $values = [];
        $foreignKeyGroups = [];
        foreach ($pdo->query('PRAGMA foreign_key_list(' . self::quoted($table) . ')')->fetchAll(PDO::FETCH_ASSOC) as $foreignKey) {
            $foreignKeyGroups[(int) $foreignKey['id']][(int) $foreignKey['seq']] = $foreignKey;
        }
        foreach ($foreignKeyGroups as $foreignKey) {
            ksort($foreignKey);
            $first = reset($foreignKey);
            $parent = self::identifier((string) $first['table']);
            $sourceColumns = array_map(static fn (array $row): string => (string) $row['from'], $foreignKey);
            $nullable = true;
            foreach ($sourceColumns as $sourceColumn) {
                $definition = $columns[$sourceColumn] ?? null;
                if ($definition === null || ((int) $definition['notnull'] === 1 || (int) $definition['pk'] > 0)) {
                    $nullable = false;
                }
            }
            if (isset($visiting[$parent])) {
                if ($nullable) {
                    continue;
                }
                throw new RuntimeException('Required synthetic FK cycle from ' . $table . ' to ' . $parent . '.');
            }
            self::seedTable($pdo, $parent, $visiting);
            $targetColumns = array_map(static fn (array $row): string => (string) $row['to'], $foreignKey);
            $row = $pdo->query(
                'SELECT ' . implode(',', array_map([self::class, 'quoted'], $targetColumns))
                . ' FROM ' . self::quoted($parent) . ' LIMIT 1'
            )->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                if ($nullable) {
                    continue;
                }
                throw new RuntimeException('Synthetic FK parent is empty: ' . $parent . '.');
            }
            foreach ($foreignKey as $position => $part) {
                $values[(string) $part['from']] = $row[(string) $part['to']];
            }
        }

        $primaryKey = array_values(array_filter(
            $columns,
            static fn (array $column): bool => (int) $column['pk'] > 0,
        ));
        $singleIntegerPrimaryKey = count($primaryKey) === 1
            && str_contains(strtoupper((string) $primaryKey[0]['type']), 'INT');
        foreach ($columns as $name => $column) {
            if ((int) ($column['hidden'] ?? 0) !== 0 || array_key_exists($name, $values)) {
                continue;
            }
            $isPrimaryKey = (int) $column['pk'] > 0;
            $required = (int) $column['notnull'] === 1 || $isPrimaryKey;
            $canonicalTimestamp = preg_match('/(?:_at|_until|_from|_to)$/', strtolower($name)) === 1;
            if ($isPrimaryKey && $singleIntegerPrimaryKey) {
                continue;
            }
            if ((!$required && !$canonicalTimestamp) || $column['dflt_value'] !== null) {
                continue;
            }
            $values[$name] = self::value($table, $name, (string) $column['type']);
        }

        if ($values === []) {
            $pdo->exec('INSERT INTO ' . self::quoted($table) . ' DEFAULT VALUES');
        } else {
            $names = array_keys($values);
            $statement = $pdo->prepare(
                'INSERT INTO ' . self::quoted($table) . ' (' . implode(',', array_map([self::class, 'quoted'], $names)) . ')'
                . ' VALUES (' . implode(',', array_fill(0, count($names), '?')) . ')'
            );
            $statement->execute(array_values($values));
        }
        unset($visiting[$table]);
    }

    private static function value(string $table, string $column, string $declaredType): int|string
    {
        $serial = self::$serial++;
        $lower = strtolower($column);
        if (str_contains(strtoupper($declaredType), 'INT')) {
            return match ($lower) {
                'duration_days', 'renewal_period_days', 'grace_period_days' => 30,
                'delta_value', 'attempt_number', 'expected_entitlement_version', 'entitlement_version' => 1,
                'rate_limit_per_minute' => 60,
                default => $serial,
            };
        }
        if (preg_match('/(?:amount|price|commission|bonus|delta_value)$/', $lower) === 1) {
            return '100.00';
        }
        if (preg_match('/(?:_at|_until|_from|_to)$/', $lower) === 1 || str_contains($lower, 'expires')) {
            return '2030-08-28 12:00:00';
        }
        if (str_contains($lower, 'json') || str_contains($lower, 'payload') || str_contains($lower, 'context')) {
            return '{}';
        }
        if (str_contains($lower, 'hash')) {
            return hash('sha256', $table . ':' . $column . ':' . $serial);
        }
        if ($lower === 'email') {
            return 'reg02-' . $serial . '@example.test';
        }
        if ($lower === 'currency') {
            return 'RUB';
        }
        if ($lower === 'provider') {
            return 'fixture';
        }
        if ($lower === 'source_type') {
            return 'device_upgrade';
        }
        if ($lower === 'delta_type') {
            return 'device_limit';
        }
        if ($lower === 'effect_type') {
            return 'sync_entitlement';
        }
        if ($lower === 'status' || $lower === 'state') {
            return 'pending';
        }
        if ($lower === 'processing_state') {
            return 'received';
        }
        if ($lower === 'method_type') {
            return 'totp';
        }
        if ($lower === 'format') {
            return 'mihomo';
        }
        if ($lower === 'taxonomy_version' || $lower === 'api_version' || str_ends_with($lower, '_version')) {
            return 'v1';
        }
        if ($lower === 'origin') {
            return 'reg02';
        }
        if ($lower === 'actor_type') {
            return 'user';
        }
        if ($lower === 'subject_type' || $lower === 'target_type') {
            return 'subscription';
        }
        if ($lower === 'channel') {
            return 'internal';
        }
        if (str_ends_with($lower, '_id') || $lower === 'id' || $lower === 'public_id') {
            return sprintf('00000000-0000-4000-8000-%012d', $serial);
        }
        return 'reg02-' . $table . '-' . $column . '-' . $serial;
    }

    private static function identifier(string $identifier): string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $identifier) !== 1) {
            throw new RuntimeException('Unsafe synthetic schema identifier: ' . $identifier);
        }
        return $identifier;
    }

    private static function quoted(string $identifier): string
    {
        return '"' . self::identifier($identifier) . '"';
    }
}
