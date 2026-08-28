<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Vpn;

use PDO;
use Throwable;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Core\Logger;

final class InboundSyncService
{
    /** @return list<array{inbound_id:int,source_name:string,protocol:string,port:int,is_available:int}> */
    public function sync(array $node): array
    {
        try {
            $inbounds = (new ThreeXUiClient($node))->listInbounds();
            $this->persist((int) $node['id'], $inbounds);
            $this->markSuccess((int) $node['id'], count($inbounds));
            return $inbounds;
        } catch (Throwable $exception) {
            $this->markError((int) $node['id'], $exception->getMessage());
            throw $exception;
        }
    }

    /** @return array{status:array,inbounds:list<array{inbound_id:int,source_name:string,protocol:string,port:int,is_available:int}>} */
    public function testAndSync(array $node): array
    {
        try {
            $client = new ThreeXUiClient($node);
            $status = $client->test();
            $inbounds = $client->listInbounds();
            $this->persist((int) $node['id'], $inbounds);
            $this->markSuccess((int) $node['id'], count($inbounds));
            return ['status' => $status, 'inbounds' => $inbounds];
        } catch (Throwable $exception) {
            $this->markError((int) $node['id'], $exception->getMessage());
            throw $exception;
        }
    }

    /** @return array{synced:int,failed:int,servers:int} */
    public function syncActiveDue(int $intervalSeconds = 600): array
    {
        $nodes = Database::connection()->query('SELECT * FROM vpn_nodes WHERE is_active=1 ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $threshold = time() - max(60, $intervalSeconds);
        $result = ['synced' => 0, 'failed' => 0, 'servers' => 0];
        foreach ($nodes as $node) {
            $lastChecked = strtotime((string) ($node['last_checked_at'] ?? '')) ?: 0;
            if ($lastChecked >= $threshold) {
                continue;
            }
            try {
                $inbounds = $this->sync($node);
                $result['synced']++;
                $result['servers'] += count($inbounds);
            } catch (Throwable $exception) {
                $result['failed']++;
                Logger::error('3X-UI automatic inbound sync failed', [
                    'node_id' => (int) $node['id'],
                    'error' => $exception->getMessage(),
                ]);
            }
        }
        return $result;
    }

    /** @param list<array{inbound_id:int,source_name:string,protocol:string,port:int,is_available:int}> $inbounds */
    private function persist(int $nodeId, array $inbounds): void
    {
        Database::transaction(static function (PDO $pdo) use ($nodeId, $inbounds): void {
            $now = Database::now();
            $pdo->prepare('UPDATE vpn_inbounds SET is_available=0,updated_at=? WHERE node_id=?')
                ->execute([$now, $nodeId]);
            $sql = Database::isSqlite()
                ? 'INSERT INTO vpn_inbounds (node_id,inbound_id,source_name,protocol,port,is_available,last_seen_at,updated_at)
                   VALUES (?,?,?,?,?,?,?,?)
                   ON CONFLICT(node_id,inbound_id) DO UPDATE SET source_name=excluded.source_name,protocol=excluded.protocol,port=excluded.port,is_available=excluded.is_available,last_seen_at=excluded.last_seen_at,updated_at=excluded.updated_at'
                : 'INSERT INTO vpn_inbounds (node_id,inbound_id,source_name,protocol,port,is_available,last_seen_at,updated_at)
                   VALUES (?,?,?,?,?,?,?,?)
                   ON DUPLICATE KEY UPDATE source_name=VALUES(source_name),protocol=VALUES(protocol),port=VALUES(port),is_available=VALUES(is_available),last_seen_at=VALUES(last_seen_at),updated_at=VALUES(updated_at)';
            $upsert = $pdo->prepare($sql);
            foreach ($inbounds as $inbound) {
                $upsert->execute([
                    $nodeId,
                    (int) $inbound['inbound_id'],
                    (string) $inbound['source_name'],
                    (string) $inbound['protocol'],
                    (int) $inbound['port'],
                    (int) $inbound['is_available'],
                    $now,
                    $now,
                ]);
            }
        });
        $this->clearSubscriptionCache($nodeId);
    }

    private function markSuccess(int $nodeId, int $count): void
    {
        Database::connection()->prepare('UPDATE vpn_nodes SET last_check_status="ok",last_check_message=?,last_checked_at=? WHERE id=?')
            ->execute(['Автоматически загружено серверов: ' . $count, Database::now(), $nodeId]);
    }

    private function markError(int $nodeId, string $message): void
    {
        Database::connection()->prepare('UPDATE vpn_nodes SET last_check_status="error",last_check_message=?,last_checked_at=? WHERE id=?')
            ->execute([$message, Database::now(), $nodeId]);
    }

    private function clearSubscriptionCache(int $nodeId): void
    {
        $stmt = Database::connection()->prepare('SELECT DISTINCT subscription_id FROM vpn_accesses WHERE node_id=?');
        $stmt->execute([$nodeId]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $subscriptionId) {
            @unlink(BASE_PATH . '/storage/cache/subscription-' . (int) $subscriptionId . '.txt');
        }
    }
}
