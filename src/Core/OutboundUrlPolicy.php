<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Core;

use RuntimeException;

final class OutboundUrlPolicy
{
    /** @var \Closure(string):list<string> */
    private readonly \Closure $resolver;

    /**
     * @param callable(string):list<string>|null $resolver
     * @param list<string> $allowedSchemes
     * @param list<int> $allowedHttpsPorts
     * @param list<int> $allowedHttpPorts
     * @param list<string> $allowedPrivateCidrs
     */
    public function __construct(
        ?callable $resolver = null,
        private readonly array $allowedSchemes = ['https'],
        private readonly array $allowedHttpsPorts = [443, 8443, 2053, 2083, 2087, 2096],
        private readonly array $allowedHttpPorts = [],
        private readonly array $allowedPrivateCidrs = [],
        private readonly bool $allowInsecureTls = false,
    ) {
        $this->resolver = $resolver !== null
            ? \Closure::fromCallable($resolver)
            : static fn (string $host): array => self::systemResolve($host);
    }

    public static function fromConfig(): self
    {
        $environment = strtolower((string) Config::get('app.env', 'production'));
        $allowHttp = $environment !== 'production' && (bool) Config::get('outbound.allow_http', false);
        $allowInsecureTls = $environment !== 'production' && (bool) Config::get('outbound.allow_insecure_tls', false);
        return new self(
            allowedSchemes: $allowHttp ? ['https', 'http'] : ['https'],
            allowedHttpsPorts: self::normalizePorts((array) Config::get('outbound.allowed_https_ports', [443, 8443, 2053, 2083, 2087, 2096])),
            allowedHttpPorts: $allowHttp ? self::normalizePorts((array) Config::get('outbound.allowed_http_ports', [80])) : [],
            allowedPrivateCidrs: array_values(array_filter(array_map('strval', (array) Config::get('outbound.allowed_private_cidrs', [])))),
            allowInsecureTls: $allowInsecureTls,
        );
    }

    public function prepare(string $url, ?OutboundRequestOptions $options = null): PreparedOutboundUrl
    {
        $options ??= new OutboundRequestOptions();
        $parsed = self::parse($url);
        $scheme = $parsed['scheme'];
        $host = $parsed['host'];
        $port = $parsed['port'];
        $authority = self::formatAuthority($scheme, $host, $port);

        $allowedSchemes = $options->allowedSchemes ?? $this->allowedSchemes;
        $allowedSchemes = array_values(array_unique(array_map(static fn (mixed $value): string => strtolower(trim((string) $value)), $allowedSchemes)));
        if (!in_array($scheme, $allowedSchemes, true)) {
            throw new RuntimeException('Outbound URL отклонён: схема ' . $scheme . ' запрещена.');
        }

        $allowedPorts = $options->allowedPorts ?? ($scheme === 'https' ? $this->allowedHttpsPorts : $this->allowedHttpPorts);
        if (!in_array($port, self::normalizePorts($allowedPorts), true)) {
            throw new RuntimeException('Outbound URL отклонён: порт ' . $port . ' не входит в allowlist.');
        }
        if ($scheme === 'https' && !$options->verifyTls && !$this->allowInsecureTls) {
            throw new RuntimeException('Outbound URL отклонён: проверка TLS обязательна.');
        }
        if ($options->credentialAuthority !== null) {
            $bound = self::canonicalAuthority($options->credentialAuthority);
            if (!hash_equals($bound, $authority)) {
                throw new RuntimeException('Outbound URL отклонён: credentials привязаны к другому authority.');
            }
        }

        $caFile = $this->validateCaFile($options->caFile);
        $resolvedIps = $this->resolve($host);
        foreach ($resolvedIps as $ip) {
            if (!$this->isAllowedIp($ip)) {
                throw new RuntimeException('Outbound URL отклонён: DNS вернул запрещённый адрес ' . $ip . '.');
            }
        }

        return new PreparedOutboundUrl(
            self::formatUrl($parsed),
            $scheme,
            $host,
            $port,
            $authority,
            $resolvedIps,
            $resolvedIps[0],
            $caFile,
        );
    }

    public static function canonicalAuthority(string $urlOrAuthority): string
    {
        $parsed = self::parse($urlOrAuthority);
        return self::formatAuthority($parsed['scheme'], $parsed['host'], $parsed['port']);
    }

    public function redirectUrl(string $baseUrl, string $location): string
    {
        $location = trim($location);
        if ($location === '' || preg_match('/[\x00-\x1F\x7F]/', $location) === 1 || str_contains($location, '\\')) {
            throw new RuntimeException('Outbound redirect отклонён: некорректный Location.');
        }
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $location) === 1) {
            return $location;
        }
        $base = self::parse($baseUrl);
        $prefix = $base['scheme'] . '://' . self::formatHost($base['host']);
        if ($base['port'] !== self::defaultPort($base['scheme'])) {
            $prefix .= ':' . $base['port'];
        }
        if (str_starts_with($location, '//')) {
            return $base['scheme'] . ':' . $location;
        }
        if (str_starts_with($location, '?')) {
            return $prefix . $base['path'] . $location;
        }
        $queryPosition = strpos($location, '?');
        $relativePath = $queryPosition === false ? $location : substr($location, 0, $queryPosition);
        $query = $queryPosition === false ? '' : substr($location, $queryPosition);
        $path = str_starts_with($relativePath, '/')
            ? $relativePath
            : substr($base['path'], 0, (int) strrpos($base['path'], '/') + 1) . $relativePath;
        return $prefix . self::removeDotSegments($path) . $query;
    }

    /** @return array{scheme:string,host:string,port:int,path:string,query:string} */
    private static function parse(string $url): array
    {
        $url = trim($url);
        if ($url === '' || strlen($url) > 4096 || preg_match('/[\x00-\x20\x7F]/', $url) === 1 || str_contains($url, '\\')) {
            throw new RuntimeException('Outbound URL отклонён: некорректный URL.');
        }
        $parts = parse_url($url);
        if (!is_array($parts) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            throw new RuntimeException('Outbound URL отклонён: userinfo и fragment запрещены.');
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(rtrim(trim((string) ($parts['host'] ?? ''), '[]'), '.'));
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw new RuntimeException('Outbound URL отклонён: требуется абсолютный HTTP(S) URL.');
        }
        if (strlen($host) > 253 || str_contains($host, '%') || self::isAlternateIpNotation($host)) {
            throw new RuntimeException('Outbound URL отклонён: hostname имеет запрещённый формат.');
        }
        if (filter_var($host, FILTER_VALIDATE_IP) === false) {
            if (preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $host) !== 1) {
                throw new RuntimeException('Outbound URL отклонён: hostname имеет запрещённый формат.');
            }
            if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local')) {
                throw new RuntimeException('Outbound URL отклонён: локальные hostname запрещены.');
            }
        }
        $port = isset($parts['port']) ? (int) $parts['port'] : self::defaultPort($scheme);
        if ($port < 1 || $port > 65535) {
            throw new RuntimeException('Outbound URL отклонён: некорректный порт.');
        }
        $path = (string) ($parts['path'] ?? '/');
        $path = $path === '' ? '/' : $path;
        if (!str_starts_with($path, '/')) {
            throw new RuntimeException('Outbound URL отклонён: некорректный path.');
        }
        return [
            'scheme' => $scheme,
            'host' => self::normalizeIp($host) ?? $host,
            'port' => $port,
            'path' => $path,
            'query' => isset($parts['query']) ? (string) $parts['query'] : '',
        ];
    }

    /** @param array{scheme:string,host:string,port:int,path:string,query:string} $parsed */
    private static function formatUrl(array $parsed): string
    {
        $url = $parsed['scheme'] . '://' . self::formatHost($parsed['host']);
        if ($parsed['port'] !== self::defaultPort($parsed['scheme'])) {
            $url .= ':' . $parsed['port'];
        }
        $url .= $parsed['path'];
        if ($parsed['query'] !== '') {
            $url .= '?' . $parsed['query'];
        }
        return $url;
    }

    private static function formatAuthority(string $scheme, string $host, int $port): string
    {
        return $scheme . '://' . self::formatHost($host) . ':' . $port;
    }

    private static function formatHost(string $host): string
    {
        return str_contains($host, ':') ? '[' . $host . ']' : $host;
    }

    private static function defaultPort(string $scheme): int
    {
        return $scheme === 'https' ? 443 : 80;
    }

    /** @return list<string> */
    private function resolve(string $host): array
    {
        $literal = self::normalizeIp($host);
        $answers = $literal !== null ? [$literal] : ($this->resolver)($host);
        $normalized = [];
        foreach ($answers as $answer) {
            $ip = self::normalizeIp(trim((string) $answer, '[]'));
            if ($ip === null) {
                throw new RuntimeException('Outbound URL отклонён: resolver вернул некорректный IP.');
            }
            $normalized[$ip] = true;
        }
        $ips = array_keys($normalized);
        if ($ips === []) {
            throw new RuntimeException('Outbound URL отклонён: hostname не разрешился в A/AAAA.');
        }
        return $ips;
    }

    /** @return list<string> */
    private static function systemResolve(string $host): array
    {
        $answers = [];
        $queue = [$host];
        $visited = [];
        while ($queue !== [] && count($visited) < 8) {
            $current = strtolower(rtrim((string) array_shift($queue), '.'));
            if ($current === '' || isset($visited[$current])) {
                continue;
            }
            $visited[$current] = true;
            $records = @dns_get_record($current, DNS_A | DNS_AAAA | DNS_CNAME);
            if (!is_array($records)) {
                continue;
            }
            foreach ($records as $record) {
                if (isset($record['ip'])) {
                    $answers[] = (string) $record['ip'];
                }
                if (isset($record['ipv6'])) {
                    $answers[] = (string) $record['ipv6'];
                }
                if (($record['type'] ?? '') === 'CNAME' && isset($record['target'])) {
                    $queue[] = (string) $record['target'];
                }
            }
        }
        return array_values(array_unique($answers));
    }

    private function isAllowedIp(string $ip): bool
    {
        if ($this->isHardBlockedIp($ip)) {
            return false;
        }
        foreach ($this->allowedPrivateCidrs as $cidr) {
            if ($this->isPrivateOrSharedIp($ip) && self::ipInCidr($ip, $cidr)) {
                return true;
            }
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            if (self::ipInCidr($ip, '100.64.0.0/10')) {
                return false;
            }
            return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        }
        if (self::ipv4FromMappedIpv6($ip) !== null) {
            return false;
        }
        return self::ipInCidr($ip, '2000::/3')
            && !self::ipInCidr($ip, 'fc00::/7');
    }

    private function isHardBlockedIp(string $ip): bool
    {
        $mapped = self::ipv4FromMappedIpv6($ip);
        if ($mapped !== null) {
            return true;
        }
        $hardCidrs = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
            ? ['0.0.0.0/8', '127.0.0.0/8', '169.254.0.0/16', '192.0.2.0/24', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4']
            : ['::/128', '::1/128', 'fe80::/10', 'ff00::/8', '2001::/23', '2001:db8::/32', '2002::/16', '3fff::/20'];
        foreach ($hardCidrs as $cidr) {
            if (self::ipInCidr($ip, $cidr)) {
                return true;
            }
        }
        return false;
    }

    private function isPrivateOrSharedIp(string $ip): bool
    {
        $cidrs = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
            ? ['10.0.0.0/8', '100.64.0.0/10', '172.16.0.0/12', '192.168.0.0/16']
            : ['fc00::/7'];
        foreach ($cidrs as $cidr) {
            if (self::ipInCidr($ip, $cidr)) {
                return true;
            }
        }
        return false;
    }

    private function validateCaFile(?string $caFile): ?string
    {
        if ($caFile === null || trim($caFile) === '') {
            return null;
        }
        $real = realpath($caFile);
        $certRoot = defined('BASE_PATH') ? realpath(BASE_PATH . '/resources/certs') : false;
        if ($real === false || !is_file($real) || $certRoot === false || !str_starts_with($real, $certRoot . DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('Outbound TLS CA отклонён: разрешены только файлы из resources/certs.');
        }
        return $real;
    }

    private static function isAlternateIpNotation(string $host): bool
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return false;
        }
        return preg_match('/^(?:\d+|0x[0-9a-f]+)$/i', $host) === 1
            || preg_match('/^[0-9.]+$/', $host) === 1
            || preg_match('/(?:^|\.)0x[0-9a-f]+(?:\.|$)/i', $host) === 1;
    }

    private static function normalizeIp(string $ip): ?string
    {
        $packed = @inet_pton($ip);
        return $packed === false ? null : (inet_ntop($packed) ?: null);
    }

    private static function ipv4FromMappedIpv6(string $ip): ?string
    {
        $packed = @inet_pton($ip);
        if ($packed === false || strlen($packed) !== 16 || substr($packed, 0, 12) !== str_repeat("\0", 10) . "\xff\xff") {
            return null;
        }
        return inet_ntop(substr($packed, 12)) ?: null;
    }

    private static function ipInCidr(string $ip, string $cidr): bool
    {
        [$network, $prefix] = array_pad(explode('/', trim($cidr), 2), 2, null);
        $ipBytes = @inet_pton(trim($ip));
        $networkBytes = @inet_pton(trim((string) $network));
        if ($ipBytes === false || $networkBytes === false || strlen($ipBytes) !== strlen($networkBytes) || !is_numeric($prefix)) {
            return false;
        }
        $bits = (int) $prefix;
        $maxBits = strlen($ipBytes) * 8;
        if ($bits < 0 || $bits > $maxBits) {
            return false;
        }
        $fullBytes = intdiv($bits, 8);
        if ($fullBytes > 0 && substr($ipBytes, 0, $fullBytes) !== substr($networkBytes, 0, $fullBytes)) {
            return false;
        }
        $remaining = $bits % 8;
        if ($remaining === 0) {
            return true;
        }
        $mask = (0xff << (8 - $remaining)) & 0xff;
        return (ord($ipBytes[$fullBytes]) & $mask) === (ord($networkBytes[$fullBytes]) & $mask);
    }

    /** @param array<mixed> $ports @return list<int> */
    private static function normalizePorts(array $ports): array
    {
        $normalized = [];
        foreach ($ports as $port) {
            $port = (int) $port;
            if ($port >= 1 && $port <= 65535) {
                $normalized[$port] = true;
            }
        }
        return array_keys($normalized);
    }

    private static function removeDotSegments(string $path): string
    {
        $segments = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($segments);
                continue;
            }
            $segments[] = $segment;
        }
        return '/' . implode('/', $segments) . (str_ends_with($path, '/') ? '/' : '');
    }
}
