<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Tests\Framework;

use JsonException;
use RuntimeException;

final class MandatorySuiteManifest
{
    public const PATH = BASE_PATH . '/tests/mandatory-suites.json';

    /** @return array<string,mixed> */
    public static function load(): array
    {
        $raw = file_get_contents(self::PATH);
        if (!is_string($raw)) {
            throw new RuntimeException('Mandatory suite manifest is unavailable: ' . self::PATH);
        }
        try {
            $manifest = json_decode($raw, true, 128, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Mandatory suite manifest is invalid JSON: ' . $exception->getMessage(), 0, $exception);
        }
        if (!is_array($manifest)) {
            throw new RuntimeException('Mandatory suite manifest must contain a JSON object.');
        }
        self::validate($manifest);
        return $manifest;
    }

    /** @param array<string,mixed> $manifest */
    public static function validate(array $manifest): void
    {
        if (($manifest['schema'] ?? null) !== 1) {
            throw new RuntimeException('Unsupported mandatory suite manifest schema.');
        }
        $supportedPhp = self::stringList($manifest['supported_php'] ?? null, 'supported_php');
        if ($supportedPhp === [] || count($supportedPhp) !== count(array_unique($supportedPhp))) {
            throw new RuntimeException('supported_php must be a non-empty unique list.');
        }
        foreach ($supportedPhp as $version) {
            if (preg_match('/^\d+\.\d+$/D', $version) !== 1) {
                throw new RuntimeException('Invalid supported PHP version: ' . $version);
            }
        }
        $sortedPhp = $supportedPhp;
        usort($sortedPhp, 'version_compare');
        if ($sortedPhp !== $supportedPhp) {
            throw new RuntimeException('supported_php must be ordered from oldest to newest.');
        }
        $lastPhp = explode('.', $supportedPhp[array_key_last($supportedPhp)]);
        $expectedComposerConstraint = '>=' . $supportedPhp[0] . ' <' . $lastPhp[0] . '.' . ((int) $lastPhp[1] + 1);
        $composerRaw = file_get_contents(BASE_PATH . '/composer.json');
        try {
            $composer = is_string($composerRaw)
                ? json_decode($composerRaw, true, 64, JSON_THROW_ON_ERROR)
                : null;
        } catch (JsonException $exception) {
            throw new RuntimeException('composer.json is invalid: ' . $exception->getMessage(), 0, $exception);
        }
        if (!is_array($composer) || ($composer['require']['php'] ?? null) !== $expectedComposerConstraint) {
            throw new RuntimeException(
                'composer.json PHP constraint must match the manifest: ' . $expectedComposerConstraint
            );
        }

        $targets = $manifest['targets'] ?? null;
        if (!is_array($targets) || array_keys($targets) !== ['sqlite', 'mysql']) {
            throw new RuntimeException('Manifest targets must be exactly sqlite and mysql.');
        }
        foreach ($targets as $target => $configuration) {
            if (!is_array($configuration)) {
                throw new RuntimeException('Invalid target configuration: ' . $target);
            }
            $extensions = self::stringList($configuration['required_extensions'] ?? null, $target . '.required_extensions');
            if ($extensions === [] || count($extensions) !== count(array_unique($extensions))) {
                throw new RuntimeException('Target extensions must be a non-empty unique list: ' . $target);
            }
            if (!is_bool($configuration['requires_database_service'] ?? null)) {
                throw new RuntimeException('Target database-service flag must be boolean: ' . $target);
            }
        }

        $requiredDomains = self::stringList($manifest['required_domains'] ?? null, 'required_domains');
        if ($requiredDomains === [] || count($requiredDomains) !== count(array_unique($requiredDomains))) {
            throw new RuntimeException('required_domains must be a non-empty unique list.');
        }
        $suites = $manifest['suites'] ?? null;
        if (!is_array($suites) || $suites === []) {
            throw new RuntimeException('Manifest suites must be a non-empty list.');
        }

        $suiteNames = [];
        $coveredDomains = [];
        $registeredFiles = [];
        $targetCounts = array_fill_keys(array_keys($targets), 0);
        foreach ($suites as $suite) {
            if (!is_array($suite)) {
                throw new RuntimeException('Every mandatory suite entry must be an object.');
            }
            $name = $suite['name'] ?? null;
            if (!is_string($name) || preg_match('/^[a-z][a-z0-9_]*$/D', $name) !== 1 || isset($suiteNames[$name])) {
                throw new RuntimeException('Mandatory suite names must be unique safe identifiers.');
            }
            $suiteNames[$name] = true;
            $suiteTargets = self::stringList($suite['targets'] ?? null, $name . '.targets');
            $registrationFiles = self::stringList($suite['registration_files'] ?? null, $name . '.registration_files');
            $domains = self::stringList($suite['domains'] ?? null, $name . '.domains');
            if ($suiteTargets === [] || $registrationFiles === [] || $domains === []) {
                throw new RuntimeException('Suite targets, registration files and domains cannot be empty: ' . $name);
            }
            foreach ($suiteTargets as $target) {
                if (!array_key_exists($target, $targets)) {
                    throw new RuntimeException('Suite references unknown target ' . $target . ': ' . $name);
                }
                $targetCounts[$target]++;
            }
            foreach ($registrationFiles as $registrationFile) {
                if (preg_match('/^[a-z][a-z0-9_]*$/D', $registrationFile) !== 1) {
                    throw new RuntimeException('Unsafe suite registration filename: ' . $registrationFile);
                }
                $path = BASE_PATH . '/tests/Suites/' . $registrationFile . '.php';
                if (!is_file($path)) {
                    throw new RuntimeException('Mandatory suite registration file is missing: ' . $registrationFile);
                }
                $registeredFiles[$registrationFile] = true;
            }
            foreach ($domains as $domain) {
                if (!in_array($domain, $requiredDomains, true)) {
                    throw new RuntimeException('Suite references undeclared critical domain ' . $domain . ': ' . $name);
                }
                $coveredDomains[$domain] = true;
            }
        }
        foreach ($targetCounts as $target => $count) {
            if ($count < 1) {
                throw new RuntimeException('Mandatory target has no suites: ' . $target);
            }
        }
        $missingDomains = array_values(array_diff($requiredDomains, array_keys($coveredDomains)));
        if ($missingDomains !== []) {
            throw new RuntimeException('Critical domains have no mandatory suite: ' . implode(', ', $missingDomains));
        }

        $files = glob(BASE_PATH . '/tests/Suites/*.php') ?: [];
        $actualFiles = array_map(static fn (string $path): string => pathinfo($path, PATHINFO_FILENAME), $files);
        sort($actualFiles, SORT_STRING);
        $declaredFiles = array_keys($registeredFiles);
        sort($declaredFiles, SORT_STRING);
        if ($actualFiles !== $declaredFiles) {
            throw new RuntimeException(
                'Suite registration drift: manifest=[' . implode(',', $declaredFiles)
                . '] filesystem=[' . implode(',', $actualFiles) . ']'
            );
        }

        $databaseMatrix = $manifest['database_matrix'] ?? null;
        if (!is_array($databaseMatrix) || count($databaseMatrix) < 2) {
            throw new RuntimeException('Database release matrix must contain MySQL and MariaDB.');
        }
        $families = [];
        foreach ($databaseMatrix as $database) {
            if (!is_array($database)) {
                throw new RuntimeException('Invalid database matrix entry.');
            }
            foreach (['name', 'label', 'image', 'family', 'version'] as $field) {
                if (!is_string($database[$field] ?? null) || trim($database[$field]) === '') {
                    throw new RuntimeException('Database matrix field is missing: ' . $field);
                }
            }
            if (!is_int($database['port'] ?? null) || $database['port'] < 1 || $database['port'] > 65535) {
                throw new RuntimeException('Database matrix port is invalid: ' . (string) ($database['name'] ?? 'unknown'));
            }
            $families[] = $database['family'];
        }
        sort($families, SORT_STRING);
        if ($families !== ['mariadb', 'mysql']) {
            throw new RuntimeException('Database release matrix must be exactly MariaDB and MySQL.');
        }
    }

    /** @param array<string,mixed> $manifest @return list<string> */
    public static function supportedPhp(array $manifest): array
    {
        return self::stringList($manifest['supported_php'] ?? null, 'supported_php');
    }

    /** @param array<string,mixed> $manifest @return list<array<string,mixed>> */
    public static function suites(array $manifest, ?string $target = null): array
    {
        $suites = [];
        foreach ($manifest['suites'] as $suite) {
            if ($target === null || in_array($target, $suite['targets'], true)) {
                $suites[] = $suite;
            }
        }
        return $suites;
    }

    /** @param array<string,mixed> $manifest @return array<string,mixed> */
    public static function suite(array $manifest, string $name): array
    {
        foreach (self::suites($manifest) as $suite) {
            if ($suite['name'] === $name) {
                return $suite;
            }
        }
        throw new RuntimeException('Unknown mandatory suite: ' . $name);
    }

    /** @param array<string,mixed> $manifest @return list<string> */
    public static function requiredExtensions(array $manifest, string $target): array
    {
        if (!isset($manifest['targets'][$target]) || !is_array($manifest['targets'][$target])) {
            throw new RuntimeException('Unknown mandatory target: ' . $target);
        }
        return self::stringList($manifest['targets'][$target]['required_extensions'] ?? null, $target . '.required_extensions');
    }

    public static function extensionAvailable(string $extension): bool
    {
        $normalized = strtolower($extension);
        if ($normalized === 'pdo_sqlite' || $normalized === 'pdo_mysql') {
            if (!class_exists(\PDO::class)) {
                return false;
            }
            $driver = $normalized === 'pdo_sqlite' ? 'sqlite' : 'mysql';
            return in_array($driver, \PDO::getAvailableDrivers(), true);
        }
        return extension_loaded($extension);
    }

    /** @return list<string> */
    private static function stringList(mixed $value, string $field): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new RuntimeException('Manifest field must be a list: ' . $field);
        }
        $result = [];
        foreach ($value as $item) {
            if (!is_string($item) || trim($item) === '') {
                throw new RuntimeException('Manifest list contains an invalid value: ' . $field);
            }
            $result[] = $item;
        }
        return $result;
    }
}
