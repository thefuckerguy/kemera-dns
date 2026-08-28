<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\AdminRoutePolicy;
use Vpn\Cabinet\Core\CanonicalPath;
use Vpn\Cabinet\Core\Logger;
use Vpn\Cabinet\Core\Router;
use Vpn\Cabinet\Core\Web;
use Vpn\Cabinet\Http\AdminController;
use Vpn\Cabinet\Http\HealthController;
use Vpn\Cabinet\Http\InstallerController;
use Vpn\Cabinet\Http\OperationsController;
use Vpn\Cabinet\Http\SubscriptionController;
use Vpn\Cabinet\Http\WebController;
use Vpn\Cabinet\Http\WebhookController;
use Vpn\Cabinet\Install\InstallationState;
use Vpn\Cabinet\Update\MaintenanceMode;
use Vpn\Cabinet\Operations\CorrelationContext;

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
header('X-Correlation-ID: ' . CorrelationContext::ensure());

try {
    $path = CanonicalPath::fromRequestUri((string) ($_SERVER['REQUEST_URI'] ?? '/'));
} catch (InvalidArgumentException) {
    http_response_code(400);
    exit('Bad Request');
}
$isHealthPath = in_array($path, ['/health', '/health/live', '/health/ready', '/metrics'], true);
$requestMethod = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($path === '/health/live') {
    (new HealthController())->live();
    exit;
}
$installationState = new InstallationState();
if (!Config::get('system.installed', false) || !is_file(BASE_PATH . '/.env')) {
    if ($path === '/install' && $installationState->isSealed()) {
        http_response_code(404);
        exit('Not found');
    }
    if ($path !== '/install' || is_file(BASE_PATH . '/.env') || is_link(BASE_PATH . '/.env')) {
        http_response_code(503);
        header('Retry-After: 300');
        exit('Приложение не установлено. Завершите CLI-установку на сервере.');
    }

    $installer = new InstallerController();
    if ($requestMethod === 'POST') {
        $installer->install();
    } elseif ($requestMethod === 'GET' || $requestMethod === 'HEAD') {
        $installer->show();
    } else {
        http_response_code(405);
        header('Allow: GET, HEAD, POST');
    }
    exit;
}
try {
    $installationState->seal();
} catch (Throwable $exception) {
    Logger::warning('Installation marker unavailable', ['type' => $exception::class]);
}

$maintenance = new MaintenanceMode();
if ($maintenance->blocks($path, $requestMethod, AdminRoutePolicy::isAdminPath($path), $isHealthPath)) {
    http_response_code(503);
    header('Retry-After: 30');
    exit('Выполняется обновление. Изменяющие операции временно заблокированы.');
}

$router = new Router();
$web = new WebController();
$admin = new AdminController();
$subscription = new SubscriptionController();
$webhooks = new WebhookController();
$health = new HealthController();
$operations = new OperationsController();

$host = strtolower(preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')) ?? '');
$configuredHost = static fn (string $key): string => strtolower((string) (parse_url((string) Config::get($key), PHP_URL_HOST) ?: ''));
$adminHost = $configuredHost('app.admin_url');
$cabinetHost = $configuredHost('app.cabinet_url');
$subscriptionHost = $configuredHost('app.subscription_url');
$hostsAreDistinct = count(array_unique(array_filter([$adminHost, $cabinetHost, $subscriptionHost]))) > 1;

if ($hostsAreDistinct && !in_array($host, [$adminHost, $cabinetHost, $subscriptionHost], true)) {
    http_response_code(421);
    exit('Misdirected Request');
}

if ($hostsAreDistinct && $host === $subscriptionHost) {
    $router->get('/health', [$health, 'legacy']);
    $router->get('/health/live', [$health, 'live']);
    $router->get('/health/ready', [$health, 'ready']);
    $router->get('/metrics', [$operations, 'metrics']);
    $router->get('/s/{token}/view', [$subscription, 'view']);
    $router->post('/s/{token}/devices/{deviceId}/delete', [$subscription, 'deleteDevice']);
    $router->get('/s/{token}', [$subscription, 'show']);
    $router->dispatch((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'), $path);
    exit;
}

if ($hostsAreDistinct && $host === $adminHost && $path === '/') {
    Web::redirect('/admin');
}
if ($hostsAreDistinct && $host === $adminHost && !AdminRoutePolicy::isAdminPath($path) && !$isHealthPath) {
    http_response_code(404);
    exit('Not found');
}
if ($hostsAreDistinct && $host === $cabinetHost && AdminRoutePolicy::isAdminPath($path)) {
    http_response_code(404);
    exit('Not found');
}

if (AdminRoutePolicy::isAdminPath($path) && !AdminRoutePolicy::isPublicPath($path)) {
    $adminAccount = \Vpn\Cabinet\Core\Auth::requireAdmin();
    $section = AdminRoutePolicy::sectionFor($path) ?? 'system';
    if ($path === '/admin' && !\Vpn\Cabinet\Core\Auth::canAdmin('dashboard', $adminAccount)) {
        foreach (['users' => '/admin/users', 'payments' => '/admin/orders', 'finance' => '/admin/finance', 'vpn' => '/admin/plans', 'support' => '/admin/tickets', 'content' => '/admin/instructions', 'marketing' => '/admin/promotions', 'system' => '/admin/settings', 'staff' => '/admin/staff', 'audit' => '/admin/audit'] as $allowedSection => $allowedPath) {
            if (\Vpn\Cabinet\Core\Auth::canAdmin($allowedSection, $adminAccount)) {
                Web::redirect($allowedPath);
            }
        }
    }
    $isPersonalSecurityPath = $path === '/admin/profile'
        || $path === '/admin/security'
        || str_starts_with($path, '/admin/security/');
    if (!$isPersonalSecurityPath && !\Vpn\Cabinet\Core\Auth::canAdmin($section, $adminAccount)) {
        http_response_code(403);
        exit('Нет доступа к этому разделу.');
    }
}

// Пользовательский сайт и webhook endpoints.
$router->get('/', [$web, 'home']);
$router->get('/login', [$web, 'login']);
$router->post('/login/email', [$web, 'emailLogin']);
$router->get('/password/forgot', [$web, 'forgotPasswordForm']);
$router->post('/password/forgot', [$web, 'requestPasswordReset']);
$router->get('/password/reset', [$web, 'resetPasswordForm']);
$router->post('/password/reset', [$web, 'resetPassword']);
$router->get('/register', [$web, 'registerForm']);
$router->post('/register', [$web, 'register']);
$router->get('/register/verify', [$web, 'verifyEmailForm']);
$router->post('/register/verify', [$web, 'verifyEmail']);
$router->get('/auth/tg/{token}', [$web, 'telegramLogin']);
$router->post('/auth/tg/{token}', [$web, 'confirmTelegramLogin']);
$router->post('/logout', [$web, 'logout']);
$router->get('/news/media/{filename}', [$web, 'newsMedia']);
$router->get('/cabinet', [$web, 'cabinet']);
$router->get('/cabinet/onboarding/{subscriptionId}', [$web, 'onboarding']);
$router->post('/cabinet/profile/email/request', [$web, 'requestProfileEmail']);
$router->post('/cabinet/profile/email/verify', [$web, 'verifyProfileEmail']);
$router->post('/cabinet/profile/password', [$web, 'updateProfilePassword']);
$router->post('/cabinet/promo-code', [$web, 'redeemPromoCode']);
$router->post('/cabinet/subscriptions/{subscriptionId}/name', [$web, 'updateSubscriptionName']);
$router->post('/checkout/{planId}/{provider}', [$web, 'checkout']);
$router->post('/cabinet/subscriptions/{subscriptionId}/renew/{provider}', [$web, 'checkoutSubscriptionRenewal']);
$router->post('/cabinet/subscriptions/{subscriptionId}/auto-renew', [$web, 'beginAutoRenew']);
$router->post('/cabinet/subscriptions/{subscriptionId}/auto-renew/disable', [$web, 'disableAutoRenew']);
$router->get('/cabinet/auto-renew/return', [$web, 'autoRenewReturn']);
$router->post('/cabinet/subscriptions/{subscriptionId}/devices/{provider}', [$web, 'checkoutDeviceUpgrade']);
$router->post('/cabinet/subscriptions/{subscriptionId}/traffic/{provider}', [$web, 'checkoutTrafficAddon']);
$router->post('/cabinet/subscriptions/{subscriptionId}/traffic-reset/{provider}', [$web, 'checkoutTrafficReset']);
$router->post('/cabinet/catalog/{code}/{provider}', [$web, 'checkoutCatalog']);
$router->get('/payment/success', [$web, 'paymentSuccess']);
$router->get('/support', [$web, 'support']);
$router->post('/support', [$web, 'createTicket']);
$router->get('/support/{id}/messages', [$web, 'ticketMessages']);
$router->get('/support/{id}', [$web, 'ticket']);
$router->post('/support/{id}', [$web, 'replyTicket']);
$router->get('/instructions', [$web, 'instructions']);
$router->get('/instructions/{slug}', [$web, 'instruction']);
$router->post('/webhooks/telegram', [$webhooks, 'telegram']);
$router->post('/webhooks/cryptopay', [$webhooks, 'cryptoPay']);
$router->post('/webhooks/yookassa', [$webhooks, 'yooKassa']);
// Локальный режим позволяет открыть подписку на одном host; в production она обслуживается отдельным доменом.
$router->get('/s/{token}/view', [$subscription, 'view']);
$router->post('/s/{token}/devices/{deviceId}/delete', [$subscription, 'deleteDevice']);
$router->get('/s/{token}', [$subscription, 'show']);
$router->get('/health', [$health, 'legacy']);
$router->get('/health/live', [$health, 'live']);
$router->get('/health/ready', [$health, 'ready']);
$router->get('/metrics', [$operations, 'metrics']);

// Административный сайт.
$router->get('/admin/login', [$admin, 'loginForm']);
$router->post('/admin/login', [$admin, 'login']);
$router->get('/admin/login/2fa', [$admin, 'loginMfaForm']);
$router->post('/admin/login/2fa', [$admin, 'loginMfa']);
$router->post('/admin/logout', [$admin, 'logout']);
$router->get('/admin', [$admin, 'dashboard']);
$router->get('/admin/plans', [$admin, 'plans']);
$router->get('/admin/plans/new', static fn () => $admin->planForm());
$router->post('/admin/plans/new', static fn () => $admin->savePlan());
$router->get('/admin/plans/{id}', [$admin, 'planForm']);
$router->post('/admin/plans/{id}', [$admin, 'savePlan']);
$router->post('/admin/plans/{id}/move', [$admin, 'movePlan']);
$router->get('/admin/servers', [$admin, 'servers']);
$router->post('/admin/servers/sync', [$admin, 'syncAllServers']);
$router->get('/admin/nodes', [$admin, 'nodes']);
$router->get('/admin/nodes/new', static fn () => $admin->nodeForm());
$router->post('/admin/nodes/new', static fn () => $admin->saveNode());
$router->get('/admin/nodes/{id}', [$admin, 'nodeForm']);
$router->post('/admin/nodes/{id}', [$admin, 'saveNode']);
$router->post('/admin/nodes/{id}/test', [$admin, 'testNode']);
$router->post('/admin/nodes/{id}/sync-inbounds', [$admin, 'syncNodeInbounds']);
$router->post('/admin/nodes/{id}/inbound-names', [$admin, 'saveInboundNames']);
$router->get('/admin/subscription-notices', [$admin, 'subscriptionNotices']);
$router->post('/admin/subscription-notices', [$admin, 'saveSubscriptionNotices']);
$router->post('/admin/subscription-notices/reminders', [$admin, 'saveSubscriptionReminders']);
$router->post('/admin/subscription-notices/custom', [$admin, 'saveCustomSubscriptionNotice']);
$router->post('/admin/subscription-notices/custom/{id}/delete', [$admin, 'deleteCustomSubscriptionNotice']);
$router->get('/admin/subscription-formats', [$admin, 'subscriptionFormats']);
$router->post('/admin/subscription-formats/templates', [$admin, 'saveSubscriptionTemplate']);
$router->post('/admin/subscription-formats/templates/{templateKey}/{version}/activate', [$admin, 'activateSubscriptionTemplate']);
$router->post('/admin/subscription-formats/preview', [$admin, 'previewSubscriptionTemplate']);
$router->post('/admin/subscription-formats/rules', [$admin, 'saveSubscriptionResponseRule']);
$router->post('/admin/subscription-formats/rules/preview', [$admin, 'previewSubscriptionResponseRule']);
$router->get('/admin/tickets', [$admin, 'tickets']);
$router->get('/admin/tickets/{id}/messages', [$admin, 'ticketMessages']);
$router->get('/admin/tickets/{id}', [$admin, 'ticket']);
$router->post('/admin/tickets/{id}/reply', [$admin, 'replyTicket']);
$router->post('/admin/tickets/{id}/close', [$admin, 'closeTicket']);
$router->post('/admin/tickets/{id}/queue', [$admin, 'updateTicketQueue']);
$router->get('/admin/templates', [$admin, 'templates']);
$router->post('/admin/templates', [$admin, 'saveTemplate']);
$router->get('/admin/support-faq', [$admin, 'supportFaq']);
$router->post('/admin/support-faq/categories', [$admin, 'saveFaqCategory']);
$router->post('/admin/support-faq/items', [$admin, 'saveFaqItem']);
$router->get('/admin/instructions', [$admin, 'instructions']);
$router->post('/admin/instructions', [$admin, 'saveInstruction']);
$router->get('/admin/users', [$admin, 'users']);
$router->post('/admin/users/bulk', [$admin, 'bulkUsers']);
$router->get('/admin/users/new', [$admin, 'userCreateForm']);
$router->post('/admin/users/new', [$admin, 'createUser']);
$router->get('/admin/users/{id}', [$admin, 'user']);
$router->post('/admin/users/{id}/tag', [$admin, 'saveUserTag']);
$router->post('/admin/users/{id}/block', [$admin, 'toggleUserBlock']);
$router->post('/admin/users/{id}/delete', [$admin, 'deleteUser']);
$router->post('/admin/users/{id}/profile', [$admin, 'saveUserProfile']);
$router->post('/admin/users/{id}/referral', [$admin, 'saveUserReferral']);
$router->post('/admin/users/{id}/referral-balance', [$admin, 'adjustUserReferralBalance']);
$router->post('/admin/users/{id}/subscriptions', [$admin, 'createUserSubscription']);
$router->post('/admin/users/{id}/connections/sync', [$admin, 'syncUserConnections']);
$router->post('/admin/users/{id}/demo', [$admin, 'createUserDemo']);
$router->post('/admin/subscriptions/{id}/devices/reset', [$admin, 'resetSubscriptionDevices']);
$router->post('/admin/subscriptions/{id}/rotate', [$admin, 'rotateSubscription']);
$router->post('/admin/subscriptions/{id}/check', [$admin, 'checkSubscription']);
$router->post('/admin/subscriptions/{id}/retry', [$admin, 'retrySubscription']);
$router->post('/admin/subscriptions/{id}/days', [$admin, 'adjustSubscriptionDays']);
$router->post('/admin/subscriptions/{id}/expires-at', [$admin, 'setSubscriptionExpiration']);
$router->post('/admin/subscriptions/{id}/limits', [$admin, 'updateSubscriptionLimits']);
$router->post('/admin/subscriptions/{id}/delete', [$admin, 'deleteSubscription']);
$router->get('/admin/orders', [$admin, 'orders']);
$router->get('/admin/finance', [$admin, 'finance']);
$router->get('/admin/finance/export.csv', [$admin, 'financeExport']);
$router->get('/admin/product-funnel', [$admin, 'productFunnel']);
$router->post('/admin/product-funnel/follow-ups/{id}/suppress', [$admin, 'suppressActivationFollowUp']);
$router->get('/admin/jobs', [$admin, 'jobs']);
$router->post('/admin/jobs/{id}/retry', [$admin, 'retryJob']);
$router->get('/admin/broadcasts', [$admin, 'broadcasts']);
$router->post('/admin/broadcasts', [$admin, 'createBroadcast']);
$router->get('/admin/promotions', [$admin, 'promotions']);
$router->post('/admin/promotions', [$admin, 'createPromotion']);
$router->post('/admin/promotions/settings', [$admin, 'saveReferralSettings']);
$router->post('/admin/promotions/{id}/toggle', [$admin, 'togglePromotion']);
$router->post('/admin/referral-withdrawals/{id}/{action}', [$admin, 'processReferralWithdrawal']);
$router->get('/admin/promo-codes', [$admin, 'promoCodes']);
$router->post('/admin/promo-codes', [$admin, 'createPromoCodes']);
$router->post('/admin/promo-codes/{code}/toggle', [$admin, 'togglePromoCode']);
$router->post('/admin/promo-codes/{code}/delete', [$admin, 'deletePromoCode']);
$router->get('/admin/catalog', [$admin, 'catalog']);
$router->post('/admin/catalog', [$admin, 'saveCatalogProduct']);
$router->get('/admin/bot-menu', [$admin, 'botMenu']);
$router->post('/admin/bot-menu', [$admin, 'saveBotMenuButton']);
$router->post('/admin/bot-menu/texts', [$admin, 'saveBotTexts']);
$router->post('/admin/bot-menu/{id}/delete', [$admin, 'deleteBotMenuButton']);
$router->get('/admin/bot-settings', [$admin, 'botSettings']);
$router->post('/admin/bot-settings', [$admin, 'saveBotSettings']);
$router->post('/admin/bot-settings/confirm-forum', [$admin, 'confirmSupportForum']);
$router->get('/admin/updates', [$admin, 'updates']);
$router->post('/admin/updates', [$admin, 'uploadUpdate']);
$router->get('/admin/backups', [$admin, 'backups']);
$router->post('/admin/backups/settings', [$admin, 'saveBackupSettings']);
$router->post('/admin/backups/full', [$admin, 'createFullBackup']);
$router->post('/admin/backups/test-telegram', [$admin, 'testBackupTelegram']);
$router->post('/admin/backups/settings/download', [$admin, 'downloadSettingsBackup']);
$router->get('/admin/backups/{id}/download', [$admin, 'downloadBackup']);
$router->post('/admin/backups/{id}/send', [$admin, 'sendBackup']);
$router->post('/admin/backups/imports/analyze', [$admin, 'analyzeLegacyImports']);
$router->post('/admin/backups/imports/{id}/recheck', [$admin, 'recheckLegacyImport']);
$router->post('/admin/backups/imports/{id}', [$admin, 'runLegacyImport']);
$router->get('/admin/settings', [$admin, 'settings']);
$router->post('/admin/settings', [$admin, 'saveSettings']);
$router->post('/admin/settings/cleanup-expired', [$admin, 'cleanupExpiredSubscriptions']);
$router->post('/admin/settings/refresh-sber-rate', [$admin, 'refreshSberRate']);
$router->post('/admin/settings/apply-sber-rate', [$admin, 'applyManualSberRate']);
$router->get('/admin/profile', [$admin, 'profile']);
$router->post('/admin/profile', [$admin, 'saveProfile']);
$router->get('/admin/security', [$admin, 'security']);
$router->post('/admin/security/step-up', [$admin, 'stepUp']);
$router->post('/admin/security/2fa/totp/start', [$admin, 'beginTotpSetup']);
$router->post('/admin/security/2fa/totp/confirm', [$admin, 'confirmTotpSetup']);
$router->post('/admin/security/2fa/recovery/regenerate', [$admin, 'regenerateRecoveryCodes']);
$router->post('/admin/security/2fa/disable', [$admin, 'disableMfa']);
$router->post('/admin/security/sessions/revoke-others', [$admin, 'revokeOtherAdminSessions']);
$router->post('/admin/security/sessions/{id}/revoke', [$admin, 'revokeAdminSession']);
$router->get('/admin/audit', [$admin, 'auditLog']);
$router->get('/admin/audit/export.csv', [$admin, 'auditExport']);
$router->get('/admin/staff', [$admin, 'staff']);
$router->post('/admin/staff', [$admin, 'saveStaff']);

$router->dispatch((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'), $path);
