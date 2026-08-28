<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Cron;

use RuntimeException;
use Throwable;
use Vpn\Cabinet\Backup\BackupService;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Core\Logger;
use Vpn\Cabinet\Domain\SubscriptionReminderService;
use Vpn\Cabinet\Domain\NewsMediaStorage;
use Vpn\Cabinet\Domain\SupportQuotaService;
use Vpn\Cabinet\Domain\TicketNotificationOutbox;
use Vpn\Cabinet\Health\CronHeartbeatStore;
use Vpn\Cabinet\Import\LegacyImportService;
use Vpn\Cabinet\Payment\EconomicActionReconciler;
use Vpn\Cabinet\Payment\RecurringBillingService;
use Vpn\Cabinet\Payment\RecurringNotificationOutbox;
use Vpn\Cabinet\Payment\SberUsdtPricingService;
use Vpn\Cabinet\Product\ActivationFollowUpService;
use Vpn\Cabinet\Product\ProductEventReconciler;
use Vpn\Cabinet\Queue\JobWorker;
use Vpn\Cabinet\Security\AuthRateLimiter;
use Vpn\Cabinet\Security\AdminSessionService;
use Vpn\Cabinet\Security\WebhookRequestGuard;
use Vpn\Cabinet\Telegram\TelegramInboxService;
use Vpn\Cabinet\Telegram\TelegramRateLimiter;
use Vpn\Cabinet\Vpn\ConnectionActivityService;
use Vpn\Cabinet\Vpn\ExpiredSubscriptionCleanupService;
use Vpn\Cabinet\Vpn\InboundSyncService;
use Vpn\Cabinet\Vpn\ProvisioningService;
use Vpn\Cabinet\Vpn\ProvisioningReconciliationService;
use Vpn\Cabinet\Vpn\TrafficResetService;

final class CronRunner
{
    /** @var array<string,callable> */
    private array $tasks;
    private readonly ?CronHeartbeatStore $heartbeats;

    /** @param array<string,callable>|null $tasks */
    public function __construct(
        ?array $tasks = null,
        private readonly string $lockPath = BASE_PATH . '/storage/cron.lock',
        ?CronHeartbeatStore $heartbeats = null,
    ) {
        $this->tasks = $tasks ?? self::defaultTasks();
        $this->heartbeats = $heartbeats ?? (Config::get('system.installed', false) ? new CronHeartbeatStore() : null);
        foreach ($this->tasks as $name => $task) {
            if (!is_string($name) || $name === '' || !is_callable($task)) {
                throw new RuntimeException('Некорректная задача cron.');
            }
        }
    }

    /** @return array{busy:bool,results:array<string,mixed>,errors:array<string,string>} */
    public function run(): array
    {
        $directory = dirname($this->lockPath);
        if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
            throw new RuntimeException('Не удалось создать каталог блокировки cron.');
        }

        $lock = fopen($this->lockPath, 'c+');
        if ($lock === false) {
            throw new RuntimeException('Не удалось открыть блокировку cron.');
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            return ['busy' => true, 'results' => [], 'errors' => []];
        }

        try {
            $startedAt = null;
            $startedNs = hrtime(true);
            if ($this->heartbeats !== null) {
                try {
                    $startedAt = $this->heartbeats->markStarted();
                } catch (Throwable $exception) {
                    Logger::warning('Cron heartbeat start failed', ['type' => $exception::class]);
                }
            }
            $results = [];
            $errors = [];
            foreach ($this->tasks as $name => $task) {
                try {
                    $results[$name] = $task();
                } catch (Throwable $exception) {
                    $errors[$name] = $exception::class;
                }
            }
            if ($this->heartbeats !== null && $startedAt !== null) {
                try {
                    $durationMs = (int) max(0, round((hrtime(true) - $startedNs) / 1_000_000));
                    $this->heartbeats->markFinished($startedAt, $durationMs, count($errors));
                } catch (Throwable $exception) {
                    Logger::warning('Cron heartbeat finish failed', ['type' => $exception::class]);
                }
            }
            return ['busy' => false, 'results' => $results, 'errors' => $errors];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return array<string,callable> */
    private static function defaultTasks(): array
    {
        return [
            'recurring_billing' => static fn (): array => (new RecurringBillingService())->run(),
            'entitlements' => static fn (): array => (new EconomicActionReconciler())->run(),
            'jobs' => static fn (): int => (new JobWorker())->run(30),
            'ticket_notifications' => static fn (): array => (new TicketNotificationOutbox())->run(),
            'recurring_notifications' => static fn (): array => (bool) Config::get('recurring.enabled', false)
                ? (new RecurringNotificationOutbox())->run()
                : ['processed' => 0, 'failed' => 0],
            'reminders' => static fn (): array => (new SubscriptionReminderService())->run(),
            'expired' => static fn (): int => (new ProvisioningService())->expireDue(),
            'vpn_reconciliation' => static fn (): array => (new ProvisioningReconciliationService())->run(),
            'cleanup' => static fn (): array => (new ExpiredSubscriptionCleanupService())->run(),
            'sber_rate' => static fn (): array => (new SberUsdtPricingService())->refresh(),
            'nodes' => static fn (): array => (new InboundSyncService())->syncActiveDue(600),
            'connections' => static fn (): array => (new ConnectionActivityService())->syncActive(),
            'product_events' => static fn (): array => (new ProductEventReconciler())->run(),
            'activation_followups' => static fn (): array => (new ActivationFollowUpService())->run(),
            'traffic_resets' => static fn (): array => (new TrafficResetService())->run(),
            'backup_temp_cleanup' => static fn (): array => ['removed' => (new BackupService())->cleanupTemporaryRuns()],
            'media_cleanup' => static fn (): array => (new NewsMediaStorage())->cleanup(),
            'legacy_import_cleanup' => static fn (): array => (new LegacyImportService())->cleanupStagedImports(),
            'backup' => static fn (): array => (new BackupService())->runScheduled(),
            'login_tokens_cleanup' => static function (): int {
                $cutoff = Database::after('-1 day');
                $deleted = 0;
                foreach (['login_tokens', 'telegram_link_tokens', 'email_verification_codes'] as $table) {
                    $stmt = Database::connection()->prepare('DELETE FROM ' . $table . ' WHERE expires_at<?');
                    $stmt->execute([$cutoff]);
                    $deleted += $stmt->rowCount();
                }
                return $deleted;
            },
            'auth_rate_limits_cleanup' => static fn (): int => (new AuthRateLimiter())->pruneExpired(),
            'admin_sessions_cleanup' => static fn (): int => (new AdminSessionService())->pruneExpired(),
            'webhook_rate_limits_cleanup' => static fn (): int => (new WebhookRequestGuard())->pruneExpired(),
            'telegram_inbox_cleanup' => static fn (): array => (new TelegramInboxService())->pruneTerminal(),
            'telegram_rate_limits_cleanup' => static fn (): int => (new TelegramRateLimiter())->pruneExpired(),
            'support_rate_limits_cleanup' => static fn (): int => (new SupportQuotaService())->pruneExpired(),
            'pending_orders_cleanup' => static function (): int {
                $stmt = Database::connection()->prepare('UPDATE orders SET status="canceled" WHERE status="pending" AND expires_at<?');
                $stmt->execute([Database::now()]);
                return $stmt->rowCount();
            },
        ];
    }
}
