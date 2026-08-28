<?php

use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\StatusLabel;
use Vpn\Cabinet\Core\Web;

$displayName = trim((string) $user['first_name'] . ' ' . (string) $user['last_name']) ?: ($user['username'] ?: 'Клиент #' . $user['id']);
$tabs = ['overview' => 'Обзор', 'subscriptions' => 'Подписки', 'payments' => 'Платежи', 'devices' => 'Устройства', 'keys' => 'Ключи', 'referrals' => 'Сотрудничество'];
$referralTransactions = $referralTransactions ?? [];
$connectionSummaries = $connectionSummaries ?? [];
$formatBytes = static function (int $bytes): string {
    if ($bytes < 1024) return $bytes . ' Б';
    $units = ['КБ', 'МБ', 'ГБ', 'ТБ'];
    $value = (float) $bytes;
    foreach ($units as $unit) {
        $value /= 1024;
        if ($value < 1024 || $unit === 'ТБ') return number_format($value, $value >= 10 ? 1 : 2, ',', ' ') . ' ' . $unit;
    }
    return $bytes . ' Б';
};
?>
<div class="client-profile-head">
    <div class="client-avatar"><?= Web::escape(mb_strtoupper(mb_substr($displayName, 0, 1))) ?></div>
    <div><h1><?= Web::escape($displayName) ?></h1><p class="muted">ID <?= Web::escape($user['telegram_id']) ?> · <span class="status <?= (int) $user['is_blocked'] ? 'canceled' : 'active' ?>"><?= (int) $user['is_blocked'] ? 'заблокирован' : 'активен' ?></span></p></div>
    <div class="actions client-head-actions"><a class="button secondary small" href="tg://user?id=<?= Web::escape($user['telegram_id']) ?>">Написать в Telegram</a><form method="post" action="/admin/users/<?= (int) $user['id'] ?>/block"><input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><button class="button <?= (int) $user['is_blocked'] ? '' : 'danger' ?> small"><?= (int) $user['is_blocked'] ? 'Разблокировать' : 'Заблокировать' ?></button></form><form method="post" action="/admin/users/<?= (int) $user['id'] ?>/delete" onsubmit="return confirm('Удалить клиента без возможности восстановления? Будут удалены все его подписки, платежи, заказы и тикеты. Доступы будут отозваны в 3X-UI.')"><input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><button class="button danger small">Удалить клиента</button></form></div>
</div>

<nav class="profile-tabs"><?php foreach ($tabs as $key => $label): ?><a class="<?= $tab === $key ? 'active' : '' ?>" href="/admin/users/<?= (int) $user['id'] ?>?tab=<?= $key ?>"><?= $label ?></a><?php endforeach; ?></nav>

<?php if ($tab === 'overview'): ?>
    <div class="subscription-create-grid">
    <section class="panel manual-subscription-panel" id="manual-subscription">
        <div class="panel-head"><div><h2>Создать подписку</h2><p class="muted">Без оплаты. Доступ будет выдан на узлы, привязанные к тарифу.</p></div><span class="tag">ручная</span></div>
        <form class="manual-subscription-form" method="post" action="/admin/users/<?= (int) $user['id'] ?>/subscriptions">
            <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
            <label>Тариф<select name="plan_id" required><option value="">Выберите тариф</option><?php foreach ($plans as $plan): ?><option value="<?= (int) $plan['id'] ?>" <?= (string) Web::old('plan_id') === (string) $plan['id'] ? 'selected' : '' ?> <?= (int) $plan['target_count'] < 1 ? 'disabled' : '' ?>><?= Web::escape($plan['name']) ?> · <?= (int) $plan['duration_days'] ?> дн. · <?= (int) $plan['device_limit'] ?> устр.<?= (int) $plan['target_count'] < 1 ? ' · нет узлов' : '' ?></option><?php endforeach; ?></select></label>
            <label>Срок, дней<input class="field" type="number" min="1" max="3650" name="duration_days" value="<?= Web::escape(Web::old('duration_days')) ?>" placeholder="Из тарифа"></label>
            <label>Лимит устройств<input class="field" type="number" min="1" max="100" name="device_limit" value="<?= Web::escape(Web::old('device_limit')) ?>" placeholder="Из тарифа"></label>
            <label>Трафик, ГБ<input class="field" type="number" min="0" max="100000" name="traffic_gb" value="<?= Web::escape(Web::old('traffic_gb')) ?>" placeholder="Из тарифа; 0 = безлимит"></label>
            <label>Показывать ключи<select name="show_keys"><option value="inherit" <?= Web::old('show_keys', 'inherit') === 'inherit' ? 'selected' : '' ?>>Как в тарифе</option><option value="1" <?= Web::old('show_keys') === '1' ? 'selected' : '' ?>>Да</option><option value="0" <?= Web::old('show_keys') === '0' ? 'selected' : '' ?>>Нет</option></select></label>
            <button class="button">Создать подписку</button>
        </form>
    </section>
    <section class="panel demo-subscription-panel" id="demo-subscription">
        <div class="panel-head"><div><h2>Демо-доступ</h2><p class="muted">Короткая пробная подписка. Отдельные ключи всегда скрыты.</p></div><span class="tag">демо</span></div>
        <form class="demo-subscription-form" method="post" action="/admin/users/<?= (int) $user['id'] ?>/demo">
            <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
            <label>Тариф<select name="demo_plan_id" required><option value="">Выберите тариф</option><?php foreach ($plans as $plan): ?><option value="<?= (int) $plan['id'] ?>" <?= (string) Web::old('demo_plan_id') === (string) $plan['id'] ? 'selected' : '' ?> <?= (int) $plan['target_count'] < 1 ? 'disabled' : '' ?>><?= Web::escape($plan['name']) ?><?= (int) $plan['target_count'] < 1 ? ' · нет узлов' : '' ?></option><?php endforeach; ?></select></label>
            <label>Срок демо, дней<input class="field" type="number" min="1" max="30" name="demo_duration_days" value="<?= Web::escape(Web::old('demo_duration_days', 1)) ?>" required></label>
            <label>Устройства<input class="field" type="number" min="1" max="10" name="demo_device_limit" value="<?= Web::escape(Web::old('demo_device_limit', 1)) ?>" required></label>
            <label>Трафик, ГБ<input class="field" type="number" min="0" max="1000" name="demo_traffic_gb" value="<?= Web::escape(Web::old('demo_traffic_gb', 0)) ?>"><small>0 = безлимит на время демо</small></label>
            <button class="button secondary">Выдать демо</button>
        </form>
    </section>
    </div>

    <div class="profile-columns">
        <section class="panel">
            <div class="panel-head"><h2>Профиль</h2><span class="tag">Telegram</span></div>
            <form class="profile-fields" method="post" action="/admin/users/<?= (int) $user['id'] ?>/profile">
                <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
                <div><span>Telegram ID</span><code><?= Web::escape($user['telegram_id']) ?></code></div>
                <div><span>Username</span><strong><?= Web::escape($user['username'] ? '@' . $user['username'] : '—') ?></strong></div>
                <label>Email для связи и чека<input class="field" type="email" name="email" value="<?= Web::escape(Web::old('email', $user['receipt_email'] ?? '')) ?>" placeholder="Добавить email"></label>
                <label>Тег<input class="field" name="tag" value="<?= Web::escape(Web::old('tag', $user['tag'])) ?>" placeholder="VIP, партнёр, тест"></label>
                <button class="button small">Сохранить профиль</button>
            </form>
        </section>
        <section class="panel">
            <div class="panel-head"><h2>Партнёрская программа</h2><a class="button secondary small" href="/admin/promotions">Кампания</a></div>
            <div class="partner-stats"><div><span>Баланс</span><strong><?= number_format((float) ($referralProfile['balance_rub'] ?? 0), 2, ',', ' ') ?> ₽</strong></div><div><span>Процент</span><strong><?= $referralProfile ? Web::escape($referralProfile['commission_percent']) . '%' : 'из настроек' ?></strong></div><div><span>Кампаний</span><strong><?= count($campaigns) ?></strong></div></div>
            <?php if ($referralProfile): ?><div class="help">Реферальный код: <code><?= Web::escape($referralProfile['referral_code']) ?></code></div><?php else: ?><div class="help">Партнёрский профиль создастся при добавлении первой кампании.</div><?php endif; ?>
        </section>
    </div>

<?php elseif ($tab === 'subscriptions'): ?>
    <div class="subscription-control-list">
    <?php foreach ($subscriptions as $subscription):
        $subscriptionSource = json_decode((string) ($subscription['source_provider_payload'] ?? ''), true);
        $subscriptionKind = is_array($subscriptionSource) ? (string) ($subscriptionSource['kind'] ?? '') : '';
        $subscriptionActive = $subscription['status'] === 'active' && strtotime((string) $subscription['expires_at']) > time();
        $daysLeft = max(0, (int) ceil((strtotime((string) $subscription['expires_at']) - time()) / 86400));
        $subscriptionPageUrl = rtrim((string) Config::get('app.subscription_url'), '/') . '/s/' . $subscription['subscription_token'] . '/view';
        $expirationValue = (string) Web::old('subscription_id') === (string) $subscription['id'] ? (string) Web::old('expires_at') : date('Y-m-d\TH:i', strtotime((string) $subscription['expires_at']));
    ?>
    <section class="panel subscription-control subscription-control--compact">
        <div class="subscription-compact-head">
            <div class="subscription-compact-title"><span class="status <?= $subscriptionActive ? 'active' : Web::escape($subscription['status']) ?>"><?= $subscriptionActive ? 'активна' : Web::escape(StatusLabel::get((string) $subscription['status'])) ?></span><h2><?= Web::escape($subscription['plan_name']) ?> <small>#<?= (int) $subscription['id'] ?></small></h2><?php if ($subscriptionKind === 'demo'): ?><span class="tag">Демо</span><?php elseif ($subscriptionKind === 'manual'): ?><span class="tag">Ручная</span><?php endif; ?></div>
            <div class="subscription-compact-metrics"><span><b><?= $daysLeft ?></b> дней</span><span><b><?= (int) $subscription['device_limit'] ?></b> устройств</span><span><b><?= (int) $subscription['traffic_gb'] > 0 ? (int) $subscription['traffic_gb'] . ' ГБ' : '∞' ?></b> трафик</span><span><b><?= (int) $subscription['active_access_count'] ?></b> доступов</span></div>
        </div>
        <div class="subscription-quick-actions">
            <?php foreach ([30 => '+30 дней', 7 => '+7 дней', -7 => '−7 дней'] as $days => $label): ?><form method="post" action="/admin/subscriptions/<?= (int) $subscription['id'] ?>/days"><input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><input type="hidden" name="user_id" value="<?= (int) $user['id'] ?>"><input type="hidden" name="days" value="<?= $days ?>"><button class="button <?= $days === 30 ? '' : 'secondary' ?> small"><?= $label ?></button></form><?php endforeach; ?>
            <a class="button secondary small" href="<?= Web::escape($subscriptionPageUrl) ?>" target="_blank" rel="noopener">Подключение</a>
            <span class="subscription-compact-expiry">до <?= date('d.m.Y H:i', strtotime((string) $subscription['expires_at'])) ?></span>
        </div>
        <details class="subscription-advanced">
            <summary><span>Настройки подписки</span><small>срок, лимиты, 3X‑UI и удаление</small></summary>
            <div class="subscription-advanced-grid">
                <form class="subscription-expiry-form" method="post" action="/admin/subscriptions/<?= (int) $subscription['id'] ?>/expires-at">
                    <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><input type="hidden" name="user_id" value="<?= (int) $user['id'] ?>"><input type="hidden" name="subscription_id" value="<?= (int) $subscription['id'] ?>">
                    <label>Действует до<input class="field" type="datetime-local" name="expires_at" value="<?= Web::escape($expirationValue) ?>" required></label><button class="button small">Сохранить срок</button>
                </form>
                <form class="limit-form" method="post" action="/admin/subscriptions/<?= (int) $subscription['id'] ?>/limits">
                    <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><input type="hidden" name="user_id" value="<?= (int) $user['id'] ?>">
                    <label>Лимит устройств<input class="field" type="number" min="1" max="100" name="device_limit" value="<?= (int) $subscription['device_limit'] ?>"></label>
                    <label>Трафик, ГБ<input class="field" type="number" min="0" max="100000" name="traffic_gb" value="<?= (int) $subscription['traffic_gb'] ?>"><small>0 = безлимит</small></label>
                    <button class="button small">Обновить на узлах</button>
                </form>
            </div>
            <div class="subscription-danger-actions">
                <form method="post" action="/admin/subscriptions/<?= (int) $subscription['id'] ?>/retry"><input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><button class="button secondary small">Создать/перепривязать в 3X‑UI</button></form>
                <form method="post" action="/admin/subscriptions/<?= (int) $subscription['id'] ?>/rotate" onsubmit="return confirm('Старая ссылка и ключи перестанут работать. Перевыпустить подписку?')"><input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><button class="button danger small">Сбросить и выпустить заново</button></form>
                <form method="post" action="/admin/subscriptions/<?= (int) $subscription['id'] ?>/delete" onsubmit="return confirm('Полностью удалить подписку #<?= (int) $subscription['id'] ?>? Ссылка, ключи, устройства и клиент 3X-UI будут удалены. Платёж сохранится в истории.')"><input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><input type="hidden" name="user_id" value="<?= (int) $user['id'] ?>"><button class="button danger small">Удалить подписку</button></form>
            </div>
        </details>
        <?php if ($subscription['last_error']): ?><div class="flash error"><?= Web::escape($subscription['last_error']) ?></div><?php endif; ?>
    </section>
    <?php endforeach; ?>
    <?php if ($subscriptions === []): ?><div class="help">У клиента пока нет подписок. Создать доступ можно на вкладке «Обзор».</div><?php endif; ?>
    </div>

<?php elseif ($tab === 'payments'): ?>
    <section class="panel"><div class="panel-head"><h2>Платежи</h2><span class="muted"><?= count($orders) ?></span></div><div class="table-wrap"><table><thead><tr><th>ID</th><th>Тариф</th><th>Провайдер</th><th>Сумма</th><th>Статус</th><th>Дата</th></tr></thead><tbody><?php foreach ($orders as $order): $orderPayload = json_decode((string) ($order['provider_payload'] ?? ''), true); $isManual = is_array($orderPayload) && ($orderPayload['manual'] ?? false) === true; $isBalancePayment = is_array($orderPayload) && ($orderPayload['payment_method'] ?? '') === 'referral_balance'; $manualKind = is_array($orderPayload) ? (string) ($orderPayload['kind'] ?? 'manual') : ''; ?><tr><td><code><?= Web::escape($order['public_id']) ?></code></td><td><?= Web::escape($order['plan_name']) ?></td><td><?= $isManual ? ($manualKind === 'demo' ? 'Демо' : 'Ручная') : ($isBalancePayment ? 'Реферальный баланс' : Web::escape($order['provider'])) ?></td><td><?= $isManual ? '—' : Web::escape($order['amount']) . ' ' . Web::escape($order['currency']) ?></td><td><span class="status <?= Web::escape($order['status']) ?>"><?= Web::escape(StatusLabel::get((string)$order['status'])) ?></span></td><td><?= Web::escape($order['paid_at'] ?: $order['created_at']) ?></td></tr><?php endforeach; ?><?php if ($orders === []): ?><tr><td colspan="6">Платежей пока нет.</td></tr><?php endif; ?></tbody></table></div></section>

<?php elseif ($tab === 'devices'): ?>
    <div class="panel-head admin-connection-toolbar"><div><h2>Контроль подключений</h2><p class="muted">Online, трафик и IP берутся непосредственно с VPN-узлов.</p></div><form method="post" action="/admin/users/<?= (int) $user['id'] ?>/connections/sync"><input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><button class="button secondary small" type="submit"><i class="ph ph-arrows-clockwise" aria-hidden="true"></i>Обновить статистику</button></form></div>
    <div class="admin-connection-stack">
        <?php foreach ($subscriptions as $subscription): $activity = $connectionSummaries[(int) $subscription['id']] ?? null; ?>
        <section class="panel admin-connection-panel">
            <div class="panel-head"><div><h2><?= Web::escape($subscription['plan_name']) ?> · серверные подключения</h2><p class="muted">Подписка #<?= (int) $subscription['id'] ?> · видит прямое использование ключей без HWID</p></div><?php if ($activity && $activity['available']): ?><span class="status <?= $activity['is_online'] ? 'active' : 'pending' ?>"><?= $activity['is_online'] ? 'онлайн' : 'не в сети' ?></span><?php endif; ?></div>
            <?php if ($activity && $activity['available']): ?>
                <div class="admin-connection-metrics"><div><span>Активные IP</span><strong><?= (int) $activity['active_ip_count'] ?> / <?= (int) $subscription['device_limit'] ?></strong></div><div><span>IP за 24 часа</span><strong><?= (int) $activity['recent_ip_count'] ?></strong></div><div><span>Трафик</span><strong><?= Web::escape($formatBytes((int) $activity['upload_bytes'] + (int) $activity['download_bytes'])) ?></strong></div><div><span>Последняя активность</span><strong><?= $activity['last_online_at'] ? Web::escape($activity['last_online_at']) : '—' ?></strong></div><div><span>Ограничитель IP</span><strong class="status <?= $activity['ip_limit_usable'] === true ? 'active' : 'canceled' ?>"><?= $activity['ip_limit_usable'] === true ? 'работает' : ($activity['ip_limit_usable'] === false ? 'не настроен' : 'не проверен') ?></strong></div></div>
                <?php if (($activity['risk_level'] ?? 'none') === 'critical'): ?><div class="flash error admin-connection-risk"><strong>Возможна массовая передача ключа.</strong> <?= Web::escape((string) $activity['risk_reason']) ?></div><?php endif; ?>
                <?php if (($activity['ip_limit_usable'] ?? null) === false): ?><div class="flash warning admin-connection-risk"><strong>Автоблокировка IP не работает.</strong> Включите IP Limit/Fail2ban на узле 3X‑UI.</div><?php endif; ?>
                <div class="table-wrap"><table class="admin-connection-table"><thead><tr><th>Узел</th><th>Статус</th><th>Последняя активность</th><th>Активные IP</th><th>Трафик</th><th>Синхронизация</th></tr></thead><tbody><?php foreach ($activity['nodes'] as $node): ?><tr><td><strong><?= Web::escape($node['name']) ?></strong><?php if ($node['error']): ?><small class="admin-connection-error"><?= Web::escape($node['error']) ?></small><?php endif; ?></td><td><span class="status <?= $node['is_online'] ? 'active' : 'pending' ?>"><?= $node['is_online'] ? 'онлайн' : 'не в сети' ?></span></td><td><?= $node['last_online_at'] ? Web::escape($node['last_online_at']) : '—' ?></td><td><?php if ($node['ips']): ?><div class="admin-ip-list"><?php foreach ($node['ips'] as $ip): ?><code><?= Web::escape($ip) ?></code><?php endforeach; ?></div><?php else: ?>—<?php endif; ?></td><td><?= Web::escape($formatBytes((int) $node['upload_bytes'] + (int) $node['download_bytes'])) ?></td><td><?= Web::escape((string) ($node['synced_at'] ?? '—')) ?></td></tr><?php endforeach; ?></tbody></table></div>
            <?php else: ?><div class="help">Серверная статистика появится после ближайшего запуска cron. Проверьте поддержку Clients API установленной версией 3X‑UI.</div><?php endif; ?>
        </section>
        <?php endforeach; ?>
    </div>
    <section class="panel"><div class="panel-head"><div><h2>HWID приложений</h2><p class="muted">Регистрации при загрузке подписки совместимым приложением.</p></div><span class="muted"><?= count($devices) ?></span></div><div class="table-wrap"><table><thead><tr><th>Подписка</th><th>Идентификатор</th><th>User-Agent</th><th>IP загрузки</th><th>Первый вход</th><th>Последняя активность</th></tr></thead><tbody><?php foreach ($devices as $device): ?><tr><td><?= Web::escape($device['plan_name']) ?> #<?= (int) $device['subscription_id'] ?></td><td><code><?= Web::escape($device['label']) ?></code></td><td><?= Web::escape($device['user_agent']) ?></td><td><?= Web::escape($device['ip_address']) ?></td><td><?= Web::escape($device['first_seen_at']) ?></td><td><?= Web::escape($device['last_seen_at']) ?></td></tr><?php endforeach; ?><?php if ($devices === []): ?><tr><td colspan="6">HWID ещё не зарегистрирован. Проверяйте серверные подключения выше.</td></tr><?php endif; ?></tbody></table></div><?php foreach ($subscriptions as $subscription): ?><form class="actions device-reset" method="post" action="/admin/subscriptions/<?= (int) $subscription['id'] ?>/devices/reset"><input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><button class="button secondary small">Сбросить HWID подписки #<?= (int) $subscription['id'] ?></button></form><?php endforeach; ?></section>

<?php elseif ($tab === 'keys'): ?>
    <div class="admin-key-stack">
    <?php foreach ($subscriptions as $subscription): $subscriptionKeys = $keys[(int) $subscription['id']] ?? []; ?>
        <section class="panel admin-key-panel" data-admin-key-group>
            <div class="panel-head admin-key-panel-head">
                <div><h2><?= Web::escape($subscription['plan_name']) ?> · ключи</h2><p class="muted">Ключи подписки #<?= (int) $subscription['id'] ?></p></div>
                <div class="actions admin-key-head-actions">
                    <span class="metric-badge"><?= count($subscriptionKeys) ?></span>
                    <?php if ($subscriptionKeys): ?><button type="button" class="button secondary small" data-admin-copy-all><i class="ph ph-copy" aria-hidden="true"></i><span data-admin-copy-label>Скопировать все ключи</span></button><?php endif; ?>
                </div>
            </div>
            <?php if ($subscriptionKeys): ?>
                <div class="admin-key-list">
                    <?php foreach ($subscriptionKeys as $key): ?>
                        <div class="admin-key-row">
                            <span class="admin-key-icon" aria-hidden="true"><i class="ph ph-server"></i></span>
                            <strong><?= Web::escape($key['name']) ?></strong>
                            <button type="button" class="button secondary small" data-admin-copy-text="<?= Web::escape($key['value']) ?>"><i class="ph ph-copy" aria-hidden="true"></i><span data-admin-copy-label>Скопировать</span></button>
                        </div>
                    <?php endforeach; ?>
                </div>
                <span class="admin-copy-status" data-admin-copy-status aria-live="polite"></span>
            <?php else: ?>
                <div class="help">Сохранённых ключей пока нет. Проверьте выдачу доступа или удалённую подписку узла.</div>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>
    <?php if ($subscriptions === []): ?><div class="help">У клиента пока нет подписок.</div><?php endif; ?>
    </div>

<?php elseif ($tab === 'referrals'): ?>
    <section class="panel"><div class="panel-head"><h2>Индивидуальные условия</h2></div><form class="form-grid" method="post" action="/admin/users/<?= (int) $user['id'] ?>/referral"><input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><label>Вознаграждение, %<input class="field" type="number" min="0" max="100" step="0.01" name="commission_percent" value="<?= Web::escape($referralProfile['commission_percent'] ?? 10) ?>"></label><label class="checkbox"><input type="checkbox" name="is_enabled" <?= !$referralProfile || (int) $referralProfile['is_enabled'] === 1 ? 'checked' : '' ?>> Партнёрская программа доступна клиенту</label><div class="actions wide"><button class="button">Сохранить условия</button></div></form></section>
    <section class="panel referral-balance-panel">
        <div class="panel-head">
            <div><h2>Реферальный баланс</h2><p class="muted">Каждая ручная корректировка сохраняется в истории и журнале действий.</p></div>
            <div class="referral-balance-current"><span>Доступно</span><strong><?= number_format((float) ($referralProfile['balance_rub'] ?? 0), 2, ',', ' ') ?> ₽</strong></div>
        </div>
        <form class="referral-balance-form" method="post" action="/admin/users/<?= (int) $user['id'] ?>/referral-balance">
            <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
            <label>Действие<select name="balance_mode" required><option value="add" <?= Web::old('balance_mode', 'add') === 'add' ? 'selected' : '' ?>>Пополнить</option><option value="subtract" <?= Web::old('balance_mode') === 'subtract' ? 'selected' : '' ?>>Списать</option><option value="set" <?= Web::old('balance_mode') === 'set' ? 'selected' : '' ?>>Установить точный баланс</option></select></label>
            <label>Сумма, ₽<input class="field" type="number" min="0" max="999999999.99" step="0.01" name="balance_amount" value="<?= Web::escape(Web::old('balance_amount')) ?>" placeholder="0,00" required></label>
            <label class="referral-balance-comment">Причина корректировки<input class="field" name="balance_comment" maxlength="500" value="<?= Web::escape(Web::old('balance_comment')) ?>" placeholder="Например: бонус по обращению #123" required></label>
            <button class="button">Применить</button>
        </form>
        <div class="help">При списании баланс не может стать отрицательным. Режим «Установить точный баланс» заменяет текущее значение указанной суммой.</div>
    </section>
    <section class="panel">
        <div class="panel-head"><h2>История баланса</h2><span class="muted"><?= count($referralTransactions) ?></span></div>
        <div class="table-wrap"><table class="referral-balance-history"><thead><tr><th>Операция</th><th>Изменение</th><th>Комментарий</th><th>Дата</th></tr></thead><tbody>
        <?php foreach ($referralTransactions as $transaction):
            $transactionLabel = match ((string) $transaction['transaction_type']) {
                'commission' => 'Вознаграждение',
                'purchase' => 'Оплата тарифа',
                'withdrawal_hold' => 'Заявка на вывод',
                'withdrawal_refund' => 'Возврат вывода',
                'admin_adjustment' => 'Ручная корректировка',
                default => 'Операция',
            };
            $transactionAmount = (float) $transaction['amount_rub'];
        ?>
            <tr><td><?= Web::escape($transactionLabel) ?></td><td><strong class="referral-balance-amount <?= $transactionAmount >= 0 ? 'positive' : 'negative' ?>"><?= $transactionAmount > 0 ? '+' : '' ?><?= number_format($transactionAmount, 2, ',', ' ') ?> ₽</strong></td><td><?= Web::escape($transaction['note'] ?: '—') ?></td><td><?= Web::escape($transaction['created_at']) ?></td></tr>
        <?php endforeach; ?>
        <?php if ($referralTransactions === []): ?><tr><td colspan="4">Операций с балансом пока нет.</td></tr><?php endif; ?>
        </tbody></table></div>
    </section>
    <section class="panel"><div class="panel-head"><h2>Реферальные кампании клиента</h2><a class="button" href="/admin/promotions">Добавить кампанию</a></div><div class="table-wrap"><table><thead><tr><th>Название</th><th>Код</th><th>Привлечено</th><th>Оплатили</th><th>Доход</th><th>Статус</th></tr></thead><tbody><?php foreach ($campaigns as $campaign): ?><tr><td><?= Web::escape($campaign['name']) ?></td><td><code>ref_<?= Web::escape($campaign['code']) ?></code></td><td><?= (int) $campaign['attracted_count'] ?></td><td><?= (int) $campaign['paid_count'] ?></td><td><?= number_format((float) $campaign['revenue_rub'], 0, ',', ' ') ?> ₽</td><td><?= (int) $campaign['is_active'] ? 'активна' : 'выключена' ?></td></tr><?php endforeach; ?><?php if ($campaigns === []): ?><tr><td colspan="6">Кампаний пока нет.</td></tr><?php endif; ?></tbody></table></div></section>
<?php endif; ?>
