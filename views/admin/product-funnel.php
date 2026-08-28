<?php
use Vpn\Cabinet\Core\Web;
use Vpn\Cabinet\Product\ProductEventTaxonomy;

$formatDuration = static function (?int $seconds): string {
    if ($seconds === null) return 'нет данных';
    if ($seconds < 3600) return max(1, (int)round($seconds / 60)) . ' мин';
    return number_format($seconds / 3600, 1, ',', ' ') . ' ч';
};
$onboarding = $funnel['onboarding'];
?>
<header class="page-head activation-admin-head">
    <div><div class="eyebrow">Product analytics</div><h1>Активация клиентов</h1><p class="muted">Когортная воронка от регистрации до первого подтверждённого подключения.</p></div>
    <form method="get"><label>Период<select name="period" onchange="this.form.submit()"><?php foreach ([7,30,60,90] as $days): ?><option value="<?= $days ?>" <?= (int)$funnel['days']===$days?'selected':'' ?>><?= $days ?> дней</option><?php endforeach; ?></select></label></form>
</header>

<section class="activation-funnel" aria-label="Воронка активации">
    <?php foreach ($funnel['stages'] as $index => $stage): ?>
        <article><span><?= $index + 1 ?></span><div><small><?= Web::escape($stage['label']) ?></small><strong><?= (int)$stage['count'] ?></strong><em><?= $stage['conversion_from_previous']===null ? 'точка входа' : Web::escape($stage['conversion_from_previous'].'% от прошлого шага') ?></em></div><?php if ($index < count($funnel['stages'])-1): ?><i class="ph ph-arrow-right" aria-hidden="true"></i><?php endif; ?></article>
    <?php endforeach; ?>
</section>

<section class="activation-admin-metrics">
    <article class="panel"><span>Guided onboarding</span><strong><?= (int)($onboarding[ProductEventTaxonomy::ONBOARDING_STARTED] ?? 0) ?></strong><small>открыли мастер</small></article>
    <article class="panel"><span>Выбрали клиент</span><strong><?= (int)($onboarding[ProductEventTaxonomy::ONBOARDING_CLIENT_SELECTED] ?? 0) ?></strong><small>уникальных пользователей</small></article>
    <article class="panel"><span>Импортировали</span><strong><?= (int)($onboarding[ProductEventTaxonomy::CONFIG_IMPORTED] ?? 0) ?></strong><small>sub‑ссылка запрошена</small></article>
    <article class="panel"><span>Median paid → first</span><strong><?= Web::escape($formatDuration($funnel['median_paid_to_first_seconds'])) ?></strong><small>только последовательные события</small></article>
</section>

<section class="panel activation-followups" id="follow-ups">
    <div class="panel-head"><div><h2>Operational follow-up</h2><p class="muted">Оплачено, но первое подключение не появилось после grace period. Это внутренняя service queue: автоматических рассылок нет.</p></div><span class="pill"><?= count($followUps) ?> открыто</span></div>
    <div class="activation-followup-summary"><span>Resolved: <b><?= (int)$funnel['followups']['resolved'] ?></b></span><span>Suppressed: <b><?= (int)$funnel['followups']['suppressed'] ?></b></span><span>Подключились после follow-up: <b><?= (int)$funnel['followups']['assisted'] ?></b></span><span>Лимиты: <?= (int)($activationConfig['followup_max_per_user'] ?? 3) ?> на клиента, <?= (int)($activationConfig['followup_max_per_run'] ?? 100) ?> за cron</span></div>
    <div class="table-wrap"><table class="activation-followup-table"><thead><tr><th>Клиент</th><th>Подписка</th><th>Оплачено</th><th>Создано</th><th>Канал</th><th>Действия</th></tr></thead><tbody>
        <?php foreach ($followUps as $item): ?><tr><td><a href="/admin/users/<?= (int)$item['user_id'] ?>"><strong><?= Web::escape($item['username'] ? '@'.$item['username'] : ($item['email'] ?: $item['telegram_id'])) ?></strong></a><small><?= Web::escape($item['first_name']) ?></small></td><td>#<?= (int)$item['subscription_id'] ?> · <?= Web::escape($item['plan_name']) ?><small><?= Web::escape($item['subscription_status']) ?></small></td><td><?= Web::escape((string)($item['paid_at'] ?: '—')) ?><small>follow-up с <?= Web::escape((string)$item['due_at']) ?></small></td><td><?= Web::escape((string)$item['created_at']) ?></td><td><span class="status active">internal</span><small>is_marketing=0</small></td><td><form method="post" action="/admin/product-funnel/follow-ups/<?= Web::escape($item['id']) ?>/suppress"><input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><button class="button secondary small" type="submit">Подавить</button></form></td></tr><?php endforeach; ?>
        <?php if (!$followUps): ?><tr><td colspan="6"><div class="empty-state"><strong>Застрявших активаций нет</strong><span>Новые записи создаст cron после настроенного grace period.</span></div></td></tr><?php endif; ?>
    </tbody></table></div>
</section>
