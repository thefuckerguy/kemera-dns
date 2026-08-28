<?php

declare(strict_types=1);

use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Domain\BotTextService;
use Vpn\Cabinet\Domain\CustomerContextService;
use Vpn\Cabinet\Domain\SupportQueueService;
use Vpn\Cabinet\Domain\TicketConflict;
use Vpn\Cabinet\Domain\TicketNotificationOutbox;
use Vpn\Cabinet\Domain\TicketService;
use Vpn\Cabinet\Security\RateLimitExceeded;
use Vpn\Cabinet\Tests\Fakes\FakeTelegram;
use Vpn\Cabinet\Tests\Framework\TestContext;
use Vpn\Cabinet\Tests\Framework\TestSuite;
use Vpn\Cabinet\Tests\Support\Process;
use Vpn\Cabinet\Tests\Support\TestDatabase;

return static function (TestSuite $suite): void {
    $configure = static function (array $overrides = []): void {
        Config::set('telegram.support_forum_id', '');
        Config::set('support', array_replace([
            'history_page_limit' => 50,
            'ticket_create_limit' => 100,
            'ticket_create_window_seconds' => 3600,
            'open_ticket_limit' => 100,
            'message_limit' => 100,
            'message_window_seconds' => 3600,
            'sla_high_hours' => 4,
            'sla_normal_hours' => 24,
            'sla_low_hours' => 72,
            'sla_at_risk_seconds' => 7200,
            'notification_lease_seconds' => 60,
        ], $overrides));
    };
    $seedUser = static function (PDO $pdo, int $telegramId = 950001, string $username = 'support_user'): array {
        $pdo->prepare('INSERT INTO users (telegram_id,username,first_name,last_name,email,receipt_email) VALUES (?,?,?,?,?,?)')
            ->execute([$telegramId, $username, 'Support', 'Fixture', $username . '@example.test', $username . '+receipt@example.test']);
        return $pdo->query('SELECT * FROM users WHERE id=' . (int) $pdo->lastInsertId())->fetch(PDO::FETCH_ASSOC);
    };

    $suite->test('T15-SUPPORT ticket transitions use optimistic version and roll back stale side effects', static function (TestContext $test) use ($configure, $seedUser): void {
        $pdo = TestDatabase::sqlite($test);
        $configure();
        $user = $seedUser($pdo);
        $pdo->exec("INSERT INTO admins (id,username,password_hash,display_name,role,is_active) VALUES (7,'support-transition','fixture','Support Transition','owner',1)");
        $fake = new FakeTelegram();
        $service = new TicketService($fake->api);

        $test->expectException(RuntimeException::class, static fn () => $service->create($user, '   '), 'пустым');
        $ticket = $service->create($user, 'Не работает подключение');
        $test->assertSame('normal', (string) $ticket['priority']);
        $test->assertSame(0, (int) $ticket['version']);
        $test->assertTrue(strtotime((string) $ticket['sla_due_at']) > strtotime((string) $ticket['created_at']));
        $test->assertSame(2, (int) $pdo->query('SELECT COUNT(*) FROM ticket_notification_outbox WHERE status="done"')->fetchColumn());

        $fake->reply('sendMessage', ['message_id' => 501]);
        $service->addOperatorMessage($ticket, 'Проверяем узел', 7, null, null, 0);
        $fresh = $service->find((int) $ticket['id']);
        $test->assertSame('waiting_user', (string) $fresh['status']);
        $test->assertSame(1, (int) $fresh['version']);
        $test->assertTrue((string) $fresh['first_response_at'] !== '');

        $test->expectException(
            TicketConflict::class,
            static fn () => $service->addUserMessage($ticket, $user, 'Устаревший ответ', null, null, 0),
            'изменён другим участником',
        );
        $test->assertSame(2, (int) $pdo->query('SELECT COUNT(*) FROM ticket_messages')->fetchColumn(), 'Stale reply wrote a message');
        $test->assertSame(1, (int) $pdo->query('SELECT version FROM tickets WHERE id=' . (int) $ticket['id'])->fetchColumn());
        $test->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM support_rate_limits WHERE scope_key='user_message'")->fetchColumn(), 'Stale reply consumed quota outside rollback');
        $test->assertSame(4, (int) $pdo->query('SELECT COUNT(*) FROM ticket_notification_outbox WHERE status="done"')->fetchColumn());
        $test->assertSame(0, $fake->transport->pendingResponses());
    });

    $suite->test('T15-SUPPORT stale user HTTP reply returns 409 and has no side effects', static function (TestContext $test) use ($configure, $seedUser): void {
        $pdo = TestDatabase::sqlite($test);
        $configure();
        $seedUser($pdo, 950007, 'http_conflict_user');
        $pdo->exec("INSERT INTO tickets (public_id,user_id,subject,status,version,last_message_at) VALUES ('T15-HTTP-409',1,'Conflict','waiting_support',1,'2026-08-27 10:00:00')");
        $databasePath = (string) $pdo->query('PRAGMA database_list')->fetch(PDO::FETCH_ASSOC)['file'];
        $result = Process::run([
            PHP_BINARY,
            BASE_PATH . '/tests/Probes/t15-user-conflict.php',
            $databasePath,
            $test->tempDir('t15-conflict-session'),
        ]);
        $test->assertSame(0, $result['exit_code'], 'T15 conflict probe failed: ' . trim($result['stderr']));
        $test->assertSame('', trim($result['stderr']), 'T15 conflict probe wrote stderr');
        $payload = json_decode(trim($result['stdout']), true, 512, JSON_THROW_ON_ERROR);
        $test->assertSame(409, (int) $payload['status']);
        $test->assertSame(false, (bool) $payload['body']['ok']);
        $test->assertSame(1, (int) $payload['body']['version']);
        $test->assertSame(0, (int) $payload['messages']);
        $test->assertSame(1, (int) $payload['version']);
        $test->assertSame(0, (int) $payload['outbox']);
    });

    $suite->test('T15-SUPPORT creation and message quotas reject duplicates without partial writes', static function (TestContext $test) use ($configure, $seedUser): void {
        $pdo = TestDatabase::sqlite($test);
        $configure(['ticket_create_limit' => 2, 'message_limit' => 2]);
        $user = $seedUser($pdo, 950002, 'quota_user');
        $service = new TicketService((new FakeTelegram())->api);

        $first = $service->create($user, 'Первое обращение');
        $service->create($user, 'Второе обращение');
        $exception = $test->expectException(RateLimitExceeded::class, static fn () => $service->create($user, 'Третье обращение'));
        $test->assertSame('support.ticket_create', $exception->action());
        $test->assertTrue($exception->retryAfter() > 0);
        $test->assertSame(2, (int) $pdo->query('SELECT COUNT(*) FROM tickets')->fetchColumn());
        $test->assertSame(2, (int) $pdo->query('SELECT COUNT(*) FROM ticket_messages')->fetchColumn());

        $service->addUserMessage($first, $user, 'Дополнение 1', null, null, 0);
        $first = $service->find((int) $first['id']);
        $service->addUserMessage($first, $user, 'Дополнение 2', null, null, 1);
        $first = $service->find((int) $first['id']);
        $messageLimit = $test->expectException(
            RateLimitExceeded::class,
            static fn () => $service->addUserMessage($first, $user, 'Дополнение 3', null, null, 2),
        );
        $test->assertSame('support.user_message', $messageLimit->action());
        $test->assertSame(4, (int) $pdo->query('SELECT COUNT(*) FROM ticket_messages')->fetchColumn());
        $test->assertSame(2, (int) $pdo->query('SELECT version FROM tickets WHERE id=' . (int) $first['id'])->fetchColumn());
        $test->assertSame(2, (int) $pdo->query("SELECT attempts FROM support_rate_limits WHERE scope_key='user_message' AND user_id=" . (int) $user['id'])->fetchColumn());

        Config::set('support.open_ticket_limit', 2);
        Config::set('support.ticket_create_limit', 100);
        $test->expectException(RuntimeException::class, static fn () => $service->create($user, 'Открытый лимит'), 'лимит открытых');
        $test->assertSame(2, (int) $pdo->query('SELECT COUNT(*) FROM tickets')->fetchColumn());
        $test->assertSame(2, (int) $pdo->query("SELECT attempts FROM support_rate_limits WHERE scope_key='ticket_create' AND user_id=" . (int) $user['id'])->fetchColumn(), 'Rejected open-ticket request consumed quota');
    });

    $suite->test('T15-SUPPORT history cursor has a configurable and absolute hard limit', static function (TestContext $test) use ($configure, $seedUser): void {
        $pdo = TestDatabase::sqlite($test);
        $configure(['history_page_limit' => 1000]);
        $user = $seedUser($pdo, 950003, 'history_user');
        $pdo->prepare('INSERT INTO tickets (public_id,user_id,subject,status,last_message_at) VALUES (?,?,?,?,?)')
            ->execute(['T15-HISTORY', $user['id'], 'History', 'waiting_support', '2026-08-27 10:00:00']);
        $insert = $pdo->prepare('INSERT INTO ticket_messages (ticket_id,sender_type,user_id,body) VALUES (1,"user",?,?)');
        for ($index = 1; $index <= 205; $index++) {
            $insert->execute([$user['id'], 'Message ' . $index]);
        }
        $service = new TicketService((new FakeTelegram())->api);

        $latest = $service->messagePage(1, null, null, 1000);
        $test->assertSame(TicketService::ABSOLUTE_HISTORY_PAGE_LIMIT, $latest['limit']);
        $test->assertCount(100, $latest['messages']);
        $test->assertSame(106, (int) $latest['messages'][0]['id']);
        $test->assertSame(205, (int) $latest['after_cursor']);
        $test->assertTrue($latest['has_older']);

        $older = $service->messagePage(1, 106, null, 1000);
        $test->assertCount(100, $older['messages']);
        $test->assertSame(6, (int) $older['messages'][0]['id']);
        $test->assertSame(105, (int) $older['after_cursor']);

        $newer = $service->messagePage(1, null, 100, 1000);
        $test->assertCount(100, $newer['messages']);
        $test->assertSame(101, (int) $newer['messages'][0]['id']);
        $test->assertSame(200, (int) $newer['after_cursor']);
        $test->assertTrue($newer['has_newer']);
    });

    $suite->test('T15-SUPPORT queue search filters pagination assignment and SLA update are bounded', static function (TestContext $test) use ($configure, $seedUser): void {
        $pdo = TestDatabase::sqlite($test);
        $configure();
        $user = $seedUser($pdo, 950004, 'queue_user');
        $pdo->exec("INSERT INTO admins (username,password_hash,display_name,role,is_active) VALUES ('owner','fixture','Owner','owner',1),('support','fixture','Support Agent','operator',1),('denied','fixture','Denied Agent','operator',1)");
        $pdo->exec("INSERT INTO admin_permissions (admin_id,section_key) VALUES (2,'support')");
        $insert = $pdo->prepare('INSERT INTO tickets (public_id,user_id,subject,status,priority,last_message_at,created_at) VALUES (?,?,?,?,?,?,?)');
        for ($index = 1; $index <= 30; $index++) {
            $insert->execute([
                sprintf('T15-Q-%03d', $index),
                $user['id'],
                $index === 7 ? 'Needle connection issue' : 'Queue fixture ' . $index,
                'waiting_support',
                $index === 7 ? 'high' : 'normal',
                '2026-08-27 10:00:00',
                '2026-08-27 10:00:00',
            ]);
        }
        $queue = new SupportQueueService($pdo);
        $pageOne = $queue->paginate(['per_page' => 25, 'page' => 1]);
        $pageTwo = $queue->paginate(['per_page' => 25, 'page' => 2]);
        $test->assertSame(30, $pageOne['total']);
        $test->assertSame(2, $pageOne['pages']);
        $test->assertCount(25, $pageOne['rows']);
        $test->assertCount(5, $pageTwo['rows']);
        $filtered = $queue->paginate(['q' => 'needle', 'status' => 'waiting_support', 'priority' => 'high']);
        $test->assertSame(1, $filtered['total']);
        $test->assertSame('T15-Q-007', (string) $filtered['rows'][0]['public_id']);

        $ticket = $pdo->query('SELECT * FROM tickets WHERE id=1')->fetch(PDO::FETCH_ASSOC);
        $updated = $queue->update($ticket, 'high', 2, 0);
        $test->assertSame(2, (int) $updated['assignee_admin_id']);
        $test->assertSame(1, (int) $updated['version']);
        $test->assertSame(strtotime('2026-08-27 14:00:00'), strtotime((string) $updated['sla_due_at']));
        $test->expectException(RuntimeException::class, static fn () => $queue->update($updated, 'normal', 3, 1), 'не имеет доступа');
        $test->expectException(TicketConflict::class, static fn () => $queue->update($ticket, 'low', 1, 0));
        $test->assertSame(1, (int) $pdo->query('SELECT version FROM tickets WHERE id=1')->fetchColumn());
        $test->assertSame('at_risk', SupportQueueService::slaStatus(['sla_due_at' => '2026-08-27 14:00:00', 'closed_at' => null], strtotime('2026-08-27 13:00:00')));
        $test->assertSame('breached', SupportQueueService::slaStatus(['sla_due_at' => '2026-08-27 14:00:00', 'closed_at' => null], strtotime('2026-08-27 15:00:00')));
    });

    $suite->test('T15-SUPPORT customer context is useful and excludes stored credentials and raw access data', static function (TestContext $test) use ($configure, $seedUser): void {
        $pdo = TestDatabase::sqlite($test);
        $configure();
        $user = $seedUser($pdo, 950005, 'context_user');
        $secret = 'T15-SENTINEL-SECRET';
        $pdo->exec("INSERT INTO admins (username,password_hash,display_name,role,is_active) VALUES ('owner','fixture','Owner','owner',1)");
        $pdo->exec("INSERT INTO plans (code,name,duration_days,device_limit,traffic_gb,is_active) VALUES ('context','Context Plan',30,2,100,1)");
        $order = $pdo->prepare('INSERT INTO orders (public_id,user_id,plan_id,provider,amount,currency,status,payment_url,idempotency_key,provider_payload,paid_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
        $order->execute(['T15-ORDER', $user['id'], 1, 'yookassa', 499, 'RUB', 'paid', $secret, 't15-context-key', $secret, '2026-08-27 09:00:00']);
        $pdo->prepare('INSERT INTO subscriptions (user_id,plan_id,source_order_id,status,subscription_token,device_limit,traffic_gb,starts_at,expires_at,provisioned_at) VALUES (?,?,?,"active",?,2,100,?,?,?)')
            ->execute([$user['id'], 1, 1, $secret, '2026-08-27 09:00:00', '2026-09-26 09:00:00', '2026-08-27 09:01:00']);
        $pdo->prepare('INSERT INTO vpn_nodes (name,base_url,api_mode,api_token_encrypted,verify_tls,is_active) VALUES (?,?,?,?,1,1)')
            ->execute(['Context Node', 'https://panel.example.test', 'auto', $secret]);
        $pdo->prepare('INSERT INTO vpn_accesses (subscription_id,node_id,client_email,client_uuid,sub_id,inbound_ids,raw_links,remote_payload,status,reconciliation_state,last_error) VALUES (1,1,?,?,?,?,?,?,"active","done",?)')
            ->execute(['fixture@example.test', '00000000-0000-4000-8000-000000000015', 't15-sub', '[7]', $secret, $secret, $secret]);
        $pdo->prepare('INSERT INTO tickets (public_id,user_id,subject,status,last_message_at) VALUES (?,?,?,?,?)')
            ->execute(['T15-CONTEXT', $user['id'], 'Context', 'waiting_support', '2026-08-27 10:00:00']);
        $pdo->prepare('INSERT INTO audit_log (admin_id,user_id,action,entity_type,entity_id,context) VALUES (1,?,"ticket.reply","ticket","1",?)')
            ->execute([$user['id'], $secret]);

        $context = (new CustomerContextService($pdo))->forTicket(['id' => 1, 'user_id' => $user['id']]);
        $test->assertSame('Context Plan', (string) $context['subscription']['plan_name']);
        $test->assertSame('active', (string) $context['subscription']['provisioning_status']);
        $test->assertSame('paid', (string) $context['payment']['status']);
        $test->assertTrue(count($context['events']) >= 3);
        $encoded = json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $test->assertFalse(str_contains($encoded, $secret), 'Customer context leaked a token, provider payload or raw access field');
        foreach (['subscription_token', 'payment_url', 'provider_payload', 'raw_links', 'remote_payload', 'last_error'] as $forbidden) {
            $test->assertFalse(str_contains($encoded, $forbidden), 'Customer context exposed forbidden key: ' . $forbidden);
        }
    });

    $suite->test('T15-SUPPORT notification outbox retries a partial provider failure and deduplicates effects', static function (TestContext $test) use ($configure, $seedUser): void {
        $pdo = TestDatabase::sqlite($test);
        $configure();
        $user = $seedUser($pdo, 950006, 'outbox_user');
        $pdo->prepare('INSERT INTO tickets (public_id,user_id,subject,status,last_message_at) VALUES (?,?,?,?,?)')
            ->execute(['T15-OUTBOX', $user['id'], 'Outbox', 'waiting_user', '2026-08-27 10:00:00']);
        $pdo->exec('INSERT INTO ticket_messages (ticket_id,sender_type,body) VALUES (1,"operator","Retry me")');
        $fake = new FakeTelegram();
        $fake->transport
            ->enqueueJson('/sendMessage', ['ok' => false, 'description' => 'synthetic failure'], 500)
            ->enqueueJson('/sendMessage', ['ok' => true, 'result' => ['message_id' => 702]], 200);
        $outbox = new TicketNotificationOutbox($fake->api, new BotTextService());
        Database::transaction(static function (PDO $transaction) use ($outbox): void {
            $outbox->enqueue($transaction, 1, 1, TicketNotificationOutbox::USER_MESSAGE, 'message:1:user');
            $outbox->enqueue($transaction, 1, 1, TicketNotificationOutbox::USER_MESSAGE, 'message:1:user');
        });
        $test->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM ticket_notification_outbox')->fetchColumn());

        $first = $outbox->run();
        $test->assertSame(['processed' => 0, 'failed' => 1], $first);
        $row = $pdo->query('SELECT status,attempts,lease_token,last_error FROM ticket_notification_outbox')->fetch(PDO::FETCH_ASSOC);
        $test->assertSame('pending', (string) $row['status']);
        $test->assertSame(1, (int) $row['attempts']);
        $test->assertSame(null, $row['lease_token']);
        $test->assertContains('synthetic failure', (string) $row['last_error']);

        $pdo->exec("UPDATE ticket_notification_outbox SET available_at='2000-01-01 00:00:00'");
        $second = $outbox->run();
        $test->assertSame(['processed' => 1, 'failed' => 0], $second);
        $test->assertSame('done', (string) $pdo->query('SELECT status FROM ticket_notification_outbox')->fetchColumn());
        $test->assertSame(702, (int) $pdo->query('SELECT telegram_message_id FROM ticket_messages WHERE id=1')->fetchColumn());
        $test->assertCount(2, $fake->transport->calls());
        $test->assertSame(0, $fake->transport->pendingResponses());
    });

    $suite->test('T15-SUPPORT forum initialization is delivered before the first ticket message', static function (TestContext $test) use ($configure, $seedUser): void {
        $pdo = TestDatabase::sqlite($test);
        $configure();
        Config::set('telegram.support_forum_id', '-1001234567890');
        $user = $seedUser($pdo, 950008, 'forum_order_user');
        $fake = new FakeTelegram();
        $fake
            ->reply('createForumTopic', ['message_thread_id' => 77])
            ->reply('sendMessage', ['message_id' => 801])
            ->reply('sendMessage', ['message_id' => 802]);
        $ticket = (new TicketService($fake->api))->create($user, 'Первое сообщение в теме');
        $calls = $fake->transport->calls();
        $test->assertCount(3, $calls);
        $test->assertContains('/createForumTopic', (string) $calls[0]['url']);
        $test->assertContains('/sendMessage', (string) $calls[1]['url']);
        $test->assertContains('/sendMessage', (string) $calls[2]['url']);
        $test->assertSame(77, (int) $ticket['forum_topic_id']);
        $test->assertSame('active', (string) $ticket['forum_mapping_status']);
        $test->assertSame(802, (int) $pdo->query('SELECT forum_message_id FROM ticket_messages WHERE ticket_id=' . (int) $ticket['id'])->fetchColumn());
        $test->assertSame(2, (int) $pdo->query('SELECT COUNT(*) FROM ticket_notification_outbox WHERE status="done"')->fetchColumn());
        $test->assertSame(0, $fake->transport->pendingResponses());
    });

    $suite->test('T15-SUPPORT legacy migration is additive and preserves existing tickets', static function (TestContext $test): void {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA foreign_keys=ON');
        $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY)');
        $pdo->exec('CREATE TABLE tickets (id INTEGER PRIMARY KEY,priority TEXT NOT NULL DEFAULT "normal",status TEXT NOT NULL,last_message_at TEXT NOT NULL)');
        $pdo->exec('CREATE TABLE ticket_messages (id INTEGER PRIMARY KEY,ticket_id INTEGER NOT NULL)');
        $pdo->exec("INSERT INTO users (id) VALUES (1)");
        $pdo->exec("INSERT INTO tickets (id,priority,status,last_message_at) VALUES (1,'normal','waiting_support','2026-08-27 10:00:00')");
        $migration = (string) file_get_contents(BASE_PATH . '/database/migrations/0.3.55_support_queue.sql');
        $pdo->exec($migration);

        $columns = array_column($pdo->query('PRAGMA table_info(tickets)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        foreach (['assignee_admin_id', 'version', 'sla_due_at', 'first_response_at'] as $column) {
            $test->assertTrue(in_array($column, $columns, true), 'T15 ticket column missing: ' . $column);
        }
        $test->assertSame(0, (int) $pdo->query('SELECT version FROM tickets WHERE id=1')->fetchColumn());
        foreach (['support_rate_limits', 'ticket_notification_outbox'] as $table) {
            $test->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name=" . $pdo->quote($table))->fetchColumn());
        }
        $test->assertContains('Forward recovery', $migration);
        $test->assertFalse(str_contains(strtoupper($migration), 'DROP TABLE'));
    });
};
