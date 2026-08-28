<?php

use Vpn\Cabinet\Core\Web;

$fields = [
    'notice_expired' => ['Срок подписки закончился', 'Показывается вместо серверов и ключей после даты окончания подписки.'],
    'notice_deleted' => ['Подписка удалена', 'Показывается по старой sub-ссылке после полного удаления подписки.'],
    'notice_device_limit' => ['Превышен лимит устройств', 'Показывается новому устройству, когда все доступные слоты уже заняты.'],
    'notice_hwid_missing' => ['Приложение не передаёт HWID', 'Показывается клиенту, который не отправил ни один поддерживаемый идентификатор устройства.'],
];
$oldPlanId = (int) Web::old('plan_id', 0);
$reminderValues = is_array($reminderValues ?? null) ? $reminderValues : [];
$reminderHistory = is_array($reminderHistory ?? null) ? $reminderHistory : [];
$reminderLabels = [7 => 'За 7 дней', 3 => 'За 3 дня', 1 => 'За 1 день', 0 => 'В день окончания'];
$reminderStatuses = ['sent' => 'Отправлено', 'failed' => 'Ошибка', 'processing' => 'Отправляется'];
$reminderEnabledChecked = Web::old('reminder_form', '') === '1'
    ? Web::old('enabled', '') !== ''
    : !empty($reminderValues['enabled']);
?>
<div class="panel-head">
    <div><h1>Примечания и напоминания</h1><p class="muted">Управляйте сообщениями в Telegram, служебными ответами и постоянной информацией для тарифов.</p></div>
</div>

<section class="panel subscription-reminders-panel" id="subscription-reminders">
    <div class="panel-head"><div><h2>Напоминания об окончании подписки</h2><p class="muted">Бот отправит клиенту отдельное сообщение за 7, 3, 1 день и в день окончания.</p></div><span class="tag"><?= count($reminderHistory) ?> в истории</span></div>
    <form class="stack" method="post" action="/admin/subscription-notices/reminders">
        <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
        <input type="hidden" name="reminder_form" value="1">
        <div class="subscription-reminder-settings">
            <label class="checkbox subscription-reminder-toggle"><input type="checkbox" name="enabled" <?= $reminderEnabledChecked ? 'checked' : '' ?>> Отправлять автоматические напоминания</label>
            <label>Начинать отправку с<input class="field" type="number" name="send_hour" min="0" max="23" value="<?= (int) Web::old('send_hour', $reminderValues['send_hour'] ?? 10) ?>"><small>Час по часовому поясу системы, от 0 до 23.</small></label>
        </div>
        <div class="subscription-reminder-texts">
            <?php foreach ($reminderLabels as $days => $label): ?>
                <label>
                    <span><?= Web::escape($label) ?></span>
                    <textarea name="text_<?= (int) $days ?>" maxlength="3500" rows="6" required><?= Web::escape((string) Web::old('text_' . $days, $reminderValues['text_' . $days] ?? '')) ?></textarea>
                </label>
            <?php endforeach; ?>
        </div>
        <div class="help">Доступны переменные: <code>{subscription}</code> — название подписки, <code>{plan}</code> — тариф, <code>{expires}</code> — дата окончания, <code>{days}</code> — оставшиеся дни. Под каждым сообщением будут кнопки продления и открытия подписки.</div>
        <div><button class="button"><i class="ph ph-bell-ringing" aria-hidden="true"></i>Сохранить напоминания</button></div>
    </form>

    <details class="subscription-reminder-history" <?= $reminderHistory ? '' : 'open' ?>>
        <summary>История автоматических отправок</summary>
        <div class="table-wrap"><table><thead><tr><th>Клиент</th><th>Подписка</th><th>Этап</th><th>Окончание</th><th>Статус</th><th>Отправлено</th></tr></thead><tbody>
        <?php foreach ($reminderHistory as $row): $status = (string) ($row['status'] ?? 'processing'); ?>
            <tr>
                <td><strong><?= (int) $row['telegram_id'] ?></strong><?php if (trim((string) ($row['username'] ?? '')) !== ''): ?><small class="muted">@<?= Web::escape($row['username']) ?></small><?php endif; ?></td>
                <td><strong><?= Web::escape($row['subscription_name'] ?? $row['plan_name'] ?? '') ?></strong><small class="muted">ID <?= (int) $row['subscription_id'] ?></small></td>
                <td><?= Web::escape($reminderLabels[(int) $row['reminder_days']] ?? ((int) $row['reminder_days'] . ' дн.')) ?></td>
                <td><?= Web::escape(date('d.m.Y H:i', strtotime((string) $row['expires_at']))) ?></td>
                <td><span class="status <?= Web::escape($status) ?>"><?= Web::escape($reminderStatuses[$status] ?? $status) ?></span><?php if (trim((string) ($row['error_message'] ?? '')) !== ''): ?><small class="subscription-reminder-error" title="<?= Web::escape($row['error_message']) ?>"><?= Web::escape(mb_substr((string) $row['error_message'], 0, 120)) ?></small><?php endif; ?></td>
                <td><?= trim((string) ($row['sent_at'] ?? '')) !== '' ? Web::escape(date('d.m.Y H:i', strtotime((string) $row['sent_at']))) : '—' ?></td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$reminderHistory): ?><tr><td colspan="6">Напоминания ещё не отправлялись.</td></tr><?php endif; ?>
        </tbody></table></div>
    </details>
</section>

<section class="panel" id="permanent-notices">
    <div class="panel-head"><div><h2>Постоянные примечания</h2><p class="muted">Показываются на странице подписки постоянно и передаются поддерживаемым приложениям в поле Announce.</p></div><span class="tag"><?= count($customNotices) ?> шт.</span></div>
    <form class="form-grid subscription-note-create" method="post" action="/admin/subscription-notices/custom">
        <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
        <label>Заголовок<input class="field" name="title" maxlength="160" value="<?= Web::escape(Web::old('title')) ?>" placeholder="Например, Технические работы" required></label>
        <label>Где показывать<select name="plan_id"><option value="0">Во всех тарифах</option><?php foreach ($plans as $plan): ?><option value="<?= (int) $plan['id'] ?>" <?= $oldPlanId === (int) $plan['id'] ? 'selected' : '' ?>><?= Web::escape($plan['name']) ?><?= (int) $plan['is_active'] ? '' : ' · выключен' ?></option><?php endforeach; ?></select></label>
        <label class="wide">Текст примечания<textarea name="body" maxlength="2000" rows="5" placeholder="Информация, которую должен увидеть пользователь" required><?= Web::escape(Web::old('body')) ?></textarea></label>
        <label>Порядок<input class="field" type="number" name="sort_order" min="-10000" max="10000" value="<?= (int) Web::old('sort_order', 100) ?>"></label>
        <label class="checkbox"><input type="checkbox" name="is_active" <?= Web::hasOldInput() ? (Web::old('is_active', '') !== '' ? 'checked' : '') : 'checked' ?>> Показывать примечание</label>
        <div class="actions wide"><button class="button"><i class="ph ph-plus" aria-hidden="true"></i>Создать примечание</button></div>
    </form>

    <?php if ($customNotices): ?>
        <div class="subscription-note-admin-list">
            <?php foreach ($customNotices as $notice): ?>
                <details class="subscription-note-admin-item">
                    <summary>
                        <span><i class="ph ph-note-pencil" aria-hidden="true"></i><strong><?= Web::escape($notice['title']) ?></strong></span>
                        <span class="subscription-note-admin-meta"><b><?= $notice['plan_id'] === null ? 'Все тарифы' : Web::escape($notice['plan_name'] ?? 'Тариф удалён') ?></b><em class="status <?= (int) $notice['is_active'] ? 'active' : 'pending' ?>"><?= (int) $notice['is_active'] ? 'показывается' : 'скрыто' ?></em></span>
                    </summary>
                    <form class="form-grid subscription-note-edit" method="post" action="/admin/subscription-notices/custom">
                        <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
                        <input type="hidden" name="id" value="<?= Web::escape($notice['id']) ?>">
                        <label>Заголовок<input class="field" name="title" maxlength="160" value="<?= Web::escape($notice['title']) ?>" required></label>
                        <label>Где показывать<select name="plan_id"><option value="0" <?= $notice['plan_id'] === null ? 'selected' : '' ?>>Во всех тарифах</option><?php foreach ($plans as $plan): ?><option value="<?= (int) $plan['id'] ?>" <?= (int) ($notice['plan_id'] ?? 0) === (int) $plan['id'] ? 'selected' : '' ?>><?= Web::escape($plan['name']) ?><?= (int) $plan['is_active'] ? '' : ' · выключен' ?></option><?php endforeach; ?></select></label>
                        <label class="wide">Текст примечания<textarea name="body" maxlength="2000" rows="5" required><?= Web::escape($notice['body']) ?></textarea></label>
                        <label>Порядок<input class="field" type="number" name="sort_order" min="-10000" max="10000" value="<?= (int) $notice['sort_order'] ?>"></label>
                        <label class="checkbox"><input type="checkbox" name="is_active" <?= (int) $notice['is_active'] ? 'checked' : '' ?>> Показывать примечание</label>
                        <div class="actions wide"><button class="button secondary"><i class="ph ph-floppy-disk" aria-hidden="true"></i>Сохранить</button></div>
                    </form>
                    <form class="subscription-note-delete" method="post" action="/admin/subscription-notices/custom/<?= rawurlencode((string) $notice['id']) ?>/delete" onsubmit="return confirm('Удалить это постоянное примечание?');">
                        <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
                        <button class="button danger small" type="submit"><i class="ph ph-trash" aria-hidden="true"></i>Удалить</button>
                    </form>
                </details>
            <?php endforeach; ?>
        </div>
    <?php else: ?>
        <div class="subscription-note-empty"><i class="ph ph-note-blank" aria-hidden="true"></i><span>Постоянных примечаний пока нет.</span></div>
    <?php endif; ?>
</section>

<section class="panel">
    <div class="panel-head"><div><h2>Служебные примечания</h2><p class="muted">Заменяют серверы и ключи, когда реальный доступ выдавать нельзя.</p></div></div>
    <form class="stack" method="post" action="/admin/subscription-notices">
        <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
        <div class="form-grid subscription-notice-grid">
            <?php foreach ($fields as $field => [$label, $hint]): ?>
                <label class="wide">
                    <span><?= Web::escape($label) ?></span>
                    <textarea name="<?= Web::escape($field) ?>" maxlength="1000" required><?= Web::escape(Web::old($field, $values[$field] ?? '')) ?></textarea>
                    <small><?= Web::escape($hint) ?></small>
                </label>
            <?php endforeach; ?>
        </div>
        <div class="help">В sub-ответе приложение получает только нерабочую локальную конфигурацию с этим названием. Реальные адреса серверов, UUID и ключи не передаются.</div>
        <div><button class="button">Сохранить служебные примечания</button></div>
    </form>
</section>
