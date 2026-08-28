<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Domain\BroadcastService;
use Vpn\Cabinet\Domain\TicketService;
use Vpn\Cabinet\Domain\TicketConflict;
use Vpn\Cabinet\Domain\NewsMediaStorage;
use Vpn\Cabinet\Import\LegacyImportService;
use Vpn\Cabinet\Payment\CatalogService;
use Vpn\Cabinet\Payment\PaymentService;
use Vpn\Cabinet\Payment\WebhookLeaseBusy;
use Vpn\Cabinet\Product\ProductEventService;
use Vpn\Cabinet\Product\ProductEventTaxonomy;
use Vpn\Cabinet\Product\ActivationFollowUpService;
use Vpn\Cabinet\Security\AdminMfaService;
use Vpn\Cabinet\Queue\JobWorker;
use Vpn\Cabinet\Tests\Fakes\FakeCryptoPay;
use Vpn\Cabinet\Tests\Fakes\FakeTelegram;
use Vpn\Cabinet\Tests\Fakes\FakeThreeXUi;
use Vpn\Cabinet\Tests\Fakes\FakeYooKassa;
use Vpn\Cabinet\Tests\Fakes\BarrierStatefulFakeThreeXUi;
use Vpn\Cabinet\Tests\Support\ProbeDatabase;
use Vpn\Cabinet\Telegram\TelegramUpdateBusy;
use Vpn\Cabinet\Telegram\TelegramUpdateProcessor;
use Vpn\Cabinet\Vpn\ProvisioningService;

[$script, $scenario, $databasePath, $barrierPath, $callLog, $workerId, $argument] = array_pad($argv, 7, '');
ProbeDatabase::configure($databasePath);
$barrier = static function () use ($barrierPath, $workerId): void {
    file_put_contents($barrierPath, $workerId . PHP_EOL, FILE_APPEND | LOCK_EX);
    $deadline = microtime(true) + 10;
    do {
        $lines = is_file($barrierPath) ? (file($barrierPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [];
        if (count(array_unique($lines)) >= 2) {
            return;
        }
        usleep(10000);
    } while (microtime(true) < $deadline);
    throw new RuntimeException('Deterministic concurrency barrier timed out.');
};
$controlPath = $barrierPath . '.events';
$appendControl = static function (string $event) use ($controlPath): void {
    if (file_put_contents($controlPath, $event . PHP_EOL, FILE_APPEND | LOCK_EX) === false) {
        throw new RuntimeException('Cannot append deterministic revoke event.');
    }
};
$waitForControl = static function (string $event) use ($controlPath): void {
    $deadline = microtime(true) + 10;
    do {
        $events = is_file($controlPath)
            ? (file($controlPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [])
            : [];
        if (in_array($event, $events, true)) {
            return;
        }
        usleep(10000);
    } while (microtime(true) < $deadline);
    throw new RuntimeException('Deterministic revoke event timed out: ' . $event);
};

if ($scenario === 'product-event') {
    $barrier();
    $inserted = (new ProductEventService())->record(ProductEventTaxonomy::REGISTERED, 1, 'user', 1, 'web');
    echo 'OK product-event ' . ($inserted ? 'inserted ' : 'duplicate ') . $workerId . PHP_EOL;
    exit(0);
}

if ($scenario === 't19-recovery') {
    $barrier();
    try {
        (new AdminMfaService())->verifySecondFactor(1, $argument);
        file_put_contents($callLog, 'won:' . $workerId . PHP_EOL, FILE_APPEND | LOCK_EX);
        echo "OK t19-recovery won {$workerId}\n";
    } catch (RuntimeException) {
        file_put_contents($callLog, 'denied:' . $workerId . PHP_EOL, FILE_APPEND | LOCK_EX);
        echo "OK t19-recovery denied {$workerId}\n";
    }
    exit(0);
}

if ($scenario === 'activation-followup') {
    $barrier();
    $result = (new ActivationFollowUpService())->run();
    echo 'OK activation-followup created=' . (int) $result['created'] . ' ' . $workerId . PHP_EOL;
    exit(0);
}

if ($scenario === 'provisioning') {
    $telegram = new FakeTelegram();
    $telegram->transport->enqueue('/sendMessage', static function () use ($callLog): array {
        file_put_contents($callLog, 'notification:ready' . PHP_EOL, FILE_APPEND | LOCK_EX);
        return [
            'status' => 200,
            'headers' => [],
            'body' => '{"ok":true,"result":{"message_id":701}}',
            'json' => ['ok' => true, 'result' => ['message_id' => 701]],
        ];
    });
    $node = new FakeThreeXUi(false, $callLog);
    $barrier();
    (new ProvisioningService($telegram->api, static fn (array $target): FakeThreeXUi => $node))->provisionOrder(1);
    echo "OK provisioning {$workerId}\n";
    exit(0);
}

if ($scenario === 'revoke') {
    $node = new FakeThreeXUi(false, $callLog);
    $barrier();
    $result = (new ProvisioningService(
        (new FakeTelegram())->api,
        static fn (array $target): FakeThreeXUi => $node,
    ))->reconcilePending(10);
    echo 'OK revoke ' . $workerId . ' ' . json_encode($result, JSON_THROW_ON_ERROR) . PHP_EOL;
    exit(0);
}

if ($scenario === 'revoke-stateful') {
    $fakeMode = in_array($argument, ['parallel', 'hung-handoff'], true) ? $argument : 'normal';
    $factory = static fn (array $target): BarrierStatefulFakeThreeXUi => new BarrierStatefulFakeThreeXUi(
        $callLog,
        $controlPath,
        $workerId,
        $fakeMode,
        (int) $target['node_id'],
    );
    $afterRemoteEffect = null;
    if ($argument === 'crash-after-effect') {
        $afterRemoteEffect = static function (): void {
            exit(70);
        };
    } elseif ($argument === 'stale-response' && $workerId === 'worker-a') {
        $afterRemoteEffect = static function () use ($appendControl, $waitForControl): void {
            $appendControl('stale-remote-done');
            $waitForControl('newer-desired');
        };
    }
    $service = new ProvisioningService(
        telegram: (new FakeTelegram())->api,
        clientFactory: $factory,
        afterRemoteEffect: $afterRemoteEffect,
    );

    if ($argument === 'parallel') {
        $barrier();
        $result = $service->reconcilePending(10);
        $appendControl('local-done:' . $workerId);
        if ((int) $result['applied'] > 0) {
            $appendControl('parallel-finalized');
        } else {
            $waitForControl('parallel-finalized');
        }
        $row = Database::connection()->query(
            'SELECT desired_version,applied_version,reconciliation_state FROM vpn_accesses ORDER BY id LIMIT 1'
        )->fetch(PDO::FETCH_ASSOC);
        echo 'OK revoke-stateful parallel ' . $workerId . ' result=' . json_encode($result, JSON_THROW_ON_ERROR)
            . ' local=' . json_encode($row, JSON_THROW_ON_ERROR) . PHP_EOL;
        exit(0);
    }

    if ($argument === 'hung-handoff') {
        $barrier();
        if ($workerId === 'worker-b') {
            $waitForControl('hung-owner-leased');
            $beforeExpiry = $service->reconcilePending(10);
            Database::connection()->prepare(
                'UPDATE vpn_accesses SET lease_until=? WHERE desired_version>applied_version'
            )->execute([Database::after('-1 second')]);
            $result = $service->reconcilePending(10);
            $appendControl('handoff-release');
            echo 'OK revoke-stateful hung-handoff worker-b before=' . json_encode($beforeExpiry, JSON_THROW_ON_ERROR)
                . ' after=' . json_encode($result, JSON_THROW_ON_ERROR) . PHP_EOL;
        } else {
            $result = $service->reconcilePending(10);
            echo 'OK revoke-stateful hung-handoff worker-a result=' . json_encode($result, JSON_THROW_ON_ERROR) . PHP_EOL;
        }
        exit(0);
    }

    if ($argument === 'crash-after-effect') {
        $service->reconcilePending(10);
        throw new RuntimeException('Synthetic revoke crash point was not reached.');
    }

    if ($argument === 'crash-recover') {
        $first = $service->reconcilePending(10);
        $second = $service->reconcilePending(10);
        echo 'OK revoke-stateful crash-recover ' . json_encode([$first, $second], JSON_THROW_ON_ERROR) . PHP_EOL;
        exit(0);
    }

    if ($argument === 'multi-node-first' || $argument === 'multi-node-recover') {
        $first = $service->reconcilePending(10);
        $second = $argument === 'multi-node-recover' ? $service->reconcilePending(10) : null;
        echo 'OK revoke-stateful ' . $argument . ' ' . json_encode([$first, $second], JSON_THROW_ON_ERROR) . PHP_EOL;
        exit(0);
    }

    if ($argument === 'stale-response') {
        $barrier();
        if ($workerId === 'worker-b') {
            $waitForControl('stale-remote-done');
            $access = Database::connection()->query(
                'SELECT id,remote_idempotency_key FROM vpn_accesses WHERE desired_version>applied_version ORDER BY id LIMIT 1'
            )->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Stale-response access is missing.');
            Database::connection()->prepare(
                'UPDATE vpn_accesses
                 SET desired_state=?,desired_version=desired_version+1,desired_payload=NULL,desired_fingerprint=?,
                     reconciliation_state=?,next_attempt_at=?,updated_at=?
                 WHERE id=?'
            )->execute([
                ProvisioningService::DESIRED_DELETED,
                hash('sha256', ProvisioningService::DESIRED_DELETED . ':' . (string) $access['remote_idempotency_key']),
                ProvisioningService::RECONCILIATION_REVOCATION_PENDING,
                Database::now(),
                Database::now(),
                (int) $access['id'],
            ]);
            $appendControl('newer-desired');
            $waitForControl('stale-finalized');
            $result = $service->reconcilePending(10);
            $appendControl('newer-finalized');
            echo 'OK revoke-stateful stale-response worker-b result=' . json_encode($result, JSON_THROW_ON_ERROR) . PHP_EOL;
        } else {
            $result = $service->reconcilePending(10);
            $appendControl('stale-finalized');
            $waitForControl('newer-finalized');
            echo 'OK revoke-stateful stale-response worker-a result=' . json_encode($result, JSON_THROW_ON_ERROR) . PHP_EOL;
        }
        exit(0);
    }

    throw new RuntimeException('Unknown stateful revoke probe mode.');
}

if ($scenario === 'broadcast') {
    Config::set('broadcast.delivery_lease_seconds', 90);
    Config::set('broadcast.max_attempts', 4);
    $telegram = new FakeTelegram();
    $telegram->transport->enqueue('/sendMessage', static function () use ($argument, $barrierPath, $callLog, $workerId): array {
        file_put_contents($callLog, 'telegram:' . $workerId . PHP_EOL, FILE_APPEND | LOCK_EX);
        if ($argument === 'normal') {
            // Keep the winning fake request open until the other worker has
            // attempted its claim. If both workers reach Telegram, the two
            // remote log entries release the barrier and the test fails on 2.
            $peerDone = $barrierPath . '.peer-done';
            $deadline = microtime(true) + 10;
            do {
                $remoteCalls = is_file($callLog)
                    ? (file($callLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [])
                    : [];
                if (count($remoteCalls) >= 2 || is_file($peerDone)) {
                    break;
                }
                usleep(10000);
            } while (microtime(true) < $deadline);
            if (microtime(true) >= $deadline) {
                throw new RuntimeException('Broadcast fake Telegram barrier timed out.');
            }
        }
        return [
            'status' => 200,
            'headers' => [],
            'body' => '{"ok":true,"result":{"message_id":8801}}',
            'json' => ['ok' => true, 'result' => ['message_id' => 8801]],
        ];
    });

    if ($argument === 'normal') {
        $barrier();
        (new BroadcastService($telegram->api))->processBatch(1, 25);
        file_put_contents($barrierPath . '.peer-done', $workerId . PHP_EOL, FILE_APPEND | LOCK_EX);
        echo "OK broadcast normal {$workerId}\n";
        exit(0);
    }

    if ($argument === 'stale-handoff') {
        $claimed = $barrierPath . '.claimed';
        $release = $barrierPath . '.release';
        if ($workerId === 'worker-a') {
            $service = new BroadcastService(
                telegram: $telegram->api,
                faultInjector: static function (string $point) use ($claimed, $release): void {
                    if ($point !== 'after_batch_claim') {
                        return;
                    }
                    file_put_contents($claimed, "claimed\n", LOCK_EX);
                    $deadline = microtime(true) + 10;
                    while (!is_file($release) && microtime(true) < $deadline) {
                        usleep(10000);
                    }
                    if (!is_file($release)) {
                        throw new RuntimeException('Stale broadcast lease release timed out.');
                    }
                },
            );
            $service->processBatch(1, 25);
        } else {
            $deadline = microtime(true) + 10;
            while (!is_file($claimed) && microtime(true) < $deadline) {
                usleep(10000);
            }
            if (!is_file($claimed)) {
                throw new RuntimeException('Stale broadcast lease claim timed out.');
            }
            Database::connection()->prepare(
                'UPDATE broadcast_deliveries SET lease_until=? WHERE id=1 AND delivery_state="PROCESSING"'
            )->execute([Database::after('-1 second')]);
            (new BroadcastService($telegram->api))->processBatch(1, 25);
            file_put_contents($release, "released\n", LOCK_EX);
        }
        echo "OK broadcast stale-handoff {$workerId}\n";
        exit(0);
    }

    if ($argument === 'crash-after-send') {
        $service = new BroadcastService(
            telegram: $telegram->api,
            faultInjector: static function (string $point): void {
                if ($point === 'after_remote_success') {
                    exit(70);
                }
            },
        );
        $service->processBatch(1, 25);
        throw new RuntimeException('Synthetic broadcast crash point was not reached.');
    }

    if ($argument === 'recover') {
        (new BroadcastService($telegram->api))->processBatch(1, 25);
        echo "OK broadcast recover {$workerId}\n";
        exit(0);
    }

    throw new RuntimeException('Unknown broadcast probe mode.');
}

if ($scenario === 'job') {
    $barrier();
    $processed = (new JobWorker())->run(1);
    echo 'OK job ' . $workerId . ' processed=' . $processed . PHP_EOL;
    exit(0);
}

if ($scenario === 'deadlock') {
    $attempts = 0;
    Database::retryingTransaction(function (PDO $pdo) use (&$attempts, $workerId, $barrier): void {
        $attempts++;
        $first = $workerId === 'worker-a' ? 1 : 2;
        $second = $workerId === 'worker-a' ? 2 : 1;
        $lock = $pdo->prepare(Database::forUpdate('SELECT id FROM mysql_deadlock_probe WHERE id=?'));
        $lock->execute([$first]);
        $lock->fetchColumn();
        if ($attempts === 1) {
            $barrier();
            usleep(50000);
        }
        $lock->execute([$second]);
        $lock->fetchColumn();
        $pdo->prepare('UPDATE mysql_deadlock_probe SET value_int=value_int+1 WHERE id IN (?,?)')
            ->execute([$first, $second]);
    }, 3);
    file_put_contents($callLog, 'retry:' . $workerId . ':' . $attempts . PHP_EOL, FILE_APPEND | LOCK_EX);
    echo 'OK deadlock ' . $workerId . ' attempts=' . $attempts . PHP_EOL;
    exit(0);
}

if ($scenario === 'deadlock-exhaustion') {
    $pdo = Database::connection();
    if ($workerId === 'worker-a') {
        $pdo->beginTransaction();
        try {
            $lock = $pdo->prepare(Database::forUpdate('SELECT id FROM mysql_deadlock_probe WHERE id=1'));
            $lock->execute();
            $lock->fetchColumn();
            $appendControl('exhaustion-lock-held');
            $waitForControl('exhaustion-recorded');
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
        echo "OK deadlock-exhaustion holder {$workerId}\n";
        exit(0);
    }

    $waitForControl('exhaustion-lock-held');
    $pdo->exec('SET SESSION innodb_lock_wait_timeout=1');
    $attempts = 0;
    try {
        Database::retryingTransaction(static function (PDO $transaction) use (&$attempts): void {
            $attempts++;
            $transaction->exec('UPDATE mysql_deadlock_probe SET value_int=value_int+100 WHERE id=2');
            $lock = $transaction->prepare(Database::forUpdate('SELECT id FROM mysql_deadlock_probe WHERE id=1'));
            $lock->execute();
            $lock->fetchColumn();
        }, 2);
        throw new RuntimeException('Synthetic lock-wait retry unexpectedly succeeded.');
    } catch (PDOException $exception) {
        if (!Database::isRetryableMysqlConcurrencyError($exception)) {
            throw $exception;
        }
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);
        $pdo->prepare(
            'INSERT INTO mysql_retry_exhaustion (status,attempts,sql_state,driver_code) VALUES (?,?,?,?)'
        )->execute(['retry_exhausted', $attempts, (string) $exception->getCode(), $driverCode]);
    }
    $appendControl('exhaustion-recorded');
    echo "OK deadlock-exhaustion retry-exhausted {$workerId} attempts={$attempts}\n";
    exit(0);
}

if ($scenario === 'telegram-duplicate') {
    Config::set('telegram.rate_user_limit', 100);
    Config::set('telegram.rate_user_window_seconds', 60);
    Config::set('telegram.rate_action_limit', 100);
    Config::set('telegram.rate_action_window_seconds', 60);
    Config::set('telegram.rate_callback_limit', 100);
    Config::set('telegram.rate_callback_window_seconds', 60);
    $barrier();
    $processor = new TelegramUpdateProcessor(static function (array $update) use ($workerId): void {
        usleep(200000);
        Database::connection()->prepare('INSERT INTO t12_effects (worker_id,update_id) VALUES (?,?)')
            ->execute([$workerId, (int) $update['update_id']]);
    });
    $update = [
        'update_id' => 120001,
        'callback_query' => [
            'id' => 't12-same-callback',
            'from' => ['id' => 77120001, 'is_bot' => false],
            'data' => 'ticket:new',
        ],
    ];
    try {
        $result = $processor->process($update);
        echo "OK telegram-duplicate {$workerId} {$result}\n";
    } catch (TelegramUpdateBusy) {
        echo "OK telegram-duplicate {$workerId} busy\n";
    }
    exit(0);
}

if ($scenario === 'ticket') {
    $service = new TicketService((new FakeTelegram())->reply('sendMessage', ['message_id' => 702])->api);
    $ticket = $service->find(1) ?? throw new RuntimeException('Ticket fixture is missing.');
    $user = Database::connection()->query('SELECT * FROM users WHERE id=1')->fetch(PDO::FETCH_ASSOC)
        ?: throw new RuntimeException('Ticket user fixture is missing.');
    $barrier();
    try {
        if ($workerId === 'worker-a') {
            $service->close($ticket, 1, (int) $ticket['version']);
            $outcome = 'close';
        } else {
            $service->addUserMessage($ticket, $user, 'Concurrent user reply', null, null, (int) $ticket['version']);
            $outcome = 'reply';
        }
        file_put_contents($callLog, 'won:' . $outcome . PHP_EOL, FILE_APPEND | LOCK_EX);
        echo "OK ticket won {$outcome} {$workerId}\n";
    } catch (TicketConflict) {
        file_put_contents($callLog, 'conflict:' . $workerId . PHP_EOL, FILE_APPEND | LOCK_EX);
        echo "OK ticket conflict {$workerId}\n";
    }
    exit(0);
}

if ($scenario === 'webhook') {
    $barrier();
    $yoo = new FakeYooKassa();
    $yoo->transport->enqueue('/payments/', static function () use ($callLog, $workerId): array {
        file_put_contents($callLog, 'provider:' . $workerId . PHP_EOL, FILE_APPEND | LOCK_EX);
        usleep(150000);
        $payment = [
            'id' => 'catalog-concurrent-ext',
            'status' => 'succeeded',
            'paid' => true,
            'metadata' => ['order_id' => 'catalog-concurrent-order'],
            'amount' => ['value' => '500.00', 'currency' => 'RUB'],
        ];
        return [
            'status' => 200,
            'headers' => [],
            'body' => json_encode($payment, JSON_THROW_ON_ERROR),
            'json' => $payment,
        ];
    });
    $tickets = new TicketService((new FakeTelegram())->api);
    $catalog = new CatalogService(yooKassa: $yoo->gateway, tickets: $tickets);
    $payments = new PaymentService(
        cryptoPay: (new FakeCryptoPay())->gateway,
        yooKassa: $yoo->gateway,
        catalog: $catalog,
    );
    try {
        $payments->acceptYooKassaWebhook([
            'event' => 'payment.succeeded',
            'object' => ['id' => 'catalog-concurrent-ext'],
        ]);
    } catch (WebhookLeaseBusy) {
        // HTTP maps this outcome to 503 so the provider retries after the lease.
    }
    echo "OK webhook {$workerId}\n";
    exit(0);
}

if ($scenario === 'legacy-import') {
    Config::set('legacy_import', [
        'max_users' => 50,
        'max_rows' => 50,
        'max_cell_bytes' => 65536,
        'max_total_bytes' => 1048576,
        'time_budget_seconds' => 10,
        'batch_rows' => 1,
        'lease_seconds' => 60,
    ]);
    $barrier();
    $service = new LegacyImportService(faultInjector: static function (string $point): void {
        if ($point === 'after_users_batch') {
            usleep(150000);
        }
    });
    try {
        $result = $service->import($argument !== '' ? $argument : $callLog, 1);
        echo 'OK legacy-import ' . ($result['status'] ?? 'unknown') . ' ' . $workerId . PHP_EOL;
    } catch (RuntimeException $exception) {
        if (!str_contains($exception->getMessage(), 'другим процессом') && !str_contains($exception->getMessage(), 'уже был импортирован')) {
            throw $exception;
        }
        echo 'OK legacy-import blocked ' . $workerId . PHP_EOL;
    }
    exit(0);
}

if ($scenario === 'media-quota') {
    $storage = dirname($barrierPath) . '/media-storage';
    Config::set('media', [
        'storage_path' => $storage,
        'global_max_bytes' => 1048576,
        'global_max_count' => 1,
        'admin_max_bytes' => 1048576,
        'admin_max_count' => 1,
        'free_space_reserve_bytes' => 0,
        'retention_days' => 1,
        'reservation_lease_seconds' => 60,
    ]);
    $barrier();
    try {
        (new NewsMediaStorage())->storeLocalFile(1, $callLog);
        echo 'OK media-quota stored ' . $workerId . PHP_EOL;
    } catch (RuntimeException $exception) {
        if (!str_contains($exception->getMessage(), 'квота')) {
            throw $exception;
        }
        echo 'OK media-quota rejected ' . $workerId . PHP_EOL;
    }
    exit(0);
}

throw new RuntimeException('Unknown concurrency scenario.');
