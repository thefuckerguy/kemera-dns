<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Vpn;

use PDO;
use Throwable;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Core\Logger;

final class ExpiredSubscriptionCleanupService
{
    public const GRACE_DAYS = 7;

    public function __construct(private readonly SubscriptionAdminService $subscriptions = new SubscriptionAdminService())
    {
    }

    /** @return array{enabled:bool,deleted:int,failed:int,errors:list<string>} */
    public function run(bool $force = false): array
    {
        $enabled = (bool) Config::get('subscriptions.expired_cleanup_enabled', false);
        if (!$force && !$enabled) {
            return ['enabled' => false, 'deleted' => 0, 'failed' => 0, 'errors' => []];
        }
        $stmt = Database::connection()->prepare(
            'SELECT id FROM subscriptions
             WHERE status="expired" AND expires_at<=? ORDER BY expires_at,id LIMIT 100'
        );
        $stmt->execute([Database::after('-' . self::GRACE_DAYS . ' days')]);
        $deleted = 0;
        $errors = [];
        foreach (array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)) as $subscriptionId) {
            try {
                $this->subscriptions->deleteSubscription($subscriptionId);
                $deleted++;
            } catch (Throwable $exception) {
                $errors[] = '#' . $subscriptionId . ': ' . $exception->getMessage();
                Logger::error('Failed to clean up expired subscription', [
                    'subscription_id' => $subscriptionId,
                    'error' => $exception->getMessage(),
                ]);
            }
        }
        return ['enabled' => true, 'deleted' => $deleted, 'failed' => count($errors), 'errors' => $errors];
    }
}
