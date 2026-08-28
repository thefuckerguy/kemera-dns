<?php

declare(strict_types=1);

use Vpn\Cabinet\Core\HttpClient;
use Vpn\Cabinet\Core\OutboundRequestOptions;
use Vpn\Cabinet\Core\OutboundUrlPolicy;
use Vpn\Cabinet\Tests\Fakes\FakeHttpTransport;
use Vpn\Cabinet\Tests\Fakes\FakeThreeXUi;
use Vpn\Cabinet\Tests\Fakes\FakeTelegram;
use Vpn\Cabinet\Tests\Fakes\StatefulFakeThreeXUi;
use Vpn\Cabinet\Tests\Framework\TestContext;
use Vpn\Cabinet\Tests\Framework\TestSuite;
use Vpn\Cabinet\Tests\Support\TestDatabase;
use Vpn\Cabinet\Vpn\ProvisioningService;

return static function (TestSuite $suite): void {
    $seedProvisioning = static function (TestContext $test): array {
        $pdo = TestDatabase::sqlite($test);
        $pdo->exec("INSERT INTO users (telegram_id,username,first_name) VALUES (950001,'t10_stateful','T10')");
        $pdo->exec("INSERT INTO plans (code,name,duration_days,device_limit,traffic_gb,is_active) VALUES ('t10-stateful','T10 Stateful',30,2,50,1)");
        $pdo->exec("INSERT INTO orders (public_id,user_id,plan_id,provider,amount,currency,status,idempotency_key,paid_at) VALUES ('t10-stateful-order',1,1,'yookassa',100,'RUB','paid','00000000-0000-4000-8000-000000001010','2026-08-27 10:00:00')");
        $pdo->exec("INSERT INTO vpn_nodes (name,base_url,api_mode,verify_tls,is_active) VALUES ('T10 node','https://panel.example.test','auto',1,1)");
        $pdo->exec("INSERT INTO plan_targets (plan_id,node_id,inbound_ids) VALUES (1,1,'[7]')");
        return ['pdo' => $pdo, 'order_id' => 1];
    };

    $service = static function (StatefulFakeThreeXUi $node, FakeTelegram $telegram, int &$now, ?callable $afterRemoteEffect = null): ProvisioningService {
        return new ProvisioningService(
            telegram: $telegram->api,
            clientFactory: static fn (array $target): StatefulFakeThreeXUi => $node,
            clock: static function () use (&$now): int {
                return $now;
            },
            afterRemoteEffect: $afterRemoteEffect,
        );
    };

    $suite->test('3XUI-SSRF private literal and resolved corpus is rejected before transport', static function (TestContext $test): void {
        $resolver = static function (string $host): array {
            return match ($host) {
                'public.example.test' => ['93.184.216.34'],
                'mixed.example.test' => ['93.184.216.34', '127.0.0.1'],
                'metadata.example.test' => ['169.254.169.254'],
                default => ['10.20.30.40'],
            };
        };
        $policy = new OutboundUrlPolicy($resolver, ['https'], [443, 8443]);
        foreach ([
            'https://127.0.0.1',
            'https://10.0.0.1',
            'https://172.16.0.1',
            'https://192.168.1.1',
            'https://169.254.169.254',
            'https://[::1]',
            'https://[fc00::1]',
            'https://metadata.example.test',
            'https://mixed.example.test',
            'https://user:pass@public.example.test',
            'http://public.example.test',
            'https://public.example.test:22',
        ] as $url) {
            $test->expectException(RuntimeException::class, static fn () => $policy->prepare($url), 'отклонён');
        }
        $prepared = $policy->prepare('https://public.example.test:8443/panel');
        $test->assertSame('93.184.216.34', $prepared->pinnedIp);
        $test->assertSame('https://public.example.test:8443', $prepared->authority);
    });

    $suite->test('3XUI-TLS production policy rejects TLS-off and preserves peer verification', static function (TestContext $test): void {
        $transport = new FakeHttpTransport();
        $transport->enqueueJson('/status', ['success' => true]);
        $client = new HttpClient(FakeHttpTransport::policy(), $transport);
        $test->expectException(RuntimeException::class, static function () use ($client): void {
            $client->requestSecure(
                'GET',
                'https://panel.example.test/status',
                options: new OutboundRequestOptions(verifyTls: false),
            );
        }, 'TLS');
        $test->assertCount(0, $transport->calls(), 'TLS-off request reached fake transport');
        $response = $client->requestSecure('GET', 'https://panel.example.test/status');
        $test->assertSame(200, $response['status']);
        $test->assertSame(true, $transport->calls()[0]['tls'], 'Peer verification flag was not preserved');
    });

    $suite->test('3XUI-OVERSIZED response limit fails closed before JSON is trusted', static function (TestContext $test): void {
        $transport = new FakeHttpTransport();
        $transport->enqueue('/oversized', [
            'status' => 200,
            'headers' => ['content-type' => 'application/json'],
            'body' => str_repeat('A', 1025),
            'json' => ['success' => true],
        ]);
        $client = new HttpClient(FakeHttpTransport::policy(), $transport);
        $test->expectException(RuntimeException::class, static function () use ($client): void {
            $client->requestSecure(
                'GET',
                'https://panel.example.test/oversized',
                options: new OutboundRequestOptions(maxResponseBytes: 1024),
            );
        }, 'лимит');
        $test->assertCount(1, $transport->calls());
    });

    $suite->test('3XUI-REDIRECT credentials cannot cross canonical authority', static function (TestContext $test): void {
        $transport = new FakeHttpTransport();
        $transport->enqueue('/login', [
            'status' => 302,
            'headers' => ['location' => 'https://attacker.example.test/collect'],
            'body' => '',
            'json' => null,
        ]);
        $client = new HttpClient(FakeHttpTransport::policy(), $transport);
        $test->expectException(RuntimeException::class, static function () use ($client): void {
            $client->requestSecure(
                'POST',
                'https://panel.example.test/login',
                ['Authorization' => 'Bearer synthetic'],
                [],
                options: new OutboundRequestOptions(maxRedirects: 1),
            );
        }, 'authority');
        $test->assertCount(1, $transport->calls(), 'Credentials were sent after cross-authority redirect');
    });

    $suite->test('FAKE-3XUI captures deterministic effects and partial failures', static function (TestContext $test): void {
        $fake = new FakeThreeXUi();
        $result = $fake->provision(['email' => 'fixture', 'subId' => 'sub-fixture'], [7]);
        $test->assertSame('sub-fixture', $result['verified']['client']['subId']);
        $test->assertCount(1, $fake->calls());
        $failing = new FakeThreeXUi(true);
        $test->expectException(RuntimeException::class, static fn () => $failing->update('fixture', 'uuid', [7], []), 'timeout');
        $test->assertCount(1, $failing->calls());
    });

    $suite->test('T10-TIMEOUT-RETRY timeout after remote commit reuses stable identity and notifies once', static function (TestContext $test) use ($seedProvisioning, $service): void {
        $fixture = $seedProvisioning($test);
        $now = time();
        $node = (new StatefulFakeThreeXUi())->fault('provision', 'timeout_after');
        $telegram = (new FakeTelegram())->reply('sendMessage', ['message_id' => 1010]);
        $provisioning = $service($node, $telegram, $now);

        $test->expectException(RuntimeException::class, static fn () => $provisioning->provisionOrder($fixture['order_id']), 'timeout after effect');
        $failed = $fixture['pdo']->query('SELECT * FROM vpn_accesses')->fetch(PDO::FETCH_ASSOC);
        $test->assertSame(1, (int) $failed['attempt']);
        $test->assertSame(0, (int) $failed['applied_version']);
        $test->assertSame(1, $node->effectCount('provision'));
        $test->assertTrue($node->isEnabled((string) $failed['remote_idempotency_key']));

        $now += 3;
        $retry = $provisioning->reconcilePending();
        $provisioning->reconcilePending();
        $provisioning->provisionOrder($fixture['order_id']);
        $active = $fixture['pdo']->query('SELECT * FROM vpn_accesses')->fetch(PDO::FETCH_ASSOC);
        $test->assertSame(1, $retry['applied']);
        $test->assertSame((int) $active['desired_version'], (int) $active['applied_version']);
        $test->assertSame(ProvisioningService::RECONCILIATION_ACTIVE, (string) $active['reconciliation_state']);
        $test->assertSame(1, $node->effectCount('provision'), 'Retry duplicated the remote client effect');
        $test->assertCount(1, $telegram->transport->calls(), 'Retry emitted duplicate access-ready notifications');
    });

    $suite->test('T10-STALE-RESPONSE older provision response cannot overwrite newer revoke intent', static function (TestContext $test) use ($seedProvisioning, $service): void {
        $fixture = $seedProvisioning($test);
        $now = time();
        $node = new StatefulFakeThreeXUi();
        $telegram = new FakeTelegram();
        $mutated = false;
        $staleWorker = $service($node, $telegram, $now, static function (array $lease) use (&$mutated, $fixture, &$now): void {
            if ($mutated) {
                return;
            }
            $mutated = true;
            $fixture['pdo']->prepare('UPDATE subscriptions SET status="expired",revocation_pending_at=? WHERE id=1')->execute([date('Y-m-d H:i:s', $now)]);
            $fixture['pdo']->prepare(
                'UPDATE vpn_accesses
                 SET desired_state=?,desired_version=desired_version+1,reconciliation_state=?,next_attempt_at=?
                 WHERE id=?'
            )->execute([
                ProvisioningService::DESIRED_REVOKED,
                ProvisioningService::RECONCILIATION_REVOCATION_PENDING,
                date('Y-m-d H:i:s', $now),
                (int) $lease['access_id'],
            ]);
        });
        $staleWorker->provisionOrder($fixture['order_id']);
        $stale = $fixture['pdo']->query('SELECT * FROM vpn_accesses')->fetch(PDO::FETCH_ASSOC);
        $test->assertSame(0, (int) $stale['applied_version']);
        $test->assertSame(2, (int) $stale['desired_version']);
        $test->assertSame(ProvisioningService::DESIRED_REVOKED, (string) $stale['desired_state']);
        $test->assertSame(ProvisioningService::RECONCILIATION_REVOCATION_PENDING, (string) $stale['reconciliation_state']);

        $healthy = $service($node, $telegram, $now);
        $result = $healthy->reconcilePending();
        $revoked = $fixture['pdo']->query('SELECT * FROM vpn_accesses')->fetch(PDO::FETCH_ASSOC);
        $test->assertSame(1, $result['applied']);
        $test->assertSame(2, (int) $revoked['applied_version']);
        $test->assertSame(ProvisioningService::RECONCILIATION_REVOKED, (string) $revoked['reconciliation_state']);
        $test->assertSame('', (string) $fixture['pdo']->query('SELECT COALESCE(revocation_pending_at,"") FROM subscriptions')->fetchColumn());
    });

    $suite->test('T10-CRASH-LEASE crashed worker is recovered only after lease expiry without duplicate effect', static function (TestContext $test) use ($seedProvisioning, $service): void {
        $fixture = $seedProvisioning($test);
        $now = time();
        $node = new StatefulFakeThreeXUi();
        $telegram = (new FakeTelegram())->reply('sendMessage', ['message_id' => 1011]);
        $crashed = false;
        $worker = $service($node, $telegram, $now, static function () use (&$crashed): void {
            if (!$crashed) {
                $crashed = true;
                throw new RuntimeException('Synthetic worker crash after remote effect');
            }
        });
        $test->expectException(RuntimeException::class, static fn () => $worker->provisionOrder($fixture['order_id']), 'worker crash');
        $leased = $fixture['pdo']->query('SELECT * FROM vpn_accesses')->fetch(PDO::FETCH_ASSOC);
        $test->assertTrue((string) $leased['lease_token'] !== '');
        $test->assertSame(0, (int) $leased['applied_version']);
        $test->assertSame(0, $worker->reconcilePending()['processed'], 'Active lease was stolen before expiry');

        $now += 121;
        $healthy = $service($node, $telegram, $now);
        $recovered = $healthy->reconcilePending();
        $test->assertSame(1, $recovered['applied']);
        $test->assertSame(1, $node->effectCount('provision'), 'Crash recovery duplicated the remote client');
        $test->assertCount(1, $telegram->transport->calls(), 'Crash recovery notification was duplicated');
    });

    $suite->test('T10-REVOKE-RECOVERY unavailable node blocks locally and is revoked after recovery', static function (TestContext $test) use ($seedProvisioning, $service): void {
        $fixture = $seedProvisioning($test);
        $now = time();
        $node = new StatefulFakeThreeXUi();
        $telegram = (new FakeTelegram())->reply('sendMessage', ['message_id' => 1012]);
        $provisioning = $service($node, $telegram, $now);
        $provisioning->provisionOrder($fixture['order_id']);
        $key = (string) $fixture['pdo']->query('SELECT remote_idempotency_key FROM vpn_accesses')->fetchColumn();
        $node->setAvailable(false);

        $test->expectException(RuntimeException::class, static fn () => $provisioning->requestRevocation(1), 'unavailable');
        $pending = $fixture['pdo']->query('SELECT * FROM vpn_accesses')->fetch(PDO::FETCH_ASSOC);
        $test->assertSame('expired', (string) $fixture['pdo']->query('SELECT status FROM subscriptions')->fetchColumn(), 'Public subscription was not blocked fail-safe');
        $test->assertTrue((string) $fixture['pdo']->query('SELECT revocation_pending_at FROM subscriptions')->fetchColumn() !== '');
        $test->assertSame(ProvisioningService::RECONCILIATION_REVOCATION_PENDING, (string) $pending['reconciliation_state']);
        $test->assertTrue($node->isEnabled($key));

        $node->setAvailable(true);
        $now += 3;
        $recovered = $provisioning->reconcilePending();
        $provisioning->reconcilePending();
        $provisioning->reconcilePending();
        $test->assertSame(1, $recovered['applied']);
        $test->assertSame(false, $node->isEnabled($key));
        $test->assertSame(1, $node->effectCount('disable'), 'Repeated reconciliation duplicated revoke effect');
        $test->assertSame('', (string) $fixture['pdo']->query('SELECT COALESCE(revocation_pending_at,"") FROM subscriptions')->fetchColumn());
        $test->assertCount(1, $telegram->transport->calls(), 'Revoke retries duplicated the ready notification');
    });

    $suite->test('T10-PARTIAL-REVOKE subscription stays pending until every required node confirms', static function (TestContext $test) use ($seedProvisioning): void {
        $fixture = $seedProvisioning($test);
        $fixture['pdo']->exec("INSERT INTO vpn_nodes (name,base_url,api_mode,verify_tls,is_active) VALUES ('T10 node 2','https://panel-2.example.test','auto',1,1)");
        $fixture['pdo']->exec("INSERT INTO plan_targets (plan_id,node_id,inbound_ids) VALUES (1,2,'[8]')");
        $now = time();
        $nodes = [1 => new StatefulFakeThreeXUi(), 2 => new StatefulFakeThreeXUi()];
        $telegram = (new FakeTelegram())->reply('sendMessage', ['message_id' => 1013]);
        $provisioning = new ProvisioningService(
            telegram: $telegram->api,
            clientFactory: static fn (array $target): StatefulFakeThreeXUi => $nodes[(int) $target['node_id']],
            clock: static function () use (&$now): int {
                return $now;
            },
        );
        $provisioning->provisionOrder($fixture['order_id']);
        $nodes[2]->setAvailable(false);

        $test->expectException(RuntimeException::class, static fn () => $provisioning->requestRevocation(1), 'unavailable');
        $states = $fixture['pdo']->query('SELECT node_id,reconciliation_state,desired_version,applied_version FROM vpn_accesses ORDER BY node_id')->fetchAll(PDO::FETCH_ASSOC);
        $test->assertSame(ProvisioningService::RECONCILIATION_REVOKED, (string) $states[0]['reconciliation_state']);
        $test->assertSame(ProvisioningService::RECONCILIATION_REVOCATION_PENDING, (string) $states[1]['reconciliation_state']);
        $test->assertTrue((int) $states[1]['desired_version'] > (int) $states[1]['applied_version']);
        $test->assertTrue((string) $fixture['pdo']->query('SELECT revocation_pending_at FROM subscriptions WHERE id=1')->fetchColumn() !== '');

        $nodes[2]->setAvailable(true);
        $now += 3;
        $result = $provisioning->reconcilePending();
        $test->assertSame(1, $result['applied']);
        $test->assertSame(2, (int) $fixture['pdo']->query("SELECT COUNT(*) FROM vpn_accesses WHERE reconciliation_state='revoked' AND applied_version=desired_version")->fetchColumn());
        $test->assertSame('', (string) $fixture['pdo']->query('SELECT COALESCE(revocation_pending_at,"") FROM subscriptions WHERE id=1')->fetchColumn());
        $test->assertSame(1, $nodes[1]->effectCount('disable'));
        $test->assertSame(1, $nodes[2]->effectCount('disable'));
        $test->assertCount(1, $telegram->transport->calls(), 'Partial revoke emitted duplicate ready notifications');
    });

    $suite->test('T10-INVALID-DESIRED-PAYLOAD fails before remote effect and preserves retry work', static function (TestContext $test) use ($seedProvisioning, $service): void {
        $fixture = $seedProvisioning($test);
        $now = time();
        $node = new StatefulFakeThreeXUi();
        $telegram = new FakeTelegram();
        $fixture['pdo']->exec(
            "INSERT INTO subscriptions
             (user_id,plan_id,source_order_id,status,subscription_token,device_limit,traffic_gb,starts_at,expires_at)
             VALUES (1,1,1,'provisioning','t10-invalid-token',2,50,CURRENT_TIMESTAMP,'2030-08-27 10:00:00')"
        );
        $fixture['pdo']->exec(
            "INSERT INTO vpn_accesses
             (subscription_id,node_id,client_email,client_uuid,sub_id,inbound_ids,status,desired_version,applied_version,desired_state,reconciliation_state,desired_payload,remote_idempotency_key,next_attempt_at)
             VALUES (1,1,'invalid','00000000-0000-4000-8000-000000001099','invalid','[7]','pending',1,0,'active','pending','{}','00000000-0000-4000-8000-000000001099',CURRENT_TIMESTAMP)"
        );
        $provisioning = $service($node, $telegram, $now);
        $test->expectException(RuntimeException::class, static fn () => $provisioning->reconcileAccess(1, true), 'desired payload');
        $access = $fixture['pdo']->query('SELECT * FROM vpn_accesses')->fetch(PDO::FETCH_ASSOC);
        $test->assertSame(0, (int) $access['applied_version']);
        $test->assertSame('', (string) ($access['lease_token'] ?? ''));
        $test->assertTrue((string) $access['next_attempt_at'] !== '');
        $test->assertCount(0, $node->calls());
    });
};
