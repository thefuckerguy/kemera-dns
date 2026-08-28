<?php

declare(strict_types=1);

use Vpn\Cabinet\Core\AdminRoutePolicy;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Http\SubscriptionController;
use Vpn\Cabinet\Tests\Framework\TestContext;
use Vpn\Cabinet\Tests\Framework\TestSuite;
use Vpn\Cabinet\Tests\Support\TestDatabase;
use Vpn\Cabinet\Vpn\Subscription\InvalidSubscriptionFormat;
use Vpn\Cabinet\Vpn\Subscription\SubscriptionNormalizer;
use Vpn\Cabinet\Vpn\Subscription\SubscriptionOutputRenderer;
use Vpn\Cabinet\Vpn\Subscription\SubscriptionRedirectPolicy;
use Vpn\Cabinet\Vpn\Subscription\SubscriptionResponseRuleService;
use Vpn\Cabinet\Vpn\Subscription\SubscriptionTemplateService;

return static function (TestSuite $suite): void {
    $suite->test('T18-GOLDEN Mihomo Sing-box and Xray output remains byte-stable', static function (TestContext $test): void {
        $service = new SubscriptionTemplateService();
        foreach (['mihomo' => 'mihomo.yaml', 'singbox' => 'singbox.json', 'xray' => 'xray.json'] as $format => $fixture) {
            $preview = $service->preview($format, SubscriptionTemplateService::defaultJson($format));
            $expected = (string) file_get_contents(BASE_PATH . '/tests/Golden/subscriptions/' . $fixture);
            $test->assertSame($expected, $preview->body, 'Golden output drifted for ' . $format);
            if ($format !== 'mihomo') {
                $test->assertTrue(is_array(json_decode($preview->body, true, 32, JSON_THROW_ON_ERROR)));
            }
        }
    });

    $suite->test('T18-TEMPLATE validation rejects executable unknown and unsafe listener input', static function (TestContext $test): void {
        $service = new SubscriptionTemplateService();
        $test->expectException(RuntimeException::class, static fn () => $service->preview('mihomo', '{"mixed_port":7890,"proxy_group":"<?php system(1); ?>"}'), 'Исполняемые');
        $test->expectException(RuntimeException::class, static fn () => $service->preview('xray', '{"unknown":true}'), 'Неизвестные поля');
        $test->expectException(RuntimeException::class, static fn () => $service->preview('singbox', '{"listen":"0.0.0.0"}'), 'loopback');
        $normalizer = new SubscriptionNormalizer();
        $test->expectException(RuntimeException::class, static fn () => $normalizer->parse('vless://00000000-0000-4000-8000-000000000018@example.test:443?type=quic'), 'network');
        $xhttp = $normalizer->normalize(['id' => 1, 'plan_name' => 'T18', 'expires_at' => '2030-01-01', 'traffic_gb' => 1], [
            'vless://00000000-0000-4000-8000-000000000018@example.test:443?type=xhttp#XHTTP',
        ]);
        $test->expectException(RuntimeException::class, static fn () => (new SubscriptionOutputRenderer())->render(
            $xhttp,
            'singbox',
            json_decode(SubscriptionTemplateService::defaultJson('singbox'), true, 16, JSON_THROW_ON_ERROR),
        ), 'xhttp');
        $mihomoTransportModel = $normalizer->normalize(['id' => 1, 'plan_name' => 'T18', 'expires_at' => '2030-01-01', 'traffic_gb' => 1], [
            'vless://00000000-0000-4000-8000-000000000018@example.test:443?type=http&path=%2Fh&host=cdn.example.test#HTTP',
            'vless://00000000-0000-4000-8000-000000000019@example.test:443?type=httpupgrade&path=%2Fu&host=cdn.example.test#Upgrade',
        ]);
        $mihomoTransport = (new SubscriptionOutputRenderer())->render(
            $mihomoTransportModel,
            'mihomo',
            json_decode(SubscriptionTemplateService::defaultJson('mihomo'), true, 16, JSON_THROW_ON_ERROR),
        )->body;
        $test->assertContains('http-opts:', $mihomoTransport);
        $test->assertContains('v2ray-http-upgrade: true', $mihomoTransport);
    });

    $suite->test('T18-TEMPLATE versions duplicate save rollback and audit are atomic', static function (TestContext $test): void {
        $pdo = TestDatabase::sqlite($test);
        $pdo->exec("INSERT INTO admins (username,password_hash,display_name,role,is_active) VALUES ('t18-owner','fixture','T18 Owner','owner',1)");
        $service = new SubscriptionTemplateService();
        $v1Json = SubscriptionTemplateService::defaultJson('mihomo');
        $first = $service->saveVersion('t18-mihomo', 'T18 Mihomo', 'mihomo', $v1Json, true, 1, '127.0.0.1');
        $duplicate = $service->saveVersion('t18-mihomo', 'T18 Mihomo', 'mihomo', $v1Json, true, 1, '127.0.0.1');
        $v2 = json_decode($v1Json, true, 16, JSON_THROW_ON_ERROR);
        $v2['mixed_port'] = 7891;
        $second = $service->saveVersion('t18-mihomo', 'T18 Mihomo', 'mihomo', json_encode($v2, JSON_THROW_ON_ERROR), true, 1, '127.0.0.1');
        $rollback = $service->activate('t18-mihomo', 1, 1, '127.0.0.1');

        $test->assertSame(1, $first['version']);
        $test->assertFalse($duplicate['changed']);
        $test->assertSame(2, $second['version']);
        $test->assertTrue($rollback['changed']);
        $test->assertSame(1, (int) $pdo->query("SELECT active_version FROM subscription_template_sets WHERE template_key='t18-mihomo'")->fetchColumn());
        $test->assertSame(2, (int) $pdo->query("SELECT COUNT(*) FROM subscription_template_versions WHERE template_key='t18-mihomo'")->fetchColumn());
        $test->assertSame(3, (int) $pdo->query("SELECT COUNT(*) FROM audit_log WHERE entity_type='subscription_template'")->fetchColumn());

        $pdo->exec("CREATE TRIGGER t18_fail_audit BEFORE INSERT ON audit_log WHEN NEW.entity_id='t18-failing' BEGIN SELECT RAISE(ABORT,'forced audit failure'); END");
        $test->expectException(PDOException::class, static fn () => $service->saveVersion(
            't18-failing',
            'T18 failing',
            'mihomo',
            $v1Json,
            true,
            1,
            '127.0.0.1',
        ), 'forced audit failure');
        $test->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM subscription_template_sets WHERE template_key='t18-failing'")->fetchColumn(), 'Audit failure left a partial template set');
        $test->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM subscription_template_versions WHERE template_key='t18-failing'")->fetchColumn(), 'Audit failure left a partial template version');
    });

    $suite->test('T18-RULE allowlisted context headers redirect and duplicate update are deterministic', static function (TestContext $test): void {
        $pdo = TestDatabase::sqlite($test);
        $pdo->exec("INSERT INTO admins (username,password_hash,display_name,role,is_active) VALUES ('t18-rules','fixture','T18 Rules','owner',1)");
        $templates = new SubscriptionTemplateService();
        $templates->saveVersion('t18-mihomo', 'T18 Mihomo', 'mihomo', SubscriptionTemplateService::defaultJson('mihomo'), true, 1, '127.0.0.1');
        $rules = new SubscriptionResponseRuleService($templates);
        $match = '{"user_agent":["mihomo"],"client_family":["mihomo"],"os_family":["android"],"explicit_format":["mihomo"],"subscription_state":["active"]}';
        $action = '{"generator":"mihomo","template_key":"t18-mihomo","headers":{"Profile-Update-Interval":"6","X-Subscription-Format":"mihomo"},"status":200}';
        $created = $rules->save(null, 't18-mihomo-rule', 'T18 Mihomo', 20, true, $match, $action, null, 1, '127.0.0.1');
        $duplicate = $rules->save($created['id'], 't18-mihomo-rule', 'T18 Mihomo', 20, true, $match, $action, 1, 1, '127.0.0.1');
        $decision = $rules->resolve('mihomo', 'Mihomo/1.19 Android', 'active');
        $test->assertFalse($duplicate['changed']);
        $test->assertSame('mihomo', $decision->format);
        $test->assertSame('t18-mihomo', $decision->templateKey);
        $test->assertSame('6', $decision->headers['Profile-Update-Interval']);
        $test->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM subscription_response_rules WHERE rule_key='t18-mihomo-rule'")->fetchColumn());
        $test->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM audit_log WHERE entity_type='subscription_response_rule'")->fetchColumn());
        $test->assertSame(410, $rules->resolve(null, 'Unknown/1.0', 'inactive')->status, 'Unmatched inactive response lost the legacy 410 status');

        $redirect = $rules->save(null, 't18-expired-support', 'T18 expired support', 5, true,
            '{"subscription_state":["expired"]}',
            '{"headers":{"X-Subscription-Format":"notice"},"status":307,"redirect_destination":"support"}',
            null, 1, '127.0.0.1');
        $test->assertTrue($redirect['changed']);
        $redirectDecision = $rules->resolve(null, 'Unknown/1.0', 'expired');
        $test->assertSame(307, $redirectDecision->status);
        $test->assertSame('support', $redirectDecision->redirectDestination);
        $test->assertSame('https://cabinet.example.test/support', (new SubscriptionRedirectPolicy())->resolve('support', 'token'));

        $before = (int) $pdo->query('SELECT COUNT(*) FROM subscription_response_rules')->fetchColumn();
        $test->expectException(RuntimeException::class, static fn () => $rules->save(null, 't18-bad-header', 'Bad header', 1, true,
            '{"subscription_state":["active"]}', '{"headers":{"Set-Cookie":"bad"}}', null, 1, '127.0.0.1'), 'не разрешён');
        $test->expectException(RuntimeException::class, static fn () => $rules->save(null, 't18-bad-interval', 'Bad interval', 1, true,
            '{"subscription_state":["active"]}', '{"headers":{"Profile-Update-Interval":"0"}}', null, 1, '127.0.0.1'), 'от 1 до 168');
        $test->expectException(RuntimeException::class, static fn () => $rules->save(null, 't18-bad-state', 'Bad state', 1, true,
            '{"subscription_state":["expired"]}', '{"generator":"mihomo","template_key":"t18-mihomo"}', null, 1, '127.0.0.1'), 'subscription_state=active');
        $test->assertSame($before, (int) $pdo->query('SELECT COUNT(*) FROM subscription_response_rules')->fetchColumn(), 'Invalid rule wrote DB state');
        $test->expectException(InvalidSubscriptionFormat::class, static fn () => $rules->resolve('unknown', 'Mihomo Android', 'active'));
    });

    $suite->test('T18-HTTP explicit format preserves duplicate device semantics and invalid input has no side effect', static function (TestContext $test): void {
        $pdo = TestDatabase::sqlite($test);
        $pdo->exec("INSERT INTO admins (username,password_hash,display_name,role,is_active) VALUES ('t18-http','fixture','T18 HTTP','owner',1)");
        $pdo->exec("INSERT INTO users (telegram_id,username,first_name) VALUES (980018,'t18_http','T18')");
        $pdo->exec("INSERT INTO plans (code,name,duration_days,device_limit,traffic_gb,is_active) VALUES ('t18-http','T18 HTTP',30,2,100,1)");
        $pdo->exec("INSERT INTO orders (public_id,user_id,plan_id,provider,amount,currency,status,idempotency_key,paid_at) VALUES ('t18-http-order',1,1,'yookassa',100,'RUB','paid','00000000-0000-4000-8000-000000000018','2026-08-28 10:00:00')");
        $pdo->exec("INSERT INTO subscriptions (user_id,plan_id,source_order_id,status,subscription_token,device_limit,traffic_gb,starts_at,expires_at) VALUES (1,1,1,'active','t18-http-token',2,100,'2026-08-28 10:00:00','2030-01-01 10:00:00')");
        $pdo->exec("INSERT INTO vpn_nodes (name,base_url,api_mode,verify_tls,is_active) VALUES ('T18 node','https://panel.example.test','auto',1,1)");
        $link = 'vless://00000000-0000-4000-8000-000000000018@vpn.example.test:443?encryption=none&security=tls&sni=vpn.example.test&type=tcp#T18';
        $insertAccess = $pdo->prepare("INSERT INTO vpn_accesses (subscription_id,node_id,client_email,client_uuid,sub_id,inbound_ids,raw_links,status) VALUES (1,1,'t18','00000000-0000-4000-8000-000000000018','t18','[1]',?,'active')");
        $insertAccess->execute([json_encode([$link], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]);
        $templates = new SubscriptionTemplateService();
        $templates->saveVersion('t18-http-mihomo', 'T18 HTTP Mihomo', 'mihomo', SubscriptionTemplateService::defaultJson('mihomo'), true, 1, '127.0.0.1');
        $rules = new SubscriptionResponseRuleService($templates);
        $rules->save(null, 't18-http-explicit', 'T18 HTTP explicit', 1, true,
            '{"explicit_format":["mihomo"],"subscription_state":["active"]}',
            '{"generator":"mihomo","template_key":"t18-http-mihomo","headers":{"X-Subscription-Format":"mihomo"},"status":200}',
            null, 1, '127.0.0.1');

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['HTTP_USER_AGENT'] = 'Mihomo/1.19 Android';
        $_SERVER['HTTP_X_HWID'] = 't18-stable-device';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        Config::set('subscriptions.device_id_headers', ['x-hwid']);
        $_GET = ['format' => 'mihomo'];
        $controller = new SubscriptionController(responseRules: $rules);
        ob_start();
        $controller->show('t18-http-token');
        $first = (string) ob_get_clean();
        ob_start();
        $controller->show('t18-http-token');
        $second = (string) ob_get_clean();
        $test->assertSame($first, $second, 'Duplicate GET changed generated output');
        $test->assertContains('mixed-port: 7890', $first, 'Unexpected T18 HTTP body: ' . mb_substr($first, 0, 300));
        $test->assertContains('type: "vless"', $first);
        $test->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM device_registrations')->fetchColumn(), 'Duplicate GET occupied another device slot');

        $_SERVER['REQUEST_METHOD'] = 'HEAD';
        $_SERVER['HTTP_X_HWID'] = 't18-head-device';
        ob_start();
        $controller->show('t18-http-token');
        $head = (string) ob_get_clean();
        $test->assertSame('', $head, 'HEAD returned a generated body');
        $test->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM device_registrations')->fetchColumn(), 'HEAD occupied a device slot');

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['HTTP_X_HWID'] = 't18-stable-device';
        $_GET = ['format' => ['mihomo']];
        http_response_code(200);
        ob_start();
        $controller->show('t18-http-token');
        $invalid = (string) ob_get_clean();
        $test->assertSame(400, http_response_code());
        $test->assertContains('format должен быть строкой', $invalid);
        $test->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM device_registrations')->fetchColumn(), 'Invalid format had a device side effect');
        $_GET = [];
        unset($_SERVER['HTTP_X_HWID']);
    });

    $suite->test('T18-RBAC subscription format admin routes stay in the vpn permission section', static function (TestContext $test): void {
        foreach ([
            '/admin/subscription-formats',
            '/admin/subscription-formats/templates',
            '/admin/subscription-formats/templates/mihomo-default/1/activate',
            '/admin/subscription-formats/rules',
            '/admin/subscription-formats/rules/preview',
        ] as $path) {
            $test->assertSame('vpn', AdminRoutePolicy::sectionFor($path));
        }
    });
};
