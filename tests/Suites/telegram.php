<?php

declare(strict_types=1);

use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Security\RateLimitExceeded;
use Vpn\Cabinet\Telegram\TelegramInboxService;
use Vpn\Cabinet\Telegram\TelegramRateLimiter;
use Vpn\Cabinet\Telegram\TelegramUpdateBusy;
use Vpn\Cabinet\Telegram\TelegramUpdateProcessor;
use Vpn\Cabinet\Tests\Framework\TestContext;
use Vpn\Cabinet\Tests\Framework\TestSuite;
use Vpn\Cabinet\Tests\Support\Process;
use Vpn\Cabinet\Tests\Support\TestDatabase;

return static function (TestSuite $suite): void {
    $configureLimits = static function (int $limit = 100): void {
        foreach (['user', 'action', 'callback', 'ticket', 'magic_link', 'payment'] as $policy) {
            Config::set('telegram.rate_' . $policy . '_limit', $limit);
            Config::set('telegram.rate_' . $policy . '_window_seconds', 3600);
        }
        Config::set('telegram.update_lease_seconds', 60);
    };

    $callback = static function (int $updateId, string $callbackId, string $data, int $actor = 77120001): array {
        return [
            'update_id' => $updateId,
            'callback_query' => [
                'id' => $callbackId,
                'from' => ['id' => $actor, 'is_bot' => false],
                'data' => $data,
            ],
        ];
    };

    $suite->test('T12-REPLAY update_id and callback action key each allow one business effect', static function (TestContext $test) use ($configureLimits, $callback): void {
        $pdo = TestDatabase::sqlite($test);
        $configureLimits();
        $effects = 0;
        $processor = new TelegramUpdateProcessor(static function () use (&$effects): void {
            $effects++;
        });
        $first = $callback(120001, 'stable-callback-id', 'ticket:new');
        $test->assertSame(TelegramUpdateProcessor::PROCESSED, $processor->process($first));
        $test->assertSame(TelegramUpdateProcessor::DUPLICATE, $processor->process($first));
        $test->assertSame(
            TelegramUpdateProcessor::DUPLICATE,
            $processor->process($callback(120002, 'stable-callback-id', 'ticket:new')),
        );
        $test->assertSame(
            TelegramUpdateProcessor::PROCESSED,
            $processor->process($callback(120003, 'different-callback-id', 'ticket:new')),
        );
        $test->assertSame(2, $effects);
        $test->assertSame(3, (int) $pdo->query('SELECT COUNT(*) FROM telegram_inbox')->fetchColumn());
        $test->assertSame(2, (int) $pdo->query('SELECT COUNT(*) FROM telegram_callback_actions')->fetchColumn());
        $test->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM telegram_inbox WHERE update_id=120002 AND processing_state='duplicate'")->fetchColumn());
        $keys = $pdo->query('SELECT action_key FROM telegram_callback_actions ORDER BY action_key')->fetchAll(PDO::FETCH_COLUMN);
        $test->assertTrue($keys[0] !== $keys[1] && preg_match('/^callback:[a-f0-9]{64}$/', (string) $keys[0]) === 1);
    });

    $suite->test('T12-INVALID missing update_id is rejected before inbox, audit and handler side effects', static function (TestContext $test) use ($configureLimits): void {
        $pdo = TestDatabase::sqlite($test);
        $configureLimits();
        $effects = 0;
        $processor = new TelegramUpdateProcessor(static function () use (&$effects): void {
            $effects++;
        });
        $test->expectException(\InvalidArgumentException::class, static fn () => $processor->process([
            'message' => ['from' => ['id' => 77120001], 'chat' => ['type' => 'private'], 'text' => '/start'],
        ]));
        $test->assertSame(0, $effects);
        $test->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM telegram_inbox')->fetchColumn());
        $test->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn());
    });

    $suite->test('T12-RETRY failed processing keeps bounded metadata and retries without consuming quota twice', static function (TestContext $test) use ($configureLimits, $callback): void {
        $pdo = TestDatabase::sqlite($test);
        $configureLimits();
        $attempts = 0;
        $effects = 0;
        $processor = new TelegramUpdateProcessor(static function () use (&$attempts, &$effects): void {
            $attempts++;
            if ($attempts === 1) {
                throw new RuntimeException('synthetic-secret-that-must-not-be-stored');
            }
            $effects++;
        });
        $update = $callback(120010, 'retryable-callback', 'plans');
        $test->expectException(RuntimeException::class, static fn () => $processor->process($update), 'synthetic-secret');
        $failed = $pdo->query('SELECT processing_state,attempts,quota_checked_at,last_error_code FROM telegram_inbox WHERE update_id=120010')->fetch(PDO::FETCH_ASSOC);
        $test->assertSame('failed', (string) $failed['processing_state']);
        $test->assertSame(1, (int) $failed['attempts']);
        $test->assertTrue((string) $failed['quota_checked_at'] !== '');
        $test->assertSame('RuntimeException', (string) $failed['last_error_code']);
        $test->assertSame(TelegramUpdateProcessor::PROCESSED, $processor->process($update));
        $test->assertSame(1, $effects);
        $test->assertSame(2, (int) $pdo->query('SELECT attempts FROM telegram_inbox WHERE update_id=120010')->fetchColumn());
        $test->assertSame(1, (int) $pdo->query("SELECT attempts FROM telegram_rate_limits WHERE scope_key='user'")->fetchColumn());
        $persisted = implode("\n", $pdo->query(
            "SELECT COALESCE(last_error_code,'') FROM telegram_inbox UNION ALL SELECT COALESCE(context,'') FROM audit_log"
        )->fetchAll(PDO::FETCH_COLUMN));
        $test->assertFalse(str_contains($persisted, 'synthetic-secret-that-must-not-be-stored'));
    });

    $suite->test('T12-WEBHOOK completed returns 200 while retryable processing failure returns 503 without error secret', static function (TestContext $test) use ($callback): void {
        $pdo = TestDatabase::sqlite($test);
        $databasePath = (string) $pdo->query('PRAGMA database_list')->fetch(PDO::FETCH_ASSOC)['file'];
        $success = Process::run(
            [PHP_BINARY, BASE_PATH . '/tests/Probes/telegram-webhook.php', $databasePath, 'success'],
            timeoutSeconds: 30,
            stdin: json_encode($callback(120040, 'webhook-success', 'plans'), JSON_THROW_ON_ERROR),
        );
        $test->assertSame(0, $success['exit_code'], trim($success['stderr']));
        $test->assertContains('{"ok":true}', $success['stdout']);
        $test->assertContains('STATUS=200', $success['stdout']);

        $failed = Process::run(
            [PHP_BINARY, BASE_PATH . '/tests/Probes/telegram-webhook.php', $databasePath, 'fail'],
            timeoutSeconds: 30,
            stdin: json_encode($callback(120041, 'webhook-failure', 'plans'), JSON_THROW_ON_ERROR),
        );
        $test->assertSame(0, $failed['exit_code'], trim($failed['stderr']));
        $test->assertContains('{"ok":false}', $failed['stdout']);
        $test->assertContains('STATUS=503', $failed['stdout']);
        $test->assertFalse(str_contains($failed['stdout'] . $failed['stderr'], 'synthetic-webhook-processing-secret'));
        $test->assertSame('failed', (string) $pdo->query('SELECT processing_state FROM telegram_inbox WHERE update_id=120041')->fetchColumn());
    });

    $suite->test('T12-THROTTLE user action callback ticket magic-link and payment buckets deny N+1 atomically', static function (TestContext $test) use ($configureLimits): void {
        $pdo = TestDatabase::sqlite($test);
        $limiter = new TelegramRateLimiter(static fn (): int => 1787821200);
        $base = [
            'update_id' => 1,
            'actor_type' => 'telegram_user',
            'actor_id' => '77120002',
            'action_type' => 'message.private',
            'target_type' => 'telegram_user',
            'target_id' => '77120002',
            'action_key' => null,
            'is_callback' => false,
        ];
        $cases = [
            'user' => [$base, [...$base, 'action_type' => 'ticket.prepare'], 'user'],
            'action' => [$base, $base, 'action:message.private'],
            'callback' => [[...$base, 'is_callback' => true], [...$base, 'is_callback' => true], 'callback'],
            'ticket' => [[...$base, 'action_type' => 'ticket.create'], [...$base, 'action_type' => 'ticket.create'], 'ticket_creation'],
            'magic_link' => [[...$base, 'action_type' => 'magic_link.create'], [...$base, 'action_type' => 'magic_link.create'], 'magic_link'],
            'payment' => [[...$base, 'action_type' => 'payment.initiate'], [...$base, 'action_type' => 'payment.initiate'], 'payment_initiation'],
        ];
        foreach ($cases as $policy => [$first, $second, $scope]) {
            $pdo->exec('DELETE FROM telegram_rate_limits');
            $configureLimits(100);
            Config::set('telegram.rate_' . $policy . '_limit', 1);
            $limiter->consume($first);
            $test->expectException(RateLimitExceeded::class, static fn () => $limiter->consume($second));
            $test->assertSame(2, (int) $pdo->query("SELECT attempts FROM telegram_rate_limits WHERE scope_key=" . $pdo->quote($scope))->fetchColumn(), 'N+1 was not counted for ' . $policy);
        }
    });

    $suite->test('T12-AUDIT allowed and denied decisions identify actor action target reason without raw update or secrets', static function (TestContext $test) use ($configureLimits, $callback): void {
        $pdo = TestDatabase::sqlite($test);
        $configureLimits();
        Config::set('telegram.rate_callback_limit', 1);
        $processor = new TelegramUpdateProcessor(static function (): void {
        });
        $first = $callback(120020, 'audit-callback-a', 'promo:code:SUBSCRIPTION_TOKEN_SHOULD_NOT_PERSIST');
        $first['telegram_secret'] = 'BOT_SECRET_SHOULD_NOT_PERSIST';
        $first['payment_secret'] = 'PAYMENT_SECRET_SHOULD_NOT_PERSIST';
        $processor->process($first);
        $test->assertSame(
            TelegramUpdateProcessor::DENIED,
            $processor->process($callback(120021, 'audit-callback-b', 'promo:code:SECOND_SECRET')),
        );
        $rows = $pdo->query("SELECT action,entity_type,entity_id,context FROM audit_log WHERE action LIKE 'telegram.%' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
        $test->assertSame(2, count($rows));
        $firstContext = json_decode((string) $rows[0]['context'], true, 512, JSON_THROW_ON_ERROR);
        $secondContext = json_decode((string) $rows[1]['context'], true, 512, JSON_THROW_ON_ERROR);
        $test->assertSame('allowed', (string) $firstContext['decision']);
        $test->assertSame('77120001', (string) $firstContext['actor_id']);
        $test->assertSame('promo.redeem', (string) $firstContext['action']);
        $test->assertSame('admitted', (string) $firstContext['reason']);
        $test->assertSame('denied', (string) $secondContext['decision']);
        $test->assertSame('rate_limit', (string) $secondContext['reason']);
        $persisted = implode("\n", array_map(static fn (array $row): string => implode('|', $row), $rows));
        foreach (['SUBSCRIPTION_TOKEN_SHOULD_NOT_PERSIST', 'BOT_SECRET_SHOULD_NOT_PERSIST', 'PAYMENT_SECRET_SHOULD_NOT_PERSIST', 'SECOND_SECRET'] as $secret) {
            $test->assertFalse(str_contains($persisted, $secret), 'Audit persisted secret: ' . $secret);
        }
        $databaseText = implode("\n", $pdo->query(
            "SELECT actor_id || '|' || action_type || '|' || target_id || '|' || COALESCE(action_key,'') FROM telegram_inbox"
        )->fetchAll(PDO::FETCH_COLUMN));
        $test->assertFalse(str_contains($databaseText, 'SECRET'));
    });

    $suite->test('T12-CONCURRENT duplicate update obtains one active lease and one effect', static function (TestContext $test): void {
        $pdo = TestDatabase::sqlite($test);
        $pdo->exec('CREATE TABLE t12_effects (id INTEGER PRIMARY KEY AUTOINCREMENT,worker_id TEXT NOT NULL,update_id INTEGER NOT NULL)');
        $databasePath = (string) $pdo->query('PRAGMA database_list')->fetch(PDO::FETCH_ASSOC)['file'];
        $directory = $test->tempDir('vpn-telegram-duplicate');
        $barrier = $directory . '/barrier.log';
        $commands = [];
        foreach (['worker-a', 'worker-b'] as $worker) {
            $commands[] = [PHP_BINARY, BASE_PATH . '/tests/Probes/telegram-update-worker.php', 'duplicate', $databasePath, $barrier, $worker];
        }
        foreach (Process::runConcurrent($commands, 30) as $result) {
            $test->assertSame(0, $result['exit_code'], trim($result['stderr']));
            $test->assertContains('OK telegram duplicate', $result['stdout']);
        }
        $test->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM t12_effects')->fetchColumn());
        $test->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM telegram_inbox WHERE processing_state='processed' AND attempts=1")->fetchColumn());
        $test->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM telegram_callback_actions WHERE processing_state='processed' AND attempts=1")->fetchColumn());
    });

    $suite->test('T12-CONCURRENT limiter boundary admits one of two parallel actor requests', static function (TestContext $test): void {
        $pdo = TestDatabase::sqlite($test);
        $pdo->exec('CREATE TABLE t12_effects (id INTEGER PRIMARY KEY AUTOINCREMENT,worker_id TEXT NOT NULL,update_id INTEGER NOT NULL)');
        $databasePath = (string) $pdo->query('PRAGMA database_list')->fetch(PDO::FETCH_ASSOC)['file'];
        $directory = $test->tempDir('vpn-telegram-limit');
        $barrier = $directory . '/barrier.log';
        $commands = [];
        foreach (['worker-a', 'worker-b'] as $worker) {
            $commands[] = [PHP_BINARY, BASE_PATH . '/tests/Probes/telegram-update-worker.php', 'limit', $databasePath, $barrier, $worker];
        }
        foreach (Process::runConcurrent($commands, 30) as $result) {
            $test->assertSame(0, $result['exit_code'], trim($result['stderr']));
            $test->assertContains('OK telegram limit', $result['stdout']);
        }
        $test->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM t12_effects')->fetchColumn());
        $test->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM telegram_inbox WHERE processing_state='processed'")->fetchColumn());
        $test->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM telegram_inbox WHERE processing_state='denied'")->fetchColumn());
        $test->assertSame(2, (int) $pdo->query("SELECT attempts FROM telegram_rate_limits WHERE scope_key='user'")->fetchColumn());
    });

    $suite->test('T12-LEASE expired processing is reclaimable while an active lease fails closed', static function (TestContext $test) use ($configureLimits): void {
        $pdo = TestDatabase::sqlite($test);
        $configureLimits();
        $pdo->exec(
            "INSERT INTO telegram_inbox
             (update_id,received_at,processing_state,attempts,lease_token,lease_until,actor_type,actor_id,action_type,target_type,target_id,updated_at)
             VALUES (120030,'2026-08-27 10:00:00','processing',1,'stale','2026-08-27 10:00:01','telegram_user','77120003','message.private','telegram_user','77120003','2026-08-27 10:00:00'),
                    (120031,'2026-08-27 10:00:00','processing',1,'active','2099-08-27 10:00:01','telegram_user','77120003','message.private','telegram_user','77120003','2026-08-27 10:00:00')"
        );
        $inbox = new TelegramInboxService(static fn (): int => strtotime('2026-08-27 10:01:00'), static fn (): string => 'reclaimed-lease');
        $staleContext = [
            'update_id' => 120030,
            'actor_type' => 'telegram_user',
            'actor_id' => '77120003',
            'action_type' => 'message.private',
            'target_type' => 'telegram_user',
            'target_id' => '77120003',
            'action_key' => null,
            'is_callback' => false,
        ];
        $claim = $inbox->receiveAndClaim($staleContext);
        $test->assertSame('processing', $claim['status']);
        $test->assertSame(2, (int) $claim['lease']['attempts']);
        $test->expectException(TelegramUpdateBusy::class, static fn () => $inbox->receiveAndClaim([...$staleContext, 'update_id' => 120031]));
    });
};
