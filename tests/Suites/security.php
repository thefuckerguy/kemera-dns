<?php

declare(strict_types=1);

use Vpn\Cabinet\Core\AdminRoutePolicy;
use Vpn\Cabinet\Core\Auth;
use Vpn\Cabinet\Security\AdminAuditService;
use Vpn\Cabinet\Security\AdminMfaService;
use Vpn\Cabinet\Security\AdminSessionService;
use Vpn\Cabinet\Security\ManagementApiContract;
use Vpn\Cabinet\Tests\Framework\TestContext;
use Vpn\Cabinet\Tests\Framework\TestSuite;
use Vpn\Cabinet\Tests\Support\Process;
use Vpn\Cabinet\Tests\Support\TestDatabase;

return static function (TestSuite $suite): void {
    $suite->test('T19-SESSION registry stores only hashed ID and minimized metadata then revokes idempotently', static function (TestContext $test): void {
        $pdo = TestDatabase::sqlite($test);
        $pdo->exec("INSERT INTO admins (username,password_hash,display_name,role,is_active) VALUES ('t19-session','fixture','T19 Session','owner',1)");
        $now = strtotime('2026-08-28 12:00:00');
        $service = new AdminSessionService($pdo, static function () use (&$now): int { return $now; });
        $rawSession = 'raw-php-session-secret';
        $current = $service->register(1, $rawSession, $now - 60, '203.0.113.77', 'Mozilla/5.0 Chrome/140.0');
        $other = $service->register(1, 'another-session', $now - 120, '2001:db8:abcd:12::7', 'Mozilla/5.0 Firefox/142.0');
        $stored = $pdo->query('SELECT session_id_hash,ip_prefix,user_agent_label FROM admin_sessions WHERE id=' . $pdo->quote($current))->fetch(PDO::FETCH_ASSOC);
        $test->assertSame(hash('sha256', $rawSession), (string) $stored['session_id_hash']);
        $test->assertFalse(str_contains(json_encode($stored, JSON_THROW_ON_ERROR), $rawSession), 'Raw PHP session ID reached the registry');
        $test->assertSame('203.0.113.0/24', $stored['ip_prefix']);
        $test->assertSame('Chrome', $stored['user_agent_label']);
        $test->assertTrue($service->validateAndTouch($current, 1, $rawSession));
        $test->assertFalse($service->revoke(2, $other), 'Session revoke crossed the admin ownership boundary');
        $test->assertTrue($service->validateAndTouch($other, 1, 'another-session'));
        $test->assertTrue($service->revoke(1, $other));
        $test->assertFalse($service->revoke(1, $other), 'Duplicate revoke must be a no-op');
        $test->assertSame(0, $service->revokeOthers(1, $current));
        $test->assertFalse($service->validateAndTouch($other, 1, 'another-session'), 'Revoked session was revived by activity');
        $now += 43201;
        $test->assertFalse($service->validateAndTouch($current, 1, $rawSession), 'Absolute TTL did not expire the session');
        $now += 100 * 86400;
        $test->assertSame(2, $service->pruneExpired(), 'Expired/revoked registry retention cleanup is not repeat-safe');
        $test->assertSame(0, $service->pruneExpired());
    });

    $suite->test('T19-SESSION Auth rejects a DB-revoked current session without touching it', static function (TestContext $test): void {
        $pdo = TestDatabase::sqlite($test);
        $pdo->prepare('INSERT INTO admins (username,password_hash,display_name,role,is_active) VALUES (?,?,?,?,1)')
            ->execute(['t19-auth', password_hash('test-password-123', PASSWORD_DEFAULT), 'T19 Auth', 'owner']);
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        session_id('t19auth' . bin2hex(random_bytes(5)));
        $_SERVER['REMOTE_ADDR'] = '198.51.100.19';
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 Firefox/142.0';
        Auth::loginAdmin(1);
        $registryId = Auth::currentAdminSessionId();
        $test->assertTrue($registryId !== null);
        $test->assertTrue(Auth::hasAdminStepUp(), 'Fresh password login should satisfy the bounded step-up window');
        $_SESSION['_auth_admin_step_up_at'] = time() - 301;
        $test->assertFalse(Auth::hasAdminStepUp(), 'Expired step-up proof remained valid');
        $service = new AdminSessionService($pdo);
        $test->assertTrue($service->revoke(1, (string) $registryId));
        $activityBefore = (string) $pdo->query('SELECT last_activity_at FROM admin_sessions WHERE id=' . $pdo->quote((string) $registryId))->fetchColumn();
        $test->assertSame(null, Auth::admin());
        $activityAfter = (string) $pdo->query('SELECT last_activity_at FROM admin_sessions WHERE id=' . $pdo->quote((string) $registryId))->fetchColumn();
        $test->assertSame($activityBefore, $activityAfter, 'Denied session produced an activity side effect');
        session_write_close();
    });

    $suite->test('T19-MFA invalid setup is retryable; TOTP and recovery codes are one-time', static function (TestContext $test): void {
        $pdo = TestDatabase::sqlite($test);
        $password = 'correct-password-123';
        $pdo->prepare('INSERT INTO admins (username,password_hash,display_name,role,is_active) VALUES (?,?,?,?,1)')
            ->execute(['t19-mfa', password_hash($password, PASSWORD_DEFAULT), 'T19 MFA', 'owner']);
        $now = strtotime('2026-08-28 12:00:00');
        $service = new AdminMfaService($pdo, static function () use (&$now): int { return $now; });
        $setup = $service->beginTotpSetup(1, 'VPN Cabinet Test', 't19-mfa');
        $test->expectException(RuntimeException::class, static fn () => $service->confirmTotpSetup(1, 'invalid'));
        $test->assertFalse($service->isEnabled(1), 'Invalid setup partially enabled MFA');
        $test->assertSame(0, (int) $pdo->query('SELECT auth_epoch FROM admins WHERE id=1')->fetchColumn());
        $setupCode = $service->totpCode($setup['secret'], $now);
        $codes = $service->confirmTotpSetup(1, $setupCode);
        $test->assertCount(10, $codes);
        $test->assertTrue($service->isEnabled(1));
        $test->assertSame(1, (int) $pdo->query('SELECT auth_epoch FROM admins WHERE id=1')->fetchColumn());
        $storedHashes = implode('|', $pdo->query('SELECT code_hash FROM admin_recovery_codes')->fetchAll(PDO::FETCH_COLUMN));
        $test->assertFalse(str_contains($storedHashes, str_replace('-', '', $codes[0])), 'Plaintext recovery code was stored');
        $test->expectException(RuntimeException::class, static fn () => $service->verifySecondFactor(1, $setupCode), 'уже');
        $now += 30;
        $test->assertSame('totp', $service->verifySecondFactor(1, $service->totpCode($setup['secret'], $now)));
        $test->assertSame('recovery', $service->verifySecondFactor(1, $codes[0]));
        $test->expectException(RuntimeException::class, static fn () => $service->verifySecondFactor(1, $codes[0]));
        $replacement = $service->regenerateRecoveryCodes(1);
        $test->expectException(RuntimeException::class, static fn () => $service->verifySecondFactor(1, $codes[1]));
        $admin = $pdo->query('SELECT * FROM admins WHERE id=1')->fetch(PDO::FETCH_ASSOC);
        $test->expectException(RuntimeException::class, static fn () => $service->verifyStepUp($admin, 'wrong-password', $replacement[0]));
        $test->assertSame('recovery', $service->verifyStepUp($admin, $password, $replacement[0]), 'Failed password step-up consumed a recovery code');
        $service->disable(1);
        $test->assertFalse($service->isEnabled(1));
        $test->expectException(RuntimeException::class, static fn () => $service->verifySecondFactor(1, $replacement[1]));
    });

    $suite->test('T19-RECOVERY concurrent use has exactly one winner', static function (TestContext $test): void {
        $pdo = TestDatabase::sqlite($test);
        $pdo->prepare('INSERT INTO admins (username,password_hash,display_name,role,is_active) VALUES (?,?,?,?,1)')
            ->execute(['t19-race', password_hash('test-password-123', PASSWORD_DEFAULT), 'T19 Race', 'owner']);
        $service = new AdminMfaService($pdo);
        $setup = $service->beginTotpSetup(1, 'VPN Cabinet Test', 't19-race');
        $codes = $service->confirmTotpSetup(1, $service->totpCode($setup['secret']));
        $databasePath = (string) $pdo->query('PRAGMA database_list')->fetch(PDO::FETCH_ASSOC)['file'];
        $directory = $test->tempDir('t19-recovery-race');
        $barrier = $directory . '/barrier.log';
        $calls = $directory . '/calls.log';
        $commands = [];
        foreach (['worker-a', 'worker-b'] as $worker) {
            $commands[] = [PHP_BINARY, BASE_PATH . '/tests/Probes/concurrency-worker.php', 't19-recovery', $databasePath, $barrier, $calls, $worker, $codes[0]];
        }
        foreach (Process::runConcurrent($commands, 30) as $result) {
            $test->assertSame(0, $result['exit_code'], trim($result['stderr']));
            $test->assertContains('OK t19-recovery', $result['stdout']);
        }
        $effects = is_file($calls) ? (file($calls, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [];
        $test->assertSame(1, count(array_filter($effects, static fn (string $line): bool => str_starts_with($line, 'won:'))));
        $test->assertSame(1, count(array_filter($effects, static fn (string $line): bool => str_starts_with($line, 'denied:'))));
        $test->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM admin_recovery_codes WHERE used_at IS NOT NULL')->fetchColumn());
    });

    $suite->test('T19-AUDIT filters read model and CSV sanitize actor data', static function (TestContext $test): void {
        $pdo = TestDatabase::sqlite($test);
        $pdo->exec("INSERT INTO admins (username,password_hash,display_name,role,is_active) VALUES ('t19-audit','fixture','=Injected','owner',1)");
        $service = new AdminAuditService($pdo);
        $service->record(1, 'admin.session.revoke', 'admin_session', 'session-1', [], null, 'success', '192.0.2.1', 'corr_success');
        $service->record(1, 'audit.export', 'audit_log', null, ['reason' => 'missing_permission'], null, 'denied', '192.0.2.1', 'corr_denied');
        $register = $service->paginate(['result' => 'denied', 'action' => 'audit.', 'per_page' => 25]);
        $test->assertSame(1, $register['total']);
        $test->assertSame('corr_denied', $register['rows'][0]['correlation_id']);
        $stream = fopen('php://temp', 'w+b');
        $test->assertSame(2, $service->writeCsv($stream, $service->exportRows([])));
        rewind($stream);
        $csv = (string) stream_get_contents($stream);
        fclose($stream);
        $test->assertContains("'=Injected", $csv, 'CSV formula injection guard is missing');
        $test->assertFalse(str_contains($csv, 'missing_permission'), 'Audit context leaked into the CSV contract');
    });

    $suite->test('T19-AUDIT export requires its own grant and denial is audited', static function (TestContext $test): void {
        $pdo = TestDatabase::sqlite($test);
        $pdo->prepare('INSERT INTO admins (username,password_hash,display_name,role,is_active) VALUES (?,?,?,?,1)')
            ->execute(['t19-operator', password_hash('test-password-123', PASSWORD_DEFAULT), 'T19 Operator', 'operator']);
        $pdo->exec("INSERT INTO admin_permissions (admin_id,section_key) VALUES (1,'audit')");
        $admin = $pdo->query('SELECT * FROM admins WHERE id=1')->fetch(PDO::FETCH_ASSOC);
        $test->assertTrue(Auth::canAdmin('audit', $admin));
        $test->assertFalse(Auth::canAdmin('audit_export', $admin));
        $test->assertSame('audit', AdminRoutePolicy::sectionFor('/admin/audit/export.csv'));
        $result = Process::run([
            PHP_BINARY,
            BASE_PATH . '/tests/Probes/t19-audit-denied.php',
            (string) $pdo->query('PRAGMA database_list')->fetch(PDO::FETCH_ASSOC)['file'],
            $test->tempDir('t19-audit-session'),
            '1',
        ]);
        $test->assertSame(0, $result['exit_code'], trim($result['stderr']));
        $test->assertContains('STATUS=403 DENIED_AUDIT=1', $result['stdout']);
    });

    $suite->test('T19-API contract is versioned scoped expiring hashed and remains route-closed', static function (TestContext $test): void {
        $pdo = TestDatabase::sqlite($test);
        $test->assertSame('v1', ManagementApiContract::VERSION);
        $test->assertSame(['audit:read', 'users:read'], ManagementApiContract::normalizeScopes(['users:read', 'audit:read', 'users:read']));
        $test->expectException(InvalidArgumentException::class, static fn () => ManagementApiContract::normalizeScopes(['users:write']));
        ManagementApiContract::validateExpiry(1000, 1000 + 86400);
        $test->expectException(InvalidArgumentException::class, static fn () => ManagementApiContract::validateExpiry(1000, 1000 + ManagementApiContract::MAX_TTL_SECONDS + 1));
        ManagementApiContract::validateRateLimit(60);
        $plaintext = ManagementApiContract::KEY_PREFIX . str_repeat('A', 43);
        $test->assertSame(64, strlen(ManagementApiContract::keyHash($plaintext)));
        $test->assertFalse(str_contains((string) file_get_contents(BASE_PATH . '/public/index.php'), '/api/v1'), 'Contract-first T19 unexpectedly exposed an API route');
        $test->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM management_api_keys')->fetchColumn(), 'Fresh install issued an API key automatically');
    });
};
