<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Tests\Support;

use PDO;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Tests\Fakes\BarrierStatefulFakeThreeXUi;
use Vpn\Cabinet\Tests\Framework\TestContext;
use Vpn\Cabinet\Tests\Framework\TestSuite;
use Vpn\Cabinet\Vpn\ProvisioningService;

final class RevokeConcurrencyContract
{
    /** @param callable(TestContext):PDO $databaseFactory */
    public static function register(TestSuite $suite, string $engine, callable $databaseFactory): void
    {
        $label = strtoupper($engine);
        $suite->test(
            'T10-' . $label . ' deterministic two-process revoke contract scenarios 1-5',
            static function (TestContext $test) use ($engine, $databaseFactory): void {
                $pdo = $databaseFactory($test);
                self::parallelWinner($test, $pdo, $engine);
                self::hungLeaseTakeover($test, $pdo, $engine);
                self::crashAfterRemoteSuccess($test, $pdo, $engine);
                self::partialMultiNode($test, $pdo, $engine);
                self::staleResponseFence($test, $pdo, $engine);
            },
        );
    }

    private static function parallelWinner(TestContext $test, PDO $pdo, string $engine): void
    {
        $fixture = self::seed($pdo, $engine . '-scenario-1', 1);
        $paths = self::paths($test, $engine . '-scenario-1');
        BarrierStatefulFakeThreeXUi::initialize($paths['state'], $fixture['clients']);
        $results = Process::runConcurrent([
            self::command($fixture['locator'], $paths, 'worker-a', 'parallel'),
            self::command($fixture['locator'], $paths, 'worker-b', 'parallel'),
        ], 30);
        self::assertWorkers($test, $results, 'parallel');
        foreach ($results as $result) {
            $test->assertContains('"reconciliation_state":"revoked"', $result['stdout'], 'Scenario 1 worker did not observe terminal local state');
        }
        $state = BarrierStatefulFakeThreeXUi::state($paths['state']);
        $test->assertSame(1, self::count($state['calls'], 'disable'), 'Scenario 1 had more than one remote revoke call');
        $test->assertSame(1, self::count($state['effects'], 'disable'), 'Scenario 1 had more than one effective remote revoke');
        self::assertTerminal($test, $pdo, $fixture, 'revoked', 'Scenario 1');
        $access = self::access($pdo, $fixture['access_ids'][0]);
        $test->assertSame(1, (int) $access['attempt'], 'Scenario 1 loser acquired a lease');
    }

    private static function hungLeaseTakeover(TestContext $test, PDO $pdo, string $engine): void
    {
        $fixture = self::seed($pdo, $engine . '-scenario-2', 1);
        $paths = self::paths($test, $engine . '-scenario-2');
        BarrierStatefulFakeThreeXUi::initialize($paths['state'], $fixture['clients']);
        $results = Process::runConcurrent([
            self::command($fixture['locator'], $paths, 'worker-a', 'hung-handoff'),
            self::command($fixture['locator'], $paths, 'worker-b', 'hung-handoff'),
        ], 30);
        self::assertWorkers($test, $results, 'hung-handoff');
        $test->assertContains('"processed":0', $results[1]['stdout'], 'Scenario 2 active lease was stolen before expiry');
        $state = BarrierStatefulFakeThreeXUi::state($paths['state']);
        $test->assertSame(2, self::count($state['calls'], 'disable'), 'Scenario 2 did not exercise stale-owner and takeover calls');
        $test->assertSame(1, self::count($state['effects'], 'disable'), 'Scenario 2 duplicated the effective remote revoke');
        self::assertTerminal($test, $pdo, $fixture, 'revoked', 'Scenario 2');
        $access = self::access($pdo, $fixture['access_ids'][0]);
        $test->assertSame(2, (int) $access['attempt'], 'Scenario 2 did not transfer the expired lease exactly once');
    }

    private static function crashAfterRemoteSuccess(TestContext $test, PDO $pdo, string $engine): void
    {
        $fixture = self::seed($pdo, $engine . '-scenario-3', 1);
        $paths = self::paths($test, $engine . '-scenario-3');
        BarrierStatefulFakeThreeXUi::initialize($paths['state'], $fixture['clients']);
        $crash = Process::run(self::command($fixture['locator'], $paths, 'worker-a', 'crash-after-effect'));
        $test->assertSame(70, $crash['exit_code'], 'Scenario 3 worker did not crash after remote success');
        $leased = self::access($pdo, $fixture['access_ids'][0]);
        $test->assertTrue((string) $leased['lease_token'] !== '', 'Scenario 3 crash did not preserve lease evidence');
        $test->assertSame(1, (int) $leased['applied_version'], 'Scenario 3 crash falsely finalized local state');
        $test->assertSame(ProvisioningService::RECONCILIATION_REVOCATION_PENDING, (string) $leased['reconciliation_state']);
        $pdo->prepare('UPDATE vpn_accesses SET lease_until=? WHERE id=?')
            ->execute([Database::after('-1 second'), $fixture['access_ids'][0]]);
        $recovery = Process::run(self::command($fixture['locator'], $paths, 'worker-b', 'crash-recover'));
        self::assertWorkers($test, [$recovery], 'crash-recover');
        $state = BarrierStatefulFakeThreeXUi::state($paths['state']);
        $test->assertSame(2, self::count($state['calls'], 'disable'), 'Scenario 3 recovery call budget changed');
        $test->assertSame(1, self::count($state['effects'], 'disable'), 'Scenario 3 repeated the destructive remote effect');
        self::assertTerminal($test, $pdo, $fixture, 'revoked', 'Scenario 3');
    }

    private static function partialMultiNode(TestContext $test, PDO $pdo, string $engine): void
    {
        $fixture = self::seed($pdo, $engine . '-scenario-4', 3);
        $paths = self::paths($test, $engine . '-scenario-4');
        $middleNode = $fixture['node_ids'][1];
        BarrierStatefulFakeThreeXUi::initialize(
            $paths['state'],
            $fixture['clients'],
            [$middleNode . ':disable' => ['timeout_before']],
        );
        $first = Process::run(self::command($fixture['locator'], $paths, 'worker-a', 'multi-node-first'));
        self::assertWorkers($test, [$first], 'multi-node-first');
        $rows = self::accesses($pdo, $fixture['access_ids']);
        $test->assertSame(ProvisioningService::RECONCILIATION_REVOKED, (string) $rows[0]['reconciliation_state'], 'Scenario 4 node A did not revoke');
        $test->assertSame(ProvisioningService::RECONCILIATION_REVOCATION_PENDING, (string) $rows[1]['reconciliation_state'], 'Scenario 4 node B timeout was not retained');
        $test->assertTrue((int) $rows[1]['desired_version'] > (int) $rows[1]['applied_version'], 'Scenario 4 node B lost retry work');
        $test->assertSame(ProvisioningService::RECONCILIATION_REVOKED, (string) $rows[2]['reconciliation_state'], 'Scenario 4 node C did not revoke after node B timeout');
        $subscription = self::subscription($pdo, $fixture['subscription_id']);
        $test->assertSame('expired', (string) $subscription['status'], 'Scenario 4 public access was reactivated');
        $test->assertTrue((string) $subscription['revocation_pending_at'] !== '', 'Scenario 4 lost partial revocation marker');

        $pdo->prepare('UPDATE vpn_accesses SET next_attempt_at=? WHERE id=?')
            ->execute([Database::after('-1 second'), $fixture['access_ids'][1]]);
        $recovery = Process::run(self::command($fixture['locator'], $paths, 'worker-b', 'multi-node-recover'));
        self::assertWorkers($test, [$recovery], 'multi-node-recover');
        $state = BarrierStatefulFakeThreeXUi::state($paths['state']);
        $test->assertSame(4, self::count($state['calls'], 'disable'), 'Scenario 4 remote call pattern is not A/B-timeout/C/B-retry');
        $test->assertSame(3, self::count($state['effects'], 'disable'), 'Scenario 4 effective revoke count is not one per node');
        self::assertTerminal($test, $pdo, $fixture, 'revoked', 'Scenario 4');
    }

    private static function staleResponseFence(TestContext $test, PDO $pdo, string $engine): void
    {
        $fixture = self::seed($pdo, $engine . '-scenario-5', 1);
        $paths = self::paths($test, $engine . '-scenario-5');
        BarrierStatefulFakeThreeXUi::initialize($paths['state'], $fixture['clients']);
        $results = Process::runConcurrent([
            self::command($fixture['locator'], $paths, 'worker-a', 'stale-response'),
            self::command($fixture['locator'], $paths, 'worker-b', 'stale-response'),
        ], 30);
        self::assertWorkers($test, $results, 'stale-response');
        $test->assertContains('"stale":1', $results[0]['stdout'], 'Scenario 5 old worker response was not fenced as stale');
        $state = BarrierStatefulFakeThreeXUi::state($paths['state']);
        $test->assertSame(1, self::count($state['calls'], 'disable'), 'Scenario 5 stale revoke call count changed');
        $test->assertSame(1, self::count($state['calls'], 'delete'), 'Scenario 5 newer desired delete was not reconciled once');
        $test->assertSame(1, self::count($state['effects'], 'disable'), 'Scenario 5 disable effect count changed');
        $test->assertSame(1, self::count($state['effects'], 'delete'), 'Scenario 5 delete effect count changed');
        self::assertTerminal($test, $pdo, $fixture, 'deleted', 'Scenario 5');
        $clientKey = $fixture['node_ids'][0] . ':' . $fixture['clients'][0]['key'];
        $test->assertFalse(isset($state['clients'][$clientKey]), 'Scenario 5 stale response recreated remote access');
    }

    /** @return array{locator:string,subscription_id:int,node_ids:list<int>,access_ids:list<int>,clients:list<array{node_id:int,key:string,email:string,enabled:bool}>} */
    private static function seed(PDO $pdo, string $label, int $nodeCount): array
    {
        $suffix = substr(hash('sha256', $label . ':' . microtime(true) . ':' . random_bytes(8)), 0, 16);
        $pdo->prepare('INSERT INTO users (telegram_id,username,first_name) VALUES (?,?,?)')
            ->execute([random_int(100000000, 900000000), 't10_' . $suffix, 'T10 Revoke']);
        $userId = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO plans (code,name,duration_days,device_limit,traffic_gb,is_active) VALUES (?,?,?,?,?,1)')
            ->execute(['t10-' . $suffix, 'T10 ' . $label, 30, 2, 50]);
        $planId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            'INSERT INTO orders (public_id,user_id,plan_id,provider,amount,currency,status,idempotency_key,paid_at)
             VALUES (?,?,?,"yookassa",100,"RUB","paid",?,?)'
        )->execute(['t10-order-' . $suffix, $userId, $planId, 't10-key-' . $suffix, Database::now()]);
        $orderId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            'INSERT INTO subscriptions
             (user_id,plan_id,source_order_id,status,subscription_token,device_limit,traffic_gb,starts_at,expires_at,provisioned_at,revocation_pending_at)
             VALUES (?,?,?,"expired",?,2,50,?,?,?,?)'
        )->execute([
            $userId,
            $planId,
            $orderId,
            hash('sha256', 'subscription-' . $suffix),
            '2026-01-01 00:00:00',
            '2026-08-27 00:00:00',
            '2026-01-01 00:00:00',
            Database::now(),
        ]);
        $subscriptionId = (int) $pdo->lastInsertId();
        $nodeIds = [];
        $accessIds = [];
        $clients = [];
        for ($index = 0; $index < $nodeCount; $index++) {
            $pdo->prepare(
                'INSERT INTO vpn_nodes (name,base_url,api_mode,verify_tls,is_active) VALUES (?,? ,"auto",1,1)'
            )->execute(['T10 node ' . $suffix . '-' . $index, 'https://node-' . $suffix . '-' . $index . '.example.test']);
            $nodeId = (int) $pdo->lastInsertId();
            $nodeIds[] = $nodeId;
            $pdo->prepare('INSERT INTO plan_targets (plan_id,node_id,inbound_ids) VALUES (?,?,?)')
                ->execute([$planId, $nodeId, json_encode([7 + $index], JSON_THROW_ON_ERROR)]);
            $hex = substr(hash('sha256', $label . ':client:' . $index), 0, 32);
            $uuid = substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-4' . substr($hex, 13, 3)
                . '-8' . substr($hex, 17, 3) . '-' . substr($hex, 20, 12);
            $email = 't10_' . $suffix . '_' . $index;
            $pdo->prepare(
                'INSERT INTO vpn_accesses
                 (subscription_id,node_id,client_email,client_uuid,sub_id,inbound_ids,raw_links,status,
                  desired_version,applied_version,desired_state,reconciliation_state,desired_fingerprint,
                  remote_idempotency_key,next_attempt_at)
                 VALUES (?,?,?,?,?,?,?,"pending",2,1,"revoked","revocation_pending",?,?,?)'
            )->execute([
                $subscriptionId,
                $nodeId,
                $email,
                $uuid,
                'sub-' . substr($hex, 0, 16),
                json_encode([7 + $index], JSON_THROW_ON_ERROR),
                json_encode(['vless://' . $uuid . '@vpn.example.test:443'], JSON_THROW_ON_ERROR),
                hash('sha256', ProvisioningService::DESIRED_REVOKED . ':' . $uuid),
                $uuid,
                Database::after('-1 second'),
            ]);
            $accessIds[] = (int) $pdo->lastInsertId();
            $clients[] = ['node_id' => $nodeId, 'key' => $uuid, 'email' => $email, 'enabled' => true];
        }
        $locator = Database::isSqlite()
            ? (string) $pdo->query('PRAGMA database_list')->fetch(PDO::FETCH_ASSOC)['file']
            : '-';
        return [
            'locator' => $locator,
            'subscription_id' => $subscriptionId,
            'node_ids' => $nodeIds,
            'access_ids' => $accessIds,
            'clients' => $clients,
        ];
    }

    /** @return array{barrier:string,state:string} */
    private static function paths(TestContext $test, string $label): array
    {
        $directory = $test->tempDir('vpn-t10-revoke-' . preg_replace('/[^a-z0-9-]+/i', '-', $label));
        return ['barrier' => $directory . '/start.barrier', 'state' => $directory . '/remote-state.json'];
    }

    /** @param array{barrier:string,state:string} $paths @return list<string> */
    private static function command(string $locator, array $paths, string $worker, string $mode): array
    {
        return [
            PHP_BINARY,
            BASE_PATH . '/tests/Probes/concurrency-worker.php',
            'revoke-stateful',
            $locator,
            $paths['barrier'],
            $paths['state'],
            $worker,
            $mode,
        ];
    }

    /** @param list<array{exit_code:int,stdout:string,stderr:string}> $results */
    private static function assertWorkers(TestContext $test, array $results, string $mode): void
    {
        foreach ($results as $result) {
            $test->assertSame(0, $result['exit_code'], 'Stateful revoke ' . $mode . ' worker failed: ' . trim($result['stdout'] . ' ' . $result['stderr']));
            $test->assertSame('', trim($result['stderr']), 'Stateful revoke ' . $mode . ' worker wrote stderr');
            $test->assertContains('OK revoke-stateful ' . $mode, $result['stdout']);
        }
    }

    /** @param list<array<string,mixed>> $entries */
    private static function count(array $entries, string $operation): int
    {
        return count(array_filter($entries, static fn (array $entry): bool => ($entry['operation'] ?? '') === $operation));
    }

    /** @param array{subscription_id:int,access_ids:list<int>} $fixture */
    private static function assertTerminal(TestContext $test, PDO $pdo, array $fixture, string $desiredState, string $scenario): void
    {
        $subscription = self::subscription($pdo, $fixture['subscription_id']);
        $test->assertSame('expired', (string) $subscription['status'], $scenario . ' reactivated the subscription');
        $test->assertSame('', (string) ($subscription['revocation_pending_at'] ?? ''), $scenario . ' did not reach terminal subscription state');
        foreach (self::accesses($pdo, $fixture['access_ids']) as $access) {
            $test->assertSame($desiredState, (string) $access['desired_state'], $scenario . ' desired state changed');
            $test->assertSame((int) $access['desired_version'], (int) $access['applied_version'], $scenario . ' versions did not converge');
            $test->assertSame(ProvisioningService::RECONCILIATION_REVOKED, (string) $access['reconciliation_state'], $scenario . ' access is not terminal');
            $test->assertSame('disabled', (string) $access['status'], $scenario . ' access was not blocked locally');
            $test->assertSame('', (string) ($access['lease_token'] ?? ''), $scenario . ' retained a lease');
        }
    }

    /** @return array<string,mixed> */
    private static function subscription(PDO $pdo, int $subscriptionId): array
    {
        $stmt = $pdo->prepare('SELECT * FROM subscriptions WHERE id=?');
        $stmt->execute([$subscriptionId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    /** @return array<string,mixed> */
    private static function access(PDO $pdo, int $accessId): array
    {
        $stmt = $pdo->prepare('SELECT * FROM vpn_accesses WHERE id=?');
        $stmt->execute([$accessId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    /** @param list<int> $accessIds @return list<array<string,mixed>> */
    private static function accesses(PDO $pdo, array $accessIds): array
    {
        return array_map(static fn (int $accessId): array => self::access($pdo, $accessId), $accessIds);
    }
}
