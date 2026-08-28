<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Domain;

use PDO;
use Throwable;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Core\Logger;
use Vpn\Cabinet\Vpn\ProvisioningService;

final class AutoDemoService
{
    public function __construct(private readonly ProvisioningService $provisioning = new ProvisioningService())
    {
    }

    public function grantIfEnabled(array $user): ?array
    {
        $plan = Database::connection()->query(
            'SELECT id,demo_duration_days,device_limit,traffic_gb FROM plans WHERE auto_demo_enabled=1 ORDER BY id LIMIT 1'
        )->fetch(PDO::FETCH_ASSOC);
        if (!$plan) {
            return null;
        }
        try {
            Database::connection()->prepare('INSERT INTO auto_demo_grants (user_id,status,updated_at) VALUES (?,"processing",?)')
                ->execute([(int) $user['id'], Database::now()]);
        } catch (\PDOException $exception) {
            if ((string) $exception->getCode() === '23000') {
                return null;
            }
            throw $exception;
        }

        try {
            $subscription = $this->provisioning->createManualSubscription(
                (int) $user['id'],
                (int) $plan['id'],
                max(1, min(30, (int) $plan['demo_duration_days'])),
                max(1, min(100, (int) $plan['device_limit'])),
                max(0, min(100000, (int) $plan['traffic_gb'])),
                false,
                'demo_auto',
            );
            Database::connection()->prepare('UPDATE auto_demo_grants SET subscription_id=?,status="active",error_message=NULL,updated_at=? WHERE user_id=?')
                ->execute([(int) $subscription['id'], Database::now(), (int) $user['id']]);
            return $subscription;
        } catch (Throwable $exception) {
            Database::connection()->prepare('UPDATE auto_demo_grants SET status="error",error_message=?,updated_at=? WHERE user_id=?')
                ->execute([mb_substr($exception->getMessage(), 0, 5000), Database::now(), (int) $user['id']]);
            Logger::error('Automatic demo provisioning failed', ['user_id' => $user['id'], 'error' => $exception->getMessage()]);
            return null;
        }
    }
}
