<?php

declare(strict_types=1);

use Vpn\Cabinet\Core\AdminRoutePolicy;
use Vpn\Cabinet\Core\Auth;
use Vpn\Cabinet\Core\CanonicalPath;
use Vpn\Cabinet\Core\Router;
use Vpn\Cabinet\Tests\Framework\TestContext;
use Vpn\Cabinet\Tests\Framework\TestSuite;
use Vpn\Cabinet\Tests\Support\Process;
use Vpn\Cabinet\Tests\Support\TestDatabase;

return static function (TestSuite $suite): void {
    $suite->test('HTTP-BASELINE legacy runner executes with mandatory SQLite blocks', static function (TestContext $test): void {
        $result = Process::run([PHP_BINARY, BASE_PATH . '/tests/run.php'], ['VPN_TEST_REQUIRE_SQLITE' => '1'], 90);
        $test->assertSame(0, $result['exit_code'], trim($result['stderr'] . "\n" . $result['stdout']));
        $test->assertContains('OK:', $result['stdout'], 'Legacy regression runner did not finish');
    });

    $suite->test('AUTH-SESSIONS login regenerates session and auth_epoch revokes it', static function (TestContext $test): void {
        $pdo = TestDatabase::sqlite($test);
        session_id('preloginfixture' . bin2hex(random_bytes(4)));
        session_start();
        $before = session_id();
        $passwordHash = password_hash('test-password-123', PASSWORD_DEFAULT);
        // password_hash is stored in email_accounts, so create the user first.
        $stmt = $pdo->prepare('INSERT INTO users (telegram_id,username,first_name) VALUES (?,?,?)');
        $stmt->execute([900001, 'fixture', 'Fixture']);
        $userId = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO email_accounts (email,user_id,password_hash,verified_at) VALUES (?,?,?,?)')
            ->execute(['user@example.test', $userId, $passwordHash, '2026-08-27 12:00:00']);
        Auth::loginUser($userId);
        $after = session_id();
        $test->assertTrue($after !== '' && $after !== $before, 'Successful login must regenerate session ID');
        $test->assertSame($userId, (int) (Auth::user()['id'] ?? 0), 'Authenticated session did not resolve user');
        $pdo->prepare('UPDATE users SET auth_epoch=auth_epoch+1 WHERE id=?')->execute([$userId]);
        $test->assertSame(null, Auth::user(), 'Changed auth_epoch must revoke the old session');
        session_write_close();
    });

    $suite->test('CSRF POST rejects missing and wrong proof and accepts body/header proof', static function (TestContext $test): void {
        $path = $test->tempDir('vpn-csrf');
        foreach (['valid' => 200, 'header' => 200, 'missing' => 419, 'wrong' => 419] as $scenario => $status) {
            $result = Process::run([PHP_BINARY, BASE_PATH . '/tests/Probes/csrf.php', $scenario, $path]);
            $test->assertSame(0, $result['exit_code'], 'CSRF probe process failed for ' . $scenario . ': ' . $result['stderr']);
            $test->assertContains('STATUS=' . $status, $result['stdout'], 'Unexpected CSRF HTTP status for ' . $scenario);
            $test->assertSame($status === 200, str_contains($result['stdout'], 'CSRF_OK'), 'Unexpected CSRF side effect for ' . $scenario);
        }
    });

    $suite->test('RBAC deny-by-default covers owner operator zero-grant and disabled roles', static function (TestContext $test): void {
        $pdo = TestDatabase::sqlite($test);
        $insert = $pdo->prepare('INSERT INTO admins (username,password_hash,display_name,role,is_active) VALUES (?,?,?,?,?)');
        foreach ([
            ['owner', 'owner', 1],
            ['operator_granted', 'operator', 1],
            ['operator_zero', 'operator', 1],
            ['operator_disabled', 'operator', 0],
        ] as [$username, $role, $active]) {
            $insert->execute([$username, password_hash('test-password-123', PASSWORD_DEFAULT), $username, $role, $active]);
        }
        $admins = $pdo->query('SELECT * FROM admins ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $pdo->prepare("INSERT INTO admin_permissions (admin_id,section_key) VALUES (?,'users')")->execute([(int) $admins[1]['id']]);
        $test->assertTrue(Auth::canAdmin('users', $admins[0]), 'Owner must retain known-section access');
        $test->assertTrue(Auth::canAdmin('users', $admins[1]), 'Exact operator grant must work');
        $test->assertFalse(Auth::canAdmin('payments', $admins[1]), 'Operator grant must not expand to another section');
        $test->assertFalse(Auth::canAdmin('finance', $admins[1]), 'User grant must not expand to finance export');
        $pdo->prepare("INSERT INTO admin_permissions (admin_id,section_key) VALUES (?,'finance')")->execute([(int) $admins[1]['id']]);
        $test->assertTrue(Auth::canAdmin('finance', $admins[1]), 'Exact finance grant must allow the register');
        $test->assertFalse(Auth::canAdmin('users', $admins[2]), 'Zero-grant operator must fail closed');
        $test->assertFalse(Auth::canAdmin('users', $admins[3]), 'Disabled operator must fail closed');
        $test->assertFalse(Auth::canAdmin('unknown', $admins[0]), 'Unknown section must fail closed even for owner');
    });

    $suite->test('ENCODED-PATH canonical route and invalid corpus share one dispatch boundary', static function (TestContext $test): void {
        foreach ([
            '/admin/users/7?tab=keys' => '/admin/users/7',
            '/%61dmin/users/7' => '/admin/users/7',
            '/admin%2fusers/7/' => '/admin/users/7',
        ] as $request => $expected) {
            $path = CanonicalPath::fromRequestUri($request);
            $test->assertSame($expected, $path);
            $test->assertSame('users', AdminRoutePolicy::sectionFor($path));
        }
        foreach (['/admin%252fusers/7', '/admin/%2e%2e/users/7', '/admin%5cusers/7', '/admin//users/7', '//admin/users/7'] as $request) {
            $test->expectException(InvalidArgumentException::class, static fn () => CanonicalPath::fromRequestUri($request));
        }
        $called = 0;
        $router = new Router();
        $router->get('/admin/users/{id}', static function (string $id) use (&$called): void {
            if ($id === '7') {
                $called++;
            }
        });
        $router->dispatch('GET', CanonicalPath::fromRequestUri('/admin%2fusers/7'));
        $test->assertSame(1, $called, 'Router must receive the canonical path used by RBAC');
        $test->assertSame('finance', AdminRoutePolicy::sectionFor('/admin/finance'));
        $test->assertSame('finance', AdminRoutePolicy::sectionFor('/admin/finance/export.csv'));
    });
};
