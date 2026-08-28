<?php

use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Web;

$invalidReason = (string) ($subscription['invalid_reason'] ?? '');
$active = $invalidReason === '' && $subscription['status'] === 'active' && strtotime((string) $subscription['expires_at']) > time();
$daysLeft = max(0, (int) ceil((strtotime((string) $subscription['expires_at']) - time()) / 86400));
$freeDevices = max(0, (int) $subscription['device_limit'] - (int) $subscription['device_count']);
$deviceNotice = (string) ($_GET['device'] ?? '');
$permanentNotices = is_array($subscription['notices'] ?? null) ? $subscription['notices'] : [];
$connectionActivity = is_array($subscription['connection_activity'] ?? null) ? $subscription['connection_activity'] : null;
$formatBytes = static function (int $bytes): string {
    if ($bytes < 1024) {
        return $bytes . ' Б';
    }
    $units = ['КБ', 'МБ', 'ГБ', 'ТБ'];
    $value = (float) $bytes;
    foreach ($units as $unit) {
        $value /= 1024;
        if ($value < 1024 || $unit === 'ТБ') {
            return number_format($value, $value >= 10 ? 1 : 2, ',', ' ') . ' ' . $unit;
        }
    }
    return $bytes . ' Б';
};
?>
<section class="hero subscription-page">
    <div class="container subscription-container">
        <div class="subscription-brandbar">
            <a class="brand" href="<?= Web::escape((string) Config::get('app.cabinet_url', '/')) ?>"><img class="brand-mark-image" src="/assets/images/signal-mark.png" alt="" width="34" height="34"><span><?= Web::escape(Config::get('app.name')) ?></span></a>
            <span class="subscription-private-label"><i class="ph ph-lock-key" aria-hidden="true"></i>Персональная ссылка</span>
        </div>
        <nav class="subscription-menu" aria-label="Разделы страницы подписки">
            <?php $menuIndex = 1; ?>
            <?php if ($active): ?>
                <a href="#connect"><span><?= sprintf('%02d', $menuIndex++) ?></span>Скопировать доступ</a>
                <a href="#devices"><span><?= sprintf('%02d', $menuIndex++) ?></span>Устройства</a>
                <a href="#apps"><span><?= sprintf('%02d', $menuIndex++) ?></span>Приложения</a>
                <?php if ($subscription['keys']): ?><a href="#keys"><span><?= sprintf('%02d', $menuIndex++) ?></span>Отдельные ключи</a><?php endif; ?>
                <?php if ($permanentNotices): ?><a href="#notices"><span><?= sprintf('%02d', $menuIndex++) ?></span>Примечания</a><?php endif; ?>
                <a href="#steps"><span><?= sprintf('%02d', $menuIndex++) ?></span>Как подключить</a>
            <?php else: ?>
                <a href="#connect"><span><?= sprintf('%02d', $menuIndex++) ?></span>Примечание</a>
                <?php if ($permanentNotices): ?><a href="#notices"><span><?= sprintf('%02d', $menuIndex++) ?></span>Информация</a><?php endif; ?>
            <?php endif; ?>
        </nav>
        <div class="hero-grid subscription-hero-grid">
            <div>
                <div class="eyebrow">Персональная DNS‑подписка</div>
                <h1><?= $active ? 'Доступ активен' : ($invalidReason === 'deleted' ? 'Подписка удалена' : ($invalidReason === 'inactive' ? 'Доступ готовится' : 'Срок закончился')) ?></h1>
                <p class="lead"><?php if ($invalidReason === 'deleted'): ?>Старый доступ отозван, серверы и ключи больше не передаются приложениям.<?php else: ?><?php if (($subscription['display_name'] ?? $subscription['plan_name']) !== $subscription['plan_name']): ?>«<?= Web::escape($subscription['display_name']) ?>» · <?php endif; ?>Тариф «<?= Web::escape($subscription['plan_name']) ?>» · до <?= (int) $subscription['device_limit'] ?> устройств · действует до <?= date('d.m.Y H:i', strtotime((string) $subscription['expires_at'])) ?>.<?php endif; ?></p>
                <?php if ($active): ?><div class="hero-actions"><a class="button" href="#connect">Подключить приложение</a></div><?php endif; ?>
            </div>
            <div class="hero-card subscription-summary">
                <div class="subscription-summary-head"><span class="subscription-state"><i></i><?= $active ? 'Подписка активна' : 'Подписка неактивна' ?></span><i class="ph <?= $active ? 'ph-check-circle' : 'ph-warning-circle' ?> subscription-status-icon" aria-hidden="true"></i></div>
                <?php if ($active): ?><div class="subscription-summary-content"><div class="subscription-primary-metric"><strong class="subscription-days-public"><?= $daysLeft ?></strong><span>дней осталось</span></div>
                    <div class="subscription-balance-grid">
                        <div class="subscription-balance-item"><strong><?= $freeDevices ?></strong><span>устройств свободно</span><small>занято <?= (int) $subscription['device_count'] ?> из <?= (int) $subscription['device_limit'] ?></small></div>
                        <div class="subscription-balance-item"><strong><?= (int) $subscription['traffic_gb'] > 0 ? (int) $subscription['traffic_gb'] : '∞' ?></strong><span><?= (int) $subscription['traffic_gb'] > 0 ? 'ГБ по тарифу' : 'трафик' ?></span><small><?= (int) $subscription['traffic_gb'] > 0 ? 'лимит подписки' : 'без ограничений' ?></small></div>
                    </div>
                </div>
                <div class="subscription-summary-expiry"><span>Действует до</span><strong><?= date('d.m.Y H:i', strtotime((string) $subscription['expires_at'])) ?></strong></div><?php else: ?><div class="subscription-invalid-summary"><strong>Доступ закрыт</strong><p><?= Web::escape($subscription['notice'] ?? '') ?></p></div><?php endif; ?>
            </div>
        </div>

        <div class="section subscription-connect-section" id="connect">
            <div class="card subscription-access-card">
                <div class="subscription-section-head">
                    <div><div class="eyebrow"><?= $active ? 'Ваш доступ' : 'Безопасное уведомление' ?></div><h2><?= $active ? 'Скопировать доступ' : 'Доступ недоступен' ?></h2></div>
                    <span class="subscription-copy-status" data-copy-status aria-live="polite"></span>
                </div>
                <?php if ($active): ?>
                    <p class="muted">Нажмите на ссылку, затем добавьте её в DNS‑клиент как удалённую подписку. Не передавайте этот адрес другим людям.</p>
                    <div class="subscription-access-actions">
                        <button class="subscription-copy" type="button" data-copy-text="<?= Web::escape($subscription['public_url']) ?>">
                            <span><?= Web::escape($subscription['public_url']) ?></span>
                            <small>Нажмите, чтобы скопировать</small>
                        </button>
                        <button class="button secondary subscription-qr-open" type="button" data-qr-open data-qr-text="<?= Web::escape($subscription['public_url']) ?>"><i class="ph ph-qr-code" aria-hidden="true"></i>Показать QR-код</button>
                    </div>
                <?php else: ?>
                    <div class="subscription-custom-notice"><i class="ph ph-info" aria-hidden="true"></i><div><strong>Сообщение для приложения</strong><p><?= Web::escape($subscription['notice'] ?? '') ?></p></div></div>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($permanentNotices): ?>
        <section class="subscription-permanent-notices" id="notices" aria-labelledby="subscription-notices-title">
            <div class="subscription-section-head">
                <div><div class="eyebrow">Важная информация</div><h2 id="subscription-notices-title">Примечания подписки</h2></div>
                <span class="pill"><?= count($permanentNotices) ?></span>
            </div>
            <div class="subscription-notice-list">
                <?php foreach ($permanentNotices as $notice): ?>
                    <article class="subscription-permanent-note">
                        <i class="ph ph-info" aria-hidden="true"></i>
                        <div><h3><?= Web::escape($notice['title']) ?></h3><p><?= nl2br(Web::escape($notice['body'])) ?></p></div>
                    </article>
                <?php endforeach; ?>
            </div>
        </section>
        <?php endif; ?>

        <?php if ($active): ?>
        <section class="card subscription-devices" id="devices" aria-labelledby="devices-title">
            <div class="subscription-section-head"><div><div class="eyebrow">Контроль подключений</div><h2 id="devices-title">Использование доступа</h2></div><span class="pill"><?= (int) ($connectionActivity['active_ip_count'] ?? 0) ?> IP · <?= (int) $subscription['device_count'] ?> HWID</span></div>
            <?php if ($connectionActivity && $connectionActivity['available']): ?>
                <div class="connection-status-card connection-status-card--<?= Web::escape((string) ($connectionActivity['risk_level'] ?? 'none')) ?>">
                    <div class="connection-status-main">
                        <i class="ph <?= $connectionActivity['is_online'] ? 'ph-broadcast' : 'ph-clock-counter-clockwise' ?>" aria-hidden="true"></i>
                        <div>
                            <strong><?= $connectionActivity['is_online'] ? 'Ключ используется сейчас' : ($connectionActivity['last_online_at'] ? 'Ключ использовался ранее' : 'Подключений пока не обнаружено') ?></strong>
                            <span><?= $connectionActivity['last_online_at'] ? 'Последняя серверная активность ' . date('d.m.Y H:i', strtotime((string) $connectionActivity['last_online_at'])) : 'Сервер ещё не зафиксировал VPN-трафик' ?></span>
                        </div>
                    </div>
                    <div class="connection-metrics">
                        <div><strong><?= (int) $connectionActivity['active_ip_count'] ?></strong><span>активных IP</span></div>
                        <div><strong><?= (int) $connectionActivity['recent_ip_count'] ?></strong><span>IP за 24 часа</span></div>
                        <div><strong><?= Web::escape($formatBytes((int) $connectionActivity['upload_bytes'] + (int) $connectionActivity['download_bytes'])) ?></strong><span>трафик</span></div>
                        <div><strong><?= $connectionActivity['ip_limit_usable'] === true ? 'включён' : ($connectionActivity['ip_limit_usable'] === false ? 'не настроен' : 'неизвестно') ?></strong><span>ограничитель IP</span></div>
                    </div>
                    <?php if (($connectionActivity['risk_level'] ?? 'none') === 'critical'): ?><div class="connection-risk"><i class="ph ph-warning" aria-hidden="true"></i><div><strong>Возможна передача ключа</strong><span><?= Web::escape((string) $connectionActivity['risk_reason']) ?> Лишние подключения ограничивает 3X‑UI.</span></div></div><?php endif; ?>
                    <?php if (($connectionActivity['ip_limit_usable'] ?? null) === false): ?><div class="connection-risk connection-risk--warning"><i class="ph ph-shield-warning" aria-hidden="true"></i><div><strong>Серверное ограничение не работает</strong><span>Администратору нужно включить IP Limit/Fail2ban на VPN‑узле. До этого массовое использование не блокируется автоматически.</span></div></div><?php endif; ?>
                    <?php if ($connectionActivity['ips']): ?><div class="connection-ip-list"><span>Активные адреса</span><?php foreach ($connectionActivity['ips'] as $ip): ?><code><?= Web::escape($ip) ?></code><?php endforeach; ?></div><?php endif; ?>
                    <?php if ($connectionActivity['nodes']): ?><details class="connection-nodes"><summary>Статистика по серверам <span><?= count($connectionActivity['nodes']) ?></span></summary><div><?php foreach ($connectionActivity['nodes'] as $node): ?><article><i class="connection-online-dot <?= $node['is_online'] ? 'is-online' : '' ?>"></i><div><strong><?= Web::escape($node['name']) ?></strong><span><?= $node['last_online_at'] ? 'активность ' . date('d.m.Y H:i', strtotime((string) $node['last_online_at'])) : 'подключений нет' ?> · <?= Web::escape($formatBytes((int) $node['upload_bytes'] + (int) $node['download_bytes'])) ?></span></div><b><?= (int) $node['active_ip_count'] ?> IP</b></article><?php endforeach; ?></div></details><?php endif; ?>
                    <small class="connection-sync-time">Обновлено <?= $connectionActivity['synced_at'] ? date('d.m.Y H:i', strtotime((string) $connectionActivity['synced_at'])) : 'недавно' ?></small>
                </div>
            <?php else: ?>
                <div class="connection-status-card connection-status-card--empty"><i class="ph ph-arrows-clockwise" aria-hidden="true"></i><div><strong>Ожидается серверная статистика</strong><span>Она появится после ближайшего запуска cron и покажет использование даже при прямой вставке ключа.</span></div></div>
            <?php endif; ?>
            <div class="subscription-hwid-head"><div><strong>Приложения с HWID</strong><span>Этот список заполняют совместимые приложения при обновлении подписки.</span></div><span class="pill"><?= (int) $subscription['device_count'] ?> / <?= (int) $subscription['device_limit'] ?></span></div>
            <?php if ($deviceNotice === 'removed'): ?><div class="subscription-device-notice">Устройство удалено, слот свободен.</div><?php elseif ($deviceNotice === 'missing'): ?><div class="subscription-device-notice subscription-device-notice--warning">Устройство уже удалено или не найдено.</div><?php endif; ?>
            <?php if ($subscription['devices']): ?><div class="subscription-device-list"><?php foreach ($subscription['devices'] as $device): ?><article class="subscription-device"><div class="subscription-device-icon"><i class="ph ph-device-mobile" aria-hidden="true"></i></div><div class="subscription-device-info"><strong><?= Web::escape($device['display_name']) ?></strong><span>ID <?= Web::escape($device['short_id']) ?> · впервые <?= date('d.m.Y H:i', strtotime((string) $device['first_seen_at'])) ?></span><small>Последняя активность <?= date('d.m.Y H:i', strtotime((string) $device['last_seen_at'])) ?></small></div><form method="post" action="/s/<?= rawurlencode((string) $subscription['subscription_token']) ?>/devices/<?= (int) $device['id'] ?>/delete" onsubmit="return confirm('Удалить это устройство и освободить слот?');"><input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><button class="button secondary small" type="submit">Удалить</button></form></article><?php endforeach; ?></div><?php else: ?><div class="subscription-device-empty"><i class="ph ph-devices" aria-hidden="true"></i><div><strong>HWID пока не зарегистрирован</strong><span>Серверная активность выше всё равно обнаруживает использование сырого ключа.</span></div></div><?php endif; ?>
        </section>

        <?php if ($active): ?>
        <section class="subscription-apps-section" id="apps" aria-labelledby="apps-title">
            <div class="subscription-section-head"><div><div class="eyebrow">Быстрое подключение</div><h2 id="apps-title">Добавить в приложение</h2></div></div>
            <p class="muted subscription-section-copy">Если приложение уже установлено, кнопка откроет его и передаст вашу подписку. Если переход не сработал, используйте «Скопировать доступ» выше.</p>
            <div class="subscription-app-grid">
                <?php foreach ($subscription['apps'] as $app): ?>
                    <article class="subscription-app-card">
                        <div><h3><?= Web::escape($app['name']) ?></h3><p><?= Web::escape($app['platforms']) ?></p></div>
                        <a class="button" href="<?= Web::escape($app['import_url']) ?>">Добавить подписку</a>
                    </article>
                <?php endforeach; ?>
            </div>
        </section>
        <?php endif; ?>

        <?php if ($subscription['keys']): ?>
        <section class="card subscription-keys" id="keys" aria-labelledby="keys-title">
            <div class="subscription-section-head"><div><div class="eyebrow">Разрешено тарифом</div><h2 id="keys-title">Отдельные ключи</h2></div><span class="pill"><?= count($subscription['keys']) ?></span></div>
            <p class="muted">Выберите сервер и скопируйте его ключ. Не передавайте ключи другим людям.</p>
            <div class="key-list">
                <?php foreach ($subscription['keys'] as $key): ?>
                    <div class="subscription-key">
                        <strong class="subscription-key-name"><?= Web::escape($key['name']) ?></strong>
                        <button type="button" class="button secondary small subscription-key-copy" data-copy-kind="key" data-copy-text="<?= Web::escape($key['value']) ?>"><span data-copy-label>Скопировать</span></button>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>
        <?php endif; ?>

        <div class="grid subscription-steps" id="steps">
            <div class="card"><h3>1. Выберите способ</h3><p class="muted">Откройте приложение кнопкой или скопируйте доступ вручную.</p></div>
            <div class="card"><h3>2. Подтвердите импорт</h3><p class="muted">Разрешите приложению добавить удалённую подписку.</p></div>
            <div class="card"><h3>3. Обновите серверы</h3><p class="muted">Загрузите список серверов и выберите подходящий.</p></div>
        </div>
        <?php endif; ?>
    </div>
</section>

<?php if ($active): ?>
<dialog class="subscription-qr-dialog" data-qr-dialog aria-labelledby="subscription-qr-title">
    <div class="subscription-qr-modal">
        <div class="subscription-qr-head"><div><span class="eyebrow">Быстрое подключение</span><h2 id="subscription-qr-title">QR-код доступа</h2></div><button type="button" class="subscription-qr-close" data-qr-close aria-label="Закрыть"><i class="ph ph-x" aria-hidden="true"></i></button></div>
        <p class="muted">Отсканируйте код в приложении на другом устройстве. QR-код содержит вашу персональную sub-ссылку.</p>
        <div class="subscription-qr-canvas" data-qr-canvas></div>
        <button class="button secondary" type="button" data-copy-text="<?= Web::escape($subscription['public_url']) ?>">Скопировать ссылку</button>
    </div>
</dialog>
<?php endif; ?>
