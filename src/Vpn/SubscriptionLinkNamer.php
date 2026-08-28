<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Vpn;

final class SubscriptionLinkNamer
{
    public static function displayName(string $link, int $position = 1): string
    {
        $name = trim(self::describe($link)['name']);
        return $name !== '' ? $name : 'Сервер ' . max(1, $position);
    }

    /**
     * @param list<string> $links
     * @param list<array{protocol:string,port:int|string,source_name:string,display_name:?string,sort_order?:int|string}> $inbounds
     * @return list<string>
     */
    public static function apply(array $links, array $inbounds): array
    {
        if ($inbounds === []) {
            return $links;
        }

        $renamed = [];
        foreach ($links as $index => $link) {
            $description = self::describe($link);
            $best = null;
            $bestScore = 0;
            foreach ($inbounds as $inbound) {
                $protocolMatches = self::normalizeProtocol((string) $inbound['protocol']) === $description['protocol'];
                $portMatches = (int) $inbound['port'] > 0 && (int) $inbound['port'] === $description['port'];
                $sourceMatches = $description['name'] !== ''
                    && trim((string) $inbound['source_name']) === $description['name'];
                $score = $protocolMatches && $portMatches ? 100 : ($protocolMatches && $sourceMatches ? 80 : 0);
                if ($score > $bestScore) {
                    $best = $inbound;
                    $bestScore = $score;
                }
            }
            $publicName = trim((string) ($best['display_name'] ?? ''));
            $renamed[] = [
                'link' => $best !== null && $publicName !== '' ? self::rename($link, $publicName) : $link,
                'sort_order' => $best !== null ? (int) ($best['sort_order'] ?? 100000) : 100000,
                'original_order' => $index,
            ];
        }
        usort($renamed, static fn (array $left, array $right): int => [$left['sort_order'], $left['original_order']] <=> [$right['sort_order'], $right['original_order']]);
        return array_column($renamed, 'link');
    }

    /** @return array{protocol:string,port:int,name:string} */
    private static function describe(string $link): array
    {
        $scheme = strtolower((string) strstr($link, '://', true));
        if ($scheme === 'vmess') {
            $json = self::decodeVmess($link);
            return [
                'protocol' => 'vmess',
                'port' => (int) ($json['port'] ?? 0),
                'name' => trim((string) ($json['ps'] ?? '')),
            ];
        }

        $fragmentPosition = strrpos($link, '#');
        $name = $fragmentPosition === false ? '' : rawurldecode(substr($link, $fragmentPosition + 1));
        $withoutFragment = $fragmentPosition === false ? $link : substr($link, 0, $fragmentPosition);
        $parts = parse_url($withoutFragment);
        return [
            'protocol' => self::normalizeProtocol($scheme),
            'port' => is_array($parts) ? (int) ($parts['port'] ?? 0) : 0,
            'name' => trim($name),
        ];
    }

    private static function rename(string $link, string $name): string
    {
        if (str_starts_with(strtolower($link), 'vmess://')) {
            $json = self::decodeVmess($link);
            if ($json !== []) {
                $json['ps'] = $name;
                return 'vmess://' . base64_encode(json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            }
        }
        $fragmentPosition = strrpos($link, '#');
        $withoutFragment = $fragmentPosition === false ? $link : substr($link, 0, $fragmentPosition);
        return $withoutFragment . '#' . rawurlencode($name);
    }

    private static function decodeVmess(string $link): array
    {
        $encoded = substr($link, strlen('vmess://'));
        $encoded = strtr(trim($encoded), '-_', '+/');
        $padding = strlen($encoded) % 4;
        if ($padding !== 0) {
            $encoded .= str_repeat('=', 4 - $padding);
        }
        $decoded = base64_decode($encoded, true);
        if ($decoded === false) {
            return [];
        }
        $json = json_decode($decoded, true);
        return is_array($json) ? $json : [];
    }

    private static function normalizeProtocol(string $protocol): string
    {
        return match (strtolower(trim($protocol))) {
            'ss', 'shadowsocks' => 'shadowsocks',
            'hy2', 'hysteria', 'hysteria2' => 'hysteria2',
            default => strtolower(trim($protocol)),
        };
    }
}
