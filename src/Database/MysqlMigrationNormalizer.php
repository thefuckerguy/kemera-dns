<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Database;

use PDO;
use RuntimeException;

/**
 * Reuses the packaged canonical MySQL declarations while applying the shared
 * SQLite/MySQL migration files. SQLite deliberately keeps its own declarations;
 * MySQL upgrades therefore receive the same types, defaults and indexes as a
 * fresh installation instead of PDO/MySQL's best-effort interpretation of the
 * portable INTEGER/TEXT declarations.
 */
final class MysqlMigrationNormalizer
{
    public static function normalize(PDO $pdo, string $sql, string $schemaPath): string
    {
        if ((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            return $sql;
        }
        $schema = file_get_contents($schemaPath);
        if (!is_string($schema) || trim($schema) === '') {
            throw new RuntimeException('Canonical MySQL schema is unavailable for migration normalization.');
        }
        $canonicalTables = self::createTableStatements($schema);
        $sql = self::replaceNewTables($pdo, $sql, $canonicalTables);
        $sql = self::removeIndexesAlreadyDeclaredByNewCanonicalTables($pdo, $sql, $canonicalTables);
        $canonicalColumns = self::columnDefinitions($canonicalTables);
        $sourceSql = $sql;

        return (string) preg_replace_callback(
            '/ALTER\s+TABLE\s+`?([A-Za-z_][A-Za-z0-9_]*)`?\s+ADD\s+COLUMN\s+`?([A-Za-z_][A-Za-z0-9_]*)`?\s+[^;]+;/i',
            static function (array $match) use ($canonicalColumns, $sourceSql): string {
                $table = (string) $match[1];
                $column = (string) $match[2];
                $definition = $canonicalColumns[$table][$column] ?? null;
                if (!is_string($definition)) {
                    return (string) $match[0];
                }
                // Some portable migrations add a nullable column and then a
                // named UNIQUE index. The canonical CREATE TABLE shorthand
                // declares that same uniqueness inline. Keep the migration's
                // named index and avoid creating a second equivalent index.
                if (self::hasExplicitSingleColumnUniqueIndex($sourceSql, $table, $column)) {
                    $definition = (string) preg_replace('/\s+UNIQUE\b/i', '', $definition, 1);
                }
                return 'ALTER TABLE ' . $table . ' ADD COLUMN ' . $definition . ';';
            },
            $sql,
        );
    }

    private static function hasExplicitSingleColumnUniqueIndex(string $sql, string $table, string $column): bool
    {
        return preg_match(
            '/CREATE\s+UNIQUE\s+INDEX\s+`?[A-Za-z_][A-Za-z0-9_]*`?\s+ON\s+`?'
            . preg_quote($table, '/') . '`?\s*\(\s*`?' . preg_quote($column, '/') . '`?\s*\)\s*;?/i',
            $sql,
        ) === 1;
    }

    /** @param array<string,string> $canonicalTables */
    private static function removeIndexesAlreadyDeclaredByNewCanonicalTables(
        PDO $pdo,
        string $sql,
        array $canonicalTables,
    ): string {
        $exists = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?'
        );
        foreach (self::createTableStatementsWithOffsets($sql) as $statement) {
            $table = $statement['table'];
            $exists->execute([$table]);
            if ((int) $exists->fetchColumn() !== 0 || !isset($canonicalTables[$table])) {
                continue;
            }
            if (preg_match_all(
                '/\b(?:UNIQUE\s+)?(?:INDEX|KEY)\s+`?([A-Za-z_][A-Za-z0-9_]*)`?\s*\(/i',
                $canonicalTables[$table],
                $matches,
            ) !== false) {
                foreach ($matches[1] as $indexName) {
                    $sql = (string) preg_replace(
                        '/CREATE\s+(?:UNIQUE\s+)?INDEX\s+`?' . preg_quote((string) $indexName, '/')
                        . '`?\s+ON\s+`?' . preg_quote($table, '/') . '`?\s*\([^;]+\)\s*;?/i',
                        '',
                        $sql,
                    );
                }
            }
        }
        return $sql;
    }

    /** @param array<string,string> $canonicalTables */
    private static function replaceNewTables(PDO $pdo, string $sql, array $canonicalTables): string
    {
        $statements = self::createTableStatementsWithOffsets($sql);
        if ($statements === []) {
            return $sql;
        }
        $output = '';
        $cursor = 0;
        $exists = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?'
        );
        foreach ($statements as $statement) {
            $output .= substr($sql, $cursor, $statement['start'] - $cursor);
            $exists->execute([$statement['table']]);
            $canonical = $canonicalTables[$statement['table']] ?? null;
            $output .= (int) $exists->fetchColumn() === 0 && is_string($canonical)
                ? $canonical
                : substr($sql, $statement['start'], $statement['end'] - $statement['start']);
            $cursor = $statement['end'];
        }
        return $output . substr($sql, $cursor);
    }

    /** @return array<string,string> */
    private static function createTableStatements(string $sql): array
    {
        $tables = [];
        foreach (self::createTableStatementsWithOffsets($sql) as $statement) {
            $tables[$statement['table']] = substr(
                $sql,
                $statement['start'],
                $statement['end'] - $statement['start'],
            );
        }
        return $tables;
    }

    /** @return list<array{table:string,start:int,end:int,open:int,close:int}> */
    private static function createTableStatementsWithOffsets(string $sql): array
    {
        $statements = [];
        $offset = 0;
        $length = strlen($sql);
        while ($offset < $length && preg_match(
            '/\bCREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\s+`?([A-Za-z_][A-Za-z0-9_]*)`?\s*\(/i',
            $sql,
            $match,
            PREG_OFFSET_CAPTURE,
            $offset,
        ) === 1) {
            $start = (int) $match[0][1];
            $table = (string) $match[1][0];
            $open = $start + strrpos((string) $match[0][0], '(');
            $close = self::matchingParenthesis($sql, $open);
            $semicolon = strpos($sql, ';', $close);
            $end = $semicolon === false ? $close + 1 : $semicolon + 1;
            $statements[] = compact('table', 'start', 'end', 'open', 'close');
            $offset = $end;
        }
        return $statements;
    }

    private static function matchingParenthesis(string $sql, int $open): int
    {
        $depth = 0;
        $quote = null;
        $length = strlen($sql);
        for ($index = $open; $index < $length; $index++) {
            $character = $sql[$index];
            if ($quote !== null) {
                if ($character === '\\') {
                    $index++;
                    continue;
                }
                if ($character === $quote) {
                    if ($index + 1 < $length && $sql[$index + 1] === $quote) {
                        $index++;
                        continue;
                    }
                    $quote = null;
                }
                continue;
            }
            if ($character === "'" || $character === '"' || $character === '`') {
                $quote = $character;
                continue;
            }
            if ($character === '(') {
                $depth++;
            } elseif ($character === ')' && --$depth === 0) {
                return $index;
            }
        }
        throw new RuntimeException('Unbalanced CREATE TABLE statement in migration SQL.');
    }

    /**
     * @param array<string,string> $tables
     * @return array<string,array<string,string>>
     */
    private static function columnDefinitions(array $tables): array
    {
        $definitions = [];
        foreach ($tables as $table => $statement) {
            $open = strpos($statement, '(');
            if ($open === false) {
                continue;
            }
            $close = self::matchingParenthesis($statement, $open);
            foreach (self::splitDefinitions(substr($statement, $open + 1, $close - $open - 1)) as $definition) {
                if (preg_match('/^`?([A-Za-z_][A-Za-z0-9_]*)`?\s+(.+)$/s', $definition, $match) !== 1) {
                    continue;
                }
                $name = (string) $match[1];
                if (in_array(strtoupper($name), ['PRIMARY', 'UNIQUE', 'KEY', 'INDEX', 'CONSTRAINT', 'FOREIGN', 'CHECK'], true)) {
                    continue;
                }
                $definitions[$table][$name] = trim($definition);
            }
        }
        return $definitions;
    }

    /** @return list<string> */
    private static function splitDefinitions(string $body): array
    {
        $definitions = [];
        $start = 0;
        $depth = 0;
        $quote = null;
        $length = strlen($body);
        for ($index = 0; $index < $length; $index++) {
            $character = $body[$index];
            if ($quote !== null) {
                if ($character === '\\') {
                    $index++;
                } elseif ($character === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($character === "'" || $character === '"' || $character === '`') {
                $quote = $character;
            } elseif ($character === '(') {
                $depth++;
            } elseif ($character === ')') {
                $depth--;
            } elseif ($character === ',' && $depth === 0) {
                $definitions[] = trim(substr($body, $start, $index - $start));
                $start = $index + 1;
            }
        }
        $definitions[] = trim(substr($body, $start));
        return array_values(array_filter($definitions, static fn (string $value): bool => $value !== ''));
    }
}
