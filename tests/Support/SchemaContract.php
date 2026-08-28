<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Tests\Support;

use RuntimeException;

final class SchemaContract
{
    /** @return array<string,list<string>> */
    public static function tables(string $sql): array
    {
        preg_match_all('/CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\s+([A-Za-z0-9_]+)\s*\((.*?)\)\s*(?:ENGINE\s*=.*?|);/is', $sql, $matches, PREG_SET_ORDER);
        $tables = [];
        foreach ($matches as $match) {
            $columns = [];
            foreach (preg_split('/\R/', (string) $match[2]) ?: [] as $line) {
                $line = trim($line, " \t\r\n,");
                if ($line === '' || preg_match('/^(?:PRIMARY|UNIQUE|INDEX|KEY|CONSTRAINT|FOREIGN|CHECK)\b/i', $line) === 1) {
                    continue;
                }
                if (preg_match('/^`?([A-Za-z_][A-Za-z0-9_]*)`?\s+/', $line, $column) === 1) {
                    $columns[] = strtolower($column[1]);
                }
            }
            sort($columns);
            $tables[strtolower($match[1])] = array_values(array_unique($columns));
        }
        if ($tables === []) {
            throw new RuntimeException('No CREATE TABLE contracts parsed.');
        }
        ksort($tables);
        return $tables;
    }
}
