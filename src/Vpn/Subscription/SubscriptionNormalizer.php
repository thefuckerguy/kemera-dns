<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Vpn\Subscription;

use RuntimeException;
use Vpn\Cabinet\Vpn\SubscriptionLinkNamer;

final class SubscriptionNormalizer
{
    private const PROTOCOLS = ['vless', 'trojan', 'vmess'];
    private const NETWORKS = ['tcp', 'ws', 'grpc', 'http', 'h2', 'httpupgrade', 'xhttp'];
    private const SECURITY = ['none', 'tls', 'reality'];

    /** @param list<string> $links */
    public function normalize(array $subscription, array $links): NormalizedSubscription
    {
        $endpoints = [];
        $names = [];
        foreach ($links as $index => $link) {
            $endpoint = $this->parse($link, $index + 1);
            $name = $endpoint->name;
            $base = $name;
            $suffix = 2;
            while (isset($names[mb_strtolower($name)])) {
                $name = mb_substr($base, 0, 72) . ' #' . $suffix++;
            }
            $names[mb_strtolower($name)] = true;
            if ($name !== $endpoint->name) {
                $data = $endpoint->toArray();
                $data['name'] = $name;
                $endpoint = self::fromArray($data);
            }
            $endpoints[] = $endpoint;
        }
        if ($endpoints === []) {
            throw new RuntimeException('Нормализованная подписка не содержит поддерживаемых конфигураций.');
        }

        $name = trim((string) ($subscription['subscription_name'] ?? ''))
            ?: trim((string) ($subscription['plan_name'] ?? ''))
            ?: 'Subscription';
        $trafficGb = max(0, (int) ($subscription['traffic_gb'] ?? 0));
        return new NormalizedSubscription(
            max(0, (int) ($subscription['id'] ?? 0)),
            self::cleanText($name, 120),
            (string) ($subscription['expires_at'] ?? ''),
            $trafficGb * 1073741824,
            $endpoints,
        );
    }

    public function parse(string $link, int $position = 1): NormalizedEndpoint
    {
        if ($link === '' || strlen($link) > 8192 || preg_match('/[\x00-\x1F\x7F]/', $link) === 1) {
            throw new RuntimeException('Конфигурация подписки имеет недопустимый размер или управляющие символы.');
        }
        $scheme = strtolower((string) strstr($link, '://', true));
        if (!in_array($scheme, self::PROTOCOLS, true)) {
            throw new RuntimeException('Формат v1 не поддерживает протокол: ' . ($scheme !== '' ? $scheme : 'unknown'));
        }
        return $scheme === 'vmess'
            ? $this->parseVmess($link, $position)
            : $this->parseUri($link, $scheme, $position);
    }

    private function parseUri(string $link, string $protocol, int $position): NormalizedEndpoint
    {
        $fragmentPosition = strrpos($link, '#');
        $fragment = $fragmentPosition === false ? '' : substr($link, $fragmentPosition + 1);
        $withoutFragment = $fragmentPosition === false ? $link : substr($link, 0, $fragmentPosition);
        $parts = parse_url($withoutFragment);
        if (!is_array($parts)) {
            throw new RuntimeException('Не удалось разобрать ' . strtoupper($protocol) . '-ссылку.');
        }
        $server = trim((string) ($parts['host'] ?? ''));
        $port = (int) ($parts['port'] ?? 0);
        $credential = rawurldecode((string) ($parts['user'] ?? ''));
        if ($server === '' || $port < 1 || $port > 65535 || $credential === '') {
            throw new RuntimeException(strtoupper($protocol) . '-ссылка не содержит обязательный server, port или credential.');
        }
        $query = self::query((string) ($parts['query'] ?? ''));
        $network = self::enum((string) ($query['type'] ?? $query['network'] ?? 'tcp'), self::NETWORKS, 'tcp', 'network');
        $security = self::enum((string) ($query['security'] ?? 'none'), self::SECURITY, 'none', 'security');
        $name = self::name(rawurldecode($fragment), $link, $position);
        $alpn = array_values(array_filter(array_map(
            static fn (string $value): string => self::cleanText(rawurldecode(trim($value)), 32),
            explode(',', (string) ($query['alpn'] ?? ''))
        )));

        return new NormalizedEndpoint(
            protocol: $protocol,
            name: $name,
            server: self::cleanText($server, 255),
            port: $port,
            userId: $protocol === 'vless' ? self::cleanText($credential, 190) : null,
            password: $protocol === 'trojan' ? self::cleanText($credential, 500) : null,
            encryption: self::cleanText((string) ($query['encryption'] ?? 'none'), 190),
            flow: self::cleanText((string) ($query['flow'] ?? ''), 64),
            network: $network,
            security: $security,
            serverName: self::cleanText((string) ($query['sni'] ?? $query['serverName'] ?? ''), 255),
            fingerprint: self::cleanText((string) ($query['fp'] ?? $query['fingerprint'] ?? ''), 64),
            publicKey: self::cleanText((string) ($query['pbk'] ?? $query['publicKey'] ?? ''), 190),
            shortId: self::cleanText((string) ($query['sid'] ?? $query['shortId'] ?? ''), 64),
            path: self::cleanText(rawurldecode((string) ($query['path'] ?? '')), 1000),
            host: self::cleanText((string) ($query['host'] ?? ''), 255),
            serviceName: self::cleanText(rawurldecode((string) ($query['serviceName'] ?? $query['service_name'] ?? '')), 255),
            alpn: $alpn,
            allowInsecure: self::truthy($query['allowInsecure'] ?? $query['insecure'] ?? false),
        );
    }

    private function parseVmess(string $link, int $position): NormalizedEndpoint
    {
        $encoded = strtr(trim(substr($link, strlen('vmess://'))), '-_', '+/');
        $padding = strlen($encoded) % 4;
        if ($padding !== 0) {
            $encoded .= str_repeat('=', 4 - $padding);
        }
        $decoded = base64_decode($encoded, true);
        $payload = $decoded !== false ? json_decode($decoded, true, 16) : null;
        if (!is_array($payload)) {
            throw new RuntimeException('VMess-ссылка не содержит корректный JSON.');
        }
        $server = trim((string) ($payload['add'] ?? ''));
        $port = (int) ($payload['port'] ?? 0);
        $uuid = trim((string) ($payload['id'] ?? ''));
        if ($server === '' || $port < 1 || $port > 65535 || $uuid === '') {
            throw new RuntimeException('VMess-ссылка не содержит обязательный server, port или UUID.');
        }
        $network = self::enum((string) ($payload['net'] ?? 'tcp'), self::NETWORKS, 'tcp', 'network');
        $security = self::enum((string) ($payload['tls'] ?? 'none'), self::SECURITY, 'none', 'security');
        $alpn = is_array($payload['alpn'] ?? null)
            ? $payload['alpn']
            : explode(',', (string) ($payload['alpn'] ?? ''));
        $alpn = array_values(array_filter(array_map(
            static fn (mixed $value): string => self::cleanText(trim((string) $value), 32),
            $alpn
        )));

        return new NormalizedEndpoint(
            protocol: 'vmess',
            name: self::name((string) ($payload['ps'] ?? ''), $link, $position),
            server: self::cleanText($server, 255),
            port: $port,
            userId: self::cleanText($uuid, 190),
            encryption: self::cleanText((string) ($payload['scy'] ?? 'auto'), 64),
            alterId: max(0, (int) ($payload['aid'] ?? 0)),
            network: $network,
            security: $security,
            serverName: self::cleanText((string) ($payload['sni'] ?? ''), 255),
            fingerprint: self::cleanText((string) ($payload['fp'] ?? ''), 64),
            path: self::cleanText((string) ($payload['path'] ?? ''), 1000),
            host: self::cleanText((string) ($payload['host'] ?? ''), 255),
            serviceName: self::cleanText((string) ($payload['path'] ?? ''), 255),
            alpn: $alpn,
            allowInsecure: self::truthy($payload['allowInsecure'] ?? false),
        );
    }

    /** @return array<string,string> */
    private static function query(string $query): array
    {
        $result = [];
        foreach (explode('&', $query) as $pair) {
            if ($pair === '') {
                continue;
            }
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $key = rawurldecode($key);
            if ($key !== '' && strlen($key) <= 64 && !array_key_exists($key, $result)) {
                $result[$key] = rawurldecode($value);
            }
        }
        return $result;
    }

    private static function name(string $candidate, string $link, int $position): string
    {
        $candidate = self::cleanText($candidate, 80);
        if ($candidate === '') {
            $candidate = self::cleanText(SubscriptionLinkNamer::displayName($link, $position), 80);
        }
        return $candidate !== '' ? $candidate : 'Server ' . max(1, $position);
    }

    private static function enum(string $value, array $allowed, string $fallback, string $field): string
    {
        $value = strtolower(trim($value));
        if ($value === '') {
            return $fallback;
        }
        if (!in_array($value, $allowed, true)) {
            throw new RuntimeException('Неподдерживаемое значение ' . $field . ': ' . self::cleanText($value, 64));
        }
        return $value;
    }

    private static function truthy(mixed $value): bool
    {
        return in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes'], true);
    }

    private static function cleanText(string $value, int $limit): string
    {
        $value = trim(preg_replace('/[\x00-\x1F\x7F]/u', '', $value) ?? '');
        return mb_substr($value, 0, $limit);
    }

    /** @param array<string,mixed> $data */
    private static function fromArray(array $data): NormalizedEndpoint
    {
        return new NormalizedEndpoint(
            protocol: (string) $data['protocol'],
            name: (string) $data['name'],
            server: (string) $data['server'],
            port: (int) $data['port'],
            userId: isset($data['user_id']) ? (string) $data['user_id'] : null,
            password: isset($data['password']) ? (string) $data['password'] : null,
            encryption: (string) $data['encryption'],
            alterId: (int) $data['alter_id'],
            flow: (string) $data['flow'],
            network: (string) $data['network'],
            security: (string) $data['security'],
            serverName: (string) $data['server_name'],
            fingerprint: (string) $data['fingerprint'],
            publicKey: (string) $data['public_key'],
            shortId: (string) $data['short_id'],
            path: (string) $data['path'],
            host: (string) $data['host'],
            serviceName: (string) $data['service_name'],
            alpn: (array) $data['alpn'],
            allowInsecure: (bool) $data['allow_insecure'],
        );
    }
}
