<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}
require dirname(__DIR__) . '/bootstrap.php';

use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Logger;
use Vpn\Cabinet\Cron\CronRunner;
use Vpn\Cabinet\Update\MaintenanceMode;

if (!is_file(BASE_PATH . '/.env') || Config::get('system.installed', false) !== true) {
    fwrite(STDERR, "Приложение не установлено. Cron не запущен.\n");
    exit(1);
}
if ((new MaintenanceMode())->isEnabled()) {
    echo date('c') . " maintenance=1\n";
    exit(0);
}

try {
    $run = (new CronRunner())->run();
    if ($run['busy']) {
        echo date('c') . " busy=1\n";
        exit(0);
    }

    $results = $run['results'];
    $recurring = (array) ($results['recurring_billing'] ?? []);
    $recurringNotifications = (array) ($results['recurring_notifications'] ?? []);
    $entitlements = (array) ($results['entitlements'] ?? []);
    $reminders = (array) ($results['reminders'] ?? []);
    $cleanup = (array) ($results['cleanup'] ?? []);
    $vpnReconciliation = (array) ($results['vpn_reconciliation'] ?? []);
    $sberRate = (array) ($results['sber_rate'] ?? []);
    $nodeSync = (array) ($results['nodes'] ?? []);
    $connectionActivity = (array) ($results['connections'] ?? []);
    $productEvents = (array) ($results['product_events'] ?? []);
    $activationFollowups = (array) ($results['activation_followups'] ?? []);
    $trafficResets = (array) ($results['traffic_resets'] ?? []);
    $backup = (array) ($results['backup'] ?? []);
    echo sprintf(
        "%s recurring_scheduled=%d recurring_succeeded=%d recurring_retryable=%d recurring_final_failed=%d recurring_pending=%d recurring_errors=%d recurring_notifications=%d recurring_notification_errors=%d entitlement_repaired=%d entitlement_pending=%d entitlement_outbox=%d paid_without_entitlement=%d jobs=%d reminders_sent=%d reminders_failed=%d expired=%d vpn_reconciled=%d vpn_pending=%d vpn_errors=%d cleaned=%d cleanup_errors=%d sber_rate=%s sber_status=%s nodes=%d servers=%d node_errors=%d connection_accesses=%d connection_failed=%d connection_risks=%d product_events=%d product_events_pruned=%d activation_followups=%d activation_resolved=%d traffic_resets=%d traffic_reset_errors=%d backup=%s\n",
        date('c'),
        (int) ($recurring['scheduled'] ?? 0),
        (int) ($recurring['succeeded'] ?? 0),
        (int) ($recurring['retryable_failed'] ?? 0),
        (int) ($recurring['final_failed'] ?? 0),
        (int) ($recurring['pending'] ?? 0),
        (int) ($recurring['errors'] ?? 0),
        (int) ($recurringNotifications['processed'] ?? 0),
        (int) ($recurringNotifications['failed'] ?? 0),
        (int) ($entitlements['repaired'] ?? 0),
        (int) ($entitlements['pending_applied'] ?? 0),
        (int) ($entitlements['outbox_processed'] ?? 0),
        (int) ($entitlements['paid_without_entitlement'] ?? 0),
        (int) ($results['jobs'] ?? 0),
        (int) ($reminders['sent'] ?? 0),
        (int) ($reminders['failed'] ?? 0),
        (int) ($results['expired'] ?? 0),
        (int) ($vpnReconciliation['applied'] ?? 0),
        (int) ($vpnReconciliation['pending'] ?? 0),
        (int) ($vpnReconciliation['failed'] ?? 0),
        (int) ($cleanup['deleted'] ?? 0),
        (int) ($cleanup['failed'] ?? 0),
        (float) ($sberRate['rate'] ?? 0) > 0 ? number_format((float) $sberRate['rate'], 2, '.', '') : '-',
        (string) ($sberRate['status'] ?? 'unknown'),
        (int) ($nodeSync['synced'] ?? 0),
        (int) ($nodeSync['servers'] ?? 0),
        (int) ($nodeSync['failed'] ?? 0),
        (int) ($connectionActivity['accesses'] ?? 0),
        (int) ($connectionActivity['failed'] ?? 0),
        (int) ($connectionActivity['risks'] ?? 0),
        (int) ($productEvents['recorded'] ?? 0),
        (int) ($productEvents['pruned'] ?? 0),
        (int) ($activationFollowups['created'] ?? 0),
        (int) ($activationFollowups['resolved'] ?? 0),
        (int) ($trafficResets['reset'] ?? 0),
        (int) ($trafficResets['failed'] ?? 0),
        (string) ($backup['status'] ?? 'unknown'),
    );
    if ($run['errors'] !== []) {
        foreach ($run['errors'] as $task => $type) {
            Logger::error('Cron task failed', ['task' => $task, 'type' => $type]);
            fwrite(STDERR, "Cron task failed: {$task}\n");
        }
        exit(1);
    }
} catch (Throwable $exception) {
    Logger::error('Cron failed', ['type' => $exception::class]);
    fwrite(STDERR, 'Cron failed: ' . $exception::class . PHP_EOL);
    exit(1);
}
