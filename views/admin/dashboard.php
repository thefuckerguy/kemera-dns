<?php
use Vpn\Cabinet\Core\Web;

$statusLabel = static fn (string $status): string => match ($status) {
    'paid' => 'Оплачено',
    'pending' => 'Ожидает оплаты',
    'creating', 'processing', 'provisioning' => 'Выполняется',
    'canceled' => 'Отменён',
    'failed', 'error' => 'Ошибка',
    default => $status,
};
$finance = $finance ?? ['operation_count' => 0, 'currencies' => [], 'kinds' => []];
$recentOperations = $recentOperations ?? [];
$health = $health ?? ['status' => 'unknown', 'ready' => false, 'checks' => []];
$externalHealth = $externalHealth ?? [
    'nodes' => ['status' => 'unknown', 'message' => 'Нет данных проверки.'],
    'payment_gateways' => ['status' => 'unknown', 'message' => 'Нет данных проверки.'],
];
$formatMoney = static function (float $amount, string $currency): string {
    $formatted = number_format($amount, $currency === 'RUB' ? 2 : 8, ',', ' ');
    if ($currency !== 'RUB') {
        $formatted = rtrim(rtrim($formatted, '0'), ',');
    }
    return $formatted . ' ' . $currency;
};
$healthMeta = static fn (string $status): array => match ($status) {
    'healthy' => ['label' => 'Исправно', 'class' => 'healthy', 'icon' => 'ph-check-circle'],
    'degraded' => ['label' => 'Ограниченно', 'class' => 'degraded', 'icon' => 'ph-warning-circle'],
    'failed' => ['label' => 'Сбой', 'class' => 'failed', 'icon' => 'ph-x-circle'],
    default => ['label' => 'Неизвестно', 'class' => 'unknown', 'icon' => 'ph-question'],
};
$serviceItems = [
    ['href' => '/health/ready', 'icon' => 'ph-layout', 'title' => 'Readiness приложения', 'check' => ['status' => $health['status'], 'message' => $health['ready'] ? 'Все критичные локальные проверки пройдены.' : 'Одна или несколько проверок требуют внимания.']],
    ['href' => '/admin/jobs', 'icon' => 'ph-heartbeat', 'title' => 'Cron heartbeat', 'check' => $health['checks']['cron'] ?? ['status' => 'unknown', 'message' => 'Нет данных.']],
    ['href' => '/admin/jobs', 'icon' => 'ph-queue', 'title' => 'Очередь заданий', 'check' => $health['checks']['queue'] ?? ['status' => 'unknown', 'message' => 'Нет данных.']],
    ['href' => '/admin/settings', 'icon' => 'ph-hard-drives', 'title' => 'Локальное хранилище', 'check' => $health['checks']['storage'] ?? ['status' => 'unknown', 'message' => 'Нет данных.']],
    ['href' => '/admin/nodes', 'icon' => 'ph-tree-structure', 'title' => 'Узлы 3X‑UI', 'check' => $externalHealth['nodes']],
    ['href' => '/admin/settings#settings-payments', 'icon' => 'ph-credit-card', 'title' => 'Платёжные шлюзы', 'check' => $externalHealth['payment_gateways']],
];
?>
<header class="night-dashboard-head">
    <div>
        <div class="eyebrow">Рабочий стол</div>
        <h1>Центр управления</h1>
        <p class="muted">Клиенты, доступы, оплаты и поддержка в одном рабочем потоке.</p>
    </div>
    <div class="night-dashboard-actions">
        <a class="button" href="/admin/users"><i class="ph ph-magnifying-glass" aria-hidden="true"></i>Найти клиента</a>
        <a class="button secondary" href="/admin/users/new"><i class="ph ph-user-plus" aria-hidden="true"></i>Создать</a>
    </div>
</header>

<section class="night-metric-grid" aria-label="Ключевые показатели">
    <article class="night-metric"><div><span>Клиенты</span><strong><?= (int) $stats['users'] ?></strong><small>всего в базе</small></div><i class="ph ph-users" aria-hidden="true"></i></article>
    <article class="night-metric"><div><span>Активные подписки</span><strong><?= (int) $stats['active_subscriptions'] ?></strong><small class="positive"><i class="ph ph-trend-up" aria-hidden="true"></i><?= (int) $stats['new_today'] ?> новых сегодня</small></div><i class="ph ph-activity" aria-hidden="true"></i></article>
    <article class="night-metric"><div><span>Открытые диалоги</span><strong><?= (int) $stats['open_tickets'] ?></strong><small>требуют ответа</small></div><i class="ph ph-chats-circle" aria-hidden="true"></i></article>
    <article class="night-metric night-finance-metric"><div><span>Gross за месяц</span><strong class="night-finance-total"><?php foreach ($finance['currencies'] as $currency): ?><span><?= Web::escape($formatMoney((float) $currency['gross_amount'], (string) $currency['currency'])) ?></span><?php endforeach; ?><?php if ($finance['currencies'] === []): ?><span>0</span><?php endif; ?></strong><small><?= (int) $finance['operation_count'] ?> оплаченных операций · валюты раздельно</small></div><i class="ph ph-coins" aria-hidden="true"></i></article>
</section>

<div class="night-dashboard-grid">
    <section class="panel night-activity-panel">
        <div class="panel-head"><div><h2>Последняя активность</h2><p class="muted">Оплаты и изменения доступа</p></div><a class="button secondary small" href="/admin/orders">Базовые и продления</a></div>
        <div class="night-activity-list">
            <?php foreach ($recentOperations as $row): ?>
                <a class="night-activity-row" href="/admin/users/<?= (int) $row['user_id'] ?>">
                    <span class="night-activity-icon"><i class="ph ph-credit-card" aria-hidden="true"></i></span>
                    <span class="night-activity-client"><strong>@<?= Web::escape($row['username'] ?: $row['telegram_id']) ?></strong><small><?= Web::escape($row['item_name']) ?></small></span>
                    <span class="night-activity-event"><strong><?= Web::escape($row['kind_label']) ?> · <?= Web::escape($row['amount'] . ' ' . $row['currency']) ?></strong><small><?= Web::escape($statusLabel((string) $row['status'])) ?></small></span>
                    <span class="status <?= Web::escape($row['status']) ?>"><?= Web::escape($statusLabel((string) $row['status'])) ?></span>
                </a>
            <?php endforeach; ?>
            <?php if (!$recentOperations): ?><div class="empty-state"><i class="ph ph-clock-counter-clockwise" aria-hidden="true"></i><strong>Операций пока нет</strong><span>Новые события появятся здесь.</span></div><?php endif; ?>
        </div>
    </section>

    <aside class="panel night-service-panel">
        <div class="panel-head"><div><h2>Состояние сервиса</h2><p class="muted">Основные контуры системы</p></div></div>
        <div class="night-service-list">
            <?php foreach ($serviceItems as $item): $meta = $healthMeta((string) ($item['check']['status'] ?? 'unknown')); ?>
                <a href="<?= Web::escape($item['href']) ?>" class="health-<?= Web::escape($meta['class']) ?>"><i class="ph <?= Web::escape($item['icon']) ?>" aria-hidden="true"></i><span><strong><?= Web::escape($item['title']) ?></strong><small class="<?= Web::escape($meta['class']) ?>"><?= Web::escape($meta['label']) ?></small><small class="night-service-reason"><?= Web::escape($item['check']['message'] ?? 'Нет данных.') ?></small></span><i class="ph <?= Web::escape($meta['icon']) ?>" aria-hidden="true"></i></a>
            <?php endforeach; ?>
        </div>
        <div class="night-service-footer"><span>Обновлено <?= Web::escape(date('d.m.Y H:i')) ?></span><a href="/admin" aria-label="Обновить"><i class="ph ph-arrow-clockwise" aria-hidden="true"></i></a></div>
    </aside>
</div>
