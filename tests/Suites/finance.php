<?php

declare(strict_types=1);

use Vpn\Cabinet\Payment\FinanceCsvExporter;
use Vpn\Cabinet\Payment\FinancialRegisterService;
use Vpn\Cabinet\Payment\FinancialStateModel;
use Vpn\Cabinet\Tests\Framework\TestContext;
use Vpn\Cabinet\Tests\Framework\TestSuite;
use Vpn\Cabinet\Tests\Support\Process;
use Vpn\Cabinet\Tests\Support\TestDatabase;

return static function (TestSuite $suite): void {
    /** @return array{pdo:PDO,user_id:int,partner_id:int,plan_id:int,subscription_id:int} */
    $fixture = static function (TestContext $test): array {
        $pdo = TestDatabase::sqlite($test);
        $pdo->exec("INSERT INTO users (telegram_id,username,first_name,last_name,email) VALUES (914001,'+finance_user','Финанс','Тест','finance@example.test')");
        $userId = (int) $pdo->lastInsertId();
        $pdo->exec("INSERT INTO users (telegram_id,username,first_name) VALUES (914002,'partner','Партнёр')");
        $partnerId = (int) $pdo->lastInsertId();
        $pdo->exec("INSERT INTO plans (code,name,duration_days,device_limit,traffic_gb,is_active) VALUES ('t14-plan','T14 plan',30,2,100,1)");
        $planId = (int) $pdo->lastInsertId();
        $purchase = $pdo->prepare(
            'INSERT INTO orders (public_id,user_id,plan_id,provider,amount,currency,status,external_id,idempotency_key,provider_payload,paid_at,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)'
        );
        $purchase->execute([
            't14-purchase', $userId, $planId, 'yookassa', 100, 'rub', 'paid', '=HYPERLINK("https://example.test")',
            't14-purchase-key', '{"status":"succeeded"}', '2026-08-20 10:00:00', '2026-08-20 09:00:00',
        ]);
        $purchaseId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            'INSERT INTO subscriptions (user_id,plan_id,source_order_id,status,subscription_token,device_limit,traffic_gb,starts_at,expires_at) VALUES (?,?,?,"active",?,2,100,?,?)'
        )->execute([$userId, $planId, $purchaseId, 't14-subscription-token', '2026-08-20 10:00:00', '2026-09-20 10:00:00']);
        $subscriptionId = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO referral_campaigns (id,owner_user_id,name,code,is_active) VALUES (?,?,"T14 campaign","T14REF",1)')
            ->execute(['00000000-0000-4000-8000-000000001414', $partnerId]);
        $pdo->prepare(
            'INSERT INTO referral_commissions (order_id,campaign_id,partner_user_id,referred_user_id,amount_rub,commission_percent,status) VALUES (?,?,?,?,10,10,"credited")'
        )->execute([$purchaseId, '00000000-0000-4000-8000-000000001414', $partnerId, $userId]);
        $pdo->prepare(
            'INSERT INTO subscription_renewal_orders (public_id,user_id,subscription_id,plan_id,provider,duration_days,amount,currency,status,external_id,idempotency_key,paid_at,created_at) VALUES (?,?,?,?,"cryptopay",30,5,"usdt","paid","renew-ext","t14-renew-key",?,?)'
        )->execute(['t14-renewal', $userId, $subscriptionId, $planId, '2026-08-21 10:00:00', '2026-08-21 09:00:00']);
        $pdo->prepare(
            'INSERT INTO device_upgrade_orders (public_id,user_id,subscription_id,provider,quantity,target_limit,amount,currency,status,external_id,idempotency_key,provider_payload,created_at) VALUES (?,?,?,"yookassa",1,3,20,"RUB","canceled","device-ext","t14-device-key",?,?)'
        )->execute(['t14-device', $userId, $subscriptionId, '{"canceled_at":"2026-08-22 11:00:00"}', '2026-08-22 09:00:00']);
        $pdo->prepare(
            'INSERT INTO traffic_addon_orders (public_id,user_id,subscription_id,plan_id,addon_type,provider,quantity,unit_gb,amount,currency,status,external_id,idempotency_key,paid_at,created_at) VALUES (?,?,?,? ,"package","yookassa",1,10,30,"RUB","paid","traffic-ext","t14-traffic-key",?,?)'
        )->execute(['t14-traffic', $userId, $subscriptionId, $planId, '2026-08-23 10:00:00', '2026-08-23 09:00:00']);
        $pdo->exec("INSERT INTO catalog_products (code,name,item_type,price_rub) VALUES ('t14-product','T14 product','service',40)");
        $pdo->prepare(
            'INSERT INTO catalog_orders (public_id,user_id,product_code,provider,amount,currency,status,external_id,idempotency_key,provider_payload,paid_at,created_at) VALUES (?,? ,"t14-product","yookassa",40,"EUR","refunded","catalog-ext","t14-catalog-key",?,?,?)'
        )->execute(['t14-catalog', $userId, '{"refunded_at":"2026-08-24 12:00:00"}', '2026-08-24 10:00:00', '2026-08-24 09:00:00']);
        return [
            'pdo' => $pdo,
            'user_id' => $userId,
            'partner_id' => $partnerId,
            'plan_id' => $planId,
            'subscription_id' => $subscriptionId,
        ];
    };

    $suite->test('T14-FINANCE unified DTO includes every payable kind and truthful timestamps', static function (TestContext $test) use ($fixture): void {
        $data = $fixture($test);
        $register = (new FinancialRegisterService($data['pdo']))->paginate([]);
        $test->assertSame(5, $register['total']);
        $test->assertSame(null, $register['totals'], 'Cross-currency totals must not be emitted');
        $rows = array_column($register['rows'], null, 'operation_type');
        $kinds = array_keys($rows);
        sort($kinds);
        $test->assertSame(['catalog', 'device_upgrade', 'purchase', 'subscription_renewal', 'traffic_addon'], $kinds);
        $test->assertSame('purchase:t14-purchase', (string) $rows['purchase']['operation_id']);
        $test->assertSame('orders', (string) $rows['purchase']['source_order']['table']);
        $test->assertSame($data['subscription_id'], (int) $rows['purchase']['source_order']['subscription_id']);
        $test->assertSame('100', (string) $rows['purchase']['gross']);
        $test->assertSame('0', (string) $rows['purchase']['discount']);
        $test->assertSame('10', (string) $rows['purchase']['referral_component']);
        $test->assertSame('2026-08-22 11:00:00', (string) $rows['device_upgrade']['canceled_at']);
        $test->assertSame('2026-08-24 12:00:00', (string) $rows['catalog']['refunded_at']);
        $test->assertSame(FinancialStateModel::REFUND_FULL, (string) $rows['catalog']['refund_status']);
    });

    $suite->test('T14-FINANCE filters pagination and totals stay inside one currency', static function (TestContext $test) use ($fixture): void {
        $data = $fixture($test);
        $service = new FinancialRegisterService($data['pdo']);
        $rub = $service->paginate(['currency' => 'rub']);
        $test->assertSame(3, $rub['total']);
        $test->assertSame('RUB', (string) $rub['totals']['currency']);
        $test->assertSame('150', (string) $rub['totals']['gross']);
        $test->assertSame('10', (string) $rub['totals']['referral_component']);
        $test->assertSame(1, $service->paginate(['external_id' => 'catalog-ext', 'type' => 'catalog'])['total']);
        $test->assertSame(5, $service->paginate(['user' => (string) $data['user_id']])['total']);
        $test->assertSame(1, $service->paginate(['provider' => 'cryptopay', 'status' => 'paid'])['total']);
        $test->assertSame(2, $service->paginate(['date_from' => '2026-08-23', 'date_to' => '2026-08-24'])['total']);

        $insert = $data['pdo']->prepare(
            'INSERT INTO catalog_orders (public_id,user_id,product_code,provider,amount,currency,status,idempotency_key,paid_at,created_at) VALUES (?,? ,"t14-product","yookassa",1,"EUR","paid",?,?,?)'
        );
        for ($index = 0; $index < 26; $index++) {
            $insert->execute(['t14-page-' . $index, $data['user_id'], 't14-page-key-' . $index, '2026-08-25 10:00:00', '2026-08-25 09:' . str_pad((string) $index, 2, '0', STR_PAD_LEFT) . ':00']);
        }
        $page = $service->paginate(['type' => 'catalog', 'currency' => 'EUR', 'per_page' => 25, 'page' => 2]);
        $test->assertSame(27, $page['total']);
        $test->assertSame(2, count($page['rows']));
        $test->assertSame(2, $page['pages']);
        $test->assertSame('66', (string) $page['totals']['gross']);
    });

    $suite->test('T14-FINANCE invalid filters and illegal state transitions fail closed', static function (TestContext $test) use ($fixture): void {
        $data = $fixture($test);
        $service = new FinancialRegisterService($data['pdo']);
        $test->expectException(InvalidArgumentException::class, static fn () => $service->paginate(['date_from' => '2026-02-30']));
        $test->expectException(InvalidArgumentException::class, static fn () => $service->paginate(['date_from' => '2026-08-25', 'date_to' => '2026-08-20']));
        $test->expectException(InvalidArgumentException::class, static fn () => $service->paginate(['type' => 'refund']));
        $test->expectException(InvalidArgumentException::class, static fn () => $service->paginate(['provider' => 'x\' OR 1=1']));
        $test->assertTrue(FinancialStateModel::canTransition(FinancialStateModel::REFUND, FinancialStateModel::REFUND_PENDING, FinancialStateModel::REFUND_PARTIAL));
        $test->assertFalse(FinancialStateModel::canTransition(FinancialStateModel::REFUND, FinancialStateModel::REFUND_NONE, FinancialStateModel::REFUND_FULL));
        $test->expectException(InvalidArgumentException::class, static fn () => FinancialStateModel::assertTransition(FinancialStateModel::CHARGEBACK, FinancialStateModel::CHARGEBACK_NONE, FinancialStateModel::CHARGEBACK_LOST));
        $data['pdo']->exec("UPDATE orders SET status='refunded',provider_payload='{\"refunded_at\":\"2026-08-26 10:00:00\"}' WHERE public_id='t14-purchase'");
        $refunded = $service->paginate(['type' => 'purchase'])['rows'][0];
        $test->assertSame(FinancialStateModel::REFERRAL_REVERSAL_REQUIRED, (string) $refunded['referral_reversal_status']);
        $test->assertSame('credited', (string) $data['pdo']->query('SELECT status FROM referral_commissions')->fetchColumn(), 'T14 must not execute referral reversal');
    });

    $suite->test('T14-FINANCE CSV export blocks formula injection in user and external fields', static function (TestContext $test) use ($fixture): void {
        $data = $fixture($test);
        $rows = (new FinancialRegisterService($data['pdo']))->exportRows([]);
        $stream = fopen('php://temp', 'w+b');
        $count = (new FinanceCsvExporter())->write($stream, $rows);
        rewind($stream);
        $csv = (string) stream_get_contents($stream);
        fclose($stream);
        $test->assertSame(5, $count);
        $test->assertTrue(str_starts_with($csv, "\xEF\xBB\xBFoperation_id,"), 'CSV must be UTF-8 with stable headers');
        $test->assertContains("'+finance_user", $csv, 'Username formula prefix was not neutralized');
        $test->assertContains("'=HYPERLINK", $csv, 'External ID formula prefix was not neutralized');
        $test->assertFalse(str_contains($csv, "\n+finance_user"), 'Dangerous CSV cell remained executable');
    });

    $suite->test('T14-FINANCE CSV download is audited without raw search or external identifiers', static function (TestContext $test): void {
        $databasePath = $test->tempDir('t14-finance-export') . '/export.sqlite';
        $result = Process::run([PHP_BINARY, BASE_PATH . '/tests/Probes/finance-export.php', $databasePath]);
        $test->assertSame(0, $result['exit_code'], trim($result['stderr'] . "\n" . $result['stdout']));
        foreach (['CSV_SAFE=1', 'AUDIT=1', 'AUDIT_ROWS=1', 'AUDIT_HASH=1', 'AUDIT_MINIMIZED=1'] as $expected) {
            $test->assertContains($expected, $result['stdout']);
        }
    });

    $suite->test('T14-FINANCE payments-only operator receives 403 before query export or audit side effects', static function (TestContext $test): void {
        $databasePath = $test->tempDir('t14-finance-denied') . '/denied.sqlite';
        $result = Process::run([PHP_BINARY, BASE_PATH . '/tests/Probes/finance-denied.php', $databasePath]);
        $test->assertSame(0, $result['exit_code'], trim($result['stderr'] . "\n" . $result['stdout']));
        $payload = json_decode(trim($result['stdout']), true, 512, JSON_THROW_ON_ERROR);
        $test->assertSame(403, (int) ($payload['status'] ?? 0));
        $test->assertTrue((bool) ($payload['denied'] ?? false));
        $test->assertSame(0, (int) ($payload['finance_audit_rows'] ?? -1));
    });

    $suite->test('T14-FINANCE admin view renders filters links totals and all operation rows safely', static function (TestContext $test) use ($fixture): void {
        $data = $fixture($test);
        $service = new FinancialRegisterService($data['pdo']);
        $register = $service->paginate(['currency' => 'RUB']);
        $filterOptions = $service->filterOptions();
        $filterError = null;
        ob_start();
        require BASE_PATH . '/views/admin/finance.php';
        $html = (string) ob_get_clean();
        $test->assertContains('/admin/finance/export.csv?', $html);
        $test->assertContains('Финансовый реестр', $html);
        $test->assertContains('Покупка тарифа', $html);
        $test->assertContains('/admin/users/' . $data['user_id'] . '?tab=payments', $html);
        $test->assertContains('150,00 RUB', $html);
        $test->assertContains('для выручки выберите статус «оплачен»', $html);
        $test->assertFalse(str_contains($html, '<script>'), 'Finance view rendered unescaped source data');
    });

    $suite->test('T14-FINANCE permission migration is repeat-safe and preserves deny by default', static function (TestContext $test): void {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE admin_permissions (admin_id INTEGER NOT NULL,section_key TEXT NOT NULL,created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,PRIMARY KEY(admin_id,section_key))');
        $pdo->exec("INSERT INTO admin_permissions (admin_id,section_key) VALUES (1,'payments'),(2,'users')");
        $migration = (string) file_get_contents(BASE_PATH . '/database/migrations/0.3.54_unified_financial_register.sql');
        $pdo->exec($migration);
        $pdo->exec($migration);
        $test->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM admin_permissions WHERE admin_id=1 AND section_key='finance'")->fetchColumn());
        $test->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM admin_permissions WHERE admin_id=2 AND section_key='finance'")->fetchColumn());
        $test->assertFalse(str_contains(strtoupper($migration), 'ON CONFLICT'));
        $test->assertFalse(str_contains(strtoupper($migration), 'AUTOINCREMENT'));
    });
};
