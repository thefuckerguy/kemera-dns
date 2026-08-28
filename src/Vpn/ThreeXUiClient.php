<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Vpn;

use RuntimeException;
use Throwable;
use Vpn\Cabinet\Core\Crypto;
use Vpn\Cabinet\Core\HttpClient;
use Vpn\Cabinet\Core\OutboundRequestOptions;
use Vpn\Cabinet\Core\OutboundUrlPolicy;
use Vpn\Cabinet\Release\ReleaseIdentity;

final class ThreeXUiClient
{
    private readonly HttpClient $http;
    private ?string $cookie = null;
    private ?string $csrfToken = null;

    public function __construct(
        private readonly array $node,
        ?HttpClient $http = null,
        ?callable $transport = null,
        ?OutboundUrlPolicy $outboundPolicy = null,
    )
    {
        if ($http !== null && $transport !== null) {
            throw new RuntimeException('Передайте HttpClient или transport, но не оба одновременно.');
        }
        $this->http = $http ?? new HttpClient($outboundPolicy, $transport);
    }

    /** @return array{mode:string,response:array,verified:array} */
    public function provision(array $client, array $inboundIds): array
    {
        $inboundIds = array_values(array_unique(array_map('intval', $inboundIds)));
        if ($inboundIds === []) {
            throw new RuntimeException('Для узла не выбраны inbound ID');
        }

        // Режим авторизации не определяет версию API: актуальный clients API
        // одинаково работает и с Bearer token, и с login/session + CSRF.
        $response = $this->request('POST', '/panel/api/clients/add', [
            'client' => $client,
            'inboundIds' => $inboundIds,
        ], false);
        if ($this->isSuccess($response)) {
            $verified = $this->getGlobalClient((string) $client['email']);
            $this->assertGlobalAttachments($verified, $inboundIds);
            return ['mode' => 'clients_api', 'response' => $response, 'verified' => $verified];
        }
        if (!in_array($response['status'], [404, 405], true)) {
            $existing = $this->getGlobalClient((string) $client['email']);
            if ($existing !== null) {
                $fullClient = $this->normalizeGlobalClientPayload(array_replace((array) $existing['client'], $client));
                $updated = $this->request('POST', '/panel/api/clients/update/' . rawurlencode((string) $client['email']), $fullClient, false);
                $this->assertSuccess($updated, 'обновление уже созданного клиента');
                $attached = array_values(array_unique(array_map('intval', (array) ($existing['inboundIds'] ?? []))));
                $missing = array_values(array_diff($inboundIds, $attached));
                if ($missing !== []) {
                    $attach = $this->request('POST', '/panel/api/clients/' . rawurlencode((string) $client['email']) . '/attach', ['inboundIds' => $missing], false);
                    $this->assertSuccess($attach, 'привязка клиента к inbound');
                }
                $extra = array_values(array_diff($attached, $inboundIds));
                if ($extra !== []) {
                    $detach = $this->request('POST', '/panel/api/clients/' . rawurlencode((string) $client['email']) . '/detach', ['inboundIds' => $extra], false);
                    $this->assertSuccess($detach, 'отвязка клиента от лишних inbound');
                }
                $verified = $this->getGlobalClient((string) $client['email']);
                $this->assertGlobalAttachments($verified, $inboundIds);
                return ['mode' => 'clients_api_recovered', 'response' => $updated, 'verified' => $verified];
            }
            $this->assertSuccess($response, 'добавление клиента');
        }

        $results = [];
        $verifiedClients = [];
        foreach ($inboundIds as $inboundId) {
            $legacy = $this->request('POST', '/panel/api/inbounds/addClient', [
                'id' => $inboundId,
                'settings' => json_encode(['clients' => [$client]], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ]);
            $existing = $this->findLegacyClient($inboundId, (string) $client['email']);
            if (!$this->isSuccess($legacy) && $existing === null) {
                $this->assertSuccess($legacy, 'добавление клиента в inbound ' . $inboundId);
            }
            if ($existing === null) {
                throw new RuntimeException('3X-UI ответил успешно, но клиент не найден в inbound ' . $inboundId);
            }
            $verifiedClients[] = $existing;
            $results[] = $legacy;
        }
        return [
            'mode' => 'legacy_inbounds_api',
            'response' => $results,
            'verified' => [
                'client' => $verifiedClients[0],
                'inboundIds' => $inboundIds,
                'clients' => $verifiedClients,
            ],
        ];
    }

    public function update(string $email, string $uuid, array $inboundIds, array $changes): array
    {
        $current = $this->request('GET', '/panel/api/clients/get/' . rawurlencode($email), null, false);
        if ($this->isSuccess($current) && is_array($current['json']['obj']['client'] ?? null)) {
            $client = array_replace($current['json']['obj']['client'], $changes);
            // Global clients API can return its internal numeric database id.
            // The update DTO expects the Xray client UUID in this field.
            $client['id'] = (string) $uuid;
            $client['email'] = $email;
            $client = $this->normalizeGlobalClientPayload($client);
            $updated = $this->request('POST', '/panel/api/clients/update/' . rawurlencode($email), $client, false);
            $this->assertSuccess($updated, 'обновление клиента');
            return ['mode' => 'clients_api', 'response' => $updated];
        }

        $client = array_replace(['id' => $uuid, 'email' => $email], $changes);
        $results = [];
        foreach ($inboundIds as $inboundId) {
            $legacy = $this->request('POST', '/panel/api/inbounds/updateClient/' . rawurlencode($uuid), [
                'id' => (int) $inboundId,
                'settings' => json_encode(['clients' => [$client]], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ]);
            $this->assertSuccess($legacy, 'обновление клиента в inbound ' . $inboundId);
            $results[] = $legacy;
        }
        return ['mode' => 'legacy_inbounds_api', 'response' => $results];
    }

    public function disable(string $email, string $uuid, array $inboundIds): void
    {
        $this->update($email, $uuid, $inboundIds, ['enable' => false]);
        $global = $this->getGlobalClient($email);
        if ($global !== null) {
            $client = is_array($global['client'] ?? null) ? $global['client'] : $global;
            if (self::enabledValue($client['enable'] ?? true)) {
                throw new RuntimeException('3X-UI принял revoke, но клиент остался включён');
            }
        }
        foreach (array_values(array_unique(array_map('intval', $inboundIds))) as $inboundId) {
            if ($inboundId < 1) {
                continue;
            }
            $legacy = $this->findLegacyClient($inboundId, $email);
            if ($legacy !== null && self::enabledValue($legacy['enable'] ?? true)) {
                throw new RuntimeException('3X-UI принял revoke, но клиент остался включён в inbound ' . $inboundId);
            }
        }
    }

    public function resetTraffic(string $email, array $inboundIds): void
    {
        $email = trim($email);
        if ($email === '') {
            throw new RuntimeException('Не задан email клиента 3X-UI.');
        }
        $response = $this->request('POST', '/panel/api/clients/resetTraffic/' . rawurlencode($email), null, false);
        if ($this->isSuccess($response)) {
            return;
        }
        if (!in_array($response['status'], [404, 405], true)) {
            $this->assertSuccess($response, 'сброс трафика клиента');
        }
        $inboundIds = array_values(array_unique(array_filter(array_map('intval', $inboundIds), static fn (int $id): bool => $id > 0)));
        if ($inboundIds === []) {
            throw new RuntimeException('Для сброса трафика не найдены inbound ID.');
        }
        foreach ($inboundIds as $inboundId) {
            $legacy = $this->request(
                'POST',
                '/panel/api/inbounds/' . $inboundId . '/resetClientTraffic/' . rawurlencode($email),
                null,
                false,
            );
            $this->assertSuccess($legacy, 'сброс трафика в inbound ' . $inboundId);
        }
    }

    public function delete(string $email, string $uuid, array $inboundIds): void
    {
        $response = $this->request('POST', '/panel/api/clients/del/' . rawurlencode($email), null, false);
        if ($this->isSuccess($response)) {
            if ($this->getGlobalClient($email) !== null) {
                throw new RuntimeException('3X-UI ответил успешно, но клиент остался в разделе «Клиенты»');
            }
        } elseif (!in_array($response['status'], [404, 405], true)) {
            if ($this->getGlobalClient($email) === null) {
                // Some 3X-UI builds return an error after removing the global
                // client. Continue below and verify every configured inbound.
            } else {
                $this->assertSuccess($response, 'удаление клиента');
            }
        }

        foreach (array_values(array_unique(array_map('intval', $inboundIds))) as $inboundId) {
            if ($inboundId < 1 || $this->findLegacyClient($inboundId, $email) === null) {
                continue;
            }
            $legacy = $this->request(
                'POST',
                '/panel/api/inbounds/' . $inboundId . '/delClientByEmail/' . rawurlencode($email),
                null,
                false
            );
            if (!$this->isSuccess($legacy) && in_array($legacy['status'], [404, 405], true)) {
                $legacy = $this->request(
                    'POST',
                    '/panel/api/inbounds/' . $inboundId . '/delClient/' . rawurlencode($uuid),
                    null,
                    false
                );
            }
            if (!$this->isSuccess($legacy) && $this->findLegacyClient($inboundId, $email) !== null) {
                $this->assertSuccess($legacy, 'удаление клиента из inbound ' . $inboundId);
            }
            if ($this->findLegacyClient($inboundId, $email) !== null) {
                throw new RuntimeException('3X-UI ответил успешно, но клиент остался в inbound ' . $inboundId);
            }
        }
    }

    private function normalizeGlobalClientPayload(array $client): array
    {
        if (!array_key_exists('allowedIPs', $client)) {
            return $client;
        }

        $allowedIPs = $client['allowedIPs'];
        if (is_string($allowedIPs)) {
            $allowedIPs = trim($allowedIPs);
            if ($allowedIPs === '') {
                $allowedIPs = [];
            } else {
                $decoded = json_decode($allowedIPs, true);
                $allowedIPs = is_array($decoded)
                    ? $decoded
                    : (preg_split('/[\r\n,]+/', $allowedIPs) ?: []);
            }
        }
        if (!is_array($allowedIPs)) {
            $allowedIPs = [];
        }

        $normalized = [];
        foreach ($allowedIPs as $allowedIP) {
            if (!is_scalar($allowedIP)) {
                continue;
            }
            $allowedIP = trim((string) $allowedIP);
            if ($allowedIP !== '' && !in_array($allowedIP, $normalized, true)) {
                $normalized[] = $allowedIP;
            }
        }
        $client['allowedIPs'] = $normalized;
        return $client;
    }

    private static function enabledValue(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (int) $value !== 0;
        }
        return !in_array(strtolower(trim((string) $value)), ['', '0', 'false', 'off', 'no'], true);
    }

    public function test(): array
    {
        $response = $this->request('GET', '/panel/api/server/status');
        $this->assertSuccess($response, 'проверка узла');
        return (array) ($response['json']['obj'] ?? $response['json']);
    }

    /** @return list<array{inbound_id:int,source_name:string,protocol:string,port:int,is_available:int}> */
    public function listInbounds(): array
    {
        $response = $this->request('GET', '/panel/api/inbounds/list');
        $this->assertSuccess($response, 'получение списка серверов');
        $items = $response['json']['obj'] ?? [];
        if (is_array($items) && isset($items['inbounds']) && is_array($items['inbounds'])) {
            $items = $items['inbounds'];
        }
        if (!is_array($items)) {
            throw new RuntimeException('3X-UI вернул некорректный список inbound');
        }

        $inbounds = [];
        foreach ($items as $item) {
            if (!is_array($item) || (int) ($item['id'] ?? 0) < 1) {
                continue;
            }
            $id = (int) $item['id'];
            $protocol = strtolower(trim((string) ($item['protocol'] ?? 'unknown')));
            $sourceName = trim((string) ($item['remark'] ?? $item['tag'] ?? ''));
            $inbounds[] = [
                'inbound_id' => $id,
                'source_name' => $sourceName !== '' ? $sourceName : strtoupper($protocol) . ' #' . $id,
                'protocol' => $protocol,
                'port' => max(0, (int) ($item['port'] ?? 0)),
                'is_available' => !array_key_exists('enable', $item) || (bool) $item['enable'] ? 1 : 0,
            ];
        }
        return $inbounds;
    }

    /**
     * Получает серверную активность клиентов пакетно. В отличие от HWID на
     * subscription endpoint эти данные появляются и при использовании сырого
     * VLESS/VMess/Trojan-ключа.
     *
     * @param list<string> $emails
     * @return array<string,array{available:bool,is_online:bool,last_online_at:?string,upload_bytes:int,download_bytes:int,ips:list<array{ip:string,timestamp:?int}>,ip_limit_usable:?bool,warning:string}>
     */
    public function activitySnapshot(array $emails): array
    {
        $emails = array_values(array_unique(array_filter(array_map('trim', $emails), static fn (string $email): bool => $email !== '')));
        $lookup = [];
        $snapshot = [];
        foreach ($emails as $email) {
            $lookup[mb_strtolower($email)] = $email;
            $snapshot[$email] = [
                'available' => false,
                'is_online' => false,
                'last_online_at' => null,
                'upload_bytes' => 0,
                'download_bytes' => 0,
                'ips' => [],
                'ip_limit_usable' => null,
                'warning' => '',
            ];
        }
        if ($snapshot === []) {
            return [];
        }

        $list = $this->request('GET', '/panel/api/clients/list', null, false);
        $legacyList = false;
        if ($this->isSuccess($list)) {
            $clientRows = self::clientRows($list['json']['obj'] ?? $list['json']);
        } else {
            $list = $this->request('GET', '/panel/api/inbounds/list', null, false);
            if (!$this->isSuccess($list)) {
                throw new RuntimeException('Установленная версия 3X-UI не вернула список клиентов для контроля подключений');
            }
            $clientRows = self::legacyClientRows($list['json']['obj'] ?? $list['json']);
            $legacyList = true;
        }
        foreach ($clientRows as $row) {
            $client = is_array($row['client'] ?? null) ? $row['client'] : $row;
            $email = trim((string) ($client['email'] ?? $row['email'] ?? ''));
            $target = $lookup[mb_strtolower($email)] ?? null;
            if ($target === null) {
                continue;
            }
            $traffic = is_array($row['traffic'] ?? null)
                ? $row['traffic']
                : (is_array($client['traffic'] ?? null) ? $client['traffic'] : []);
            $snapshot[$target]['available'] = true;
            $upload = self::nonNegativeInt($traffic['up'] ?? $row['up'] ?? $client['up'] ?? 0);
            $download = self::nonNegativeInt($traffic['down'] ?? $row['down'] ?? $client['down'] ?? 0);
            $snapshot[$target]['upload_bytes'] = $legacyList ? $snapshot[$target]['upload_bytes'] + $upload : $upload;
            $snapshot[$target]['download_bytes'] = $legacyList ? $snapshot[$target]['download_bytes'] + $download : $download;
            $lastOnline = self::timestamp($traffic['lastOnline'] ?? $row['lastOnline'] ?? $client['lastOnline'] ?? null);
            if ($lastOnline !== null) {
                $snapshot[$target]['last_online_at'] = date('Y-m-d H:i:s', $lastOnline);
            }
            $snapshot[$target]['is_online'] = (bool) ($row['online'] ?? $client['online'] ?? false);
        }

        $warnings = [];
        $fail2ban = $this->request('GET', '/panel/api/server/fail2banStatus', null, false);
        $ipLimitUsable = null;
        if ($this->isSuccess($fail2ban)) {
            $status = $fail2ban['json']['obj'] ?? [];
            if (is_array($status)) {
                $ipLimitUsable = array_key_exists('usable', $status)
                    ? (bool) $status['usable']
                    : ((bool) ($status['enabled'] ?? false) && (bool) ($status['installed'] ?? false));
            }
            if ($ipLimitUsable === false) {
                $warnings[] = 'ограничитель IP в 3X-UI не настроен';
            }
        } else {
            $warnings[] = 'статус ограничителя IP недоступен';
        }
        $online = $this->request('POST', '/panel/api/clients/onlines', null, false);
        if (!$this->isSuccess($online)) {
            $online = $this->request('POST', '/panel/api/inbounds/onlines', null, false);
        }
        if ($this->isSuccess($online)) {
            foreach (self::emailsIn($online['json']['obj'] ?? $online['json'], $lookup) as $email) {
                $snapshot[$email]['is_online'] = true;
                $snapshot[$email]['available'] = true;
            }
        } else {
            $warnings[] = 'online-статус недоступен';
        }

        $lastOnline = $this->request('POST', '/panel/api/clients/lastOnline', null, false);
        if (!$this->isSuccess($lastOnline)) {
            $lastOnline = $this->request('POST', '/panel/api/inbounds/lastOnline', null, false);
        }
        if ($this->isSuccess($lastOnline)) {
            foreach (self::emailValues($lastOnline['json']['obj'] ?? $lastOnline['json'], $lookup) as $email => $values) {
                $timestamps = array_values(array_filter(array_map(self::timestamp(...), $values), static fn (?int $value): bool => $value !== null));
                if ($timestamps !== []) {
                    $snapshot[$email]['last_online_at'] = date('Y-m-d H:i:s', max($timestamps));
                    $snapshot[$email]['available'] = true;
                }
            }
        } else {
            $warnings[] = 'время последнего подключения недоступно';
        }

        $ips = $this->request('POST', '/panel/api/clients/clientIpsByGuid', null, false);
        if ($this->isSuccess($ips)) {
            foreach (self::emailValues($ips['json']['obj'] ?? $ips['json'], $lookup) as $email => $values) {
                $entries = [];
                foreach ($values as $value) {
                    foreach (self::ipEntries($value) as $entry) {
                        $previous = $entries[$entry['ip']] ?? null;
                        if ($previous === null || (int) ($entry['timestamp'] ?? 0) > (int) ($previous['timestamp'] ?? 0)) {
                            $entries[$entry['ip']] = $entry;
                        }
                    }
                }
                $snapshot[$email]['ips'] = array_values($entries);
                $snapshot[$email]['available'] = true;
            }
        } else {
            $legacyIpsAvailable = false;
            foreach ($emails as $email) {
                $legacyIps = $this->request('POST', '/panel/api/inbounds/clientIps/' . rawurlencode($email), null, false);
                if (!$this->isSuccess($legacyIps)) {
                    continue;
                }
                $entries = self::ipEntries($legacyIps['json']['obj'] ?? $legacyIps['json']);
                $snapshot[$email]['ips'] = $entries;
                $snapshot[$email]['available'] = true;
                $legacyIpsAvailable = true;
            }
            if (!$legacyIpsAvailable) {
                $warnings[] = 'IP-активность недоступна';
            }
        }

        $warning = implode('; ', $warnings);
        foreach ($snapshot as &$row) {
            $row['ip_limit_usable'] = $ipLimitUsable;
            $row['warning'] = $warning;
        }
        unset($row);
        return $snapshot;
    }

    /** @return list<array<string,mixed>> */
    private static function clientRows(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        foreach (['items', 'clients', 'data'] as $key) {
            if (is_array($value[$key] ?? null)) {
                return self::clientRows($value[$key]);
            }
        }
        $rows = [];
        foreach ($value as $item) {
            if (!is_array($item)) {
                continue;
            }
            $client = is_array($item['client'] ?? null) ? $item['client'] : $item;
            if (trim((string) ($client['email'] ?? '')) !== '') {
                $rows[] = $item;
            }
        }
        return $rows;
    }

    /** @return list<array<string,mixed>> */
    private static function legacyClientRows(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        if (is_array($value['inbounds'] ?? null)) {
            $value = $value['inbounds'];
        }
        $rows = [];
        foreach ($value as $inbound) {
            if (!is_array($inbound)) {
                continue;
            }
            $settings = $inbound['settings'] ?? [];
            if (is_string($settings)) {
                $settings = json_decode($settings, true);
            }
            $clients = [];
            foreach ((array) (is_array($settings) ? ($settings['clients'] ?? []) : []) as $client) {
                if (is_array($client) && trim((string) ($client['email'] ?? '')) !== '') {
                    $clients[(string) $client['email']] = $client;
                }
            }
            $seen = [];
            foreach ((array) ($inbound['clientStats'] ?? []) as $traffic) {
                if (!is_array($traffic)) {
                    continue;
                }
                $email = trim((string) ($traffic['email'] ?? ''));
                if ($email === '') {
                    continue;
                }
                $rows[] = ['client' => $clients[$email] ?? ['email' => $email], 'traffic' => $traffic];
                $seen[$email] = true;
            }
            foreach ($clients as $email => $client) {
                if (!isset($seen[$email])) {
                    $rows[] = ['client' => $client, 'traffic' => []];
                }
            }
        }
        return $rows;
    }

    /** @param array<string,string> $lookup @return list<string> */
    private static function emailsIn(mixed $value, array $lookup): array
    {
        $found = [];
        $walk = static function (mixed $item) use (&$walk, &$found, $lookup): void {
            if (is_string($item)) {
                $email = $lookup[mb_strtolower(trim($item))] ?? null;
                if ($email !== null) {
                    $found[$email] = true;
                }
                return;
            }
            if (!is_array($item)) {
                return;
            }
            foreach ($item as $key => $child) {
                if (is_string($key)) {
                    $email = $lookup[mb_strtolower(trim($key))] ?? null;
                    if ($email !== null && (bool) $child) {
                        $found[$email] = true;
                    }
                }
                $walk($child);
            }
        };
        $walk($value);
        return array_keys($found);
    }

    /** @param array<string,string> $lookup @return array<string,list<mixed>> */
    private static function emailValues(mixed $value, array $lookup): array
    {
        $found = [];
        $walk = static function (mixed $item) use (&$walk, &$found, $lookup): void {
            if (!is_array($item)) {
                return;
            }
            $embedded = trim((string) ($item['email'] ?? ''));
            if ($embedded !== '') {
                $email = $lookup[mb_strtolower($embedded)] ?? null;
                if ($email !== null) {
                    $found[$email][] = $item;
                }
            }
            foreach ($item as $key => $child) {
                $email = is_string($key) ? ($lookup[mb_strtolower(trim($key))] ?? null) : null;
                if ($email !== null) {
                    $found[$email][] = $child;
                    continue;
                }
                $walk($child);
            }
        };
        $walk($value);
        return $found;
    }

    /** @return list<array{ip:string,timestamp:?int}> */
    private static function ipEntries(mixed $value): array
    {
        $entries = [];
        $walk = static function (mixed $item) use (&$walk, &$entries): void {
            if (is_array($item)) {
                $direct = trim((string) ($item['ip'] ?? $item['ipAddress'] ?? ''));
                if ($direct !== '' && filter_var($direct, FILTER_VALIDATE_IP)) {
                    $entries[] = ['ip' => $direct, 'timestamp' => self::timestamp($item['timestamp'] ?? $item['time'] ?? $item['lastSeen'] ?? null)];
                }
                foreach ($item as $key => $child) {
                    if (is_string($key) && filter_var($key, FILTER_VALIDATE_IP)) {
                        $entries[] = ['ip' => $key, 'timestamp' => self::timestamp($child)];
                        continue;
                    }
                    $walk($child);
                }
                return;
            }
            if (!is_string($item)) {
                return;
            }
            $timestamp = preg_match('/\((\d{9,13})\)/', $item, $match) === 1 ? self::timestamp($match[1]) : null;
            preg_match_all('/(?:\d{1,3}(?:\.\d{1,3}){3}|[0-9a-fA-F]*:[0-9a-fA-F:]+)/', $item, $matches);
            foreach ((array) ($matches[0] ?? []) as $candidate) {
                $candidate = trim((string) $candidate, '[]');
                if (filter_var($candidate, FILTER_VALIDATE_IP)) {
                    $entries[] = ['ip' => $candidate, 'timestamp' => $timestamp];
                }
            }
        };
        $walk($value);
        return $entries;
    }

    private static function timestamp(mixed $value): ?int
    {
        if (is_array($value)) {
            foreach (['timestamp', 'time', 'lastOnline', 'lastSeen'] as $key) {
                if (array_key_exists($key, $value)) {
                    return self::timestamp($value[$key]);
                }
            }
            return null;
        }
        if (is_numeric($value)) {
            $timestamp = (int) $value;
            if ($timestamp > 20000000000) {
                $timestamp = (int) floor($timestamp / 1000);
            }
            return $timestamp > 0 ? $timestamp : null;
        }
        $parsed = is_string($value) ? strtotime($value) : false;
        return $parsed !== false && $parsed > 0 ? $parsed : null;
    }

    private static function nonNegativeInt(mixed $value): int
    {
        if (!is_numeric($value)) {
            return 0;
        }
        return max(0, (int) $value);
    }

    public function subscriptionUrl(string $subId, string $email): ?string
    {
        $template = trim((string) ($this->node['subscription_url_template'] ?? ''));
        if ($template === '') {
            return null;
        }
        return strtr($template, [
            '{subId}' => rawurlencode($subId),
            '{email}' => rawurlencode($email),
        ]);
    }

    /**
     * Returns the same ready-to-use links that 3X-UI copies from the Clients
     * page. This authenticated API does not depend on the public Subscription
     * server and therefore remains usable when /sub/{subId} is disabled.
     *
     * @return list<string>
     */
    public function clientLinks(string $email, ?string $subId = null): array
    {
        $paths = ['/panel/api/clients/links/' . rawurlencode($email)];
        $subId = trim((string) $subId);
        if ($subId !== '') {
            $paths[] = '/panel/api/clients/subLinks/' . rawurlencode($subId);
        }

        foreach ($paths as $path) {
            $response = $this->request('GET', $path, null, false);
            if (!$this->isSuccess($response)) {
                continue;
            }
            $links = self::extractClientLinks($response['json']['obj'] ?? $response['json']);
            if ($links !== []) {
                return $links;
            }
        }
        return [];
    }

    /** @return list<string> */
    public function subscriptionUrls(string $subId, string $email): array
    {
        $urls = [];
        $configured = $this->subscriptionUrl($subId, $email);
        if ($configured !== null) {
            $urls[] = $configured;
        }
        try {
            $discovered = $this->discoverSubscriptionUrl($subId);
            if ($discovered !== null && !in_array($discovered, $urls, true)) {
                $urls[] = $discovered;
            }
        } catch (Throwable) {
            // Older 3X-UI versions may not expose their subscription settings.
            // In that case the manually configured template remains available.
        }
        return $urls;
    }

    public function fetchPublicSubscription(string $url): string
    {
        $response = $this->send('GET', $url, [
            'User-Agent' => ReleaseIdentity::current()->userAgent(),
            'Accept' => 'text/plain, */*',
        ], null, (bool) $this->node['verify_tls'], null, 20, false);
        if ($response['status'] < 200 || $response['status'] >= 300 || trim($response['body']) === '') {
            $hint = (int) $response['status'] === 404
                ? '. Проверьте, что в 3X-UI включён Subscription server и указаны его порт и путь, а не URL панели'
                : '';
            throw new RuntimeException('3X-UI не вернул подписку: HTTP ' . $response['status'] . $hint);
        }
        return $response['body'];
    }

    private function discoverSubscriptionUrl(string $subId): ?string
    {
        $response = $this->request('POST', '/panel/api/setting/all', [], false);
        if (!$this->isSuccess($response)) {
            return null;
        }
        $settings = $response['json']['obj'] ?? null;
        if (!is_array($settings) || (array_key_exists('subEnable', $settings) && !$settings['subEnable'])) {
            return null;
        }
        $subUri = rtrim(trim((string) ($settings['subURI'] ?? '')), '/');
        if ($subUri !== '' && filter_var($subUri, FILTER_VALIDATE_URL)) {
            return $subUri . '/' . rawurlencode($subId);
        }

        $domain = trim((string) ($settings['subDomain'] ?? $settings['webDomain'] ?? ''));
        $scheme = trim((string) ($settings['subCertFile'] ?? '')) !== '' && trim((string) ($settings['subKeyFile'] ?? '')) !== ''
            ? 'https'
            : 'http';
        $domainPort = null;
        if (str_contains($domain, '://')) {
            $parsed = parse_url($domain);
            if (is_array($parsed)) {
                $scheme = in_array((string) ($parsed['scheme'] ?? ''), ['http', 'https'], true) ? (string) $parsed['scheme'] : $scheme;
                $domainPort = isset($parsed['port']) ? (int) $parsed['port'] : null;
                $domain = (string) ($parsed['host'] ?? '');
            }
        } elseif (preg_match('/^(.+):(\d+)$/', $domain, $match) === 1 && !str_contains($match[1], ':')) {
            $domain = $match[1];
            $domainPort = (int) $match[2];
        }
        $domain = trim($domain, " \t\n\r\0\x0B/[]");
        if ($domain === '') {
            $domain = (string) (parse_url((string) ($this->node['base_url'] ?? ''), PHP_URL_HOST) ?: '');
        }
        if ($domain === '') {
            return null;
        }
        $port = $domainPort ?? (int) ($settings['subPort'] ?? 0);
        $host = str_contains($domain, ':') ? '[' . $domain . ']' : $domain;
        if ($port > 0 && !(($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80))) {
            $host .= ':' . $port;
        }
        $subPathValue = trim((string) ($settings['subPath'] ?? ''), '/');
        $subPath = '/' . ($subPathValue !== '' ? $subPathValue : 'sub') . '/';
        return $scheme . '://' . $host . $subPath . rawurlencode($subId);
    }

    /** @return array{status:int,headers:array,body:string,json:mixed} */
    private function request(string $method, string $path, ?array $body = null, bool $throwAuth = true): array
    {
        $headers = ['X-Requested-With' => 'XMLHttpRequest'];
        $apiMode = (string) ($this->node['api_mode'] ?? 'auto');
        $token = trim((string) (Crypto::decrypt($this->node['api_token_encrypted'] ?? null) ?? ''));
        $token = (string) preg_replace('/^Bearer\s+/i', '', $token);
        $usesSession = $apiMode === 'login' || $token === '';
        if (!$usesSession) {
            $headers['Authorization'] = 'Bearer ' . $token;
        } else {
            $this->ensureLogin();
            if ($this->cookie !== null) {
                $headers['Cookie'] = $this->cookie;
            }
            if (!in_array(strtoupper($method), ['GET', 'HEAD', 'OPTIONS'], true) && $this->csrfToken !== null) {
                $headers['X-CSRF-Token'] = $this->csrfToken;
            }
        }
        $response = $this->send(
            $method,
            rtrim((string) $this->node['base_url'], '/') . '/' . ltrim($path, '/'),
            $headers,
            $body,
            (bool) $this->node['verify_tls'],
            null,
            20,
            true,
        );
        if ($throwAuth && in_array($response['status'], [401, 403, 419], true)) {
            if ($usesSession && strtoupper($method) !== 'GET' && $this->csrfToken === null) {
                throw new RuntimeException('3X-UI отклонил запись: login/session не вернул CSRF token. Используйте Bearer API token или обновите 3X-UI');
            }
            throw new RuntimeException('3X-UI отклонил авторизацию на узле «' . $this->node['name'] . '»');
        }
        return $response;
    }

    private function ensureLogin(): void
    {
        if ($this->cookie !== null) {
            return;
        }
        $username = Crypto::decrypt($this->node['username_encrypted'] ?? null);
        $password = Crypto::decrypt($this->node['password_encrypted'] ?? null);
        if ($username === null || $password === null) {
            throw new RuntimeException('Для узла не задан API token или логин/пароль');
        }
        $response = $this->send(
            'POST',
            rtrim((string) $this->node['base_url'], '/') . '/login',
            [],
            ['username' => $username, 'password' => $password],
            (bool) $this->node['verify_tls'],
            null,
            20,
            true,
        );
        if ($response['status'] !== 200 || (is_array($response['json']) && ($response['json']['success'] ?? false) !== true)) {
            throw new RuntimeException('Не удалось войти в 3X-UI на узле «' . $this->node['name'] . '»');
        }
        $setCookie = (string) ($response['headers']['set-cookie'] ?? '');
        $this->cookie = trim(explode(';', $setCookie)[0] ?? '');
        if ($this->cookie === '') {
            throw new RuntimeException('3X-UI не вернул cookie авторизации');
        }
        $csrf = $this->send(
            'GET',
            rtrim((string) $this->node['base_url'], '/') . '/csrf-token',
            ['Cookie' => $this->cookie, 'X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'],
            null,
            (bool) $this->node['verify_tls'],
            null,
            20,
            true,
        );
        $csrfValue = is_array($csrf['json']) ? ($csrf['json']['obj'] ?? $csrf['json']['token'] ?? null) : null;
        if ($csrf['status'] >= 200 && $csrf['status'] < 300 && is_string($csrfValue) && trim($csrfValue) !== '') {
            $this->csrfToken = trim($csrfValue);
        }
    }

    private function getGlobalClient(string $email): ?array
    {
        $response = $this->request('GET', '/panel/api/clients/get/' . rawurlencode($email), null, false);
        $object = $response['json']['obj'] ?? null;
        return $this->isSuccess($response) && is_array($object) && is_array($object['client'] ?? null) ? $object : null;
    }

    /** @return list<string> */
    private static function extractClientLinks(mixed $value): array
    {
        $links = [];
        $walk = static function (mixed $item) use (&$walk, &$links): void {
            if (is_array($item)) {
                foreach ($item as $child) {
                    $walk($child);
                }
                return;
            }
            if (!is_string($item)) {
                return;
            }
            foreach (preg_split('/\R+/', trim($item)) ?: [] as $candidate) {
                $candidate = trim($candidate);
                if (preg_match('#^(vless|vmess|trojan|ss|hysteria2?|tuic|wireguard)://#i', $candidate) === 1) {
                    $links[] = $candidate;
                }
            }
        };
        $walk($value);
        return array_values(array_unique($links));
    }

    private function assertGlobalAttachments(?array $client, array $expectedInboundIds): void
    {
        if ($client === null) {
            throw new RuntimeException('3X-UI ответил успешно, но клиент не появился в разделе «Клиенты»');
        }
        $actual = array_values(array_unique(array_map('intval', (array) ($client['inboundIds'] ?? []))));
        sort($actual);
        $expected = array_values(array_unique(array_map('intval', $expectedInboundIds)));
        sort($expected);
        if ($actual !== $expected) {
            throw new RuntimeException('Клиент создан, но привязка к inbound не совпала: ожидались ' . implode(', ', $expected) . '; получены ' . implode(', ', $actual));
        }
    }

    private function findLegacyClient(int $inboundId, string $email): ?array
    {
        $response = $this->request('GET', '/panel/api/inbounds/get/' . $inboundId, null, false);
        if (!$this->isSuccess($response) || !is_array($response['json']['obj'] ?? null)) {
            return null;
        }
        $settings = $response['json']['obj']['settings'] ?? [];
        if (is_string($settings)) {
            $settings = json_decode($settings, true);
        }
        if (!is_array($settings)) {
            return null;
        }
        foreach ((array) ($settings['clients'] ?? []) as $candidate) {
            if (is_array($candidate) && (string) ($candidate['email'] ?? '') === $email) {
                return $candidate;
            }
        }
        return null;
    }

    /** @return array{status:int,headers:array,body:string,json:mixed} */
    private function send(
        string $method,
        string $url,
        array $headers = [],
        array|string|null $body = null,
        bool $verifyTls = true,
        ?string $basicAuth = null,
        int $timeout = 20,
        bool $bindCredentials = false,
    ): array
    {
        $credentialAuthority = $bindCredentials ? $this->credentialAuthority() : null;
        return $this->http->requestSecure(
            $method,
            $url,
            $headers,
            $body,
            $basicAuth,
            new OutboundRequestOptions(
                verifyTls: $verifyTls,
                caFile: $this->caFile(),
                timeout: $timeout,
                maxResponseBytes: $bindCredentials ? 2097152 : 1048576,
                maxRedirects: $bindCredentials ? 0 : 3,
                credentialAuthority: $credentialAuthority,
            ),
        );
    }

    private function credentialAuthority(): string
    {
        if (($this->node['auth_state'] ?? NodeCredentialBinding::STATE_READY) !== NodeCredentialBinding::STATE_READY) {
            throw new RuntimeException('Узел требует повторной авторизации.');
        }
        $authority = trim((string) ($this->node['credential_authority'] ?? ''));
        return $authority !== '' ? $authority : (string) ($this->node['base_url'] ?? '');
    }

    private function caFile(): ?string
    {
        $name = trim((string) ($this->node['tls_ca_file'] ?? ''));
        if ($name === '') {
            return null;
        }
        if (basename($name) !== $name || preg_match('/^[A-Za-z0-9._-]+\.pem$/', $name) !== 1 || !defined('BASE_PATH')) {
            throw new RuntimeException('Некорректная настройка private CA узла.');
        }
        return BASE_PATH . '/resources/certs/private/' . $name;
    }

    private function isSuccess(array $response): bool
    {
        return $response['status'] >= 200
            && $response['status'] < 300
            && is_array($response['json'])
            && (($response['json']['success'] ?? $response['json']['ok'] ?? false) === true);
    }

    private function assertSuccess(array $response, string $action): void
    {
        if ($this->isSuccess($response)) {
            return;
        }
        $message = is_array($response['json'])
            ? (string) ($response['json']['msg'] ?? $response['json']['message'] ?? '')
            : mb_substr((string) $response['body'], 0, 500);
        throw new RuntimeException(sprintf('Ошибка 3X-UI (%s): HTTP %d %s', $action, $response['status'], $message));
    }
}
