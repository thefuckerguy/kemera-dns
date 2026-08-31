<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Release;

use DateTimeImmutable;
use RuntimeException;

final class ReleaseIdentity
{
    public const PRODUCT = 'vpn-cabinet';
    public const METADATA_FILE = 'RELEASE-METADATA.json';
    public const VERSION_PATTERN = '/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?$/D';

    private readonly string $basePath;

    public function __construct(?string $basePath = null)
    {
        $this->basePath = rtrim($basePath ?? BASE_PATH, '/');
    }

    public static function current(): self
    {
        return new self(BASE_PATH);
    }

    public static function assertVersion(string $version, string $field): string
    {
        $version = trim($version);
        if (preg_match(self::VERSION_PATTERN, $version) !== 1) {
            throw new RuntimeException('Некорректный ' . $field . ': ' . ($version === '' ? '<empty>' : $version));
        }
        return $version;
    }

    public function appVersion(): string
    {
        return $this->versionFile('VERSION', 'app_version');
    }

    public function schemaVersion(): string
    {
        return $this->versionFile('SCHEMA_VERSION', 'schema_version');
    }

    public function userAgent(string $component = 'VPN-Cabinet'): string
    {
        $component = trim($component);
        if ($component === '' || preg_match('/^[A-Za-z0-9._-]{1,64}$/D', $component) !== 1) {
            throw new RuntimeException('Некорректный компонент User-Agent');
        }
        return $component . '/' . $this->appVersion();
    }

    /** @return array<string,mixed> */
    public function summary(): array
    {
        $appVersion = $this->appVersion();
        $schemaVersion = $this->schemaVersion();
        $path = $this->basePath . '/' . self::METADATA_FILE;
        if (is_link($path) || !is_file($path)) {
            throw new RuntimeException('Release metadata отсутствует или небезопасна');
        }
        $raw = file_get_contents($path);
        if ($raw === false || strlen($raw) > 65536) {
            throw new RuntimeException('Release metadata не удалось прочитать');
        }
        $metadata = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($metadata) || (int) ($metadata['schema'] ?? 0) !== 1 || ($metadata['product'] ?? '') !== self::PRODUCT) {
            throw new RuntimeException('Некорректный формат release metadata');
        }
        if (!hash_equals($appVersion, (string) ($metadata['app_version'] ?? ''))) {
            throw new RuntimeException('Release metadata app_version не совпадает с VERSION');
        }
        if (!hash_equals($schemaVersion, (string) ($metadata['schema_version'] ?? ''))) {
            throw new RuntimeException('Release metadata schema_version не совпадает с SCHEMA_VERSION');
        }
        $timestamp = (string) ($metadata['build_timestamp'] ?? '');
        try {
            $parsedTimestamp = new DateTimeImmutable($timestamp);
        } catch (\Throwable) {
            throw new RuntimeException('Некорректный build_timestamp в release metadata');
        }
        if ($timestamp === '' || $parsedTimestamp->format(DATE_ATOM) === '') {
            throw new RuntimeException('Пустой build_timestamp в release metadata');
        }
        $commitSha = $metadata['commit_sha'] ?? null;
        if ($commitSha !== null && preg_match('/^[a-f0-9]{40,64}$/D', (string) $commitSha) !== 1) {
            throw new RuntimeException('Некорректный commit_sha в release metadata');
        }
        if (!in_array((string) ($metadata['git_state'] ?? ''), ['clean', 'dirty', 'unavailable'], true)) {
            throw new RuntimeException('Некорректный git_state в release metadata');
        }
        if (!in_array((string) ($metadata['provenance'] ?? ''), ['git', 'history_unavailable'], true)) {
            throw new RuntimeException('Некорректная provenance boundary в release metadata');
        }
        if (preg_match('/^[a-f0-9]{64}$/D', (string) ($metadata['manifest_digest'] ?? '')) !== 1) {
            throw new RuntimeException('Некорректный manifest_digest в release metadata');
        }
        if (($metadata['provenance'] ?? '') === 'git' && ($commitSha === null || $metadata['git_state'] === 'unavailable')) {
            throw new RuntimeException('Git provenance требует commit_sha и clean/dirty state');
        }
        if (($metadata['provenance'] ?? '') === 'history_unavailable' && ($commitSha !== null || $metadata['git_state'] !== 'unavailable')) {
            throw new RuntimeException('History-unavailable provenance требует null commit_sha и unavailable state');
        }
        if (($metadata['provenance'] ?? '') === 'git') {
            foreach (['tree_hash' => '40,64', 'mandatory_manifest_sha256' => '64'] as $field => $length) {
                if (preg_match('/^[a-f0-9]{' . $length . '}$/D', (string) ($metadata[$field] ?? '')) !== 1) {
                    throw new RuntimeException('Некорректный ' . $field . ' в release metadata');
                }
            }
            $testBuild = ($metadata['test_build'] ?? false) === true;
            if (!$testBuild && (
                ($metadata['clean_tree'] ?? null) !== true
                || preg_match('/^[a-f0-9]{64}$/D', (string) ($metadata['release_gate_sha256'] ?? '')) !== 1
            )) {
                throw new RuntimeException('Production Git release требует clean tree и release gate digest');
            }
        }
        return $metadata;
    }

    private function versionFile(string $name, string $field): string
    {
        $path = $this->basePath . '/' . $name;
        if (is_link($path) || !is_file($path)) {
            throw new RuntimeException('Canonical ' . $field . ' file отсутствует или небезопасен');
        }
        $value = file_get_contents($path);
        if ($value === false || strlen($value) > 256) {
            throw new RuntimeException('Canonical ' . $field . ' file не удалось прочитать');
        }
        return self::assertVersion($value, $field);
    }
}
