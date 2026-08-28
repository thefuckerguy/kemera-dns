<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Http;

use PDO;
use RuntimeException;
use Throwable;
use Vpn\Cabinet\Core\Auth;
use Vpn\Cabinet\Core\AdminRoutePolicy;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Crypto;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Core\Id;
use Vpn\Cabinet\Core\Logger;
use Vpn\Cabinet\Operations\CorrelationContext;
use Vpn\Cabinet\Core\OutboundRequestOptions;
use Vpn\Cabinet\Core\OutboundUrlPolicy;
use Vpn\Cabinet\Core\SettingsService;
use Vpn\Cabinet\Core\View;
use Vpn\Cabinet\Core\Web;
use Vpn\Cabinet\Domain\BroadcastService;
use Vpn\Cabinet\Domain\SubscriptionReminderService;
use Vpn\Cabinet\Domain\AutoDemoService;
use Vpn\Cabinet\Domain\PromoCodeService;
use Vpn\Cabinet\Domain\PlanOrderService;
use Vpn\Cabinet\Domain\ReferralService;
use Vpn\Cabinet\Domain\SupportFaqService;
use Vpn\Cabinet\Domain\BotMenuService;
use Vpn\Cabinet\Domain\BotTextService;
use Vpn\Cabinet\Domain\TicketService;
use Vpn\Cabinet\Domain\TicketConflict;
use Vpn\Cabinet\Domain\SupportQueueService;
use Vpn\Cabinet\Domain\CustomerContextService;
use Vpn\Cabinet\Payment\CatalogService;
use Vpn\Cabinet\Payment\PlanPeriodService;
use Vpn\Cabinet\Payment\SberUsdtPricingService;
use Vpn\Cabinet\Security\AuthRateLimiter;
use Vpn\Cabinet\Security\AdminAuditService;
use Vpn\Cabinet\Security\AdminMfaService;
use Vpn\Cabinet\Security\AdminSessionService;
use Vpn\Cabinet\Security\ManagementApiContract;
use Vpn\Cabinet\Security\RateLimitExceeded;
use Vpn\Cabinet\Telegram\TelegramApi;
use Vpn\Cabinet\Telegram\BotAccessGate;
use Vpn\Cabinet\Update\UpdateService;
use Vpn\Cabinet\Vpn\InboundSyncService;
use Vpn\Cabinet\Vpn\NodeCredentialBinding;
use Vpn\Cabinet\Vpn\ProvisioningService;
use Vpn\Cabinet\Vpn\SubscriptionAdminService;
use Vpn\Cabinet\Vpn\SubscriptionService;
use Vpn\Cabinet\Vpn\SubscriptionLinkNamer;
use Vpn\Cabinet\Vpn\ExpiredSubscriptionCleanupService;
use Vpn\Cabinet\Vpn\ConnectionActivityService;
use Vpn\Cabinet\Vpn\Subscription\SubscriptionResponseRuleService;
use Vpn\Cabinet\Vpn\Subscription\SubscriptionTemplateService;
use Vpn\Cabinet\Backup\BackupService;
use Vpn\Cabinet\Import\LegacyImportService;
use Vpn\Cabinet\Health\OperationalHealthService;
use Vpn\Cabinet\Payment\FinanceMetricsService;
use Vpn\Cabinet\Payment\FinancialRegisterService;
use Vpn\Cabinet\Payment\FinanceCsvExporter;
use Vpn\Cabinet\Product\ActivationFollowUpService;
use Vpn\Cabinet\Product\ProductFunnelService;
use Vpn\Cabinet\Release\ReleaseIdentity;

final class AdminController
{
    public const STAFF_SECTIONS = AdminRoutePolicy::SECTION_LABELS;
    public function __construct(
        private readonly TicketService $tickets = new TicketService(),
        private readonly BroadcastService $broadcastsService = new BroadcastService(),
        private readonly SubscriptionReminderService $subscriptionReminders = new SubscriptionReminderService(),
        private readonly UpdateService $updatesService = new UpdateService(),
        private readonly ProvisioningService $provisioning = new ProvisioningService(),
        private readonly SettingsService $settingsService = new SettingsService(),
        private readonly InboundSyncService $inboundSync = new InboundSyncService(),
        private readonly ReferralService $referrals = new ReferralService(),
        private readonly SubscriptionAdminService $subscriptionAdmin = new SubscriptionAdminService(),
        private readonly SubscriptionService $subscriptionsService = new SubscriptionService(),
        private readonly AutoDemoService $autoDemo = new AutoDemoService(),
        private readonly PromoCodeService $promoCodes = new PromoCodeService(),
        private readonly CatalogService $catalog = new CatalogService(),
        private readonly SupportFaqService $faq = new SupportFaqService(),
        private readonly BotMenuService $botMenu = new BotMenuService(),
        private readonly BotTextService $botTexts = new BotTextService(),
        private readonly ExpiredSubscriptionCleanupService $expiredCleanup = new ExpiredSubscriptionCleanupService(),
        private readonly SberUsdtPricingService $sberPricing = new SberUsdtPricingService(),
        private readonly PlanPeriodService $planPeriods = new PlanPeriodService(),
        private readonly PlanOrderService $planOrder = new PlanOrderService(),
        private readonly BackupService $backupsService = new BackupService(),
        private readonly LegacyImportService $legacyImports = new LegacyImportService(),
        private readonly ConnectionActivityService $connectionActivity = new ConnectionActivityService(),
        private readonly AuthRateLimiter $authLimiter = new AuthRateLimiter(),
        private readonly FinanceMetricsService $financeMetrics = new FinanceMetricsService(),
        private readonly FinancialRegisterService $financialRegister = new FinancialRegisterService(),
        private readonly FinanceCsvExporter $financeCsv = new FinanceCsvExporter(),
        private readonly OperationalHealthService $operationalHealth = new OperationalHealthService(),
        private readonly SupportQueueService $supportQueue = new SupportQueueService(),
        private readonly CustomerContextService $customerContext = new CustomerContextService(),
        private readonly ProductFunnelService $productFunnelService = new ProductFunnelService(),
        private readonly ActivationFollowUpService $activationFollowUps = new ActivationFollowUpService(),
        private readonly SubscriptionTemplateService $subscriptionTemplates = new SubscriptionTemplateService(),
        private readonly SubscriptionResponseRuleService $subscriptionResponseRules = new SubscriptionResponseRuleService(),
        private readonly AdminSessionService $adminSessions = new AdminSessionService(),
        private readonly AdminMfaService $adminMfa = new AdminMfaService(),
        private readonly AdminAuditService $adminAudit = new AdminAuditService(),
    ) {
    }

    public function loginForm(): void
    {
        if (Auth::admin() !== null) {
            Web::redirect('/admin');
        }
        if (Auth::pendingAdminLogin() !== null) {
            Web::redirect('/admin/login/2fa');
        }
        View::render('admin/login', ['title' => 'Вход для сотрудников'], 'layouts/admin-auth');
    }

    public function login(): void
    {
        Web::requireCsrf();
        $username = trim((string) ($_POST['username'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        try {
            $this->authLimiter->consume(AuthRateLimiter::ADMIN_LOGIN, $username, Web::ip());
        } catch (RateLimitExceeded $exception) {
            $this->audit(null, 'admin.login', 'admin', null, ['reason' => 'rate_limited'], null, 'denied');
            Web::tooManyRequests($exception->retryAfter());
        }
        $stmt = Database::connection()->prepare('SELECT * FROM admins WHERE username=? AND is_active=1');
        $stmt->execute([$username]);
        $admin = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$admin || !password_verify($password, (string) $admin['password_hash'])) {
            $this->audit($admin ? (int) $admin['id'] : null, 'admin.login', 'admin', $admin ? (string) $admin['id'] : null, ['reason' => 'invalid_credentials'], null, 'denied');
            usleep(500000);
            Web::flash('error', 'Неверный логин или пароль.');
            Web::redirect('/admin/login');
        }
        $this->authLimiter->clearIdentifier(AuthRateLimiter::ADMIN_LOGIN, $username);
        if ($this->adminMfa->isEnabled((int) $admin['id'])) {
            Auth::beginPendingAdminLogin((int) $admin['id']);
            $this->audit((int) $admin['id'], 'admin.login.password', 'admin', (string) $admin['id']);
            Web::redirect('/admin/login/2fa');
        }
        Auth::loginAdmin((int) $admin['id']);
        Database::connection()->prepare('UPDATE admins SET last_login_at=? WHERE id=?')->execute([Database::now(), $admin['id']]);
        $this->audit((int) $admin['id'], 'admin.login');
        Web::redirect('/admin');
    }

    public function loginMfaForm(): void
    {
        if (Auth::admin() !== null) {
            Web::redirect('/admin');
        }
        $admin = Auth::pendingAdminLogin();
        if ($admin === null) {
            Web::flash('warning', 'Проверка второго фактора истекла. Войдите снова.');
            Web::redirect('/admin/login');
        }
        Web::noStore();
        View::render('admin/login-2fa', ['title' => 'Двухфакторная проверка', 'admin' => $admin], 'layouts/admin-auth');
    }

    public function loginMfa(): void
    {
        Web::requireCsrf();
        $admin = Auth::pendingAdminLogin();
        if ($admin === null) {
            Web::flash('warning', 'Проверка второго фактора истекла. Войдите снова.');
            Web::redirect('/admin/login');
        }
        try {
            $this->authLimiter->consume(AuthRateLimiter::ADMIN_MFA, (string) $admin['username'], Web::ip());
            $method = $this->adminMfa->verifySecondFactor((int) $admin['id'], (string) ($_POST['code'] ?? ''));
            $this->authLimiter->clearIdentifier(AuthRateLimiter::ADMIN_MFA, (string) $admin['username']);
            Auth::completePendingAdminLogin();
            Database::connection()->prepare('UPDATE admins SET last_login_at=? WHERE id=?')->execute([Database::now(), $admin['id']]);
            $this->audit((int) $admin['id'], 'admin.login', 'admin', (string) $admin['id'], ['factor' => $method]);
            if ($method === 'recovery') {
                $this->audit((int) $admin['id'], 'admin.2fa.recovery.used', 'admin', (string) $admin['id']);
            }
            Web::redirect('/admin');
        } catch (RateLimitExceeded $exception) {
            $this->audit((int) $admin['id'], 'admin.login.2fa', 'admin', (string) $admin['id'], ['reason' => 'rate_limited'], null, 'denied');
            Web::tooManyRequests($exception->retryAfter());
        } catch (Throwable) {
            $this->audit((int) $admin['id'], 'admin.login.2fa', 'admin', (string) $admin['id'], ['reason' => 'invalid_factor'], null, 'denied');
            Web::flash('error', 'Неверный одноразовый или recovery-код.');
            Web::redirect('/admin/login/2fa');
        }
    }

    public function logout(): void
    {
        Web::requireCsrf();
        $admin = Auth::admin();
        if ($admin !== null) {
            $this->audit((int) $admin['id'], 'admin.logout', 'admin', (string) $admin['id']);
        }
        Auth::logout();
        Web::redirect('/admin/login');
    }

    public function dashboard(): void
    {
        $admin = Auth::requireAdmin();
        $pdo = Database::connection();
        $period = (int) ($_GET['period'] ?? 30);
        $period = in_array($period, [1, 7, 30, 60], true) ? $period : 30;
        $periodStart = Database::after('-' . $period . ' days');
        $today = date('Y-m-d 00:00:00');
        $active = $pdo->prepare('SELECT COUNT(*) FROM subscriptions WHERE status="active" AND expires_at>?');
        $active->execute([Database::now()]);
        $monthStart = date('Y-m-01 00:00:00');
        $finance = $this->financeMetrics->paidSince($monthStart);
        $paidRub = 0.0;
        foreach ($finance['currencies'] as $currency) {
            if ($currency['currency'] === 'RUB') {
                $paidRub = (float) $currency['gross_amount'];
                break;
            }
        }
        $stats = [
            'users' => (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn(),
            'active_subscriptions' => (int) $active->fetchColumn(),
            'open_tickets' => (int) $pdo->query('SELECT COUNT(*) FROM tickets WHERE status!="closed"')->fetchColumn(),
            // Kept for extensions that still read the old RUB-only field. The
            // dashboard itself renders the currency-separated finance model.
            'paid_month' => $paidRub,
            'failed_jobs' => (int) $pdo->query('SELECT COUNT(*) FROM jobs WHERE status="failed"')->fetchColumn(),
            'new_today' => (int) $pdo->query('SELECT COUNT(*) FROM users WHERE created_at>=' . $pdo->quote($today))->fetchColumn(),
            'online' => (int) $pdo->query('SELECT COUNT(*) FROM users WHERE last_seen_at>=' . $pdo->quote(Database::after('-10 minutes')))->fetchColumn(),
        ];
        $stmt = $pdo->prepare('SELECT created_at FROM users WHERE created_at>=? ORDER BY created_at');
        $stmt->execute([$periodStart]);
        $daily = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $createdAt) {
            $day = substr((string) $createdAt, 0, 10);
            $daily[$day] = ($daily[$day] ?? 0) + 1;
        }
        $registrations = array_sum($daily);
        $analytics = [
            'period' => $period,
            'registrations' => $registrations,
            'average' => $period > 0 ? round($registrations / $period, 1) : 0,
            'peak' => $daily === [] ? 0 : max($daily),
            'peak_day' => $daily === [] ? null : array_search(max($daily), $daily, true),
            'daily' => $daily,
            'active_users' => (int) $pdo->query('SELECT COUNT(DISTINCT user_id) FROM subscriptions WHERE status="active" AND expires_at>' . $pdo->quote(Database::now()))->fetchColumn(),
            'without_subscription' => (int) $pdo->query('SELECT COUNT(*) FROM users u WHERE NOT EXISTS (SELECT 1 FROM subscriptions s WHERE s.user_id=u.id)')->fetchColumn(),
            'expired_users' => (int) $pdo->query('SELECT COUNT(*) FROM users u WHERE EXISTS (SELECT 1 FROM subscriptions s WHERE s.user_id=u.id) AND NOT EXISTS (SELECT 1 FROM subscriptions s WHERE s.user_id=u.id AND s.status="active" AND s.expires_at>' . $pdo->quote(Database::now()) . ')')->fetchColumn(),
        ];
        $recentOperations = $this->financeMetrics->recent(10);
        $health = $this->operationalHealth->readiness();
        $externalHealth = $this->operationalHealth->externalSnapshot();
        View::render('admin/dashboard', [
            'title' => 'Главная',
            'admin' => $admin,
            'stats' => $stats,
            'finance' => $finance,
            'analytics' => $analytics,
            'recentOperations' => $recentOperations,
            'health' => $health,
            'externalHealth' => $externalHealth,
        ], 'layouts/admin');
    }

    public function plans(): void
    {
        $admin = Auth::requireAdmin();
        $rows = Database::connection()->query(
            'SELECT p.*, (SELECT COUNT(*) FROM plan_targets pt WHERE pt.plan_id=p.id) target_count,
                    (SELECT COUNT(*) FROM plan_periods pp WHERE pp.plan_id=p.id AND pp.period_type="purchase" AND pp.is_active=1) purchase_period_count,
                    (SELECT COUNT(*) FROM plan_periods pp WHERE pp.plan_id=p.id AND pp.period_type="renewal" AND pp.is_active=1) renewal_period_count,
                    (SELECT COUNT(*) FROM plan_periods pp WHERE pp.plan_id=p.id AND pp.period_type="purchase" AND pp.is_active=1 AND pp.is_free=1) free_purchase_count,
                    (SELECT COUNT(*) FROM plan_periods pp WHERE pp.plan_id=p.id AND pp.period_type="renewal" AND pp.is_active=1 AND pp.is_free=1) free_renewal_count
             FROM plans p ORDER BY p.sort_order,p.id'
        )->fetchAll(PDO::FETCH_ASSOC);
        View::render('admin/plans/index', ['title' => 'Тарифы', 'admin' => $admin, 'plans' => $rows], 'layouts/admin');
    }

    public function movePlan(string $id): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        try {
            $moved = $this->planOrder->move((int) $id, trim((string) ($_POST['direction'] ?? '')));
            Web::flash($moved ? 'success' : 'error', $moved ? 'Порядок тарифов обновлён.' : 'Тариф уже находится на крайней позиции.');
            if ($moved) {
                $this->audit((int) $admin['id'], 'plan.move', 'plan', $id, ['direction' => (string) ($_POST['direction'] ?? '')]);
            }
        } catch (Throwable $exception) {
            Web::flash('error', $exception->getMessage());
        }
        Web::redirect('/admin/plans');
    }

    public function planForm(?string $id = null): void
    {
        $admin = Auth::requireAdmin();
        $plan = null;
        $targetsText = '';
        $selectedTargets = [];
        $purchasePeriods = [];
        $renewalPeriods = [];
        if ($id !== null) {
            $stmt = Database::connection()->prepare('SELECT * FROM plans WHERE id=?');
            $stmt->execute([(int) $id]);
            $plan = $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Тариф не найден');
            $stmt = Database::connection()->prepare('SELECT node_id,inbound_ids FROM plan_targets WHERE plan_id=? ORDER BY node_id');
            $stmt->execute([$plan['id']]);
            $lines = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $target) {
                $inboundIds = array_values(array_map('intval', json_decode((string) $target['inbound_ids'], true) ?: []));
                $selectedTargets[(int) $target['node_id']] = $inboundIds;
                $lines[] = $target['node_id'] . ':' . implode(',', $inboundIds);
            }
            $targetsText = implode("\n", $lines);
            $purchasePeriods = $this->planPeriods->forPlan((int) $plan['id'], PlanPeriodService::PURCHASE, false);
            $renewalPeriods = $this->planPeriods->forPlan((int) $plan['id'], PlanPeriodService::RENEWAL, false);
        }
        $nodes = Database::connection()->query('SELECT id,name,is_active FROM vpn_nodes ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $inboundsByNode = [];
        foreach ($nodes as $node) {
            $inboundsByNode[(int) $node['id']] = [];
        }
        $rows = Database::connection()->query(
            'SELECT i.*,COALESCE(o.sort_order,100000+i.inbound_id) display_order
             FROM vpn_inbounds i LEFT JOIN vpn_inbound_order o ON o.node_id=i.node_id AND o.inbound_id=i.inbound_id
             ORDER BY i.node_id,i.is_available DESC,display_order,i.inbound_id'
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $inboundsByNode[(int) $row['node_id']][] = $row;
        }
        foreach ($selectedTargets as $nodeId => $inboundIds) {
            $known = array_map(static fn (array $row): int => (int) $row['inbound_id'], $inboundsByNode[$nodeId] ?? []);
            foreach ($inboundIds as $inboundId) {
                if (!in_array($inboundId, $known, true)) {
                    $inboundsByNode[$nodeId][] = [
                        'inbound_id' => $inboundId,
                        'source_name' => 'Inbound #' . $inboundId,
                        'display_name' => null,
                        'protocol' => 'unknown',
                        'port' => 0,
                        'is_available' => 0,
                    ];
                }
            }
        }
        View::render('admin/plans/form', [
            'title' => $plan ? 'Редактирование тарифа' : 'Новый тариф',
            'admin' => $admin,
            'plan' => $plan,
            'nodes' => $nodes,
            'targetsText' => $targetsText,
            'selectedTargets' => $selectedTargets,
            'inboundsByNode' => $inboundsByNode,
            'purchasePeriods' => $purchasePeriods,
            'renewalPeriods' => $renewalPeriods,
        ], 'layouts/admin');
    }

    public function savePlan(?string $id = null): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        $data = [
            'code' => trim((string) ($_POST['code'] ?? '')),
            'name' => trim((string) ($_POST['name'] ?? '')),
            'description' => trim((string) ($_POST['description'] ?? '')),
            'duration_days' => max(1, (int) ($_POST['duration_days'] ?? 30)),
            'price_rub' => max(0, (float) ($_POST['price_rub'] ?? 0)),
            'price_crypto' => max(0, (float) ($_POST['price_crypto'] ?? 0)),
            'crypto_asset' => strtoupper(trim((string) ($_POST['crypto_asset'] ?? 'USDT'))),
            'device_limit' => max(1, (int) ($_POST['device_limit'] ?? 1)),
            'traffic_gb' => max(0, (int) ($_POST['traffic_gb'] ?? 0)),
            'device_addon_enabled' => isset($_POST['device_addon_enabled']) ? 1 : 0,
            'device_price_rub' => max(0, (float) ($_POST['device_price_rub'] ?? 0)),
            'device_price_crypto' => max(0, (float) ($_POST['device_price_crypto'] ?? 0)),
            'traffic_addon_enabled' => isset($_POST['traffic_addon_enabled']) ? 1 : 0,
            'traffic_package_gb' => max(0, min(100000, (int) ($_POST['traffic_package_gb'] ?? 0))),
            'traffic_price_rub' => max(0, (float) ($_POST['traffic_price_rub'] ?? 0)),
            'traffic_price_crypto' => max(0, (float) ($_POST['traffic_price_crypto'] ?? 0)),
            'traffic_reset_enabled' => isset($_POST['traffic_reset_enabled']) ? 1 : 0,
            'traffic_reset_price_rub' => max(0, (float) ($_POST['traffic_reset_price_rub'] ?? 0)),
            'traffic_reset_price_crypto' => max(0, (float) ($_POST['traffic_reset_price_crypto'] ?? 0)),
            'auto_traffic_reset' => isset($_POST['auto_traffic_reset']) ? 1 : 0,
            'traffic_reset_interval_days' => max(1, min(365, (int) ($_POST['traffic_reset_interval_days'] ?? 30))),
            'auto_demo_enabled' => isset($_POST['auto_demo_enabled']) ? 1 : 0,
            'demo_duration_days' => max(1, min(30, (int) ($_POST['demo_duration_days'] ?? 1))),
            'show_keys' => isset($_POST['show_keys']) ? 1 : 0,
            'is_active' => isset($_POST['is_active']) ? 1 : 0,
            'sort_order' => (int) ($_POST['sort_order'] ?? 100),
        ];
        $sberRate = (float) Config::get('pricing.sber_usd_sell_rate', 0);
        if ((bool) Config::get('pricing.sber_usdt_enabled', true) && $sberRate > 0) {
            $data['price_crypto'] = SberUsdtPricingService::convertRub((float) $data['price_rub'], $sberRate);
            $data['device_price_crypto'] = SberUsdtPricingService::convertRub((float) $data['device_price_rub'], $sberRate);
            $data['traffic_price_crypto'] = SberUsdtPricingService::convertRub((float) $data['traffic_price_rub'], $sberRate);
            $data['traffic_reset_price_crypto'] = SberUsdtPricingService::convertRub((float) $data['traffic_reset_price_rub'], $sberRate);
            $data['crypto_asset'] = 'USDT';
        }
        if (!preg_match('/^[a-z0-9_-]{2,64}$/', $data['code']) || $data['name'] === '') {
            Web::flash('error', 'Заполните название и корректный код тарифа.');
            Web::redirect($id === null ? '/admin/plans/new' : '/admin/plans/' . $id);
        }
        if ($data['device_addon_enabled'] === 1 && $data['device_price_rub'] <= 0 && $data['device_price_crypto'] <= 0) {
            Web::flash('error', 'Для платного расширения устройств укажите хотя бы одну цену.');
            Web::redirect($id === null ? '/admin/plans/new' : '/admin/plans/' . $id);
        }
        if ($data['traffic_gb'] === 0 && ($data['traffic_addon_enabled'] === 1 || $data['traffic_reset_enabled'] === 1 || $data['auto_traffic_reset'] === 1)) {
            Web::flash('error', 'Покупка и сброс трафика доступны только для тарифа с конечным лимитом ГБ.');
            Web::redirect($id === null ? '/admin/plans/new' : '/admin/plans/' . $id);
        }
        if ($data['traffic_addon_enabled'] === 1 && ($data['traffic_package_gb'] < 1 || ($data['traffic_price_rub'] <= 0 && $data['traffic_price_crypto'] <= 0))) {
            Web::flash('error', 'Для платного трафика укажите размер пакета и хотя бы одну цену.');
            Web::redirect($id === null ? '/admin/plans/new' : '/admin/plans/' . $id);
        }
        if ($data['traffic_reset_enabled'] === 1 && $data['traffic_reset_price_rub'] <= 0 && $data['traffic_reset_price_crypto'] <= 0) {
            Web::flash('error', 'Для платного сброса трафика укажите хотя бы одну цену.');
            Web::redirect($id === null ? '/admin/plans/new' : '/admin/plans/' . $id);
        }
        try {
            $purchasePeriods = PlanPeriodService::normalizePosted($_POST['purchase_periods'] ?? [], PlanPeriodService::PURCHASE);
            $renewalPeriods = PlanPeriodService::normalizePosted($_POST['renewal_periods'] ?? [], PlanPeriodService::RENEWAL);
        } catch (Throwable $exception) {
            Web::flash('error', $exception->getMessage());
            Web::redirect($id === null ? '/admin/plans/new' : '/admin/plans/' . $id);
        }
        try {
            $targets = isset($_POST['targets_ui'])
                ? $this->parseTargetSelection($_POST['target_nodes'] ?? [], $_POST['target_inbounds'] ?? [])
                : $this->parseTargets((string) ($_POST['targets'] ?? ''));
        } catch (Throwable $exception) {
            Web::flash('error', $exception->getMessage());
            Web::redirect($id === null ? '/admin/plans/new' : '/admin/plans/' . $id);
        }
        if (($data['is_active'] === 1 || $data['auto_demo_enabled'] === 1) && $targets === []) {
            Web::flash('error', 'Активный или демо-тариф должен иметь хотя бы один узел и inbound ID.');
            Web::redirect($id === null ? '/admin/plans/new' : '/admin/plans/' . $id);
        }
        try {
            $planId = Database::transaction(static function (PDO $pdo) use ($id, $data, $targets, $purchasePeriods, $renewalPeriods): int {
                if ($id === null) {
                    $stmt = $pdo->prepare(
                        'INSERT INTO plans (code,name,description,duration_days,price_rub,price_crypto,crypto_asset,device_limit,traffic_gb,device_addon_enabled,device_price_rub,device_price_crypto,traffic_addon_enabled,traffic_package_gb,traffic_price_rub,traffic_price_crypto,traffic_reset_enabled,traffic_reset_price_rub,traffic_reset_price_crypto,auto_traffic_reset,traffic_reset_interval_days,auto_demo_enabled,demo_duration_days,show_keys,is_active,sort_order)
                         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
                    );
                    $stmt->execute(array_values($data));
                    $planId = (int) $pdo->lastInsertId();
                } else {
                    $planId = (int) $id;
                    $stmt = $pdo->prepare(
                        'UPDATE plans SET code=?,name=?,description=?,duration_days=?,price_rub=?,price_crypto=?,crypto_asset=?,device_limit=?,traffic_gb=?,device_addon_enabled=?,device_price_rub=?,device_price_crypto=?,traffic_addon_enabled=?,traffic_package_gb=?,traffic_price_rub=?,traffic_price_crypto=?,traffic_reset_enabled=?,traffic_reset_price_rub=?,traffic_reset_price_crypto=?,auto_traffic_reset=?,traffic_reset_interval_days=?,auto_demo_enabled=?,demo_duration_days=?,show_keys=?,is_active=?,sort_order=? WHERE id=?'
                    );
                    $values = array_values($data);
                    $values[] = $planId;
                    $stmt->execute($values);
                }
                if ($data['auto_demo_enabled'] === 1) {
                    $pdo->prepare('UPDATE plans SET auto_demo_enabled=0 WHERE id<>?')->execute([$planId]);
                }
                $pdo->prepare('DELETE FROM plan_targets WHERE plan_id=?')->execute([$planId]);
                $stmt = $pdo->prepare('INSERT INTO plan_targets (plan_id,node_id,inbound_ids) VALUES (?,?,?)');
                foreach ($targets as $nodeId => $inbounds) {
                    $stmt->execute([$planId, $nodeId, json_encode($inbounds, JSON_THROW_ON_ERROR)]);
                }
                PlanPeriodService::replace($pdo, $planId, $purchasePeriods, $renewalPeriods);
                return $planId;
            });
        } catch (Throwable $exception) {
            Web::flash('error', 'Не удалось сохранить тариф: ' . $exception->getMessage());
            Web::redirect($id === null ? '/admin/plans/new' : '/admin/plans/' . $id);
        }
        $this->audit((int) $admin['id'], 'plan.save', 'plan', (string) $planId);
        Web::flash('success', 'Тариф сохранен.');
        Web::redirect('/admin/plans/' . $planId);
    }

    public function nodes(): void
    {
        $admin = Auth::requireAdmin();
        $nodes = Database::connection()->query(
            'SELECT n.*,COALESCE(s.vpn_flow,"") vpn_flow FROM vpn_nodes n LEFT JOIN vpn_node_settings s ON s.node_id=n.id ORDER BY n.id'
        )->fetchAll(PDO::FETCH_ASSOC);
        View::render('admin/nodes/index', ['title' => 'Узлы 3X-UI', 'admin' => $admin, 'nodes' => $nodes], 'layouts/admin');
    }

    public function servers(): void
    {
        $admin = Auth::requireAdmin();
        $nodes = Database::connection()->query('SELECT * FROM vpn_nodes ORDER BY is_active DESC,id')->fetchAll(PDO::FETCH_ASSOC);
        $inboundsByNode = [];
        $total = 0;
        $available = 0;
        foreach ($nodes as $node) {
            $inboundsByNode[(int) $node['id']] = [];
        }
        $rows = Database::connection()->query(
            'SELECT i.*,COALESCE(o.sort_order,100000+i.inbound_id) display_order
             FROM vpn_inbounds i LEFT JOIN vpn_inbound_order o ON o.node_id=i.node_id AND o.inbound_id=i.inbound_id
             ORDER BY i.node_id,i.is_available DESC,display_order,i.inbound_id'
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $inboundsByNode[(int) $row['node_id']][] = $row;
            $total++;
            $available += (int) $row['is_available'];
        }
        View::render('admin/servers', [
            'title' => 'Серверы',
            'admin' => $admin,
            'nodes' => $nodes,
            'inboundsByNode' => $inboundsByNode,
            'total' => $total,
            'available' => $available,
        ], 'layouts/admin');
    }

    public function syncAllServers(): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        $nodes = Database::connection()->query('SELECT * FROM vpn_nodes ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $synced = 0;
        $servers = 0;
        $failed = [];
        foreach ($nodes as $node) {
            try {
                $inbounds = $this->inboundSync->sync($node);
                $synced++;
                $servers += count($inbounds);
            } catch (Throwable $exception) {
                $failed[] = (string) $node['name'];
            }
        }
        if ($synced > 0) {
            Web::flash('success', 'Обновлено узлов: ' . $synced . ', загружено серверов: ' . $servers . '.');
        }
        if ($failed !== []) {
            Web::flash('error', 'Не удалось обновить узлы: ' . implode(', ', $failed) . '.');
        } elseif ($nodes === []) {
            Web::flash('error', 'Сначала добавьте хотя бы один узел 3X-UI.');
        }
        $this->audit((int) $admin['id'], 'servers.sync_all', 'vpn_node');
        Web::redirect('/admin/servers');
    }

    public function nodeForm(?string $id = null): void
    {
        $admin = Auth::requireAdmin();
        $node = null;
        $inbounds = [];
        if ($id !== null) {
            $stmt = Database::connection()->prepare(
                'SELECT n.*,COALESCE(s.vpn_flow,"") vpn_flow FROM vpn_nodes n LEFT JOIN vpn_node_settings s ON s.node_id=n.id WHERE n.id=?'
            );
            $stmt->execute([(int) $id]);
            $node = $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Узел не найден');
            $stmt = Database::connection()->prepare('SELECT * FROM vpn_inbounds WHERE node_id=? ORDER BY is_available DESC,inbound_id');
            $stmt->execute([(int) $id]);
            $inbounds = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
        View::render('admin/nodes/form', ['title' => $node ? 'Редактирование узла' : 'Новый узел', 'admin' => $admin, 'node' => $node, 'inbounds' => $inbounds], 'layouts/admin');
    }

    public function saveNode(?string $id = null): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        $name = trim((string) ($_POST['name'] ?? ''));
        $baseUrl = rtrim(trim((string) ($_POST['base_url'] ?? '')), '/');
        $subscriptionTemplate = trim((string) ($_POST['subscription_url_template'] ?? ''));
        $apiMode = (string) ($_POST['api_mode'] ?? 'auto');
        $vpnFlow = (string) ($_POST['vpn_flow'] ?? '');
        $verifyTls = isset($_POST['verify_tls']);
        $tlsCaFile = trim((string) ($_POST['tls_ca_file'] ?? ''));
        if ($name === '' || !filter_var($baseUrl, FILTER_VALIDATE_URL) || !in_array($apiMode, ['auto', 'token', 'login'], true)) {
            Web::flash('error', 'Проверьте название, URL и режим API.');
            Web::redirect($id === null ? '/admin/nodes/new' : '/admin/nodes/' . $id);
        }
        if ($subscriptionTemplate !== '' && (!str_contains($subscriptionTemplate, '{subId}') || !str_starts_with($subscriptionTemplate, 'http'))) {
            Web::flash('error', 'Шаблон подписки должен быть URL и содержать {subId}.');
            Web::redirect($id === null ? '/admin/nodes/new' : '/admin/nodes/' . $id);
        }
        if (!in_array($vpnFlow, ['', 'xtls-rprx-vision'], true)) {
            Web::flash('error', 'Выберите поддерживаемый Flow для узла.');
            Web::redirect($id === null ? '/admin/nodes/new' : '/admin/nodes/' . $id);
        }
        $pdo = Database::connection();
        $existing = null;
        if ($id !== null) {
            $stmt = $pdo->prepare('SELECT * FROM vpn_nodes WHERE id=?');
            $stmt->execute([(int) $id]);
            $existing = $stmt->fetch(PDO::FETCH_ASSOC);
        }
        if ($tlsCaFile !== '' && (basename($tlsCaFile) !== $tlsCaFile || preg_match('/^[A-Za-z0-9._-]+\.pem$/', $tlsCaFile) !== 1)) {
            Web::flash('error', 'Private CA должен быть PEM-файлом из resources/certs/private.');
            Web::redirect($id === null ? '/admin/nodes/new' : '/admin/nodes/' . $id);
        }
        $caPath = $tlsCaFile !== '' ? BASE_PATH . '/resources/certs/private/' . $tlsCaFile : null;
        try {
            $outboundPolicy = OutboundUrlPolicy::fromConfig();
            $urlOptions = new OutboundRequestOptions(verifyTls: $verifyTls, caFile: $caPath);
            $outboundPolicy->prepare($baseUrl, $urlOptions);
            if ($subscriptionTemplate !== '') {
                $outboundPolicy->prepare(str_replace(['{subId}', '{email}'], ['validation', 'validation'], $subscriptionTemplate), $urlOptions);
            }
        } catch (Throwable $exception) {
            Web::flash('error', $exception->getMessage());
            Web::redirect($id === null ? '/admin/nodes/new' : '/admin/nodes/' . $id);
        }
        $token = trim((string) ($_POST['api_token'] ?? ''));
        $username = trim((string) ($_POST['username'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        try {
            $binding = (new NodeCredentialBinding())->bind($existing ?: null, $baseUrl, $apiMode, $token, $username, $password);
        } catch (Throwable $exception) {
            Web::flash('error', $exception->getMessage());
            Web::redirect($id === null ? '/admin/nodes/new' : '/admin/nodes/' . $id);
        }
        $requestedActive = isset($_POST['is_active']);
        $isActive = $binding['auth_state'] === NodeCredentialBinding::STATE_READY && $requestedActive;
        if ($id === null) {
            $stmt = $pdo->prepare(
                'INSERT INTO vpn_nodes (name,base_url,api_mode,api_token_encrypted,username_encrypted,password_encrypted,credential_authority,auth_state,subscription_url_template,verify_tls,tls_ca_file,is_active)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?)'
            );
            $stmt->execute([$name, $baseUrl, $apiMode, $binding['api_token_encrypted'], $binding['username_encrypted'], $binding['password_encrypted'], $binding['credential_authority'], $binding['auth_state'], $subscriptionTemplate ?: null, $verifyTls ? 1 : 0, $tlsCaFile ?: null, $isActive ? 1 : 0]);
            $nodeId = (int) $pdo->lastInsertId();
        } else {
            $nodeId = (int) $id;
            $stmt = $pdo->prepare(
                'UPDATE vpn_nodes SET name=?,base_url=?,api_mode=?,api_token_encrypted=?,username_encrypted=?,password_encrypted=?,credential_authority=?,auth_state=?,subscription_url_template=?,verify_tls=?,tls_ca_file=?,is_active=?,security_revision=security_revision+1 WHERE id=? AND security_revision=?'
            );
            $stmt->execute([$name, $baseUrl, $apiMode, $binding['api_token_encrypted'], $binding['username_encrypted'], $binding['password_encrypted'], $binding['credential_authority'], $binding['auth_state'], $subscriptionTemplate ?: null, $verifyTls ? 1 : 0, $tlsCaFile ?: null, $isActive ? 1 : 0, $nodeId, (int) ($existing['security_revision'] ?? 0)]);
            if ($stmt->rowCount() !== 1) {
                Web::flash('error', 'Узел уже изменён в другом запросе. Обновите страницу и повторите сохранение.');
                Web::redirect('/admin/nodes/' . $nodeId);
            }
        }
        $flowSql = Database::isSqlite()
            ? 'INSERT INTO vpn_node_settings (node_id,vpn_flow,updated_at) VALUES (?,?,?) ON CONFLICT(node_id) DO UPDATE SET vpn_flow=excluded.vpn_flow,updated_at=excluded.updated_at'
            : 'INSERT INTO vpn_node_settings (node_id,vpn_flow,updated_at) VALUES (?,?,?) ON DUPLICATE KEY UPDATE vpn_flow=VALUES(vpn_flow),updated_at=VALUES(updated_at)';
        $pdo->prepare($flowSql)->execute([$nodeId, $vpnFlow, Database::now()]);
        $this->audit((int) $admin['id'], 'node.save', 'vpn_node', (string) $nodeId);
        $stmt = $pdo->prepare(
            'SELECT n.*,COALESCE(s.vpn_flow,"") vpn_flow FROM vpn_nodes n LEFT JOIN vpn_node_settings s ON s.node_id=n.id WHERE n.id=?'
        );
        $stmt->execute([$nodeId]);
        $savedNode = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($binding['auth_state'] === NodeCredentialBinding::STATE_REAUTH_REQUIRED) {
            Web::flash('error', 'Authority узла изменён. Старые credentials удалены; узел отключён до повторной авторизации.');
            Web::redirect('/admin/nodes/' . $nodeId);
        }
        try {
            if (!$savedNode) {
                throw new RuntimeException('Сохранённый узел не найден в базе данных.');
            }
            $inbounds = $this->inboundSync->sync($savedNode);
            Web::flash('success', 'Узел сохранен. Автоматически загружено серверов: ' . count($inbounds) . '.');
        } catch (Throwable $exception) {
            Web::flash('error', 'Узел сохранен, но серверы автоматически не загрузились: ' . $exception->getMessage());
        }
        try {
            $flowResult = $this->provisioning->applyNodeFlow($nodeId);
            if ($flowResult['failed'] > 0) {
                Web::flash('error', 'Flow применён не всем клиентам: успешно ' . $flowResult['updated'] . ', ошибок ' . $flowResult['failed'] . '. ' . implode('; ', array_slice($flowResult['errors'], 0, 5)));
            } elseif ($flowResult['updated'] > 0) {
                Web::flash('success', 'Flow автоматически применён к действующим клиентам: ' . $flowResult['updated'] . '.');
            }
        } catch (Throwable $exception) {
            Web::flash('error', 'Узел сохранён, но Flow не удалось применить клиентам: ' . $exception->getMessage());
        }
        Web::redirect('/admin/nodes/' . $nodeId);
    }

    public function testNode(string $id): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        $stmt = Database::connection()->prepare('SELECT * FROM vpn_nodes WHERE id=?');
        $stmt->execute([(int) $id]);
        $node = $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Узел не найден');
        try {
            $result = $this->inboundSync->testAndSync($node);
            Web::flash('success', 'Соединение с 3X-UI установлено. Загружено серверов: ' . count($result['inbounds']) . '.');
        } catch (Throwable $exception) {
            Web::flash('error', $exception->getMessage());
        }
        $this->audit((int) $admin['id'], 'node.test', 'vpn_node', $id);
        Web::redirect('/admin/nodes/' . $id);
    }

    public function syncNodeInbounds(string $id): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        $stmt = Database::connection()->prepare('SELECT * FROM vpn_nodes WHERE id=?');
        $stmt->execute([(int) $id]);
        $node = $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Узел не найден');
        try {
            $inbounds = $this->inboundSync->sync($node);
            Web::flash('success', 'Список серверов обновлен: ' . count($inbounds) . '.');
            $this->audit((int) $admin['id'], 'node.inbounds.sync', 'vpn_node', $id);
        } catch (Throwable $exception) {
            Web::flash('error', $exception->getMessage());
        }
        Web::redirect(($_POST['return_to'] ?? '') === '/admin/servers' ? '/admin/servers' : '/admin/nodes/' . $id);
    }

    public function saveInboundNames(string $id): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        $names = $_POST['display_names'] ?? [];
        if (!is_array($names)) {
            $names = [];
        }
        $order = $_POST['inbound_order'] ?? [];
        $order = is_array($order) ? array_values(array_unique(array_filter(array_map('intval', $order), static fn (int $value): bool => $value > 0))) : [];
        Database::transaction(static function (PDO $pdo) use ($names, $order, $id): void {
            $nameStmt = $pdo->prepare('UPDATE vpn_inbounds SET display_name=?,updated_at=? WHERE node_id=? AND inbound_id=?');
            foreach ($names as $inboundId => $name) {
                $inboundId = (int) $inboundId;
                if ($inboundId < 1 || is_array($name)) {
                    continue;
                }
                $displayName = mb_substr(trim((string) $name), 0, 255);
                $nameStmt->execute([$displayName !== '' ? $displayName : null, Database::now(), (int) $id, $inboundId]);
            }
            $existing = $pdo->prepare('SELECT inbound_id FROM vpn_inbounds WHERE node_id=?');
            $existing->execute([(int) $id]);
            $allowed = array_fill_keys(array_map('intval', $existing->fetchAll(PDO::FETCH_COLUMN)), true);
            $upsertSql = Database::isSqlite()
                ? 'INSERT INTO vpn_inbound_order (node_id,inbound_id,sort_order,updated_at) VALUES (?,?,?,?) ON CONFLICT(node_id,inbound_id) DO UPDATE SET sort_order=excluded.sort_order,updated_at=excluded.updated_at'
                : 'INSERT INTO vpn_inbound_order (node_id,inbound_id,sort_order,updated_at) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE sort_order=VALUES(sort_order),updated_at=VALUES(updated_at)';
            $orderStmt = $pdo->prepare($upsertSql);
            foreach ($order as $position => $inboundId) {
                if (!isset($allowed[$inboundId])) {
                    continue;
                }
                $orderStmt->execute([(int) $id, $inboundId, ($position + 1) * 10, Database::now()]);
            }
        });
        $this->clearNodeSubscriptionCache((int) $id);
        $this->audit((int) $admin['id'], 'node.inbounds.rename', 'vpn_node', $id);
        Web::flash('success', 'Названия и порядок серверов сохранены.');
        Web::redirect(($_POST['return_to'] ?? '') === '/admin/servers' ? '/admin/servers' : '/admin/nodes/' . $id);
    }

    public function tickets(): void
    {
        $admin = Auth::requireAdmin();
        $filterError = null;
        try {
            $queue = $this->supportQueue->paginate($_GET);
        } catch (\InvalidArgumentException $exception) {
            http_response_code(400);
            $filterError = $exception->getMessage();
            $queue = $this->supportQueue->paginate([]);
        }
        View::render('admin/tickets/index', [
            'title' => 'Тикеты',
            'admin' => $admin,
            'queue' => $queue,
            'tickets' => $queue['rows'],
            'assignees' => $this->supportQueue->assignees(),
            'filterError' => $filterError,
        ], 'layouts/admin');
    }

    public function ticket(string $id): void
    {
        $admin = Auth::requireAdmin();
        $ticket = $this->tickets->find((int) $id) ?: throw new RuntimeException('Тикет не найден');
        $page = $this->tickets->messagePage((int) $ticket['id']);
        $messages = $page['messages'];
        $this->tickets->markRead((int) $ticket['id'], 'admin', $page['after_cursor']);
        $userStmt = Database::connection()->prepare('SELECT * FROM users WHERE id=?');
        $userStmt->execute([(int) $ticket['user_id']]);
        $ticketUser = $userStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $templates = Database::connection()->query('SELECT * FROM reply_templates WHERE is_active=1 ORDER BY title')->fetchAll(PDO::FETCH_ASSOC);
        $ticket['sla_status'] = SupportQueueService::slaStatus($ticket);
        View::render('admin/tickets/show', [
            'title' => 'Тикет #' . $ticket['public_id'],
            'admin' => $admin,
            'ticket' => $ticket,
            'ticketUser' => $ticketUser,
            'messages' => $messages,
            'messagePage' => $page,
            'templates' => $templates,
            'assignees' => $this->supportQueue->assignees(),
            'customerContext' => $this->customerContext->forTicket($ticket),
        ], 'layouts/admin');
    }

    public function replyTicket(string $id): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        $ticket = $this->tickets->find((int) $id) ?: throw new RuntimeException('Тикет не найден');
        $message = trim((string) ($_POST['message'] ?? ''));
        if ($message === '' && (int) ($_POST['template_id'] ?? 0) > 0) {
            $stmt = Database::connection()->prepare('SELECT body FROM reply_templates WHERE id=? AND is_active=1');
            $stmt->execute([(int) $_POST['template_id']]);
            $message = (string) ($stmt->fetchColumn() ?: '');
        }
        try {
            $this->tickets->addOperatorMessage(
                $ticket,
                $message,
                (int) $admin['id'],
                null,
                max(0, (int) ($_POST['reply_to_message_id'] ?? 0)),
                max(0, (int) ($_POST['ticket_version'] ?? -1)),
            );
            $fresh = $this->tickets->find((int) $ticket['id']) ?? $ticket;
            $this->audit((int) $admin['id'], 'ticket.reply', 'ticket', $id, [], (int) $ticket['user_id']);
            if ($this->wantsJson()) {
                Web::json(['ok' => true, 'version' => (int) ($fresh['version'] ?? 0)]);
            }
            Web::flash('success', 'Ответ отправлен клиенту.');
        } catch (TicketConflict $exception) {
            if ($this->wantsJson()) {
                $fresh = $this->tickets->find((int) $id);
                Web::json(['ok' => false, 'error' => $exception->getMessage(), 'version' => (int) ($fresh['version'] ?? 0)], 409);
            }
            http_response_code(409);
            Web::flash('error', $exception->getMessage());
            $this->ticket($id);
            return;
        } catch (Throwable $exception) {
            if ($this->wantsJson()) {
                Web::json(['ok' => false, 'error' => $exception->getMessage()], 422);
            }
            Web::flash('error', $exception->getMessage());
        }
        Web::redirect('/admin/tickets/' . $id);
    }

    public function ticketMessages(string $id): void
    {
        Auth::requireAdmin();
        $ticket = $this->tickets->find((int) $id) ?: throw new RuntimeException('Тикет не найден');
        $page = $this->tickets->messagePage(
            (int) $ticket['id'],
            max(0, (int) ($_GET['before'] ?? 0)) ?: null,
            max(0, (int) ($_GET['after'] ?? 0)) ?: null,
            max(1, (int) ($_GET['limit'] ?? TicketService::DEFAULT_HISTORY_PAGE)),
        );
        $messages = $this->serializeTicketMessages($page['messages']);
        $this->tickets->markRead((int) $ticket['id'], 'admin', $page['after_cursor']);
        $freshTicket = $this->tickets->find((int) $ticket['id']) ?? $ticket;
        Web::json([
            'ok' => true,
            'messages' => $messages,
            'status' => $freshTicket['status'],
            'status_label' => TicketService::statusLabel((string) $freshTicket['status']),
            'version' => (int) ($freshTicket['version'] ?? 0),
            'before_cursor' => $page['before_cursor'],
            'after_cursor' => $page['after_cursor'],
            'has_older' => $page['has_older'],
            'has_newer' => $page['has_newer'],
            'limit' => $page['limit'],
        ]);
    }

    public function closeTicket(string $id): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        $ticket = $this->tickets->find((int) $id) ?: throw new RuntimeException('Тикет не найден');
        try {
            $this->tickets->close($ticket, (int) $admin['id'], max(0, (int) ($_POST['ticket_version'] ?? -1)));
        } catch (TicketConflict $exception) {
            if ($this->wantsJson()) {
                $fresh = $this->tickets->find((int) $id);
                Web::json(['ok' => false, 'error' => $exception->getMessage(), 'version' => (int) ($fresh['version'] ?? 0)], 409);
            }
            http_response_code(409);
            Web::flash('error', $exception->getMessage());
            $this->ticket($id);
            return;
        }
        $this->audit((int) $admin['id'], 'ticket.close', 'ticket', $id, [], (int) $ticket['user_id']);
        Web::redirect('/admin/tickets/' . $id);
    }

    public function updateTicketQueue(string $id): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        $ticket = $this->tickets->find((int) $id) ?: throw new RuntimeException('Тикет не найден');
        try {
            $fresh = $this->supportQueue->update(
                $ticket,
                (string) ($_POST['priority'] ?? 'normal'),
                (int) ($_POST['assignee_admin_id'] ?? 0) ?: null,
                max(0, (int) ($_POST['ticket_version'] ?? -1)),
            );
            $this->audit((int) $admin['id'], 'ticket.queue_update', 'ticket', $id, [
                'priority' => (string) $fresh['priority'],
                'assignee_admin_id' => isset($fresh['assignee_admin_id']) ? (int) $fresh['assignee_admin_id'] : null,
            ], (int) $ticket['user_id']);
            Web::flash('success', 'Очередь тикета обновлена.');
        } catch (TicketConflict $exception) {
            http_response_code(409);
            Web::flash('error', $exception->getMessage());
            $this->ticket($id);
            return;
        } catch (Throwable $exception) {
            Web::flash('error', $exception->getMessage());
        }
        Web::redirect('/admin/tickets/' . $id);
    }

    public function templates(): void
    {
        $admin = Auth::requireAdmin();
        $rows = Database::connection()->query('SELECT * FROM reply_templates ORDER BY title')->fetchAll(PDO::FETCH_ASSOC);
        View::render('admin/templates', ['title' => 'Шаблоны ответов', 'admin' => $admin, 'templates' => $rows], 'layouts/admin');
    }

    public function saveTemplate(): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        $id = (int) ($_POST['id'] ?? 0);
        $code = trim((string) ($_POST['code'] ?? ''));
        $title = trim((string) ($_POST['title'] ?? ''));
        $body = trim((string) ($_POST['body'] ?? ''));
        if (!preg_match('/^[a-zA-Z0-9_-]{2,64}$/', $code) || $title === '' || $body === '') {
            Web::flash('error', 'Заполните код, название и текст шаблона.');
            Web::redirect('/admin/templates');
        }
        try {
            if ($id > 0) {
                Database::connection()->prepare('UPDATE reply_templates SET code=?,title=?,body=?,is_active=? WHERE id=?')
                    ->execute([$code, $title, $body, isset($_POST['is_active']) ? 1 : 0, $id]);
            } else {
                Database::connection()->prepare('INSERT INTO reply_templates (code,title,body,is_active) VALUES (?,?,?,?)')
                    ->execute([$code, $title, $body, isset($_POST['is_active']) ? 1 : 0]);
                $id = (int) Database::connection()->lastInsertId();
            }
        } catch (Throwable $exception) {
            Web::flash('error', 'Не удалось сохранить шаблон: ' . $exception->getMessage());
            Web::redirect('/admin/templates');
        }
        $this->audit((int) $admin['id'], 'template.save', 'reply_template', (string) $id);
        Web::flash('success', 'Шаблон сохранен.');
        Web::redirect('/admin/templates');
    }

    public function instructions(): void
    {
        $admin = Auth::requireAdmin();
        $rows = Database::connection()->query('SELECT * FROM instructions ORDER BY sort_order,id')->fetchAll(PDO::FETCH_ASSOC);
        View::render('admin/instructions', ['title' => 'Инструкции', 'admin' => $admin, 'instructions' => $rows], 'layouts/admin');
    }

    public function saveInstruction(): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        $id = (int) ($_POST['id'] ?? 0);
        $slug = trim((string) ($_POST['slug'] ?? ''));
        $title = trim((string) ($_POST['title'] ?? ''));
        $summary = trim((string) ($_POST['summary'] ?? ''));
        $body = trim((string) ($_POST['body'] ?? ''));
        if (!preg_match('/^[a-z0-9_-]{2,120}$/', $slug) || $title === '' || $body === '') {
            Web::flash('error', 'Проверьте slug, название и текст инструкции.');
            Web::redirect('/admin/instructions');
        }
        $values = [$slug, $title, $summary, $body, isset($_POST['is_active']) ? 1 : 0, (int) ($_POST['sort_order'] ?? 100)];
        try {
            if ($id > 0) {
                $values[] = $id;
                Database::connection()->prepare('UPDATE instructions SET slug=?,title=?,summary=?,body=?,is_active=?,sort_order=? WHERE id=?')->execute($values);
            } else {
                Database::connection()->prepare('INSERT INTO instructions (slug,title,summary,body,is_active,sort_order) VALUES (?,?,?,?,?,?)')->execute($values);
                $id = (int) Database::connection()->lastInsertId();
            }
        } catch (Throwable $exception) {
            Web::flash('error', 'Не удалось сохранить инструкцию: ' . $exception->getMessage());
            Web::redirect('/admin/instructions');
        }
        $this->audit((int) $admin['id'], 'instruction.save', 'instruction', (string) $id);
        Web::flash('success', 'Инструкция сохранена.');
        Web::redirect('/admin/instructions');
    }

    public function users(): void
    {
        $admin = Auth::requireAdmin();
        $pdo = Database::connection();
        $q = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 190);
        $status = (string) ($_GET['status'] ?? 'all');
        $tag = mb_substr(trim((string) ($_GET['tag'] ?? '')), 0, 120);
        $filterPlanId = max(0, (int) ($_GET['plan_id'] ?? 0));
        $where = [];
        $params = [];
        if ($q !== '') {
            $like = '%' . $q . '%';
            $where[] = '(CAST(u.telegram_id AS CHAR) LIKE ? OR u.username LIKE ? OR u.email LIKE ? OR u.receipt_email LIKE ? OR u.first_name LIKE ? OR u.last_name LIKE ? OR u.tag LIKE ?)';
            array_push($params, $like, $like, $like, $like, $like, $like, $like);
        }
        if ($tag !== '') {
            $where[] = 'u.tag=?';
            $params[] = $tag;
        }
        $now = Database::now();
        if ($status === 'blocked') {
            $where[] = 'u.is_blocked=1';
        } elseif ($status === 'active') {
            $where[] = 'u.is_blocked=0 AND EXISTS (SELECT 1 FROM subscriptions sx WHERE sx.user_id=u.id AND sx.status="active" AND sx.expires_at>?)';
            $params[] = $now;
        } elseif ($status === 'expired') {
            $where[] = 'EXISTS (SELECT 1 FROM subscriptions se WHERE se.user_id=u.id) AND NOT EXISTS (SELECT 1 FROM subscriptions sa WHERE sa.user_id=u.id AND sa.status="active" AND sa.expires_at>?)';
            $params[] = $now;
        } elseif ($status === 'without') {
            $where[] = 'NOT EXISTS (SELECT 1 FROM subscriptions sn WHERE sn.user_id=u.id)';
        }
        if ($filterPlanId > 0) {
            $where[] = 'EXISTS (
                SELECT 1 FROM subscriptions sp WHERE sp.user_id=u.id AND sp.plan_id=?
                AND sp.id=(
                    SELECT spx.id FROM subscriptions spx WHERE spx.user_id=u.id
                    ORDER BY CASE WHEN spx.status="active" AND spx.expires_at>? THEN 0 ELSE 1 END,spx.expires_at DESC,spx.id DESC LIMIT 1
                )
            )';
            $params[] = $filterPlanId;
            $params[] = $now;
        }
        $quotedNow = $pdo->quote($now);
        $sql = 'SELECT u.*,
                       (SELECT COUNT(*) FROM subscriptions sc WHERE sc.user_id=u.id) subscription_count,
                       (SELECT COUNT(*) FROM subscriptions sa WHERE sa.user_id=u.id AND sa.status="active" AND sa.expires_at>' . $quotedNow . ') active_count,
                       (SELECT sl.expires_at FROM subscriptions sl WHERE sl.user_id=u.id ORDER BY CASE WHEN sl.status="active" AND sl.expires_at>' . $quotedNow . ' THEN 0 ELSE 1 END,sl.expires_at DESC,sl.id DESC LIMIT 1) latest_expires_at,
                       (SELECT sl.device_limit FROM subscriptions sl WHERE sl.user_id=u.id ORDER BY CASE WHEN sl.status="active" AND sl.expires_at>' . $quotedNow . ' THEN 0 ELSE 1 END,sl.expires_at DESC,sl.id DESC LIMIT 1) latest_device_limit,
                       (SELECT sl.traffic_gb FROM subscriptions sl WHERE sl.user_id=u.id ORDER BY CASE WHEN sl.status="active" AND sl.expires_at>' . $quotedNow . ' THEN 0 ELSE 1 END,sl.expires_at DESC,sl.id DESC LIMIT 1) latest_traffic_gb,
                       (SELECT pp.name FROM subscriptions sl JOIN plans pp ON pp.id=sl.plan_id WHERE sl.user_id=u.id ORDER BY CASE WHEN sl.status="active" AND sl.expires_at>' . $quotedNow . ' THEN 0 ELSE 1 END,sl.expires_at DESC,sl.id DESC LIMIT 1) latest_plan_name
                FROM users u'
            . ($where !== [] ? ' WHERE ' . implode(' AND ', $where) : '')
            . ' ORDER BY u.id DESC LIMIT 500';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $tags = $pdo->query('SELECT DISTINCT tag FROM users WHERE tag IS NOT NULL AND tag!="" ORDER BY tag')->fetchAll(PDO::FETCH_COLUMN);
        $plans = $pdo->query(
            'SELECT p.id,p.name,p.device_limit,p.traffic_gb,COUNT(n.id) target_count
             FROM plans p
             LEFT JOIN plan_targets pt ON pt.plan_id=p.id
             LEFT JOIN vpn_nodes n ON n.id=pt.node_id AND n.is_active=1
             WHERE p.is_active=1 GROUP BY p.id ORDER BY p.sort_order,p.id'
        )->fetchAll(PDO::FETCH_ASSOC);
        $filterPlans = $pdo->query('SELECT id,name,is_active FROM plans ORDER BY sort_order,id')->fetchAll(PDO::FETCH_ASSOC);
        $selectedUser = null;
        $selectedId = max(0, (int) ($_GET['selected'] ?? 0));
        if ($selectedId > 0) {
            $stmt = $pdo->prepare(
                'SELECT u.*,s.id subscription_id,s.status subscription_status,s.expires_at,s.device_limit,s.traffic_gb,s.subscription_token,
                        p.name plan_name,(SELECT o.provider_payload FROM orders o WHERE o.id=s.source_order_id) source_provider_payload
                 FROM users u
                 LEFT JOIN subscriptions s ON s.id=(SELECT sx.id FROM subscriptions sx WHERE sx.user_id=u.id ORDER BY sx.id DESC LIMIT 1)
                 LEFT JOIN plans p ON p.id=s.plan_id
                 WHERE u.id=? LIMIT 1'
            );
            $stmt->execute([$selectedId]);
            $selectedUser = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        View::render('admin/users', [
            'title' => 'Клиенты',
            'admin' => $admin,
            'users' => $rows,
            'tags' => $tags,
            'filters' => ['q' => $q, 'status' => $status, 'tag' => $tag, 'plan_id' => $filterPlanId],
            'plans' => $plans,
            'filterPlans' => $filterPlans,
            'selectedUser' => $selectedUser,
        ], 'layouts/admin');
    }

    public function bulkUsers(): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        $ids = $_POST['user_ids'] ?? [];
        $ids = is_array($ids) ? array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0))) : [];
        $action = (string) ($_POST['action'] ?? '');
        $returnTo = trim((string) ($_POST['return_to'] ?? '/admin/users'));
        if (preg_match('#^/admin/users(?:\?[^\r\n]*)?$#', $returnTo) !== 1) {
            $returnTo = '/admin/users';
        }
        if ($ids === [] || !in_array($action, ['block', 'unblock', 'device_limit', 'change_plan', 'extend'], true)) {
            Web::flash('error', 'Выберите клиентов и действие.');
            Web::redirect($returnTo);
        }
        $pdo = Database::connection();
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        if (in_array($action, ['block', 'unblock'], true)) {
            $pdo->prepare('UPDATE users SET is_blocked=?,updated_at=? WHERE id IN (' . $placeholders . ')')
                ->execute(array_merge([$action === 'block' ? 1 : 0, Database::now()], $ids));
            $this->audit((int) $admin['id'], 'users.' . $action, 'user', implode(',', $ids));
            Web::flash('success', ($action === 'block' ? 'Заблокировано' : 'Разблокировано') . ' клиентов: ' . count($ids) . '.');
            Web::redirect($returnTo);
        }

        $deviceLimit = (int) ($_POST['device_limit'] ?? 0);
        $planId = (int) ($_POST['plan_id'] ?? 0);
        $days = (int) ($_POST['days'] ?? 0);
        if ($action === 'device_limit' && ($deviceLimit < 1 || $deviceLimit > 100)) {
            Web::flash('error', 'Лимит устройств должен быть от 1 до 100.');
            Web::redirect($returnTo);
        }
        if ($action === 'extend' && ($days < 1 || $days > 3650)) {
            Web::flash('error', 'Срок продления должен быть от 1 до 3650 дней.');
            Web::redirect($returnTo);
        }
        if ($action === 'change_plan') {
            $plan = $pdo->prepare(
                'SELECT p.id,COUNT(n.id) target_count FROM plans p
                 LEFT JOIN plan_targets pt ON pt.plan_id=p.id
                 LEFT JOIN vpn_nodes n ON n.id=pt.node_id AND n.is_active=1
                 WHERE p.id=? AND p.is_active=1 GROUP BY p.id'
            );
            $plan->execute([$planId]);
            $selectedPlan = $plan->fetch(PDO::FETCH_ASSOC);
            if (!$selectedPlan || (int) $selectedPlan['target_count'] < 1) {
                Web::flash('error', 'Выберите активный тариф с настроенными узлами.');
                Web::redirect($returnTo);
            }
        }

        $now = Database::now();
        $subscriptions = $pdo->prepare(
            'SELECT s.id,s.user_id,s.expires_at,s.status
             FROM subscriptions s WHERE s.user_id IN (' . $placeholders . ')
             ORDER BY s.user_id,
                      CASE WHEN s.status="active" AND s.expires_at>? THEN 0 ELSE 1 END,
                      s.expires_at DESC,s.id DESC'
        );
        $subscriptions->execute(array_merge($ids, [$now]));
        $primary = [];
        foreach ($subscriptions->fetchAll(PDO::FETCH_ASSOC) as $subscription) {
            $userId = (int) $subscription['user_id'];
            if (!isset($primary[$userId])) {
                $primary[$userId] = $subscription;
            }
        }
        if ($primary === []) {
            Web::flash('error', 'У выбранных клиентов нет подписок.');
            Web::redirect($returnTo);
        }

        $batchId = Id::uuid();
        Database::transaction(static function (PDO $transaction) use ($primary, $action, $deviceLimit, $planId, $days, $batchId, $admin): void {
            $insert = $transaction->prepare('INSERT INTO jobs (type,payload,dedupe_key,correlation_id,available_at) VALUES ("admin_subscription_action",?,?,?,?)');
            foreach ($primary as $subscription) {
                $jobAction = $action;
                $payload = [
                    'subscription_id' => (int) $subscription['id'],
                    'admin_id' => (int) $admin['id'],
                    'batch_id' => $batchId,
                ];
                if ($action === 'device_limit') {
                    $payload['device_limit'] = $deviceLimit;
                } elseif ($action === 'change_plan') {
                    $payload['plan_id'] = $planId;
                } else {
                    $currentExpiry = new \DateTimeImmutable((string) $subscription['expires_at']);
                    $currentTime = new \DateTimeImmutable('now');
                    $base = $currentExpiry > $currentTime ? $currentExpiry : $currentTime;
                    $payload['expires_at'] = $base->modify('+' . $days . ' days')->format('Y-m-d\\TH:i');
                    $jobAction = 'set_expiration';
                }
                $payload['action'] = $jobAction;
                $insert->execute([
                    json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                    'admin-bulk:' . $batchId . ':' . (int) $subscription['id'],
                    CorrelationContext::ensure(),
                    Database::now(),
                ]);
            }
        });
        $queued = count($primary);
        $skipped = max(0, count($ids) - $queued);
        $this->audit((int) $admin['id'], 'users.bulk_' . $action, 'subscription_batch', $batchId);
        Web::flash(
            'success',
            'Массовое действие поставлено в очередь для ' . $queued . ' подписок.'
            . ($skipped > 0 ? ' Без подписки: ' . $skipped . '.' : '')
            . ' Выполнение идёт через cron; состояние ошибок доступно в разделе «Задания».'
        );
        Web::redirect($returnTo);
    }

    public function toggleUserBlock(string $id): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        Database::transaction(static function (PDO $pdo) use ($id): void {
            $pdo->prepare('UPDATE users SET is_blocked=CASE WHEN is_blocked=1 THEN 0 ELSE 1 END,auth_epoch=auth_epoch+1,updated_at=? WHERE id=?')
                ->execute([Database::now(), (int) $id]);
            $pdo->prepare('DELETE FROM login_tokens WHERE user_id=?')->execute([(int) $id]);
            $pdo->prepare('DELETE FROM telegram_link_tokens WHERE user_id=?')->execute([(int) $id]);
            $pdo->prepare('DELETE FROM email_verification_codes WHERE user_id=?')->execute([(int) $id]);
        });
        $this->audit((int) $admin['id'], 'user.block_toggle', 'user', $id);
        Web::redirect('/admin/users/' . $id);
    }

    public function userCreateForm(): void
    {
        $admin = Auth::requireAdmin();
        View::render('admin/user-new', ['title' => 'Новый пользователь', 'admin' => $admin], 'layouts/admin');
    }

    public function createUser(): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        $telegramRaw = trim((string) ($_POST['telegram_id'] ?? ''));
        $username = ltrim(trim((string) ($_POST['username'] ?? '')), '@');
        $firstName = mb_substr(trim((string) ($_POST['first_name'] ?? '')), 0, 120);
        $lastName = mb_substr(trim((string) ($_POST['last_name'] ?? '')), 0, 120);
        $email = mb_strtolower(trim((string) ($_POST['email'] ?? '')));
        $tag = mb_substr(trim((string) ($_POST['tag'] ?? '')), 0, 120);
        if (!preg_match('/^[1-9]\d{4,14}$/', $telegramRaw)) {
            Web::flash('error', 'Укажите корректный числовой Telegram ID.');
            Web::redirect('/admin/users/new');
        }
        if ($username !== '' && !preg_match('/^[A-Za-z0-9_]{3,64}$/', $username)) {
            Web::flash('error', 'Username может содержать только латинские буквы, цифры и знак подчеркивания.');
            Web::redirect('/admin/users/new');
        }
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            Web::flash('error', 'Укажите корректный email или оставьте поле пустым.');
            Web::redirect('/admin/users/new');
        }
        $telegramId = (int) $telegramRaw;
        $exists = Database::connection()->prepare('SELECT id FROM users WHERE telegram_id=?');
        $exists->execute([$telegramId]);
        if ($exists->fetchColumn()) {
            Web::flash('error', 'Пользователь с таким Telegram ID уже существует.');
            Web::redirect('/admin/users/new');
        }
        try {
            $stmt = Database::connection()->prepare(
                'INSERT INTO users (telegram_id,username,first_name,last_name,receipt_email,tag,language_code) VALUES (?,?,?,?,?,?,?)'
            );
            $stmt->execute([
                $telegramId,
                $username !== '' ? $username : null,
                $firstName !== '' ? $firstName : null,
                $lastName !== '' ? $lastName : null,
                $email !== '' ? $email : null,
                $tag !== '' ? $tag : null,
                'ru',
            ]);
        } catch (Throwable $exception) {
            Web::flash('error', 'Не удалось создать пользователя: ' . $exception->getMessage());
            Web::redirect('/admin/users/new');
        }
        $userId = (int) Database::connection()->lastInsertId();
        $createdStmt = Database::connection()->prepare('SELECT * FROM users WHERE id=?');
        $createdStmt->execute([$userId]);
        $createdUser = $createdStmt->fetch(PDO::FETCH_ASSOC);
        if ($createdUser) {
            $this->autoDemo->grantIfEnabled($createdUser);
        }
        $this->audit((int) $admin['id'], 'user.create', 'user', (string) $userId);
        Web::flash('success', 'Пользователь создан.');
        Web::redirect('/admin/users/' . $userId);
    }

    public function user(string $id): void
    {
        $admin = Auth::requireAdmin();
        $tab = (string) ($_GET['tab'] ?? 'overview');
        $tab = in_array($tab, ['overview', 'subscriptions', 'payments', 'devices', 'keys', 'referrals'], true) ? $tab : 'overview';
        $stmt = Database::connection()->prepare('SELECT * FROM users WHERE id=?');
        $stmt->execute([(int) $id]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Пользователь не найден');
        $stmt = Database::connection()->prepare(
            'SELECT s.*,p.name plan_name,(SELECT o.provider_payload FROM orders o WHERE o.id=s.source_order_id) source_provider_payload,COUNT(DISTINCT d.id) device_count,
                    COUNT(DISTINCT CASE WHEN a.status="active" THEN a.id END) active_access_count,
                    COUNT(DISTINCT CASE WHEN a.status="error" THEN a.id END) error_access_count
             FROM subscriptions s JOIN plans p ON p.id=s.plan_id
             LEFT JOIN device_registrations d ON d.subscription_id=s.id AND d.label NOT LIKE "ua:%"
             LEFT JOIN vpn_accesses a ON a.subscription_id=s.id
             WHERE s.user_id=? GROUP BY s.id ORDER BY s.id DESC'
        );
        $stmt->execute([$user['id']]);
        $subscriptions = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt = Database::connection()->prepare('SELECT o.*,p.name plan_name FROM orders o JOIN plans p ON p.id=o.plan_id WHERE o.user_id=? AND COALESCE(o.provider_payload,"") NOT LIKE "%legacy_import%" ORDER BY o.id DESC');
        $stmt->execute([$user['id']]);
        $orders = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt = Database::connection()->prepare('SELECT d.*,s.expires_at,p.name plan_name FROM device_registrations d JOIN subscriptions s ON s.id=d.subscription_id JOIN plans p ON p.id=s.plan_id WHERE s.user_id=? ORDER BY d.last_seen_at DESC');
        $stmt->execute([$user['id']]);
        $devices = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt = Database::connection()->prepare('SELECT a.*,n.name node_name,p.name plan_name FROM vpn_accesses a JOIN vpn_nodes n ON n.id=a.node_id JOIN subscriptions s ON s.id=a.subscription_id JOIN plans p ON p.id=s.plan_id WHERE s.user_id=? ORDER BY a.id DESC');
        $stmt->execute([$user['id']]);
        $accesses = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $connectionSummaries = [];
        if ($tab === 'devices') {
            foreach ($subscriptions as $subscription) {
                $connectionSummaries[(int) $subscription['id']] = $this->connectionActivity->summary((int) $subscription['id'], false);
            }
        }
        $keys = [];
        foreach ($subscriptions as $subscription) {
            $keys[(int) $subscription['id']] = [];
            foreach ($this->subscriptionsService->storedLinks((int) $subscription['id']) as $index => $key) {
                $keys[(int) $subscription['id']][] = [
                    'name' => SubscriptionLinkNamer::displayName($key, $index + 1),
                    'value' => $key,
                ];
            }
        }
        $stmt = Database::connection()->prepare('SELECT * FROM referral_profiles WHERE user_id=?');
        $stmt->execute([$user['id']]);
        $referralProfile = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        $referralTransactions = $tab === 'referrals'
            ? $this->referrals->balanceTransactions((int) $user['id'])
            : [];
        $stmt = Database::connection()->prepare(
            'SELECT c.*,
                    (SELECT COUNT(*) FROM referral_attributions a WHERE a.campaign_id=c.id) attracted_count,
                    (SELECT COUNT(DISTINCT o.id) FROM referral_attributions a JOIN orders o ON o.user_id=a.user_id AND o.status="paid" AND COALESCE(o.provider_payload,"") NOT LIKE "%legacy_import%" WHERE a.campaign_id=c.id) paid_count,
                    (SELECT COALESCE(SUM(CASE WHEN o.currency="RUB" THEN o.amount ELSE 0 END),0) FROM referral_attributions a JOIN orders o ON o.user_id=a.user_id AND o.status="paid" AND COALESCE(o.provider_payload,"") NOT LIKE "%legacy_import%" WHERE a.campaign_id=c.id) revenue_rub
             FROM referral_campaigns c WHERE c.owner_user_id=? ORDER BY c.created_at DESC'
        );
        $stmt->execute([$user['id']]);
        $campaigns = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $plans = Database::connection()->query(
            'SELECT p.*,COUNT(pt.id) target_count FROM plans p LEFT JOIN plan_targets pt ON pt.plan_id=p.id GROUP BY p.id ORDER BY p.is_active DESC,p.sort_order,p.id'
        )->fetchAll(PDO::FETCH_ASSOC);
        View::render('admin/user', [
            'title' => 'Клиент #' . $user['id'],
            'admin' => $admin,
            'user' => $user,
            'subscriptions' => $subscriptions,
            'orders' => $orders,
            'devices' => $devices,
            'accesses' => $accesses,
            'connectionSummaries' => $connectionSummaries,
            'keys' => $keys,
            'referralProfile' => $referralProfile,
            'referralTransactions' => $referralTransactions,
            'campaigns' => $campaigns,
            'plans' => $plans,
            'tab' => $tab,
        ], 'layouts/admin');
    }

    public function createUserSubscription(string $id): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        $nullableInt = static function (string $key): ?int {
            $value = trim((string) ($_POST[$key] ?? ''));
            return $value === '' ? null : (int) $value;
        };
        $showKeysRaw = (string) ($_POST['show_keys'] ?? 'inherit');
        $showKeys = $showKeysRaw === 'inherit' ? null : $showKeysRaw === '1';
        try {
            $subscription = $this->provisioning->createManualSubscription(
                (int) $id,
                (int) ($_POST['plan_id'] ?? 0),
                $nullableInt('duration_days'),
                $nullableInt('device_limit'),
                $nullableInt('traffic_gb'),
                $showKeys,
            );
            $this->audit((int) $admin['id'], 'subscription.manual_create', 'subscription', (string) $subscription['id']);
            Web::flash('success', 'Подписка создана в 3X-UI и уже активна.');
        } catch (Throwable $exception) {
            Web::flash('error', 'Не удалось создать подписку: ' . $exception->getMessage());
        }
        Web::redirect('/admin/users/' . (int) $id);
    }

    public function syncUserConnections(string $id): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        try {
            $result = $this->connectionActivity->syncActive((int) $id);
            $this->audit((int) $admin['id'], 'connections.sync', 'user', (string) (int) $id, $result);
            Web::flash('success', 'Статистика подключений обновлена: доступов ' . $result['accesses'] . ', превышений ' . $result['risks'] . '.');
        } catch (Throwable $exception) {
            Web::flash('error', 'Не удалось обновить статистику подключений: ' . $exception->getMessage());
        }
        Web::redirect('/admin/users/' . (int) $id . '?tab=devices');
    }

    public function createUserDemo(string $id): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        try {
            $subscription = $this->provisioning->createManualSubscription(
                (int) $id,
                (int) ($_POST['demo_plan_id'] ?? 0),
                max(1, min(30, (int) ($_POST['demo_duration_days'] ?? 1))),
                max(1, min(10, (int) ($_POST['demo_device_limit'] ?? 1))),
                max(0, min(1000, (int) ($_POST['demo_traffic_gb'] ?? 0))),
                false,
                'demo',
            );
            $this->audit((int) $admin['id'], 'subscription.demo_create', 'subscription', (string) $subscription['id']);
            Web::flash('success', 'Демо-доступ создан в 3X-UI и уже активен.');
        } catch (Throwable $exception) {
            Web::flash('error', 'Не удалось создать демо-доступ: ' . $exception->getMessage());
        }
        Web::redirect('/admin/users/' . (int) $id);
    }

    public function saveUserProfile(string $id): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        $email = mb_strtolower(trim((string) ($_POST['email'] ?? '')));
        $tag = mb_substr(trim((string) ($_POST['tag'] ?? '')), 0, 120);
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            Web::flash('error', 'Укажите корректный email.');
            Web::redirect('/admin/users/' . $id);
        }
        Database::connection()->prepare('UPDATE users SET receipt_email=?,tag=?,updated_at=? WHERE id=?')
            ->execute([$email !== '' ? $email : null, $tag !== '' ? $tag : null, Database::now(), (int) $id]);
        $this->audit((int) $admin['id'], 'user.profile', 'user', $id);
        Web::flash('success', 'Профиль клиента сохранён.');
        Web::redirect('/admin/users/' . $id);
    }

    public function saveUserReferral(string $id): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        $userId = (int) $id;
        try {
            $profile = $this->referrals->updateProfile(
                $userId,
                (float) ($_POST['commission_percent'] ?? Config::get('referrals.default_percent', 10)),
                isset($_POST['is_enabled'])
            );
            $this->audit((int) $admin['id'], 'referral_profile.update', 'user', (string) $userId, [
                'commission_percent' => $profile['commission_percent'],
                'is_enabled' => $profile['is_enabled'],
            ]);
            Web::flash('success', 'Индивидуальные условия партнёра сохранены.');
        } catch (Throwable $exception) {
            Web::flash('error', $exception->getMessage());
        }
        Web::redirect('/admin/users/' . $userId . '?tab=referrals');
    }

    public function adjustUserReferralBalance(string $id): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        $userId = (int) $id;
        try {
            $profile = $this->referrals->adjustBalance(
                $userId,
                (string) ($_POST['balance_mode'] ?? ''),
                (float) str_replace(',', '.', trim((string) ($_POST['balance_amount'] ?? '0'))),
                (string) ($_POST['balance_comment'] ?? '')
            );
            $delta = (float) $profile['adjustment_rub'];
            $this->audit((int) $admin['id'], 'referral_balance.adjust', 'user', (string) $userId, [
                'previous_balance_rub' => (float) $profile['previous_balance_rub'],
                'adjustment_rub' => $delta,
                'balance_rub' => (float) $profile['balance_rub'],
                'comment' => mb_substr(trim((string) ($_POST['balance_comment'] ?? '')), 0, 500),
            ], $userId);
            Web::clearOldInput();
            Web::flash(
                'success',
                'Баланс изменён на ' . ($delta > 0 ? '+' : '') . number_format($delta, 2, ',', ' ') .
                ' ₽. Новый баланс: ' . number_format((float) $profile['balance_rub'], 2, ',', ' ') . ' ₽.'
            );
        } catch (Throwable $exception) {
            Web::flash('error', $exception->getMessage());
        }
        Web::redirect('/admin/users/' . $userId . '?tab=referrals');
    }

    public function adjustSubscriptionDays(string $id): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        $days = (int) ($_POST['days'] ?? 0);
        try {
            $subscription = $this->subscriptionAdmin->adjustDays((int) $id, $days);
            Web::flash('success', 'Срок изменён. Новая дата: ' . $subscription['expires_at'] . '.');
        } catch (Throwable $exception) {
            Web::flash('error', $exception->getMessage());
        }
        $this->audit((int) $admin['id'], 'subscription.adjust_days', 'subscription', $id);
        Web::redirect('/admin/users/' . (int) ($_POST['user_id'] ?? 0) . '?tab=subscriptions');
    }

    public function setSubscriptionExpiration(string $id): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        $userId = (int) ($_POST['user_id'] ?? 0);
        try {
            $subscription = $this->subscriptionAdmin->setExpiration((int) $id, (string) ($_POST['expires_at'] ?? ''));
            $this->audit((int) $admin['id'], 'subscription.expiration', 'subscription', $id);
            Web::flash('success', 'Срок подписки #' . (int) $id . ' сохранён: ' . $subscription['expires_at'] . '.');
        } catch (Throwable $exception) {
            Web::flash('error', 'Не удалось изменить срок подписки: ' . $exception->getMessage());
        }
        Web::redirect('/admin/users/' . $userId . '?tab=subscriptions');
    }

    public function updateSubscriptionLimits(string $id): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        try {
            $this->subscriptionAdmin->updateLimits((int) $id, (int) ($_POST['device_limit'] ?? 1), (int) ($_POST['traffic_gb'] ?? 0));
            Web::flash('success', 'Лимиты подписки обновлены на узлах.');
        } catch (Throwable $exception) {
            Web::flash('error', $exception->getMessage());
        }
        $this->audit((int) $admin['id'], 'subscription.limits', 'subscription', $id);
        Web::redirect('/admin/users/' . (int) ($_POST['user_id'] ?? 0) . '?tab=subscriptions');
    }

    public function deleteSubscription(string $id): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        $userId = (int) ($_POST['user_id'] ?? 0);
        try {
            $userId = $this->subscriptionAdmin->deleteSubscription((int) $id);
            $this->audit((int) $admin['id'], 'subscription.delete', 'subscription', $id);
            Web::flash('success', 'Подписка удалена. Клиенты и ключи отозваны в 3X-UI.');
        } catch (Throwable $exception) {
            Web::flash('error', 'Не удалось удалить подписку: ' . $exception->getMessage());
        }
        Web::redirect($userId > 0 ? '/admin/users/' . $userId . '?tab=subscriptions' : '/admin/users');
    }

    public function deleteUser(string $id): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        try {
            $this->subscriptionAdmin->deleteUser((int) $id);
            $this->audit((int) $admin['id'], 'user.delete', 'user', $id);
            Web::flash('success', 'Клиент и связанные с ним данные удалены. Доступы отозваны в 3X-UI.');
            Web::redirect('/admin/users');
        } catch (Throwable $exception) {
            Web::flash('error', 'Не удалось удалить клиента: ' . $exception->getMessage());
            Web::redirect('/admin/users/' . (int) $id);
        }
    }

    public function saveUserTag(string $id): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        $tag = mb_substr(trim((string) ($_POST['tag'] ?? '')), 0, 120);
        $stmt = Database::connection()->prepare('UPDATE users SET tag=?,updated_at=? WHERE id=?');
        $stmt->execute([$tag !== '' ? $tag : null, Database::now(), (int) $id]);
        if ($stmt->rowCount() < 1) {
            $exists = Database::connection()->prepare('SELECT id FROM users WHERE id=?');
            $exists->execute([(int) $id]);
            if (!$exists->fetchColumn()) {
                throw new RuntimeException('Пользователь не найден');
            }
        }
        $this->audit((int) $admin['id'], 'user.tag', 'user', $id);
        Web::flash('success', 'Тег пользователя сохранен.');
        Web::redirect(($_POST['return_to'] ?? '') === '/admin/users' ? '/admin/users' : '/admin/users/' . $id);
    }

    public function resetSubscriptionDevices(string $id): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        $stmt = Database::connection()->prepare('SELECT user_id FROM subscriptions WHERE id=?');
        $stmt->execute([(int) $id]);
        $userId = (int) ($stmt->fetchColumn() ?: 0);
        if ($userId < 1) {
            throw new RuntimeException('Подписка не найдена');
        }
        Database::connection()->prepare('DELETE FROM device_registrations WHERE subscription_id=?')->execute([(int) $id]);
        $this->audit((int) $admin['id'], 'subscription.devices_reset', 'subscription', $id);
        Web::flash('success', 'Список устройств подписки очищен.');
        Web::redirect('/admin/users/' . $userId . '?tab=devices');
    }

    public function rotateSubscription(string $id): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        $stmt = Database::connection()->prepare('SELECT user_id FROM subscriptions WHERE id=?');
        $stmt->execute([(int) $id]);
        $userId = (int) ($stmt->fetchColumn() ?: 0);
        if ($userId < 1) {
            throw new RuntimeException('Подписка не найдена');
        }
        try {
            $this->subscriptionAdmin->rotateAccess((int) $id);
            Web::flash('success', 'Старая ссылка и ключи отозваны. Новая подписка уже выпущена.');
            $this->audit((int) $admin['id'], 'subscription.rotate', 'subscription', $id);
        } catch (Throwable $exception) {
            Web::flash('error', 'Не удалось перевыпустить подписку: ' . $exception->getMessage());
        }
        Web::redirect('/admin/users/' . $userId . '?tab=subscriptions');
    }

    public function checkSubscription(string $id): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        $stmt = Database::connection()->prepare('SELECT user_id FROM subscriptions WHERE id=?');
        $stmt->execute([(int) $id]);
        $userId = (int) ($stmt->fetchColumn() ?: 0);
        try {
            $result = $this->subscriptionsService->diagnose((int) $id);
            $schemes = [];
            foreach ($result['schemes'] as $scheme => $count) {
                $schemes[] = strtoupper((string) $scheme) . ': ' . (int) $count;
            }
            $nodes = [];
            foreach (array_slice($result['accesses'], 0, 6) as $access) {
                $source = $access['http_status'] !== null ? 'HTTP ' . (int) $access['http_status'] : 'резерв';
                $nodes[] = $access['node_name'] . ' — ' . $source . ', ключей ' . (int) $access['effective_links'];
            }
            Web::flash(
                'success',
                'Sub-ссылка исправна: публичный адрес HTTP ' . (int) $result['public_http_status'] . ', ' . (int) $result['link_count'] . ' ключей (' . implode(', ', $schemes) . '), Base64 ' . (int) $result['payload_bytes'] . ' байт. Узлы: ' . implode('; ', $nodes) . '.'
            );
        } catch (Throwable $exception) {
            Web::flash('error', 'Sub-ссылка не прошла проверку: ' . $exception->getMessage());
        }
        $this->audit((int) $admin['id'], 'subscription.check', 'subscription', $id);
        Web::redirect($userId > 0 ? '/admin/users/' . $userId . '?tab=subscriptions' : '/admin/users');
    }

    public function orders(): void
    {
        $admin = Auth::requireAdmin();
        $rows = Database::connection()->query(
            'SELECT o.*,p.name plan_name,u.telegram_id,u.username FROM orders o JOIN plans p ON p.id=o.plan_id JOIN users u ON u.id=o.user_id WHERE COALESCE(o.provider_payload,"") NOT LIKE "%legacy_import%" ORDER BY o.id DESC LIMIT 500'
        )->fetchAll(PDO::FETCH_ASSOC);
        $renewals = Database::connection()->query(
            'SELECT r.*,p.name plan_name,u.telegram_id,u.username FROM subscription_renewal_orders r
             JOIN plans p ON p.id=r.plan_id JOIN users u ON u.id=r.user_id ORDER BY r.created_at DESC LIMIT 500'
        )->fetchAll(PDO::FETCH_ASSOC);
        View::render('admin/orders', ['title' => 'Платежи', 'admin' => $admin, 'orders' => $rows, 'renewals' => $renewals], 'layouts/admin');
    }

    public function finance(): void
    {
        $admin = $this->requireFinance();
        $filterError = null;
        try {
            $register = $this->financialRegister->paginate($_GET);
        } catch (\InvalidArgumentException $exception) {
            http_response_code(400);
            $filterError = $exception->getMessage();
            $register = $this->financialRegister->paginate([]);
        }
        View::render('admin/finance', [
            'title' => 'Финансовый реестр',
            'admin' => $admin,
            'register' => $register,
            'filterOptions' => $this->financialRegister->filterOptions(),
            'filterError' => $filterError,
        ], 'layouts/admin');
    }

    public function productFunnel(): void
    {
        $admin = Auth::requireAdmin();
        $period = (int) ($_GET['period'] ?? 30);
        View::render('admin/product-funnel', [
            'title' => 'Активация клиентов',
            'admin' => $admin,
            'funnel' => $this->productFunnelService->summary($period),
            'followUps' => $this->activationFollowUps->openQueue(),
            'activationConfig' => (array) Config::get('activation', []),
        ], 'layouts/admin');
    }

    public function suppressActivationFollowUp(string $id): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        try {
            $days = max(1, (int) Config::get('activation.suppression_days', 30));
            $this->activationFollowUps->suppress($id, (int) $admin['id'], $days);
            $this->audit((int) $admin['id'], 'activation_followup.suppress', 'activation_followup', $id, ['days' => $days]);
            Web::flash('success', 'Operational follow-up подавлен для клиента на ' . $days . ' дней.');
        } catch (Throwable $exception) {
            Web::flash('error', $exception->getMessage());
        }
        Web::redirect('/admin/product-funnel#follow-ups');
    }

    public function financeExport(): void
    {
        $admin = $this->requireFinance();
        try {
            $filters = $this->financialRegister->normalizeFilters($_GET);
        } catch (\InvalidArgumentException $exception) {
            http_response_code(400);
            exit($exception->getMessage());
        }

        $filename = 'finance-register-' . date('Ymd-His') . '.csv';
        Web::noStore();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'HEAD') {
            return;
        }

        $stream = fopen('php://temp/maxmemory:5242880', 'w+b');
        if (!is_resource($stream)) {
            throw new RuntimeException('Не удалось подготовить CSV export.');
        }
        try {
            $rowCount = $this->financeCsv->write(
                $stream,
                $this->financialRegister->exportRows($filters, FinancialRegisterService::MAX_EXPORT_ROWS + 1),
            );
            if ($rowCount > FinancialRegisterService::MAX_EXPORT_ROWS) {
                throw new \LengthException('Выгрузка превышает 50000 строк. Уточните фильтры.');
            }
            rewind($stream);
            $hash = hash_init('sha256');
            while (!feof($stream)) {
                $chunk = fread($stream, 1048576);
                if ($chunk === false) {
                    throw new RuntimeException('Не удалось проверить CSV export.');
                }
                hash_update($hash, $chunk);
            }
            $sha256 = hash_final($hash);
            $size = ftell($stream);
            if ($size === false) {
                throw new RuntimeException('Не удалось определить размер CSV export.');
            }
            rewind($stream);

            $this->audit((int) $admin['id'], 'finance.export', 'finance_export', substr($sha256, 0, 16), [
                'format' => 'csv',
                'rows' => $rowCount,
                'bytes' => $size,
                'sha256' => $sha256,
                'date_from' => $filters['date_from'],
                'date_to' => $filters['date_to'],
                'provider' => $filters['provider'],
                'type' => $filters['type'],
                'status' => $filters['status'],
                'currency' => $filters['currency'],
                'user_filter_present' => $filters['user'] !== '',
                'external_filter_present' => $filters['external_id'] !== '',
            ]);
            header('Content-Length: ' . (string) $size);
            fpassthru($stream);
        } catch (\LengthException $exception) {
            http_response_code(422);
            echo $exception->getMessage();
        } finally {
            fclose($stream);
        }
    }

    public function jobs(): void
    {
        $admin = Auth::requireAdmin();
        $rows = Database::connection()->query('SELECT * FROM jobs ORDER BY id DESC LIMIT 300')->fetchAll(PDO::FETCH_ASSOC);
        View::render('admin/jobs', ['title' => 'Очередь заданий', 'admin' => $admin, 'jobs' => $rows], 'layouts/admin');
    }

    public function retryJob(string $id): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        Database::connection()->prepare('UPDATE jobs SET status="pending",attempts=0,available_at=?,locked_at=NULL,last_error=NULL WHERE id=? AND status="failed"')->execute([Database::now(), (int) $id]);
        $this->audit((int) $admin['id'], 'job.retry', 'job', $id);
        Web::redirect('/admin/jobs');
    }

    public function broadcasts(): void
    {
        $admin = Auth::requireAdmin();
        $rows = Database::connection()->query('SELECT * FROM broadcasts ORDER BY id DESC LIMIT 200')->fetchAll(PDO::FETCH_ASSOC);
        $promoCodes = Database::connection()->query(
            'SELECT c.code,c.duration_days,c.used_count,c.max_uses,p.name plan_name
             FROM promo_codes c JOIN plans p ON p.id=c.plan_id
             WHERE c.is_active=1 AND c.used_count<c.max_uses AND (c.expires_at IS NULL OR c.expires_at>CURRENT_TIMESTAMP)
             ORDER BY c.created_at DESC,c.code'
        )->fetchAll(PDO::FETCH_ASSOC);
        View::render('admin/broadcasts', [
            'title' => 'Рассылки новостей',
            'admin' => $admin,
            'broadcasts' => $rows,
            'promoCodes' => $promoCodes,
        ], 'layouts/admin');
    }

    public function createBroadcast(): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        try {
            $publishToChannel = isset($_POST['publish_to_channel']);
            $channelChatId = trim((string) ($_POST['channel_chat_id'] ?? ''));
            if ($publishToChannel && $channelChatId === '') {
                throw new RuntimeException('Укажите @username или ID Telegram‑канала.');
            }
            $buttons = [];
            $linkTexts = is_array($_POST['link_button_text'] ?? null) ? $_POST['link_button_text'] : [];
            $linkUrls = is_array($_POST['link_button_url'] ?? null) ? $_POST['link_button_url'] : [];
            $linkCount = min(8, max(count($linkTexts), count($linkUrls)));
            for ($index = 0; $index < $linkCount; $index++) {
                $text = trim((string) ($linkTexts[$index] ?? ''));
                $url = trim((string) ($linkUrls[$index] ?? ''));
                if ($text === '' && $url === '') {
                    continue;
                }
                if ($text === '' || $url === '') {
                    throw new RuntimeException('Заполните и текст, и адрес каждой кнопки‑ссылки.');
                }
                $buttons[] = ['type' => 'url', 'text' => $text, 'url' => $url];
            }
            if (isset($_POST['promo_button_enabled'])) {
                $buttons[] = [
                    'type' => 'promo',
                    'text' => trim((string) ($_POST['promo_button_text'] ?? '')) ?: 'Активировать промокод',
                    'code' => trim((string) ($_POST['promo_code'] ?? '')),
                ];
            }
            if (isset($_POST['renew_button_enabled'])) {
                $buttons[] = [
                    'type' => 'renew',
                    'text' => trim((string) ($_POST['renew_button_text'] ?? '')) ?: 'Продлить подписку',
                ];
            }
            $repeatEnabled = isset($_POST['repeat_enabled']);
            $audience = $repeatEnabled
                ? (string) ($_POST['repeat_audience'] ?? 'all')
                : (string) ($_POST['audience'] ?? 'all');
            $id = $this->broadcastsService->createAndQueue(
                (int) $admin['id'],
                (string) ($_POST['title'] ?? ''),
                (string) ($_POST['message'] ?? ''),
                $audience,
                isset($_FILES['media']) && is_array($_FILES['media']) ? $_FILES['media'] : null,
                $publishToChannel ? $channelChatId : '',
                $buttons,
                $repeatEnabled ? (int) ($_POST['repeat_every'] ?? 1) : 0,
                (string) ($_POST['repeat_unit'] ?? 'days'),
                $repeatEnabled ? (string) ($_POST['repeat_until'] ?? '') : '',
            );
            $this->audit((int) $admin['id'], 'broadcast.queue', 'broadcast', (string) $id);
            Web::flash('success', $repeatEnabled
                ? 'Повторяющееся сообщение сохранено: первая рассылка запущена, следующие пойдут только клиентам.'
                : 'Новость сохранена, рассылка запущена.');
        } catch (Throwable $exception) {
            Web::flash('error', $exception->getMessage());
        }
        Web::redirect('/admin/broadcasts');
    }

    public function promotions(): void
    {
        $admin = Auth::requireAdmin();
        $campaigns = Database::connection()->query(
            'SELECT c.*,u.telegram_id,u.username,u.first_name,
                    (SELECT COUNT(*) FROM referral_attributions a WHERE a.campaign_id=c.id) attracted_count,
                    (SELECT COUNT(DISTINCT o.id) FROM referral_attributions a JOIN orders o ON o.user_id=a.user_id AND o.status="paid" AND COALESCE(o.provider_payload,"") NOT LIKE "%legacy_import%" WHERE a.campaign_id=c.id) paid_count,
                    (SELECT COALESCE(SUM(CASE WHEN o.currency="RUB" THEN o.amount ELSE 0 END),0) FROM referral_attributions a JOIN orders o ON o.user_id=a.user_id AND o.status="paid" AND COALESCE(o.provider_payload,"") NOT LIKE "%legacy_import%" WHERE a.campaign_id=c.id) revenue_rub
             FROM referral_campaigns c JOIN users u ON u.id=c.owner_user_id ORDER BY c.created_at DESC'
        )->fetchAll(PDO::FETCH_ASSOC);
        $summary = ['campaigns' => 0, 'attracted' => 0, 'paid' => 0, 'revenue' => 0.0];
        foreach ($campaigns as $campaign) {
            $summary['campaigns'] += (int) $campaign['is_active'];
            $summary['attracted'] += (int) $campaign['attracted_count'];
            $summary['paid'] += (int) $campaign['paid_count'];
            $summary['revenue'] += (float) $campaign['revenue_rub'];
        }
        $stored = $this->settingsService->all();
        $referralValues = [];
        foreach (['referrals.default_percent', 'referrals.enabled', 'referrals.minimum_order_rub', 'referrals.description', 'referrals.balance_payments_enabled', 'referrals.withdrawals_enabled', 'referrals.minimum_withdrawal_rub'] as $key) {
            $referralValues[$key] = $stored[$key] ?? Config::get($key, '');
        }
        View::render('admin/promotions', [
            'title' => 'Партнёрская программа',
            'admin' => $admin,
            'campaigns' => $campaigns,
            'summary' => $summary,
            'botUsername' => (string) Config::get('telegram.username'),
            'withdrawals' => $this->referrals->withdrawals(),
            'referralValues' => $referralValues,
        ], 'layouts/admin');
    }

    public function saveReferralSettings(): void
    {
        $admin = $this->requireOwner('Настройки партнёрской программы меняет только владелец.');
        Web::requireCsrf();
        $values = [
            'referrals.default_percent' => max(0, min(100, (float) ($_POST['referrals_default_percent'] ?? 10))),
            'referrals.enabled' => isset($_POST['referrals_enabled']),
            'referrals.minimum_order_rub' => max(0, (float) ($_POST['referrals_minimum_order_rub'] ?? 0)),
            'referrals.description' => mb_substr(trim((string) ($_POST['referrals_description'] ?? '')), 0, 5000),
            'referrals.balance_payments_enabled' => isset($_POST['referrals_balance_payments_enabled']),
            'referrals.withdrawals_enabled' => isset($_POST['referrals_withdrawals_enabled']),
            'referrals.minimum_withdrawal_rub' => max(1, (float) ($_POST['referrals_minimum_withdrawal_rub'] ?? 500)),
        ];
        $this->settingsService->saveMany($values);
        foreach ($values as $key => $value) {
            Config::set($key, $value);
        }
        $this->audit((int) $admin['id'], 'referrals.settings.save', 'system_settings');
        Web::flash('success', 'Настройки партнёрской программы сохранены.');
        Web::redirect('/admin/promotions#partner-settings');
    }

    public function createPromotion(): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        $telegramId = trim((string) ($_POST['telegram_id'] ?? ''));
        $name = trim((string) ($_POST['name'] ?? ''));
        if (preg_match('/^[1-9]\d{4,14}$/', $telegramId) !== 1 || $name === '') {
            Web::flash('error', 'Укажите Telegram ID существующего клиента и название кампании.');
            Web::redirect('/admin/promotions');
        }
        $stmt = Database::connection()->prepare('SELECT * FROM users WHERE telegram_id=?');
        $stmt->execute([(int) $telegramId]);
        $owner = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$owner) {
            Web::flash('error', 'Клиент с таким Telegram ID не найден. Сначала создайте его в разделе «Пользователи».');
            Web::redirect('/admin/promotions');
        }
        try {
            $campaign = $this->referrals->createCampaign($owner, $name);
            $this->audit((int) $admin['id'], 'referral_campaign.create', 'referral_campaign', (string) $campaign['id']);
            Web::flash('success', 'Кампания создана. Реферальная ссылка готова.');
        } catch (Throwable $exception) {
            Web::flash('error', 'Не удалось создать кампанию: ' . $exception->getMessage());
        }
        Web::redirect('/admin/promotions');
    }

    public function togglePromotion(string $id): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        Database::connection()->prepare('UPDATE referral_campaigns SET is_active=CASE WHEN is_active=1 THEN 0 ELSE 1 END,updated_at=? WHERE id=?')
            ->execute([Database::now(), $id]);
        $this->audit((int) $admin['id'], 'referral_campaign.toggle', 'referral_campaign', $id);
        Web::redirect('/admin/promotions');
    }

    public function processReferralWithdrawal(string $id, string $action): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        try {
            $withdrawal = $this->referrals->processWithdrawal(
                $id,
                $action,
                (int) $admin['id'],
                (string) ($_POST['comment'] ?? ''),
            );
            $stmt = Database::connection()->prepare('SELECT telegram_id FROM users WHERE id=?');
            $stmt->execute([(int) $withdrawal['user_id']]);
            $telegramId = (int) ($stmt->fetchColumn() ?: 0);
            $this->audit((int) $admin['id'], 'referral_withdrawal.' . $action, 'referral_withdrawal', $id);
            if ($telegramId > 0) {
                try {
                    $comment = trim((string) ($withdrawal['admin_comment'] ?? ''));
                    $text = $action === 'paid'
                        ? $this->botTexts->render('referral_withdrawal_paid', ['amount' => number_format((float) $withdrawal['amount_rub'], 2, ',', ' ')])
                        : $this->botTexts->render('referral_withdrawal_rejected', [
                            'amount' => number_format((float) $withdrawal['amount_rub'], 2, ',', ' '),
                            'comment' => $comment !== '' ? "\nКомментарий: " . htmlspecialchars($comment, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : '',
                        ]);
                    (new TelegramApi())->sendMessage($telegramId, $text);
                } catch (Throwable $notificationError) {
                    Logger::warning('Referral withdrawal notification failed', ['withdrawal_id' => $id, 'error' => $notificationError->getMessage()]);
                }
            }
            Web::flash('success', $action === 'paid' ? 'Заявка отмечена выплаченной.' : 'Заявка отклонена, сумма возвращена на баланс.');
        } catch (Throwable $exception) {
            Web::flash('error', $exception->getMessage());
        }
        Web::redirect('/admin/promotions#withdrawals');
    }

    public function promoCodes(): void
    {
        $admin = Auth::requireAdmin();
        $plans = Database::connection()->query(
            'SELECT p.*,COUNT(pt.id) target_count FROM plans p LEFT JOIN plan_targets pt ON pt.plan_id=p.id GROUP BY p.id ORDER BY p.is_active DESC,p.sort_order,p.id'
        )->fetchAll(PDO::FETCH_ASSOC);
        View::render('admin/promo-codes', [
            'title' => 'Промокоды',
            'admin' => $admin,
            'plans' => $plans,
            'promoCodes' => $this->promoCodes->all(),
        ], 'layouts/admin');
    }

    public function createPromoCodes(): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        try {
            $codes = $this->promoCodes->createBatch(
                (int) $admin['id'],
                (int) ($_POST['plan_id'] ?? 0),
                (int) ($_POST['duration_days'] ?? 30),
                (int) ($_POST['count'] ?? 1),
                (int) ($_POST['max_uses'] ?? 1),
                (string) ($_POST['expires_at'] ?? ''),
                (string) ($_POST['custom_code'] ?? ''),
            );
            $this->audit((int) $admin['id'], 'promo_codes.create', 'promo_code', implode(',', $codes));
            Web::flash('success', 'Создано промокодов: ' . count($codes) . '. ' . implode(', ', array_slice($codes, 0, 10)) . (count($codes) > 10 ? '…' : ''));
        } catch (Throwable $exception) {
            Web::flash('error', $exception->getMessage());
        }
        Web::redirect('/admin/promo-codes');
    }

    public function togglePromoCode(string $code): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        $this->promoCodes->toggle($code);
        $this->audit((int) $admin['id'], 'promo_code.toggle', 'promo_code', $code);
        Web::redirect('/admin/promo-codes');
    }

    public function deletePromoCode(string $code): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        try {
            $result = $this->promoCodes->delete($code);
            $this->audit((int) $admin['id'], 'promo_code.delete', 'promo_code', $code);
            Web::flash(
                'success',
                $result['archived']
                    ? 'Промокод удалён и отключён. История ' . $result['redemptions'] . ' активаций сохранена.'
                    : 'Промокод удалён.'
            );
        } catch (Throwable $exception) {
            Web::flash('error', $exception->getMessage());
        }
        Web::redirect('/admin/promo-codes');
    }

    public function updates(): void
    {
        $admin = Auth::requireAdmin();
        $releaseIdentity = ReleaseIdentity::current();
        $release = $releaseIdentity->summary();
        $history = Database::connection()->query(
            'SELECT id,version,previous_version,status,release_key_id,phase,recovery_state,error_message,manifest,created_at,installed_at
             FROM app_updates ORDER BY id DESC LIMIT 20'
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($history as &$item) {
            try {
                $manifest = json_decode((string) ($item['manifest'] ?? ''), true, 64, JSON_THROW_ON_ERROR);
                $item['schema_version'] = is_array($manifest) ? (string) ($manifest['schema_version'] ?? '—') : '—';
            } catch (Throwable) {
                $item['schema_version'] = '—';
            }
            unset($item['manifest']);
        }
        unset($item);
        View::render('admin/updates', [
            'title' => 'Обновление системы',
            'admin' => $admin,
            'version' => $releaseIdentity->appVersion(),
            'release' => $release,
            'history' => $history,
            'keyringConfigured' => is_file((string) Config::get('updates.keyring_path')),
        ], 'layouts/admin');
    }

    public function uploadUpdate(): void
    {
        $admin = Auth::requireAdmin();
        if ($admin['role'] !== 'owner') {
            http_response_code(403);
            exit('Только владелец может устанавливать обновления.');
        }
        Web::requireCsrf();
        $this->requireAdminStepUp();
        try {
            $id = $this->updatesService->installUpload((int) $admin['id'], $_FILES['update_zip'] ?? []);
            $this->audit((int) $admin['id'], 'update.install', 'app_update', (string) $id);
            Web::flash('success', 'Обновление установлено.');
        } catch (Throwable $exception) {
            Web::flash('error', $exception->getMessage());
        }
        Web::redirect('/admin/updates');
    }

    public function backups(): void
    {
        $admin = $this->requireOwner('Бекапы и перенос пользователей доступны только владельцу.');
        $stored = $this->settingsService->all();
        $values = [];
        foreach (array_keys(SettingsService::FIELDS) as $key) {
            if (str_starts_with($key, 'backups.')) {
                $values[$key] = $stored[$key] ?? Config::get($key, '');
            }
        }
        $imports = $this->legacyImports->imports();
        $previews = [];
        foreach ($imports as $index => $import) {
            if (in_array((string) $import['status'], ['analyzed', 'failed', 'paused', 'recheck_ready'], true) && !empty($import['database_path'])) {
                try {
                    $previews[(string) $import['id']] = $this->legacyImports->preview((string) $import['id']);
                } catch (Throwable $exception) {
                    $imports[$index]['error_message'] = $exception->getMessage();
                }
            }
        }
        View::render('admin/backups', [
            'title' => 'Бекапы и перенос',
            'admin' => $admin,
            'values' => $values,
            'records' => $this->backupsService->records(),
            'imports' => $imports,
            'previews' => $previews,
            'plans' => Database::connection()->query('SELECT id,name,is_active,device_limit,traffic_gb FROM plans ORDER BY is_active DESC,sort_order,id')->fetchAll(PDO::FETCH_ASSOC),
        ], 'layouts/admin');
    }

    public function saveBackupSettings(): void
    {
        $admin = $this->requireOwner('Настройки резервных копий доступны только владельцу.');
        Web::requireCsrf();
        $existing = $this->settingsService->all();
        $chatId = trim((string) ($_POST['telegram_chat_id'] ?? ''));
        if ($chatId !== '' && preg_match('/^-?\d{5,20}$/', $chatId) !== 1) {
            Web::flash('error', 'Укажите числовой ID Telegram-чата.');
            Web::redirect('/admin/backups');
        }
        $password = trim((string) ($_POST['encryption_password'] ?? ''));
        if ($password === '') {
            $password = (string) ($existing['backups.encryption_password'] ?? '');
        }
        if ($password !== '' && mb_strlen($password) < 12) {
            Web::flash('error', 'Пароль шифрования должен содержать не менее 12 символов.');
            Web::redirect('/admin/backups');
        }
        $values = [
            'backups.auto_enabled' => isset($_POST['auto_enabled']),
            'backups.interval_hours' => max(3, min(720, (int) ($_POST['interval_hours'] ?? 24))),
            'backups.telegram_chat_id' => $chatId,
            'backups.encryption_password' => $password,
            'backups.retention_days' => max(1, min(365, (int) ($_POST['retention_days'] ?? 14))),
        ];
        if ($values['backups.auto_enabled'] && ($chatId === '' || mb_strlen($password) < 12)) {
            Web::flash('error', 'Для автоматического бекапа заполните Telegram-чат и пароль шифрования.');
            Web::redirect('/admin/backups');
        }
        $this->settingsService->saveMany($values);
        foreach ($values as $key => $value) {
            Config::set($key, $value);
        }
        $this->audit((int) $admin['id'], 'backups.settings.save', 'system_settings');
        Web::flash('success', 'Настройки резервных копий сохранены.');
        Web::redirect('/admin/backups');
    }

    public function createFullBackup(): void
    {
        $admin = $this->requireOwner('Полный бекап может создавать только владелец.');
        Web::requireCsrf();
        try {
            $record = $this->backupsService->createFull((int) $admin['id']);
            if (($_POST['backup_action'] ?? '') === 'create_send') {
                $record = $this->backupsService->send((string) $record['id']);
                Web::flash('success', 'Полный зашифрованный бекап создан и отправлен в Telegram.');
            } else {
                Web::flash('success', 'Полный зашифрованный бекап создан.');
            }
            $this->audit((int) $admin['id'], 'backup.full.create', 'backup', (string) $record['id']);
        } catch (Throwable $exception) {
            Web::flash('error', $exception->getMessage());
        }
        Web::redirect('/admin/backups');
    }

    public function testBackupTelegram(): void
    {
        $admin = $this->requireOwner('Проверка Telegram доступна только владельцу.');
        Web::requireCsrf();
        try {
            $record = $this->backupsService->createSettings((int) $admin['id']);
            $record = $this->backupsService->send((string) $record['id']);
            $this->audit((int) $admin['id'], 'backup.telegram.test', 'backup', (string) $record['id']);
            Web::flash('success', 'Тестовый безопасный архив настроек отправлен в Telegram.');
        } catch (Throwable $exception) {
            Web::flash('error', $exception->getMessage());
        }
        Web::redirect('/admin/backups');
    }

    public function sendBackup(string $id): void
    {
        $admin = $this->requireOwner('Отправлять бекапы может только владелец.');
        Web::requireCsrf();
        try {
            $record = $this->backupsService->send($id);
            $this->audit((int) $admin['id'], 'backup.send', 'backup', (string) $record['id']);
            Web::flash('success', 'Архив отправлен в Telegram.');
        } catch (Throwable $exception) {
            Web::flash('error', $exception->getMessage());
        }
        Web::redirect('/admin/backups');
    }

    public function downloadBackup(string $id): void
    {
        $admin = $this->requireOwner('Скачивать бекапы может только владелец.');
        $record = $this->backupsService->record($id);
        $this->audit((int) $admin['id'], 'backup.download', 'backup', $id);
        $this->streamDownload($this->backupsService->downloadPath($id), (string) $record['filename']);
    }

    public function downloadSettingsBackup(): void
    {
        $admin = $this->requireOwner('Экспорт настроек доступен только владельцу.');
        Web::requireCsrf();
        $record = $this->backupsService->createSettings((int) $admin['id']);
        $this->audit((int) $admin['id'], 'backup.settings.download', 'backup', (string) $record['id']);
        $this->streamDownload($this->backupsService->downloadPath((string) $record['id']), (string) $record['filename']);
    }

    public function analyzeLegacyImports(): void
    {
        $admin = $this->requireOwner('Импорт пользователей доступен только владельцу.');
        Web::requireCsrf();
        try {
            $uploads = $this->normalizeUploads($_FILES['legacy_backups'] ?? []);
            if ($uploads === []) {
                throw new RuntimeException('Выберите хотя бы один ZIP-архив или файл SQLite.');
            }
            $analyzed = 0;
            foreach ($uploads as $upload) {
                $this->legacyImports->stageUpload((int) $admin['id'], $upload);
                $analyzed++;
            }
            $this->audit((int) $admin['id'], 'legacy_import.analyze', 'legacy_import', null, ['archives' => $analyzed]);
            Web::flash('success', 'Архивов проверено: ' . $analyzed . '. Выберите тарифы и подтвердите импорт.');
        } catch (Throwable $exception) {
            Web::flash('error', $exception->getMessage());
        }
        Web::redirect('/admin/backups#import-users');
    }

    public function runLegacyImport(string $id): void
    {
        $admin = $this->requireOwner('Импорт пользователей доступен только владельцу.');
        Web::requireCsrf();
        try {
            $defaultPlanId = (int) ($_POST['default_plan_id'] ?? 0);
            $userPlans = is_array($_POST['user_plan'] ?? null) ? (array) $_POST['user_plan'] : [];
            $result = $this->legacyImports->import($id, $defaultPlanId, $userPlans, isset($_POST['provision_accesses']));
            $paused = ($result['status'] ?? '') === 'paused';
            $this->audit((int) $admin['id'], $paused ? 'legacy_import.paused' : 'legacy_import.complete', 'legacy_import', $id, $result);
            Web::flash(
                $paused ? 'info' : 'success',
                ($paused
                    ? 'Пакет импорта сохранён; нажмите продолжить для следующего пакета'
                    : (($result['mode'] ?? '') === 'recheck' ? 'Повторная сверка завершена' : 'Импорт завершён'))
                . ': новых пользователей ' . (int) $result['new_users']
                . ', объединено ' . (int) $result['merged_users']
                . ', подписок создано ' . (int) $result['new_subscriptions']
                . ', восстановлено ' . (int) ($result['subscriptions_repaired'] ?? 0)
                . ', ожидают доступа ' . (int) ($result['subscriptions_waiting_access'] ?? 0)
                . ', баланс +' . number_format((float) $result['balance_imported_rub'], 2, ',', ' ') . ' ₽.'
            );
        } catch (Throwable $exception) {
            Web::flash('error', $exception->getMessage());
        }
        Web::redirect('/admin/backups#import-users');
    }

    public function recheckLegacyImport(string $id): void
    {
        $admin = $this->requireOwner('Повторная сверка импорта доступна только владельцу.');
        Web::requireCsrf();
        try {
            $record = $this->legacyImports->restageUpload((int) $admin['id'], $id, $_FILES['legacy_backup'] ?? []);
            $this->audit((int) $admin['id'], 'legacy_import.recheck.analyze', 'legacy_import', $id, [
                'source_hash' => (string) $record['source_hash'],
            ]);
            Web::flash('success', 'База повторно проверена. Проверьте тарифы и запустите восстановление подписок.');
        } catch (Throwable $exception) {
            Web::flash('error', $exception->getMessage());
        }
        Web::redirect('/admin/backups#import-users');
    }

    public function retrySubscription(string $id): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        try {
            $this->provisioning->retrySubscription((int) $id);
            Web::flash('success', 'Выдача доступа повторена.');
        } catch (Throwable $exception) {
            Web::flash('error', $exception->getMessage());
        }
        $this->audit((int) $admin['id'], 'subscription.retry', 'subscription', $id);
        $stmt = Database::connection()->prepare('SELECT user_id FROM subscriptions WHERE id=?');
        $stmt->execute([(int) $id]);
        $userId = (int) ($stmt->fetchColumn() ?: 0);
        Web::redirect($userId > 0 ? '/admin/users/' . $userId . '?tab=subscriptions' : '/admin/users');
    }

    public function settings(): void
    {
        $admin = Auth::requireAdmin();
        $stored = $this->settingsService->all();
        $values = [];
        foreach (array_keys(SettingsService::FIELDS) as $key) {
            $values[$key] = $stored[$key] ?? Config::get($key, '');
        }
        View::render('admin/settings', [
            'title' => 'Настройки',
            'admin' => $admin,
            'values' => $values,
            'cabinetUrl' => Config::get('app.cabinet_url'),
            'cronCommand' => '/www/server/php/82/bin/php ' . BASE_PATH . '/bin/cron.php',
        ], 'layouts/admin');
    }

    public function botSettings(): void
    {
        $admin = Auth::requireAdmin();
        $stored = $this->settingsService->all();
        $values = [];
        foreach (['telegram.token', 'telegram.username', 'telegram.webhook_secret', 'telegram.support_forum_id', 'telegram.detected_support_forum_id', 'telegram.detected_support_forum_title', 'telegram.detected_support_forum_status', 'telegram.detected_support_forum_at', 'telegram.gate_captcha_enabled', 'telegram.gate_subscription_enabled', 'telegram.gate_channels'] as $key) {
            $values[$key] = $stored[$key] ?? Config::get($key, '');
        }
        View::render('admin/bot-settings', [
            'title' => 'Настройки бота',
            'admin' => $admin,
            'values' => $values,
            'cabinetUrl' => Config::get('app.cabinet_url'),
        ], 'layouts/admin');
    }

    public function saveBotSettings(): void
    {
        $admin = $this->requireOwner('Настройки Telegram-бота меняет только владелец.');
        Web::requireCsrf();
        $existing = $this->settingsService->all();
        $webhookSecret = trim((string) ($existing['telegram.webhook_secret'] ?? '')) ?: Id::token(32);
        $values = [
            'telegram.username' => ltrim(trim((string) ($_POST['telegram_username'] ?? '')), '@'),
            'telegram.support_forum_id' => trim((string) ($_POST['telegram_support_forum_id'] ?? '')),
            'telegram.webhook_secret' => $webhookSecret,
            'telegram.gate_captcha_enabled' => isset($_POST['telegram_gate_captcha_enabled']),
            'telegram.gate_subscription_enabled' => isset($_POST['telegram_gate_subscription_enabled']),
            'telegram.gate_channels' => trim((string) ($_POST['telegram_gate_channels'] ?? '')),
        ];
        $token = trim((string) ($_POST['telegram_token'] ?? ''));
        $values['telegram.token'] = $token !== '' ? $token : (string) ($existing['telegram.token'] ?? Config::get('telegram.token', ''));
        if ($values['telegram.username'] !== '' && preg_match('/^[A-Za-z0-9_]{5,32}$/', (string) $values['telegram.username']) !== 1) {
            Web::flash('error', 'Проверьте username Telegram-бота.');
            Web::redirect('/admin/bot-settings');
        }
        if ($values['telegram.support_forum_id'] !== '' && preg_match('/^-100\d+$/', (string) $values['telegram.support_forum_id']) !== 1) {
            Web::flash('error', 'ID Telegram-форума должен иметь вид -100...');
            Web::redirect('/admin/bot-settings');
        }
        try {
            $values['telegram.gate_channels'] = BotAccessGate::normalizeChannels((string) $values['telegram.gate_channels']);
            if ($values['telegram.gate_subscription_enabled'] && $values['telegram.gate_channels'] === '') {
                throw new RuntimeException('Включена проверка подписки, но не указан ни один обязательный канал.');
            }
            $this->settingsService->saveMany($values);
            foreach ($values as $key => $value) {
                Config::set($key, $value);
            }
            if (($_POST['action'] ?? '') === 'save_webhook') {
                if ($values['telegram.token'] === '') {
                    throw new RuntimeException('Сначала укажите token Telegram-бота.');
                }
                (new TelegramApi((string) $values['telegram.token']))->setWebhook(
                    rtrim((string) Config::get('app.cabinet_url'), '/') . '/webhooks/telegram',
                    $webhookSecret,
                );
                Web::flash('success', 'Настройки бота сохранены, webhook подключён.');
            } else {
                Web::flash('success', 'Настройки бота сохранены.');
            }
            $this->audit((int) $admin['id'], 'bot.settings.save', 'system_settings');
        } catch (Throwable $exception) {
            Web::flash('error', $exception->getMessage());
        }
        Web::redirect('/admin/bot-settings');
    }

    public function profile(): void
    {
        $admin = Auth::requireAdmin();
        View::render('admin/profile', [
            'title' => 'Профиль',
            'admin' => $admin,
            'mfaEnabled' => $this->adminMfa->isEnabled((int) $admin['id']),
        ], 'layouts/admin');
    }

    public function saveProfile(): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        $currentPassword = (string) ($_POST['current_password'] ?? '');
        $newPassword = (string) ($_POST['new_password'] ?? '');
        try {
            if (mb_strlen($newPassword) < 12 || !hash_equals($newPassword, (string) ($_POST['new_password_confirmation'] ?? ''))) {
                throw new RuntimeException('Новый пароль должен содержать не менее 12 символов, а поля — совпадать.');
            }
            $this->authLimiter->consume(AuthRateLimiter::ADMIN_STEP_UP, (string) $admin['username'], Web::ip());
            $factor = $this->adminMfa->verifyStepUp($admin, $currentPassword, (string) ($_POST['mfa_code'] ?? ''));
            Database::connection()->prepare('UPDATE admins SET password_hash=?,auth_epoch=auth_epoch+1 WHERE id=?')
                ->execute([password_hash($newPassword, PASSWORD_DEFAULT), (int) $admin['id']]);
            $this->adminSessions->revokeAll((int) $admin['id'], 'password_changed');
            Auth::refreshAdminSession((int) $admin['id']);
            $this->authLimiter->clearIdentifier(AuthRateLimiter::ADMIN_STEP_UP, (string) $admin['username']);
            $this->audit((int) $admin['id'], 'admin.password.change', 'admin', (string) $admin['id'], ['factor' => $factor]);
            if ($factor === 'recovery') {
                $this->audit((int) $admin['id'], 'admin.2fa.recovery.used', 'admin', (string) $admin['id']);
            }
            Web::flash('success', 'Пароль администратора изменён.');
        } catch (RateLimitExceeded $exception) {
            $this->audit((int) $admin['id'], 'admin.password.change', 'admin', (string) $admin['id'], ['reason' => 'rate_limited'], null, 'denied');
            Web::tooManyRequests($exception->retryAfter());
        } catch (Throwable $exception) {
            $this->audit((int) $admin['id'], 'admin.password.change', 'admin', (string) $admin['id'], ['reason' => 'step_up_or_validation_failed'], null, 'denied');
            Web::flash('error', $exception->getMessage());
        }
        Web::redirect('/admin/profile');
    }

    public function security(): void
    {
        $admin = Auth::requireAdmin();
        Web::noStore();
        $recoveryCodes = [];
        if (isset($_SESSION['_admin_recovery_codes_once']) && is_array($_SESSION['_admin_recovery_codes_once'])) {
            $recoveryCodes = array_values(array_map('strval', $_SESSION['_admin_recovery_codes_once']));
            unset($_SESSION['_admin_recovery_codes_once']);
        }
        View::render('admin/security', [
            'title' => 'Безопасность',
            'admin' => $admin,
            'sessions' => $this->adminSessions->listForAdmin((int) $admin['id'], Auth::currentAdminSessionId()),
            'mfaEnabled' => $this->adminMfa->isEnabled((int) $admin['id']),
            'pendingTotp' => $this->adminMfa->pendingTotpSetup(
                (int) $admin['id'],
                (string) Config::get('app.name', 'VPN Cabinet'),
                (string) $admin['username'],
            ),
            'recoverySummary' => $this->adminMfa->recoverySummary((int) $admin['id']),
            'recoveryCodes' => $recoveryCodes,
            'hasStepUp' => Auth::hasAdminStepUp(),
            'apiContract' => [
                'version' => ManagementApiContract::VERSION,
                'scopes' => ManagementApiContract::SCOPES,
                'max_ttl_seconds' => ManagementApiContract::MAX_TTL_SECONDS,
                'max_rate_limit' => ManagementApiContract::MAX_RATE_LIMIT_PER_MINUTE,
            ],
        ], 'layouts/admin');
    }

    public function stepUp(): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        try {
            $this->authLimiter->consume(AuthRateLimiter::ADMIN_STEP_UP, (string) $admin['username'], Web::ip());
            $factor = $this->adminMfa->verifyStepUp(
                $admin,
                (string) ($_POST['current_password'] ?? ''),
                (string) ($_POST['mfa_code'] ?? ''),
            );
            Auth::markAdminStepUp((int) $admin['id']);
            $this->authLimiter->clearIdentifier(AuthRateLimiter::ADMIN_STEP_UP, (string) $admin['username']);
            $this->audit((int) $admin['id'], 'admin.step_up', 'admin', (string) $admin['id'], ['factor' => $factor]);
            if ($factor === 'recovery') {
                $this->audit((int) $admin['id'], 'admin.2fa.recovery.used', 'admin', (string) $admin['id']);
            }
            Web::flash('success', 'Личность подтверждена на ограниченное время.');
        } catch (RateLimitExceeded $exception) {
            $this->audit((int) $admin['id'], 'admin.step_up', 'admin', (string) $admin['id'], ['reason' => 'rate_limited'], null, 'denied');
            Web::tooManyRequests($exception->retryAfter());
        } catch (Throwable) {
            $this->audit((int) $admin['id'], 'admin.step_up', 'admin', (string) $admin['id'], ['reason' => 'invalid_proof'], null, 'denied');
            Web::flash('error', 'Не удалось подтвердить личность.');
        }
        Web::redirect('/admin/security');
    }

    public function beginTotpSetup(): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        $this->requireAdminStepUp();
        $this->adminMfa->beginTotpSetup(
            (int) $admin['id'],
            (string) Config::get('app.name', 'VPN Cabinet'),
            (string) $admin['username'],
        );
        $this->audit((int) $admin['id'], 'admin.2fa.totp.setup_started', 'admin', (string) $admin['id']);
        Web::flash('success', 'TOTP secret создан. Подтвердите его одноразовым кодом.');
        Web::redirect('/admin/security');
    }

    public function confirmTotpSetup(): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        $this->requireAdminStepUp();
        try {
            $codes = $this->adminMfa->confirmTotpSetup((int) $admin['id'], (string) ($_POST['code'] ?? ''));
            $this->adminSessions->revokeAll((int) $admin['id'], 'mfa_enabled');
            Auth::refreshAdminSession((int) $admin['id']);
            $_SESSION['_admin_recovery_codes_once'] = $codes;
            $this->audit((int) $admin['id'], 'admin.2fa.totp.enabled', 'admin', (string) $admin['id']);
            Web::flash('success', 'TOTP включён. Сохраните новые recovery-коды.');
        } catch (Throwable $exception) {
            $this->audit((int) $admin['id'], 'admin.2fa.totp.enable', 'admin', (string) $admin['id'], ['reason' => 'invalid_or_expired_setup'], null, 'denied');
            Web::flash('error', $exception->getMessage());
        }
        Web::redirect('/admin/security');
    }

    public function regenerateRecoveryCodes(): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        $this->requireAdminStepUp();
        $codes = $this->adminMfa->regenerateRecoveryCodes((int) $admin['id']);
        $_SESSION['_admin_recovery_codes_once'] = $codes;
        $this->audit((int) $admin['id'], 'admin.2fa.recovery.regenerated', 'admin', (string) $admin['id']);
        Web::flash('success', 'Recovery-коды заменены. Старые коды отозваны.');
        Web::redirect('/admin/security');
    }

    public function disableMfa(): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        $this->requireAdminStepUp();
        $this->adminMfa->disable((int) $admin['id']);
        $this->adminSessions->revokeAll((int) $admin['id'], 'mfa_disabled');
        Auth::refreshAdminSession((int) $admin['id']);
        $this->audit((int) $admin['id'], 'admin.2fa.disabled', 'admin', (string) $admin['id']);
        Web::flash('success', 'Двухфакторная аутентификация отключена; остальные сессии отозваны.');
        Web::redirect('/admin/security');
    }

    public function revokeAdminSession(string $id): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        if (hash_equals((string) (Auth::currentAdminSessionId() ?? ''), $id)) {
            Web::flash('error', 'Текущую сессию завершайте кнопкой выхода.');
            Web::redirect('/admin/security');
        }
        $revoked = $this->adminSessions->revoke((int) $admin['id'], $id);
        if ($revoked) {
            $this->audit((int) $admin['id'], 'admin.session.revoke', 'admin_session', $id);
            Web::flash('success', 'Сессия отозвана.');
        } else {
            Web::flash('warning', 'Сессия уже отозвана или не найдена.');
        }
        Web::redirect('/admin/security');
    }

    public function revokeOtherAdminSessions(): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        $this->requireAdminStepUp();
        $current = Auth::currentAdminSessionId() ?? throw new RuntimeException('Текущая session registry недоступна.');
        $count = $this->adminSessions->revokeOthers((int) $admin['id'], $current);
        $this->audit((int) $admin['id'], 'admin.session.revoke_others', 'admin_session', null, ['count' => $count]);
        Web::flash('success', 'Отозвано других сессий: ' . $count . '.');
        Web::redirect('/admin/security');
    }

    public function auditLog(): void
    {
        $admin = Auth::requireAdmin();
        $filterError = null;
        try {
            $register = $this->adminAudit->paginate($_GET);
        } catch (\InvalidArgumentException $exception) {
            $filterError = $exception->getMessage();
            $register = $this->adminAudit->paginate([]);
        }
        View::render('admin/audit', [
            'title' => 'Журнал безопасности',
            'admin' => $admin,
            'register' => $register,
            'actors' => $this->adminAudit->actors(),
            'filterError' => $filterError,
            'canExport' => Auth::canAdmin('audit_export', $admin),
        ], 'layouts/admin');
    }

    public function auditExport(): void
    {
        $admin = Auth::requireAdmin();
        if (!Auth::canAdmin('audit_export', $admin)) {
            $this->audit((int) $admin['id'], 'audit.export', 'audit_log', null, ['reason' => 'missing_permission'], null, 'denied');
            http_response_code(403);
            exit('Нет отдельного разрешения на экспорт журнала.');
        }
        try {
            $filters = $this->adminAudit->normalizeFilters($_GET);
            $rows = $this->adminAudit->exportRows($filters);
        } catch (\InvalidArgumentException $exception) {
            http_response_code(400);
            exit($exception->getMessage());
        }
        if (count($rows) > AdminAuditService::MAX_EXPORT_ROWS) {
            http_response_code(413);
            exit('Выгрузка превышает 50000 строк. Уточните фильтры.');
        }
        Web::noStore();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="admin-audit-' . date('Ymd-His') . '.csv"');
        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'HEAD') {
            return;
        }
        $stream = fopen('php://temp/maxmemory:5242880', 'w+b');
        if (!is_resource($stream)) {
            throw new RuntimeException('Не удалось подготовить audit CSV.');
        }
        $rowCount = $this->adminAudit->writeCsv($stream, $rows);
        rewind($stream);
        $contents = stream_get_contents($stream);
        if ($contents === false) {
            fclose($stream);
            throw new RuntimeException('Не удалось проверить audit CSV.');
        }
        $safeFilters = $filters;
        unset($safeFilters['page'], $safeFilters['per_page']);
        $this->audit((int) $admin['id'], 'audit.export', 'audit_log', null, [
            'row_count' => $rowCount,
            'sha256' => hash('sha256', $contents),
            'filters_hash' => hash('sha256', json_encode($safeFilters, JSON_THROW_ON_ERROR)),
        ]);
        echo $contents;
        fclose($stream);
    }

    public function subscriptionNotices(): void
    {
        $admin = Auth::requireAdmin();
        $stored = $this->settingsService->all();
        $reminderValues = [
            'enabled' => array_key_exists('subscriptions.reminders_enabled', $stored)
                ? $stored['subscriptions.reminders_enabled'] === '1'
                : (bool) Config::get('subscriptions.reminders_enabled', true),
            'send_hour' => (int) ($stored['subscriptions.reminder_send_hour'] ?? Config::get('subscriptions.reminder_send_hour', 10)),
        ];
        foreach (SubscriptionReminderService::DAYS as $days) {
            $key = 'subscriptions.reminder_' . $days . '_text';
            $reminderValues['text_' . $days] = trim((string) ($stored[$key] ?? Config::get($key, '')))
                ?: SubscriptionReminderService::defaultText($days);
        }
        View::render('admin/subscription-notices', [
            'title' => 'Примечания подписки',
            'admin' => $admin,
            'plans' => Database::connection()->query('SELECT id,name,is_active FROM plans ORDER BY is_active DESC,sort_order,id')->fetchAll(PDO::FETCH_ASSOC),
            'customNotices' => $this->subscriptionsService->allCustomNotices(),
            'reminderValues' => $reminderValues,
            'reminderHistory' => $this->subscriptionReminders->recent(),
            'values' => [
                'notice_expired' => $this->subscriptionsService->noticeText('expired'),
                'notice_deleted' => $this->subscriptionsService->noticeText('deleted'),
                'notice_device_limit' => $this->subscriptionsService->noticeText('device_limit'),
                'notice_hwid_missing' => $this->subscriptionsService->noticeText('hwid_missing'),
            ],
        ], 'layouts/admin');
    }

    public function subscriptionFormats(): void
    {
        $admin = Auth::requireAdmin();
        View::render('admin/subscription-formats', [
            'title' => 'Форматы подписки',
            'admin' => $admin,
            'templateSets' => $this->subscriptionTemplates->all(),
            'responseRules' => $this->subscriptionResponseRules->all(),
            'defaultTemplates' => [
                'mihomo' => SubscriptionTemplateService::defaultJson('mihomo'),
                'singbox' => SubscriptionTemplateService::defaultJson('singbox'),
                'xray' => SubscriptionTemplateService::defaultJson('xray'),
            ],
        ], 'layouts/admin');
    }

    public function saveSubscriptionTemplate(): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        try {
            $result = $this->subscriptionTemplates->saveVersion(
                (string) ($_POST['template_key'] ?? ''),
                (string) ($_POST['name'] ?? ''),
                (string) ($_POST['format'] ?? ''),
                (string) ($_POST['config_json'] ?? ''),
                isset($_POST['activate']),
                (int) $admin['id'],
                Web::ip(),
            );
            Web::clearOldInput();
            Web::flash('success', $result['changed']
                ? 'Версия шаблона v' . $result['version'] . ' сохранена.'
                : 'Идентичная версия уже существует; повторный запрос не создал дубль.');
        } catch (Throwable $exception) {
            Web::flash('error', $exception->getMessage());
        }
        Web::redirect('/admin/subscription-formats#templates');
    }

    public function activateSubscriptionTemplate(string $templateKey, string $version): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        try {
            $result = $this->subscriptionTemplates->activate($templateKey, (int) $version, (int) $admin['id'], Web::ip());
            Web::flash('success', $result['changed']
                ? 'Активная версия переключена на v' . $result['version'] . '.'
                : 'Эта версия уже активна; состояние не изменено.');
        } catch (Throwable $exception) {
            Web::flash('error', $exception->getMessage());
        }
        Web::redirect('/admin/subscription-formats#templates');
    }

    public function previewSubscriptionTemplate(): void
    {
        Auth::requireAdmin();
        Web::requireCsrf();
        Web::noStore();
        try {
            $preview = $this->subscriptionTemplates->preview(
                (string) ($_POST['format'] ?? ''),
                (string) ($_POST['config_json'] ?? ''),
            );
            http_response_code(200);
            header('Content-Type: ' . $preview->contentType);
            header('Content-Disposition: inline; filename="preview-' . $preview->filename . '"');
            echo $preview->body;
        } catch (Throwable $exception) {
            http_response_code(422);
            header('Content-Type: text/plain; charset=utf-8');
            echo $exception->getMessage();
        }
    }

    public function saveSubscriptionResponseRule(): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        try {
            $result = $this->subscriptionResponseRules->save(
                trim((string) ($_POST['id'] ?? '')) ?: null,
                (string) ($_POST['rule_key'] ?? ''),
                (string) ($_POST['name'] ?? ''),
                (int) ($_POST['priority'] ?? 100),
                isset($_POST['is_active']),
                (string) ($_POST['match_json'] ?? ''),
                (string) ($_POST['action_json'] ?? ''),
                isset($_POST['revision']) && $_POST['revision'] !== '' ? (int) $_POST['revision'] : null,
                (int) $admin['id'],
                Web::ip(),
            );
            Web::clearOldInput();
            Web::flash('success', $result['changed']
                ? 'Response rule сохранён, revision ' . $result['revision'] . '.'
                : 'Повторный запрос совпал с сохранённым правилом; дубль не создан.');
        } catch (Throwable $exception) {
            Web::flash('error', $exception->getMessage());
        }
        Web::redirect('/admin/subscription-formats#rules');
    }

    public function previewSubscriptionResponseRule(): void
    {
        Auth::requireAdmin();
        Web::requireCsrf();
        Web::noStore();
        try {
            $userAgent = trim((string) ($_POST['user_agent'] ?? ''));
            if (mb_strlen($userAgent) > 500 || preg_match('/[\x00-\x1F\x7F]/u', $userAgent) === 1) {
                throw new RuntimeException('User-Agent preview должен быть безопасной строкой до 500 символов.');
            }
            $explicitFormat = trim((string) ($_POST['explicit_format'] ?? ''));
            $decision = $this->subscriptionResponseRules->resolve(
                $explicitFormat !== '' ? $explicitFormat : null,
                $userAgent,
                (string) ($_POST['subscription_state'] ?? ''),
            );
            http_response_code(200);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'matched' => $decision->ruleId !== null,
                'rule_id' => $decision->ruleId,
                'rule_key' => $decision->ruleKey,
                'generator' => $decision->format,
                'template_key' => $decision->templateKey,
                'template_version' => $decision->templateVersion,
                'headers' => $decision->headers,
                'status' => $decision->status,
                'redirect_destination' => $decision->redirectDestination,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        } catch (Throwable $exception) {
            http_response_code(422);
            header('Content-Type: text/plain; charset=utf-8');
            echo $exception->getMessage();
        }
    }

    public function saveSubscriptionReminders(): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        try {
            $sendHour = (int) ($_POST['send_hour'] ?? 10);
            if ($sendHour < 0 || $sendHour > 23) {
                throw new RuntimeException('Час отправки должен быть от 0 до 23.');
            }
            $values = [
                'subscriptions.reminders_enabled' => isset($_POST['enabled']),
                'subscriptions.reminder_send_hour' => $sendHour,
            ];
            foreach (SubscriptionReminderService::DAYS as $days) {
                $field = 'text_' . $days;
                $value = trim((string) ($_POST[$field] ?? ''));
                if ($value === '') {
                    throw new RuntimeException('Заполните все четыре текста напоминаний.');
                }
                if (mb_strlen($value) > 3500) {
                    throw new RuntimeException('Текст одного напоминания не должен превышать 3500 символов.');
                }
                $values['subscriptions.reminder_' . $days . '_text'] = $value;
            }
            $this->settingsService->saveMany($values);
            foreach ($values as $key => $value) {
                Config::set($key, $value);
            }
            $this->audit((int) $admin['id'], 'subscription_reminders.save', 'system_settings');
            Web::clearOldInput();
            Web::flash('success', 'Напоминания сохранены. Отправка выполняется кроном один раз для каждого срока.');
        } catch (Throwable $exception) {
            Web::flash('error', $exception->getMessage());
        }
        Web::redirect('/admin/subscription-notices#subscription-reminders');
    }

    public function saveSubscriptionNotices(): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        $map = [
            'notice_expired' => 'subscriptions.notice_expired',
            'notice_deleted' => 'subscriptions.notice_deleted',
            'notice_device_limit' => 'subscriptions.notice_device_limit',
            'notice_hwid_missing' => 'subscriptions.notice_hwid_missing',
        ];
        try {
            $values = [];
            foreach ($map as $field => $setting) {
                $value = trim((string) ($_POST[$field] ?? ''));
                if ($value === '') {
                    throw new RuntimeException('Заполните все примечания.');
                }
                if (mb_strlen($value) > 1000) {
                    throw new RuntimeException('Примечание не должно превышать 1000 символов.');
                }
                $values[$setting] = $value;
            }
            $this->settingsService->saveMany($values);
            foreach ($values as $key => $value) {
                Config::set($key, $value);
            }
            $this->audit((int) $admin['id'], 'subscription_notices.save', 'system_settings');
            Web::clearOldInput();
            Web::flash('success', 'Примечания сохранены и применяются к sub-ссылкам.');
        } catch (Throwable $exception) {
            Web::flash('error', $exception->getMessage());
        }
        Web::redirect('/admin/subscription-notices');
    }

    public function saveCustomSubscriptionNotice(): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        $id = trim((string) ($_POST['id'] ?? ''));
        try {
            $notice = $this->subscriptionsService->saveCustomNotice(
                $id !== '' ? $id : null,
                (string) ($_POST['title'] ?? ''),
                (string) ($_POST['body'] ?? ''),
                (int) ($_POST['plan_id'] ?? 0) > 0 ? (int) $_POST['plan_id'] : null,
                isset($_POST['is_active']),
                (int) ($_POST['sort_order'] ?? 100),
            );
            $this->audit((int) $admin['id'], $id === '' ? 'subscription_note.create' : 'subscription_note.update', 'subscription_note', (string) $notice['id'], [
                'plan_id' => $notice['plan_id'] !== null ? (int) $notice['plan_id'] : null,
                'is_active' => (int) $notice['is_active'],
            ]);
            Web::clearOldInput();
            Web::flash('success', $id === '' ? 'Постоянное примечание создано.' : 'Постоянное примечание обновлено.');
        } catch (Throwable $exception) {
            Web::flash('error', $exception->getMessage());
        }
        Web::redirect('/admin/subscription-notices#permanent-notices');
    }

    public function deleteCustomSubscriptionNotice(string $id): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        if ($this->subscriptionsService->deleteCustomNotice($id)) {
            $this->audit((int) $admin['id'], 'subscription_note.delete', 'subscription_note', $id);
            Web::flash('success', 'Постоянное примечание удалено.');
        } else {
            Web::flash('warning', 'Примечание уже удалено или не найдено.');
        }
        Web::redirect('/admin/subscription-notices#permanent-notices');
    }

    public function saveSettings(): void
    {
        $admin = Auth::requireAdmin();
        if ($admin['role'] !== 'owner') {
            http_response_code(403);
            exit('Только владелец может менять интеграции.');
        }
        Web::requireCsrf();
        $this->requireAdminStepUp();
        $existing = $this->settingsService->all();
        $values = [
            'app.name' => trim((string) ($_POST['app_name'] ?? 'DNS Cabinet')),
            'subscriptions.announcement' => mb_substr(trim((string) ($_POST['subscription_announcement'] ?? '')), 0, 1000),
            'subscriptions.website_url' => mb_substr(trim((string) ($_POST['subscription_website_url'] ?? '')), 0, 1000),
            'subscriptions.support_url' => mb_substr(trim((string) ($_POST['subscription_support_url'] ?? '')), 0, 1000),
            'subscriptions.expired_cleanup_enabled' => isset($_POST['expired_cleanup_enabled']),
            'about.enabled' => isset($_POST['about_enabled']),
            'about.title' => mb_substr(trim((string) ($_POST['about_title'] ?? 'О нас')), 0, 120),
            'about.text' => mb_substr(trim((string) ($_POST['about_text'] ?? '')), 0, 5000),
            'about.privacy_url' => mb_substr(trim((string) ($_POST['about_privacy_url'] ?? '')), 0, 1000),
            'about.terms_url' => mb_substr(trim((string) ($_POST['about_terms_url'] ?? '')), 0, 1000),
            'pricing.sber_usdt_enabled' => isset($_POST['sber_usdt_enabled']),
            'pricing.sber_remote_refresh_enabled' => isset($_POST['sber_remote_refresh_enabled']),
            'yookassa.shop_id' => trim((string) ($_POST['yookassa_shop_id'] ?? '')),
            'yookassa.vat_code' => max(1, min(12, (int) ($_POST['yookassa_vat_code'] ?? 1))),
            'yookassa.tax_system_code' => max(0, min(6, (int) ($_POST['yookassa_tax_system_code'] ?? 0))),
            'yookassa.receipt_description' => mb_substr(trim((string) ($_POST['yookassa_receipt_description'] ?? '')), 0, 128),
            'yookassa.receipt_enabled' => isset($_POST['yookassa_receipt_enabled']),
            'mail.from_email' => mb_strtolower(trim((string) ($_POST['mail_from_email'] ?? ''))),
            'mail.from_name' => mb_substr(trim((string) ($_POST['mail_from_name'] ?? '')), 0, 120),
            'mail.smtp_host' => trim((string) ($_POST['mail_smtp_host'] ?? '')),
            'mail.smtp_port' => max(1, min(65535, (int) ($_POST['mail_smtp_port'] ?? 587))),
            'mail.smtp_encryption' => in_array((string) ($_POST['mail_smtp_encryption'] ?? 'tls'), ['tls', 'ssl', 'none'], true) ? (string) $_POST['mail_smtp_encryption'] : 'tls',
            'mail.smtp_username' => trim((string) ($_POST['mail_smtp_username'] ?? '')),
        ];
        foreach ([
            'cryptopay.token' => 'cryptopay_token',
            'yookassa.secret_key' => 'yookassa_secret_key',
            'mail.smtp_password' => 'mail_smtp_password',
        ] as $setting => $field) {
            $submitted = trim((string) ($_POST[$field] ?? ''));
            if ($submitted !== '') {
                $values[$setting] = $submitted;
            } elseif (array_key_exists($setting, $existing)) {
                $values[$setting] = $existing[$setting];
            }
        }
        if ($values['app.name'] === '') {
            Web::flash('error', 'Укажите название сервиса.');
            Web::redirect('/admin/settings');
        }
        $validExternalUrl = static function (string $url): bool {
            if ($url === '' || preg_match('/[\r\n]/', $url) === 1 || filter_var($url, FILTER_VALIDATE_URL) === false) {
                return $url === '';
            }
            $parts = parse_url($url);
            return is_array($parts)
                && in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
                && trim((string) ($parts['host'] ?? '')) !== ''
                && !isset($parts['user'], $parts['pass']);
        };
        if (!$validExternalUrl((string) $values['subscriptions.website_url'])) {
            Web::flash('error', 'Укажите корректную HTTP(S)-ссылку на сайт.');
            Web::redirect('/admin/settings');
        }
        if (!$validExternalUrl((string) $values['subscriptions.support_url'])) {
            Web::flash('error', 'Укажите корректную HTTP(S)-ссылку поддержки.');
            Web::redirect('/admin/settings');
        }
        $validArticleUrl = static function (string $url) use ($validExternalUrl): bool {
            if ($url === '') {
                return true;
            }
            if (str_starts_with($url, '/')) {
                return !str_starts_with($url, '//')
                    && !str_contains($url, '\\')
                    && preg_match('/[\r\n]/', $url) !== 1;
            }
            return $validExternalUrl($url);
        };
        if (!$validArticleUrl((string) $values['about.privacy_url'])) {
            Web::flash('error', 'Укажите корректную ссылку на политику конфиденциальности.');
            Web::redirect('/admin/settings#settings-about');
        }
        if (!$validArticleUrl((string) $values['about.terms_url'])) {
            Web::flash('error', 'Укажите корректную ссылку на пользовательское соглашение.');
            Web::redirect('/admin/settings#settings-about');
        }
        if ($values['mail.from_email'] !== '' && !filter_var($values['mail.from_email'], FILTER_VALIDATE_EMAIL)) {
            Web::flash('error', 'Укажите корректный email отправителя.');
            Web::redirect('/admin/settings');
        }

        try {
            $this->settingsService->saveMany($values);
            Config::set('pricing.sber_usdt_enabled', (bool) $values['pricing.sber_usdt_enabled']);
            Config::set('pricing.sber_remote_refresh_enabled', (bool) $values['pricing.sber_remote_refresh_enabled']);
            if ($values['pricing.sber_usdt_enabled']) {
                $this->sberPricing->applyCachedRate();
            }
            Web::flash('success', 'Настройки сохранены.');
            $this->audit((int) $admin['id'], 'settings.save', 'system_settings');
        } catch (Throwable $exception) {
            Web::flash('error', $exception->getMessage());
        }
        Web::redirect('/admin/settings');
    }

    public function cleanupExpiredSubscriptions(): void
    {
        $admin = Auth::requireAdmin();
        if ($admin['role'] !== 'owner') {
            http_response_code(403);
            exit('Только владелец может удалять истекшие подписки.');
        }
        Web::requireCsrf();
        $this->requireAdminStepUp();
        $result = $this->expiredCleanup->run(true);
        if ($result['failed'] > 0) {
            Web::flash('error', 'Удалено: ' . $result['deleted'] . '. Ошибок: ' . $result['failed'] . '. Подписки с ошибками сохранены.');
        } else {
            Web::flash('success', 'Удалено истекших подписок: ' . $result['deleted'] . '.');
        }
        $this->audit((int) $admin['id'], 'subscriptions.cleanup_expired', 'subscription');
        Web::redirect('/admin/settings');
    }

    public function refreshSberRate(): void
    {
        $admin = Auth::requireAdmin();
        if ($admin['role'] !== 'owner') {
            http_response_code(403);
            exit('Только владелец может обновлять курс.');
        }
        Web::requireCsrf();
        $result = $this->sberPricing->refresh(true);
        if ($result['status'] === 'updated') {
            Web::flash('success', 'Курс обновлён: 1 USDT = ' . number_format($result['rate'], 2, ',', ' ') . ' ₽. Пересчитано тарифов: ' . $result['plans'] . ', вариантов сроков: ' . $result['periods'] . ', товаров и услуг: ' . $result['catalog'] . '.');
        } else {
            Web::flash('error', 'Не удалось обновить курс: ' . $result['error'] . '. Последний успешный курс и цены сохранены.');
        }
        $this->audit((int) $admin['id'], 'pricing.sber_rate.refresh', 'system_settings');
        Web::redirect('/admin/settings');
    }

    public function applyManualSberRate(): void
    {
        $admin = Auth::requireAdmin();
        if ($admin['role'] !== 'owner') {
            http_response_code(403);
            exit('Только владелец может менять курс.');
        }
        Web::requireCsrf();
        $rawRate = str_replace([' ', ','], ['', '.'], trim((string) ($_POST['sber_manual_rate'] ?? '')));
        try {
            if ($rawRate === '' || !is_numeric($rawRate)) {
                throw new RuntimeException('Укажите корректный курс продажи USD');
            }
            $result = $this->sberPricing->applyManualRate((float) $rawRate);
            Web::flash('success', 'Курс применён: 1 USDT = ' . number_format($result['rate'], 2, ',', ' ') . ' ₽. Онлайн-проверка отключена. Пересчитано тарифов: ' . $result['plans'] . ', вариантов сроков: ' . $result['periods'] . ', товаров и услуг: ' . $result['catalog'] . '.');
            $this->audit((int) $admin['id'], 'pricing.sber_rate.manual', 'system_settings');
        } catch (Throwable $exception) {
            Web::flash('error', $exception->getMessage());
        }
        Web::redirect('/admin/settings');
    }

    public function confirmSupportForum(): void
    {
        $admin = Auth::requireAdmin();
        if ($admin['role'] !== 'owner') {
            http_response_code(403);
            exit('Только владелец может подтвердить форум поддержки.');
        }
        Web::requireCsrf();
        $stored = $this->settingsService->all();
        $forumId = trim((string) ($stored['telegram.detected_support_forum_id'] ?? ''));
        $token = trim((string) ($stored['telegram.token'] ?? Config::get('telegram.token', '')));
        try {
            if (preg_match('/^-100\d+$/', $forumId) !== 1) {
                throw new RuntimeException('Telegram-форум ещё не обнаружен. Добавьте бота в группу с включёнными темами.');
            }
            if ($token === '') {
                throw new RuntimeException('Сначала сохраните token Telegram-бота.');
            }
            $telegram = new TelegramApi($token);
            $chat = $telegram->getChat($forumId);
            if (($chat['type'] ?? '') !== 'supergroup' || ($chat['is_forum'] ?? false) !== true) {
                throw new RuntimeException('Обнаруженная группа не является Telegram-супергруппой с включёнными темами.');
            }
            $title = mb_substr(trim((string) ($chat['title'] ?? 'Telegram-форум')), 0, 190);
            $telegram->sendMessage($forumId, $this->botTexts->render('forum_confirmed'));
            $this->settingsService->saveMany([
                'telegram.support_forum_id' => $forumId,
                'telegram.detected_support_forum_title' => $title,
                'telegram.detected_support_forum_status' => 'confirmed',
                'telegram.detected_support_forum_at' => Database::now(),
            ]);
            $this->audit((int) $admin['id'], 'settings.support_forum.confirm', 'telegram_forum', $forumId);
            Web::flash('success', 'Telegram-форум «' . $title . '» подтверждён.');
        } catch (Throwable $exception) {
            Web::flash('error', 'Не удалось подтвердить группу: ' . $exception->getMessage());
        }
        Web::redirect('/admin/bot-settings');
    }

    public function catalog(): void
    {
        $admin = Auth::requireAdmin();
        $orders = Database::connection()->query(
            'SELECT o.*,p.name product_name,u.telegram_id,u.username FROM catalog_orders o
             JOIN catalog_products p ON p.code=o.product_code JOIN users u ON u.id=o.user_id
             ORDER BY o.created_at DESC LIMIT 100'
        )->fetchAll(PDO::FETCH_ASSOC);
        View::render('admin/catalog', [
            'title' => 'Услуги и товары',
            'admin' => $admin,
            'products' => $this->catalog->products(),
            'orders' => $orders,
        ], 'layouts/admin');
    }

    public function saveCatalogProduct(): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        try {
            $this->catalog->saveProduct($_POST);
            $this->audit((int) $admin['id'], 'catalog_product.save', 'catalog_product', (string) ($_POST['code'] ?? ''));
            Web::flash('success', 'Позиция каталога сохранена.');
        } catch (Throwable $exception) {
            Web::flash('error', $exception->getMessage());
        }
        Web::redirect('/admin/catalog');
    }

    public function supportFaq(): void
    {
        $admin = Auth::requireAdmin();
        View::render('admin/support-faq', [
            'title' => 'Вопросы и ответы',
            'admin' => $admin,
            'categories' => $this->faq->categories(),
            'items' => $this->faq->items(),
        ], 'layouts/admin');
    }

    public function saveFaqCategory(): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        try {
            $this->faq->saveCategory($_POST);
            $this->audit((int) $admin['id'], 'support_faq.category.save', 'support_faq_category', (string) ($_POST['code'] ?? ''));
            Web::flash('success', 'Раздел вопросов сохранён.');
        } catch (Throwable $exception) {
            Web::flash('error', $exception->getMessage());
        }
        Web::redirect('/admin/support-faq');
    }

    public function saveFaqItem(): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        try {
            $this->faq->saveItem($_POST);
            $this->audit((int) $admin['id'], 'support_faq.item.save', 'support_faq_item', (string) ($_POST['code'] ?? ''));
            Web::flash('success', 'Вопрос и ответ сохранены.');
        } catch (Throwable $exception) {
            Web::flash('error', $exception->getMessage());
        }
        Web::redirect('/admin/support-faq');
    }

    public function botMenu(): void
    {
        $admin = Auth::requireAdmin();
        $this->botMenu->ensureDefaults();
        View::render('admin/bot-menu', [
            'title' => 'Меню Telegram-бота',
            'admin' => $admin,
            'buttons' => $this->botMenu->all(),
            'callbacks' => BotMenuService::CALLBACKS,
            'textDefinitions' => BotTextService::DEFINITIONS,
            'botTexts' => $this->botTexts->values(),
            'botTextEnabled' => $this->botTexts->enabled(),
        ], 'layouts/admin');
    }

    public function saveBotMenuButton(): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        try {
            $this->botMenu->save($_POST);
            $this->audit((int) $admin['id'], 'bot_menu.save', 'bot_menu_button', (string) ($_POST['id'] ?? 'new'));
            Web::flash('success', 'Кнопка меню сохранена.');
        } catch (Throwable $exception) {
            Web::flash('error', $exception->getMessage());
        }
        Web::redirect('/admin/bot-menu');
    }

    public function deleteBotMenuButton(string $id): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        $this->botMenu->delete($id);
        $this->audit((int) $admin['id'], 'bot_menu.delete', 'bot_menu_button', $id);
        Web::flash('success', 'Кнопка удалена.');
        Web::redirect('/admin/bot-menu');
    }

    public function saveBotTexts(): void
    {
        $admin = Auth::requireAdmin();
        Web::requireCsrf();
        try {
            $this->botTexts->save(
                is_array($_POST['texts'] ?? null) ? $_POST['texts'] : [],
                is_array($_POST['text_enabled'] ?? null) ? $_POST['text_enabled'] : []
            );
            $this->audit((int) $admin['id'], 'bot_texts.save', 'system_settings');
            Web::clearOldInput();
            Web::flash('success', 'Тексты Telegram-бота сохранены. Новые сообщения уже используют изменения.');
        } catch (Throwable $exception) {
            Web::flash('error', $exception->getMessage());
        }
        Web::redirect('/admin/bot-menu#bot-texts');
    }

    public function staff(): void
    {
        $admin = Auth::requireAdmin();
        if (($admin['role'] ?? '') !== 'owner') {
            http_response_code(403);
            exit('Только владелец управляет сотрудниками.');
        }
        $rows = Database::connection()->query('SELECT * FROM admins ORDER BY role="owner" DESC,display_name,username')->fetchAll(PDO::FETCH_ASSOC);
        $permissions = [];
        foreach (Database::connection()->query('SELECT admin_id,section_key FROM admin_permissions ORDER BY section_key')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $permissions[(int) $row['admin_id']][] = (string) $row['section_key'];
        }
        View::render('admin/staff', [
            'title' => 'Сотрудники',
            'admin' => $admin,
            'staff' => $rows,
            'permissions' => $permissions,
            'sections' => self::STAFF_SECTIONS,
        ], 'layouts/admin');
    }

    public function saveStaff(): void
    {
        $admin = Auth::requireAdmin();
        if (($admin['role'] ?? '') !== 'owner') {
            http_response_code(403);
            exit('Только владелец управляет сотрудниками.');
        }
        Web::requireCsrf();
        $this->requireAdminStepUp();
        $id = max(0, (int) ($_POST['id'] ?? 0));
        $username = trim((string) ($_POST['username'] ?? ''));
        $displayName = mb_substr(trim((string) ($_POST['display_name'] ?? '')), 0, 120);
        $telegramIdInput = trim((string) ($_POST['telegram_id'] ?? ''));
        $telegramId = null;
        $role = (string) ($_POST['role'] ?? 'operator');
        $role = in_array($role, ['owner', 'operator'], true) ? $role : 'operator';
        $selected = array_values(array_intersect(array_keys(self::STAFF_SECTIONS), is_array($_POST['permissions'] ?? null) ? $_POST['permissions'] : []));
        $password = (string) ($_POST['password'] ?? '');
        try {
            if (!preg_match('/^[A-Za-z0-9_.-]{3,64}$/', $username) || $displayName === '') {
                throw new RuntimeException('Проверьте логин и имя сотрудника.');
            }
            if ($telegramIdInput !== '') {
                if (preg_match('/^[1-9]\d{0,18}$/', $telegramIdInput) !== 1 || (string) (int) $telegramIdInput !== $telegramIdInput) {
                    throw new RuntimeException('Telegram user ID сотрудника должен быть положительным целым числом.');
                }
                $telegramId = (int) $telegramIdInput;
                $mapped = Database::connection()->prepare('SELECT id FROM admins WHERE telegram_id=? AND id<>? LIMIT 1');
                $mapped->execute([$telegramId, $id]);
                if ($mapped->fetchColumn() !== false) {
                    throw new RuntimeException('Этот Telegram user ID уже связан с другим сотрудником.');
                }
            }
            if ($id === 0 && mb_strlen($password) < 12) {
                throw new RuntimeException('Пароль должен содержать не менее 12 символов.');
            }
            if ($role === 'operator' && $selected === []) {
                throw new RuntimeException('Оператору нужно разрешить хотя бы один раздел.');
            }
            if (in_array('audit_export', $selected, true) && !in_array('audit', $selected, true)) {
                throw new RuntimeException('Экспорт audit log требует также разрешение на просмотр журнала.');
            }
            if ($id === (int) $admin['id'] && ($role !== 'owner' || !isset($_POST['is_active']))) {
                throw new RuntimeException('Нельзя отключить или понизить собственную учётную запись владельца.');
            }
            if ($id > 0) {
                $currentStmt = Database::connection()->prepare('SELECT role FROM admins WHERE id=?');
                $currentStmt->execute([$id]);
                $currentRole = (string) ($currentStmt->fetchColumn() ?: '');
                if ($currentRole === 'owner' && ($role !== 'owner' || !isset($_POST['is_active']))) {
                    $owners = (int) Database::connection()->query('SELECT COUNT(*) FROM admins WHERE role="owner" AND is_active=1')->fetchColumn();
                    if ($owners <= 1) {
                        throw new RuntimeException('Нельзя отключить или понизить последнего владельца.');
                    }
                }
            }
            $staffId = Database::transaction(static function (PDO $pdo) use ($id, $username, $displayName, $telegramId, $role, $selected, $password): int {
                if ($id > 0) {
                    $sql = 'UPDATE admins SET username=?,display_name=?,telegram_id=?,role=?,is_active=?,auth_epoch=auth_epoch+1 WHERE id=?';
                    $values = [$username, $displayName, $telegramId, $role, isset($_POST['is_active']) ? 1 : 0];
                    $values[] = $id;
                    $pdo->prepare($sql)->execute($values);
                    $staffId = $id;
                } else {
                    $pdo->prepare('INSERT INTO admins (username,password_hash,display_name,telegram_id,role,is_active) VALUES (?,?,?,?,?,?)')
                        ->execute([$username, password_hash($password, PASSWORD_DEFAULT), $displayName, $telegramId, $role, isset($_POST['is_active']) ? 1 : 0]);
                    $staffId = (int) $pdo->lastInsertId();
                }
                $pdo->prepare('DELETE FROM admin_permissions WHERE admin_id=?')->execute([$staffId]);
                if ($role === 'operator') {
                    $insert = $pdo->prepare('INSERT INTO admin_permissions (admin_id,section_key) VALUES (?,?)');
                    foreach ($selected as $section) {
                        $insert->execute([$staffId, $section]);
                    }
                }
                return $staffId;
            });
            if ($id > 0) {
                $this->adminSessions->revokeAll($staffId, 'staff_changed');
                if ($staffId === (int) $admin['id']) {
                    Auth::refreshAdminSession($staffId);
                }
            }
            $this->audit((int) $admin['id'], 'staff.save', 'admin', (string) $staffId);
            Web::flash('success', 'Учётная запись сотрудника сохранена.');
        } catch (Throwable $exception) {
            Web::flash('error', $exception->getMessage());
        }
        Web::redirect('/admin/staff');
    }

    /** @return array<int,list<int>> */
    private function parseTargets(string $input): array
    {
        $targets = [];
        foreach (preg_split('/\R+/', trim($input)) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (!preg_match('/^(\d+)\s*:\s*([\d,\s]+)$/', $line, $match)) {
                throw new RuntimeException('Некорректная строка узлов: ' . $line);
            }
            $nodeId = (int) $match[1];
            $inbounds = array_values(array_unique(array_filter(array_map('intval', preg_split('/\s*,\s*/', trim($match[2])) ?: []), static fn (int $id): bool => $id > 0)));
            if ($inbounds === []) {
                throw new RuntimeException('Для узла ' . $nodeId . ' нет inbound ID');
            }
            $targets[$nodeId] = $inbounds;
        }
        return $targets;
    }

    /** @return array<int,list<int>> */
    private function parseTargetSelection(mixed $selectedNodes, mixed $selectedInbounds): array
    {
        if (!is_array($selectedNodes)) {
            return [];
        }
        $selectedInbounds = is_array($selectedInbounds) ? $selectedInbounds : [];
        $targets = [];
        foreach ($selectedNodes as $nodeValue) {
            $nodeId = (int) $nodeValue;
            if ($nodeId < 1) {
                continue;
            }
            $inboundIds = $selectedInbounds[$nodeId] ?? [];
            $inboundIds = is_array($inboundIds) ? $inboundIds : [];
            $ids = array_values(array_unique(array_filter(
                array_map('intval', $inboundIds),
                static fn (int $inboundId): bool => $inboundId > 0
            )));
            if ($ids === []) {
                $stmt = Database::connection()->prepare('SELECT inbound_id FROM vpn_inbounds WHERE node_id=? AND is_available=1 ORDER BY inbound_id');
                $stmt->execute([$nodeId]);
                $ids = array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
            }
            if ($ids !== []) {
                sort($ids, SORT_NUMERIC);
                $targets[$nodeId] = $ids;
            } else {
                throw new RuntimeException('На выбранном узле #' . $nodeId . ' нет доступных inbound. Сначала выполните синхронизацию узла.');
            }
        }
        return $targets;
    }

    private function clearNodeSubscriptionCache(int $nodeId): void
    {
        $stmt = Database::connection()->prepare('SELECT DISTINCT subscription_id FROM vpn_accesses WHERE node_id=?');
        $stmt->execute([$nodeId]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $subscriptionId) {
            @unlink(BASE_PATH . '/storage/cache/subscription-' . (int) $subscriptionId . '.txt');
        }
    }

    private function serializeTicketMessages(array $messages): array
    {
        foreach ($messages as &$message) {
            $message['id'] = (int) $message['id'];
            $message['reply_to_message_id'] = isset($message['reply_to_message_id']) ? (int) $message['reply_to_message_id'] : null;
            $message['sender_label'] = TicketService::senderLabel((string) $message['sender_type']);
            $message['reply_sender_label'] = isset($message['reply_sender_type'])
                ? TicketService::senderLabel((string) $message['reply_sender_type'])
                : null;
        }
        unset($message);
        return $messages;
    }

    private function wantsJson(): bool
    {
        return str_contains(strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json');
    }

    private function audit(?int $adminId, string $action, ?string $entityType = null, ?string $entityId = null, array $context = [], ?int $userId = null, string $result = 'success'): void
    {
        $this->adminAudit->record($adminId, $action, $entityType, $entityId, $context, $userId, $result, Web::ip());
    }

    private function requireAdminStepUp(): void
    {
        if (!Auth::hasAdminStepUp()) {
            Web::flash('warning', 'Сначала подтвердите личность для high-risk операции.');
            Web::redirect('/admin/security#step-up');
        }
    }

    private function requireFinance(): array
    {
        $admin = Auth::requireAdmin();
        if (!Auth::canAdmin('finance', $admin)) {
            http_response_code(403);
            exit('Нет доступа к финансовому реестру.');
        }
        return $admin;
    }

    private function requireOwner(string $message): array
    {
        $admin = Auth::requireAdmin();
        if (($admin['role'] ?? '') !== 'owner') {
            http_response_code(403);
            exit($message);
        }
        return $admin;
    }

    /** @return list<array<string,mixed>> */
    private function normalizeUploads(array $files): array
    {
        $names = $files['name'] ?? [];
        if (!is_array($names)) {
            return $names === '' ? [] : [$files];
        }
        $uploads = [];
        foreach (array_keys($names) as $index) {
            $upload = [];
            foreach (['name', 'type', 'tmp_name', 'error', 'size'] as $key) {
                $upload[$key] = is_array($files[$key] ?? null) ? ($files[$key][$index] ?? null) : null;
            }
            if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                $uploads[] = $upload;
            }
        }
        return $uploads;
    }

    private function streamDownload(string $path, string $filename): never
    {
        header('Content-Type: application/zip');
        header('Content-Length: ' . (string) filesize($path));
        header('Content-Disposition: attachment; filename="' . str_replace(['"', "\r", "\n"], '', basename($filename)) . '"');
        header('Cache-Control: no-store, private');
        readfile($path);
        exit;
    }
}
