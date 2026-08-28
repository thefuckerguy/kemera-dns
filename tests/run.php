<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

if (getenv('VPN_TEST_REQUIRE_SQLITE') === '1' && !in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    throw new RuntimeException('Required SQLite suite cannot run: pdo_sqlite is missing.');
}

use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\AdminRoutePolicy;
use Vpn\Cabinet\Core\Auth;
use Vpn\Cabinet\Core\CanonicalPath;
use Vpn\Cabinet\Core\Crypto;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Core\Env;
use Vpn\Cabinet\Core\HttpClient;
use Vpn\Cabinet\Core\OutboundUrlPolicy;
use Vpn\Cabinet\Core\Id;
use Vpn\Cabinet\Core\Router;
use Vpn\Cabinet\Core\SettingsService;
use Vpn\Cabinet\Core\StatusLabel;
use Vpn\Cabinet\Core\Web;
use Vpn\Cabinet\Domain\BroadcastService;
use Vpn\Cabinet\Domain\SubscriptionReminderService;
use Vpn\Cabinet\Domain\ReferralService;
use Vpn\Cabinet\Domain\TicketService;
use Vpn\Cabinet\Domain\UserService;
use Vpn\Cabinet\Domain\SupportFaqService;
use Vpn\Cabinet\Domain\BotMenuService;
use Vpn\Cabinet\Domain\BotTextService;
use Vpn\Cabinet\Domain\PromoCodeService;
use Vpn\Cabinet\Domain\PlanOrderService;
use Vpn\Cabinet\Domain\EmailAuthService;
use Vpn\Cabinet\Domain\AutoDemoService;
use Vpn\Cabinet\Domain\SubscriptionNameService;
use Vpn\Cabinet\Http\SubscriptionController;
use Vpn\Cabinet\Http\HealthController;
use Vpn\Cabinet\Http\InstallerController;
use Vpn\Cabinet\Http\WebController;
use Vpn\Cabinet\Vpn\InboundSyncService;
use Vpn\Cabinet\Vpn\ProvisioningService;
use Vpn\Cabinet\Vpn\SubscriptionService;
use Vpn\Cabinet\Vpn\SubscriptionLinkNamer;
use Vpn\Cabinet\Vpn\SubscriptionAdminService;
use Vpn\Cabinet\Vpn\ThreeXUiClient;
use Vpn\Cabinet\Vpn\ExpiredSubscriptionCleanupService;
use Vpn\Cabinet\Vpn\ConnectionActivityService;
use Vpn\Cabinet\Vpn\TrafficResetService;
use Vpn\Cabinet\Payment\YooKassaGateway;
use Vpn\Cabinet\Payment\PaymentService;
use Vpn\Cabinet\Payment\CryptoPayGateway;
use Vpn\Cabinet\Payment\PlanPeriodService;
use Vpn\Cabinet\Payment\SubscriptionRenewalService;
use Vpn\Cabinet\Payment\SberUsdtPricingService;
use Vpn\Cabinet\Payment\TrafficAddonService;
use Vpn\Cabinet\Payment\FinanceMetricsService;
use Vpn\Cabinet\Telegram\BotService;
use Vpn\Cabinet\Telegram\BotAccessGate;
use Vpn\Cabinet\Telegram\TelegramApi;
use Vpn\Cabinet\Backup\BackupService;
use Vpn\Cabinet\Cron\CronRunner;
use Vpn\Cabinet\Health\CronHeartbeatStore;
use Vpn\Cabinet\Health\OperationalHealthService;
use Vpn\Cabinet\Import\LegacyImportService;
use Vpn\Cabinet\Install\BootstrapTokenService;
use Vpn\Cabinet\Install\InvalidBootstrapToken;
use Vpn\Cabinet\Install\InstallationState;
use Vpn\Cabinet\Install\InstallerAccessPolicy;
use Vpn\Cabinet\Queue\JobWorker;
use Vpn\Cabinet\Security\AuthRateLimiter;
use Vpn\Cabinet\Security\RateLimitExceeded;
use Vpn\Cabinet\Update\UpdateService;

// The legacy runner must not leave observability artifacts in the checkout.
Config::set('observability.log_path', '');
$_ENV['OBSERVABILITY_LOG_PATH'] = '';
$_SERVER['OBSERVABILITY_LOG_PATH'] = '';
if (function_exists('putenv')) {
    putenv('OBSERVABILITY_LOG_PATH=');
}

$tests = 0;
$assert = static function (bool $condition, string $message) use (&$tests): void {
    $tests++;
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $message);
    }
};
$renderTemplate = static function (string $template, array $data): string {
    extract($data, EXTR_SKIP);
    ob_start();
    require BASE_PATH . '/views/' . $template . '.php';
    return (string) ob_get_clean();
};

$uuid = Id::uuid();
$assert(preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $uuid) === 1, 'UUID v4 format');
$assert(strlen(Id::token(32)) >= 43, 'secure URL token length');
$assert(Web::escape('<script>') === '&lt;script&gt;', 'HTML escaping');
$assert(StatusLabel::get('paid') === 'оплачен' && StatusLabel::get('ok') === 'успешно', 'interface statuses are translated to Russian');
$assert(SberUsdtPricingService::convertRub(937.50, 93.75) === 10.0, 'RUB price converts to USDT at Sber USD sell rate');
$assert(
    SberUsdtPricingService::rateFromPayload(['data' => [
        ['isoCur' => 'EUR', 'sellValue' => 102.10],
        ['isoCur' => 'USD', 'sellValue' => '93,75'],
    ]]) === 93.75,
    'Sber response parser selects USD sell rate and accepts a decimal comma'
);
$freeNormalizedPeriod = PlanPeriodService::normalizePosted([[
    'duration_days' => '30',
    'price_rub' => '999',
    'price_crypto' => '12',
    'crypto_asset' => 'USDT',
    'is_free' => '1',
]], PlanPeriodService::PURCHASE)[0];
$assert(
    (int) $freeNormalizedPeriod['is_free'] === 1
    && (float) $freeNormalizedPeriod['price_rub'] === 0.0
    && (float) $freeNormalizedPeriod['price_crypto'] === 0.0,
    'explicit free period ignores entered gateway prices'
);

$headRouteCalled = false;
$router = new Router();
$router->get('/head-check', static function () use (&$headRouteCalled): void {
    $headRouteCalled = true;
});
$router->dispatch('HEAD', '/head-check');
$assert($headRouteCalled, 'HEAD request uses GET subscription route');

$canonicalPathMatrix = [
    ['/admin/users/1?tab=keys', '/admin/users/1'],
    ['/%61dmin/users/1', '/admin/users/1'],
    ['/admin%2Fusers/1', '/admin/users/1'],
    ['/admin%2fusers/1', '/admin/users/1'],
    ['/admin/%75sers/1/', '/admin/users/1'],
];
foreach ($canonicalPathMatrix as [$requestUri, $expectedPath]) {
    $canonical = CanonicalPath::fromRequestUri($requestUri);
    $assert(
        $canonical === $expectedPath
        && AdminRoutePolicy::isAdminPath($canonical)
        && AdminRoutePolicy::sectionFor($canonical) === 'users',
        'canonical path, host boundary and RBAC section agree for ' . $requestUri,
    );
}

$invalidPathMatrix = [
    '/admin%252Fusers/1',
    '/admin/%252e%252e/users/1',
    '/admin/%2e%2e/users/1',
    '/admin%5Cusers/1',
    '/admin//users/1',
    '/admin/%00users/1',
    '/admin/%2Gusers/1',
    'admin/users/1',
    '//admin/users/1',
    'https://admin.example.test/admin/users/1',
];
foreach ($invalidPathMatrix as $requestUri) {
    $rejected = false;
    try {
        CanonicalPath::fromRequestUri($requestUri);
    } catch (InvalidArgumentException) {
        $rejected = true;
    }
    $assert($rejected, 'ambiguous or invalid request path is rejected before dispatch: ' . $requestUri);
}

$adminRouteSectionMatrix = [
    '/admin' => 'dashboard',
    '/admin/users/1' => 'users',
    '/admin/jobs/1/retry' => 'payments',
    '/admin/finance/export.csv' => 'finance',
    '/admin/nodes/1' => 'vpn',
    '/admin/tickets/1' => 'support',
    '/admin/bot-settings' => 'content',
    '/admin/catalog' => 'marketing',
    '/admin/settings' => 'system',
    '/admin/staff' => 'staff',
];
foreach ($adminRouteSectionMatrix as $adminPath => $section) {
    $assert(AdminRoutePolicy::sectionFor($adminPath) === $section, 'admin route maps to the expected RBAC section: ' . $adminPath);
}
$assert(AdminRoutePolicy::sectionFor('/admin/users-archive') === 'system', 'admin route prefixes use segment boundaries');

$encodedRouteCalled = false;
$encodedRouter = new Router();
$encodedRouter->get('/admin/users/{id}', static function (string $id) use (&$encodedRouteCalled): void {
    $encodedRouteCalled = $id === '17';
});
$encodedRouter->dispatch('GET', CanonicalPath::fromRequestUri('/admin%2fusers/17?tab=keys'));
$assert($encodedRouteCalled, 'Router receives and matches the same canonical path used by host and RBAC checks');

$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = ['name' => 'Сохранённое значение', 'telegram_token' => 'must-not-be-stored', '_csrf' => 'secret'];
Web::flash('error', 'Проверка сохранения формы');
$assert(Web::old('name') === 'Сохранённое значение', 'failed form retains ordinary input');
$assert(Web::old('telegram_token', '') === '' && Web::old('_csrf', '') === '', 'failed form does not retain secrets');
Web::clearOldInput();
Web::pullFlash();
$_POST = [];
unset($_SERVER['REQUEST_METHOD']);

$assert(
    InstallerAccessPolicy::responseStatus(false, false) === 403
    && InstallerAccessPolicy::responseStatus(true, true) === 404
    && InstallerAccessPolicy::responseStatus(false, true) === 404
    && InstallerAccessPolicy::responseStatus(false, false, true, false) === 404
    && InstallerAccessPolicy::responseStatus(false, false, false, true) === 404,
    'T02 fresh anonymous installer is denied and configured/installed deployments permanently disable web bootstrap',
);
$installationMarkerPath = sys_get_temp_dir() . '/vpn-cabinet-install-marker-' . bin2hex(random_bytes(6));
$installationState = new InstallationState(
    $installationMarkerPath,
    $installationMarkerPath . '.env',
    $installationMarkerPath . '.sqlite',
);
$installationWasInitiallyOpen = !$installationState->isSealed();
$installationState->seal();
$assert(
    $installationWasInitiallyOpen
    && $installationState->isSealed()
    && (((int) fileperms($installationMarkerPath) & 0777) === 0600),
    'T02 mode-0600 installation marker keeps web bootstrap permanently sealed even without .env',
);
@unlink($installationMarkerPath);
$runT02HttpProbe = static function (string $scenario): array {
    if (!function_exists('proc_open')) {
        throw new RuntimeException('T02 HTTP probe requires proc_open in the local test runtime.');
    }
    $process = proc_open(
        [PHP_BINARY, BASE_PATH . '/tests/t02-http-probe.php', $scenario],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        BASE_PATH,
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Unable to start T02 HTTP probe.');
    }
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    $payload = json_decode((string) $stdout, true);
    if ($exitCode !== 0 || !is_array($payload)) {
        throw new RuntimeException('T02 HTTP probe failed: ' . trim((string) $stderr));
    }
    return $payload;
};
$freshInstallerHttp = $runT02HttpProbe('fresh');
$invalidBootstrapHttp = $runT02HttpProbe('invalid-bootstrap');
$assert(
    ($freshInstallerHttp['status'] ?? 0) === 403
    && !empty($freshInstallerHttp['denied'])
    && !empty($freshInstallerHttp['token_field'])
    && empty($freshInstallerHttp['cron_url'])
    && empty($freshInstallerHttp['database_exists'])
    && ($invalidBootstrapHttp['status'] ?? 0) === 403
    && !empty($invalidBootstrapHttp['denied'])
    && empty($invalidBootstrapHttp['cron_url'])
    && empty($invalidBootstrapHttp['database_exists']),
    'T02 actual fresh and invalid-bootstrap HTTP entrypoints return 403 without cron URL or database side effects',
);
$runT05AuthProbe = static function (string $scenario): array {
    if (!function_exists('proc_open')) {
        throw new RuntimeException('T05 HTTP probe requires proc_open in the local test runtime.');
    }
    $process = proc_open(
        [PHP_BINARY, BASE_PATH . '/tests/t05-auth-probe.php', $scenario],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        BASE_PATH,
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Unable to start T05 auth probe.');
    }
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    $payload = json_decode(trim((string) $stdout), true);
    if ($exitCode !== 0 || !is_array($payload)) {
        throw new RuntimeException('T05 auth probe failed: ' . trim((string) $stderr . ' ' . (string) $stdout));
    }
    return $payload;
};
$runT06HealthEntrypoint = static function (): array {
    if (!function_exists('proc_open')) {
        throw new RuntimeException('T06 health entrypoint probe requires proc_open in the local test runtime.');
    }
    $process = proc_open(
        [PHP_BINARY, BASE_PATH . '/tests/t06-health-entrypoint.php'],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        BASE_PATH,
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Unable to start T06 health entrypoint probe.');
    }
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    $payload = json_decode(trim((string) $stdout), true);
    if ($exitCode !== 0 || !is_array($payload)) {
        throw new RuntimeException('T06 health entrypoint probe failed: ' . trim((string) $stderr . ' ' . (string) $stdout));
    }
    return $payload;
};
$t06LiveEntrypoint = $runT06HealthEntrypoint();
$assert(
    ($t06LiveEntrypoint['status'] ?? 0) === 200
    && ($t06LiveEntrypoint['body']['status'] ?? '') === 'healthy'
    && !empty($t06LiveEntrypoint['body']['live'])
    && ($t06LiveEntrypoint['elapsed_ms'] ?? 10000) < 1000
    && empty($t06LiveEntrypoint['secret_leaked']),
    'T06 actual /health/live bypasses an unreachable configured DB and returns bounded secret-free liveness',
);
if (in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    $magicGetProbe = $runT05AuthProbe('get');
    $magicHeadProbe = $runT05AuthProbe('head');
    $magicNoCsrfProbe = $runT05AuthProbe('post-no-csrf');
    $magicPostProbe = $runT05AuthProbe('post-valid');
    $magicReplayProbe = $runT05AuthProbe('post-replay');
    $assert(
        ($magicGetProbe['status'] ?? 0) === 200
        && !empty($magicGetProbe['has_confirmation'])
        && empty($magicGetProbe['used'])
        && ($magicGetProbe['user_id'] ?? -1) === 0
        && ($magicHeadProbe['status'] ?? 0) === 200
        && ($magicHeadProbe['body_bytes'] ?? -1) === 0
        && empty($magicHeadProbe['used']),
        'T05 magic login GET is a no-store confirmation and HEAD is body/side-effect free',
    );
    $assert(
        ($magicNoCsrfProbe['status'] ?? 0) === 419
        && empty($magicNoCsrfProbe['used'])
        && ($magicNoCsrfProbe['user_id'] ?? -1) === 0
        && ($magicPostProbe['status'] ?? 0) === 302
        && !empty($magicPostProbe['used'])
        && ($magicPostProbe['user_id'] ?? 0) > 0
        && !empty($magicPostProbe['session_rotated'])
        && ($magicReplayProbe['status'] ?? 0) === 302
        && !empty($magicReplayProbe['used'])
        && ($magicReplayProbe['user_id'] ?? -1) === 0,
        'T05 magic login POST requires CSRF, rotates the session and consumes a token exactly once',
    );
}
$installerUrlNormalizer = new ReflectionMethod(InstallerController::class, 'normalizeUrl');
$installerUrlNormalizer->setAccessible(true);
$invalidInstallerInputDenied = false;
try {
    $installerUrlNormalizer->invoke(new InstallerController(), 'http://cabinet.example.test/path', 'кабинета');
} catch (RuntimeException) {
    $invalidInstallerInputDenied = true;
}
$assert($invalidInstallerInputDenied, 'T02 web bootstrap rejects a non-HTTPS domain with a path before database side effects');

$bootstrapClock = 1_800_000_000;
$bootstrapRecordPath = sys_get_temp_dir() . '/vpn-cabinet-bootstrap-' . bin2hex(random_bytes(6)) . '.json';
$bootstrapTokens = new BootstrapTokenService(
    $bootstrapRecordPath,
    static function () use (&$bootstrapClock): int {
        return $bootstrapClock;
    },
);
$bootstrapToken = $bootstrapTokens->issue(120);
$activeBootstrapRecord = (string) file_get_contents($bootstrapRecordPath);
$bootstrapCalls = 0;
$invalidBootstrapDenied = false;
try {
    $bootstrapTokens->consume('invalid-bootstrap-value', static function () use (&$bootstrapCalls): void {
        $bootstrapCalls++;
    });
} catch (InvalidBootstrapToken) {
    $invalidBootstrapDenied = true;
}
$assert(
    $invalidBootstrapDenied
    && $bootstrapCalls === 0
    && !str_contains($activeBootstrapRecord, $bootstrapToken)
    && (((int) fileperms($bootstrapRecordPath) & 0777) === 0600),
    'T02 invalid bootstrap is denied without side effects and only a mode-0600 token hash is persisted',
);

$heldBootstrapRecord = fopen($bootstrapRecordPath, 'r+b');
$bootstrapBusyDenied = false;
if ($heldBootstrapRecord !== false && flock($heldBootstrapRecord, LOCK_EX | LOCK_NB)) {
    try {
        $bootstrapTokens->consume($bootstrapToken, static function () use (&$bootstrapCalls): void {
            $bootstrapCalls++;
        });
    } catch (InvalidBootstrapToken) {
        $bootstrapBusyDenied = true;
    } finally {
        flock($heldBootstrapRecord, LOCK_UN);
        fclose($heldBootstrapRecord);
    }
}
$assert($bootstrapBusyDenied && $bootstrapCalls === 0, 'T02 concurrent bootstrap request is denied before installation side effects');

$bootstrapFailedOnce = false;
try {
    $bootstrapTokens->consume($bootstrapToken, static function () use (&$bootstrapCalls): void {
        $bootstrapCalls++;
        throw new RuntimeException('synthetic bootstrap failure');
    });
} catch (RuntimeException $exception) {
    $bootstrapFailedOnce = $exception->getMessage() === 'synthetic bootstrap failure';
}
$bootstrapResult = $bootstrapTokens->consume($bootstrapToken, static function () use (&$bootstrapCalls): string {
    $bootstrapCalls++;
    return 'installed';
});
$duplicateBootstrapDenied = false;
try {
    $bootstrapTokens->consume($bootstrapToken, static function () use (&$bootstrapCalls): void {
        $bootstrapCalls++;
    });
} catch (InvalidBootstrapToken) {
    $duplicateBootstrapDenied = true;
}
$consumedBootstrapRecord = json_decode((string) file_get_contents($bootstrapRecordPath), true);
$assert(
    $bootstrapFailedOnce
    && $bootstrapResult === 'installed'
    && $bootstrapCalls === 2
    && $duplicateBootstrapDenied
    && ($consumedBootstrapRecord['status'] ?? '') === 'consumed'
    && !array_key_exists('token_hash', (array) $consumedBootstrapRecord),
    'T02 bootstrap retries safely after a partial failure and is consumed exactly once after success',
);

$rotatedOldToken = $bootstrapTokens->issue(120);
$rotatedNewToken = $bootstrapTokens->issue(120);
$rotatedOldDenied = false;
try {
    $bootstrapTokens->consume($rotatedOldToken, static fn (): bool => true);
} catch (InvalidBootstrapToken) {
    $rotatedOldDenied = true;
}
$rotatedNewAccepted = $bootstrapTokens->consume($rotatedNewToken, static fn (): bool => true);
$expiringToken = $bootstrapTokens->issue(60);
$bootstrapClock += 61;
$expiredBootstrapDenied = false;
try {
    $bootstrapTokens->consume($expiringToken, static fn (): bool => true);
} catch (InvalidBootstrapToken) {
    $expiredBootstrapDenied = true;
}
$assert($rotatedOldDenied && $rotatedNewAccepted && $expiredBootstrapDenied, 'T02 token rotation revokes the old value and expiry fails closed');
@unlink($bootstrapRecordPath);

$cronLockPath = sys_get_temp_dir() . '/vpn-cabinet-cron-' . bin2hex(random_bytes(6)) . '.lock';
$cronEvents = [];
$cronFailureAttempts = 0;
$cronRunner = new CronRunner([
    'jobs' => static function () use (&$cronEvents): int {
        $cronEvents[] = 'jobs';
        return 2;
    },
    'remote_probe' => static function () use (&$cronEvents, &$cronFailureAttempts): string {
        $cronEvents[] = 'remote';
        $cronFailureAttempts++;
        if ($cronFailureAttempts === 1) {
            throw new RuntimeException('synthetic remote timeout');
        }
        return 'ok';
    },
    'cleanup' => static function () use (&$cronEvents): int {
        $cronEvents[] = 'cleanup';
        return 1;
    },
], $cronLockPath);
$partialCronRun = $cronRunner->run();
$retryCronRun = $cronRunner->run();
$assert(
    !$partialCronRun['busy']
    && ($partialCronRun['results']['jobs'] ?? null) === 2
    && ($partialCronRun['results']['cleanup'] ?? null) === 1
    && ($partialCronRun['errors']['remote_probe'] ?? '') === RuntimeException::class
    && $retryCronRun['errors'] === []
    && ($retryCronRun['results']['remote_probe'] ?? '') === 'ok'
    && $cronEvents === ['jobs', 'remote', 'cleanup', 'jobs', 'remote', 'cleanup'],
    'T02 CLI CronRunner executes fake tasks, isolates partial failure, releases its lock and succeeds on retry',
);

$cronEventsBeforeBusy = count($cronEvents);
$heldCronLock = fopen($cronLockPath, 'c+');
$busyCronRun = ['busy' => false, 'results' => [], 'errors' => []];
if ($heldCronLock !== false && flock($heldCronLock, LOCK_EX | LOCK_NB)) {
    $busyCronRun = $cronRunner->run();
    flock($heldCronLock, LOCK_UN);
    fclose($heldCronLock);
}
$assert($busyCronRun['busy'] && count($cronEvents) === $cronEventsBeforeBusy, 'T02 concurrent cron invocation is a no-op while the CLI lease is held');
@unlink($cronLockPath);

$publicEntrypointSource = (string) file_get_contents(BASE_PATH . '/public/index.php');
$webAuthControllerSource = (string) file_get_contents(BASE_PATH . '/src/Http/WebController.php');
$adminAuthControllerSource = (string) file_get_contents(BASE_PATH . '/src/Http/AdminController.php');
$configSource = (string) file_get_contents(BASE_PATH . '/config/app.php');
$envExampleSource = (string) file_get_contents(BASE_PATH . '/.env.example');
$installerControllerSource = (string) file_get_contents(BASE_PATH . '/src/Http/InstallerController.php');
$installerViewSource = (string) file_get_contents(BASE_PATH . '/views/install.php');
$adminSettingsSource = (string) file_get_contents(BASE_PATH . '/views/admin/settings.php');
$adminControllerT02Source = (string) file_get_contents(BASE_PATH . '/src/Http/AdminController.php');
$cliInstallerSource = (string) file_get_contents(BASE_PATH . '/bin/install.php');
$healthControllerSource = (string) file_get_contents(BASE_PATH . '/src/Http/HealthController.php');
$dashboardSource = (string) file_get_contents(BASE_PATH . '/views/admin/dashboard.php');
$bootstrapSource = (string) file_get_contents(BASE_PATH . '/bootstrap.php');
$invalidCronTasks = 0;
$invalidCronRouter = new Router();
$invalidCronRouter->get('/health', static function () use (&$invalidCronTasks): void {
    $invalidCronTasks++;
});
http_response_code(200);
ob_start();
$invalidCronRouter->dispatch('GET', '/internal/cron/legacy-secret-value');
$invalidCronBody = (string) ob_get_clean();
$invalidCronStatus = http_response_code();
http_response_code(200);
$assert(
    $invalidCronStatus === 404
    && $invalidCronTasks === 0
    && str_contains($invalidCronBody, '404')
    && !str_contains($publicEntrypointSource, '/internal/cron/{secret}')
    && !str_contains($configSource, 'cron_secret')
    && !str_contains($envExampleSource, 'CRON_SECRET'),
    'T02 old and invalid HTTP cron requests have no route, credential or task side effects',
);
$assert(
    str_contains($installerViewSource, 'name="bootstrap_token"')
    && str_contains($installerViewSource, 'type="password"')
    && !str_contains($installerViewSource, 'cronUrl')
    && !str_contains($adminSettingsSource, 'cronUrl')
    && !str_contains($adminControllerT02Source, 'system.cron_secret')
    && !str_contains($cliInstallerSource, 'CRON_SECRET')
    && !str_contains($installerControllerSource, 'CRON_SECRET'),
    'T02 bootstrap token is not reflected and cron bearer-secret is absent from installer, staff UI and CLI configuration',
);
$assert(
    str_contains($publicEntrypointSource, '$router->get(\'/auth/tg/{token}\'')
    && str_contains($publicEntrypointSource, '$router->post(\'/auth/tg/{token}\'')
    && str_contains($webAuthControllerSource, 'Если адрес доступен для регистрации')
    && str_contains($webAuthControllerSource, 'Если аккаунт найден и выбранный способ привязан')
    && str_contains($webAuthControllerSource, "'Неверный email или пароль.'")
    && str_contains($adminAuthControllerSource, "'Неверный логин или пароль.'")
    && str_contains($webAuthControllerSource, 'Web::tooManyRequests($exception->retryAfter())')
    && str_contains($adminAuthControllerSource, 'AuthRateLimiter::ADMIN_LOGIN'),
    'T05 routes and controllers keep generic anti-enumeration responses and apply user/admin limit handling',
);
$assert(
    substr_count($publicEntrypointSource, "'/health/ready'") >= 3
    && substr_count($publicEntrypointSource, "'/health/live'") >= 3
    && str_contains($bootstrapSource, "['/health', '/health/live', '/health/ready', '/metrics']")
    && str_contains($healthControllerSource, "\$payload['ready'] ? 200 : 503")
    && !str_contains($healthControllerSource, "echo 'ok'")
    && !str_contains($dashboardSource, '<small class="positive">Доступны</small>')
    && !str_contains($dashboardSource, '<small class="positive">Подключены</small>'),
    'T06 liveness/readiness routes are explicit and old health/dashboard static green is removed',
);

$envKey = 'VPN_CABINET_TEST_' . strtoupper(bin2hex(random_bytes(6)));
$envPath = sys_get_temp_dir() . '/vpn-cabinet-env-' . bin2hex(random_bytes(6));
file_put_contents($envPath, $envKey . "=loaded-without-putenv\n");
Env::load($envPath);
$assert(Env::string($envKey) === 'loaded-without-putenv', 'environment loading without mandatory putenv');
@unlink($envPath);

if (in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    $rbacMigrationPdo = new PDO('sqlite::memory:');
    $rbacMigrationPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $rbacMigrationPdo->exec('CREATE TABLE admins (id INTEGER PRIMARY KEY,role TEXT NOT NULL,is_active INTEGER NOT NULL)');
    $rbacMigrationPdo->exec('CREATE TABLE admin_permissions (admin_id INTEGER NOT NULL,section_key TEXT NOT NULL,PRIMARY KEY(admin_id,section_key))');
    $rbacMigrationPdo->exec("INSERT INTO admins (id,role,is_active) VALUES (1,'operator',1),(2,'operator',1),(3,'operator',0),(4,'owner',1)");
    $rbacMigrationPdo->exec("INSERT INTO admin_permissions (admin_id,section_key) VALUES (2,'payments')");
    $rbacMigrationSql = (string) file_get_contents(BASE_PATH . '/database/migrations/0.3.43_rbac_deny_default.sql');
    $rbacMigrationPdo->exec($rbacMigrationSql);
    $rbacMigrationPdo->exec($rbacMigrationSql);
    $assert(
        (int) $rbacMigrationPdo->query('SELECT COUNT(*) FROM admin_permissions WHERE admin_id=1')->fetchColumn() === 8
        && (int) $rbacMigrationPdo->query('SELECT COUNT(*) FROM admin_permissions WHERE admin_id=2')->fetchColumn() === 1
        && (int) $rbacMigrationPdo->query('SELECT COUNT(*) FROM admin_permissions WHERE admin_id=3')->fetchColumn() === 8
        && (int) $rbacMigrationPdo->query('SELECT COUNT(*) FROM admin_permissions WHERE admin_id=4')->fetchColumn() === 0,
        '0.3.43 RBAC migration materializes only legacy implicit operator grants and is repeat-safe on SQLite',
    );

    $t04MigrationPdo = new PDO('sqlite::memory:');
    $t04MigrationPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $t04MigrationPdo->exec('CREATE TABLE admins (id INTEGER PRIMARY KEY,username TEXT NOT NULL)');
    $t04MigrationPdo->exec('CREATE TABLE tickets (id INTEGER PRIMARY KEY,user_id INTEGER NOT NULL,forum_topic_id INTEGER NULL)');
    $t04MigrationPdo->exec("INSERT INTO admins (id,username) VALUES (1,'support'),(2,'backup')");
    $t04MigrationPdo->exec('INSERT INTO tickets (id,user_id,forum_topic_id) VALUES (1,10,77),(2,11,77),(3,12,NULL)');
    $t04MigrationPdo->exec((string) file_get_contents(BASE_PATH . '/database/migrations/0.3.45_telegram_support_authorization.sql'));
    $t04AdminColumns = array_column($t04MigrationPdo->query('PRAGMA table_info(admins)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    $t04TicketColumns = array_column($t04MigrationPdo->query('PRAGMA table_info(tickets)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    $t04LegacyStates = $t04MigrationPdo->query('SELECT id,forum_mapping_status FROM tickets ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
    $t04MigrationPdo->exec("UPDATE admins SET telegram_id=900001 WHERE id=1");
    $t04DuplicateActorRejected = false;
    try {
        $t04MigrationPdo->exec("UPDATE admins SET telegram_id=900001 WHERE id=2");
    } catch (PDOException) {
        $t04DuplicateActorRejected = true;
    }
    $t04MigrationPdo->exec("UPDATE tickets SET forum_chat_id=-1007001,forum_mapping_status='active' WHERE id=1");
    $t04MigrationPdo->exec("UPDATE tickets SET forum_chat_id=-1007002,forum_mapping_status='active' WHERE id=2");
    $t04DuplicateTopicRejected = false;
    try {
        $t04MigrationPdo->exec('UPDATE tickets SET forum_chat_id=-1007001 WHERE id=2');
    } catch (PDOException) {
        $t04DuplicateTopicRejected = true;
    }
    $assert(
        in_array('telegram_id', $t04AdminColumns, true)
        && in_array('forum_chat_id', $t04TicketColumns, true)
        && in_array('forum_mapping_status', $t04TicketColumns, true)
        && $t04LegacyStates === [1 => 'quarantined', 2 => 'quarantined', 3 => 'unmapped']
        && $t04DuplicateActorRejected
        && $t04DuplicateTopicRejected
        && (int) $t04MigrationPdo->query("SELECT COUNT(*) FROM tickets WHERE forum_topic_id=77 AND forum_mapping_status='active'")->fetchColumn() === 2,
        'T04 SQLite migration quarantines legacy mappings and enforces unique actors plus composite chat/topic identity',
    );

    $t05MigrationPdo = new PDO('sqlite::memory:');
    $t05MigrationPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $t05MigrationPdo->exec('CREATE TABLE admins (id INTEGER PRIMARY KEY)');
    $t05MigrationPdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY,email TEXT NULL,email_verified_at TEXT NULL)');
    $t05MigrationPdo->exec('CREATE TABLE login_tokens (id INTEGER PRIMARY KEY,user_id INTEGER NOT NULL,used_at TEXT NULL)');
    $t05MigrationPdo->exec('CREATE TABLE telegram_link_tokens (token_hash TEXT PRIMARY KEY,user_id INTEGER NOT NULL,used_at TEXT NULL)');
    $t05MigrationPdo->exec('CREATE TABLE email_verification_codes (email TEXT NOT NULL,purpose TEXT NOT NULL,expires_at TEXT NOT NULL,PRIMARY KEY(email,purpose))');
    $t05MigrationPdo->exec("INSERT INTO users (id,email,email_verified_at) VALUES (1,'receipt-only@example.test',NULL),(2,'verified@example.test','2026-08-27 12:00:00')");
    $t05MigrationPdo->exec("INSERT INTO login_tokens (id,user_id,used_at) VALUES (1,1,NULL)");
    $t05MigrationPdo->exec("INSERT INTO telegram_link_tokens (token_hash,user_id,used_at) VALUES ('legacy-link',1,NULL)");
    $t05MigrationPdo->exec((string) file_get_contents(BASE_PATH . '/database/migrations/0.3.46_identity_session_security.sql'));
    $t05UserColumns = array_column($t05MigrationPdo->query('PRAGMA table_info(users)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    $t05CodeColumns = array_column($t05MigrationPdo->query('PRAGMA table_info(email_verification_codes)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    $t05MigratedUsers = $t05MigrationPdo->query('SELECT id,email,receipt_email,auth_epoch FROM users ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $assert(
        in_array('receipt_email', $t05UserColumns, true)
        && in_array('auth_epoch', $t05UserColumns, true)
        && in_array('user_id', $t05CodeColumns, true)
        && $t05MigratedUsers[0]['email'] === null
        && $t05MigratedUsers[0]['receipt_email'] === 'receipt-only@example.test'
        && $t05MigratedUsers[1]['email'] === 'verified@example.test'
        && $t05MigratedUsers[1]['receipt_email'] === 'verified@example.test'
        && $t05MigrationPdo->query('SELECT used_at FROM login_tokens WHERE id=1')->fetchColumn() !== null
        && $t05MigrationPdo->query("SELECT used_at FROM telegram_link_tokens WHERE token_hash='legacy-link'")->fetchColumn() !== null
        && (int) $t05MigrationPdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='auth_rate_limits'")->fetchColumn() === 1,
        'T05 SQLite migration separates receipt identities, adds auth epochs and revokes legacy capabilities',
    );

    $t06MigrationPdo = new PDO('sqlite::memory:');
    $t06MigrationPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $t06MigrationSql = (string) file_get_contents(BASE_PATH . '/database/migrations/0.3.47_truthful_dashboard_health.sql');
    $t06MigrationPdo->exec($t06MigrationSql);
    $t06MigrationPdo->exec($t06MigrationSql);
    $t06HeartbeatColumns = array_column($t06MigrationPdo->query('PRAGMA table_info(operational_heartbeats)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    $assert(
        count($t06HeartbeatColumns) === 8
        && in_array('last_started_at', $t06HeartbeatColumns, true)
        && in_array('last_succeeded_at', $t06HeartbeatColumns, true)
        && in_array('duration_ms', $t06HeartbeatColumns, true)
        && in_array('error_count', $t06HeartbeatColumns, true),
        'T06 heartbeat migration is repeat-safe on SQLite and stores started, succeeded, duration and error state',
    );
    $t06MysqlSchema = (string) file_get_contents(BASE_PATH . '/database/schema.sql');
    $assert(
        str_contains($t06MysqlSchema, 'CREATE TABLE IF NOT EXISTS operational_heartbeats')
        && str_contains($t06MysqlSchema, 'ENGINE=InnoDB')
        && !str_contains(strtoupper($t06MigrationSql), 'ON CONFLICT')
        && !str_contains(strtoupper($t06MigrationSql), 'AUTOINCREMENT'),
        'T06 fresh MySQL schema and portable migration contain the operational heartbeat table without SQLite-only SQL',
    );

    $t06FinancePdo = new PDO('sqlite::memory:');
    $t06FinancePdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $t06FinancePdo->exec((string) file_get_contents(BASE_PATH . '/database/schema.sqlite.sql'));
    $t06FinancePdo->exec((string) file_get_contents(BASE_PATH . '/database/seed.sqlite.sql'));
    $t06FinancePdo->exec("INSERT INTO users (telegram_id,username) VALUES (606001,'t06_finance')");
    $t06UserId = (int) $t06FinancePdo->lastInsertId();
    $t06PlanId = (int) $t06FinancePdo->query('SELECT id FROM plans ORDER BY id LIMIT 1')->fetchColumn();
    $t06FinancePdo->prepare(
        'INSERT INTO orders (public_id,user_id,plan_id,provider,amount,currency,status,idempotency_key,paid_at,created_at) VALUES (?,?,?,?,?,?,?,?,?,?)'
    )->execute(['t06-purchase', $t06UserId, $t06PlanId, 'fake', 100, 'RUB', 'paid', 't06-purchase-key', '2026-08-15 10:00:00', '2026-08-15 10:00:00']);
    $t06SourceOrderId = (int) $t06FinancePdo->lastInsertId();
    $t06FinancePdo->prepare(
        'INSERT INTO subscriptions (user_id,plan_id,source_order_id,status,subscription_token,device_limit,starts_at,expires_at) VALUES (?,?,?,"active",?,1,?,?)'
    )->execute([$t06UserId, $t06PlanId, $t06SourceOrderId, 't06-subscription-token', '2026-08-15 10:00:00', '2026-09-15 10:00:00']);
    $t06SubscriptionId = (int) $t06FinancePdo->lastInsertId();
    $t06FinancePdo->prepare(
        'INSERT INTO subscription_renewal_orders (public_id,user_id,subscription_id,plan_id,provider,duration_days,amount,currency,status,idempotency_key,paid_at,created_at) VALUES (?,?,?,?,?,?,?,?,"paid",?,?,?)'
    )->execute(['t06-renewal', $t06UserId, $t06SubscriptionId, $t06PlanId, 'fake', 30, 5, 'usdt', 't06-renewal-key', '2026-08-15 10:01:00', '2026-08-15 10:01:00']);
    $t06FinancePdo->prepare(
        'INSERT INTO device_upgrade_orders (public_id,user_id,subscription_id,provider,quantity,target_limit,amount,currency,status,idempotency_key,paid_at,created_at) VALUES (?,?,?,?,?,?,?,?,"paid",?,?,?)'
    )->execute(['t06-device', $t06UserId, $t06SubscriptionId, 'fake', 1, 2, 200, 'RUB', 't06-device-key', '2026-08-15 10:02:00', '2026-08-15 10:02:00']);
    $t06FinancePdo->prepare(
        'INSERT INTO traffic_addon_orders (public_id,user_id,subscription_id,plan_id,addon_type,provider,quantity,unit_gb,amount,currency,status,idempotency_key,paid_at,created_at) VALUES (?,?,?,?,"package",?,1,10,?,?,"paid",?,?,?)'
    )->execute(['t06-traffic', $t06UserId, $t06SubscriptionId, $t06PlanId, 'fake', 3, 'USDT', 't06-traffic-key', '2026-08-15 10:03:00', '2026-08-15 10:03:00']);
    $t06FinancePdo->exec("INSERT INTO catalog_products (code,name,item_type,price_rub) VALUES ('t06-product','T06 product','service',50)");
    $t06FinancePdo->prepare(
        'INSERT INTO catalog_orders (public_id,user_id,product_code,provider,amount,currency,status,idempotency_key,paid_at,created_at) VALUES (?,?,?,?,?,?,"paid",?,?,?)'
    )->execute(['t06-catalog', $t06UserId, 't06-product', 'fake', 50, 'EUR', 't06-catalog-key', '2026-08-15 10:04:00', '2026-08-15 10:04:00']);
    $t06FinancePdo->prepare(
        'INSERT INTO catalog_orders (public_id,user_id,product_code,provider,amount,currency,status,idempotency_key,created_at) VALUES (?,?,?,?,?,?,"canceled",?,?)'
    )->execute(['t06-canceled', $t06UserId, 't06-product', 'fake', 9999, 'RUB', 't06-canceled-key', '2026-08-15 10:05:00']);

    $t06FinanceService = new FinanceMetricsService($t06FinancePdo);
    $t06Finance = $t06FinanceService->paidSince('2026-08-01 00:00:00');
    $t06Currencies = array_column($t06Finance['currencies'], null, 'currency');
    $t06InvalidPeriodRejected = false;
    try {
        $t06FinanceService->paidSince('2026-02-30 00:00:00');
    } catch (RuntimeException) {
        $t06InvalidPeriodRejected = true;
    }
    $assert(
        $t06Finance['operation_count'] === 5
        && ($t06Currencies['RUB']['operation_count'] ?? 0) === 2
        && (float) ($t06Currencies['RUB']['gross_amount'] ?? 0) === 300.0
        && ($t06Currencies['USDT']['operation_count'] ?? 0) === 2
        && (float) ($t06Currencies['USDT']['gross_amount'] ?? 0) === 8.0
        && ($t06Currencies['EUR']['operation_count'] ?? 0) === 1
        && (float) ($t06Currencies['EUR']['gross_amount'] ?? 0) === 50.0
        && $t06InvalidPeriodRejected,
        'T06 finance uses one paid/gross/currency definition and never combines RUB, USDT and EUR',
    );
    $assert(
        array_keys($t06Finance['kinds']) === array_keys(FinanceMetricsService::PAYABLE_KINDS)
        && count(array_filter($t06Finance['kinds'], static fn (array $kind): bool => $kind['operation_count'] === 1)) === 5
        && count(array_unique(array_column($t06FinanceService->recent(10), 'kind'))) === 5,
        'T06 dashboard finance covers purchase, renewal, device upgrade, traffic add-on and catalog kinds',
    );

    $t06HealthPdo = new PDO('sqlite::memory:');
    $t06HealthPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $t06HealthPdo->exec((string) file_get_contents(BASE_PATH . '/database/schema.sqlite.sql'));
    $t06Now = strtotime('2026-08-27 12:00:00');
    $t06Heartbeat = new CronHeartbeatStore($t06HealthPdo, static fn (): int => $t06Now);
    $t06Heartbeat->markFinished($t06Heartbeat->markStarted(), 25, 0);
    $t06Heartbeat->markFinished($t06Heartbeat->markStarted(), 15, 0);
    $t06Health = new OperationalHealthService(
        pdoProvider: static fn (): PDO => $t06HealthPdo,
        storageProbe: static fn (): bool => true,
        dependenciesProbe: static fn (): array => ['missing_count' => 0],
        clock: static fn (): int => $t06Now,
        cronStaleSeconds: 300,
        queueLagWarningSeconds: 300,
        queueLagFailedSeconds: 7200,
    );
    $t06Healthy = $t06Health->readiness();
    $assert(
        $t06Healthy['ready']
        && $t06Healthy['status'] === 'healthy'
        && (int) $t06HealthPdo->query("SELECT COUNT(*) FROM operational_heartbeats WHERE name='cron'")->fetchColumn() === 1,
        'T06 duplicate/retried heartbeat writes are idempotent and fresh local readiness is healthy',
    );
    $t06HealthPdo->exec("UPDATE operational_heartbeats SET status='running',last_started_at='2026-08-27 12:00:00',last_finished_at='2026-08-27 10:00:00' WHERE name='cron'");
    $assert(
        ($t06Health->readiness()['checks']['cron']['status'] ?? '') === 'healthy',
        'T06 an active cron run uses its current started heartbeat rather than a stale previous finish',
    );

    $t06CronAttempts = 0;
    $t06CronLock = sys_get_temp_dir() . '/vpn-cabinet-t06-cron-' . bin2hex(random_bytes(6)) . '.lock';
    $t06CronRunner = new CronRunner([
        'fake_retry' => static function () use (&$t06CronAttempts): string {
            $t06CronAttempts++;
            if ($t06CronAttempts === 1) {
                throw new RuntimeException('synthetic bounded dependency timeout');
            }
            return 'ok';
        },
    ], $t06CronLock, $t06Heartbeat);
    $t06PartialCron = $t06CronRunner->run();
    $t06PartialHeartbeat = (array) $t06HealthPdo->query("SELECT * FROM operational_heartbeats WHERE name='cron'")->fetch(PDO::FETCH_ASSOC);
    $t06RetriedCron = $t06CronRunner->run();
    $t06RetriedHeartbeat = (array) $t06HealthPdo->query("SELECT * FROM operational_heartbeats WHERE name='cron'")->fetch(PDO::FETCH_ASSOC);
    $t06HeartbeatBeforeBusy = json_encode($t06RetriedHeartbeat, JSON_THROW_ON_ERROR);
    $t06HeldCronLock = fopen($t06CronLock, 'c+');
    $t06BusyCron = ['busy' => false];
    if ($t06HeldCronLock !== false && flock($t06HeldCronLock, LOCK_EX | LOCK_NB)) {
        $t06BusyCron = $t06CronRunner->run();
        flock($t06HeldCronLock, LOCK_UN);
        fclose($t06HeldCronLock);
    }
    $t06HeartbeatAfterBusy = json_encode(
        (array) $t06HealthPdo->query("SELECT * FROM operational_heartbeats WHERE name='cron'")->fetch(PDO::FETCH_ASSOC),
        JSON_THROW_ON_ERROR,
    );
    @unlink($t06CronLock);
    $assert(
        ($t06PartialCron['errors']['fake_retry'] ?? '') === RuntimeException::class
        && ($t06PartialHeartbeat['status'] ?? '') === 'degraded'
        && (int) ($t06PartialHeartbeat['error_count'] ?? 0) === 1
        && $t06RetriedCron['errors'] === []
        && ($t06RetriedHeartbeat['status'] ?? '') === 'healthy'
        && (int) ($t06RetriedHeartbeat['error_count'] ?? -1) === 0
        && !empty($t06BusyCron['busy'])
        && $t06HeartbeatAfterBusy === $t06HeartbeatBeforeBusy
        && (int) $t06HealthPdo->query("SELECT COUNT(*) FROM operational_heartbeats WHERE name='cron'")->fetchColumn() === 1,
        'T06 cron partial failure, retry and concurrent busy invocation update one heartbeat without duplicate rows or hidden errors',
    );

    $t06HealthPdo->exec("UPDATE operational_heartbeats SET status='healthy',last_finished_at='2026-08-27 11:30:00',updated_at='2026-08-27 11:30:00' WHERE name='cron'");
    $t06StaleCron = $t06Health->readiness();
    $assert(
        !$t06StaleCron['ready']
        && ($t06StaleCron['checks']['cron']['status'] ?? '') === 'failed'
        && ($t06StaleCron['checks']['cron']['age_seconds'] ?? 0) === 1800,
        'T06 stale cron heartbeat fails readiness instead of returning static green',
    );

    $t06DbUnavailable = new OperationalHealthService(
        pdoProvider: static function (): PDO {
            throw new RuntimeException('synthetic-db-secret-value');
        },
        storageProbe: static fn (): bool => true,
        dependenciesProbe: static fn (): array => ['missing_count' => 0],
        clock: static fn (): int => $t06Now,
    );
    $t06DbFailure = $t06DbUnavailable->readiness();
    $assert(
        ($t06DbFailure['checks']['database']['status'] ?? '') === 'failed'
        && ($t06DbFailure['checks']['cron']['status'] ?? '') === 'unknown'
        && !str_contains(json_encode($t06DbFailure, JSON_THROW_ON_ERROR), 'synthetic-db-secret-value'),
        'T06 fake DB failure is failed/unknown without leaking connection or exception details',
    );

    $t06UnwritableStorage = new OperationalHealthService(
        pdoProvider: static fn (): PDO => $t06HealthPdo,
        storageProbe: static fn (): bool => false,
        dependenciesProbe: static fn (): array => ['missing_count' => 0],
        clock: static fn (): int => $t06Now,
    );
    $assert(
        ($t06UnwritableStorage->readiness()['checks']['storage']['status'] ?? '') === 'failed',
        'T06 fake unwritable storage fails readiness',
    );
    $t06MissingDependency = new OperationalHealthService(
        pdoProvider: static fn (): PDO => $t06HealthPdo,
        storageProbe: static fn (): bool => true,
        dependenciesProbe: static fn (): array => ['missing_count' => 1],
        clock: static fn (): int => $t06Now,
    );
    $assert(
        ($t06MissingDependency->readiness()['checks']['local_dependencies']['status'] ?? '') === 'failed',
        'T06 missing critical local dependency fails readiness without exposing runtime paths or versions',
    );

    $t06HealthPdo->exec("UPDATE operational_heartbeats SET status='healthy',last_finished_at='2026-08-27 12:00:00',updated_at='2026-08-27 12:00:00' WHERE name='cron'");
    $t06HealthPdo->exec("INSERT INTO jobs (type,payload,status,available_at,created_at) VALUES ('t06_fake','{}','pending','2026-08-27 11:00:00','2026-08-27 11:00:00')");
    $t06QueueLag = $t06Health->readiness();
    $assert(
        !$t06QueueLag['ready']
        && ($t06QueueLag['checks']['queue']['status'] ?? '') === 'degraded'
        && ($t06QueueLag['checks']['queue']['lag_seconds'] ?? 0) === 3600,
        'T06 due queue lag produces degraded readiness with bounded aggregate metrics',
    );

    $_SERVER['REQUEST_METHOD'] = 'GET';
    ob_start();
    (new HealthController($t06Health))->live();
    $t06LiveBody = json_decode((string) ob_get_clean(), true);
    $t06LiveStatus = http_response_code();
    ob_start();
    (new HealthController($t06Health))->ready();
    $t06ReadyBody = json_decode((string) ob_get_clean(), true);
    $t06ReadyStatus = http_response_code();
    $_SERVER['REQUEST_METHOD'] = 'HEAD';
    ob_start();
    (new HealthController($t06Health))->live();
    $t06LiveHeadBody = (string) ob_get_clean();
    $_SERVER['REQUEST_METHOD'] = 'GET';
    http_response_code(200);
    $assert(
        $t06LiveStatus === 200
        && ($t06LiveBody['status'] ?? '') === 'healthy'
        && !empty($t06LiveBody['live'])
        && $t06ReadyStatus === 503
        && ($t06ReadyBody['status'] ?? '') === 'degraded'
        && $t06LiveHeadBody === '',
        'T06 live stays process-only/200 while degraded ready and HEAD use truthful HTTP/body semantics',
    );

    Config::set('cryptopay.token', 't06-cryptopay-secret');
    Config::set('yookassa.shop_id', 't06-shop');
    Config::set('yookassa.secret_key', 't06-yookassa-secret');
    $t06ExternalJson = json_encode($t06Health->externalSnapshot(), JSON_THROW_ON_ERROR);
    $assert(
        str_contains($t06ExternalJson, 'not_probed')
        && !str_contains($t06ExternalJson, 't06-cryptopay-secret')
        && !str_contains($t06ExternalJson, 't06-yookassa-secret'),
        'T06 external services remain unknown without synchronous health requests or credential disclosure',
    );
    Config::set('cryptopay.token', '');
    Config::set('yookassa.shop_id', '');
    Config::set('yookassa.secret_key', '');

    $migrationPdo = new PDO('sqlite::memory:');
    $migrationPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $migrationPdo->exec('CREATE TABLE bot_menu_buttons (action_value TEXT NOT NULL, label TEXT NOT NULL)');
    $migrationPdo->exec('CREATE TABLE instructions (slug TEXT NOT NULL, body TEXT NOT NULL)');
    $migrationPdo->exec("INSERT INTO bot_menu_buttons VALUES ('access','Мой VPN')");
    $migrationPdo->exec("INSERT INTO instructions VALUES ('android','Мой VPN и VPN-конфигурации'),('ios','VPN-конфигурации'),('windows','VPN-конфигурации')");
    $migrationPdo->exec((string) file_get_contents(BASE_PATH . '/database/migrations/0.3.18_dns_branding.sql'));
    $migrationRows = $migrationPdo->query('SELECT slug,body FROM instructions ORDER BY slug')->fetchAll(PDO::FETCH_KEY_PAIR);
    $assert(
        $migrationPdo->query("SELECT label FROM bot_menu_buttons WHERE action_value='access'")->fetchColumn() === 'Мой DNS'
        && $migrationRows['android'] === 'Мой DNS и DNS-конфигурации'
        && $migrationRows['ios'] === 'DNS-конфигурации'
        && $migrationRows['windows'] === 'VPN-конфигурации',
        '0.3.18 DNS migration uses instructions.slug and runs on the 0.3.17 SQLite schema'
    );
    $migrationPdo->exec((string) file_get_contents(BASE_PATH . '/database/migrations/0.3.22_subscription_notices.sql'));
    $migrationPdo->exec("INSERT INTO subscription_tombstones (subscription_token,plan_name) VALUES ('old-token','Старт')");
    $assert(
        $migrationPdo->query("SELECT plan_name FROM subscription_tombstones WHERE subscription_token='old-token'")->fetchColumn() === 'Старт',
        '0.3.22 tombstone migration runs on SQLite and preserves a deleted sub-link state'
    );
    $migrationPdo23 = new PDO('sqlite::memory:');
    $migrationPdo23->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $migrationPdo23->exec('PRAGMA foreign_keys = ON');
    $migrationPdo23->exec('CREATE TABLE users (id INTEGER PRIMARY KEY)');
    $migrationPdo23->exec('CREATE TABLE admins (id INTEGER PRIMARY KEY)');
    $migrationPdo23->exec('CREATE TABLE orders (id INTEGER PRIMARY KEY)');
    $migrationPdo23->exec('CREATE TABLE vpn_nodes (id INTEGER PRIMARY KEY)');
    $migrationPdo23->exec('CREATE TABLE vpn_inbounds (node_id INTEGER NOT NULL,inbound_id INTEGER NOT NULL,PRIMARY KEY(node_id,inbound_id),FOREIGN KEY(node_id) REFERENCES vpn_nodes(id) ON DELETE CASCADE)');
    $migrationPdo23->exec('CREATE TABLE bot_menu_buttons (id TEXT PRIMARY KEY,menu_type TEXT NOT NULL,row_number INTEGER NOT NULL,column_number INTEGER NOT NULL,label TEXT NOT NULL,emoji TEXT NULL,custom_emoji_id TEXT NULL,button_style TEXT NOT NULL,action_type TEXT NOT NULL,action_value TEXT NOT NULL,is_active INTEGER NOT NULL,created_at TEXT NOT NULL,updated_at TEXT NOT NULL)');
    $migrationPdo23->exec((string) file_get_contents(BASE_PATH . '/database/migrations/0.3.23_referral_balance.sql'));
    $assert(
        (int) $migrationPdo23->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name IN ('referral_payout_accounts','referral_withdrawals','referral_balance_transactions','vpn_inbound_order')")->fetchColumn() === 4
        && (int) $migrationPdo23->query("SELECT COUNT(*) FROM bot_menu_buttons WHERE action_value='referral'")->fetchColumn() === 1,
        '0.3.23 referral balance and inbound ordering migration runs on SQLite'
    );
    $migrationPdo25 = new PDO('sqlite::memory:');
    $migrationPdo25->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $migrationPdo25->exec('CREATE TABLE broadcasts (id INTEGER PRIMARY KEY)');
    $migrationPdo25->exec((string) file_get_contents(BASE_PATH . '/database/migrations/0.3.25_broadcast_media.sql'));
    $broadcastColumns = $migrationPdo25->query('PRAGMA table_info(broadcasts)')->fetchAll(PDO::FETCH_ASSOC);
    $broadcastColumnNames = array_column($broadcastColumns, 'name');
    $assert(
        in_array('media_type', $broadcastColumnNames, true)
        && in_array('media_filename', $broadcastColumnNames, true)
        && in_array('channel_status', $broadcastColumnNames, true)
        && in_array('channel_message_id', $broadcastColumnNames, true),
        '0.3.25 broadcast media and Telegram channel migration runs on SQLite'
    );
    $migrationPdo40 = new PDO('sqlite::memory:');
    $migrationPdo40->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $migrationPdo40->exec('CREATE TABLE plan_periods (period_key TEXT PRIMARY KEY)');
    $migrationPdo40->exec((string) file_get_contents(BASE_PATH . '/database/migrations/0.3.40_free_plan_periods.sql'));
    $migration40Columns = array_column($migrationPdo40->query('PRAGMA table_info(plan_periods)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    $assert(in_array('is_free', $migration40Columns, true), '0.3.40 migration adds an explicit free-period flag');
    $migrationPdo26 = new PDO('sqlite::memory:');
    $migrationPdo26->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $migrationPdo26->exec('PRAGMA foreign_keys = ON');
    $migrationPdo26->exec('CREATE TABLE plans (id INTEGER PRIMARY KEY)');
    $migrationPdo26->exec('CREATE TABLE users (id INTEGER PRIMARY KEY,email TEXT NULL)');
    $migrationPdo26->exec('CREATE TABLE email_accounts (email TEXT PRIMARY KEY,user_id INTEGER NOT NULL,verified_at TEXT NOT NULL)');
    $migrationPdo26->exec("INSERT INTO users (id,email) VALUES (1,'verified@example.test')");
    $migrationPdo26->exec("INSERT INTO email_accounts (email,user_id,verified_at) VALUES ('verified@example.test',1,'2026-08-24 12:00:00')");
    $migrationPdo26->exec((string) file_get_contents(BASE_PATH . '/database/migrations/0.3.26_subscription_notes.sql'));
    $migrationPdo26->exec("INSERT INTO plans (id) VALUES (1)");
    $migrationPdo26->exec("INSERT INTO subscription_notes (id,plan_id,title,body) VALUES ('global',NULL,'Для всех','Общий текст'),('plan',1,'Для тарифа','Текст тарифа')");
    $assert(
        (int) $migrationPdo26->query("SELECT COUNT(*) FROM subscription_notes WHERE plan_id IS NULL OR plan_id=1")->fetchColumn() === 2
        && (string) $migrationPdo26->query('SELECT email_verified_at FROM users WHERE id=1')->fetchColumn() === '2026-08-24 12:00:00'
        && (int) $migrationPdo26->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='telegram_link_tokens'")->fetchColumn() === 1,
        '0.3.26 migration supports permanent notes, verified profile email and Telegram links'
    );
    $migrationPdo27 = new PDO('sqlite::memory:');
    $migrationPdo27->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $migrationPdo27->exec('PRAGMA foreign_keys = ON');
    $migrationPdo27->exec('CREATE TABLE admins (id INTEGER PRIMARY KEY)');
    $migrationPdo27->exec('CREATE TABLE plans (id INTEGER PRIMARY KEY)');
    $migrationPdo27->exec('CREATE TABLE users (id INTEGER PRIMARY KEY)');
    $migrationPdo27->exec('CREATE TABLE subscriptions (id INTEGER PRIMARY KEY)');
    $migrationPdo27->exec((string) file_get_contents(BASE_PATH . '/database/migrations/0.3.27_backups_and_imports.sql'));
    $assert(
        (int) $migrationPdo27->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name IN ('backup_records','legacy_imports','legacy_import_users','legacy_referral_accruals')")->fetchColumn() === 4,
        '0.3.27 backup and legacy import migration runs on SQLite'
    );
    $migrationPdo32 = new PDO('sqlite::memory:');
    $migrationPdo32->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $migrationPdo32->exec('CREATE TABLE broadcasts (id INTEGER PRIMARY KEY)');
    $migrationPdo32->exec((string) file_get_contents(BASE_PATH . '/database/migrations/0.3.32_broadcast_buttons_and_repeats.sql'));
    $migration32Columns = array_column($migrationPdo32->query('PRAGMA table_info(broadcasts)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    $assert(
        in_array('buttons_json', $migration32Columns, true)
        && in_array('repeat_interval_hours', $migration32Columns, true)
        && in_array('repeat_until', $migration32Columns, true)
        && in_array('repeat_count', $migration32Columns, true),
        '0.3.32 broadcast buttons and recurring schedule migration runs on SQLite'
    );
    $migrationPdo33 = new PDO('sqlite::memory:');
    $migrationPdo33->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $migrationPdo33->exec('PRAGMA foreign_keys = ON');
    $migrationPdo33->exec('CREATE TABLE subscriptions (id INTEGER PRIMARY KEY)');
    $migrationPdo33->exec((string) file_get_contents(BASE_PATH . '/database/migrations/0.3.33_subscription_reminders.sql'));
    $assert(
        (int) $migrationPdo33->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='subscription_reminders'")->fetchColumn() === 1,
        '0.3.33 subscription reminder migration is repeat-safe on SQLite'
    );
    $migrationPdo36 = new PDO('sqlite::memory:');
    $migrationPdo36->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $migrationPdo36->exec('PRAGMA foreign_keys = ON');
    $migrationPdo36->exec('CREATE TABLE vpn_nodes (id INTEGER PRIMARY KEY); CREATE TABLE subscriptions (id INTEGER PRIMARY KEY); CREATE TABLE vpn_accesses (id INTEGER PRIMARY KEY,subscription_id INTEGER NOT NULL,node_id INTEGER NOT NULL,FOREIGN KEY(subscription_id) REFERENCES subscriptions(id),FOREIGN KEY(node_id) REFERENCES vpn_nodes(id))');
    $migrationPdo36->exec((string) file_get_contents(BASE_PATH . '/database/migrations/0.3.36_connection_activity.sql'));
    $migrationPdo36->exec((string) file_get_contents(BASE_PATH . '/database/migrations/0.3.36_connection_activity.sql'));
    $assert(
        (int) $migrationPdo36->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name IN ('vpn_connection_activity','vpn_connection_ips')")->fetchColumn() === 2,
        '0.3.36 connection activity migration is repeat-safe on SQLite'
    );
    $migrationPdo37 = new PDO('sqlite::memory:');
    $migrationPdo37->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $migrationPdo37->exec('PRAGMA foreign_keys = ON');
    $migrationPdo37->exec('CREATE TABLE plans (id INTEGER PRIMARY KEY); CREATE TABLE users (id INTEGER PRIMARY KEY); CREATE TABLE subscriptions (id INTEGER PRIMARY KEY)');
    $migrationPdo37->exec((string) file_get_contents(BASE_PATH . '/database/migrations/0.3.37_plan_addons_and_traffic_reset.sql'));
    $migration37Columns = array_column($migrationPdo37->query('PRAGMA table_info(plans)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    $assert(
        in_array('device_addon_enabled', $migration37Columns, true)
        && in_array('traffic_addon_enabled', $migration37Columns, true)
        && in_array('auto_traffic_reset', $migration37Columns, true)
        && in_array('auto_demo_enabled', $migration37Columns, true)
        && (int) $migrationPdo37->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name IN ('traffic_addon_orders','subscription_traffic_reset_state')")->fetchColumn() === 2,
        '0.3.37 migration adds tariff-scoped add-ons, automatic demo and traffic reset state'
    );
    $migrationPdo39 = new PDO('sqlite::memory:');
    $migrationPdo39->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $migrationPdo39->exec('PRAGMA foreign_keys = ON');
    $migrationPdo39->exec('CREATE TABLE users (id INTEGER PRIMARY KEY)');
    $migrationPdo39->exec((string) file_get_contents(BASE_PATH . '/database/migrations/0.3.39_bot_access_gate.sql'));
    $migrationPdo39->exec((string) file_get_contents(BASE_PATH . '/database/migrations/0.3.39_bot_access_gate.sql'));
    $assert(
        (int) $migrationPdo39->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='bot_access_checks'")->fetchColumn() === 1,
        '0.3.39 bot access gate migration is repeat-safe on SQLite'
    );
}

$parsedGateChannels = BotAccessGate::parseChannels("@public_channel\nЗакрытый | -1001234567890 | https://t.me/+privateInvite");
$invalidGateChannelRejected = false;
try {
    BotAccessGate::parseChannels('Канал | -100123');
} catch (RuntimeException) {
    $invalidGateChannelRejected = true;
}
$assert(
    count($parsedGateChannels) === 2
    && $parsedGateChannels[0]['url'] === 'https://t.me/public_channel'
    && $parsedGateChannels[1]['chat_id'] === '-1001234567890'
    && $invalidGateChannelRejected,
    'bot access gate parses public and private channels and rejects a private channel without an invite URL'
);

$raw = "vless://one@example.test:443#one\ntrojan://two@example.test:443#two\n";
$assert(ProvisioningService::extractLinks($raw) === [
    'vless://one@example.test:443#one',
    'trojan://two@example.test:443#two',
], 'raw subscription parsing');
$assert(ProvisioningService::extractLinks(base64_encode($raw)) === ProvisioningService::extractLinks($raw), 'base64 subscription parsing');

$namedVless = SubscriptionLinkNamer::apply(
    ['vless://00000000-0000-4000-8000-000000000000@example.test:443?type=tcp#Old%20name'],
    [['protocol' => 'vless', 'port' => 443, 'source_name' => 'Old name', 'display_name' => 'Москва #1']]
);
$assert(str_ends_with($namedVless[0], '#%D0%9C%D0%BE%D1%81%D0%BA%D0%B2%D0%B0%20%231'), 'VLESS public name replacement');
$assert(SubscriptionLinkNamer::displayName($namedVless[0]) === 'Москва #1', 'VLESS display name extraction for key list');
$sortedLinks = SubscriptionLinkNamer::apply(
    [
        'vless://' . $uuid . '@first.example.test:443?type=tcp#First',
        'vless://' . $uuid . '@second.example.test:8443?type=tcp#Second',
    ],
    [
        ['protocol' => 'vless', 'port' => 443, 'source_name' => 'First', 'display_name' => 'Первый', 'sort_order' => 20],
        ['protocol' => 'vless', 'port' => 8443, 'source_name' => 'Second', 'display_name' => 'Второй', 'sort_order' => 10],
    ]
);
$assert(SubscriptionLinkNamer::displayName($sortedLinks[0]) === 'Второй' && SubscriptionLinkNamer::displayName($sortedLinks[1]) === 'Первый', 'saved inbound order controls subscription link order');

$vmessPayload = ['v' => '2', 'ps' => 'Old VMess', 'add' => 'example.test', 'port' => '8443', 'id' => $uuid];
$namedVmess = SubscriptionLinkNamer::apply(
    ['vmess://' . base64_encode(json_encode($vmessPayload, JSON_THROW_ON_ERROR))],
    [['protocol' => 'vmess', 'port' => 8443, 'source_name' => 'Old VMess', 'display_name' => 'Amsterdam']]
);
$decodedVmess = json_decode((string) base64_decode(substr($namedVmess[0], strlen('vmess://')), true), true);
$assert(($decodedVmess['ps'] ?? '') === 'Amsterdam', 'VMess public name replacement');
$assert(SubscriptionLinkNamer::displayName($namedVmess[0]) === 'Amsterdam', 'VMess display name extraction for key list');
    $assert(SubscriptionLinkNamer::displayName('vless://' . $uuid . '@example.test:443', 3) === 'Сервер 3', 'fallback display name for unnamed key');
    $clientNameMethod = new ReflectionMethod(ProvisioningService::class, 'clientName');
    $safeClientName = $clientNameMethod->invoke(null, ['first_name' => 'SHALIAKIN', 'last_name' => 'DENIS / TEST', 'user_id' => 42]);
    $assert($safeClientName === 'SHALIAKIN_DENIS_TEST' && !preg_match('~[\\\\/\s\x00-\x1F\x7F]~u', $safeClientName), '3X-UI client email removes forbidden spaces, slashes and control characters');

Config::bootstrap(array_replace_recursive((array) Config::get(), ['app' => ['key' => 'base64:' . base64_encode(random_bytes(32))]]));
require BASE_PATH . '/tests/t03-outbound-security.php';
$secret = '3x-ui-token:secret-value';
$encrypted = Crypto::encrypt($secret);
$assert($encrypted !== $secret && Crypto::decrypt($encrypted) === $secret, 'credential encryption roundtrip');

$apiCalls = [];
$globalClientExists = true;
$globalClientEnabled = true;
$threeXTransport = static function (string $method, string $url, array $headers, array|string|null $body, bool $verifyTls, ?string $basicAuth, int $timeout) use (&$apiCalls, &$globalClientExists, &$globalClientEnabled): array {
    $apiCalls[] = compact('method', 'url', 'headers', 'body');
    if (str_ends_with($url, '/login')) {
        return ['status' => 200, 'headers' => ['set-cookie' => 'session=test-session; Path=/'], 'body' => '{"success":true}', 'json' => ['success' => true]];
    }
    if (str_ends_with($url, '/csrf-token')) {
        return ['status' => 200, 'headers' => [], 'body' => '{"success":true,"obj":"csrf-test-token"}', 'json' => ['success' => true, 'obj' => 'csrf-test-token']];
    }
    if (str_ends_with($url, '/panel/api/clients/add')) {
        return ['status' => 200, 'headers' => [], 'body' => '{"success":true}', 'json' => ['success' => true]];
    }
    if (str_contains($url, '/panel/api/clients/update/')) {
        if (is_array($body) && array_key_exists('enable', $body)) {
            $globalClientEnabled = (bool) $body['enable'];
        }
        return ['status' => 200, 'headers' => [], 'body' => '{"success":true}', 'json' => ['success' => true]];
    }
    if (str_contains($url, '/panel/api/clients/del/')) {
        $globalClientExists = false;
        return ['status' => 200, 'headers' => [], 'body' => '{"success":true}', 'json' => ['success' => true]];
    }
    if (str_contains($url, '/panel/api/clients/resetTraffic/')) {
        return ['status' => 200, 'headers' => [], 'body' => '{"success":true}', 'json' => ['success' => true]];
    }
    if (str_contains($url, '/panel/api/clients/get/')) {
        if (!$globalClientExists) {
            return ['status' => 404, 'headers' => [], 'body' => '{"success":false}', 'json' => ['success' => false]];
        }
        return ['status' => 200, 'headers' => [], 'body' => '{"success":true}', 'json' => ['success' => true, 'obj' => ['client' => ['id' => 421, 'email' => 'vpn_test', 'subId' => 'node-sub-id', 'enable' => $globalClientEnabled, 'allowedIPs' => "10.0.0.2/32, fd00::2/128\n10.0.0.2/32"], 'inboundIds' => [2, 5]]]];
    }
    if (str_contains($url, '/panel/api/clients/links/')) {
        return ['status' => 200, 'headers' => [], 'body' => '{"success":true}', 'json' => ['success' => true, 'obj' => [
            'vless://00000000-0000-4000-8000-000000000000@example.test:443#Direct',
            ['url' => 'trojan://password@example.test:8443#Direct'],
        ]]];
    }
    if (str_ends_with($url, '/panel/api/clients/list')) {
        return ['status' => 200, 'headers' => [], 'body' => '{"success":true}', 'json' => ['success' => true, 'obj' => [[
            'client' => ['email' => 'vpn_test'],
            'traffic' => ['up' => 1234, 'down' => 5678],
        ]]]];
    }
    if (str_ends_with($url, '/panel/api/clients/onlines')) {
        return ['status' => 200, 'headers' => [], 'body' => '{"success":true}', 'json' => ['success' => true, 'obj' => ['vpn_test']]];
    }
    if (str_ends_with($url, '/panel/api/clients/lastOnline')) {
        return ['status' => 200, 'headers' => [], 'body' => '{"success":true}', 'json' => ['success' => true, 'obj' => ['vpn_test' => 1787653800]]];
    }
    if (str_ends_with($url, '/panel/api/clients/clientIpsByGuid')) {
        return ['status' => 200, 'headers' => [], 'body' => '{"success":true}', 'json' => ['success' => true, 'obj' => ['node-guid' => ['vpn_test' => [
            ['ip' => '203.0.113.10', 'timestamp' => 1787653800],
            '198.51.100.20 (1787653700)',
        ]]]]];
    }
    if (str_ends_with($url, '/panel/api/server/fail2banStatus')) {
        return ['status' => 200, 'headers' => [], 'body' => '{"success":true}', 'json' => ['success' => true, 'obj' => ['enabled' => true, 'installed' => true, 'usable' => true]]];
    }
    return ['status' => 404, 'headers' => [], 'body' => '', 'json' => null];
};
$loginNode = [
    'name' => 'Login node',
    'base_url' => 'https://node.test/panel-path',
    'api_mode' => 'login',
    'username_encrypted' => Crypto::encrypt('admin'),
    'password_encrypted' => Crypto::encrypt('password'),
    'api_token_encrypted' => null,
    'verify_tls' => 1,
];
$threeXTestPolicy = new OutboundUrlPolicy(
    resolver: static fn (string $host): array => ['93.184.216.34'],
);
$threeX = new ThreeXUiClient($loginNode, transport: $threeXTransport, outboundPolicy: $threeXTestPolicy);
$threeXResult = $threeX->provision(['email' => 'vpn_test', 'id' => $uuid, 'enable' => true], [2, 5]);
$addCall = array_values(array_filter($apiCalls, static fn (array $call): bool => str_ends_with($call['url'], '/panel/api/clients/add')))[0] ?? [];
$assert(($threeXResult['mode'] ?? '') === 'clients_api' && ($addCall['headers']['Cookie'] ?? '') === 'session=test-session' && ($addCall['headers']['X-CSRF-Token'] ?? '') === 'csrf-test-token', '3X-UI login provisioning uses CSRF and verifies client attachments');
$directClientLinks = $threeX->clientLinks('vpn_test', 'node-sub-id');
$assert(count($directClientLinks) === 2 && str_starts_with($directClientLinks[0], 'vless://') && str_starts_with($directClientLinks[1], 'trojan://'), '3X-UI authenticated clients API returns direct links without the public Subscription server');
$activitySnapshot = $threeX->activitySnapshot(['vpn_test']);
$assert(
    ($activitySnapshot['vpn_test']['is_online'] ?? false) === true
    && ($activitySnapshot['vpn_test']['upload_bytes'] ?? 0) === 1234
    && ($activitySnapshot['vpn_test']['download_bytes'] ?? 0) === 5678
    && ($activitySnapshot['vpn_test']['ip_limit_usable'] ?? false) === true
    && count($activitySnapshot['vpn_test']['ips'] ?? []) === 2,
    '3X-UI activity snapshot combines online, last-online, traffic and IP APIs'
);
$threeX->update('vpn_test', $uuid, [2, 5], ['limitIp' => 7]);
$updateCalls = array_values(array_filter($apiCalls, static fn (array $call): bool => str_contains($call['url'], '/panel/api/clients/update/')));
$updateBody = $updateCalls !== [] ? $updateCalls[array_key_last($updateCalls)]['body'] : [];
$assert(is_array($updateBody) && is_string($updateBody['id'] ?? null) && $updateBody['id'] === $uuid, '3X-UI client update replaces numeric database id with string UUID');
$assert(($updateBody['allowedIPs'] ?? null) === ['10.0.0.2/32', 'fd00::2/128'], '3X-UI client update converts allowedIPs string to string array');
$threeX->disable('vpn_test', $uuid, [2, 5]);
$updateCalls = array_values(array_filter($apiCalls, static fn (array $call): bool => str_contains($call['url'], '/panel/api/clients/update/')));
$disableBody = $updateCalls !== [] ? $updateCalls[array_key_last($updateCalls)]['body'] : [];
$assert(($disableBody['enable'] ?? null) === false && ($disableBody['allowedIPs'] ?? null) === ['10.0.0.2/32', 'fd00::2/128'], '3X-UI client disable keeps allowedIPs as string array');
$threeX->resetTraffic('vpn_test', [2, 5]);
$assert(count(array_filter($apiCalls, static fn (array $call): bool => str_contains($call['url'], '/panel/api/clients/resetTraffic/vpn_test'))) === 1, '3X-UI uses the global client traffic reset API when available');
$threeX->delete('vpn_test', $uuid, [2, 5]);
$assert(count(array_filter($apiCalls, static fn (array $call): bool => str_contains($call['url'], '/panel/api/clients/del/'))) === 1 && !$globalClientExists, '3X-UI global client deletion is verified');

$legacyResetCalls = [];
$legacyResetClient = new ThreeXUiClient([
    'name' => 'Legacy reset node',
    'base_url' => 'https://legacy.node.test',
    'api_mode' => 'token',
    'api_token_encrypted' => Crypto::encrypt('legacy-token'),
    'verify_tls' => 1,
], transport: static function (string $method, string $url) use (&$legacyResetCalls): array {
    $legacyResetCalls[] = compact('method', 'url');
    if (str_contains($url, '/panel/api/clients/resetTraffic/')) {
        return ['status' => 404, 'headers' => [], 'body' => '', 'json' => null];
    }
    if (str_contains($url, '/resetClientTraffic/')) {
        return ['status' => 200, 'headers' => [], 'body' => '{"success":true}', 'json' => ['success' => true]];
    }
    return ['status' => 404, 'headers' => [], 'body' => '', 'json' => null];
}, outboundPolicy: $threeXTestPolicy);
$legacyResetClient->resetTraffic('legacy_client', [2, 5]);
$assert(
    count(array_filter($legacyResetCalls, static fn (array $call): bool => str_contains($call['url'], '/resetClientTraffic/legacy_client'))) === 2,
    '3X-UI traffic reset falls back to every legacy inbound'
);

$subscriptionDiscoveryTransport = static function (string $method, string $url): array {
    if (str_ends_with($url, '/panel/api/setting/all')) {
        return [
            'status' => 200,
            'headers' => [],
            'body' => '{"success":true}',
            'json' => ['success' => true, 'obj' => [
                'subEnable' => true,
                'subURI' => '',
                'subDomain' => 'subscription.node.test',
                'subPort' => 2096,
                'subPath' => '/private-sub/',
                'subCertFile' => '/cert/fullchain.pem',
                'subKeyFile' => '/cert/private.key',
            ]],
        ];
    }
    return ['status' => 404, 'headers' => [], 'body' => '', 'json' => null];
};
$subscriptionDiscoveryClient = new ThreeXUiClient([
    'name' => 'Discovery node',
    'base_url' => 'https://panel.node.test/secret',
    'api_mode' => 'token',
    'api_token_encrypted' => Crypto::encrypt('test-token'),
    'subscription_url_template' => 'https://wrong.node.test/sub/{subId}',
    'verify_tls' => 1,
], transport: $subscriptionDiscoveryTransport, outboundPolicy: $threeXTestPolicy);
$subscriptionCandidates = $subscriptionDiscoveryClient->subscriptionUrls('sub-test-1', 'client-test');
$assert(
    $subscriptionCandidates === [
        'https://wrong.node.test/sub/sub-test-1',
        'https://subscription.node.test:2096/private-sub/sub-test-1',
    ],
    '3X-UI subscription URL discovery adds the real subscription domain, port and path after a manual candidate'
);

$receiptProbe = new class extends HttpClient {
    public array $payload = [];

    public function request(string $method, string $url, array $headers = [], array|string|null $body = null, bool $verifyTls = true, ?string $basicAuth = null, int $timeout = 20): array
    {
        $this->payload = is_array($body) ? $body : [];
        return ['status' => 200, 'headers' => [], 'body' => '{"id":"pay_test"}', 'json' => ['id' => 'pay_test', 'confirmation' => ['confirmation_url' => 'https://pay.test']]];
    }
};
Config::set('yookassa.shop_id', 'test-shop');
Config::set('yookassa.secret_key', 'test-secret');
Config::set('yookassa.receipt_enabled', true);
Config::set('yookassa.vat_code', 11);
Config::set('yookassa.tax_system_code', 2);
Config::set('yookassa.receipt_description', 'Доступ «{name}» на {days} дней');
(new YooKassaGateway($receiptProbe))->createPayment(
    ['public_id' => 'order-test', 'amount' => 590, 'idempotency_key' => 'idempotency-test'],
    ['id' => 7, 'name' => 'Премиум', 'duration_days' => 30],
    ['id' => 9, 'receipt_email' => 'client@example.test'],
);
$assert(
    ($receiptProbe->payload['receipt']['tax_system_code'] ?? null) === 2
    && ($receiptProbe->payload['receipt']['items'][0]['vat_code'] ?? null) === 11
    && ($receiptProbe->payload['receipt']['items'][0]['description'] ?? '') === 'Доступ «Премиум» на 30 дней',
    'YooKassa receipt includes readable VAT selection, tax system and configurable item text'
);

if (in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    $databasePath = sys_get_temp_dir() . '/vpn-cabinet-test-' . bin2hex(random_bytes(6)) . '.sqlite';
    Database::configure(['connection' => 'sqlite', 'path' => $databasePath]);
    $pdo = Database::connection();
    $pdo->exec((string) file_get_contents(BASE_PATH . '/database/schema.sqlite.sql'));
    $pdo->exec((string) file_get_contents(BASE_PATH . '/database/seed.sqlite.sql'));
    $pdo->exec((string) file_get_contents(BASE_PATH . '/database/migrations/0.3.12_subscription_names.sql'));
    $pdo->exec((string) file_get_contents(BASE_PATH . '/database/migrations/0.3.13_subscription_renewals.sql'));
    $pdo->exec((string) file_get_contents(BASE_PATH . '/database/migrations/0.3.14_plan_periods.sql'));
    $assert((int) $pdo->query('SELECT COUNT(*) FROM plans')->fetchColumn() === 3, 'SQLite schema and seed');

    if (!function_exists('proc_open')) {
        throw new RuntimeException('T05 concurrency regression requires proc_open in the local test runtime.');
    }
    $t05BarrierPath = sys_get_temp_dir() . '/vpn-cabinet-t05-barrier-' . bin2hex(random_bytes(6));
    $t05MailLogPath = sys_get_temp_dir() . '/vpn-cabinet-t05-mail-' . bin2hex(random_bytes(6)) . '.log';
    file_put_contents($t05BarrierPath, 'hold', LOCK_EX);
    file_put_contents($t05MailLogPath, '', LOCK_EX);
    $t05Workers = [];
    for ($worker = 0; $worker < 6; $worker++) {
        $process = proc_open(
            [PHP_BINARY, BASE_PATH . '/tests/t05-registration-worker.php', $databasePath, $t05BarrierPath, $t05MailLogPath, (string) $worker],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            BASE_PATH,
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Unable to start T05 registration worker.');
        }
        $t05Workers[] = [$process, $pipes];
    }
    @unlink($t05BarrierPath);
    $t05Outcomes = [];
    foreach ($t05Workers as [$process, $pipes]) {
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
        $payload = json_decode(trim((string) $stdout), true);
        if ($exitCode !== 0 || !is_array($payload)) {
            throw new RuntimeException('T05 registration worker failed: ' . trim((string) $stderr . ' ' . (string) $stdout));
        }
        $t05Outcomes[] = (string) ($payload['outcome'] ?? 'missing');
    }
    $t05MailLines = array_values(array_filter(array_map('trim', file($t05MailLogPath, FILE_IGNORE_NEW_LINES) ?: [])));
    @unlink($t05MailLogPath);
    $assert(
        count(array_filter($t05Outcomes, static fn (string $outcome): bool => $outcome === 'allowed')) === 1
        && count(array_filter($t05Outcomes, static fn (string $outcome): bool => $outcome === 'limited')) === 5
        && count($t05MailLines) === 1
        && (int) $pdo->query("SELECT COUNT(*) FROM email_verification_codes WHERE email='parallel-registration@example.test' AND purpose='register'")->fetchColumn() === 1,
        'T05 parallel registration requests consume one atomic cooldown and send exactly one fake OTP',
    );

    $insertRbacAdmin = $pdo->prepare('INSERT INTO admins (username,password_hash,display_name,role,is_active) VALUES (?,?,?,?,?)');
    $insertRbacAdmin->execute(['t01_owner', password_hash('test-password-123', PASSWORD_DEFAULT), 'T01 owner', 'owner', 1]);
    $ownerRbacId = (int) $pdo->lastInsertId();
    $insertRbacAdmin->execute(['t01_granted', password_hash('test-password-123', PASSWORD_DEFAULT), 'T01 granted', 'operator', 1]);
    $grantedRbacId = (int) $pdo->lastInsertId();
    $insertRbacAdmin->execute(['t01_zero', password_hash('test-password-123', PASSWORD_DEFAULT), 'T01 zero', 'operator', 1]);
    $zeroRbacId = (int) $pdo->lastInsertId();
    $insertRbacAdmin->execute(['t01_disabled', password_hash('test-password-123', PASSWORD_DEFAULT), 'T01 disabled', 'operator', 0]);
    $disabledRbacId = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO admin_permissions (admin_id,section_key) VALUES (?,'users')")->execute([$grantedRbacId]);
    $pdo->prepare("INSERT INTO admin_permissions (admin_id,section_key) VALUES (?,'users')")->execute([$disabledRbacId]);
    Auth::loginAdmin($ownerRbacId);
    $_SESSION['_auth_admin_last_activity'] = time() - (int) Config::get('security.admin_session_idle_seconds', 1800) - 1;
    $adminIdleSessionRejected = Auth::admin() === null;
    Auth::loginAdmin($ownerRbacId);
    $pdo->prepare('UPDATE admins SET auth_epoch=auth_epoch+1 WHERE id=?')->execute([$ownerRbacId]);
    $adminEpochSessionRejected = Auth::admin() === null;
    $assert(
        $adminIdleSessionRejected && $adminEpochSessionRejected,
        'T05 administrator sessions enforce idle expiry and auth_epoch revocation',
    );
    $adminById = static function (PDO $pdo, int $id): array {
        $stmt = $pdo->prepare('SELECT * FROM admins WHERE id=?');
        $stmt->execute([$id]);
        return (array) $stmt->fetch(PDO::FETCH_ASSOC);
    };
    $ownerRbac = $adminById($pdo, $ownerRbacId);
    $grantedRbac = $adminById($pdo, $grantedRbacId);
    $zeroRbac = $adminById($pdo, $zeroRbacId);
    $disabledRbac = $adminById($pdo, $disabledRbacId);
    foreach (array_keys(AdminRoutePolicy::SECTION_LABELS) as $section) {
        $assert(Auth::canAdmin($section, $ownerRbac), 'active owner explicitly bypasses grants for known section ' . $section);
        $assert(!Auth::canAdmin($section, $zeroRbac), 'zero-row operator is denied section ' . $section);
    }
    $assert(
        Auth::canAdmin('users', $grantedRbac)
        && !Auth::canAdmin('payments', $grantedRbac)
        && !Auth::canAdmin('unknown', $ownerRbac)
        && !Auth::canAdmin('users', $disabledRbac),
        'exact operator grant works while other, unknown and disabled access is denied',
    );
    $pdo->prepare("DELETE FROM admin_permissions WHERE admin_id=? AND section_key='users'")->execute([$grantedRbacId]);
    $assert(!Auth::canAdmin('users', $grantedRbac), 'removing the final permission never expands operator access');
    $pdo->prepare("INSERT INTO admin_permissions (admin_id,section_key) VALUES (?,'users')")->execute([$grantedRbacId]);

    $pdo->exec('CREATE TEMP TABLE t01_route_effects (admin_id INTEGER NOT NULL,request_path TEXT NOT NULL)');
    $dispatchAdminProbe = static function (string $requestUri, array $admin) use ($pdo): array {
        try {
            $requestPath = CanonicalPath::fromRequestUri($requestUri);
        } catch (InvalidArgumentException) {
            return ['status' => 400, 'handler_called' => false];
        }
        $section = AdminRoutePolicy::sectionFor($requestPath);
        if ($section !== null && $requestPath !== '/admin/profile' && !Auth::canAdmin($section, $admin)) {
            return ['status' => 403, 'handler_called' => false];
        }
        $handlerCalled = false;
        $probeRouter = new Router();
        $probeRouter->post('/admin/users/{id}/block', static function (string $id) use ($pdo, $admin, $requestPath, &$handlerCalled): void {
            $handlerCalled = true;
            $pdo->prepare('INSERT INTO t01_route_effects (admin_id,request_path) VALUES (?,?)')
                ->execute([(int) $admin['id'], $requestPath . '#' . $id]);
        });
        $probeRouter->dispatch('POST', $requestPath);
        return ['status' => 200, 'handler_called' => $handlerCalled];
    };

    foreach (['/admin/users/7/block', '/%61dmin/users/7/block', '/admin%2Fusers/7/block', '/admin/%75sers/7/block/'] as $requestUri) {
        $deniedProbe = $dispatchAdminProbe($requestUri, $zeroRbac);
        $assert($deniedProbe === ['status' => 403, 'handler_called' => false], 'canonical and encoded denied request does not dispatch: ' . $requestUri);
    }
    $assert((int) $pdo->query('SELECT COUNT(*) FROM t01_route_effects')->fetchColumn() === 0, 'denied route matrix has no database side effects');
    $doubleEncodedProbe = $dispatchAdminProbe('/admin%252Fusers/7/block', $grantedRbac);
    $disabledProbe = $dispatchAdminProbe('/admin/users/7/block', $disabledRbac);
    $grantedProbe = $dispatchAdminProbe('/admin%2fusers/7/block', $grantedRbac);
    $ownerProbe = $dispatchAdminProbe('/admin/users/7/block/', $ownerRbac);
    $assert(
        $doubleEncodedProbe === ['status' => 400, 'handler_called' => false]
        && $disabledProbe === ['status' => 403, 'handler_called' => false]
        && $grantedProbe === ['status' => 200, 'handler_called' => true]
        && $ownerProbe === ['status' => 200, 'handler_called' => true]
        && (int) $pdo->query('SELECT COUNT(*) FROM t01_route_effects')->fetchColumn() === 2,
        'route/role matrix rejects ambiguous and disabled access while preserving granted operator and owner handlers',
    );

    $columns = array_column($pdo->query('PRAGMA table_info(users)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    $assert(in_array('tag', $columns, true), 'SQLite user tag column');
    $assert((int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='vpn_inbounds'")->fetchColumn() === 1, 'SQLite inbound catalog table');
    $assert((int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='vpn_node_settings'")->fetchColumn() === 1, 'SQLite node Flow settings table');
    $assert((int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='subscription_names'")->fetchColumn() === 1, 'SQLite subscription names table');
    $assert((int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='subscription_renewal_orders'")->fetchColumn() === 1, 'SQLite subscription renewal orders table');
    $assert((int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='plan_periods'")->fetchColumn() === 1 && (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='order_plan_periods'")->fetchColumn() === 1, 'SQLite purchase and renewal period tables');
    $assert((int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='bot_access_checks'")->fetchColumn() === 1, 'SQLite bot access gate table');
    $prepareMigrationSql = new ReflectionMethod(UpdateService::class, 'prepareMigrationSql');
    $prepareMigrationSql->setAccessible(true);
    $pdo->exec((string) file_get_contents(BASE_PATH . '/database/migrations/0.3.33_subscription_reminders.sql'));
    $assert(
        (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='index' AND name='idx_subscription_reminders_status'")->fetchColumn() === 1,
        '0.3.33 reminder migration can run unchanged through the old installer when its table and index already exist'
    );
    $repeatedReminderMigration = (string) $prepareMigrationSql->invoke(
        new UpdateService(),
        'CREATE TABLE IF NOT EXISTS update_index_probe (id INTEGER PRIMARY KEY);'
        . 'CREATE INDEX idx_subscription_reminders_status ON subscription_reminders(status,updated_at);',
    );
    $pdo->exec($repeatedReminderMigration);
    $assert(
        !str_contains($repeatedReminderMigration, 'CREATE INDEX idx_subscription_reminders_status')
        && (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='index' AND name='idx_subscription_reminders_status'")->fetchColumn() === 1,
        'update installer safely skips an index that already exists when a cumulative migration runs again'
    );
    $repeatedFreeColumnMigration = (string) $prepareMigrationSql->invoke(
        new UpdateService(),
        (string) file_get_contents(BASE_PATH . '/database/migrations/0.3.40_free_plan_periods.sql'),
    );
    $assert(trim($repeatedFreeColumnMigration) === '', 'update installer safely skips an ADD COLUMN migration that was already applied');
    $repeatedT03Migration = (string) $prepareMigrationSql->invoke(
        new UpdateService(),
        (string) file_get_contents(BASE_PATH . '/database/migrations/0.3.44_outbound_security.sql'),
    );
    $pdo->exec($repeatedT03Migration);
    $assert(
        !str_contains(strtoupper($repeatedT03Migration), 'ALTER TABLE')
        && str_contains($repeatedT03Migration, 'UPDATE vpn_nodes'),
        'T03 migration is repeat-safe through UpdateService while retaining the legacy credential backfill',
    );
    $repeatedT04Migration = (string) $prepareMigrationSql->invoke(
        new UpdateService(),
        (string) file_get_contents(BASE_PATH . '/database/migrations/0.3.45_telegram_support_authorization.sql'),
    );
    $pdo->exec($repeatedT04Migration);
    $assert(
        !str_contains(strtoupper($repeatedT04Migration), 'ALTER TABLE')
        && !str_contains(strtoupper($repeatedT04Migration), 'CREATE UNIQUE INDEX')
        && str_contains($repeatedT04Migration, "forum_mapping_status = 'quarantined'"),
        'T04 migration is repeat-safe through UpdateService and keeps legacy topic-only rows quarantined',
    );
    $repeatedT05Migration = (string) $prepareMigrationSql->invoke(
        new UpdateService(),
        (string) file_get_contents(BASE_PATH . '/database/migrations/0.3.46_identity_session_security.sql'),
    );
    $pdo->exec($repeatedT05Migration);
    $assert(
        !str_contains(strtoupper($repeatedT05Migration), 'ALTER TABLE')
        && !str_contains(strtoupper($repeatedT05Migration), 'CREATE INDEX IDX_EMAIL_CODES_USER')
        && !str_contains(strtoupper($repeatedT05Migration), 'CREATE INDEX IDX_AUTH_RATE_LIMITS_EXPIRY')
        && str_contains($repeatedT05Migration, 'receipt_email=email'),
        'T05 migration is repeat-safe through UpdateService and retains forward identity cleanup',
    );
    $repeatedT06Migration = (string) $prepareMigrationSql->invoke(
        new UpdateService(),
        (string) file_get_contents(BASE_PATH . '/database/migrations/0.3.47_truthful_dashboard_health.sql'),
    );
    $pdo->exec($repeatedT06Migration);
    $pdo->exec($repeatedT06Migration);
    $assert(
        str_contains($repeatedT06Migration, 'CREATE TABLE IF NOT EXISTS operational_heartbeats')
        && (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='operational_heartbeats'")->fetchColumn() === 1,
        'T06 updater migration is repeat-safe on an existing fresh-install schema',
    );

    $planId = (int) $pdo->query('SELECT id FROM plans ORDER BY id LIMIT 1')->fetchColumn();
    $pdo->exec('UPDATE plans SET is_active=1 WHERE id=' . $planId);
    $originalPlanOrder = array_map('intval', $pdo->query('SELECT id FROM plans ORDER BY sort_order,id')->fetchAll(PDO::FETCH_COLUMN));
    $planOrder = new PlanOrderService();
    $assert($planOrder->move($originalPlanOrder[1], 'up'), 'tariff can be moved up in the catalog');
    $movedPlanOrder = array_map('intval', $pdo->query('SELECT id FROM plans ORDER BY sort_order,id')->fetchAll(PDO::FETCH_COLUMN));
    $assert($movedPlanOrder[0] === $originalPlanOrder[1] && $planOrder->move($originalPlanOrder[1], 'down'), 'tariff order is persisted and can be moved down');
    $restoredPlanOrder = array_map('intval', $pdo->query('SELECT id FROM plans ORDER BY sort_order,id')->fetchAll(PDO::FETCH_COLUMN));
    $assert($restoredPlanOrder === $originalPlanOrder, 'tariff order returns to its original sequence');
    $purchase30Key = Id::uuid();
    $purchase90Key = Id::uuid();
    $renewal30Key = Id::uuid();
    PlanPeriodService::replace($pdo, $planId, [
        ['period_key' => $purchase30Key, 'period_type' => PlanPeriodService::PURCHASE, 'duration_days' => 30, 'price_rub' => 468.75, 'price_crypto' => 0, 'crypto_asset' => 'USDT', 'is_free' => 0, 'sort_order' => 10, 'is_active' => 1],
        ['period_key' => $purchase90Key, 'period_type' => PlanPeriodService::PURCHASE, 'duration_days' => 90, 'price_rub' => 937.50, 'price_crypto' => 0, 'crypto_asset' => 'USDT', 'is_free' => 0, 'sort_order' => 20, 'is_active' => 1],
    ], [
        ['period_key' => $renewal30Key, 'period_type' => PlanPeriodService::RENEWAL, 'duration_days' => 30, 'price_rub' => 375.00, 'price_crypto' => 0, 'crypto_asset' => 'USDT', 'is_free' => 0, 'sort_order' => 10, 'is_active' => 1],
    ]);
    $periodPlan = $pdo->query('SELECT * FROM plans WHERE id=' . $planId)->fetch(PDO::FETCH_ASSOC);
    $resolvedPurchase = (new PlanPeriodService())->resolve($periodPlan, PlanPeriodService::PURCHASE, $purchase90Key);
    $fallbackPlan = $pdo->query('SELECT * FROM plans WHERE id!=' . $planId . ' ORDER BY id LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    $fallbackPurchase = (new PlanPeriodService())->resolve($fallbackPlan, PlanPeriodService::PURCHASE);
    $assert((int) $resolvedPurchase['duration_days'] === 90 && (int) $fallbackPurchase['duration_days'] === (int) $fallbackPlan['duration_days'], 'plan periods resolve selected purchase duration and preserve base-plan fallback');

    $pdo->prepare('INSERT INTO catalog_products (code,name,description,item_type,price_rub,price_crypto,crypto_asset,is_active,sort_order,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?)')
        ->execute(['sber_test', 'Тест курса', '', 'service', 468.75, 0, 'USDT', 1, 1, Database::now()]);
    Config::set('pricing.sber_usdt_enabled', true);
    Config::set('pricing.sber_remote_refresh_enabled', true);
    Config::set('pricing.sber_usd_sell_rate', 0.0);
    Config::set('pricing.sber_rate_updated_at', '');
    $pdo->prepare('UPDATE plans SET device_price_rub=?,traffic_price_rub=?,traffic_reset_price_rub=? WHERE id=?')
        ->execute([187.50, 281.25, 93.75, $planId]);
    $sberHttp = new class extends HttpClient {
        public int $calls = 0;

        public function request(string $method, string $url, array $headers = [], array|string|null $body = null, bool $verifyTls = true, ?string $basicAuth = null, int $timeout = 20): array
        {
            $this->calls++;
            $json = ['beznal' => ['data' => [['currencyCode' => 840, 'sellValue' => '93,75']]]];
            return ['status' => 200, 'headers' => [], 'body' => json_encode($json, JSON_THROW_ON_ERROR), 'json' => $json];
        }
    };
    $sberPricing = new SberUsdtPricingService($sberHttp, new SettingsService());
    $sberResult = $sberPricing->refresh(true);
    $sberCachedResult = $sberPricing->refresh();
    $firstPlan = $pdo->query('SELECT price_rub,price_crypto,device_price_crypto,traffic_price_crypto,traffic_reset_price_crypto,crypto_asset FROM plans WHERE id=' . $planId)->fetch(PDO::FETCH_ASSOC);
    $catalogSberPrice = (float) $pdo->query("SELECT price_crypto FROM catalog_products WHERE code='sber_test'")->fetchColumn();
    $periodSberPrice = (float) $pdo->query("SELECT price_crypto FROM plan_periods WHERE period_key=" . $pdo->quote($purchase90Key))->fetchColumn();
    $assert(
        $sberResult['status'] === 'updated'
        && $sberResult['rate'] === 93.75
        && $sberCachedResult['status'] === 'cached'
        && $sberHttp->calls === 1
        && (float) $firstPlan['price_crypto'] === SberUsdtPricingService::convertRub((float) $firstPlan['price_rub'], 93.75)
        && $firstPlan['crypto_asset'] === 'USDT'
        && $catalogSberPrice === 5.0
        && $periodSberPrice === 10.0
        && $sberResult['periods'] === 3
        && (float) $firstPlan['device_price_crypto'] === 2.0
        && (float) $firstPlan['traffic_price_crypto'] === 3.0
        && (float) $firstPlan['traffic_reset_price_crypto'] === 1.0,
        'Sber refresh recalculates periods, base plan, catalog and every tariff add-on price and respects hourly cache'
    );
    $failedSberHttp = new class extends HttpClient {
        public int $calls = 0;

        public function request(string $method, string $url, array $headers = [], array|string|null $body = null, bool $verifyTls = true, ?string $basicAuth = null, int $timeout = 20): array
        {
            $this->calls++;
            return [
                'status' => 200,
                'headers' => ['content-type' => 'text/html; charset=utf-8'],
                'body' => '<!doctype html><html><body>Возникла проблема при открытии сайта. serviceName: waf user_blocked</body></html>',
                'json' => null,
            ];
        }
    };
    $fallbackSberPricing = new SberUsdtPricingService($failedSberHttp, new SettingsService());
    $failedSberResult = $fallbackSberPricing->refresh(true);
    $assert(
        $failedSberResult['status'] === 'failed'
        && $failedSberResult['rate'] === 93.75
        && str_contains($failedSberResult['error'], 'WAF')
        && (float) $pdo->query("SELECT price_crypto FROM catalog_products WHERE code='sber_test'")->fetchColumn() === 5.0,
        'Sber WAF response is diagnosed and retains last good rate and calculated prices'
    );
    $manualSberResult = $fallbackSberPricing->applyManualRate(93.75);
    $manualSberCached = $fallbackSberPricing->refresh();
    $manualSberSettings = (new SettingsService())->all();
    $assert(
        $manualSberResult['status'] === 'manual'
        && $manualSberCached['status'] === 'manual'
        && $failedSberHttp->calls === 1
        && (string) ($manualSberSettings['pricing.sber_remote_refresh_enabled'] ?? '') === '0'
        && ($manualSberSettings['pricing.sber_rate_source'] ?? '') === 'manual'
        && ($manualSberSettings['pricing.sber_rate_error'] ?? 'not-cleared') === ''
        && (float) $pdo->query("SELECT price_crypto FROM catalog_products WHERE code='sber_test'")->fetchColumn() === 5.0,
        'manual Sber sell rate disables blocked remote refresh and immediately recalculates USDT prices'
    );

    $pdo->prepare('INSERT INTO vpn_nodes (name,base_url,api_mode,is_active) VALUES (?,?,"auto",1)')
        ->execute(['Тестовый узел', 'https://node.test']);
    $nodeId = (int) $pdo->lastInsertId();
    $persist = new ReflectionMethod(InboundSyncService::class, 'persist');
    $syncService = new InboundSyncService();
    $persist->invoke($syncService, $nodeId, [
        ['inbound_id' => 1, 'source_name' => 'VLESS 1', 'protocol' => 'vless', 'port' => 443, 'is_available' => 1],
        ['inbound_id' => 2, 'source_name' => 'VMess 2', 'protocol' => 'vmess', 'port' => 8443, 'is_available' => 1],
    ]);
    $pdo->prepare('UPDATE vpn_inbounds SET display_name=? WHERE node_id=? AND inbound_id=1')->execute(['Москва', $nodeId]);
    $persist->invoke($syncService, $nodeId, [
        ['inbound_id' => 1, 'source_name' => 'VLESS updated', 'protocol' => 'vless', 'port' => 443, 'is_available' => 1],
    ]);
    $catalog = $pdo->query('SELECT inbound_id,source_name,display_name,is_available FROM vpn_inbounds ORDER BY inbound_id')->fetchAll(PDO::FETCH_ASSOC);
    $assert(count($catalog) === 2 && $catalog[0]['display_name'] === 'Москва' && (int) $catalog[1]['is_available'] === 0, 'automatic inbound sync preserves public names and groups stale servers');

    $users = new UserService();
    $user = $users->upsertTelegram(['id' => 100001, 'username' => 'first', 'first_name' => 'Тест']);
    $user = $users->upsertTelegram(['id' => 100001, 'username' => 'updated', 'first_name' => 'Тест']);
    $assert($user['username'] === 'updated', 'SQLite Telegram user upsert');

    $cryptoProbe = new class extends HttpClient {
        public array $payload = [];

        public function request(string $method, string $url, array $headers = [], array|string|null $body = null, bool $verifyTls = true, ?string $basicAuth = null, int $timeout = 20): array
        {
            $this->payload = is_array($body) ? $body : [];
            $json = ['ok' => true, 'result' => ['invoice_id' => 9001, 'bot_invoice_url' => 'https://pay.example.test/invoice/9001']];
            return ['status' => 200, 'headers' => [], 'body' => json_encode($json, JSON_THROW_ON_ERROR), 'json' => $json];
        }
    };
    Config::set('cryptopay.token', 'test-token');
    $periodOrder = (new PaymentService(cryptoPay: new CryptoPayGateway($cryptoProbe)))->createOrder($user, $planId, 'cryptopay', $purchase90Key);
    $periodMapping = $pdo->query('SELECT * FROM order_plan_periods WHERE order_id=' . (int) $periodOrder['id'])->fetch(PDO::FETCH_ASSOC);
    $orderDetails = (new ReflectionMethod(ProvisioningService::class, 'orderDetails'))->invoke(new ProvisioningService(), (int) $periodOrder['id']);
    $assert(
        (float) $periodOrder['amount'] === 10.0
        && $periodOrder['currency'] === 'USDT'
        && (int) $periodMapping['duration_days'] === 90
        && $periodMapping['period_key'] === $purchase90Key
        && (int) $orderDetails['duration_days'] === 90
        && ($cryptoProbe->payload['description'] ?? '') === 'DNS «Старт», 90 дней',
        'selected purchase period controls payment amount, provider description and provisioned subscription duration'
    );

    $partner = $users->upsertTelegram(['id' => 100002, 'username' => 'partner', 'first_name' => 'Партнёр']);
    Config::set('referrals.default_percent', 12.5);
    $referrals = new ReferralService();
    $campaign = $referrals->createCampaign($partner, 'Тестовая кампания');
    $assert($referrals->attribute((int) $user['id'], 'ref_' . $campaign['code']), 'referral attribution');
    $_GET['ref'] = (string) $campaign['code'];
    (new ReflectionMethod(WebController::class, 'rememberWebReferral'))->invoke(new WebController());
    Web::startSession();
    $rememberedWebReferral = (string) ($_SESSION['_web_referral_start'] ?? '');
    unset($_GET['ref'], $_SESSION['_web_referral_start']);
    $assert($rememberedWebReferral === 'ref_' . $campaign['code'], 'cabinet referral link preserves attribution through the registration session');
    $planId = (int) $pdo->query('SELECT id FROM plans ORDER BY id LIMIT 1')->fetchColumn();
    $pdo->prepare('INSERT INTO orders (public_id,user_id,plan_id,provider,amount,currency,status,idempotency_key,paid_at) VALUES (?,?,?,?,?,?,?,?,?)')
        ->execute([Id::uuid(), $user['id'], $planId, 'yookassa', 1000, 'RUB', 'paid', Id::uuid(), Database::now()]);
    $orderId = (int) $pdo->lastInsertId();
    $referrals->creditPaidOrder($orderId);
    $referrals->creditPaidOrder($orderId);
    $profile = $referrals->ensureProfile((int) $partner['id']);
    $assert((float) $profile['balance_rub'] === 125.0 && (int) $pdo->query('SELECT COUNT(*) FROM referral_commissions')->fetchColumn() === 1 && (int) $pdo->query("SELECT COUNT(*) FROM referral_balance_transactions WHERE transaction_type='commission'")->fetchColumn() === 1, 'idempotent referral commission and balance ledger');

    Config::set('referrals.balance_payments_enabled', true);
    Config::set('referrals.withdrawals_enabled', true);
    Config::set('referrals.minimum_withdrawal_rub', 50);
    $pdo->prepare('UPDATE referral_profiles SET balance_rub=5000 WHERE user_id=?')->execute([$partner['id']]);
    $balancePeriod = (new PlanPeriodService())->resolve((array) $pdo->query('SELECT * FROM plans WHERE id=' . $planId)->fetch(PDO::FETCH_ASSOC), PlanPeriodService::PURCHASE, $purchase90Key);
    $expectedAfterBalancePurchase = 5000 - (float) $balancePeriod['price_rub'];
    $balanceOrder = (new PaymentService())->createOrder($partner, $planId, 'referral_balance', $purchase90Key);
    $balancePayload = json_decode((string) $balanceOrder['provider_payload'], true);
    $profileAfterPurchase = $referrals->ensureProfile((int) $partner['id']);
    $assert(
        $balanceOrder['status'] === 'paid'
        && ($balancePayload['payment_method'] ?? '') === 'referral_balance'
        && (float) $profileAfterPurchase['balance_rub'] === $expectedAfterBalancePurchase
        && (int) $pdo->query("SELECT COUNT(*) FROM referral_balance_transactions WHERE transaction_type='purchase'")->fetchColumn() === 1,
        'tariff purchase atomically debits referral balance and records payment method'
    );
    $account = $referrals->savePayoutPhone((int) $partner['id'], '8 (999) 123-45-67');
    $withdrawal = $referrals->requestWithdrawal((int) $partner['id'], 50);
    $profileReserved = $referrals->ensureProfile((int) $partner['id']);
    $assert($account['phone'] === '+79991234567' && $withdrawal['status'] === 'pending' && (float) $profileReserved['balance_rub'] === $expectedAfterBalancePurchase - 50, 'SBP phone is normalized and withdrawal amount is reserved');
    $pdo->prepare('INSERT INTO admins (username,password_hash,display_name,role,is_active) VALUES (?,?,?,?,1)')
        ->execute(['withdrawal_test_admin', password_hash('test', PASSWORD_DEFAULT), 'Withdrawal test', 'owner']);
    $withdrawalAdminId = (int) $pdo->lastInsertId();
    $referrals->processWithdrawal((string) $withdrawal['id'], 'rejected', $withdrawalAdminId, 'Проверка возврата');
    $profileRefunded = $referrals->ensureProfile((int) $partner['id']);
    $secondProcessingBlocked = false;
    try {
        $referrals->processWithdrawal((string) $withdrawal['id'], 'paid', $withdrawalAdminId);
    } catch (RuntimeException) {
        $secondProcessingBlocked = true;
    }
    $assert((float) $profileRefunded['balance_rub'] === $expectedAfterBalancePurchase && $secondProcessingBlocked, 'rejected SBP withdrawal is refunded exactly once');
    $manualBalanceAdded = $referrals->adjustBalance((int) $partner['id'], 'add', 100.25, 'Компенсация по обращению');
    $manualBalanceSubtracted = $referrals->adjustBalance((int) $partner['id'], 'subtract', 25, 'Исправление ошибочного начисления');
    $manualBalanceSet = $referrals->adjustBalance((int) $partner['id'], 'set', 120.50, 'Сверка с бухгалтерией');
    $negativeBalanceBlocked = false;
    try {
        $referrals->adjustBalance((int) $partner['id'], 'subtract', 121, 'Проверка защиты');
    } catch (RuntimeException) {
        $negativeBalanceBlocked = true;
    }
    $manualTransactions = array_values(array_filter(
        $referrals->balanceTransactions((int) $partner['id']),
        static fn (array $transaction): bool => $transaction['transaction_type'] === 'admin_adjustment'
    ));
    $assert(
        (float) $manualBalanceAdded['adjustment_rub'] === 100.25
        && (float) $manualBalanceSubtracted['adjustment_rub'] === -25.0
        && (float) $manualBalanceSet['balance_rub'] === 120.50
        && count($manualTransactions) === 3
        && $negativeBalanceBlocked,
        'admin balance adjustments support add, subtract and exact value with ledger and negative-balance protection'
    );
    $notificationWithdrawal = $referrals->requestWithdrawal((int) $partner['id'], 50);
    $assert($referrals->pendingWithdrawalCount() === 1, 'pending referral withdrawal activates admin notification counter');
    $referrals->processWithdrawal((string) $notificationWithdrawal['id'], 'paid', $withdrawalAdminId, 'Тест уведомления');
    $assert($referrals->pendingWithdrawalCount() === 0, 'processed referral withdrawal clears admin notification counter');

    $pdo->prepare('INSERT INTO subscriptions (user_id,plan_id,source_order_id,status,subscription_token,device_limit,traffic_gb,show_keys,starts_at,expires_at) VALUES (?,?,?,"active",?,1,0,0,?,?)')
        ->execute([$user['id'], $planId, $orderId, bin2hex(random_bytes(32)), Database::now(), Database::after('+30 days')]);
    $subscriptionId = (int) $pdo->lastInsertId();
    $subscriptionAdmin = new SubscriptionAdminService();
    $adjusted = $subscriptionAdmin->adjustDays($subscriptionId, 7);
    $limited = $subscriptionAdmin->updateLimits($subscriptionId, 5, 100);
    $assert(strtotime((string) $adjusted['expires_at']) > strtotime('+35 days') && (int) $limited['device_limit'] === 5 && (int) $limited['traffic_gb'] === 100, 'manual subscription days and limits');

    $pdo->prepare('UPDATE vpn_nodes SET subscription_url_template=? WHERE id=?')->execute(['https://node.test/sub/{subId}', $nodeId]);
    $pdo->prepare('INSERT INTO vpn_node_settings (node_id,vpn_flow,updated_at) VALUES (?,?,?)')->execute([$nodeId, 'xtls-rprx-vision', Database::now()]);
    $pdo->prepare('INSERT INTO plan_targets (plan_id,node_id,inbound_ids) VALUES (?,?,?)')->execute([$planId, $nodeId, '[1]']);
    $fakeApi = new class {
        public int $provisionCalls = 0;
        public int $badSubscriptionFetches = 0;
        public int $directLinkCalls = 0;
        public array $provisionedClients = [];
        public array $updates = [];
        public array $deletes = [];
        public array $trafficResets = [];

        public function provision(array $client, array $inboundIds): array
        {
            $this->provisionCalls++;
            $this->provisionedClients[] = $client;
            return ['mode' => 'test', 'response' => ['success' => true], 'verified' => [
                'client' => ['subId' => 'node-sub-id-' . $this->provisionCalls],
            ]];
        }

        public function clientLinks(string $email, ?string $subId = null): array
        {
            $this->directLinkCalls++;
            return ['vless://00000000-0000-4000-8000-000000000000@example.test:443?type=tcp#Direct'];
        }

        public function update(string $email, string $uuid, array $inboundIds, array $changes): void
        {
            $this->updates[] = compact('email', 'uuid', 'inboundIds', 'changes');
        }

        public function delete(string $email, string $uuid, array $inboundIds): void
        {
            $this->deletes[] = compact('email', 'uuid', 'inboundIds');
        }

        public function resetTraffic(string $email, array $inboundIds): void
        {
            $this->trafficResets[] = compact('email', 'inboundIds');
        }

        public function subscriptionUrl(string $subId, string $email): string
        {
            return 'https://node.test/sub/' . rawurlencode($subId);
        }

        public function subscriptionUrls(string $subId, string $email): array
        {
            return [
                'https://node.test/wrong/' . rawurlencode($subId),
                'https://node.test/sub/' . rawurlencode($subId),
            ];
        }

        public function fetchPublicSubscription(string $url): string
        {
            if (str_contains($url, '/wrong/')) {
                $this->badSubscriptionFetches++;
                throw new RuntimeException('3X-UI не вернул подписку: HTTP 404');
            }
            return base64_encode("vless://00000000-0000-4000-8000-000000000000@example.test:443?type=tcp#Test\n");
        }
    };
    $fakeClientFactory = static fn (array $node): object => $fakeApi;
    $provisioning = new ProvisioningService(clientFactory: $fakeClientFactory);
    $manualSubscription = $provisioning->createManualSubscription((int) $user['id'], $planId, 14, 3, 25, true);
    $demoSubscription = $provisioning->createManualSubscription((int) $user['id'], $planId, 2, 1, 5, false, 'demo');
    $periodRenewalOrder = (new SubscriptionRenewalService(cryptoPay: new CryptoPayGateway($cryptoProbe)))->create($user, (int) $manualSubscription['id'], 'cryptopay', $renewal30Key);
    $assert(
        (int) $periodRenewalOrder['duration_days'] === 30
        && (float) $periodRenewalOrder['amount'] === 4.0
        && $periodRenewalOrder['currency'] === 'USDT'
        && ($cryptoProbe->payload['description'] ?? '') === 'Продление DNS «Старт» на 30 дней',
        'selected renewal period controls its independent duration, price and payment description'
    );
    $demoPayload = json_decode((string) $pdo->query('SELECT provider_payload FROM orders WHERE id=' . (int) $demoSubscription['source_order_id'])->fetchColumn(), true);
    $assert((int) $manualSubscription['device_limit'] === 3 && (int) $manualSubscription['traffic_gb'] === 25 && (int) $manualSubscription['show_keys'] === 1, 'manual subscription creation');
    $assert(($demoPayload['kind'] ?? '') === 'demo' && (int) $demoSubscription['device_limit'] === 1 && (int) $demoSubscription['show_keys'] === 0, 'demo access creation');
    $assert($manualSubscription['status'] === 'active' && $demoSubscription['status'] === 'active' && (int) $pdo->query('SELECT COUNT(*) FROM vpn_accesses WHERE status="active"')->fetchColumn() === 2, 'manual subscriptions provision immediately');
    $connectionActivity = new ConnectionActivityService(static fn (array $node): object => new class {
        public function activitySnapshot(array $emails): array
        {
            $snapshot = [];
            foreach ($emails as $email) {
                $snapshot[$email] = [
                    'available' => true,
                    'is_online' => true,
                    'last_online_at' => Database::now(),
                    'upload_bytes' => 1024,
                    'download_bytes' => 2048,
                    'ips' => [
                        ['ip' => '203.0.113.10', 'timestamp' => time()],
                        ['ip' => '198.51.100.20', 'timestamp' => time()],
                    ],
                    'ip_limit_usable' => true,
                    'warning' => '',
                ];
            }
            return $snapshot;
        }
    });
    $connectionSync = $connectionActivity->syncActive();
    $demoConnectionSummary = $connectionActivity->summary((int) $demoSubscription['id']);
    $assert(
        $connectionSync['accesses'] >= 2
        && $demoConnectionSummary['is_online']
        && $demoConnectionSummary['active_ip_count'] === 2
        && $demoConnectionSummary['risk_level'] === 'critical'
        && in_array('203.0.×.×', $demoConnectionSummary['ips'], true),
        'server connection sync detects raw-key use, masks public IPs and flags limit overflow'
    );
    $subscriptionNames = new SubscriptionNameService();
    $savedSubscriptionName = $subscriptionNames->save((int) $user['id'], (int) $manualSubscription['id'], '  Рабочий ноутбук  ');
    $namedSubscription = (new SubscriptionService())->find((string) $manualSubscription['subscription_token']);
    $assert($savedSubscriptionName === 'Рабочий ноутбук' && ($namedSubscription['subscription_name'] ?? '') === 'Рабочий ноутбук', 'user assigns an independent subscription name');
    $foreignNameRejected = false;
    try {
        $subscriptionNames->save((int) $partner['id'], (int) $manualSubscription['id'], 'Чужая подписка');
    } catch (RuntimeException) {
        $foreignNameRejected = true;
    }
    $assert($foreignNameRejected, 'user cannot rename another user subscription');
    $telegramProbe = new class extends HttpClient {
        public array $messages = [];
        public array $telegramPayloads = [];

        public function request(
            string $method,
            string $url,
            array $headers = [],
            array|string|null $body = null,
            bool $verifyTls = true,
            ?string $basicAuth = null,
            int $timeout = 20
        ): array {
            if (is_array($body) && preg_match('~/(?:send(?:Message|Photo|Video)|editMessageText)$~', $url) === 1) {
                $this->telegramPayloads[] = $body;
                if (str_ends_with($url, '/sendMessage')) {
                    $this->messages[] = (string) ($body['text'] ?? '');
                }
            }
            return [
                'status' => 200,
                'headers' => [],
                'body' => '{"ok":true,"result":{"message_id":1}}',
                'json' => ['ok' => true, 'result' => ['message_id' => 1]],
            ];
        }
    };
    $rateClock = time();
    $rateLimiter = new AuthRateLimiter(static function () use (&$rateClock): int {
        return $rateClock;
    });
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $rateLimiter->consume(AuthRateLimiter::LOGIN, 'rate-user@example.test', '198.51.100.51');
    }
    $loginRateLimited = false;
    $loginRetryAfter = 0;
    try {
        $rateLimiter->consume(AuthRateLimiter::LOGIN, 'rate-user@example.test', '198.51.100.51');
    } catch (RateLimitExceeded $exception) {
        $loginRateLimited = true;
        $loginRetryAfter = $exception->retryAfter();
    }
    $rateBucketCount = (int) $pdo->query("SELECT COUNT(*) FROM auth_rate_limits WHERE action='login'")->fetchColumn();
    $rateClock += 901;
    $rateRetryAccepted = true;
    try {
        $rateLimiter->consume(AuthRateLimiter::LOGIN, 'rate-user@example.test', '198.51.100.51');
    } catch (RateLimitExceeded) {
        $rateRetryAccepted = false;
    }
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $rateLimiter->consume(AuthRateLimiter::ADMIN_LOGIN, 'owner', '198.51.100.52');
    }
    $adminRateLimited = false;
    try {
        $rateLimiter->consume(AuthRateLimiter::ADMIN_LOGIN, 'owner', '198.51.100.52');
    } catch (RateLimitExceeded) {
        $adminRateLimited = true;
    }
    $otpActionsLimited = true;
    foreach ([AuthRateLimiter::REGISTRATION_OTP, AuthRateLimiter::PASSWORD_RESET_OTP, AuthRateLimiter::EMAIL_CHANGE_OTP] as $index => $otpAction) {
        $identifier = 'otp-bucket-' . $index . '@example.test';
        $source = '198.51.100.' . (60 + $index);
        $rateLimiter->consume($otpAction, $identifier, $source);
        try {
            $rateLimiter->consume($otpAction, $identifier, $source);
            $otpActionsLimited = false;
        } catch (RateLimitExceeded) {
            // Expected: each OTP purpose has an atomic one-minute identifier cooldown.
        }
    }
    $assert(
        $loginRateLimited
        && $loginRetryAfter > 0
        && $rateBucketCount === 3
        && $rateRetryAccepted
        && $adminRateLimited
        && $otpActionsLimited,
        'T05 atomic limiter enforces user/admin identifier, source/IP and global buckets and permits retry after expiry',
    );

    $registrationMessages = [];
    $registrationAuth = new EmailAuthService(mailSender: static function (string $to, string $subject, string $body) use (&$registrationMessages): void {
        $registrationMessages[] = compact('to', 'subject', 'body');
    });
    $preHijackEmail = 'pre-hijack-victim@example.test';
    $users->setReceiptEmail((int) $user['id'], $preHijackEmail);
    $registrationAuth->beginRegistration('Victim', $preHijackEmail, 'victim-password-123', '203.0.113.61');
    preg_match('/\b(\d{6})\b/', (string) ($registrationMessages[0]['body'] ?? ''), $registrationCode);
    $registeredUserId = $registrationAuth->verifyRegistration($preHijackEmail, (string) ($registrationCode[1] ?? ''));
    $registeredOwner = (int) $pdo->query('SELECT user_id FROM email_accounts WHERE email=' . $pdo->quote($preHijackEmail))->fetchColumn();
    $attackerProfile = $pdo->query('SELECT email,receipt_email,email_verified_at FROM users WHERE id=' . (int) $user['id'])->fetch(PDO::FETCH_ASSOC);
    $pdo->prepare("DELETE FROM auth_rate_limits WHERE action='registration_otp'")->execute();
    $messagesBeforeOccupiedRegistration = count($registrationMessages);
    $registrationAuth->beginRegistration('Another', $preHijackEmail, 'another-password-123', '203.0.113.62');
    $assert(
        $registeredUserId !== (int) $user['id']
        && $registeredOwner === $registeredUserId
        && ($attackerProfile['email'] ?? null) === null
        && ($attackerProfile['receipt_email'] ?? '') === $preHijackEmail
        && ($attackerProfile['email_verified_at'] ?? null) === null
        && count($registrationMessages) === $messagesBeforeOccupiedRegistration,
        'T05 receipt email never becomes a verified identity and registration cannot merge into a Telegram profile',
    );
    $deliveryClock = time();
    $deliveryAttempts = 0;
    $retryingRegistration = new EmailAuthService(
        limiter: new AuthRateLimiter(static function () use (&$deliveryClock): int {
            return $deliveryClock;
        }),
        mailSender: static function (string $to, string $subject, string $body) use (&$deliveryAttempts): void {
            $deliveryAttempts++;
            if ($deliveryAttempts === 1) {
                throw new RuntimeException('synthetic mail timeout');
            }
        },
    );
    $partialDeliveryFailed = false;
    $previousRegistrationHash = hash_hmac(
        'sha256',
        'retry-delivery@example.test|111111|register',
        (string) Config::get('app.key'),
    );
    $pdo->prepare(
        'INSERT INTO email_verification_codes
         (email,purpose,user_id,code_hash,payload,attempts,expires_at,created_at) VALUES (?,"register",NULL,?,?,0,?,?)'
    )->execute([
        'retry-delivery@example.test',
        $previousRegistrationHash,
        json_encode(['name' => 'Previous User', 'password_hash' => 'previous-hash'], JSON_THROW_ON_ERROR),
        Database::after('+10 minutes'),
        Database::now(),
    ]);
    try {
        $retryingRegistration->beginRegistration('Retry User', 'retry-delivery@example.test', 'retry-password-123', '203.0.113.63');
    } catch (RuntimeException $exception) {
        $partialDeliveryFailed = $exception->getMessage() === 'synthetic mail timeout';
    }
    $previousCodePreservedAfterFailure = (string) $pdo->query(
        "SELECT code_hash FROM email_verification_codes WHERE email='retry-delivery@example.test' AND purpose='register'"
    )->fetchColumn() === $previousRegistrationHash;
    $deliveryClock += 61;
    $retryingRegistration->beginRegistration('Retry User', 'retry-delivery@example.test', 'retry-password-123', '203.0.113.63');
    $invalidRegistrationDenied = false;
    try {
        $retryingRegistration->beginRegistration('X', 'not-an-email', 'short', '203.0.113.63');
    } catch (InvalidArgumentException) {
        $invalidRegistrationDenied = true;
    }
    $assert(
        $partialDeliveryFailed
        && $previousCodePreservedAfterFailure
        && $deliveryAttempts === 2
        && $invalidRegistrationDenied
        && (int) $pdo->query("SELECT COUNT(*) FROM email_verification_codes WHERE email='retry-delivery@example.test' AND purpose='register'")->fetchColumn() === 1,
        'T05 OTP delivery handles invalid input, preserves the previous code after partial failure and succeeds on a bounded retry',
    );

    $pdo->prepare('UPDATE users SET email=?,email_verified_at=? WHERE id=?')->execute(['linked@example.test', Database::now(), $user['id']]);
    $pdo->prepare('INSERT INTO email_accounts (email,user_id,password_hash,verified_at) VALUES (?,?,?,?)')
        ->execute(['linked@example.test', $user['id'], password_hash('old-password-123', PASSWORD_DEFAULT), Database::now()]);
    $emailAuth = new EmailAuthService(telegram: new TelegramApi('test-token', $telegramProbe));
    Auth::loginUser((int) $user['id']);
    $oldAuthenticatedSession = $_SESSION;
    $authEpochBeforeReset = (int) $pdo->query('SELECT auth_epoch FROM users WHERE id=' . (int) $user['id'])->fetchColumn();
    $magicLinkBeforeReset = (new UserService())->createLoginLink((int) $user['id'], $authEpochBeforeReset);
    $magicTokenBeforeReset = rawurldecode((string) basename((string) parse_url($magicLinkBeforeReset, PHP_URL_PATH)));
    $pdo->prepare('INSERT INTO telegram_link_tokens (token_hash,user_id,auth_epoch,expires_at,created_at) VALUES (?,?,?,?,?)')
        ->execute([hash('sha256', 'pending-link-before-reset'), $user['id'], $authEpochBeforeReset, Database::after('+15 minutes'), Database::now()]);
    $resetSent = $emailAuth->beginTelegramPasswordResetForUser((int) $user['id']);
    $resetMessage = (string) end($telegramProbe->messages);
    preg_match('/\b(\d{6})\b/', $resetMessage, $resetCodeMatch);
    $resetUserId = $emailAuth->resetPassword('linked@example.test', (string) ($resetCodeMatch[1] ?? ''), 'new-password-456');
    $_SESSION = $oldAuthenticatedSession;
    $oldSessionRejected = Auth::user() === null;
    $oldMagicRejected = (new UserService())->previewLoginToken($magicTokenBeforeReset) === null;
    $assert(
        $resetSent
        && $resetUserId === (int) $user['id']
        && $emailAuth->authenticate('linked@example.test', 'new-password-456') === (int) $user['id']
        && (int) $pdo->query("SELECT COUNT(*) FROM email_verification_codes WHERE purpose='password_reset'")->fetchColumn() === 0,
        'linked Telegram receives a one-time code that resets the email password and cannot be reused'
    );
    $assert(
        $oldSessionRejected
        && $oldMagicRejected
        && (int) $pdo->query('SELECT auth_epoch FROM users WHERE id=' . (int) $user['id'])->fetchColumn() === $authEpochBeforeReset + 1
        && (int) $pdo->query('SELECT COUNT(*) FROM login_tokens WHERE user_id=' . (int) $user['id'])->fetchColumn() === 0
        && (int) $pdo->query('SELECT COUNT(*) FROM telegram_link_tokens WHERE user_id=' . (int) $user['id'])->fetchColumn() === 0,
        'T05 password reset raises auth_epoch and revokes old sessions, magic tokens and linking capabilities',
    );
    Auth::loginUser((int) $user['id']);
    $_SESSION['_auth_user_last_activity'] = time() - (int) Config::get('security.user_session_idle_seconds', 43200) - 1;
    $idleSessionRejected = Auth::user() === null;
    Auth::loginUser((int) $user['id']);
    $_SESSION['_auth_user_created_at'] = time() - (int) Config::get('security.user_session_absolute_seconds', 604800) - 1;
    $absoluteSessionRejected = Auth::user() === null;
    Auth::loginUser((int) $user['id']);
    $_SESSION['_auth_user_recent_at'] = time() - (int) Config::get('security.recent_auth_seconds', 600) - 1;
    $recentEmailChangeDenied = false;
    try {
        $emailAuth->beginEmailChange((int) $user['id'], 'recent-denied@example.test', false, '203.0.113.71');
    } catch (RuntimeException) {
        $recentEmailChangeDenied = true;
    }
    $wrongReauthDenied = false;
    try {
        $emailAuth->reauthenticate((int) $user['id'], 'wrong-password', '203.0.113.71');
    } catch (RuntimeException) {
        $wrongReauthDenied = true;
    }
    $emailAuth->reauthenticate((int) $user['id'], 'new-password-456', '203.0.113.71');
    Auth::markUserReauthenticated((int) $user['id']);
    $assert(
        $idleSessionRejected
        && $absoluteSessionRejected
        && $recentEmailChangeDenied
        && $wrongReauthDenied
        && Auth::hasRecentUserAuthentication((int) $user['id']),
        'T05 idle/absolute deadlines expire sessions and recovery-email changes require recent reauthentication',
    );
    $passwordCreated = $emailAuth->changePassword((int) $user['id'], 'new-password-456', 'profile-password-789');
    $occupiedRecoveryEmail = 'occupied-recovery@example.test';
    $pdo->prepare('INSERT INTO users (telegram_id,first_name,email,email_verified_at,language_code,last_seen_at) VALUES (?,?,?,?,"ru",?)')
        ->execute([-700000000122, 'Occupied Identity', $occupiedRecoveryEmail, Database::now(), Database::now()]);
    $occupiedEmailCode = '123654';
    $pdo->prepare('INSERT INTO email_verification_codes (email,purpose,user_id,code_hash,payload,attempts,expires_at,created_at) VALUES (?,"email_change",?,?,?,0,?,?)')
        ->execute([
            $occupiedRecoveryEmail,
            (int) $user['id'],
            hash_hmac('sha256', $occupiedRecoveryEmail . '|' . $occupiedEmailCode . '|email_change', (string) Config::get('app.key')),
            json_encode(['user_id' => (int) $user['id']], JSON_THROW_ON_ERROR),
            Database::after('+15 minutes'),
            Database::now(),
        ]);
    $occupiedEmailDenied = false;
    try {
        $emailAuth->verifyEmailChange((int) $user['id'], $occupiedRecoveryEmail, $occupiedEmailCode, true);
    } catch (RuntimeException) {
        $occupiedEmailDenied = true;
    }
    $assert(
        $occupiedEmailDenied
        && (string) $pdo->query('SELECT email FROM users WHERE id=' . (int) $user['id'])->fetchColumn() === 'linked@example.test',
        'T05 email change cannot claim an already verified identity owned by another profile',
    );
    $profileEmail = 'profile-updated@example.test';
    $profileEmailCode = '654321';
    $pdo->prepare('INSERT INTO email_verification_codes (email,purpose,user_id,code_hash,payload,attempts,expires_at,created_at) VALUES (?,"email_change",?,?,?,0,?,?)')
        ->execute([
            $profileEmail,
            (int) $user['id'],
            hash_hmac('sha256', $profileEmail . '|' . $profileEmailCode . '|email_change', (string) Config::get('app.key')),
            json_encode(['user_id' => (int) $user['id']], JSON_THROW_ON_ERROR),
            Database::after('+15 minutes'),
            Database::now(),
        ]);
    $emailAuth->verifyEmailChange((int) $user['id'], $profileEmail, $profileEmailCode, true);
    $assert(
        !$passwordCreated
        && $emailAuth->authenticate($profileEmail, 'profile-password-789') === (int) $user['id']
        && (string) $pdo->query('SELECT email FROM users WHERE id=' . (int) $user['id'])->fetchColumn() === $profileEmail,
        'cabinet profile changes an existing password and moves login to a verified new email'
    );
    $pdo->prepare('UPDATE users SET email=?,email_verified_at=? WHERE id=?')->execute(['new-login@example.test', Database::now(), $partner['id']]);
    $newPasswordAccount = $emailAuth->changePassword((int) $partner['id'], '', 'new-login-password');
    $assert(
        $newPasswordAccount
        && $emailAuth->authenticate('new-login@example.test', 'new-login-password') === (int) $partner['id'],
        'cabinet profile sets the first password after email verification'
    );

    Config::set('telegram.username', 'test_dns_bot');
    $emailOnlyTelegramId = -700000000123;
    $pdo->prepare('INSERT INTO users (telegram_id,first_name,email,email_verified_at,language_code,last_seen_at) VALUES (?,?,?,?,"ru",?)')
        ->execute([$emailOnlyTelegramId, 'Email Client', 'email-only@example.test', Database::now(), Database::now()]);
    $emailOnlyUserId = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO email_accounts (email,user_id,password_hash,verified_at) VALUES (?,?,?,?)')
        ->execute(['email-only@example.test', $emailOnlyUserId, password_hash('email-only-password', PASSWORD_DEFAULT), Database::now()]);
    $telegramLinkService = new UserService();
    $telegramLinkUrl = $telegramLinkService->createTelegramLink($emailOnlyUserId);
    parse_str((string) parse_url($telegramLinkUrl, PHP_URL_QUERY), $telegramLinkQuery);
    $telegramStart = (string) ($telegramLinkQuery['start'] ?? '');
    $linkedTelegramUser = $telegramLinkService->consumeTelegramLink(substr($telegramStart, strlen('link_')), [
        'id' => 987654321,
        'username' => 'linked_profile',
        'first_name' => 'Telegram Client',
        'language_code' => 'ru',
    ]);
    $assert(
        str_contains($telegramLinkUrl, 'https://t.me/test_dns_bot?start=link_')
        && (int) $linkedTelegramUser['id'] === $emailOnlyUserId
        && (int) $linkedTelegramUser['telegram_id'] === 987654321
        && ($linkedTelegramUser['username'] ?? '') === 'linked_profile',
        'email-registered cabinet profile links a real Telegram account with a single-use deep link'
    );
    $bot = new BotService(telegram: new TelegramApi('test-token', $telegramProbe));
    $sendAccess = new ReflectionMethod(BotService::class, 'sendAccess');
    $sendAccess->invoke($bot, $user);
    $botAccessMessages = implode("\n", $telegramProbe->messages);
    $assert(
        str_contains($botAccessMessages, 'Отдельные ключи доступны по ссылке ниже.')
        && preg_match('~Рабочий ноутбук #\d+~u', $botAccessMessages) === 1
        && str_contains($botAccessMessages, 'Статус: активен')
        && !str_contains($botAccessMessages, 'Статус: active')
        && preg_match('~(?:vless|vmess|trojan|ss|hysteria2?)://~i', $botAccessMessages) !== 1,
        'Telegram My DNS numbers multiple subscriptions, translates status and does not send raw keys'
    );
    $savedNodeSubIds = (int) $pdo->query("SELECT COUNT(*) FROM vpn_accesses WHERE sub_id LIKE 'node-sub-id-%'")->fetchColumn();
    $assert(count($fakeApi->provisionedClients) === 2 && $fakeApi->directLinkCalls === 2 && $fakeApi->badSubscriptionFetches === 0 && $savedNodeSubIds === 2 && array_reduce($fakeApi->provisionedClients, static fn (bool $valid, array $client): bool => $valid && ($client['flow'] ?? null) === 'xtls-rprx-vision', true), 'node Flow and actual subId are saved while direct API links bypass a broken public Subscription server');
    $assert((int) $pdo->query('SELECT COUNT(*) FROM jobs')->fetchColumn() === 0, 'provisioning does not create queue jobs');
    $pdo->prepare('UPDATE vpn_accesses SET client_email=?,status="error",last_error=? WHERE subscription_id=?')
        ->execute(['SHALIAKIN DENIS ', 'client email contains an invalid character', $manualSubscription['id']]);
    $provisionCallsBeforeRetry = $fakeApi->provisionCalls;
    $provisioning->retrySubscription((int) $manualSubscription['id']);
    $recoveredClientEmail = (string) $pdo->query('SELECT client_email FROM vpn_accesses WHERE subscription_id=' . (int) $manualSubscription['id'])->fetchColumn();
    $assert($fakeApi->provisionCalls === $provisionCallsBeforeRetry + 1 && $recoveredClientEmail === 'SHALIAKIN_DENIS', 'manual rebind repairs a locally saved 3X-UI client email with forbidden spaces');
    $flowResult = $provisioning->applyNodeFlow($nodeId);
    $assert($flowResult['updated'] === 2 && $flowResult['failed'] === 0 && count($fakeApi->updates) === 2 && ($fakeApi->updates[0]['changes']['flow'] ?? null) === 'xtls-rprx-vision', 'node Flow is synchronized to all active clients');
    $subscriptionAdminWithFakeApi = new SubscriptionAdminService($provisioning, $fakeClientFactory);

    $pdo->prepare(
        'UPDATE plans SET device_addon_enabled=1,device_price_rub=187.50,device_price_crypto=2,
         traffic_addon_enabled=1,traffic_package_gb=10,traffic_price_rub=281.25,traffic_price_crypto=3,
         traffic_reset_enabled=1,traffic_reset_price_rub=93.75,traffic_reset_price_crypto=1,
         auto_traffic_reset=1,traffic_reset_interval_days=1 WHERE id=?'
    )->execute([$planId]);
    $trafficPaymentProbe = new class extends HttpClient {
        public int $invoice = 9200;

        public function request(string $method, string $url, array $headers = [], array|string|null $body = null, bool $verifyTls = true, ?string $basicAuth = null, int $timeout = 20): array
        {
            $this->invoice++;
            $json = ['ok' => true, 'result' => ['invoice_id' => $this->invoice, 'bot_invoice_url' => 'https://pay.example.test/invoice/' . $this->invoice]];
            return ['status' => 200, 'headers' => [], 'body' => json_encode($json, JSON_THROW_ON_ERROR), 'json' => $json];
        }
    };
    $trafficAddons = new TrafficAddonService(
        cryptoPay: new CryptoPayGateway($trafficPaymentProbe),
        subscriptions: $subscriptionAdminWithFakeApi,
    );
    $trafficOrder = $trafficAddons->create($user, (int) $manualSubscription['id'], TrafficAddonService::TRAFFIC, 2, 'cryptopay');
    $trafficAddons->complete($trafficOrder, ['invoice_id' => $trafficOrder['external_id'], 'status' => 'paid']);
    $trafficAddons->complete($trafficOrder, ['invoice_id' => $trafficOrder['external_id'], 'status' => 'paid']);
    $trafficAfterPurchase = (int) $pdo->query('SELECT traffic_gb FROM subscriptions WHERE id=' . (int) $manualSubscription['id'])->fetchColumn();
    $resetOrder = $trafficAddons->create($user, (int) $manualSubscription['id'], TrafficAddonService::RESET, 1, 'cryptopay');
    $trafficAddons->complete($resetOrder, ['invoice_id' => $resetOrder['external_id'], 'status' => 'paid']);
    $trafficAddons->complete($resetOrder, ['invoice_id' => $resetOrder['external_id'], 'status' => 'paid']);
    $findTrafficPayable = new ReflectionMethod(PaymentService::class, 'findPayableByExternal');
    [$trafficPayableKind, $trafficPayableOrder] = $findTrafficPayable->invoke(new PaymentService(), 'cryptopay', (string) $trafficOrder['external_id']);
    $assert(
        $trafficAfterPurchase === 45
        && (float) $trafficOrder['amount'] === 6.0
        && ($pdo->query('SELECT status FROM traffic_addon_orders WHERE public_id=' . $pdo->quote((string) $trafficOrder['public_id']))->fetchColumn() ?: '') === 'paid'
        && count($fakeApi->trafficResets) === 1
        && $trafficPayableKind === 'traffic_addon'
        && ($trafficPayableOrder['public_id'] ?? '') === $trafficOrder['public_id'],
        'paid tariff traffic package increments the limit once, paid reset is idempotent and webhooks recognize both orders'
    );
    $pdo->prepare('INSERT INTO subscription_traffic_reset_state (subscription_id,next_reset_at,updated_at) VALUES (?,?,?)')
        ->execute([(int) $manualSubscription['id'], Database::after('-1 minute'), Database::now()]);
    $automaticTrafficReset = (new TrafficResetService($subscriptionAdminWithFakeApi))->run();
    $nextAutomaticReset = (string) $pdo->query('SELECT next_reset_at FROM subscription_traffic_reset_state WHERE subscription_id=' . (int) $manualSubscription['id'])->fetchColumn();
    $assert(
        $automaticTrafficReset['reset'] === 1
        && $automaticTrafficReset['failed'] === 0
        && count($fakeApi->trafficResets) === 2
        && strtotime($nextAutomaticReset) > time(),
        'automatic tariff traffic reset runs when due and schedules the next interval'
    );

    $bulkPlanId = (int) $fallbackPlan['id'];
    $pdo->exec('UPDATE plans SET is_active=1 WHERE id=' . $bulkPlanId);
    $pdo->prepare('INSERT OR IGNORE INTO plan_targets (plan_id,node_id,inbound_ids) VALUES (?,?,?)')->execute([$bulkPlanId, $nodeId, '[1]']);
    $changedBulkPlan = $subscriptionAdminWithFakeApi->changePlan((int) $demoSubscription['id'], $bulkPlanId);
    $restoredBulkPlan = $subscriptionAdminWithFakeApi->changePlan((int) $demoSubscription['id'], $planId);
    $changedDeviceLimit = $subscriptionAdminWithFakeApi->updateDeviceLimit((int) $demoSubscription['id'], 4);
    $subscriptionAdminWithFakeApi->updateDeviceLimit((int) $demoSubscription['id'], 1);
    $assert(
        (int) $changedBulkPlan['plan_id'] === $bulkPlanId
        && (int) $changedBulkPlan['device_limit'] === (int) $fallbackPlan['device_limit']
        && (int) $restoredBulkPlan['plan_id'] === $planId
        && (int) $changedDeviceLimit['device_limit'] === 4
        && count($fakeApi->deletes) >= 2,
        'bulk subscription operations change plan targets, restore tariff defaults and synchronize a device limit'
    );
    $pdo->prepare('INSERT INTO jobs (type,payload,dedupe_key,available_at) VALUES ("admin_subscription_action",?,?,?)')->execute([
        json_encode(['subscription_id' => (int) $demoSubscription['id'], 'action' => 'device_limit', 'device_limit' => 3], JSON_THROW_ON_ERROR),
        'test-admin-bulk-device-limit',
        Database::now(),
    ]);
    $bulkJobsProcessed = (new JobWorker(provisioning: $provisioning, subscriptionAdmin: $subscriptionAdminWithFakeApi))->run(1);
    $queuedDeviceLimit = (int) $pdo->query('SELECT device_limit FROM subscriptions WHERE id=' . (int) $demoSubscription['id'])->fetchColumn();
    $bulkJobStatus = (string) $pdo->query("SELECT status FROM jobs WHERE dedupe_key='test-admin-bulk-device-limit'")->fetchColumn();
    $subscriptionAdminWithFakeApi->updateDeviceLimit((int) $demoSubscription['id'], 1);
    $assert($bulkJobsProcessed === 1 && $queuedDeviceLimit === 3 && $bulkJobStatus === 'done', 'queued admin bulk action is processed once by cron worker');
    $pdo->exec("DELETE FROM jobs WHERE dedupe_key='test-admin-bulk-device-limit'");
    $demoExpiryBefore = (string) $pdo->query('SELECT expires_at FROM subscriptions WHERE id=' . (int) $demoSubscription['id'])->fetchColumn();
    $exactExpiry = date('Y-m-d\\TH:i', strtotime('+45 days'));
    $updatedManualSubscription = $subscriptionAdminWithFakeApi->setExpiration((int) $manualSubscription['id'], $exactExpiry);
    $demoExpiryAfter = (string) $pdo->query('SELECT expires_at FROM subscriptions WHERE id=' . (int) $demoSubscription['id'])->fetchColumn();
    $assert(date('Y-m-d\\TH:i', strtotime((string) $updatedManualSubscription['expires_at'])) === $exactExpiry && $demoExpiryAfter === $demoExpiryBefore, 'each subscription expiration is edited independently and synchronized immediately');

    $pdo->prepare('INSERT INTO admins (username,password_hash,display_name,role,is_active) VALUES (?,?,?,?,1)')
        ->execute(['promo_test_admin', password_hash('test', PASSWORD_DEFAULT), 'Promo test', 'owner']);
    $promoAdminId = (int) $pdo->lastInsertId();
    $promoCodes = new PromoCodeService($provisioning, $subscriptionAdminWithFakeApi);
    $promoCodes->createBatch($promoAdminId, $planId, 5, 1, 25, null, 'EXTEND5');
    $promoOffer = $promoCodes->preview($user, 'extend5');
    $subscriptionsBeforePromo = (int) $pdo->query('SELECT COUNT(*) FROM subscriptions WHERE user_id=' . (int) $user['id'])->fetchColumn();
    $expiryBeforePromo = strtotime((string) $pdo->query('SELECT expires_at FROM subscriptions WHERE id=' . (int) $manualSubscription['id'])->fetchColumn());
    $promoExtended = $promoCodes->redeem($user, 'EXTEND5', 'extend', (int) $manualSubscription['id']);
    $subscriptionsAfterPromo = (int) $pdo->query('SELECT COUNT(*) FROM subscriptions WHERE user_id=' . (int) $user['id'])->fetchColumn();
    $promoRows = $promoCodes->all();
    $extendPromoRow = array_values(array_filter($promoRows, static fn (array $promo): bool => $promo['code'] === 'EXTEND5'))[0] ?? [];
    $assert(
        count($promoOffer['subscriptions']) >= 2
        && ($promoExtended['promo_action'] ?? '') === 'extend'
        && strtotime((string) $promoExtended['expires_at']) === strtotime('+5 days', $expiryBeforePromo)
        && $subscriptionsAfterPromo === $subscriptionsBeforePromo
        && count($extendPromoRow['redemptions'] ?? []) === 1
        && (int) ($extendPromoRow['redemptions'][0]['user_id'] ?? 0) === (int) $user['id'],
        'promo code offers matching subscriptions, extends the selected one and exposes every redemption to admins'
    );
    $archivedPromo = $promoCodes->delete('EXTEND5');
    $promoPreviewRejected = false;
    try {
        $promoCodes->preview($user, 'EXTEND5');
    } catch (RuntimeException) {
        $promoPreviewRejected = true;
    }
    $promoCodes->createBatch($promoAdminId, $planId, 3, 1, 1, null, 'UNUSED3');
    $deletedUnusedPromo = $promoCodes->delete('UNUSED3');
    $assert(
        $archivedPromo['archived'] === true
        && $promoPreviewRejected
        && $deletedUnusedPromo['archived'] === false
        && (int) $pdo->query("SELECT COUNT(*) FROM promo_codes WHERE code='UNUSED3'")->fetchColumn() === 0,
        'used promo deletion preserves redemption history while unused promo is removed completely'
    );

    $renewalPublicId = Id::uuid();
    $pdo->prepare(
        'INSERT INTO subscription_renewal_orders
         (public_id,user_id,subscription_id,plan_id,provider,duration_days,amount,currency,status,external_id,idempotency_key,expires_at)
         VALUES (?,?,?,?,?,30,100,"RUB","pending",?,?,?)'
    )->execute([$renewalPublicId, $user['id'], $manualSubscription['id'], $planId, 'yookassa', 'renewal-test-external', Id::uuid(), Database::after('+1 hour')]);
    $renewalService = new SubscriptionRenewalService(subscriptions: $subscriptionAdminWithFakeApi);
    $expiryBeforeRenewal = strtotime((string) $pdo->query('SELECT expires_at FROM subscriptions WHERE id=' . (int) $manualSubscription['id'])->fetchColumn());
    $renewalOrder = ['public_id' => $renewalPublicId];
    $renewalService->complete($renewalOrder, ['id' => 'renewal-test-external', 'status' => 'succeeded']);
    $renewalService->complete($renewalOrder, ['id' => 'renewal-test-external', 'status' => 'succeeded']);
    $renewalRow = $pdo->query("SELECT * FROM subscription_renewal_orders WHERE public_id=" . $pdo->quote($renewalPublicId))->fetch(PDO::FETCH_ASSOC);
    $expiryAfterRenewal = strtotime((string) $pdo->query('SELECT expires_at FROM subscriptions WHERE id=' . (int) $manualSubscription['id'])->fetchColumn());
    $assert(
        ($renewalRow['status'] ?? '') === 'paid'
        && $expiryAfterRenewal === strtotime('+30 days', $expiryBeforeRenewal),
        'paid subscription renewal extends the selected subscription exactly once'
    );
    $findPayable = new ReflectionMethod(PaymentService::class, 'findPayableByExternal');
    [$payableKind, $payableOrder] = $findPayable->invoke(new PaymentService(renewals: $renewalService), 'yookassa', 'renewal-test-external');
    $assert($payableKind === 'subscription_renewal' && ($payableOrder['public_id'] ?? '') === $renewalPublicId, 'payment webhooks recognize subscription renewal orders');

    $upstreamProbe = new class extends HttpClient {
        public int $calls = 0;

        public function request(
            string $method,
            string $url,
            array $headers = [],
            array|string|null $body = null,
            bool $verifyTls = true,
            ?string $basicAuth = null,
            int $timeout = 20
        ): array {
            $this->calls++;
            throw new RuntimeException('Upstream must not be requested when saved keys exist');
        }
    };
    $storedFirstService = new SubscriptionService($upstreamProbe);
    $storedFirstRecord = $storedFirstService->find((string) $manualSubscription['subscription_token']);
    $_SERVER['HTTP_X_HWID'] = 'manual-stable-device';
    $storedFirstPayload = $storedFirstService->clientPayload($storedFirstRecord);
    $assert($upstreamProbe->calls === 0 && str_contains((string) base64_decode($storedFirstPayload, true), 'vless://'), 'public subscription uses saved keys without waiting for 3X-UI upstream');

    $pdo->prepare('UPDATE vpn_accesses SET remote_subscription_url=NULL WHERE subscription_id=?')->execute([$manualSubscription['id']]);
    $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 Karing/1.2';
    $_SERVER['HTTP_ACCEPT'] = 'text/html,application/xhtml+xml';
    $manualRecord = (new SubscriptionService())->find((string) $manualSubscription['subscription_token']);
    $assert($manualRecord !== null, 'manual subscription lookup');
    $subscriptionService = new SubscriptionService();
    $subscriptionService->clientPayload($manualRecord);
    $_SERVER['HTTP_USER_AGENT'] = 'Karing subscription probe/1.2';
    $subscriptionService->clientPayload($manualRecord);
    $assert($subscriptionService->deviceCount((int) $manualSubscription['id']) === 1, 'User-Agent changes do not create extra device slots when the HWID is stable');
    Config::set('subscriptions.announcement', 'Добавили новые серверы');
    Config::set('subscriptions.website_url', 'https://vpn.example.test');
    Config::set('subscriptions.support_url', 'https://support.example.test/help');
    $headersMethod = new ReflectionMethod(SubscriptionController::class, 'subscriptionHeaders');
    $subscriptionHeaders = $headersMethod->invoke(new SubscriptionController(), $manualRecord);
    $assert(
        ($subscriptionHeaders['Profile-Web-Page-Url'] ?? '') === 'https://vpn.example.test'
        && ($subscriptionHeaders['Support-Url'] ?? '') === 'https://support.example.test/help'
        && base64_decode(substr((string) ($subscriptionHeaders['Profile-Title'] ?? ''), 7), true) === 'DNS Cabinet · Рабочий ноутбук'
        && base64_decode(substr((string) ($subscriptionHeaders['Announce'] ?? ''), 7), true) === 'Добавили новые серверы',
        'subscription metadata exposes announcement, website and support to compatible apps'
    );
    $globalSubscriptionNote = $subscriptionService->saveCustomNotice(null, 'Общее примечание', 'Работает для всех тарифов', null, true, 20);
    $planSubscriptionNote = $subscriptionService->saveCustomNotice(null, 'Для тарифа Старт', 'Показывается только на нужном тарифе', (int) $manualRecord['plan_id'], true, 10);
    $otherSubscriptionNote = $subscriptionService->saveCustomNotice(null, 'Другой тариф', 'Не должно попасть в Старт', (int) $fallbackPlan['id'], true, 5);
    $manualNotices = $subscriptionService->customNoticesForPlan((int) $manualRecord['plan_id']);
    $noticeTitles = array_column($manualNotices, 'title');
    $subscriptionHeadersWithNotes = $headersMethod->invoke(new SubscriptionController(), $manualRecord);
    $combinedAnnouncement = (string) base64_decode(substr((string) ($subscriptionHeadersWithNotes['Announce'] ?? ''), 7), true);
    $assert(
        count($manualNotices) === 2
        && $noticeTitles === ['Для тарифа Старт', 'Общее примечание']
        && str_contains($combinedAnnouncement, 'Добавили новые серверы')
        && str_contains($combinedAnnouncement, 'Для тарифа Старт: Показывается только на нужном тарифе')
        && str_contains($combinedAnnouncement, 'Общее примечание: Работает для всех тарифов')
        && !str_contains($combinedAnnouncement, 'Другой тариф'),
        'permanent subscription notes combine global and selected-plan scopes in subscription metadata'
    );
    $updatedPlanSubscriptionNote = $subscriptionService->saveCustomNotice((string) $planSubscriptionNote['id'], 'Для тарифа Старт', 'Обновлённый текст тарифа', (int) $manualRecord['plan_id'], true, 10);
    $deletedOtherNote = $subscriptionService->deleteCustomNotice((string) $otherSubscriptionNote['id']);
    $assert(
        ($updatedPlanSubscriptionNote['body'] ?? '') === 'Обновлённый текст тарифа'
        && $deletedOtherNote
        && count($subscriptionService->allCustomNotices()) === 2,
        'permanent subscription notes can be edited and deleted'
    );
    ob_start();
    (new SubscriptionController())->show((string) $manualSubscription['subscription_token']);
    $browserLikePayload = (string) ob_get_clean();
    $decodedPayload = base64_decode($browserLikePayload, true);
    $assert($decodedPayload !== false && str_starts_with($decodedPayload, 'vless://') && str_ends_with($decodedPayload, "\n") && !str_contains($browserLikePayload, '<html'), 'browser-like VPN client always receives strict Base64 subscription');
    ob_start();
    (new SubscriptionController())->view((string) $manualSubscription['subscription_token']);
    $subscriptionPage = (string) ob_get_clean();
    $assert(str_contains($subscriptionPage, '<!doctype html>') && str_contains($subscriptionPage, '/s/' . $manualSubscription['subscription_token']), 'HTML subscription page is available only on explicit view URL');
    $assert(str_contains($subscriptionPage, 'Скопировать доступ') && str_contains($subscriptionPage, 'karing://install-config') && str_contains($subscriptionPage, 'hiddify://import/') && str_contains($subscriptionPage, 'v2rayng://install-sub') && str_contains($subscriptionPage, 'incy://import/'), 'subscription page offers copy and app auto-import actions including INCY');
    $assert(str_contains($subscriptionPage, 'Отдельные ключи') && str_contains($subscriptionPage, 'vless://'), 'subscription page shows keys when enabled by subscription or plan');
    $assert(str_contains($subscriptionPage, 'Примечания подписки') && str_contains($subscriptionPage, 'Обновлённый текст тарифа') && str_contains($subscriptionPage, 'Работает для всех тарифов'), 'subscription page always renders matching permanent notes');
    $assert(str_contains($subscriptionPage, 'data-qr-open') && str_contains($subscriptionPage, 'data-qr-dialog') && str_contains($subscriptionPage, 'QR-код доступа'), 'subscription access exposes a local QR modal without an external QR service');
    $cabinetViewSource = (string) file_get_contents(BASE_PATH . '/views/cabinet.php');
    $planFormSource = (string) file_get_contents(BASE_PATH . '/views/admin/plans/form.php');
    $planIndexSource = (string) file_get_contents(BASE_PATH . '/views/admin/plans/index.php');
    $homeViewSource = (string) file_get_contents(BASE_PATH . '/views/home.php');
    $routerSource = (string) file_get_contents(BASE_PATH . '/public/index.php');
    $assert(str_contains($cabinetViewSource, 'subscription-keys-disclosure') && str_contains($cabinetViewSource, 'Название подписки') && str_contains($cabinetViewSource, 'renewal_periods') && str_contains($cabinetViewSource, 'period_key') && str_contains($routerSource, '/cabinet/subscriptions/{subscriptionId}/name') && str_contains($routerSource, '/cabinet/subscriptions/{subscriptionId}/renew/{provider}'), 'cabinet collapses keys and exposes subscription naming and multiple renewal periods');
    $assert(str_contains($planFormSource, 'Сроки первой покупки') && str_contains($planFormSource, 'Сроки продления') && str_contains($planFormSource, 'data-plan-periods') && str_contains($homeViewSource, 'purchase_periods') && str_contains($homeViewSource, 'period_key'), 'tariff editor and storefront expose independent purchase and renewal periods');
    $assert(
        str_contains($planFormSource, '[is_free]')
        && str_contains($planIndexSource, '/move')
        && str_contains($routerSource, '/admin/plans/{id}/move')
        && str_contains($homeViewSource, '/free'),
        'tariffs expose explicit free periods and direct catalog reordering controls'
    );
    $assert(
        str_contains($planFormSource, 'name="device_addon_enabled"')
        && str_contains($planFormSource, 'name="traffic_addon_enabled"')
        && str_contains($planFormSource, 'name="traffic_reset_enabled"')
        && str_contains($planFormSource, 'name="auto_traffic_reset"')
        && str_contains($planFormSource, 'name="auto_demo_enabled"')
        && str_contains($routerSource, '/admin/bot-settings')
        && str_contains($routerSource, '/admin/profile')
        && str_contains($routerSource, '/admin/promotions/settings'),
        'tariff automation, bot settings, partner settings and administrator profile are separated into their own routes'
    );
    $assert(str_contains($planFormSource, 'target-node-servers') && str_contains($planFormSource, '<details') && !str_contains($planFormSource, '<details class="target-node-servers" open'), 'tariff node list keeps individual servers collapsed by default');
    $assert(str_contains($homeViewSource, 'DNS без лишних сложностей') && str_contains($homeViewSource, 'Тарифы для роутеров') && str_contains($homeViewSource, 'plan-grid--'), 'storefront uses DNS branding and separates router tariff cards');
    Config::set('about.enabled', true);
    Config::set('about.title', 'О сервисе DNS');
    Config::set('about.text', 'Тестовое описание');
    Config::set('about.privacy_url', '/instructions/privacy');
    Config::set('about.terms_url', 'https://legal.example.test/terms');
    $aboutHomeHtml = $renderTemplate('home', ['plans' => [], 'user' => null, 'referralProfile' => null, 'referralBalancePaymentsEnabled' => false]);
    $assert(
        str_contains($aboutHomeHtml, 'id="about"')
        && str_contains($aboutHomeHtml, 'О сервисе DNS')
        && str_contains($aboutHomeHtml, 'href="/instructions/privacy"')
        && str_contains($aboutHomeHtml, 'href="https://legal.example.test/terms"'),
        'editable About block renders both legal article buttons'
    );
    Config::set('about.enabled', false);
    $hiddenAboutHomeHtml = $renderTemplate('home', ['plans' => [], 'user' => null, 'referralProfile' => null, 'referralBalancePaymentsEnabled' => false]);
    $assert(!str_contains($hiddenAboutHomeHtml, 'id="about"'), 'disabled About block is hidden from the storefront');
    $_SERVER['REQUEST_METHOD'] = 'HEAD';
    ob_start();
    (new SubscriptionController())->show((string) $manualSubscription['subscription_token']);
    $headPayload = (string) ob_get_clean();
    unset($_SERVER['REQUEST_METHOD']);
    $assert($headPayload === '', 'HEAD subscription response has no body');

    unset($_SERVER['HTTP_X_HWID']);
    Config::set('subscriptions.notice_hwid_missing', 'HWID не получен — выберите другое приложение');
    ob_start();
    (new SubscriptionController())->show((string) $manualSubscription['subscription_token']);
    $missingHwidPayload = (string) ob_get_clean();
    $missingHwidDecoded = (string) base64_decode($missingHwidPayload, true);
    $assert(
        str_contains($missingHwidDecoded, '127.0.0.1:1')
        && str_contains(rawurldecode($missingHwidDecoded), 'HWID не получен')
        && !str_contains($missingHwidDecoded, 'vless://secret')
        && !str_contains($missingHwidDecoded, 'example.test'),
        'missing application HWID returns only the custom non-functional notice and hides real subscription data'
    );

    $pdo->prepare('UPDATE vpn_accesses SET remote_subscription_url=NULL WHERE subscription_id=?')->execute([$demoSubscription['id']]);
    $demoRecord = $subscriptionService->find((string) $demoSubscription['subscription_token']);
    $_SERVER['HTTP_X_HWID'] = 'stable-device-one';
    $subscriptionService->clientPayload($demoRecord);
    $_SERVER['HTTP_X_HWID'] = 'stable-device-two';
    $stableLimitEnforced = false;
    try {
        $subscriptionService->clientPayload($demoRecord);
    } catch (RuntimeException $exception) {
        $stableLimitEnforced = str_contains($exception->getMessage(), 'лимит устройств');
    }
    $assert($stableLimitEnforced && $subscriptionService->deviceCount((int) $demoSubscription['id']) === 1, 'stable HWID still enforces device limit');
    Config::set('subscriptions.notice_device_limit', 'Лимит устройств исчерпан');
    ob_start();
    (new SubscriptionController())->show((string) $demoSubscription['subscription_token']);
    $limitNoticePayload = (string) ob_get_clean();
    $assert(
        str_contains(rawurldecode((string) base64_decode($limitNoticePayload, true)), 'Лимит устройств исчерпан')
        && !str_contains((string) base64_decode($limitNoticePayload, true), 'example.test'),
        'device-limit overflow returns the custom notice instead of real servers and keys'
    );
    $registeredDevices = $subscriptionService->devices((int) $demoSubscription['id']);
    $removedDevice = $subscriptionService->removeDevice((int) $demoSubscription['id'], (int) ($registeredDevices[0]['id'] ?? 0));
    $assert(
        count($registeredDevices) === 1
        && ($registeredDevices[0]['display_name'] ?? '') !== ''
        && strlen((string) ($registeredDevices[0]['short_id'] ?? '')) === 6
        && $removedDevice
        && $subscriptionService->deviceCount((int) $demoSubscription['id']) === 0,
        'user-visible device list can remove one HWID registration and release its slot'
    );
    unset($_SERVER['HTTP_X_HWID']);

    $diagnostics = $subscriptionService->diagnose((int) $manualSubscription['id'], false);
    $assert($diagnostics['link_count'] === 1 && ($diagnostics['schemes']['vless'] ?? 0) === 1 && $diagnostics['payload_bytes'] > 0, 'subscription diagnostics validates stored Base64 payload');

    $quotedNow = $pdo->quote(Database::now());
    $clientRows = $pdo->query(
        'SELECT u.*,
                (SELECT COUNT(*) FROM subscriptions sc WHERE sc.user_id=u.id) subscription_count,
                (SELECT COUNT(*) FROM subscriptions sa WHERE sa.user_id=u.id AND sa.status="active" AND sa.expires_at>' . $quotedNow . ') active_count,
                (SELECT sl.expires_at FROM subscriptions sl WHERE sl.user_id=u.id ORDER BY sl.id DESC LIMIT 1) latest_expires_at,
                (SELECT sl.device_limit FROM subscriptions sl WHERE sl.user_id=u.id ORDER BY sl.id DESC LIMIT 1) latest_device_limit,
                (SELECT sl.traffic_gb FROM subscriptions sl WHERE sl.user_id=u.id ORDER BY sl.id DESC LIMIT 1) latest_traffic_gb
         FROM users u ORDER BY u.id DESC LIMIT 500'
    )->fetchAll(PDO::FETCH_ASSOC);
    $originalClientRow = array_values(array_filter($clientRows, static fn (array $row): bool => (int) $row['id'] === (int) $user['id']))[0] ?? null;
    $assert(count($clientRows) >= 3 && (int) ($originalClientRow['active_count'] ?? 0) === 3, 'client list metrics query');

    $subscriptionView = array_merge($limited, [
        'plan_name' => 'Тестовый тариф',
        'device_count' => 0,
        'active_access_count' => 0,
        'error_access_count' => 0,
        'source_provider_payload' => json_encode(['manual' => true, 'kind' => 'manual']),
    ]);
    $dashboardHtml = $renderTemplate('admin/dashboard', [
        'stats' => ['users' => 2, 'new_today' => 1, 'active_subscriptions' => 1, 'online' => 1, 'paid_month' => 1000, 'open_tickets' => 0, 'failed_jobs' => 0],
        'finance' => [
            'operation_count' => 5,
            'currencies' => [
                ['currency' => 'RUB', 'operation_count' => 3, 'gross_amount' => 1000.0],
                ['currency' => 'USDT', 'operation_count' => 2, 'gross_amount' => 12.5],
            ],
            'kinds' => [],
        ],
        'analytics' => ['daily' => [date('Y-m-d') => 1], 'period' => 30, 'registrations' => 1, 'average' => 0.1, 'peak' => 1, 'peak_day' => date('Y-m-d'), 'active_users' => 1, 'without_subscription' => 1, 'expired_users' => 0],
        'recentOperations' => [[
            'kind_label' => 'Пакет трафика', 'item_name' => 'Тестовый тариф', 'user_id' => 1, 'username' => 'tester', 'telegram_id' => 1,
            'amount' => 3, 'currency' => 'USDT', 'status' => 'paid',
        ]],
        'health' => [
            'status' => 'degraded', 'ready' => false,
            'checks' => [
                'cron' => ['status' => 'failed', 'message' => 'Heartbeat cron устарел.'],
                'queue' => ['status' => 'degraded', 'message' => 'Очередь имеет повышенный lag.'],
                'storage' => ['status' => 'healthy', 'message' => 'Хранилище доступно для записи.'],
            ],
        ],
        'externalHealth' => [
            'nodes' => ['status' => 'unknown', 'message' => 'Сохранённый результат устарел.'],
            'payment_gateways' => ['status' => 'unknown', 'message' => 'Live-проверка не выполняется.'],
        ],
    ]);
    $clientsHtml = $renderTemplate('admin/users', [
        'users' => $clientRows,
        'tags' => [],
        'filters' => ['q' => '', 'status' => 'all', 'tag' => ''],
        'plans' => [['id' => $planId, 'name' => 'Тестовый тариф', 'device_limit' => 5, 'traffic_gb' => 0, 'target_count' => 1]],
        'selectedUser' => null,
    ]);
    $plansView = [['id' => $planId, 'name' => 'Тестовый тариф', 'duration_days' => 30, 'device_limit' => 5, 'target_count' => 1]];
    $clientViewData = ['user' => $user, 'subscriptions' => [$subscriptionView], 'orders' => [], 'devices' => [], 'accesses' => [], 'keys' => [$subscriptionId => []], 'referralProfile' => null, 'referralTransactions' => [], 'campaigns' => [], 'plans' => $plansView];
    $clientHtml = $renderTemplate('admin/user', $clientViewData + ['tab' => 'overview']);
    $clientSubscriptionsHtml = $renderTemplate('admin/user', $clientViewData + ['tab' => 'subscriptions']);
    $clientKeysHtml = $renderTemplate('admin/user', array_replace($clientViewData, [
        'tab' => 'keys',
        'keys' => [$subscriptionId => [['name' => 'Германия VLESS', 'value' => 'vless://secret-key']]],
    ]));
    $connectionSummaryForView = [
        'available' => true,
        'is_online' => true,
        'last_online_at' => Database::now(),
        'upload_bytes' => 1024,
        'download_bytes' => 2048,
        'active_ip_count' => 2,
        'recent_ip_count' => 2,
        'ip_limit_usable' => false,
        'risk_level' => 'critical',
        'risk_reason' => 'Одновременно обнаружено IP: 2, разрешено тарифом: 1.',
        'synced_at' => Database::now(),
        'ips' => ['203.0.113.10', '198.51.100.20'],
        'nodes' => [[
            'name' => 'Тестовый узел',
            'is_online' => true,
            'last_online_at' => Database::now(),
            'upload_bytes' => 1024,
            'download_bytes' => 2048,
            'active_ip_count' => 2,
            'ip_limit_usable' => false,
            'ips' => ['203.0.113.10', '198.51.100.20'],
            'synced_at' => Database::now(),
            'error' => '',
        ]],
    ];
    $clientDevicesHtml = $renderTemplate('admin/user', array_replace($clientViewData, [
        'tab' => 'devices',
        'connectionSummaries' => [(int) $subscriptionView['id'] => $connectionSummaryForView],
    ]));
    $clientReferralsHtml = $renderTemplate('admin/user', array_replace($clientViewData, [
        'tab' => 'referrals',
        'referralProfile' => ['balance_rub' => 120.50, 'commission_percent' => 10, 'is_enabled' => 1],
        'referralTransactions' => [['transaction_type' => 'admin_adjustment', 'amount_rub' => 20.50, 'note' => 'Ручная корректировка: тест', 'created_at' => Database::now()]],
    ]));
    $promotionsHtml = $renderTemplate('admin/promotions', ['campaigns' => [], 'summary' => ['campaigns' => 0, 'attracted' => 0, 'paid' => 0, 'revenue' => 0], 'botUsername' => 'test_vpn_bot']);
    $nodeFormSource = (string) file_get_contents(BASE_PATH . '/views/admin/nodes/form.php');
    $assert(
        !str_contains($dashboardHtml, 'Статистика сервера')
        && str_contains($dashboardHtml, '1 000,00 RUB')
        && str_contains($dashboardHtml, '12,5 USDT')
        && str_contains($dashboardHtml, '5 оплаченных операций')
        && str_contains($dashboardHtml, 'Пакет трафика')
        && str_contains($dashboardHtml, 'Heartbeat cron устарел.')
        && str_contains($dashboardHtml, 'Неизвестно')
        && !str_contains($dashboardHtml, '>Доступны<')
        && !str_contains($dashboardHtml, '>Подключены<')
        && str_contains($clientsHtml, 'Массовые действия')
        && str_contains($clientsHtml, 'Выбрать всех в списке')
        && str_contains($clientsHtml, 'value="device_limit"')
        && str_contains($clientsHtml, 'value="change_plan"')
        && str_contains($clientsHtml, 'value="extend"')
        && str_contains($clientsHtml, 'name="plan_id"')
        && str_contains($clientsHtml, 'Все тарифы'),
        'T06 dashboard separates currencies, shows payable activity and never renders static-green external services'
    );
    $assert(str_contains($clientHtml, 'Создать подписку') && str_contains($clientHtml, 'Демо-доступ') && str_contains($clientHtml, 'Удалить клиента') && !str_contains($clientHtml, 'subscription-hero') && !str_contains($clientSubscriptionsHtml, 'Проверить sub-ссылку') && str_contains($clientSubscriptionsHtml, 'Создать/перепривязать в 3X‑UI') && str_contains($clientSubscriptionsHtml, '/expires-at') && str_contains($clientSubscriptionsHtml, 'Удалить подписку') && str_contains($clientSubscriptionsHtml, 'subscription-control--compact') && str_contains($clientSubscriptionsHtml, 'Настройки подписки') && !str_contains($clientSubscriptionsHtml, 'xtls-rprx-vision') && str_contains($nodeFormSource, 'Flow для всех клиентов узла') && str_contains($promotionsHtml, 'Новая кампания'), 'manual subscription, compact independent subscription controls, deletion, node Flow, 3X-UI rebind and promotions render');
    $assert(str_contains($clientReferralsHtml, '/referral-balance') && str_contains($clientReferralsHtml, 'Установить точный баланс') && str_contains($clientReferralsHtml, 'История баланса') && str_contains($clientReferralsHtml, '+20,50 ₽'), 'admin client profile renders referral balance editor and transaction history');
    $assert(
        str_contains($clientKeysHtml, 'Германия VLESS')
        && str_contains($clientKeysHtml, 'data-admin-copy-text=')
        && str_contains($clientKeysHtml, 'data-admin-copy-all')
        && str_contains($clientKeysHtml, 'Скопировать все ключи')
        && !str_contains(strip_tags($clientKeysHtml), 'vless://secret-key'),
        'client key tab shows server names with individual and copy-all controls without visible raw keys'
    );
    $assert(
        str_contains($clientDevicesHtml, 'Контроль подключений')
        && str_contains($clientDevicesHtml, 'Возможна массовая передача ключа')
        && str_contains($clientDevicesHtml, 'Автоблокировка IP не работает')
        && str_contains($clientDevicesHtml, '203.0.113.10')
        && str_contains($clientDevicesHtml, '/connections/sync'),
        'admin connection control renders server activity, full IPs, limiter warning and manual sync'
    );

    $ticket = (new TicketService())->create($user, 'Проверка тикета');
    $assert((int) $ticket['user_id'] === (int) $user['id'], 'SQLite ticket transaction');

    $pdo->prepare('INSERT INTO admins (username,password_hash,display_name,role,is_active) VALUES (?,?,?,"owner",1)')
        ->execute(['admin', password_hash('test-password-123', PASSWORD_DEFAULT), 'Тест']);
    $settings = new SettingsService();
    $settings->saveMany(['app.name' => 'Тест DNS', 'subscriptions.announcement' => 'Новость', 'subscriptions.website_url' => 'https://dns.example.test', 'subscriptions.support_url' => 'https://support.example.test', 'subscriptions.notice_expired' => 'Продлите подписку', 'subscriptions.notice_deleted' => 'Подписка удалена навсегда', 'subscriptions.notice_device_limit' => 'Освободите устройство', 'subscriptions.notice_hwid_missing' => 'Приложение не передало HWID', 'subscriptions.expired_cleanup_enabled' => true, 'about.enabled' => true, 'about.title' => 'О нашем DNS', 'about.text' => 'Текст о сервисе', 'about.privacy_url' => '/instructions/privacy', 'about.terms_url' => 'https://legal.example.test/terms', 'telegram.username' => 'test_dns_bot', 'telegram.detected_support_forum_id' => '-1001234567890', 'telegram.gate_captcha_enabled' => true, 'telegram.gate_subscription_enabled' => true, 'telegram.gate_channels' => 'Тестовый | @public_channel | https://t.me/public_channel', 'yookassa.vat_code' => 11, 'yookassa.tax_system_code' => 2, 'yookassa.receipt_description' => 'Доступ {name}']);
    $savedSettings = $settings->all();
    $assert($savedSettings['app.name'] === 'Тест DNS', 'encrypted SQLite settings');
    $assert($savedSettings['subscriptions.announcement'] === 'Новость' && $savedSettings['subscriptions.support_url'] === 'https://support.example.test', 'subscription app metadata settings');
    $assert($savedSettings['subscriptions.notice_expired'] === 'Продлите подписку' && $savedSettings['subscriptions.notice_hwid_missing'] === 'Приложение не передало HWID', 'custom subscription notices persist in DNS infrastructure settings');
    $assert((string) $savedSettings['subscriptions.expired_cleanup_enabled'] === '1', 'expired subscription cleanup setting');
    $assert((string) $savedSettings['about.enabled'] === '1' && $savedSettings['about.privacy_url'] === '/instructions/privacy' && $savedSettings['about.terms_url'] === 'https://legal.example.test/terms', 'About block and legal article links persist in settings');
    $assert((string) $savedSettings['pricing.sber_usdt_enabled'] === '1' && (string) $savedSettings['pricing.sber_remote_refresh_enabled'] === '0' && (float) $savedSettings['pricing.sber_usd_sell_rate'] === 93.75 && $savedSettings['pricing.sber_rate_source'] === 'manual', 'automatic USDT pricing and manual Sber fallback settings persist');
    $assert((int) $savedSettings['yookassa.vat_code'] === 11 && (int) $savedSettings['yookassa.tax_system_code'] === 2 && $savedSettings['yookassa.receipt_description'] === 'Доступ {name}', 'YooKassa receipt settings');
    $assert($savedSettings['telegram.detected_support_forum_id'] === '-1001234567890', 'detected Telegram forum settings');
    $botSettingsHtml = $renderTemplate('admin/bot-settings', [
        'admin' => ['role' => 'owner'],
        'values' => $savedSettings,
        'cabinetUrl' => 'https://cabinet.example.test',
    ]);
    $assert(
        (string) $savedSettings['telegram.gate_captcha_enabled'] === '1'
        && (string) $savedSettings['telegram.gate_subscription_enabled'] === '1'
        && str_contains($botSettingsHtml, 'Защита от ботов')
        && str_contains($botSettingsHtml, 'name="telegram_gate_channels"')
        && substr_count($botSettingsHtml, 'name="telegram_gate_') === 3,
        'bot access gate settings persist and render in the owner panel'
    );
    $backupAdminHtml = $renderTemplate('admin/backups', [
        'admin' => ['role' => 'owner'],
        'values' => $savedSettings,
        'records' => [],
        'imports' => [],
        'previews' => [],
        'plans' => [['id' => $planId, 'name' => 'Тестовый тариф', 'is_active' => 1, 'device_limit' => 5, 'traffic_gb' => 0]],
    ]);
    $assert(
        str_contains($backupAdminHtml, 'Автоматический полный бекап')
        && str_contains($backupAdminHtml, 'Только настройки')
        && str_contains($backupAdminHtml, 'Перенос пользователей из старого бота')
        && str_contains($routerSource, '/admin/backups/imports/analyze')
        && str_contains((string) file_get_contents(BASE_PATH . '/src/Cron/CronRunner.php'), 'runScheduled')
        && str_contains((string) file_get_contents(BASE_PATH . '/src/Cron/CronRunner.php'), 'ConnectionActivityService')
        && str_contains((string) file_get_contents(BASE_PATH . '/bin/cron.php'), 'new CronRunner'),
        'owner backup screen, legacy import route and CLI schedule render'
    );

    $faq = new SupportFaqService();
    $faq->saveCategory(['code' => 'connection', 'title' => 'Подключение', 'sort_order' => 10, 'is_active' => 1]);
    $faq->saveItem(['code' => 'no_access', 'category_code' => 'connection', 'question' => 'Нет подключения?', 'answer' => 'Обновите подписку.', 'sort_order' => 10, 'is_active' => 1]);
    $assert(count($faq->categories(true)) === 1 && ($faq->item('no_access')['answer'] ?? '') === 'Обновите подписку.', 'managed support FAQ');

    $botMenu = new BotMenuService();
    $botMenu->ensureDefaults();
    $defaultButtons = $botMenu->all('inline');
    $accessButton = array_values(array_filter($defaultButtons, static fn (array $button): bool => ($button['action_value'] ?? '') === 'access'))[0] ?? [];
    $referralButton = array_values(array_filter($defaultButtons, static fn (array $button): bool => ($button['action_value'] ?? '') === 'referral'))[0] ?? [];
    $assert(count($defaultButtons) === 7 && ($defaultButtons[0]['label'] ?? '') === 'Тарифы и покупка' && ($accessButton['label'] ?? '') === 'Мой DNS' && ($referralButton['label'] ?? '') === 'Реферальная программа', 'built-in Telegram menu is loaded into the editor with DNS branding and referrals');
    $botMenu->save(['id' => $defaultButtons[0]['id'], 'menu_type' => 'inline', 'row_number' => 1, 'column_number' => 1, 'label' => 'Поддержка', 'emoji' => '💬', 'button_style' => 'primary', 'action_type' => 'callback', 'action_value' => 'support', 'is_active' => 1]);
    $botMenu->save(['menu_type' => 'reply', 'row_number' => 1, 'column_number' => 1, 'label' => 'Кабинет', 'emoji' => '👤', 'button_style' => 'success', 'action_type' => 'url', 'action_value' => 'https://cabinet.example.test', 'is_active' => 1]);
    $inlineMenu = $botMenu->inlineMarkup();
    $replyMenu = $botMenu->replyMarkup();
    $assert(($inlineMenu['inline_keyboard'][0][0]['style'] ?? '') === 'primary' && ($inlineMenu['inline_keyboard'][0][0]['callback_data'] ?? '') === 'support', 'editable inline bot menu style and action');
    $assert(($replyMenu['keyboard'][0][0]['style'] ?? '') === 'success' && ($botMenu->findReplyByText('👤 Кабинет')['action_value'] ?? '') === 'https://cabinet.example.test', 'editable persistent reply bot menu');
    $botMenu->save(['menu_type' => 'inline', 'row_number' => 5, 'column_number' => 1, 'label' => 'Назад', 'emoji' => '‹', 'button_style' => 'default', 'action_type' => 'callback', 'action_value' => 'back', 'is_active' => 1]);
    $botMenu->save(['menu_type' => 'inline', 'row_number' => 5, 'column_number' => 2, 'label' => 'Главное меню', 'emoji' => '⌂', 'button_style' => 'primary', 'action_type' => 'callback', 'action_value' => 'start', 'is_active' => 1]);
    $botTextService = new BotTextService();
    $customBotTexts = $botTextService->values();
    $customBotTexts['welcome'] = '<b>Проверочное приветствие DNS</b>';
    $customBotTexts['access_card'] = '<b>{name}</b>\\nСтатус: {status}\\nДо: {expires}\\nУстройств: до {devices}\\n\\nСсылка подписки:\\n<code>{url}</code>';
    $botTextService->save($customBotTexts);
    $renderedAccessCard = $botTextService->render('access_card', ['name' => 'Старт #7', 'status' => 'активен', 'expires' => '23.08.2027 18:21', 'devices' => '7', 'url' => 'https://sub.example.test/s/token']);
    $assert(
        $botTextService->render('welcome') === '<b>Проверочное приветствие DNS</b>'
        && str_contains($renderedAccessCard, "<b>Старт #7</b>\nСтатус: активен\nДо: 23.08.2027 18:21")
        && !str_contains($renderedAccessCard, '\\n'),
        'all Telegram bot texts are editable, support variables and convert escaped newlines to real line breaks'
    );
    $enabledBotTexts = $botTextService->enabled();
    unset($enabledBotTexts['reply_menu_hint']);
    $botTextService->save($customBotTexts, $enabledBotTexts);
    $assert($botTextService->render('reply_menu_hint') === '' && !$botTextService->isEnabled('reply_menu_hint') && $botTextService->isEnabled('button_menu'), 'individual bot messages can be hidden while mandatory button labels remain enabled');
    $messagesBeforeHiddenText = count($telegramProbe->messages);
    $telegramWithHiddenText = new TelegramApi('test-token', $telegramProbe);
    $telegramWithHiddenText->sendMessage((int) $user['telegram_id'], '');
    $telegramWithHiddenText->sendMessage((int) $user['telegram_id'], '', ['inline_keyboard' => [[['text' => 'Открыть', 'callback_data' => 'main']]]]);
    $mediaMarkup = ['inline_keyboard' => [[['text' => 'Ссылка', 'url' => 'https://example.test']]]];
    $telegramWithHiddenText->sendPhoto((int) $user['telegram_id'], 'https://example.test/photo.jpg', 'Фото', $mediaMarkup);
    $telegramWithHiddenText->sendVideo((int) $user['telegram_id'], 'https://example.test/video.mp4', 'Видео', $mediaMarkup);
    $mediaPayloads = array_slice($telegramProbe->telegramPayloads, -2);
    $assert(
        count($telegramProbe->messages) === $messagesBeforeHiddenText + 1
        && end($telegramProbe->messages) === "\u{2063}",
        'disabled standalone bot text is not sent, while a button-only message uses an invisible required separator'
    );
    $assert(
        ($mediaPayloads[0]['reply_markup'] ?? null) === $mediaMarkup
        && ($mediaPayloads[1]['reply_markup'] ?? null) === $mediaMarkup,
        'Telegram photo and video posts preserve inline buttons'
    );
    $gateProbe = new class extends HttpClient {
        public string $membership = 'left';
        public array $calls = [];

        public function request(
            string $method,
            string $url,
            array $headers = [],
            array|string|null $body = null,
            bool $verifyTls = true,
            ?string $basicAuth = null,
            int $timeout = 20
        ): array {
            $apiMethod = basename((string) parse_url($url, PHP_URL_PATH));
            $this->calls[] = ['method' => $apiMethod, 'body' => $body];
            $result = $apiMethod === 'getChatMember'
                ? ['status' => $this->membership]
                : ($apiMethod === 'answerCallbackQuery' ? true : ['message_id' => 1]);
            $json = ['ok' => true, 'result' => $result];
            return ['status' => 200, 'headers' => [], 'body' => json_encode($json, JSON_THROW_ON_ERROR), 'json' => $json];
        }
    };
    Config::set('telegram.gate_captcha_enabled', true);
    Config::set('telegram.gate_subscription_enabled', true);
    Config::set('telegram.gate_channels', 'Тестовый канал | @public_channel | https://t.me/public_channel');
    $gateTelegram = new TelegramApi('test-token', $gateProbe);
    $pdo->prepare('UPDATE plans SET auto_demo_enabled=1,demo_duration_days=2 WHERE id=?')->execute([$planId]);
    $gateUsers = new UserService(new AutoDemoService(new ProvisioningService(
        telegram: $gateTelegram,
        clientFactory: $fakeClientFactory,
        botTexts: $botTextService,
    )));
    $gateBot = new BotService(telegram: $gateTelegram, users: $gateUsers, botTexts: $botTextService);
    $gateFrom = ['id' => 100010, 'username' => 'gate_user', 'first_name' => 'Проверка'];
    $gateBot->handle(['message' => ['message_id' => 700, 'chat' => ['id' => 100010, 'type' => 'private'], 'from' => $gateFrom, 'text' => '/start']]);
    $gateUser = (new UserService())->findByTelegramId(100010) ?: throw new RuntimeException('Gate test user missing');
    $demoBeforeCaptcha = (int) $pdo->query('SELECT COUNT(*) FROM auto_demo_grants WHERE user_id=' . (int) $gateUser['id'])->fetchColumn();
    $gateRow = $pdo->query('SELECT * FROM bot_access_checks WHERE user_id=' . (int) $gateUser['id'])->fetch(PDO::FETCH_ASSOC);
    $correctChoice = null;
    foreach (range(0, 3) as $choice) {
        $candidate = hash_hmac('sha256', (int) $gateUser['id'] . '|' . $gateRow['captcha_token'] . '|' . $choice, (string) Config::get('app.key'));
        if (hash_equals((string) $gateRow['captcha_answer_hash'], $candidate)) {
            $correctChoice = $choice;
        }
    }
    $screenCalls = static fn (array $calls): array => array_values(array_filter(
        $calls,
        static fn (array $call): bool => in_array($call['method'], ['sendMessage', 'editMessageText'], true),
    ));
    $initialGateScreens = $screenCalls($gateProbe->calls);
    $gateBot->handle(['callback_query' => [
        'id' => 'gate-old-button',
        'from' => $gateFrom,
        'data' => 'plans',
        'message' => ['message_id' => 700, 'chat' => ['id' => 100010, 'type' => 'private']],
    ]]);
    $afterBypassScreens = $screenCalls($gateProbe->calls);
    $lastBypassScreen = end($afterBypassScreens)['body'] ?? [];
    $gateBot->handle(['callback_query' => [
        'id' => 'gate-captcha-correct',
        'from' => $gateFrom,
        'data' => BotAccessGate::CAPTCHA_CALLBACK_PREFIX . $gateRow['captcha_token'] . ':' . $correctChoice,
        'message' => ['message_id' => 700, 'chat' => ['id' => 100010, 'type' => 'private']],
    ]]);
    $afterCaptchaScreens = $screenCalls($gateProbe->calls);
    $lastCaptchaScreen = end($afterCaptchaScreens)['body'] ?? [];
    $captchaPassedAt = (string) $pdo->query('SELECT captcha_passed_at FROM bot_access_checks WHERE user_id=' . (int) $gateUser['id'])->fetchColumn();
    $demoAfterCaptchaBeforeSubscription = (int) $pdo->query('SELECT COUNT(*) FROM auto_demo_grants WHERE user_id=' . (int) $gateUser['id'])->fetchColumn();
    $gateProbe->membership = 'member';
    $gateBot->handle(['callback_query' => [
        'id' => 'gate-subscription-ok',
        'from' => $gateFrom,
        'data' => BotAccessGate::SUBSCRIPTION_CALLBACK,
        'message' => ['message_id' => 700, 'chat' => ['id' => 100010, 'type' => 'private']],
    ]]);
    $afterAccessScreens = $screenCalls($gateProbe->calls);
    $lastAccessScreen = end($afterAccessScreens)['body'] ?? [];
    $subscriptionPassedAt = (string) $pdo->query('SELECT subscription_passed_at FROM bot_access_checks WHERE user_id=' . (int) $gateUser['id'])->fetchColumn();
    $demoAfterGate = (string) $pdo->query('SELECT status FROM auto_demo_grants WHERE user_id=' . (int) $gateUser['id'])->fetchColumn();
    $gateProbe->membership = 'left';
    $pdo->prepare('UPDATE bot_access_checks SET subscription_passed_at=? WHERE user_id=?')->execute([Database::after('-10 minutes'), (int) $gateUser['id']]);
    $gateBot->handle(['callback_query' => [
        'id' => 'gate-expired-membership-cache',
        'from' => $gateFrom,
        'data' => 'plans',
        'message' => ['message_id' => 700, 'chat' => ['id' => 100010, 'type' => 'private']],
    ]]);
    $afterExpiredScreens = $screenCalls($gateProbe->calls);
    $lastExpiredScreen = end($afterExpiredScreens)['body'] ?? [];
    $membershipChecks = array_filter($gateProbe->calls, static fn (array $call): bool => $call['method'] === 'getChatMember');
    $assert(
        $correctChoice !== null
        && $demoBeforeCaptcha === 0
        && $demoAfterCaptchaBeforeSubscription === 0
        && $demoAfterGate === 'active'
        && str_contains((string) (($initialGateScreens[0]['body']['text'] ?? '')), 'Проверка безопасности')
        && str_contains((string) ($lastBypassScreen['text'] ?? ''), 'Проверка безопасности')
        && !str_contains((string) ($lastBypassScreen['text'] ?? ''), 'Выберите тариф')
        && $captchaPassedAt !== ''
        && str_contains((string) ($lastCaptchaScreen['text'] ?? ''), 'Подпишитесь на канал')
        && $subscriptionPassedAt !== ''
        && str_contains((string) ($lastAccessScreen['text'] ?? ''), 'Проверочное приветствие DNS')
        && str_contains((string) ($lastExpiredScreen['text'] ?? ''), 'Подпишитесь на канал')
        && count($membershipChecks) >= 3,
        'Telegram bot gate blocks old callbacks and automatic demo, requires CAPTCHA and channel membership, then grants demo and opens the menu'
    );
    $pdo->exec('UPDATE plans SET auto_demo_enabled=0');
    Config::set('telegram.gate_captcha_enabled', false);
    Config::set('telegram.gate_subscription_enabled', false);
    Config::set('telegram.gate_channels', '');
    Config::set('telegram.support_forum_id', '');
    $ticketTelegramService = new TicketService($telegramWithHiddenText, $botTextService);
    $telegramTicketBot = new BotService(
        telegram: $telegramWithHiddenText,
        tickets: $ticketTelegramService,
        botTexts: $botTextService,
    );
    $compactPlansBot = new BotService(
        telegram: $telegramWithHiddenText,
        botTexts: $botTextService,
    );
    $compactPlansOffset = count($telegramProbe->telegramPayloads);
    $compactCallbackBase = [
        'from' => ['id' => (int) $user['telegram_id'], 'username' => (string) ($user['username'] ?? ''), 'first_name' => (string) ($user['first_name'] ?? 'Клиент')],
        'message' => ['message_id' => 501, 'chat' => ['id' => (int) $user['telegram_id'], 'type' => 'private']],
    ];
    $compactPlansBot->handle(['callback_query' => $compactCallbackBase + ['id' => 'plans-list-test', 'data' => 'plans']]);
    $compactPlansPayloads = array_slice($telegramProbe->telegramPayloads, $compactPlansOffset);
    $compactListPayload = $compactPlansPayloads[0] ?? [];
    $compactListButtons = $compactListPayload['reply_markup']['inline_keyboard'] ?? [];
    $compactListCallbacks = [];
    $compactCatalogUrl = '';
    foreach ($compactListButtons as $row) {
        foreach ($row as $button) {
            if (isset($button['callback_data'])) {
                $compactListCallbacks[] = (string) $button['callback_data'];
            }
            if (($button['text'] ?? '') === 'Открыть каталог') {
                $compactCatalogUrl = (string) ($button['url'] ?? '');
            }
        }
    }
    $assert(
        (int) ($compactListPayload['message_id'] ?? 0) === 501
        && str_contains((string) ($compactListPayload['text'] ?? ''), 'Выберите тариф')
        && in_array('plan:' . $planId, $compactListCallbacks, true)
        && !array_filter($compactListCallbacks, static fn (string $callback): bool => str_starts_with($callback, 'buy:'))
        && str_ends_with($compactCatalogUrl, '/#plans'),
        'Telegram tariff catalog edits one message and shows compact plan buttons plus the web catalog'
    );
    $compactDetailOffset = count($telegramProbe->telegramPayloads);
    $compactPlansBot->handle(['callback_query' => $compactCallbackBase + ['id' => 'plan-detail-test', 'data' => 'plan:' . $planId]]);
    $compactDetailPayloads = array_slice($telegramProbe->telegramPayloads, $compactDetailOffset);
    $compactDetailPayload = $compactDetailPayloads[0] ?? [];
    $compactDetailCallbacks = [];
    foreach (($compactDetailPayload['reply_markup']['inline_keyboard'] ?? []) as $row) {
        foreach ($row as $button) {
            $compactDetailCallbacks[] = (string) ($button['callback_data'] ?? '');
        }
    }
    $assert(
        (int) ($compactDetailPayload['message_id'] ?? 0) === 501
        && str_contains((string) ($compactDetailPayload['text'] ?? ''), '<b>' . $periodPlan['name'] . '</b>')
        && in_array('buy:' . $planId . ':' . $purchase30Key, $compactDetailCallbacks, true)
        && in_array('buy:' . $planId . ':' . $purchase90Key, $compactDetailCallbacks, true)
        && in_array('plans', $compactDetailCallbacks, true),
        'Telegram plan button opens its detailed card with periods and a compact back action'
    );
    $compactPaymentOffset = count($telegramProbe->telegramPayloads);
    $compactPlansBot->handle(['callback_query' => $compactCallbackBase + ['id' => 'plan-payment-test', 'data' => 'buy:' . $planId . ':' . $purchase30Key]]);
    $compactPaymentPayloads = array_slice($telegramProbe->telegramPayloads, $compactPaymentOffset);
    $compactPaymentPayload = $compactPaymentPayloads[0] ?? [];
    $compactPaymentCallbacks = [];
    foreach (($compactPaymentPayload['reply_markup']['inline_keyboard'] ?? []) as $row) {
        foreach ($row as $button) {
            $compactPaymentCallbacks[] = (string) ($button['callback_data'] ?? '');
        }
    }
    $assert(
        (int) ($compactPaymentPayload['message_id'] ?? 0) === 501
        && str_contains((string) ($compactPaymentPayload['text'] ?? ''), 'Срок: 30 дней')
        && in_array('plan:' . $planId, $compactPaymentCallbacks, true),
        'Telegram period choice reuses the same message and returns to the selected tariff'
    );
    $telegramCloseTicket = $ticketTelegramService->create($user, 'Закройте этот тестовый тикет');
    $ticketPayloadOffset = count($telegramProbe->telegramPayloads);
    $telegramTicketBot->handle(['callback_query' => [
        'id' => 'ticket-open-test',
        'from' => ['id' => (int) $user['telegram_id'], 'username' => (string) ($user['username'] ?? ''), 'first_name' => (string) ($user['first_name'] ?? 'Клиент')],
        'data' => 'ticket:' . (int) $telegramCloseTicket['id'],
    ]]);
    $ticketTelegramService->addOperatorMessage($telegramCloseTicket, 'Ответ поддержки');
    $telegramTicketBot->handle(['callback_query' => [
        'id' => 'ticket-close-test',
        'from' => ['id' => (int) $user['telegram_id'], 'username' => (string) ($user['username'] ?? ''), 'first_name' => (string) ($user['first_name'] ?? 'Клиент')],
        'data' => 'ticket:close:' . (int) $telegramCloseTicket['id'],
    ]]);
    $telegramTicketBot->handle(['callback_query' => [
        'id' => 'ticket-support-test',
        'from' => ['id' => (int) $user['telegram_id'], 'username' => (string) ($user['username'] ?? ''), 'first_name' => (string) ($user['first_name'] ?? 'Клиент')],
        'data' => 'support',
    ]]);
    $ticketPayloads = array_slice($telegramProbe->telegramPayloads, $ticketPayloadOffset);
    $ticketCloseButtonFound = false;
    $ticketClosedListFound = false;
    $ticketClosedActionsFound = false;
    foreach ($ticketPayloads as $payload) {
        $callbacks = [];
        foreach (($payload['reply_markup']['inline_keyboard'] ?? []) as $row) {
            foreach ($row as $button) {
                $callbacks[] = (string) ($button['callback_data'] ?? '');
                $ticketCloseButtonFound = $ticketCloseButtonFound || ($button['callback_data'] ?? '') === 'ticket:close:' . (int) $telegramCloseTicket['id'];
                $ticketClosedListFound = $ticketClosedListFound || (
                    str_starts_with((string) ($button['text'] ?? ''), '✅ #' . $telegramCloseTicket['public_id'])
                    && ($button['callback_data'] ?? '') === 'ticket:' . (int) $telegramCloseTicket['id']
                );
            }
        }
        $ticketClosedActionsFound = $ticketClosedActionsFound || (in_array('ticket:new', $callbacks, true) && in_array('support', $callbacks, true));
    }
    $closedTicketRow = $ticketTelegramService->find((int) $telegramCloseTicket['id']);
    $assert(
        ($closedTicketRow['status'] ?? '') === 'closed'
        && $ticketCloseButtonFound
        && $ticketClosedListFound
        && $ticketClosedActionsFound
        && str_contains(implode("\n", $telegramProbe->messages), '✅ <b>Обращение #' . $telegramCloseTicket['public_id'] . ' закрыто.'),
        'Telegram open-ticket messages include a close action and closed tickets remain in support history with a check mark'
    );

    $t04ChatA = '-1007000000001';
    $t04ChatB = '-1007000000002';
    $t04Topic = 77;
    $insertT04Admin = $pdo->prepare(
        'INSERT INTO admins (username,password_hash,display_name,telegram_id,role,is_active) VALUES (?,?,?,?,"operator",?)'
    );
    $insertT04Admin->execute(['t04_authorized', password_hash('test-password-123', PASSWORD_DEFAULT), 'T04 authorized', 910000001, 1]);
    $t04AuthorizedAdminId = (int) $pdo->lastInsertId();
    $insertT04Admin->execute(['t04_disabled', password_hash('test-password-123', PASSWORD_DEFAULT), 'T04 disabled', 910000002, 0]);
    $t04DisabledAdminId = (int) $pdo->lastInsertId();
    $insertT04Admin->execute(['t04_no_grant', password_hash('test-password-123', PASSWORD_DEFAULT), 'T04 no grant', 910000003, 1]);
    $t04NoGrantAdminId = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO admin_permissions (admin_id,section_key) VALUES (?,'support')")->execute([$t04AuthorizedAdminId]);
    $pdo->prepare("INSERT INTO admin_permissions (admin_id,section_key) VALUES (?,'support')")->execute([$t04DisabledAdminId]);

    $insertT04Ticket = $pdo->prepare(
        'INSERT INTO tickets (public_id,user_id,subject,status,forum_chat_id,forum_topic_id,forum_mapping_status)
         VALUES (?,?,?,"waiting_support",?,?,?)'
    );
    $createT04Ticket = static function (
        string $publicId,
        string $subject,
        ?string $chatId,
        int $topicId,
        string $mappingStatus,
    ) use ($insertT04Ticket, $pdo, $user): int {
        $insertT04Ticket->execute([$publicId, $user['id'], $subject, $chatId, $topicId, $mappingStatus]);
        return (int) $pdo->lastInsertId();
    };
    $t04TicketA = $createT04Ticket('T04CHAT00001', 'Chat A', $t04ChatA, $t04Topic, TicketService::FORUM_MAPPING_ACTIVE);
    $t04TicketB = $createT04Ticket('T04CHAT00002', 'Chat B', $t04ChatB, $t04Topic, TicketService::FORUM_MAPPING_ACTIVE);
    $t04MemberTicket = $createT04Ticket('T04MEMBER001', 'Ordinary member', $t04ChatA, 78, TicketService::FORUM_MAPPING_ACTIVE);
    $t04DisabledTicket = $createT04Ticket('T04DISABLED1', 'Disabled admin', $t04ChatA, 79, TicketService::FORUM_MAPPING_ACTIVE);
    $t04NoGrantTicket = $createT04Ticket('T04NOGRANT01', 'No grant', $t04ChatA, 80, TicketService::FORUM_MAPPING_ACTIVE);
    $t04CloseTicket = $createT04Ticket('T04CLOSE001', 'Close action', $t04ChatA, 81, TicketService::FORUM_MAPPING_ACTIVE);
    $t04TemplateTicket = $createT04Ticket('T04TPL00001', 'Template action', $t04ChatA, 82, TicketService::FORUM_MAPPING_ACTIVE);
    $t04QuarantinedTicket = $createT04Ticket('T04LEGACY001', 'Legacy mapping', null, 83, TicketService::FORUM_MAPPING_QUARANTINED);
    $t04InvalidActorTicket = $createT04Ticket('T04INVALID01', 'Invalid actor', $t04ChatA, 84, TicketService::FORUM_MAPPING_ACTIVE);
    $pdo->prepare('INSERT INTO reply_templates (code,title,body,is_active) VALUES (?,?,?,1)')
        ->execute(['t04_answer', 'T04 answer', 'Проверочный шаблон T04']);

    $t04TelegramService = new TicketService($telegramWithHiddenText, $botTextService);
    $t04Bot = new BotService(telegram: $telegramWithHiddenText, tickets: $t04TelegramService, botTexts: $botTextService);
    $t04ForumMessage = static function (string $chatId, int $topicId, ?int $actorId, string $text, int $messageId): array {
        $message = [
            'message_id' => $messageId,
            'chat' => ['id' => $chatId, 'type' => 'supergroup', 'is_forum' => true],
            'message_thread_id' => $topicId,
            'text' => $text,
        ];
        if ($actorId !== null) {
            $message['from'] = ['id' => $actorId, 'is_bot' => false, 'first_name' => 'T04 actor'];
        }
        return ['message' => $message];
    };

    Config::set('telegram.support_forum_id', $t04ChatA);
    $t04Bot->handle($t04ForumMessage($t04ChatA, $t04Topic, 910000001, 'Ответ только в chat A', 8001));
    $t04DeniedRemoteBefore = count($telegramProbe->telegramPayloads);
    $t04Bot->handle($t04ForumMessage($t04ChatA, 78, 919999999, 'Недопустимый ответ member', 8002));
    $t04Bot->handle($t04ForumMessage($t04ChatA, 78, 919999999, 'Недопустимый ответ member', 8003));
    $t04Bot->handle($t04ForumMessage($t04ChatA, 78, 919999999, '/close', 8004));
    $t04Bot->handle($t04ForumMessage($t04ChatA, 79, 910000002, '/close', 8005));
    $t04Bot->handle($t04ForumMessage($t04ChatA, 80, 910000003, '/tpl t04_answer', 8006));
    $t04Bot->handle($t04ForumMessage($t04ChatA, 83, 910000001, 'Legacy must stay quarantined', 8007));
    $t04Bot->handle($t04ForumMessage($t04ChatA, 84, null, 'Missing Telegram actor', 8008));
    $t04DeniedRemoteAfter = count($telegramProbe->telegramPayloads);
    $t04Bot->handle($t04ForumMessage($t04ChatA, 81, 910000001, '/close', 8009));
    $t04Bot->handle($t04ForumMessage($t04ChatA, 82, 910000001, '/tpl t04_answer', 8010));
    Config::set('telegram.support_forum_id', $t04ChatB);
    $t04Bot->handle($t04ForumMessage($t04ChatB, $t04Topic, 910000001, 'Ответ только в chat B', 8011));

    $t04OperatorRows = $pdo->query(
        'SELECT ticket_id,admin_id,body FROM ticket_messages
         WHERE ticket_id IN (' . implode(',', [$t04TicketA, $t04TicketB, $t04MemberTicket, $t04DisabledTicket, $t04NoGrantTicket, $t04TemplateTicket, $t04QuarantinedTicket, $t04InvalidActorTicket]) . ')
           AND sender_type="operator" ORDER BY ticket_id,id'
    )->fetchAll(PDO::FETCH_ASSOC);
    $t04OperatorByTicket = [];
    foreach ($t04OperatorRows as $row) {
        $t04OperatorByTicket[(int) $row['ticket_id']][] = $row;
    }
    $t04CloseRow = $t04TelegramService->find($t04CloseTicket);
    $t04CloseAdminId = (int) $pdo->query(
        'SELECT COALESCE(admin_id,0) FROM ticket_messages WHERE ticket_id=' . $t04CloseTicket . ' AND sender_type="system" ORDER BY id DESC LIMIT 1'
    )->fetchColumn();
    $t04DeniedStatuses = $pdo->query(
        'SELECT id,status FROM tickets WHERE id IN (' . implode(',', [
            $t04MemberTicket,
            $t04DisabledTicket,
            $t04NoGrantTicket,
            $t04QuarantinedTicket,
            $t04InvalidActorTicket,
        ]) . ')'
    )->fetchAll(PDO::FETCH_KEY_PAIR);
    $t04AuditRows = $pdo->query(
        "SELECT admin_id,user_id,action,entity_id,context,created_at FROM audit_log WHERE action LIKE 'telegram.support.%' ORDER BY id"
    )->fetchAll(PDO::FETCH_ASSOC);
    $t04AuditActions = array_count_values(array_column($t04AuditRows, 'action'));
    $t04AuditText = implode("\n", array_map(static fn (array $row): string => (string) $row['context'], $t04AuditRows));
    $t04AuditComplete = array_reduce($t04AuditRows, static function (bool $complete, array $row): bool {
        $context = json_decode((string) $row['context'], true);
        return $complete
            && (string) ($row['entity_id'] ?? '') !== ''
            && (string) ($row['created_at'] ?? '') !== ''
            && is_array($context)
            && (string) ($context['telegram_actor_id'] ?? '') !== ''
            && (int) ($context['forum_topic_id'] ?? 0) > 0
            && in_array($context['decision'] ?? '', ['allowed', 'denied'], true);
    }, true);
    $assert(
        count($t04OperatorByTicket[$t04TicketA] ?? []) === 1
        && count($t04OperatorByTicket[$t04TicketB] ?? []) === 1
        && ($t04OperatorByTicket[$t04TicketA][0]['body'] ?? '') === 'Ответ только в chat A'
        && ($t04OperatorByTicket[$t04TicketB][0]['body'] ?? '') === 'Ответ только в chat B'
        && (int) ($t04OperatorByTicket[$t04TicketA][0]['admin_id'] ?? 0) === $t04AuthorizedAdminId
        && (int) ($t04OperatorByTicket[$t04TicketB][0]['admin_id'] ?? 0) === $t04AuthorizedAdminId,
        'T04 identical topic IDs in two chats resolve by exact composite key and preserve authorized actor attribution',
    );
    $assert(
        !isset($t04OperatorByTicket[$t04MemberTicket])
        && !isset($t04OperatorByTicket[$t04DisabledTicket])
        && !isset($t04OperatorByTicket[$t04NoGrantTicket])
        && !isset($t04OperatorByTicket[$t04QuarantinedTicket])
        && !isset($t04OperatorByTicket[$t04InvalidActorTicket])
        && count(array_filter($t04DeniedStatuses, static fn (string $status): bool => $status !== 'waiting_support')) === 0
        && $t04DeniedRemoteAfter === $t04DeniedRemoteBefore
        && ($t04CloseRow['status'] ?? '') === 'closed'
        && $t04CloseAdminId === $t04AuthorizedAdminId
        && count($t04OperatorByTicket[$t04TemplateTicket] ?? []) === 1
        && ($t04OperatorByTicket[$t04TemplateTicket][0]['body'] ?? '') === 'Проверочный шаблон T04',
        'T04 allows reply/template/close only for an active mapped support admin and fails closed for member, disabled, no-grant, invalid and quarantined actors',
    );
    $assert(
        ($t04AuditActions['telegram.support.reply.allowed'] ?? 0) === 2
        && ($t04AuditActions['telegram.support.close.allowed'] ?? 0) === 1
        && ($t04AuditActions['telegram.support.template.allowed'] ?? 0) === 1
        && ($t04AuditActions['telegram.support.reply.denied'] ?? 0) >= 3
        && ($t04AuditActions['telegram.support.close.denied'] ?? 0) >= 2
        && ($t04AuditActions['telegram.support.template.denied'] ?? 0) >= 1
        && $t04AuditComplete
        && !str_contains($t04AuditText, 'Ответ только')
        && !str_contains($t04AuditText, 'Проверочный шаблон')
        && !str_contains($t04AuditText, 'Legacy must')
        && !str_contains($t04AuditText, 'message_id'),
        'T04 audit records actor, ticket, action, decision and timestamp without message bodies or Telegram payloads',
    );
    Config::set('telegram.support_forum_id', '');
    $reminderOriginal = $pdo->query('SELECT status,expires_at FROM subscriptions WHERE id=' . (int) $manualSubscription['id'])->fetch(PDO::FETCH_ASSOC);
    $reminderMoment = new DateTimeImmutable('2026-08-25 12:00:00');
    $reminderExpiry7 = $reminderMoment->modify('+7 days')->setTime(18, 30)->format('Y-m-d H:i:s');
    $pdo->prepare('UPDATE subscriptions SET status="active",expires_at=? WHERE id=?')->execute([$reminderExpiry7, $manualSubscription['id']]);
    Config::set('subscriptions.reminders_enabled', true);
    Config::set('subscriptions.reminder_send_hour', 10);
    Config::set('subscriptions.reminder_7_text', 'Тест: {subscription}, тариф {plan}, до {expires}, дней {days}');
    $reminderService = new SubscriptionReminderService($telegramWithHiddenText);
    $reminderPayloadOffset = count($telegramProbe->telegramPayloads);
    $reminderFirst = $reminderService->run($reminderMoment, true);
    $reminderDuplicate = $reminderService->run($reminderMoment, true);
    $reminderPayloads = array_slice($telegramProbe->telegramPayloads, $reminderPayloadOffset);
    $renewReminderFound = false;
    $subscriptionReminderUrlFound = false;
    foreach ($reminderPayloads as $payload) {
        foreach (($payload['reply_markup']['inline_keyboard'] ?? []) as $row) {
            foreach ($row as $button) {
                $renewReminderFound = $renewReminderFound || ($button['callback_data'] ?? '') === 'renew:' . (int) $manualSubscription['id'];
                $subscriptionReminderUrlFound = $subscriptionReminderUrlFound || str_ends_with((string) ($button['url'] ?? ''), '/s/' . $manualSubscription['subscription_token'] . '/view');
            }
        }
    }
    $reminderExpiry3 = $reminderMoment->modify('+3 days')->setTime(18, 30)->format('Y-m-d H:i:s');
    $pdo->prepare('UPDATE subscriptions SET expires_at=? WHERE id=?')->execute([$reminderExpiry3, $manualSubscription['id']]);
    $reminderRenewedCycle = $reminderService->run($reminderMoment, true);
    $reminderExpiry1 = $reminderMoment->modify('+1 day')->setTime(18, 30)->format('Y-m-d H:i:s');
    $pdo->prepare('UPDATE subscriptions SET status="active",expires_at=? WHERE id=?')->execute([$reminderExpiry1, $manualSubscription['id']]);
    $reminderOneDay = $reminderService->run($reminderMoment, true);
    $reminderExpiry0 = $reminderMoment->setTime(8, 30)->format('Y-m-d H:i:s');
    $pdo->prepare('UPDATE subscriptions SET status="expired",expires_at=? WHERE id=?')->execute([$reminderExpiry0, $manualSubscription['id']]);
    $reminderExpiryDay = $reminderService->run($reminderMoment, true);
    $manualReminderCount = (int) $pdo->query('SELECT COUNT(*) FROM subscription_reminders WHERE subscription_id=' . (int) $manualSubscription['id'] . ' AND status="sent"')->fetchColumn();
    $pdo->prepare('UPDATE subscriptions SET status=?,expires_at=? WHERE id=?')->execute([$reminderOriginal['status'], $reminderOriginal['expires_at'], $manualSubscription['id']]);
    $assert(
        $reminderFirst['sent'] >= 1
        && $reminderFirst['failed'] === 0
        && $reminderRenewedCycle['sent'] >= 1
        && $reminderOneDay['sent'] >= 1
        && $reminderExpiryDay['sent'] >= 1,
        'subscription reminders send at 7, 3, 1 and 0 days, including an already expired subscription on its expiry day'
    );
    $assert(
        $reminderDuplicate['sent'] === 0 && $manualReminderCount === 4,
        'subscription reminder stages never duplicate and a changed expiry starts a new delivery cycle'
    );
    $assert(
        $renewReminderFound
        && $subscriptionReminderUrlFound
        && str_contains(implode("\n", $telegramProbe->messages), 'Тест:')
        && str_contains(implode("\n", $telegramProbe->messages), 'дней 7'),
        'subscription reminder text variables and renewal/open-subscription actions reach Telegram'
    );
    $botMenuHtml = $renderTemplate('admin/bot-menu', ['buttons' => $botMenu->all(), 'callbacks' => BotMenuService::CALLBACKS, 'textDefinitions' => BotTextService::DEFINITIONS, 'botTexts' => $botTextService->values(), 'botTextEnabled' => $botTextService->enabled()]);
    $assert(str_contains($botMenuHtml, 'Живой предпросмотр') && str_contains($botMenuHtml, 'data-bot-menu-editor') && str_contains($botMenuHtml, 'Главное /start') && str_contains($botMenuHtml, 'data-quick-action="back"') && str_contains($botMenuHtml, '<details class="panel bot-texts-panel"') && str_contains($botMenuHtml, 'bot-texts-summary') && str_contains($botMenuHtml, 'Все тексты бота') && str_contains($botMenuHtml, 'name="text_enabled[welcome]"') && str_contains($botMenuHtml, 'Проверочное приветствие DNS'), 'visual Telegram menu editor includes buttons, collapsible texts and per-message visibility controls');

    $adminLayoutSource = (string) file_get_contents(BASE_PATH . '/views/layouts/admin.php');
    $appLayoutSource = (string) file_get_contents(BASE_PATH . '/views/layouts/app.php');
    $cabinetSource = (string) file_get_contents(BASE_PATH . '/views/cabinet.php');
    $subscriptionSource = (string) file_get_contents(BASE_PATH . '/views/subscription/show.php');
    $subscriptionLayoutSource = (string) file_get_contents(BASE_PATH . '/views/layouts/subscription.php');
    $adminAuthLayoutSource = (string) file_get_contents(BASE_PATH . '/views/layouts/admin-auth.php');
    $installSource = (string) file_get_contents(BASE_PATH . '/views/install.php');
    $appCssSource = (string) file_get_contents(BASE_PATH . '/public/assets/app.css');
    $adminCssSource = (string) file_get_contents(BASE_PATH . '/public/assets/admin.css');
    $adminUiSource = (string) file_get_contents(BASE_PATH . '/public/assets/admin-ui.js');
    $adminControllerSource = (string) file_get_contents(BASE_PATH . '/src/Http/AdminController.php');
    $staffSource = (string) file_get_contents(BASE_PATH . '/views/admin/staff.php');
    $botServiceSource = (string) file_get_contents(BASE_PATH . '/src/Telegram/BotService.php');
    $broadcastServiceSource = (string) file_get_contents(BASE_PATH . '/src/Domain/BroadcastService.php');
    $serversSource = (string) file_get_contents(BASE_PATH . '/views/admin/servers.php');
    $subscriptionServiceSource = (string) file_get_contents(BASE_PATH . '/src/Vpn/SubscriptionService.php');
    $promoCodesSource = (string) file_get_contents(BASE_PATH . '/views/admin/promo-codes.php');
    $routesSource = (string) file_get_contents(BASE_PATH . '/public/index.php');
    $updatesSource = (string) file_get_contents(BASE_PATH . '/views/admin/updates.php');
    $broadcastsViewSource = (string) file_get_contents(BASE_PATH . '/views/admin/broadcasts.php');
    $forgotPasswordSource = (string) file_get_contents(BASE_PATH . '/views/forgot-password.php');
    $resetPasswordSource = (string) file_get_contents(BASE_PATH . '/views/reset-password.php');
    $supportShowSource = (string) file_get_contents(BASE_PATH . '/views/support/show.php');
    $instructionsIndexSource = (string) file_get_contents(BASE_PATH . '/views/instructions/index.php');
    $webControllerSource = (string) file_get_contents(BASE_PATH . '/src/Http/WebController.php');
    $emailAuthSource = (string) file_get_contents(BASE_PATH . '/src/Domain/EmailAuthService.php');
    $userServiceSource = (string) file_get_contents(BASE_PATH . '/src/Domain/UserService.php');
    $subscriptionNoticesSource = (string) file_get_contents(BASE_PATH . '/views/admin/subscription-notices.php');
    $subscriptionReminderSource = (string) file_get_contents(BASE_PATH . '/src/Domain/SubscriptionReminderService.php');
    $cronSource = (string) file_get_contents(BASE_PATH . '/src/Cron/CronRunner.php');
    $assert(
        str_contains($staffSource, 'name="telegram_id"')
        && str_contains($staffSource, 'Уникальная связь для действий из support forum.')
        && str_contains($adminControllerSource, 'SELECT id FROM admins WHERE telegram_id=? AND id<>? LIMIT 1')
        && str_contains($adminControllerSource, 'Telegram user ID уже связан с другим сотрудником'),
        'T04 staff UI manages one validated Telegram identity mapping per admin',
    );
    $assert(
        str_contains($adminLayoutSource, 'Клиенты и продажи')
        && str_contains($adminLayoutSource, 'DNS‑инфраструктура')
        && str_contains($adminLayoutSource, 'Маркетинг и бот')
        && str_contains($adminLayoutSource, 'assets/icons/phosphor.css')
        && str_contains($adminLayoutSource, 'assets/images/signal-mark.png')
        && str_contains($cabinetSource, 'class="cabinet-menu"')
        && str_contains($cabinetSource, 'assets/images/night-orbital.png')
        && !str_contains($cabinetSource, 'class="cabinet-logout"')
        && str_contains($cabinetSource, 'class="device-upgrade-form"')
        && str_contains($cabinetSource, 'class="device-upgrade-actions"')
        && str_contains($appLayoutSource, 'class="header-logout"')
        && !str_contains($appLayoutSource, 'Доступ, платежи и поддержка')
        && strpos($appLayoutSource, '>Кабинет</a>') < strpos($appLayoutSource, '>Выйти</button>')
        && str_contains($subscriptionSource, 'class="subscription-menu"')
        && str_contains($subscriptionSource, 'class="subscription-balance-grid"')
        && str_contains($subscriptionSource, 'class="subscription-device-list"')
        && substr_count($routesSource, '/s/{token}/devices/{deviceId}/delete') === 2
        && str_contains($subscriptionSource, 'class="ph <?= $active ? \'ph-check-circle\' : \'ph-warning-circle\' ?> subscription-status-icon"')
        && !str_contains($cabinetSource, 'class="signal-orbit')
        && !str_contains($subscriptionSource, 'class="signal-orbit')
        && str_contains($adminCssSource, '.night-dashboard-grid')
        && str_contains($appCssSource, '.cabinet-orbital-image')
        && str_contains($appCssSource, '.subscription-key-copy.button.secondary')
        && str_contains($appCssSource, '.device-upgrade-form{display:grid')
        && str_contains($appCssSource, '.header-logout'),
        'grouped navigation and responsive Night Orbital design system'
    );
    $assert(
        str_contains($adminLayoutSource, 'pendingWithdrawalCount')
        && str_contains($adminLayoutSource, 'nav-referral-badge')
        && str_contains($adminLayoutSource, 'topbar-referral-alert')
        && str_contains($adminCssSource, '.nav-referral-badge')
        && str_contains($adminCssSource, '.topbar-referral-alert'),
        'pending referral withdrawals show notification icons in sidebar and top bar'
    );
    $assert(
        !str_contains($cabinetSource, 'Email для чеков')
        && str_contains($cabinetSource, 'Email кабинета')
        && str_contains($cabinetSource, '/cabinet/profile/email/verify')
        && str_contains($cabinetSource, '/cabinet/profile/password')
        && str_contains($cabinetSource, 'Связать Telegram')
        && str_contains($routesSource, '/cabinet/profile/email/request')
        && str_contains($routesSource, '/cabinet/profile/password')
        && str_contains($emailAuthSource, 'verifyEmailChange')
        && str_contains($userServiceSource, 'consumeTelegramLink'),
        'cabinet profile manages verified email, password and Telegram linking without the receipt-email field'
    );
    $assert(
        str_contains($cabinetSource, 'Ссылка на личный кабинет')
        && str_contains($webControllerSource, "'_web_referral_start'")
        && str_contains($webControllerSource, "'/?ref='")
        && str_contains($webControllerSource, 'attribute($userId, $pendingReferral)'),
        'referral program exposes a cabinet link and attributes verified web registrations'
    );
    $assert(
        str_contains($supportShowSource, 'ticket-message-body')
        && str_contains($appCssSource, '.app-surface .ticket-bubble{')
        && str_contains($appCssSource, 'color:#f4f7fb')
        && str_contains($appCssSource, '.ticket-reply-preview[hidden]{display:none!important}')
        && str_contains($instructionsIndexSource, 'instructions-grid')
        && str_contains($appCssSource, '.app-surface .instructions-grid{gap:16px'),
        'ticket messages have explicit contrast and instruction cards have responsive gaps'
    );
    $assert(
        str_contains($subscriptionNoticesSource, 'Постоянные примечания')
        && str_contains($subscriptionNoticesSource, 'Во всех тарифах')
        && str_contains($subscriptionNoticesSource, 'name="plan_id"')
        && str_contains($subscriptionSource, 'subscription-permanent-notices')
        && str_contains($subscriptionServiceSource, 'customNoticesForPlan'),
        'admin creates permanent subscription notes for every plan or one selected plan'
    );
    $assert(
        str_contains($broadcastsViewSource, 'enctype="multipart/form-data"')
        && str_contains($broadcastsViewSource, 'name="media"')
        && str_contains($broadcastsViewSource, 'publish_to_channel')
        && str_contains($broadcastsViewSource, 'link_button_url[]')
        && str_contains($broadcastsViewSource, 'promo_button_enabled')
        && str_contains($broadcastsViewSource, 'renew_button_enabled')
        && str_contains($broadcastsViewSource, 'repeat_enabled')
        && str_contains($broadcastsViewSource, 'name="repeat_audience"')
        && str_contains($broadcastsViewSource, 'С активной подпиской')
        && str_contains($broadcastsViewSource, 'С неактивной или без подписки')
        && str_contains($broadcastServiceSource, 'latestForUser')
        && str_contains($broadcastServiceSource, 'buttons_json')
        && str_contains($broadcastServiceSource, 'scheduleNextRepeat')
        && str_contains($broadcastServiceSource, 'sendPhoto')
        && str_contains($broadcastServiceSource, 'sendVideo')
        && str_contains($cabinetSource, 'cabinet-news-grid')
        && str_contains($routesSource, '/news/media/{filename}'),
        'news supports media, action buttons, client-only recurring delivery, channel publishing and a five-item cabinet feed'
    );
    $assert(
        str_contains($subscriptionNoticesSource, 'За 7 дней')
        && str_contains($subscriptionNoticesSource, 'За 3 дня')
        && str_contains($subscriptionNoticesSource, 'За 1 день')
        && str_contains($subscriptionNoticesSource, 'В день окончания')
        && str_contains($subscriptionNoticesSource, '{subscription}')
        && str_contains($subscriptionReminderSource, 'subscription_reminders')
        && str_contains($subscriptionReminderSource, "'renew:'")
        && str_contains($cronSource, 'SubscriptionReminderService'),
        'editable 7, 3, 1 and expiry-day reminders are persisted, idempotent and run before subscription expiration'
    );
    $assert(
        str_contains($cabinetSource, 'class="promo-choice-list"')
        && str_contains($promoCodesSource, 'class="promo-redemptions"')
        && str_contains($promoCodesSource, '/delete')
        && str_contains($botServiceSource, 'promo:extend:')
        && str_contains($botServiceSource, 'promo:code:')
        && str_contains($botServiceSource, 'renew:list')
        && str_contains($botServiceSource, 'device:delete:'),
        'promo renewal choices, admin redemption history and Telegram device controls are present'
    );
    $assert(
        str_contains($routesSource, '/password/forgot')
        && str_contains($routesSource, '/password/reset')
        && str_contains($forgotPasswordSource, 'value="telegram"')
        && str_contains($resetPasswordSource, 'autocomplete="new-password"')
        && str_contains($botServiceSource, "'password_reset'")
        && in_array('password_reset', BotMenuService::CALLBACKS, true),
        'password recovery is available by email, linked Telegram and editable bot-menu action'
    );
    $assert(str_contains($updatesSource, 'data-update-dropzone') && !str_contains($updatesSource, 'История обновлений') && str_contains($adminCssSource, '.ticket-chat-message--other .ticket-bubble') && str_contains($adminCssSource, '.admin-surface .content{max-width:none}'), 'drag-and-drop updater, readable ticket chat and fluid admin workspace');
    $assert(
        str_contains($appLayoutSource, 'rel="icon"')
        && str_contains($adminLayoutSource, 'rel="icon"')
        && str_contains($adminAuthLayoutSource, 'rel="icon"')
        && str_contains($subscriptionLayoutSource, 'rel="icon"')
        && str_contains($subscriptionLayoutSource, 'assets/vendor/qrcode.min.js')
        && str_contains($installSource, 'rel="icon"'),
        'brand favicon is enabled everywhere and the subscription layout loads its local QR library'
    );
    $assert(str_contains($adminUiSource, 'data-admin-copy-all') && str_contains($adminUiSource, ".join('\\n')") && str_contains($adminUiSource, 'data-bulk-users-select-all') && str_contains($adminUiSource, 'data-broadcast-link-add') && str_contains($adminControllerSource, 'SubscriptionLinkNamer::displayName') && str_contains($adminControllerSource, 'filterPlanId'), 'admin client keys use server names, bulk client plan filtering is interactive and broadcast link buttons can be added');
    $assert(
        str_contains($serversSource, 'data-server-sort-list')
        && str_contains($serversSource, 'name="inbound_order[]"')
        && str_contains($adminUiSource, "['ArrowUp', 'ArrowDown']")
        && str_contains($adminControllerSource, 'INSERT INTO vpn_inbound_order')
        && str_contains($subscriptionServiceSource, 'LEFT JOIN vpn_inbound_order')
        && str_contains($subscriptionServiceSource, 'SubscriptionLinkNamer::apply'),
        '3X-UI servers can be reordered in admin and the saved order is applied to subscription links'
    );
    $assert(str_contains($routesSource, '/referral-balance') && str_contains($adminControllerSource, 'adjustUserReferralBalance') && str_contains($adminControllerSource, 'referral_balance.adjust'), 'referral balance adjustment uses a protected admin route and audit event');
    $assert(
        str_contains($botServiceSource, "'awaiting_referral_phone'")
        && str_contains($botServiceSource, "'referral:withdraw'")
        && str_contains($botServiceSource, "'renew:'")
        && str_contains($botServiceSource, "'upgrade:'")
        && !str_contains($botServiceSource, 'nl2br(')
        && !str_contains($broadcastServiceSource, 'nl2br('),
        'Telegram referrals, renewal, device upgrades and newline-safe HTML are enabled'
    );
    $assert(
        is_file(BASE_PATH . '/public/assets/icons/Phosphor.woff2')
        && is_file(BASE_PATH . '/public/assets/images/night-orbital.png')
        && is_file(BASE_PATH . '/public/assets/images/signal-mark.png')
        && hash_file('sha256', BASE_PATH . '/public/assets/vendor/qrcode.min.js') === 'c541ef06327885a8415bca8df6071e14189b4855336def4f36db54bde8484f36'
        && is_file(BASE_PATH . '/public/assets/vendor/qrcode-LICENSE.txt'),
        'Night Orbital and pinned MIT QR assets are packaged locally'
    );

    $legacySource = static function (string $path, array $rows, array $accruals = []): void {
        $legacy = new PDO('sqlite:' . $path);
        $legacy->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $legacy->exec(
            'CREATE TABLE users (
                telegram_id INTEGER PRIMARY KEY,username TEXT,real_username TEXT,email TEXT,user_tag TEXT,is_blocked INTEGER,
                created_at TEXT,online_at TEXT,subscription_end_date TEXT,is_active INTEGER,limit_ip INTEGER,total_bytes INTEGER,
                invited_by INTEGER,partner_balance_rub REAL,partner_ref_code TEXT,partner_percent_rub REAL
            );
             CREATE TABLE partner_accruals (
                id INTEGER PRIMARY KEY,partner_id INTEGER,payer_id INTEGER,payment_id TEXT,amount REAL,percent REAL,bonus REAL,comment TEXT,created_at TEXT
             );'
        );
        $insertUser = $legacy->prepare(
            'INSERT INTO users
             (telegram_id,username,real_username,email,user_tag,is_blocked,created_at,online_at,subscription_end_date,is_active,limit_ip,total_bytes,invited_by,partner_balance_rub,partner_ref_code,partner_percent_rub)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
        );
        foreach ($rows as $row) {
            $insertUser->execute($row);
        }
        $insertAccrual = $legacy->prepare(
            'INSERT INTO partner_accruals (id,partner_id,payer_id,payment_id,amount,percent,bonus,comment,created_at) VALUES (?,?,?,?,?,?,?,?,?)'
        );
        foreach ($accruals as $row) {
            $insertAccrual->execute($row);
        }
    };
    $legacyPathOne = sys_get_temp_dir() . '/vpn-cabinet-legacy-one-' . bin2hex(random_bytes(5)) . '.db';
    $legacyPathTwo = sys_get_temp_dir() . '/vpn-cabinet-legacy-two-' . bin2hex(random_bytes(5)) . '.db';
    $legacySource($legacyPathOne, [
        [100001, 'legacy-name', 'Старое Имя', 'legacy@example.test', 'router', 0, '2026-05-01T09:00:00+00:00', '2026-08-20T10:00:00+00:00', (new DateTimeImmutable('+240 days'))->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM), 1, 5, 0, null, 125.00, 'legacy_partner_1', 25],
        [200001, 'mobile-new', 'Новый Клиент', 'new@example.test', 'router', 0, '2026-06-01T09:00:00+00:00', '2026-08-21T10:00:00+00:00', (new DateTimeImmutable('+180 days'))->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM), 0, 5, 0, 100001, 50, 'legacy_client_1', null],
    ], [
        [1, 100001, 200001, 'legacy-payment-1', 500, 25, 125, 'Импортированное начисление', '2026-07-01T10:00:00+00:00'],
    ]);
    $legacySource($legacyPathTwo, [
        [200001, 'second-source', 'Новый Клиент', 'new@example.test', 'mobile', 0, '2026-06-01T09:00:00+00:00', '2026-08-22T10:00:00+00:00', (new DateTimeImmutable('+120 days'))->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM), 1, 5, 0, 100001, 50, 'legacy_client_1', null],
    ], [
        [1, 100001, 200001, 'legacy-payment-1', 500, 25, 125, 'Дубликат начисления из второй базы', '2026-07-01T10:00:00+00:00'],
    ]);
    $legacyImporter = new LegacyImportService($provisioning);
    $partnerBalanceBeforeLegacy = (float) $pdo->query('SELECT balance_rub FROM referral_profiles WHERE user_id=' . (int) $user['id'])->fetchColumn();
    $legacyOne = $legacyImporter->stageLocalFile(1, $legacyPathOne, 'router-users.db');
    $legacyPreview = $legacyImporter->preview((string) $legacyOne['id']);
    $legacyResultOne = $legacyImporter->import((string) $legacyOne['id'], $planId);
    $secondPlanId = (int) $pdo->query('SELECT id FROM plans WHERE id!=' . $planId . ' ORDER BY id LIMIT 1')->fetchColumn();
    $legacyTwo = $legacyImporter->stageLocalFile(1, $legacyPathTwo, 'mobile-users.db');
    $legacyResultTwo = $legacyImporter->import((string) $legacyTwo['id'], $planId, ['200001' => $secondPlanId]);
    $importedUserId = (int) $pdo->query('SELECT id FROM users WHERE telegram_id=200001')->fetchColumn();
    $duplicateImportBlocked = false;
    try {
        $legacyImporter->import((string) $legacyOne['id'], $planId);
    } catch (RuntimeException) {
        $duplicateImportBlocked = true;
    }
    $legacyReferralSummary = $referrals->summary((int) $user['id']);
    $legacyBalanceBeforeRecheck = (float) $pdo->query('SELECT COALESCE(SUM(balance_rub),0) FROM referral_profiles')->fetchColumn();
    $legacyTransactionsBeforeRecheck = (int) $pdo->query("SELECT COUNT(*) FROM referral_balance_transactions WHERE transaction_type='legacy_import'")->fetchColumn();
    $legacyAccrualsBeforeRecheck = (int) $pdo->query('SELECT COUNT(*) FROM legacy_referral_accruals')->fetchColumn();
    $legacyTrackedUsersBeforeRecheck = (int) $pdo->query('SELECT COUNT(*) FROM legacy_import_users')->fetchColumn();
    $legacyRecheckRecord = $legacyImporter->restageLocalFile(1, (string) $legacyOne['id'], $legacyPathOne, 'router-users.db');
    $legacyRecheckPreview = $legacyImporter->preview((string) $legacyOne['id']);
    $legacyRecheckResult = $legacyImporter->import((string) $legacyOne['id'], $planId, [], true);
    $importedPrimarySubscription = $pdo->query(
        'SELECT id,status FROM subscriptions WHERE user_id=' . $importedUserId . ' AND plan_id=' . $planId . ' ORDER BY expires_at DESC,id DESC LIMIT 1'
    )->fetch(PDO::FETCH_ASSOC);
    $assert(
        count($legacyPreview['users']) === 2
        && (int) ($legacyOne['summary']['active'] ?? 0) === 2
        && (int) ($legacyOne['summary']['flagMismatch'] ?? 0) === 1
        && (int) $legacyResultOne['new_users'] === 1
        && (int) $legacyResultOne['merged_users'] === 1
        && (int) $legacyResultTwo['merged_users'] === 1
        && (int) $pdo->query('SELECT COUNT(*) FROM users WHERE telegram_id=200001')->fetchColumn() === 1
        && (int) $pdo->query('SELECT COUNT(DISTINCT plan_id) FROM subscriptions WHERE user_id=' . $importedUserId)->fetchColumn() === 2
        && (float) $pdo->query('SELECT balance_rub FROM referral_profiles WHERE user_id=' . (int) $user['id'])->fetchColumn() === $partnerBalanceBeforeLegacy + 125.0
        && (float) $pdo->query('SELECT balance_rub FROM referral_profiles WHERE user_id=' . $importedUserId)->fetchColumn() === 50.0
        && (int) $pdo->query('SELECT COUNT(*) FROM legacy_referral_accruals')->fetchColumn() === 1
        && (int) $pdo->query('SELECT COUNT(*) FROM referral_attributions WHERE user_id=' . $importedUserId)->fetchColumn() === 1
        && $legacyReferralSummary['paid'] === 0
        && abs($legacyReferralSummary['earned'] - 125.0) < 0.001
        && $duplicateImportBlocked
        && ($legacyRecheckRecord['status'] ?? '') === 'recheck_ready'
        && count($legacyRecheckPreview['users']) === 2
        && (int) ($legacyRecheckPreview['users'][1]['previous_plan_id'] ?? 0) === $planId
        && ($legacyRecheckResult['mode'] ?? '') === 'recheck'
        && (int) ($legacyRecheckResult['source_active_subscriptions'] ?? 0) === 2
        && (int) ($legacyRecheckResult['subscriptions_repaired'] ?? 0) >= 1
        && (int) ($legacyRecheckResult['subscriptions_waiting_access'] ?? -1) === 0
        && ($importedPrimarySubscription['status'] ?? '') === 'active'
        && (int) $pdo->query('SELECT COUNT(*) FROM vpn_accesses WHERE subscription_id=' . (int) ($importedPrimarySubscription['id'] ?? 0) . ' AND status="active"')->fetchColumn() >= 1
        && (float) $pdo->query('SELECT COALESCE(SUM(balance_rub),0) FROM referral_profiles')->fetchColumn() === $legacyBalanceBeforeRecheck
        && (int) $pdo->query("SELECT COUNT(*) FROM referral_balance_transactions WHERE transaction_type='legacy_import'")->fetchColumn() === $legacyTransactionsBeforeRecheck
        && (int) $pdo->query('SELECT COUNT(*) FROM legacy_referral_accruals')->fetchColumn() === $legacyAccrualsBeforeRecheck
        && (int) $pdo->query('SELECT COUNT(*) FROM legacy_import_users')->fetchColumn() === $legacyTrackedUsersBeforeRecheck,
        'legacy imports merge duplicates and safely recheck active-by-date subscriptions without duplicating balances, referrals or accruals'
    );
    @unlink($legacyPathOne);
    @unlink($legacyPathTwo);

    $settings->saveMany([
        'backups.encryption_password' => 'test-backup-password-123',
        'backups.telegram_chat_id' => '-1001234567890',
        'backups.auto_enabled' => false,
        'backups.interval_hours' => 24,
        'backups.retention_days' => 14,
        'yookassa.secret_key' => 'must-not-leak-to-settings-backup',
    ]);
    $backupService = new BackupService(new TelegramApi('test-token', $telegramProbe), $settings);
    $settingsRecord = $backupService->createSettings(1);
    $settingsZip = new ZipArchive();
    $assert($settingsZip->open($backupService->downloadPath((string) $settingsRecord['id'])) === true, 'settings backup ZIP opens');
    $settingsManifest = json_decode((string) $settingsZip->getFromName('manifest.json'), true);
    $safeSettingsJson = (string) $settingsZip->getFromName('settings.json');
    $settingsEntries = [];
    for ($index = 0; $index < $settingsZip->numFiles; $index++) {
        $settingsEntries[] = (string) $settingsZip->getNameIndex($index);
    }
    $settingsZip->close();
    $assert(
        ($settingsManifest['contains_users'] ?? true) === false
        && ($settingsManifest['contains_payments'] ?? true) === false
        && ($settingsManifest['contains_secrets'] ?? true) === false
        && !str_contains($safeSettingsJson, 'must-not-leak-to-settings-backup')
        && count(array_filter($settingsEntries, static fn (string $name): bool => preg_match('#(?:users|orders|payments|subscriptions|tickets|admins)#', $name) === 1)) === 0,
        'settings-only backup excludes users, subscriptions, payments, admins and integration secrets'
    );
    $fullRecord = $backupService->createFull(1);
    $fullPath = $backupService->downloadPath((string) $fullRecord['id']);
    $fullZip = new ZipArchive();
    $assert($fullZip->open($fullPath) === true, 'encrypted full backup ZIP opens');
    $outerManifestRaw = (string) $fullZip->getFromName('manifest.json');
    $encryptedPayload = (string) $fullZip->getFromName('payload.enc');
    $fullZip->close();
    $outerManifest = json_decode($outerManifestRaw, true);
    $decryptedInner = BackupService::decryptPayload($encryptedPayload, 'test-backup-password-123');
    $innerPath = sys_get_temp_dir() . '/vpn-cabinet-inner-' . bin2hex(random_bytes(5)) . '.zip';
    file_put_contents($innerPath, $decryptedInner);
    $innerZip = new ZipArchive();
    $assert($innerZip->open($innerPath) === true, 'decrypted full backup inner ZIP opens');
    $innerDatabase = $innerZip->statName('database/database.sqlite');
    $innerManifest = json_decode((string) $innerZip->getFromName('manifest.json'), true);
    $innerZip->close();
    $wrongPasswordRejected = false;
    try {
        BackupService::decryptPayload($encryptedPayload, 'wrong-password');
    } catch (RuntimeException) {
        $wrongPasswordRejected = true;
    }
    $sentBackup = $backupService->send((string) $fullRecord['id']);
    $assert(
        ($outerManifest['cipher'] ?? '') === 'AES-256-GCM'
        && hash_equals((string) ($outerManifest['payload_sha256'] ?? ''), hash('sha256', $encryptedPayload))
        && is_array($innerDatabase)
        && ($innerManifest['database_driver'] ?? '') === 'sqlite'
        && $wrongPasswordRejected
        && ($sentBackup['status'] ?? '') === 'sent',
        'full backup contains a consistent SQLite snapshot, authenticates encryption and sends as a Telegram document'
    );
    @unlink($innerPath);
    @unlink($backupService->downloadPath((string) $settingsRecord['id']));
    @unlink($fullPath);

    $updatedReferral = $referrals->updateProfile((int) $partner['id'], 21.5, false);
    $assert((float) $updatedReferral['commission_percent'] === 21.5 && (int) $updatedReferral['is_enabled'] === 0, 'individual referral rules');

    $promoCodes->createBatch($promoAdminId, $planId, 5, 1, 25, null, 'NEWS5');
    $pdo->exec('DELETE FROM jobs');
    $broadcastService = new BroadcastService($telegramWithHiddenText);
    $broadcastId = $broadcastService->createAndQueue(
        1,
        'Новость',
        'Тестовое сообщение',
        'all',
        null,
        '',
        [
            ['type' => 'url', 'text' => 'Открыть сайт', 'url' => 'https://example.test/news'],
            ['type' => 'promo', 'text' => 'Активировать NEWS5', 'code' => 'NEWS5'],
            ['type' => 'renew', 'text' => 'Продлить подписку'],
        ],
        1,
        'hours',
        Database::after('+2 hours'),
    );
    $queuedBroadcast = $pdo->query('SELECT * FROM broadcasts WHERE id=' . $broadcastId)->fetch(PDO::FETCH_ASSOC);
    $latestNews = $broadcastService->latestForUser((int) $user['id'], 5);
    $pdo->exec('DELETE FROM jobs');
    $payloadOffset = count($telegramProbe->telegramPayloads);
    $broadcastService->processBatch($broadcastId, 100);
    $sentPayloads = array_slice($telegramProbe->telegramPayloads, $payloadOffset);
    $firstKeyboard = $sentPayloads[0]['reply_markup']['inline_keyboard'] ?? [];
    $repeatingBroadcast = $pdo->query('SELECT * FROM broadcasts WHERE id=' . $broadcastId)->fetch(PDO::FETCH_ASSOC);
    $channelRepeatRejected = false;
    try {
        $broadcastService->createAndQueue(1, 'Ошибочный повтор', 'Канал недоступен', 'all', null, '@test_channel', [], 1, 'days', Database::after('+2 days'));
    } catch (RuntimeException) {
        $channelRepeatRejected = true;
    }
    $assert(
        $broadcastId > 0
        && is_array($queuedBroadcast)
        && str_contains((string) $queuedBroadcast['buttons_json'], 'NEWS5')
        && ($latestNews[0]['title'] ?? '') === 'Новость'
        && ($firstKeyboard[0][0]['url'] ?? '') === 'https://example.test/news'
        && ($firstKeyboard[1][0]['callback_data'] ?? '') === 'promo:code:NEWS5'
        && ($firstKeyboard[2][0]['callback_data'] ?? '') === 'renew:list'
        && ($repeatingBroadcast['status'] ?? '') === 'queued'
        && (int) ($repeatingBroadcast['repeat_count'] ?? 0) === 1
        && (int) ($repeatingBroadcast['total_count'] ?? -1) === 0
        && (int) $pdo->query('SELECT COUNT(*) FROM broadcast_deliveries WHERE broadcast_id=' . $broadcastId)->fetchColumn() > 0
        && (int) $pdo->query('SELECT COUNT(*) FROM jobs WHERE type="send_broadcast" AND status="pending"')->fetchColumn() === 1
        && $channelRepeatRejected,
        'broadcast buttons reach Telegram, recurring cycles retain cabinet visibility, queue the next audience refresh and reject channel publishing'
    );

    $cleanupUser = $users->upsertTelegram(['id' => 100004, 'username' => 'cleanup_me', 'first_name' => 'Просроченный']);
    $cleanupSubscription = $provisioning->createManualSubscription((int) $cleanupUser['id'], $planId, 1, 1, 0, false);
    $graceSubscription = $provisioning->createManualSubscription((int) $cleanupUser['id'], $planId, 1, 1, 0, false);
    $pdo->prepare('UPDATE subscriptions SET status="expired",expires_at=? WHERE id=?')
        ->execute([Database::after('-8 days'), $cleanupSubscription['id']]);
    $pdo->prepare('UPDATE subscriptions SET status="expired",expires_at=? WHERE id=?')
        ->execute([Database::after('-6 days'), $graceSubscription['id']]);
    Config::set('subscriptions.notice_expired', 'Срок доступа завершён — продлите подписку');
    ob_start();
    (new SubscriptionController())->show((string) $cleanupSubscription['subscription_token']);
    $expiredNoticePayload = (string) ob_get_clean();
    ob_start();
    (new SubscriptionController())->view((string) $cleanupSubscription['subscription_token']);
    $expiredSubscriptionPage = (string) ob_get_clean();
    $assert(
        str_contains(rawurldecode((string) base64_decode($expiredNoticePayload, true)), 'Срок доступа завершён')
        && str_contains($expiredSubscriptionPage, 'Сообщение для приложения')
        && !str_contains($expiredSubscriptionPage, 'data-qr-open')
        && !str_contains($expiredSubscriptionPage, 'Отдельные ключи'),
        'expired subscription returns only its custom notice and hides QR, applications and keys on the page'
    );
    Config::set('subscriptions.expired_cleanup_enabled', true);
    $cleanupResult = (new ExpiredSubscriptionCleanupService($subscriptionAdminWithFakeApi))->run();
    $assert(
        $cleanupResult['deleted'] === 1
        && $cleanupResult['failed'] === 0
        && (int) $pdo->query('SELECT COUNT(*) FROM subscriptions WHERE id=' . (int) $cleanupSubscription['id'])->fetchColumn() === 0
        && (int) $pdo->query('SELECT COUNT(*) FROM subscriptions WHERE id=' . (int) $graceSubscription['id'])->fetchColumn() === 1
        && (int) $pdo->query('SELECT COUNT(*) FROM users WHERE id=' . (int) $cleanupUser['id'])->fetchColumn() === 1,
        'expired subscriptions are revoked and deleted after the seven-day renewal grace period'
    );
    Config::set('subscriptions.expired_cleanup_enabled', false);

    $demoOrderId = (int) $demoSubscription['source_order_id'];
    $subscriptionAdminWithFakeApi->deleteSubscription((int) $demoSubscription['id']);
    $assert(
        (int) $pdo->query('SELECT COUNT(*) FROM subscriptions WHERE id=' . (int) $demoSubscription['id'])->fetchColumn() === 0
        && (int) $pdo->query('SELECT COUNT(*) FROM vpn_accesses WHERE subscription_id=' . (int) $demoSubscription['id'])->fetchColumn() === 0
        && (int) $pdo->query('SELECT COUNT(*) FROM orders WHERE id=' . $demoOrderId)->fetchColumn() === 1
        && (int) $pdo->query('SELECT COUNT(*) FROM subscription_tombstones WHERE subscription_token=' . $pdo->quote((string) $demoSubscription['subscription_token']))->fetchColumn() === 1
        && count($fakeApi->deletes) >= 1,
        'subscription deletion revokes 3X-UI access and keeps the payment order'
    );
    Config::set('subscriptions.notice_deleted', 'Эта подписка удалена');
    ob_start();
    (new SubscriptionController())->show((string) $demoSubscription['subscription_token']);
    $deletedNoticePayload = (string) ob_get_clean();
    $assert(str_contains(rawurldecode((string) base64_decode($deletedNoticePayload, true)), 'Эта подписка удалена'), 'deleted sub-link remains safe and returns the configured tombstone notice');

    $deletionUser = $users->upsertTelegram(['id' => 100003, 'username' => 'delete_me', 'first_name' => 'Удаляемый']);
    $deletionSubscription = $provisioning->createManualSubscription((int) $deletionUser['id'], $planId, 3, 1, 0, false);
    $deletionTicket = (new TicketService())->create($deletionUser, 'Тикет удаляемого клиента');
    $subscriptionAdminWithFakeApi->deleteUser((int) $deletionUser['id']);
    $assert(
        (int) $pdo->query('SELECT COUNT(*) FROM users WHERE id=' . (int) $deletionUser['id'])->fetchColumn() === 0
        && (int) $pdo->query('SELECT COUNT(*) FROM subscriptions WHERE id=' . (int) $deletionSubscription['id'])->fetchColumn() === 0
        && (int) $pdo->query('SELECT COUNT(*) FROM tickets WHERE id=' . (int) $deletionTicket['id'])->fetchColumn() === 0,
        'client deletion revokes subscriptions and removes related payments and tickets'
    );

    $pdo->prepare('UPDATE plan_periods SET is_free=1,price_rub=0,price_crypto=0 WHERE period_key IN (?,?)')
        ->execute([$purchase30Key, $renewal30Key]);
    $freeUser = $users->upsertTelegram(['id' => 100006, 'username' => 'free_plan_test', 'first_name' => 'Бесплатный']);
    $freePayments = new PaymentService(provisioning: $provisioning);
    $freeOrder = $freePayments->createOrder($freeUser, $planId, 'free', $purchase30Key);
    $freePayload = json_decode((string) $freeOrder['provider_payload'], true);
    $freeSubscription = $pdo->query('SELECT * FROM subscriptions WHERE source_order_id=' . (int) $freeOrder['id'])->fetch(PDO::FETCH_ASSOC);
    $duplicateFreePurchaseBlocked = false;
    try {
        $freePayments->createOrder($freeUser, $planId, 'free', $purchase30Key);
    } catch (RuntimeException) {
        $duplicateFreePurchaseBlocked = true;
    }
    $assert(
        $freeOrder['status'] === 'paid'
        && (float) $freeOrder['amount'] === 0.0
        && ($freePayload['payment_method'] ?? '') === 'free'
        && is_array($freeSubscription)
        && ($freeSubscription['status'] ?? '') === 'active'
        && $duplicateFreePurchaseBlocked,
        'free tariff purchase provisions access once without a payment gateway'
    );

    $pdo->prepare('UPDATE subscriptions SET status="expired",expires_at=? WHERE id=?')
        ->execute([Database::after('-1 day'), $freeSubscription['id']]);
    $freeRenewals = new SubscriptionRenewalService(subscriptions: $subscriptionAdminWithFakeApi);
    $freeRenewal = $freeRenewals->create($freeUser, (int) $freeSubscription['id'], 'free', $renewal30Key);
    $freeExpiry = strtotime((string) $pdo->query('SELECT expires_at FROM subscriptions WHERE id=' . (int) $freeSubscription['id'])->fetchColumn());
    $duplicateFreeRenewalBlocked = false;
    try {
        $freeRenewals->create($freeUser, (int) $freeSubscription['id'], 'free', $renewal30Key);
    } catch (RuntimeException) {
        $duplicateFreeRenewalBlocked = true;
    }
    $assert(
        ($freeRenewal['status'] ?? '') === 'paid'
        && ($freeRenewal['provider'] ?? '') === 'free'
        && (float) ($freeRenewal['amount'] ?? -1) === 0.0
        && $freeExpiry >= strtotime('+29 days')
        && $duplicateFreeRenewalBlocked,
        'free renewal restores the configured term without stacking repeated clicks'
    );

    @unlink($databasePath);
    @unlink($databasePath . '-wal');
    @unlink($databasePath . '-shm');
}

echo "OK: {$tests} tests\n";
