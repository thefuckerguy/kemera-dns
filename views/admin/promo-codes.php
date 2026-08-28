<?php use Vpn\Cabinet\Core\StatusLabel; use Vpn\Cabinet\Core\Web; ?>
<div class="panel-head">
    <div><h1>Промокоды</h1><p>Бесплатная активация выбранного тарифа на заданный срок.</p></div>
</div>

<section class="panel">
    <div class="panel-head"><div><h2>Создать промокоды</h2><p class="muted">Можно создать один свой код или сразу партию случайных.</p></div></div>
    <form class="form-grid" method="post" action="/admin/promo-codes">
        <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
        <label>Тариф<select name="plan_id" required><option value="">Выберите тариф</option><?php foreach ($plans as $plan): ?><option value="<?= (int) $plan['id'] ?>" <?= (int) $plan['target_count'] < 1 ? 'disabled' : '' ?>><?= Web::escape($plan['name']) ?><?= (int) $plan['target_count'] < 1 ? ' · нет серверов' : '' ?></option><?php endforeach; ?></select></label>
        <label>Срок DNS, дней<input class="field" type="number" min="1" max="3650" name="duration_days" value="30" required></label>
        <label>Количество кодов<input class="field" type="number" min="1" max="100" name="count" value="1" required></label>
        <label>Активаций на один код<input class="field" type="number" min="1" max="10000" name="max_uses" value="1" required></label>
        <label>Свой код <small>только если количество = 1</small><input class="field" name="custom_code" maxlength="32" placeholder="WELCOME2026"></label>
        <label>Активировать до <small>необязательно</small><input class="field" type="datetime-local" name="expires_at"></label>
        <div class="wide"><button class="button" type="submit">Сгенерировать</button></div>
    </form>
</section>

<section class="panel">
    <div class="panel-head"><h2>Выпущенные коды</h2><span class="muted"><?= count($promoCodes) ?></span></div>
    <div class="table-wrap"><table><thead><tr><th>Код</th><th>Тариф</th><th>Срок</th><th>Использовано</th><th>Кто применил</th><th>Активация до</th><th>Статус</th><th></th></tr></thead><tbody>
    <?php foreach ($promoCodes as $promo): ?>
        <tr>
            <td><code><?= Web::escape($promo['code']) ?></code></td>
            <td><?= Web::escape($promo['plan_name']) ?></td>
            <td><?= (int) $promo['duration_days'] ?> дн.</td>
            <td><?= (int) $promo['used_count'] ?> / <?= (int) $promo['max_uses'] ?><br><small class="muted">активных: <?= (int) $promo['active_redemptions'] ?></small></td>
            <td><?php if ($promo['redemptions']): ?><details class="promo-redemptions"><summary>Пользователи: <?= count($promo['redemptions']) ?></summary><div class="promo-redemption-list"><?php foreach ($promo['redemptions'] as $redemption): ?><?php $clientName = trim((string) $redemption['first_name'] . ' ' . (string) $redemption['last_name']); $clientName = $clientName !== '' ? $clientName : ((string) $redemption['username'] !== '' ? '@' . $redemption['username'] : 'Клиент #' . (int) $redemption['user_id']); ?><a class="promo-redemption-user" href="/admin/users/<?= (int) $redemption['user_id'] ?>"><strong><?= Web::escape($clientName) ?></strong><span><?= $redemption['username'] ? '@' . Web::escape($redemption['username']) . ' · ' : '' ?>Telegram ID: <?= (int) $redemption['telegram_id'] ?></span><span><?= Web::escape(StatusLabel::get((string) $redemption['status'])) ?> · <?= date('d.m.Y H:i', strtotime((string) $redemption['redeemed_at'])) ?><?= $redemption['subscription_id'] ? ' · подписка #' . (int) $redemption['subscription_id'] : '' ?></span></a><?php endforeach; ?></div></details><?php else: ?><span class="muted">Никто</span><?php endif; ?></td>
            <td><?= $promo['expires_at'] ? date('d.m.Y H:i', strtotime((string) $promo['expires_at'])) : 'без ограничения' ?></td>
            <td><span class="status <?= (int) $promo['is_active'] === 1 ? 'active' : 'canceled' ?>"><?= (int) $promo['is_active'] === -1 ? 'удалён' : ((int) $promo['is_active'] === 1 ? 'активен' : 'выключен') ?></span></td>
            <td><div class="promo-code-actions"><?php if ((int) $promo['is_active'] !== -1): ?><form method="post" action="/admin/promo-codes/<?= rawurlencode((string) $promo['code']) ?>/toggle"><input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><button class="button secondary small"><?= (int) $promo['is_active'] ? 'Выключить' : 'Включить' ?></button></form><form method="post" action="/admin/promo-codes/<?= rawurlencode((string) $promo['code']) ?>/delete" onsubmit="return confirm('Удалить промокод <?= Web::escape($promo['code']) ?>? История активаций будет сохранена.');"><input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><button class="button danger small">Удалить</button></form><?php endif; ?></div></td>
        </tr>
    <?php endforeach; ?>
    <?php if ($promoCodes === []): ?><tr><td colspan="8" class="muted">Промокодов пока нет.</td></tr><?php endif; ?>
    </tbody></table></div>
</section>
