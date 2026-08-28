<?php

use Vpn\Cabinet\Core\Auth;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Web;
use Vpn\Cabinet\Domain\ReferralService;
use Vpn\Cabinet\Domain\TicketService;
use Vpn\Cabinet\Release\ReleaseIdentity;

$currentPath = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/admin'), PHP_URL_PATH) ?: '/admin';
$activeLink = static fn (string $path): string => ($currentPath === $path || ($path !== '/admin' && str_starts_with($currentPath, $path . '/'))) ? ' active' : '';
$adminName = trim((string) ($admin['display_name'] ?? ''));
$adminInitials = mb_strtoupper(mb_substr($adminName !== '' ? $adminName : 'А', 0, 2));
$ticketUnreadCount = Auth::canAdmin('support', $admin) ? (new TicketService())->unreadForAdmin() : 0;
$pendingWithdrawalCount = 0;
if (Auth::canAdmin('marketing', $admin)) {
    try {
        $pendingWithdrawalCount = (new ReferralService())->pendingWithdrawalCount();
    } catch (Throwable) {
        $pendingWithdrawalCount = 0;
    }
}
$pendingWithdrawalLabel = $pendingWithdrawalCount > 99 ? '99+' : (string) $pendingWithdrawalCount;
$version = ReleaseIdentity::current()->appVersion();
$contextLabel = 'Обзор';
foreach ([
    '/admin/users' => 'Клиенты и продажи',
    '/admin/orders' => 'Клиенты и продажи',
    '/admin/finance' => 'Финансы',
    '/admin/product-funnel' => 'Обзор',
    '/admin/plans' => 'Клиенты и продажи',
    '/admin/catalog' => 'Клиенты и продажи',
    '/admin/servers' => 'DNS‑инфраструктура',
    '/admin/nodes' => 'DNS‑инфраструктура',
    '/admin/subscription-notices' => 'DNS‑инфраструктура',
    '/admin/subscription-formats' => 'DNS‑инфраструктура',
    '/admin/tickets' => 'Поддержка',
    '/admin/support-faq' => 'Поддержка',
    '/admin/templates' => 'Поддержка',
    '/admin/instructions' => 'Поддержка',
    '/admin/broadcasts' => 'Маркетинг и бот',
    '/admin/promotions' => 'Маркетинг и бот',
    '/admin/promo-codes' => 'Маркетинг и бот',
    '/admin/bot-menu' => 'Маркетинг и бот',
    '/admin/bot-settings' => 'Маркетинг и бот',
    '/admin/settings' => 'Управление',
    '/admin/updates' => 'Управление',
    '/admin/staff' => 'Управление',
    '/admin/audit' => 'Управление',
    '/admin/security' => 'Профиль',
    '/admin/profile' => 'Профиль',
] as $prefix => $label) {
    if ($currentPath === $prefix || str_starts_with($currentPath, $prefix . '/')) {
        $contextLabel = $label;
        break;
    }
}
?>
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="theme-color" content="#080e18">
    <title><?= Web::escape($title ?? 'Админка') ?> — <?= Web::escape(Config::get('app.name')) ?></title>
    <link rel="icon" type="image/png" sizes="128x128" href="/assets/images/signal-mark.png?v=<?= Web::escape($version) ?>">
    <link rel="apple-touch-icon" href="/assets/images/signal-mark.png?v=<?= Web::escape($version) ?>">
    <link rel="stylesheet" href="/assets/icons/phosphor.css?v=2.1.2">
    <link rel="stylesheet" href="/assets/admin.css?v=<?= Web::escape($version) ?>">
</head>
<body class="admin-surface">
<div class="admin-shell">
    <aside class="sidebar" id="admin-sidebar">
        <a class="admin-brand" href="/admin">
            <img class="admin-brand-image" src="/assets/images/signal-mark.png?v=<?= Web::escape($version) ?>" alt="" width="38" height="38">
            <span class="admin-brand-copy"><strong><?= Web::escape(Config::get('app.name')) ?></strong><small>CONTROL CENTER</small></span>
        </a>
        <nav aria-label="Разделы админ-панели">
            <?php if (Auth::canAdmin('dashboard', $admin)): ?>
                <div class="nav-group">
                    <span class="nav-label">Обзор</span>
                    <a class="<?= trim($activeLink('/admin')) ?>" href="/admin"><span class="nav-link-icon" aria-hidden="true"><i class="ph ph-gauge"></i></span><span>Главная</span></a>
                    <a class="<?= trim($activeLink('/admin/product-funnel')) ?>" href="/admin/product-funnel"><span class="nav-link-icon" aria-hidden="true"><i class="ph ph-funnel"></i></span><span>Активация</span></a>
                </div>
            <?php endif; ?>

            <?php if (Auth::canAdmin('users', $admin) || Auth::canAdmin('payments', $admin) || Auth::canAdmin('finance', $admin) || Auth::canAdmin('vpn', $admin) || Auth::canAdmin('marketing', $admin)): ?>
                <div class="nav-group">
                    <span class="nav-label">Клиенты и продажи</span>
                    <?php if (Auth::canAdmin('users', $admin)): ?><a class="<?= trim($activeLink('/admin/users')) ?>" href="/admin/users"><span class="nav-link-icon" aria-hidden="true"><i class="ph ph-users"></i></span><span>Клиенты</span></a><?php endif; ?>
                    <?php if (Auth::canAdmin('payments', $admin)): ?><a class="<?= trim($activeLink('/admin/orders')) ?>" href="/admin/orders"><span class="nav-link-icon" aria-hidden="true"><i class="ph ph-credit-card"></i></span><span>Платежи</span></a><?php endif; ?>
                    <?php if (Auth::canAdmin('finance', $admin)): ?><a class="<?= trim($activeLink('/admin/finance')) ?>" href="/admin/finance"><span class="nav-link-icon" aria-hidden="true"><i class="ph ph-chart-line-up"></i></span><span>Финансы</span></a><?php endif; ?>
                    <?php if (Auth::canAdmin('vpn', $admin)): ?><a class="<?= trim($activeLink('/admin/plans')) ?>" href="/admin/plans"><span class="nav-link-icon" aria-hidden="true"><i class="ph ph-ticket"></i></span><span>Тарифы</span></a><?php endif; ?>
                    <?php if (Auth::canAdmin('marketing', $admin)): ?><a class="<?= trim($activeLink('/admin/catalog')) ?>" href="/admin/catalog"><span class="nav-link-icon" aria-hidden="true"><i class="ph ph-shopping-bag"></i></span><span>Товары и услуги</span></a><?php endif; ?>
                </div>
            <?php endif; ?>

            <?php if (Auth::canAdmin('vpn', $admin)): ?>
                <div class="nav-group">
                    <span class="nav-label">DNS‑инфраструктура</span>
                    <a class="<?= trim($activeLink('/admin/servers')) ?>" href="/admin/servers"><span class="nav-link-icon" aria-hidden="true"><i class="ph ph-database"></i></span><span>Серверы</span></a>
                    <a class="<?= trim($activeLink('/admin/nodes')) ?>" href="/admin/nodes"><span class="nav-link-icon" aria-hidden="true"><i class="ph ph-tree-structure"></i></span><span>Узлы 3X‑UI</span></a>
                    <a class="<?= trim($activeLink('/admin/subscription-notices')) ?>" href="/admin/subscription-notices"><span class="nav-link-icon" aria-hidden="true"><i class="ph ph-note-pencil"></i></span><span>Примечания подписки</span></a>
                    <a class="<?= trim($activeLink('/admin/subscription-formats')) ?>" href="/admin/subscription-formats"><span class="nav-link-icon" aria-hidden="true"><i class="ph ph-file-code"></i></span><span>Форматы подписки</span></a>
                </div>
            <?php endif; ?>

            <?php if (Auth::canAdmin('support', $admin) || Auth::canAdmin('content', $admin)): ?>
                <div class="nav-group">
                    <span class="nav-label">Поддержка</span>
                    <?php if (Auth::canAdmin('support', $admin)): ?>
                        <a class="<?= trim($activeLink('/admin/tickets')) ?>" href="/admin/tickets"><span class="nav-link-icon" aria-hidden="true"><i class="ph ph-chats-circle"></i></span><span>Диалоги</span><?php if ($ticketUnreadCount > 0): ?><span class="nav-ticket-badge"><?= $ticketUnreadCount ?></span><?php endif; ?></a>
                        <a class="<?= trim($activeLink('/admin/support-faq')) ?>" href="/admin/support-faq"><span class="nav-link-icon" aria-hidden="true"><i class="ph ph-question"></i></span><span>Вопросы и ответы</span></a>
                        <a class="<?= trim($activeLink('/admin/templates')) ?>" href="/admin/templates"><span class="nav-link-icon" aria-hidden="true"><i class="ph ph-note"></i></span><span>Шаблоны ответов</span></a>
                    <?php endif; ?>
                    <?php if (Auth::canAdmin('content', $admin)): ?><a class="<?= trim($activeLink('/admin/instructions')) ?>" href="/admin/instructions"><span class="nav-link-icon" aria-hidden="true"><i class="ph ph-book-open-text"></i></span><span>Инструкции</span></a><?php endif; ?>
                </div>
            <?php endif; ?>

            <?php if (Auth::canAdmin('marketing', $admin) || Auth::canAdmin('content', $admin)): ?>
                <div class="nav-group">
                    <span class="nav-label">Маркетинг и бот</span>
                    <?php if (Auth::canAdmin('content', $admin)): ?>
                        <a class="<?= trim($activeLink('/admin/broadcasts')) ?>" href="/admin/broadcasts"><span class="nav-link-icon" aria-hidden="true"><i class="ph ph-paper-plane-tilt"></i></span><span>Рассылки</span></a>
                        <a class="<?= trim($activeLink('/admin/bot-menu')) ?>" href="/admin/bot-menu"><span class="nav-link-icon" aria-hidden="true"><i class="ph ph-robot"></i></span><span>Меню бота</span></a>
                        <a class="<?= trim($activeLink('/admin/bot-settings')) ?>" href="/admin/bot-settings"><span class="nav-link-icon" aria-hidden="true"><i class="ph ph-sliders-horizontal"></i></span><span>Настройки бота</span></a>
                    <?php endif; ?>
                    <?php if (Auth::canAdmin('marketing', $admin)): ?>
                        <a class="<?= trim($activeLink('/admin/promotions')) ?>" href="/admin/promotions"><span class="nav-link-icon" aria-hidden="true"><i class="ph ph-users-three"></i></span><span>Партнёрская программа</span><?php if ($pendingWithdrawalCount > 0): ?><span class="nav-referral-badge" aria-label="Новых заявок на вывод: <?= $pendingWithdrawalCount ?>" title="Новые заявки на вывод"><i class="ph ph-bell-ringing" aria-hidden="true"></i><b><?= Web::escape($pendingWithdrawalLabel) ?></b></span><?php endif; ?></a>
                        <a class="<?= trim($activeLink('/admin/promo-codes')) ?>" href="/admin/promo-codes"><span class="nav-link-icon" aria-hidden="true"><i class="ph ph-percent"></i></span><span>Промокоды</span></a>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <?php if (Auth::canAdmin('system', $admin) || Auth::canAdmin('staff', $admin) || Auth::canAdmin('audit', $admin)): ?>
                <div class="nav-group">
                    <span class="nav-label">Управление</span>
                    <?php if (Auth::canAdmin('system', $admin)): ?>
                        <a class="<?= trim($activeLink('/admin/settings')) ?>" href="/admin/settings"><span class="nav-link-icon" aria-hidden="true"><i class="ph ph-gear-six"></i></span><span>Настройки</span></a>
                        <?php if (($admin['role'] ?? '') === 'owner'): ?><a class="<?= trim($activeLink('/admin/backups')) ?>" href="/admin/backups"><span class="nav-link-icon" aria-hidden="true"><i class="ph ph-archive"></i></span><span>Бекапы и перенос</span></a><?php endif; ?>
                        <a class="<?= trim($activeLink('/admin/updates')) ?>" href="/admin/updates"><span class="nav-link-icon" aria-hidden="true"><i class="ph ph-arrow-circle-up"></i></span><span>Обновления</span></a>
                    <?php endif; ?>
                    <?php if (Auth::canAdmin('staff', $admin)): ?><a class="<?= trim($activeLink('/admin/staff')) ?>" href="/admin/staff"><span class="nav-link-icon" aria-hidden="true"><i class="ph ph-shield-check"></i></span><span>Роли и доступы</span></a><?php endif; ?>
                    <?php if (Auth::canAdmin('audit', $admin)): ?><a class="<?= trim($activeLink('/admin/audit')) ?>" href="/admin/audit"><span class="nav-link-icon" aria-hidden="true"><i class="ph ph-list-magnifying-glass"></i></span><span>Журнал безопасности</span></a><?php endif; ?>
                </div>
            <?php endif; ?>
            <div class="nav-group">
                <span class="nav-label">Аккаунт</span>
                <a class="<?= trim($activeLink('/admin/security')) ?>" href="/admin/security"><span class="nav-link-icon" aria-hidden="true"><i class="ph ph-lock-key"></i></span><span>Сессии и 2FA</span></a>
            </div>
        </nav>
        <div class="sidebar-footer"><span>DNS Cabinet</span><strong>v<?= Web::escape($version) ?></strong></div>
    </aside>

    <button class="admin-nav-backdrop" type="button" data-admin-nav-close aria-label="Закрыть меню"></button>
    <div class="main">
        <header class="topbar">
            <div class="topbar-start">
                <button class="admin-nav-toggle" type="button" data-admin-nav-toggle aria-controls="admin-sidebar" aria-expanded="false" aria-label="Открыть меню"><i class="ph ph-list" aria-hidden="true"></i></button>
                <a class="topbar-mobile-brand" href="/admin"><img src="/assets/images/signal-mark.png?v=<?= Web::escape($version) ?>" alt="" width="28" height="28"><span><?= Web::escape(Config::get('app.name')) ?></span></a>
                <span class="topbar-context"><i></i><span><?= Web::escape($contextLabel) ?></span><b>/</b><strong><?= Web::escape($title ?? '') ?></strong></span>
            </div>
            <div class="topbar-account">
                <?php if ($pendingWithdrawalCount > 0): ?><a class="topbar-referral-alert" href="/admin/promotions#withdrawals" aria-label="Открыть заявки на вывод. Новых заявок: <?= $pendingWithdrawalCount ?>" title="Новые заявки на вывод"><i class="ph ph-bell-ringing" aria-hidden="true"></i><span><?= Web::escape($pendingWithdrawalLabel) ?></span></a><?php endif; ?>
                <span class="topbar-date"><?= date('d.m.Y') ?></span>
                <a class="topbar-profile-link" href="/admin/profile" title="Открыть профиль"><span class="admin-avatar"><?= Web::escape($adminInitials) ?></span><span><?= Web::escape($adminName) ?></span></a>
                <form method="post" action="/admin/logout"><input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><button class="button secondary small">Выйти</button></form>
            </div>
        </header>
        <div class="content">
            <?php foreach ($flashes as $flash): ?><div class="flash <?= Web::escape($flash['type']) ?>"><?= Web::escape($flash['message']) ?></div><?php endforeach; ?>
            <?= $content ?>
        </div>
    </div>
</div>
<script defer src="/assets/admin-ui.js?v=<?= Web::escape($version) ?>"></script>
<script defer src="/assets/tickets.js?v=<?= Web::escape($version) ?>"></script>
<script defer src="/assets/bot-menu-editor.js?v=<?= Web::escape($version) ?>"></script>
<script defer src="/assets/plan-periods.js?v=<?= Web::escape($version) ?>"></script>
</body>
</html>
