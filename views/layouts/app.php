<?php
use Vpn\Cabinet\Core\Auth;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Web;
use Vpn\Cabinet\Domain\TicketService;
use Vpn\Cabinet\Release\ReleaseIdentity;
$currentUser = $user ?? Auth::user();
$ticketUnreadCount = $currentUser ? (new TicketService())->unreadForUser((int) $currentUser['id']) : 0;
$aboutEnabled = (bool) Config::get('about.enabled', false);
$appVersion = ReleaseIdentity::current()->appVersion();
?>
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="theme-color" content="#0b1220">
    <title><?= Web::escape($title ?? Config::get('app.name')) ?> — <?= Web::escape(Config::get('app.name')) ?></title>
    <link rel="icon" type="image/png" sizes="128x128" href="/assets/images/signal-mark.png">
    <link rel="apple-touch-icon" href="/assets/images/signal-mark.png">
    <link rel="stylesheet" href="/assets/icons/phosphor.css?v=2.1.2">
    <link rel="stylesheet" href="/assets/app.css?v=<?= Web::escape($appVersion) ?>">
</head>
<body class="app-surface">
<header class="site-header">
    <div class="container header-inner">
        <a class="brand" href="/"><img class="brand-mark-image" src="/assets/images/signal-mark.png" alt="" width="34" height="34"><span><?= Web::escape(Config::get('app.name')) ?></span></a>
        <nav aria-label="Основное меню">
            <a href="/#plans">Тарифы</a>
            <?php if ($aboutEnabled): ?><a href="/#about">О нас</a><?php endif; ?>
            <?php if ($currentUser): ?>
                <a href="/instructions">Инструкции</a><a href="/support" class="support-nav-link">Поддержка<?php if ($ticketUnreadCount > 0): ?><span class="nav-ticket-badge"><i class="ph ph-chat-circle-dots" aria-hidden="true"></i> <?= $ticketUnreadCount ?></span><?php endif; ?></a>
                <a class="button small" href="/cabinet">Кабинет</a>
                <form class="header-logout" method="post" action="/logout"><input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><button class="button secondary small" type="submit">Выйти</button></form>
            <?php else: ?>
                <a class="button small" href="/login">Войти</a>
            <?php endif; ?>
        </nav>
    </div>
</header>
<main>
    <?php if ($flashes): ?><div class="container"><?php foreach ($flashes as $flash): ?>
        <div class="flash <?= Web::escape($flash['type']) ?>"><?= Web::escape($flash['message']) ?></div>
    <?php endforeach; ?></div><?php endif; ?>
    <?= $content ?>
</main>
<footer class="site-footer"><div class="container"><span class="brand"><img class="brand-mark-image" src="/assets/images/signal-mark.png" alt="" width="34" height="34"><?= Web::escape(Config::get('app.name')) ?></span></div></footer>
<script defer src="/assets/tickets.js?v=<?= Web::escape($appVersion) ?>"></script>
<script defer src="/assets/subscription.js?v=<?= Web::escape($appVersion) ?>"></script>
</body>
</html>
