<?php use Vpn\Cabinet\Core\Web; use Vpn\Cabinet\Core\StatusLabel; $withdrawals = $withdrawals ?? []; $isOwner = ($admin['role'] ?? '') === 'owner'; ?>
<div class="panel-head">
    <div><div class="eyebrow">Маркетинг и бот</div><h1>Партнёрская программа</h1><p class="muted">Правила, выводы и партнёрские кампании собраны в одном разделе.</p></div>
</div>
<section class="panel" id="partner-settings"><div class="panel-head"><div><h2>Настройки программы</h2><p class="muted">Общие условия для всех партнёров.</p></div></div><form class="form-grid" method="post" action="/admin/promotions/settings"><input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><label class="checkbox wide"><input type="checkbox" name="referrals_enabled" <?= !isset($referralValues['referrals.enabled']) || !empty($referralValues['referrals.enabled']) ? 'checked' : '' ?>> Партнёрская программа включена</label><label>Базовый процент<input class="field" type="number" min="0" max="100" step="0.01" name="referrals_default_percent" value="<?= Web::escape($referralValues['referrals.default_percent'] ?? 10) ?>"></label><label>Мин. сумма заказа, ₽<input class="field" type="number" min="0" step="0.01" name="referrals_minimum_order_rub" value="<?= Web::escape($referralValues['referrals.minimum_order_rub'] ?? 0) ?>"></label><label class="checkbox"><input type="checkbox" name="referrals_balance_payments_enabled" <?= !isset($referralValues['referrals.balance_payments_enabled']) || !empty($referralValues['referrals.balance_payments_enabled']) ? 'checked' : '' ?>> Оплата тарифов с баланса</label><label class="checkbox"><input type="checkbox" name="referrals_withdrawals_enabled" <?= !isset($referralValues['referrals.withdrawals_enabled']) || !empty($referralValues['referrals.withdrawals_enabled']) ? 'checked' : '' ?>> Вывод по СБП</label><label>Мин. сумма вывода, ₽<input class="field" type="number" min="1" step="0.01" name="referrals_minimum_withdrawal_rub" value="<?= Web::escape($referralValues['referrals.minimum_withdrawal_rub'] ?? 500) ?>"></label><label class="wide">Общие правила<textarea class="field" rows="5" name="referrals_description"><?= Web::escape($referralValues['referrals.description'] ?? '') ?></textarea></label><?php if ($isOwner): ?><div class="actions wide"><button class="button">Сохранить правила</button></div><?php else: ?><div class="help wide">Менять общие правила может только владелец.</div><?php endif; ?></form></section>
<div class="help promotion-help"><strong>Как добавить кампанию.</strong> Сначала создайте клиента вручную или дождитесь его регистрации в боте. Затем укажите Telegram ID и название — система выдаст готовую ссылку.</div>
<div class="stats promotion-stats">
    <div class="stat"><strong><?= (int) $summary['campaigns'] ?></strong><span>активных кампаний</span></div>
    <div class="stat"><strong><?= (int) $summary['attracted'] ?></strong><span>привлечено</span></div>
    <div class="stat"><strong><?= (int) $summary['paid'] ?></strong><span>платных клиентов</span></div>
    <div class="stat"><strong><?= number_format((float) $summary['revenue'], 0, ',', ' ') ?> ₽</strong><span>доход в рублях</span></div>
</div>
<section class="panel">
    <h2>Новая кампания</h2>
    <form class="promotion-create" method="post">
        <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
        <input class="field" inputmode="numeric" name="telegram_id" value="<?= Web::escape(Web::old('telegram_id')) ?>" placeholder="Telegram ID клиента" required>
        <input class="field" name="name" value="<?= Web::escape(Web::old('name')) ?>" placeholder="Название кампании, например TikTok Август" required>
        <button class="button">Добавить</button>
    </form>
</section>
<section class="panel" id="withdrawals">
    <div class="panel-head"><div><h2>Вывод реферального баланса по СБП</h2><p class="muted">Сумма резервируется на балансе сразу после создания заявки.</p></div><span class="muted"><?= count($withdrawals) ?></span></div>
    <?php if ($withdrawals === []): ?><div class="empty-state"><strong>Заявок пока нет</strong><span>Они появятся после запроса пользователя в Telegram-боте.</span></div><?php else: ?>
    <div class="table-wrap"><table class="referral-withdrawals-table"><thead><tr><th>Клиент</th><th>Сумма</th><th>Телефон СБП</th><th>Дата</th><th>Статус</th><th>Действия</th></tr></thead><tbody>
    <?php foreach ($withdrawals as $withdrawal): ?>
        <tr>
            <td><a href="/admin/users/<?= (int) $withdrawal['user_id'] ?>"><strong><?= Web::escape($withdrawal['username'] ?: $withdrawal['first_name'] ?: $withdrawal['telegram_id']) ?></strong></a><br><code><?= Web::escape($withdrawal['telegram_id']) ?></code></td>
            <td><strong><?= number_format((float) $withdrawal['amount_rub'], 2, ',', ' ') ?> ₽</strong></td>
            <td><code><?= Web::escape($withdrawal['phone']) ?></code></td>
            <td><?= Web::escape($withdrawal['requested_at']) ?><?php if ($withdrawal['processed_at']): ?><br><small class="muted">обработано <?= Web::escape($withdrawal['processed_at']) ?></small><?php endif; ?></td>
            <td><span class="status <?= Web::escape($withdrawal['status']) ?>"><?= Web::escape(StatusLabel::get((string) $withdrawal['status'])) ?></span><?php if ($withdrawal['admin_comment']): ?><br><small class="muted"><?= Web::escape($withdrawal['admin_comment']) ?></small><?php endif; ?></td>
            <td><?php if ($withdrawal['status'] === 'pending'): ?><form class="referral-withdrawal-actions" method="post"><input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><input class="field compact" name="comment" maxlength="500" placeholder="Комментарий"><button class="button small" formaction="/admin/referral-withdrawals/<?= Web::escape($withdrawal['id']) ?>/paid">Выплачено</button><button class="button secondary small danger" formaction="/admin/referral-withdrawals/<?= Web::escape($withdrawal['id']) ?>/rejected" onclick="return confirm('Отклонить заявку и вернуть сумму на баланс?')">Отклонить</button></form><?php else: ?>—<?php endif; ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?>
</section>
<section class="panel">
    <div class="panel-head"><h2>Кампании</h2><span class="muted"><?= count($campaigns) ?></span></div>
    <?php if ($campaigns === []): ?><div class="empty-state"><strong>Кампаний пока нет</strong><span>Добавьте первую через форму выше.</span></div><?php else: ?>
    <div class="table-wrap"><table class="campaign-table"><thead><tr><th>Кампания</th><th>Владелец</th><th>Ссылка</th><th>Привлечено</th><th>Оплатили</th><th>Доход</th><th>Статус</th></tr></thead><tbody>
    <?php foreach ($campaigns as $campaign):
        $link = $botUsername !== '' ? 'https://t.me/' . $botUsername . '?start=ref_' . $campaign['code'] : 'ref_' . $campaign['code'];
    ?>
        <tr>
            <td><strong><?= Web::escape($campaign['name']) ?></strong><br><small class="muted"><?= Web::escape($campaign['created_at']) ?></small></td>
            <td><a href="/admin/users/<?= (int) $campaign['owner_user_id'] ?>"><?= Web::escape($campaign['username'] ?: $campaign['first_name'] ?: $campaign['telegram_id']) ?></a><br><code><?= Web::escape($campaign['telegram_id']) ?></code></td>
            <td><input class="field compact referral-link" readonly value="<?= Web::escape($link) ?>" onclick="this.select()"></td>
            <td><?= (int) $campaign['attracted_count'] ?></td><td><?= (int) $campaign['paid_count'] ?></td><td><?= number_format((float) $campaign['revenue_rub'], 0, ',', ' ') ?> ₽</td>
            <td><form method="post" action="/admin/promotions/<?= Web::escape($campaign['id']) ?>/toggle"><input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><button class="button secondary small"><?= (int) $campaign['is_active'] ? 'Активна' : 'Выключена' ?></button></form></td>
        </tr>
    <?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?>
</section>
