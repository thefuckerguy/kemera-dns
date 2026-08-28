<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Domain;

use RuntimeException;
use Vpn\Cabinet\Core\Database;

final class SubscriptionNameService
{
    public function save(int $userId, int $subscriptionId, string $name): ?string
    {
        $name = trim($name);
        $name = preg_replace('/\s+/u', ' ', $name) ?? $name;
        if (preg_match('/[\x00-\x1F\x7F]/', $name) === 1) {
            throw new RuntimeException('Название подписки содержит недопустимые символы.');
        }
        if (mb_strlen($name) > 80) {
            throw new RuntimeException('Название подписки должно быть не длиннее 80 символов.');
        }

        $owned = Database::connection()->prepare('SELECT id FROM subscriptions WHERE id=? AND user_id=?');
        $owned->execute([$subscriptionId, $userId]);
        if (!$owned->fetchColumn()) {
            throw new RuntimeException('Подписка не найдена.');
        }

        if ($name === '') {
            Database::connection()->prepare('DELETE FROM subscription_names WHERE subscription_id=? AND user_id=?')
                ->execute([$subscriptionId, $userId]);
            return null;
        }

        $sql = Database::isSqlite()
            ? 'INSERT INTO subscription_names (subscription_id,user_id,display_name,updated_at) VALUES (?,?,?,?)
               ON CONFLICT(subscription_id) DO UPDATE SET user_id=excluded.user_id,display_name=excluded.display_name,updated_at=excluded.updated_at'
            : 'INSERT INTO subscription_names (subscription_id,user_id,display_name,updated_at) VALUES (?,?,?,?)
               ON DUPLICATE KEY UPDATE user_id=VALUES(user_id),display_name=VALUES(display_name),updated_at=VALUES(updated_at)';
        Database::connection()->prepare($sql)->execute([$subscriptionId, $userId, $name, Database::now()]);
        return $name;
    }
}
