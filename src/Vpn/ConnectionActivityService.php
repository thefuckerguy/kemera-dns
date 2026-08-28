<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Vpn;

use Closure;
use PDO;
use Throwable;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Core\Logger;
use Vpn\Cabinet\Product\ProductEventService;
use Vpn\Cabinet\Product\ProductEventTaxonomy;

final class ConnectionActivityService
{
    private readonly Closure $clientFactory;

    public function __construct(
        ?callable $clientFactory = null,
        private readonly ProductEventService $productEvents = new ProductEventService(),
    )
    {
        $this->clientFactory = $clientFactory !== null
            ? Closure::fromCallable($clientFactory)
            : static fn (array $node): ThreeXUiClient => new ThreeXUiClient($node);
    }

    /** @return array{nodes:int,accesses:int,failed:int,risks:int} */
    public function syncActive(?int $userId = null): array
    {
        $sql =
            'SELECT a.id access_id,a.subscription_id,a.client_email,s.device_limit,n.*
             FROM vpn_accesses a
             JOIN subscriptions s ON s.id=a.subscription_id
             JOIN vpn_nodes n ON n.id=a.node_id
             WHERE a.status="active" AND s.status="active" AND s.expires_at>? AND n.is_active=1
            ' . ($userId !== null ? ' AND s.user_id=?' : '') . '
             ORDER BY n.id,a.id';
        $stmt = Database::connection()->prepare($sql);
        $params = [Database::now()];
        if ($userId !== null) {
            $params[] = $userId;
        }
        $stmt->execute($params);
        $byNode = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $access) {
            $byNode[(int) $access['id']][] = $access;
        }

        $result = ['nodes' => 0, 'accesses' => 0, 'failed' => 0, 'risks' => 0];
        foreach ($byNode as $accesses) {
            $node = $accesses[0];
            $result['nodes']++;
            try {
                /** @var ThreeXUiClient $client */
                $client = ($this->clientFactory)($node);
                $snapshot = $client->activitySnapshot(array_values(array_unique(array_column($accesses, 'client_email'))));
                foreach ($accesses as $access) {
                    $activity = $snapshot[(string) $access['client_email']] ?? [
                        'available' => false,
                        'is_online' => false,
                        'last_online_at' => null,
                        'upload_bytes' => 0,
                        'download_bytes' => 0,
                        'ips' => [],
                        'ip_limit_usable' => null,
                        'warning' => '',
                    ];
                    $risk = $this->risk(count((array) $activity['ips']), (int) $access['device_limit']);
                    if (($activity['ip_limit_usable'] ?? null) === false && $risk['level'] === 'none') {
                        $risk = ['level' => 'warning', 'reason' => '3X-UI сообщает, что серверный ограничитель IP не настроен.'];
                    }
                    $error = !(bool) $activity['available']
                        ? '3X-UI не вернул клиента в серверной статистике'
                        : trim((string) ($activity['warning'] ?? ''));
                    $this->persist($access, $activity, $risk, $error);
                    $signal = $this->connectionSignal($activity);
                    if ($signal !== null) {
                        $this->productEvents->recordForSubscriptionSafely(
                            ProductEventTaxonomy::FIRST_CONNECTION,
                            (int) $access['subscription_id'],
                            'connection_sync',
                            ['signal' => $signal],
                            trim((string) ($activity['last_online_at'] ?? '')) ?: Database::now(),
                        );
                    }
                    $result['accesses']++;
                    if ($risk['level'] !== 'none') {
                        $result['risks']++;
                    }
                }
            } catch (Throwable $exception) {
                $result['failed']++;
                foreach ($accesses as $access) {
                    $this->persistError($access, $exception->getMessage());
                }
                Logger::error('3X-UI connection activity sync failed', [
                    'node_id' => (int) $node['id'],
                    'error' => $exception->getMessage(),
                ]);
            }
        }
        if ($userId === null) {
            Database::connection()->prepare(
                'UPDATE vpn_connection_ips SET is_active=0
                 WHERE access_id NOT IN (
                    SELECT a.id FROM vpn_accesses a JOIN subscriptions s ON s.id=a.subscription_id
                    WHERE a.status="active" AND s.status="active" AND s.expires_at>?
                 )'
            )->execute([Database::now()]);
            Database::connection()->prepare('DELETE FROM vpn_connection_ips WHERE is_active=0 AND last_seen_at<?')
                ->execute([Database::after('-30 days')]);
        }
        return $result;
    }

    /**
     * @return array{available:bool,is_online:bool,last_online_at:?string,upload_bytes:int,download_bytes:int,active_ip_count:int,recent_ip_count:int,ip_limit_usable:?bool,risk_level:string,risk_reason:string,synced_at:?string,nodes:list<array<string,mixed>>,ips:list<string>}
     */
    public function summary(int $subscriptionId, bool $maskIps = true): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT a.*,n.name node_name,s.device_limit
             FROM vpn_connection_activity a
             JOIN vpn_nodes n ON n.id=a.node_id
             JOIN subscriptions s ON s.id=a.subscription_id
             WHERE a.subscription_id=? ORDER BY n.name,a.access_id'
        );
        $stmt->execute([$subscriptionId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $empty = [
            'available' => false,
            'is_online' => false,
            'last_online_at' => null,
            'upload_bytes' => 0,
            'download_bytes' => 0,
            'active_ip_count' => 0,
            'recent_ip_count' => 0,
            'ip_limit_usable' => null,
            'risk_level' => 'none',
            'risk_reason' => '',
            'synced_at' => null,
            'nodes' => [],
            'ips' => [],
        ];
        if ($rows === []) {
            return $empty;
        }

        $accessIds = array_values(array_unique(array_map('intval', array_column($rows, 'access_id'))));
        $placeholders = implode(',', array_fill(0, count($accessIds), '?'));
        $ipStmt = Database::connection()->prepare(
            'SELECT access_id,ip_address,first_seen_at,last_seen_at,is_active
             FROM vpn_connection_ips WHERE access_id IN (' . $placeholders . ') ORDER BY last_seen_at DESC'
        );
        $ipStmt->execute($accessIds);
        $ipsByAccess = [];
        $activeIps = [];
        $recentIps = [];
        $recentThreshold = strtotime('-24 hours');
        foreach ($ipStmt->fetchAll(PDO::FETCH_ASSOC) as $ip) {
            $address = trim((string) $ip['ip_address']);
            if ($address === '') {
                continue;
            }
            $ipsByAccess[(int) $ip['access_id']][] = $ip;
            if ((int) $ip['is_active'] === 1) {
                $activeIps[$address] = true;
            }
            if ((strtotime((string) $ip['last_seen_at']) ?: 0) >= $recentThreshold) {
                $recentIps[$address] = true;
            }
        }

        $summary = $empty;
        $riskWeight = ['none' => 0, 'warning' => 1, 'critical' => 2];
        foreach ($rows as $row) {
            $summary['available'] = $summary['available']
                || trim((string) ($row['last_error'] ?? '')) === ''
                || (int) $row['is_online'] === 1
                || trim((string) ($row['last_online_at'] ?? '')) !== ''
                || (int) $row['upload_bytes'] > 0
                || (int) $row['download_bytes'] > 0
                || (int) $row['active_ip_count'] > 0;
            $summary['is_online'] = $summary['is_online'] || (int) $row['is_online'] === 1;
            $summary['upload_bytes'] += max(0, (int) $row['upload_bytes']);
            $summary['download_bytes'] += max(0, (int) $row['download_bytes']);
            $summary['last_online_at'] = self::latest($summary['last_online_at'], (string) ($row['last_online_at'] ?? ''));
            $summary['synced_at'] = self::latest($summary['synced_at'], (string) ($row['synced_at'] ?? ''));
            if ($row['ip_limit_usable'] !== null) {
                $usable = (int) $row['ip_limit_usable'] === 1;
                $summary['ip_limit_usable'] = $summary['ip_limit_usable'] === null
                    ? $usable
                    : ($summary['ip_limit_usable'] && $usable);
            }
            $level = (string) ($row['risk_level'] ?? 'none');
            if (($riskWeight[$level] ?? 0) > ($riskWeight[$summary['risk_level']] ?? 0)) {
                $summary['risk_level'] = $level;
                $summary['risk_reason'] = trim((string) ($row['risk_reason'] ?? ''));
            }
            $nodeIps = [];
            foreach ($ipsByAccess[(int) $row['access_id']] ?? [] as $ip) {
                if ((int) $ip['is_active'] === 1) {
                    $nodeIps[] = $maskIps ? self::maskIp((string) $ip['ip_address']) : (string) $ip['ip_address'];
                }
            }
            $summary['nodes'][] = [
                'name' => (string) $row['node_name'],
                'is_online' => (int) $row['is_online'] === 1,
                'last_online_at' => $row['last_online_at'],
                'upload_bytes' => max(0, (int) $row['upload_bytes']),
                'download_bytes' => max(0, (int) $row['download_bytes']),
                'active_ip_count' => (int) $row['active_ip_count'],
                'ip_limit_usable' => $row['ip_limit_usable'] === null ? null : (int) $row['ip_limit_usable'] === 1,
                'ips' => array_values(array_unique($nodeIps)),
                'synced_at' => $row['synced_at'],
                'error' => trim((string) ($row['last_error'] ?? '')),
            ];
        }
        $summary['active_ip_count'] = count($activeIps);
        $summary['recent_ip_count'] = count($recentIps);
        $aggregateRisk = $this->risk($summary['active_ip_count'], (int) ($rows[0]['device_limit'] ?? 1));
        if (($riskWeight[$aggregateRisk['level']] ?? 0) > ($riskWeight[$summary['risk_level']] ?? 0)) {
            $summary['risk_level'] = $aggregateRisk['level'];
            $summary['risk_reason'] = $aggregateRisk['reason'];
        }
        $summary['ips'] = array_values(array_map(
            static fn (string $ip): string => $maskIps ? self::maskIp($ip) : $ip,
            array_keys($activeIps)
        ));
        return $summary;
    }

    /** @return array{level:string,reason:string} */
    private function risk(int $activeIpCount, int $deviceLimit): array
    {
        $deviceLimit = max(1, $deviceLimit);
        if ($activeIpCount > $deviceLimit) {
            return [
                'level' => 'critical',
                'reason' => 'Одновременно обнаружено IP: ' . $activeIpCount . ', разрешено тарифом: ' . $deviceLimit . '.',
            ];
        }
        return ['level' => 'none', 'reason' => ''];
    }

    /** @param array{level:string,reason:string} $risk */
    private function persist(array $access, array $activity, array $risk, string $error): void
    {
        Database::transaction(static function (PDO $pdo) use ($access, $activity, $risk, $error): void {
            $now = Database::now();
            $activitySql = Database::isSqlite()
                ? 'INSERT INTO vpn_connection_activity
                   (access_id,subscription_id,node_id,client_email,is_online,last_online_at,upload_bytes,download_bytes,active_ip_count,ip_limit_usable,risk_level,risk_reason,synced_at,last_error)
                   VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)
                   ON CONFLICT(access_id) DO UPDATE SET subscription_id=excluded.subscription_id,node_id=excluded.node_id,client_email=excluded.client_email,is_online=excluded.is_online,last_online_at=excluded.last_online_at,upload_bytes=excluded.upload_bytes,download_bytes=excluded.download_bytes,active_ip_count=excluded.active_ip_count,ip_limit_usable=excluded.ip_limit_usable,risk_level=excluded.risk_level,risk_reason=excluded.risk_reason,synced_at=excluded.synced_at,last_error=excluded.last_error'
                : 'INSERT INTO vpn_connection_activity
                   (access_id,subscription_id,node_id,client_email,is_online,last_online_at,upload_bytes,download_bytes,active_ip_count,ip_limit_usable,risk_level,risk_reason,synced_at,last_error)
                   VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)
                   ON DUPLICATE KEY UPDATE subscription_id=VALUES(subscription_id),node_id=VALUES(node_id),client_email=VALUES(client_email),is_online=VALUES(is_online),last_online_at=VALUES(last_online_at),upload_bytes=VALUES(upload_bytes),download_bytes=VALUES(download_bytes),active_ip_count=VALUES(active_ip_count),ip_limit_usable=VALUES(ip_limit_usable),risk_level=VALUES(risk_level),risk_reason=VALUES(risk_reason),synced_at=VALUES(synced_at),last_error=VALUES(last_error)';
            $pdo->prepare($activitySql)->execute([
                (int) $access['access_id'],
                (int) $access['subscription_id'],
                (int) $access['id'],
                (string) $access['client_email'],
                (bool) ($activity['is_online'] ?? false) ? 1 : 0,
                $activity['last_online_at'] ?: null,
                max(0, (int) ($activity['upload_bytes'] ?? 0)),
                max(0, (int) ($activity['download_bytes'] ?? 0)),
                count((array) ($activity['ips'] ?? [])),
                ($activity['ip_limit_usable'] ?? null) === null ? null : ((bool) $activity['ip_limit_usable'] ? 1 : 0),
                $risk['level'],
                $risk['reason'] !== '' ? $risk['reason'] : null,
                $now,
                $error !== '' ? mb_substr($error, 0, 5000) : null,
            ]);

            $pdo->prepare('UPDATE vpn_connection_ips SET is_active=0 WHERE access_id=?')->execute([(int) $access['access_id']]);
            $ipSql = Database::isSqlite()
                ? 'INSERT INTO vpn_connection_ips (access_id,ip_address,first_seen_at,last_seen_at,is_active) VALUES (?,?,?,?,1)
                   ON CONFLICT(access_id,ip_address) DO UPDATE SET last_seen_at=excluded.last_seen_at,is_active=1'
                : 'INSERT INTO vpn_connection_ips (access_id,ip_address,first_seen_at,last_seen_at,is_active) VALUES (?,?,?,?,1)
                   ON DUPLICATE KEY UPDATE last_seen_at=VALUES(last_seen_at),is_active=1';
            $ipStmt = $pdo->prepare($ipSql);
            foreach ((array) ($activity['ips'] ?? []) as $ip) {
                $address = trim((string) ($ip['ip'] ?? ''));
                if (!filter_var($address, FILTER_VALIDATE_IP)) {
                    continue;
                }
                $timestamp = isset($ip['timestamp']) && (int) $ip['timestamp'] > 0 ? (int) $ip['timestamp'] : time();
                $seenAt = date('Y-m-d H:i:s', $timestamp);
                $ipStmt->execute([(int) $access['access_id'], $address, $seenAt, $seenAt]);
            }
        });
    }

    private function persistError(array $access, string $message): void
    {
        $now = Database::now();
        $sql = Database::isSqlite()
            ? 'INSERT INTO vpn_connection_activity (access_id,subscription_id,node_id,client_email,synced_at,last_error)
               VALUES (?,?,?,?,?,?) ON CONFLICT(access_id) DO UPDATE SET is_online=0,active_ip_count=0,risk_level="none",risk_reason=NULL,synced_at=excluded.synced_at,last_error=excluded.last_error'
            : 'INSERT INTO vpn_connection_activity (access_id,subscription_id,node_id,client_email,synced_at,last_error)
               VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE is_online=0,active_ip_count=0,risk_level="none",risk_reason=NULL,synced_at=VALUES(synced_at),last_error=VALUES(last_error)';
        Database::connection()->prepare($sql)->execute([
            (int) $access['access_id'],
            (int) $access['subscription_id'],
            (int) $access['id'],
            (string) $access['client_email'],
            $now,
            mb_substr($message, 0, 5000),
        ]);
        Database::connection()->prepare('UPDATE vpn_connection_ips SET is_active=0 WHERE access_id=?')
            ->execute([(int) $access['access_id']]);
    }

    private function connectionSignal(array $activity): ?string
    {
        if ((bool) ($activity['is_online'] ?? false)) {
            return 'online';
        }
        if (trim((string) ($activity['last_online_at'] ?? '')) !== '') {
            return 'last_seen';
        }
        if ((int) ($activity['upload_bytes'] ?? 0) > 0 || (int) ($activity['download_bytes'] ?? 0) > 0) {
            return 'traffic';
        }
        return (array) ($activity['ips'] ?? []) !== [] ? 'address_seen' : null;
    }

    private static function latest(?string $current, string $candidate): ?string
    {
        $candidate = trim($candidate);
        if ($candidate === '') {
            return $current;
        }
        if ($current === null || (strtotime($candidate) ?: 0) > (strtotime($current) ?: 0)) {
            return $candidate;
        }
        return $current;
    }

    private static function maskIp(string $ip): string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $parts = explode('.', $ip);
            return $parts[0] . '.' . $parts[1] . '.×.×';
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $parts = array_values(array_filter(explode(':', $ip), static fn (string $part): bool => $part !== ''));
            return implode(':', array_slice($parts, 0, 2)) . ':…';
        }
        return 'скрыт';
    }
}
