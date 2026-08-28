<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Vpn\Subscription;

final class YamlEncoder
{
    /** @param array<string,mixed> $value */
    public static function encode(array $value): string
    {
        return implode("\n", self::lines($value, 0)) . "\n";
    }

    /** @return list<string> */
    private static function lines(array $value, int $depth): array
    {
        $lines = [];
        $indent = str_repeat('  ', $depth);
        if (array_is_list($value)) {
            foreach ($value as $item) {
                if (is_array($item) && $item !== []) {
                    $nested = self::lines($item, $depth + 1);
                    $first = array_shift($nested);
                    $lines[] = $indent . '- ' . ltrim((string) $first);
                    array_push($lines, ...$nested);
                } else {
                    $lines[] = $indent . '- ' . self::scalar($item);
                }
            }
            return $lines;
        }

        foreach ($value as $key => $item) {
            $encodedKey = preg_match('/^[A-Za-z0-9_-]+$/', (string) $key) === 1 ? (string) $key : self::scalar((string) $key);
            if (is_array($item) && $item !== []) {
                $lines[] = $indent . $encodedKey . ':';
                array_push($lines, ...self::lines($item, $depth + 1));
            } else {
                $lines[] = $indent . $encodedKey . ': ' . (is_array($item) ? '[]' : self::scalar($item));
            }
        }
        return $lines;
    }

    private static function scalar(mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            is_int($value), is_float($value) => (string) $value,
            $value === null => 'null',
            default => json_encode((string) $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        };
    }
}
