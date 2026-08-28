<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Security;

use Closure;
use PDO;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Core\Id;

final class AdminSessionService
{
    public function __construct(
        private readonly ?PDO $pdo = null,
        private readonly ?Closure $clock = null,
    ) {
    }

    public function register(
        int $adminId,
        string $sessionId,
        ?int $createdAt = null,
        string $ipAddress = '',
        string $userAgent = '',
    ): string {
        if ($adminId < 1 || $sessionId === '') {
            throw new \InvalidArgumentException('Некорректная admin session.');
        }
        $now = $this->now();
        $createdAt ??= $now;
        $createdAt = min($now, max(1, $createdAt));
        $absoluteTtl = max(300, (int) Config::get('security.admin_session_absolute_seconds', 43200));
        $idleTtl = max(60, (int) Config::get('security.admin_session_idle_seconds', 1800));
        $absoluteExpiresAt = $createdAt + $absoluteTtl;
        $idleExpiresAt = min($absoluteExpiresAt, $now + $idleTtl);
        $id = Id::uuid();
        $nowAt = $this->at($now);

        $this->connection()->prepare(
            'INSERT INTO admin_sessions
             (id,admin_id,session_id_hash,created_at,last_activity_at,idle_expires_at,absolute_expires_at,ip_prefix,user_agent_label,user_agent_hash)
             VALUES (?,?,?,?,?,?,?,?,?,?)'
        )->execute([
            $id,
            $adminId,
            self::sessionHash($sessionId),
            $this->at($createdAt),
            $nowAt,
            $this->at($idleExpiresAt),
            $this->at($absoluteExpiresAt),
            self::ipPrefix($ipAddress),
            self::userAgentLabel($userAgent),
            $userAgent !== '' ? hash('sha256', $userAgent) : null,
        ]);

        return $id;
    }

    public function validateAndTouch(string $registryId, int $adminId, string $sessionId): bool
    {
        if ($registryId === '' || $adminId < 1 || $sessionId === '') {
            return false;
        }
        $now = $this->now();
        $nowAt = $this->at($now);
        $stmt = $this->connection()->prepare(
            'SELECT absolute_expires_at FROM admin_sessions
             WHERE id=? AND admin_id=? AND session_id_hash=? AND revoked_at IS NULL
               AND idle_expires_at>? AND absolute_expires_at>?'
        );
        $stmt->execute([$registryId, $adminId, self::sessionHash($sessionId), $nowAt, $nowAt]);
        $absolute = $stmt->fetchColumn();
        $stmt->closeCursor();
        if ($absolute === false) {
            return false;
        }

        $absoluteAt = strtotime((string) $absolute) ?: $now;
        $idleTtl = max(60, (int) Config::get('security.admin_session_idle_seconds', 1800));
        $idleExpiresAt = min($absoluteAt, $now + $idleTtl);
        $update = $this->connection()->prepare(
            'UPDATE admin_sessions SET last_activity_at=?,idle_expires_at=?
             WHERE id=? AND admin_id=? AND session_id_hash=? AND revoked_at IS NULL
               AND idle_expires_at>? AND absolute_expires_at>?'
        );
        $update->execute([
            $nowAt,
            $this->at($idleExpiresAt),
            $registryId,
            $adminId,
            self::sessionHash($sessionId),
            $nowAt,
            $nowAt,
        ]);
        $valid = $this->connection()->prepare(
            'SELECT 1 FROM admin_sessions
             WHERE id=? AND admin_id=? AND session_id_hash=? AND revoked_at IS NULL
               AND idle_expires_at>? AND absolute_expires_at>?'
        );
        $valid->execute([$registryId, $adminId, self::sessionHash($sessionId), $nowAt, $nowAt]);
        return $valid->fetchColumn() !== false;
    }

    /** @return list<array<string,mixed>> */
    public function listForAdmin(int $adminId, ?string $currentRegistryId = null): array
    {
        $stmt = $this->connection()->prepare(
            'SELECT id,created_at,last_activity_at,idle_expires_at,absolute_expires_at,ip_prefix,user_agent_label,revoked_at,revoke_reason
             FROM admin_sessions WHERE admin_id=? ORDER BY created_at DESC LIMIT 100'
        );
        $stmt->execute([$adminId]);
        $now = $this->at($this->now());
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $row['is_current'] = $currentRegistryId !== null && hash_equals((string) $row['id'], $currentRegistryId);
            $row['is_active'] = $row['revoked_at'] === null
                && (string) $row['idle_expires_at'] > $now
                && (string) $row['absolute_expires_at'] > $now;
            $rows[] = $row;
        }
        return $rows;
    }

    public function revoke(int $adminId, string $registryId, string $reason = 'user_revoked'): bool
    {
        $stmt = $this->connection()->prepare(
            'UPDATE admin_sessions SET revoked_at=?,revoke_reason=?
             WHERE id=? AND admin_id=? AND revoked_at IS NULL'
        );
        $stmt->execute([$this->at($this->now()), mb_substr($reason, 0, 32), $registryId, $adminId]);
        return $stmt->rowCount() === 1;
    }

    public function revokeBySessionId(int $adminId, string $sessionId, string $reason = 'rotated'): bool
    {
        if ($adminId < 1 || $sessionId === '') {
            return false;
        }
        $stmt = $this->connection()->prepare(
            'UPDATE admin_sessions SET revoked_at=?,revoke_reason=?
             WHERE admin_id=? AND session_id_hash=? AND revoked_at IS NULL'
        );
        $stmt->execute([$this->at($this->now()), mb_substr($reason, 0, 32), $adminId, self::sessionHash($sessionId)]);
        return $stmt->rowCount() > 0;
    }

    public function revokeOthers(int $adminId, string $currentRegistryId, string $reason = 'revoke_others'): int
    {
        $stmt = $this->connection()->prepare(
            'UPDATE admin_sessions SET revoked_at=?,revoke_reason=?
             WHERE admin_id=? AND id<>? AND revoked_at IS NULL'
        );
        $stmt->execute([$this->at($this->now()), mb_substr($reason, 0, 32), $adminId, $currentRegistryId]);
        return $stmt->rowCount();
    }

    public function revokeAll(int $adminId, string $reason = 'security_change'): int
    {
        $stmt = $this->connection()->prepare(
            'UPDATE admin_sessions SET revoked_at=?,revoke_reason=? WHERE admin_id=? AND revoked_at IS NULL'
        );
        $stmt->execute([$this->at($this->now()), mb_substr($reason, 0, 32), $adminId]);
        return $stmt->rowCount();
    }

    public function pruneExpired(): int
    {
        $days = max(7, (int) Config::get('security.admin_session_retention_days', 90));
        $cutoff = $this->at($this->now() - ($days * 86400));
        $stmt = $this->connection()->prepare(
            'DELETE FROM admin_sessions
             WHERE (revoked_at IS NOT NULL AND revoked_at<?) OR absolute_expires_at<?'
        );
        $stmt->execute([$cutoff, $cutoff]);
        return $stmt->rowCount();
    }

    public static function sessionHash(string $sessionId): string
    {
        return hash('sha256', $sessionId);
    }

    public static function ipPrefix(string $ipAddress): ?string
    {
        if (filter_var($ipAddress, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $parts = explode('.', $ipAddress);
            return sprintf('%d.%d.%d.0/24', (int) $parts[0], (int) $parts[1], (int) $parts[2]);
        }
        if (filter_var($ipAddress, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $packed = inet_pton($ipAddress);
            if ($packed !== false) {
                $prefix = substr($packed, 0, 6) . str_repeat("\0", 10);
                return (string) inet_ntop($prefix) . '/48';
            }
        }
        return null;
    }

    private static function userAgentLabel(string $userAgent): ?string
    {
        $userAgent = trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $userAgent) ?? '');
        if ($userAgent === '') {
            return null;
        }
        foreach (['Edg/' => 'Edge', 'OPR/' => 'Opera', 'Chrome/' => 'Chrome', 'Firefox/' => 'Firefox', 'Safari/' => 'Safari'] as $needle => $label) {
            if (str_contains($userAgent, $needle)) {
                return $label;
            }
        }
        return 'Other';
    }

    private function connection(): PDO
    {
        return $this->pdo ?? Database::connection();
    }

    private function now(): int
    {
        return $this->clock !== null ? (int) ($this->clock)() : time();
    }

    private function at(int $timestamp): string
    {
        return date('Y-m-d H:i:s', $timestamp);
    }
}
