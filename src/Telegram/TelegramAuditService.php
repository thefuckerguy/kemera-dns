<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Telegram;

use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Operations\CorrelationContext;

final class TelegramAuditService
{
    /** @param array<string,mixed> $context */
    public function record(array $context, bool $allowed, string $reason, int $attempt = 0): void
    {
        $actorId = (string) ($context['actor_id'] ?? 'unknown');
        $actionType = self::safe((string) ($context['action_type'] ?? 'update.unknown'), 64);
        $targetType = self::safe((string) ($context['target_type'] ?? 'telegram_update'), 32);
        $targetId = self::safe((string) ($context['target_id'] ?? 'none'), 64);
        $adminId = null;
        $userId = null;
        if (preg_match('/^[1-9]\d{0,18}$/', $actorId) === 1) {
            if (str_starts_with($actionType, 'support.')) {
                $admin = Database::connection()->prepare('SELECT id FROM admins WHERE telegram_id=? AND is_active=1 LIMIT 1');
                $admin->execute([$actorId]);
                $adminId = ($value = $admin->fetchColumn()) !== false ? (int) $value : null;
            }
            $user = Database::connection()->prepare('SELECT id FROM users WHERE telegram_id=? LIMIT 1');
            $user->execute([$actorId]);
            $userId = ($value = $user->fetchColumn()) !== false ? (int) $value : null;
        }

        $payload = [
            'decision' => $allowed ? 'allowed' : 'denied',
            'actor_type' => $adminId !== null ? 'telegram_admin' : (string) ($context['actor_type'] ?? 'unknown'),
            'actor_id' => self::safe($actorId, 32),
            'action' => $actionType,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'reason' => self::safe($reason, 64),
            'update_id' => (int) ($context['update_id'] ?? 0),
            'attempt' => max(0, $attempt),
        ];
        Database::connection()->prepare(
            'INSERT INTO audit_log (admin_id,user_id,action,entity_type,entity_id,context,ip_address,result,correlation_id)
             VALUES (?,?,?,?,?,?,NULL,?,?)'
        )->execute([
            $adminId,
            $userId,
            'telegram.' . $actionType . '.' . ($allowed ? 'allowed' : 'denied'),
            $targetType,
            $targetId,
            json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            $allowed ? 'success' : 'denied',
            CorrelationContext::ensure(),
        ]);
    }

    private static function safe(string $value, int $length): string
    {
        $value = preg_replace('/[^A-Za-z0-9_.:@-]/u', '_', trim($value)) ?: 'unknown';
        return mb_substr($value, 0, $length);
    }
}
