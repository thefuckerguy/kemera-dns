<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Http;

use PDO;
use RuntimeException;
use Vpn\Cabinet\Core\Auth;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Core\Logger;
use Vpn\Cabinet\Core\View;
use Vpn\Cabinet\Core\Web;
use Vpn\Cabinet\Domain\TicketService;
use Vpn\Cabinet\Domain\TicketConflict;
use Vpn\Cabinet\Domain\BroadcastService;
use Vpn\Cabinet\Domain\PromoCodeService;
use Vpn\Cabinet\Domain\EmailAuthService;
use Vpn\Cabinet\Domain\UserService;
use Vpn\Cabinet\Domain\ReferralService;
use Vpn\Cabinet\Domain\SupportFaqService;
use Vpn\Cabinet\Domain\SubscriptionNameService;
use Vpn\Cabinet\Payment\PaymentService;
use Vpn\Cabinet\Payment\DeviceUpgradeService;
use Vpn\Cabinet\Payment\TrafficAddonService;
use Vpn\Cabinet\Payment\CatalogService;
use Vpn\Cabinet\Payment\SubscriptionRenewalService;
use Vpn\Cabinet\Payment\PlanPeriodService;
use Vpn\Cabinet\Payment\RecurringBillingService;
use Vpn\Cabinet\Product\GuidedActivationService;
use Vpn\Cabinet\Security\RateLimitExceeded;
use Vpn\Cabinet\Vpn\SubscriptionLinkNamer;
use Vpn\Cabinet\Vpn\SubscriptionService;

final class WebController
{
    public function __construct(
        private readonly UserService $users = new UserService(),
        private readonly PaymentService $payments = new PaymentService(),
        private readonly TicketService $tickets = new TicketService(),
        private readonly BroadcastService $broadcasts = new BroadcastService(),
        private readonly SubscriptionService $subscriptionService = new SubscriptionService(),
        private readonly PromoCodeService $promoCodes = new PromoCodeService(),
        private readonly EmailAuthService $emailAuth = new EmailAuthService(),
        private readonly DeviceUpgradeService $deviceUpgrades = new DeviceUpgradeService(),
        private readonly TrafficAddonService $trafficAddons = new TrafficAddonService(),
        private readonly CatalogService $catalog = new CatalogService(),
        private readonly ReferralService $referrals = new ReferralService(),
        private readonly SupportFaqService $faq = new SupportFaqService(),
        private readonly SubscriptionNameService $subscriptionNames = new SubscriptionNameService(),
        private readonly SubscriptionRenewalService $subscriptionRenewals = new SubscriptionRenewalService(),
        private readonly PlanPeriodService $planPeriods = new PlanPeriodService(),
        private readonly GuidedActivationService $guidedActivation = new GuidedActivationService(),
        private readonly RecurringBillingService $recurringBilling = new RecurringBillingService(),
    ) {
    }

    public function home(): void
    {
        $this->rememberWebReferral();
        $user = Auth::user();
        $plans = Database::connection()->query('SELECT * FROM plans WHERE is_active=1 ORDER BY sort_order,id')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($plans as &$plan) {
            $periods = $this->planPeriods->forPlan((int) $plan['id'], PlanPeriodService::PURCHASE);
            $plan['purchase_periods'] = $periods !== [] ? $periods : [PlanPeriodService::fallback($plan, PlanPeriodService::PURCHASE)];
        }
        unset($plan);
        $referralProfile = null;
        if ($user !== null && (bool) Config::get('referrals.enabled', true)) {
            $referralProfile = $this->referrals->ensureProfile((int) $user['id']);
        }
        View::render('home', [
            'title' => 'Надежный DNS',
            'plans' => $plans,
            'user' => $user,
            'referralProfile' => $referralProfile,
            'referralBalancePaymentsEnabled' => (bool) Config::get('referrals.balance_payments_enabled', true),
        ]);
    }

    public function login(): void
    {
        $this->rememberWebReferral();
        if (Auth::user() !== null) {
            Web::redirect('/cabinet');
        }
        View::render('login', ['title' => 'Вход', 'botUsername' => Config::get('telegram.username')]);
    }

    public function telegramLogin(string $token): void
    {
        Web::noStore();
        $preview = $this->users->previewLoginToken($token);
        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'HEAD') {
            http_response_code($preview === null ? 404 : 200);
            return;
        }
        http_response_code($preview === null ? 404 : 200);
        View::render('telegram-login-confirm', [
            'title' => 'Подтверждение входа',
            'token' => $token,
            'preview' => $preview,
        ]);
    }

    public function confirmTelegramLogin(string $token): void
    {
        Web::noStore();
        Web::requireCsrf();
        $userId = $this->users->consumeLoginToken($token);
        if ($userId === null) {
            Web::flash('error', 'Ссылка входа недействительна или уже использована. Запросите новую в боте.');
            Web::redirect('/login');
        }
        Auth::loginUser($userId);
        Web::redirect('/cabinet');
    }

    public function emailLogin(): void
    {
        Web::requireCsrf();
        try {
            $userId = $this->emailAuth->authenticate(
                (string) ($_POST['email'] ?? ''),
                (string) ($_POST['password'] ?? ''),
                Web::ip(),
            );
        } catch (RateLimitExceeded $exception) {
            Web::tooManyRequests($exception->retryAfter());
        }
        if ($userId === null) {
            Web::flash('error', 'Неверный email или пароль.');
            Web::redirect('/login');
        }
        Auth::loginUser($userId);
        Web::redirect('/cabinet');
    }

    public function forgotPasswordForm(): void
    {
        if (Auth::user() !== null) {
            Web::redirect('/cabinet');
        }
        View::render('forgot-password', ['title' => 'Восстановление пароля']);
    }

    public function requestPasswordReset(): void
    {
        Web::requireCsrf();
        $email = mb_strtolower(trim((string) ($_POST['email'] ?? '')));
        $channel = (string) ($_POST['channel'] ?? 'email');
        try {
            $this->emailAuth->beginPasswordReset($email, $channel, Web::ip());
        } catch (RateLimitExceeded $exception) {
            Web::tooManyRequests($exception->retryAfter());
        } catch (\InvalidArgumentException $exception) {
            Web::flash('error', $exception->getMessage());
            Web::redirect('/password/forgot');
        } catch (\Throwable $exception) {
            Logger::warning('Password reset delivery unavailable', ['type' => $exception::class]);
        }
        Web::startSession();
        $_SESSION['_password_reset_email'] = $email;
        Web::flash('success', 'Если аккаунт найден и выбранный способ привязан, код уже отправлен. Он действует 15 минут.');
        Web::redirect('/password/reset');
    }

    public function resetPasswordForm(): void
    {
        if (Auth::user() !== null) {
            Web::redirect('/cabinet');
        }
        Web::startSession();
        View::render('reset-password', [
            'title' => 'Новый пароль',
            'email' => (string) ($_SESSION['_password_reset_email'] ?? ''),
        ]);
    }

    public function resetPassword(): void
    {
        Web::requireCsrf();
        $email = mb_strtolower(trim((string) ($_POST['email'] ?? '')));
        $password = (string) ($_POST['password'] ?? '');
        if (!hash_equals($password, (string) ($_POST['password_confirmation'] ?? ''))) {
            Web::flash('error', 'Пароли не совпадают.');
            Web::redirect('/password/reset');
        }
        try {
            $this->emailAuth->resetPassword($email, (string) ($_POST['code'] ?? ''), $password);
            Web::startSession();
            unset($_SESSION['_password_reset_email']);
            Web::clearOldInput();
            Web::flash('success', 'Пароль изменён. Теперь войдите с новым паролем.');
            Web::redirect('/login');
        } catch (\Throwable $exception) {
            Web::flash('error', $exception->getMessage());
            Web::redirect('/password/reset');
        }
    }

    public function registerForm(): void
    {
        $this->rememberWebReferral();
        if (Auth::user() !== null) {
            Web::redirect('/cabinet');
        }
        View::render('register', ['title' => 'Регистрация']);
    }

    public function register(): void
    {
        Web::requireCsrf();
        $email = mb_strtolower(trim((string) ($_POST['email'] ?? '')));
        $password = (string) ($_POST['password'] ?? '');
        if (!hash_equals($password, (string) ($_POST['password_confirmation'] ?? ''))) {
            Web::flash('error', 'Пароли не совпадают.');
            Web::redirect('/register');
        }
        try {
            $this->emailAuth->beginRegistration((string) ($_POST['name'] ?? ''), $email, $password, Web::ip());
        } catch (RateLimitExceeded $exception) {
            Web::tooManyRequests($exception->retryAfter());
        } catch (\InvalidArgumentException $exception) {
            Web::flash('error', $exception->getMessage());
            Web::redirect('/register');
        } catch (\Throwable $exception) {
            Logger::warning('Registration OTP delivery unavailable', ['type' => $exception::class]);
        }
        Web::startSession();
        $_SESSION['_verify_email'] = $email;
        Web::flash('success', 'Если адрес доступен для регистрации, код из 6 цифр уже отправлен.');
        Web::redirect('/register/verify');
    }

    public function verifyEmailForm(): void
    {
        Web::startSession();
        $email = (string) ($_SESSION['_verify_email'] ?? '');
        if ($email === '') {
            Web::redirect('/register');
        }
        View::render('verify-email', ['title' => 'Подтверждение email', 'email' => $email]);
    }

    public function verifyEmail(): void
    {
        Web::requireCsrf();
        Web::startSession();
        $email = (string) ($_SESSION['_verify_email'] ?? '');
        if ($email === '') {
            Web::redirect('/register');
        }
        try {
            $userId = $this->emailAuth->verifyRegistration($email, (string) ($_POST['code'] ?? ''));
            unset($_SESSION['_verify_email']);
            $pendingReferral = (string) ($_SESSION['_web_referral_start'] ?? '');
            if ($pendingReferral !== '') {
                $this->referrals->attribute($userId, $pendingReferral);
                unset($_SESSION['_web_referral_start']);
            }
            Auth::loginUser($userId);
            Web::flash('success', 'Email подтверждён. Добро пожаловать!');
            Web::redirect('/cabinet');
        } catch (\Throwable $exception) {
            Web::flash('error', $exception->getMessage());
            Web::redirect('/register/verify');
        }
    }

    public function logout(): void
    {
        Web::requireCsrf();
        Auth::logout();
        Web::redirect('/');
    }

    public function cabinet(): void
    {
        $user = Auth::requireUser();
        $pdo = Database::connection();
        $stmt = $pdo->prepare(
            'SELECT s.*, p.name AS plan_name, p.duration_days, p.price_rub, p.price_crypto,
                    p.crypto_asset, p.is_active AS plan_is_active, sn.display_name AS subscription_name,
                    p.device_addon_enabled,p.device_price_rub,p.device_price_crypto,
                    p.traffic_addon_enabled,p.traffic_package_gb,p.traffic_price_rub,p.traffic_price_crypto,
                    p.traffic_reset_enabled,p.traffic_reset_price_rub,p.traffic_reset_price_crypto,
                    p.auto_traffic_reset,p.traffic_reset_interval_days
             FROM subscriptions s
             JOIN plans p ON p.id=s.plan_id
             LEFT JOIN subscription_names sn ON sn.subscription_id=s.id AND sn.user_id=s.user_id
             WHERE s.user_id=? ORDER BY s.id DESC'
        );
        $stmt->execute([$user['id']]);
        $subscriptions = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $recurringPolicies = $this->recurringBilling->policiesForUser((int) $user['id']);
        foreach ($subscriptions as &$subscription) {
            $subscription['public_url'] = rtrim((string) Config::get('app.subscription_url'), '/') . '/s/' . $subscription['subscription_token'];
            $subscription['view_url'] = $subscription['public_url'] . '/view';
            $subscription['keys'] = [];
            if ((int) $subscription['show_keys'] === 1) {
                foreach ($this->subscriptionService->storedLinks((int) $subscription['id']) as $index => $key) {
                    $subscription['keys'][] = [
                        'name' => SubscriptionLinkNamer::displayName($key, $index + 1),
                        'value' => $key,
                    ];
                }
            }
            $periods = $this->planPeriods->forPlan((int) $subscription['plan_id'], PlanPeriodService::RENEWAL);
            $subscription['renewal_periods'] = $periods !== [] ? $periods : [PlanPeriodService::fallback([
                'id' => (int) $subscription['plan_id'],
                'duration_days' => $subscription['duration_days'],
                'price_rub' => $subscription['price_rub'],
                'price_crypto' => $subscription['price_crypto'],
                'crypto_asset' => $subscription['crypto_asset'],
            ], PlanPeriodService::RENEWAL)];
            $subscription['recurring_policy'] = $recurringPolicies[(int) $subscription['id']] ?? null;
        }
        unset($subscription);
        $orders = $pdo->prepare('SELECT o.*, p.name AS plan_name FROM orders o JOIN plans p ON p.id=o.plan_id WHERE o.user_id=? AND COALESCE(o.provider_payload,"") NOT LIKE "%legacy_import%" ORDER BY o.id DESC LIMIT 10');
        $orders->execute([$user['id']]);
        $deviceOrders = $pdo->prepare('SELECT * FROM device_upgrade_orders WHERE user_id=? ORDER BY created_at DESC LIMIT 10');
        $deviceOrders->execute([$user['id']]);
        $trafficAddonOrders = $pdo->prepare('SELECT * FROM traffic_addon_orders WHERE user_id=? ORDER BY created_at DESC LIMIT 20');
        $trafficAddonOrders->execute([$user['id']]);
        $renewalOrders = $pdo->prepare(
            'SELECT r.*,p.name plan_name FROM subscription_renewal_orders r
             JOIN plans p ON p.id=r.plan_id WHERE r.user_id=? ORDER BY r.created_at DESC LIMIT 10'
        );
        $renewalOrders->execute([$user['id']]);
        $catalogOrders = $pdo->prepare('SELECT o.*,p.name product_name FROM catalog_orders o JOIN catalog_products p ON p.code=o.product_code WHERE o.user_id=? ORDER BY o.created_at DESC LIMIT 10');
        $catalogOrders->execute([$user['id']]);
        $referralProfile = null;
        $referralStats = ['attracted' => 0, 'paid' => 0, 'earned' => 0.0];
        if ((bool) Config::get('referrals.enabled', true)) {
            $referralProfile = $this->referrals->ensureProfile((int) $user['id']);
            $referralStats = $this->referrals->summary((int) $user['id']);
        }
        Web::startSession();
        $promoOffer = null;
        $pendingPromoCode = trim((string) ($_SESSION['_pending_promo_code'] ?? ''));
        if ($pendingPromoCode !== '') {
            try {
                $promoOffer = $this->promoCodes->preview($user, $pendingPromoCode);
            } catch (\Throwable) {
                unset($_SESSION['_pending_promo_code']);
            }
        }
        $emailAccount = $this->emailAuth->accountForUser((int) $user['id']);
        $telegramLinkUrl = '';
        if ((int) $user['telegram_id'] < 1 && $emailAccount !== null) {
            try {
                $telegramLinkUrl = $this->users->createTelegramLink((int) $user['id'], (int) $user['auth_epoch']);
            } catch (\Throwable) {
                $telegramLinkUrl = '';
            }
        }
        View::render('cabinet', [
            'title' => 'Личный кабинет',
            'user' => $user,
            'subscriptions' => $subscriptions,
            'orders' => $orders->fetchAll(PDO::FETCH_ASSOC),
            'deviceOrders' => $deviceOrders->fetchAll(PDO::FETCH_ASSOC),
            'trafficAddonOrders' => $trafficAddonOrders->fetchAll(PDO::FETCH_ASSOC),
            'renewalOrders' => $renewalOrders->fetchAll(PDO::FETCH_ASSOC),
            'catalogOrders' => $catalogOrders->fetchAll(PDO::FETCH_ASSOC),
            'catalogProducts' => $this->catalog->products(true),
            'referralProfile' => $referralProfile,
            'referralStats' => $referralStats,
            'referralRules' => (string) Config::get('referrals.description', ''),
            'referralUrl' => $referralProfile ? 'https://t.me/' . ltrim((string) Config::get('telegram.username'), '@') . '?start=ref_' . $referralProfile['referral_code'] : '',
            'referralCabinetUrl' => $referralProfile ? rtrim((string) Config::get('app.cabinet_url'), '/') . '/?ref=' . rawurlencode((string) $referralProfile['referral_code']) : '',
            'promoOffer' => $promoOffer,
            'latestNews' => $this->broadcasts->latestForUser((int) $user['id'], 5),
            'emailAccount' => $emailAccount,
            'pendingProfileEmail' => (string) ($_SESSION['_profile_email_change'] ?? ''),
            'telegramLinkUrl' => $telegramLinkUrl,
            'recentAuthRequired' => !Auth::hasRecentUserAuthentication((int) $user['id']),
            'recurringPilotEnabled' => (bool) Config::get('recurring.enabled', false)
                && (bool) Config::get('recurring.zero_amount_binding_enabled', false)
                && strtolower((string) Config::get('recurring.provider', 'yookassa')) === 'yookassa',
            'recurringConsentVersion' => (string) Config::get('recurring.consent_version', ''),
        ]);
    }

    public function onboarding(string $subscriptionId): void
    {
        $user = Auth::requireUser();
        try {
            $state = $this->guidedActivation->stateFor(
                (int) $user['id'],
                (int) $subscriptionId,
                (string) ($_GET['client'] ?? ''),
            );
        } catch (\InvalidArgumentException $exception) {
            Web::flash('error', $exception->getMessage());
            Web::redirect('/cabinet/onboarding/' . (int) $subscriptionId);
        } catch (\Throwable) {
            http_response_code(404);
            exit('Подписка не найдена.');
        }
        Web::noStore();
        View::render('onboarding', [
            'title' => 'Подключение VPN',
            'user' => $user,
            'activation' => $state,
        ]);
    }

    public function newsMedia(string $filename): void
    {
        if (preg_match('/^[A-Za-z0-9_-]{20,40}\.(?:jpg|png|webp|mp4)$/', $filename) !== 1) {
            http_response_code(404);
            exit('Not found');
        }
        $path = (new \Vpn\Cabinet\Domain\NewsMediaStorage())->pathForServing($filename);
        if (!is_file($path)) {
            http_response_code(404);
            exit('Not found');
        }
        $extension = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));
        $contentType = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'mp4' => 'video/mp4'][$extension] ?? 'application/octet-stream';
        header('Content-Type: ' . $contentType);
        header('Content-Length: ' . (string) filesize($path));
        header('Cache-Control: public, max-age=31536000, immutable');
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
            readfile($path);
        }
    }

    public function requestProfileEmail(): void
    {
        $user = Auth::requireUser();
        Web::requireCsrf();
        $email = mb_strtolower(trim((string) ($_POST['email'] ?? '')));
        try {
            $this->ensureRecentUserAuthentication((int) $user['id']);
            $this->emailAuth->beginEmailChange((int) $user['id'], $email, true, Web::ip());
            Web::startSession();
            $_SESSION['_profile_email_change'] = $email;
            Web::clearOldInput();
            Web::flash('success', 'Код подтверждения отправлен на ' . $email . '.');
        } catch (RateLimitExceeded $exception) {
            Web::tooManyRequests($exception->retryAfter());
        } catch (\Throwable $exception) {
            Web::flash('error', $exception->getMessage());
        }
        Web::redirect('/cabinet#profile');
    }

    public function verifyProfileEmail(): void
    {
        $user = Auth::requireUser();
        Web::requireCsrf();
        Web::startSession();
        $email = (string) ($_SESSION['_profile_email_change'] ?? '');
        try {
            if ($email === '') {
                throw new RuntimeException('Сначала запросите код на новый email.');
            }
            $this->ensureRecentUserAuthentication((int) $user['id']);
            $this->emailAuth->verifyEmailChange((int) $user['id'], $email, (string) ($_POST['code'] ?? ''), true);
            Auth::refreshUserSession((int) $user['id']);
            unset($_SESSION['_profile_email_change']);
            Web::clearOldInput();
            Web::flash('success', 'Email кабинета подтверждён и сохранён.');
        } catch (\Throwable $exception) {
            Web::flash('error', $exception->getMessage());
        }
        Web::redirect('/cabinet#profile');
    }

    public function updateProfilePassword(): void
    {
        $user = Auth::requireUser();
        Web::requireCsrf();
        $newPassword = (string) ($_POST['new_password'] ?? '');
        try {
            if (!hash_equals($newPassword, (string) ($_POST['new_password_confirmation'] ?? ''))) {
                throw new RuntimeException('Подтверждение нового пароля не совпадает.');
            }
            $created = $this->emailAuth->changePassword(
                (int) $user['id'],
                (string) ($_POST['current_password'] ?? ''),
                $newPassword,
            );
            Auth::refreshUserSession((int) $user['id']);
            Web::clearOldInput();
            Web::flash('success', $created ? 'Пароль установлен. Теперь можно входить по email.' : 'Пароль изменён.');
        } catch (\Throwable $exception) {
            Web::flash('error', $exception->getMessage());
        }
        Web::redirect('/cabinet#profile');
    }

    public function updateSubscriptionName(string $subscriptionId): void
    {
        $user = Auth::requireUser();
        Web::requireCsrf();
        try {
            $name = $this->subscriptionNames->save(
                (int) $user['id'],
                (int) $subscriptionId,
                (string) ($_POST['subscription_name'] ?? '')
            );
            Web::flash('success', $name === null ? 'Название подписки сброшено.' : 'Название подписки сохранено.');
        } catch (\Throwable $exception) {
            Web::flash('error', $exception->getMessage());
        }
        Web::redirect('/cabinet#subscription-' . (int) $subscriptionId);
    }

    private function rememberWebReferral(): void
    {
        $code = trim((string) ($_GET['ref'] ?? ''));
        if (preg_match('/^[A-Za-z0-9_-]{3,32}$/', $code) !== 1) {
            return;
        }
        Web::startSession();
        $_SESSION['_web_referral_start'] = 'ref_' . $code;
    }

    public function redeemPromoCode(): void
    {
        $user = Auth::requireUser();
        Web::requireCsrf();
        Web::startSession();
        $action = trim((string) ($_POST['promo_action'] ?? ''));
        if ($action === 'cancel') {
            unset($_SESSION['_pending_promo_code']);
            Web::redirect('/cabinet#promo-code');
        }
        $code = trim((string) ($_POST['promo_code'] ?? ($_SESSION['_pending_promo_code'] ?? '')));
        try {
            $offer = $this->promoCodes->preview($user, $code);
            if ($action === '' && $offer['subscriptions'] !== []) {
                $_SESSION['_pending_promo_code'] = (string) $offer['code'];
                Web::flash('warning', 'У вас уже есть подписка этого тарифа. Выберите продление существующей или выпуск новой.');
                Web::redirect('/cabinet#promo-code');
            }
            $subscriptionId = null;
            if (preg_match('/^extend:(\d+)$/', $action, $match)) {
                $action = 'extend';
                $subscriptionId = (int) $match[1];
            } elseif ($action === '') {
                $action = 'new';
            }
            $subscription = $this->promoCodes->redeem($user, $code, $action, $subscriptionId);
            unset($_SESSION['_pending_promo_code']);
            if (($subscription['promo_action'] ?? '') === 'extend') {
                $name = trim((string) ($subscription['display_name'] ?? '')) ?: (string) $subscription['plan_name'];
                Web::flash('success', 'Промокод активирован. Подписка «' . $name . '» продлена до ' . date('d.m.Y H:i', strtotime((string) $subscription['expires_at'])) . '.');
            } else {
                Web::flash('success', 'Промокод активирован. Новая подписка тарифа «' . $subscription['plan_name'] . '» уже доступна.');
            }
        } catch (\Throwable $exception) {
            Web::flash('error', $exception->getMessage());
        }
        Web::redirect('/cabinet#promo-code');
    }

    public function checkout(string $planId, string $provider): void
    {
        $user = Auth::requireUser();
        Web::requireCsrf();
        try {
            $order = $this->payments->createOrder($user, (int) $planId, $provider, (string) ($_POST['period_key'] ?? ''));
            if ($provider === 'referral_balance') {
                Web::flash('success', 'Тариф оплачен с реферального баланса. Доступ уже создаётся.');
            } elseif ($provider === 'free') {
                Web::flash('success', 'Бесплатный тариф подключён. Доступ уже создаётся.');
            }
            Web::redirect((string) $order['payment_url']);
        } catch (\Throwable $exception) {
            Web::flash('error', $exception->getMessage());
            Web::redirect('/#plans');
        }
    }

    public function checkoutDeviceUpgrade(string $subscriptionId, string $provider): void
    {
        $user = Auth::requireUser();
        Web::requireCsrf();
        try {
            $order = $this->deviceUpgrades->create($user, (int) $subscriptionId, (int) ($_POST['quantity'] ?? 1), $provider);
            Web::redirect((string) $order['payment_url']);
        } catch (\Throwable $exception) {
            Web::flash('error', $exception->getMessage());
            Web::redirect('/cabinet#subscriptions');
        }
    }

    public function checkoutTrafficAddon(string $subscriptionId, string $provider): void
    {
        $user = Auth::requireUser();
        Web::requireCsrf();
        try {
            $order = $this->trafficAddons->create(
                $user,
                (int) $subscriptionId,
                TrafficAddonService::TRAFFIC,
                (int) ($_POST['quantity'] ?? 1),
                $provider,
            );
            Web::redirect((string) $order['payment_url']);
        } catch (\Throwable $exception) {
            Web::flash('error', $exception->getMessage());
            Web::redirect('/cabinet#subscription-' . (int) $subscriptionId);
        }
    }

    public function checkoutTrafficReset(string $subscriptionId, string $provider): void
    {
        $user = Auth::requireUser();
        Web::requireCsrf();
        try {
            $order = $this->trafficAddons->create($user, (int) $subscriptionId, TrafficAddonService::RESET, 1, $provider);
            Web::redirect((string) $order['payment_url']);
        } catch (\Throwable $exception) {
            Web::flash('error', $exception->getMessage());
            Web::redirect('/cabinet#subscription-' . (int) $subscriptionId);
        }
    }

    public function checkoutSubscriptionRenewal(string $subscriptionId, string $provider): void
    {
        $user = Auth::requireUser();
        Web::requireCsrf();
        try {
            $order = $this->subscriptionRenewals->create($user, (int) $subscriptionId, $provider, (string) ($_POST['period_key'] ?? ''));
            if ($provider === 'free') {
                Web::flash('success', 'Подписка бесплатно продлена. Новый срок уже применён.');
            }
            Web::redirect((string) $order['payment_url']);
        } catch (\Throwable $exception) {
            Web::flash('error', $exception->getMessage());
            Web::redirect('/cabinet#subscription-' . (int) $subscriptionId);
        }
    }

    public function beginAutoRenew(string $subscriptionId): void
    {
        $user = Auth::requireUser();
        Web::requireCsrf();
        try {
            $mandate = $this->recurringBilling->beginMandate(
                $user,
                (int) $subscriptionId,
                (string) ($_POST['period_key'] ?? ''),
                (string) ($_POST['consent_version'] ?? ''),
                (string) ($_POST['consent_accepted'] ?? '') === '1',
            );
            Web::redirect((string) $mandate['confirmation_url']);
        } catch (\Throwable $exception) {
            Web::flash('error', $exception->getMessage());
            Web::redirect('/cabinet#subscription-' . (int) $subscriptionId);
        }
    }

    public function autoRenewReturn(): void
    {
        $user = Auth::requireUser();
        try {
            $active = $this->recurringBilling->confirmMandateForUser(
                (int) $user['id'],
                (string) ($_GET['mandate'] ?? ''),
            );
            Web::flash(
                $active ? 'success' : 'error',
                $active
                    ? 'Автопродление подключено. Управлять им можно в карточке подписки.'
                    : 'ЮKassa ещё не подтвердила привязку. Обновите кабинет после завершения проверки.',
            );
        } catch (\Throwable $exception) {
            Web::flash('error', $exception->getMessage());
        }
        Web::redirect('/cabinet#subscriptions');
    }

    public function disableAutoRenew(string $subscriptionId): void
    {
        $user = Auth::requireUser();
        Web::requireCsrf();
        try {
            $this->recurringBilling->disableForUser((int) $user['id'], (int) $subscriptionId);
            Web::flash('success', 'Автопродление отключено. Новые списания выполняться не будут.');
        } catch (\Throwable $exception) {
            Web::flash('error', $exception->getMessage());
        }
        Web::redirect('/cabinet#subscription-' . (int) $subscriptionId);
    }

    public function checkoutCatalog(string $code, string $provider): void
    {
        $user = Auth::requireUser();
        Web::requireCsrf();
        try {
            $order = $this->catalog->createOrder($user, $code, $provider);
            Web::redirect((string) $order['payment_url']);
        } catch (\Throwable $exception) {
            Web::flash('error', $exception->getMessage());
            Web::redirect('/cabinet#catalog');
        }
    }

    public function paymentSuccess(): void
    {
        $user = Auth::requireUser();
        $publicId = (string) ($_GET['order'] ?? '');
        $order = null;
        if ($publicId !== '') {
            $stmt = Database::connection()->prepare(
                'SELECT o.*,p.name AS plan_name,s.id subscription_id,s.status subscription_status
                 FROM orders o JOIN plans p ON p.id=o.plan_id
                 LEFT JOIN subscriptions s ON s.source_order_id=o.id
                 WHERE o.public_id=? AND o.user_id=?'
            );
            $stmt->execute([$publicId, $user['id']]);
            $order = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        View::render('payment-success', ['title' => 'Статус оплаты', 'user' => $user, 'order' => $order]);
    }

    public function support(): void
    {
        $user = Auth::requireUser();
        $stmt = Database::connection()->prepare(
            'SELECT t.*,
                    (SELECT COUNT(*) FROM ticket_messages m
                     LEFT JOIN ticket_read_state rs ON rs.ticket_id=m.ticket_id
                     WHERE m.ticket_id=t.id AND m.sender_type!="user" AND m.id>COALESCE(rs.user_read_message_id,0)) unread_count
             FROM tickets t WHERE t.user_id=? ORDER BY t.last_message_at DESC'
        );
        $stmt->execute([$user['id']]);
        $faqCategories = $this->faq->categories(true);
        $faqItems = [];
        foreach ($this->faq->items(null, true) as $item) {
            $faqItems[$item['category_code']][] = $item;
        }
        View::render('support/index', [
            'title' => 'Поддержка',
            'user' => $user,
            'tickets' => $stmt->fetchAll(PDO::FETCH_ASSOC),
            'faqCategories' => $faqCategories,
            'faqItems' => $faqItems,
        ]);
    }

    public function createTicket(): void
    {
        $user = Auth::requireUser();
        Web::requireCsrf();
        try {
            $ticket = $this->tickets->create($user, (string) ($_POST['message'] ?? ''));
            Web::redirect('/support/' . $ticket['id']);
        } catch (RateLimitExceeded $exception) {
            Web::tooManyRequests($exception->retryAfter());
        } catch (\Throwable $exception) {
            Web::flash('error', $exception->getMessage());
            Web::redirect('/support');
        }
    }

    public function ticket(string $id): void
    {
        $user = Auth::requireUser();
        $ticket = $this->ownedTicket((int) $id, (int) $user['id']);
        $page = $this->tickets->messagePage((int) $ticket['id']);
        $this->tickets->markRead((int) $ticket['id'], 'user', $page['after_cursor']);
        View::render('support/show', [
            'title' => 'Обращение #' . $ticket['public_id'],
            'user' => $user,
            'ticket' => $ticket,
            'messages' => $page['messages'],
            'messagePage' => $page,
        ]);
    }

    public function replyTicket(string $id): void
    {
        $user = Auth::requireUser();
        Web::requireCsrf();
        $ticket = $this->ownedTicket((int) $id, (int) $user['id']);
        try {
            $this->tickets->addUserMessage(
                $ticket,
                $user,
                (string) ($_POST['message'] ?? ''),
                null,
                max(0, (int) ($_POST['reply_to_message_id'] ?? 0)),
                max(0, (int) ($_POST['ticket_version'] ?? -1)),
            );
            $fresh = $this->tickets->find((int) $ticket['id']) ?? $ticket;
            if ($this->wantsJson()) {
                Web::json(['ok' => true, 'version' => (int) ($fresh['version'] ?? 0)]);
            }
            Web::flash('success', 'Сообщение отправлено.');
        } catch (TicketConflict $exception) {
            if ($this->wantsJson()) {
                $fresh = $this->tickets->find((int) $id);
                Web::json(['ok' => false, 'error' => $exception->getMessage(), 'version' => (int) ($fresh['version'] ?? 0)], 409);
            }
            http_response_code(409);
            Web::flash('error', $exception->getMessage());
            $this->ticket($id);
            return;
        } catch (RateLimitExceeded $exception) {
            if ($this->wantsJson()) {
                header('Retry-After: ' . (string) $exception->retryAfter());
                Web::json(['ok' => false, 'error' => $exception->getMessage(), 'retry_after' => $exception->retryAfter()], 429);
            }
            Web::tooManyRequests($exception->retryAfter());
        } catch (\Throwable $exception) {
            if ($this->wantsJson()) {
                Web::json(['ok' => false, 'error' => $exception->getMessage()], 422);
            }
            Web::flash('error', $exception->getMessage());
        }
        Web::redirect('/support/' . $ticket['id']);
    }

    public function ticketMessages(string $id): void
    {
        $user = Auth::requireUser();
        $ticket = $this->ownedTicket((int) $id, (int) $user['id']);
        $page = $this->tickets->messagePage(
            (int) $ticket['id'],
            max(0, (int) ($_GET['before'] ?? 0)) ?: null,
            max(0, (int) ($_GET['after'] ?? 0)) ?: null,
            max(1, (int) ($_GET['limit'] ?? TicketService::DEFAULT_HISTORY_PAGE)),
        );
        $messages = $this->serializeMessages($page['messages']);
        $this->tickets->markRead((int) $ticket['id'], 'user', $page['after_cursor']);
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

    public function instructions(): void
    {
        $user = Auth::requireUser();
        $rows = Database::connection()->query('SELECT * FROM instructions WHERE is_active=1 ORDER BY sort_order,id')->fetchAll(PDO::FETCH_ASSOC);
        View::render('instructions/index', ['title' => 'Инструкции', 'user' => $user, 'instructions' => $rows]);
    }

    public function instruction(string $slug): void
    {
        $user = Auth::requireUser();
        $stmt = Database::connection()->prepare('SELECT * FROM instructions WHERE slug=? AND is_active=1');
        $stmt->execute([$slug]);
        $instruction = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$instruction) {
            http_response_code(404);
            exit('Инструкция не найдена');
        }
        View::render('instructions/show', ['title' => $instruction['title'], 'user' => $user, 'instruction' => $instruction]);
    }

    private function ensureRecentUserAuthentication(int $userId): void
    {
        if (Auth::hasRecentUserAuthentication($userId)) {
            return;
        }
        $this->emailAuth->reauthenticate(
            $userId,
            (string) ($_POST['current_password'] ?? ''),
            Web::ip(),
        );
        Auth::markUserReauthenticated($userId);
    }

    private function ownedTicket(int $id, int $userId): array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM tickets WHERE id=? AND user_id=?');
        $stmt->execute([$id, $userId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Обращение не найдено');
    }

    private function serializeMessages(array $messages): array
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
}
