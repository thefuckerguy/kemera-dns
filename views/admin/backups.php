<?php

use Vpn\Cabinet\Core\Web;
use Vpn\Cabinet\Release\ReleaseIdentity;

$isOwner = ($admin['role'] ?? '') === 'owner';
$hasPassword = trim((string) ($values['backups.encryption_password'] ?? '')) !== '';
$statusLabels = [
    'created' => 'создан',
    'sent' => 'отправлен',
    'failed' => 'ошибка',
    'deleted' => 'удалён',
    'analyzed' => 'проверен',
    'recheck_ready' => 'готов к повторной сверке',
    'importing' => 'импортируется',
    'paused' => 'ожидает продолжения',
    'cleanup_failed' => 'ошибка удаления',
    'completed' => 'завершён',
];
?>
<div class="panel-head"><div><h1>Бекапы и перенос</h1><p class="muted">Полное восстановление, безопасный экспорт настроек и перенос клиентов из старого бота.</p></div><span class="tag">v<?= Web::escape(ReleaseIdentity::current()->appVersion()) ?></span></div>

<?php if (!$isOwner): ?>
    <section class="panel"><div class="help">Просматривать этот раздел можно с системным доступом, но создавать бекапы и импортировать пользователей может только владелец.</div></section>
<?php endif; ?>

<div class="backup-admin-grid">
    <section class="panel">
        <div class="panel-head"><div><h2>Автоматический полный бекап</h2><p class="muted">Архив шифруется до отправки в Telegram.</p></div><span class="status <?= !empty($values['backups.auto_enabled']) ? 'active' : 'canceled' ?>"><?= !empty($values['backups.auto_enabled']) ? 'включён' : 'выключен' ?></span></div>
        <form class="stack" method="post" action="/admin/backups/settings">
            <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
            <label class="checkbox"><input type="checkbox" name="auto_enabled" <?= !empty($values['backups.auto_enabled']) ? 'checked' : '' ?>> Создавать и отправлять автоматически</label>
            <div class="form-grid backup-settings-grid">
                <label>ID Telegram-чата<input class="field" name="telegram_chat_id" value="<?= Web::escape($values['backups.telegram_chat_id'] ?? '') ?>" placeholder="-1001234567890"></label>
                <label>Интервал, часов<input class="field" type="number" min="3" max="720" name="interval_hours" value="<?= (int) ($values['backups.interval_hours'] ?? 24) ?>"></label>
                <label>Хранить локально, дней<input class="field" type="number" min="1" max="365" name="retention_days" value="<?= (int) ($values['backups.retention_days'] ?? 14) ?>"></label>
                <label>Пароль шифрования<input class="field" type="password" minlength="12" name="encryption_password" autocomplete="new-password" placeholder="<?= $hasPassword ? 'Пароль уже задан — оставьте пустым' : 'Не менее 12 символов' ?>"></label>
            </div>
            <div class="help">Полный архив содержит базу, персональные и платёжные данные, конфигурацию восстановления и загруженные новости. Пароль не записывается в архив и не отправляется в Telegram.</div>
            <?php if (!empty($values['backups.last_sent_at'])): ?><p class="muted">Последняя отправка: <?= Web::escape($values['backups.last_sent_at']) ?></p><?php endif; ?>
            <?php if (!empty($values['backups.last_error'])): ?><div class="flash error"><?= Web::escape($values['backups.last_error']) ?></div><?php endif; ?>
            <div class="actions"><button class="button" <?= !$isOwner ? 'disabled' : '' ?>>Сохранить расписание</button></div>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head"><div><h2>Создать сейчас</h2><p class="muted">Два независимых формата архива.</p></div><i class="ph ph-shield-check backup-panel-icon" aria-hidden="true"></i></div>
        <div class="backup-action-list">
            <form class="backup-action-card" method="post" action="/admin/backups/full">
                <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
                <div><strong>Полный зашифрованный бекап</strong><span>Вся база и необходимые файлы восстановления.</span></div>
                <div class="actions"><button class="button secondary small" name="backup_action" value="create" <?= !$isOwner ? 'disabled' : '' ?>>Создать</button><button class="button small" name="backup_action" value="create_send" <?= !$isOwner ? 'disabled' : '' ?>>Создать и отправить</button></div>
            </form>
            <form class="backup-action-card" method="post" action="/admin/backups/settings/download">
                <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
                <div><strong>Только настройки</strong><span>Без пользователей, подписок, платежей, переписки, паролей и API-ключей.</span></div>
                <button class="button secondary small" <?= !$isOwner ? 'disabled' : '' ?>>Скачать ZIP</button>
            </form>
            <form class="backup-action-card" method="post" action="/admin/backups/test-telegram">
                <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
                <div><strong>Проверить Telegram</strong><span>Отправит безопасный архив настроек без секретов.</span></div>
                <button class="button secondary small" <?= !$isOwner ? 'disabled' : '' ?>>Отправить тест</button>
            </form>
        </div>
    </section>
</div>

<section class="panel" id="backup-history">
    <div class="panel-head"><div><h2>История архивов</h2><p class="muted">Локальные копии удаляются по заданному сроку, журнал сохраняется.</p></div><span class="tag"><?= count($records) ?></span></div>
    <div class="table-wrap"><table class="backup-history-table"><thead><tr><th>Дата</th><th>Тип</th><th>Файл</th><th>Размер</th><th>Статус</th><th></th></tr></thead><tbody>
    <?php foreach ($records as $record): ?>
        <tr>
            <td><?= Web::escape($record['created_at']) ?></td>
            <td><?= $record['backup_type'] === 'full' ? 'Полный' : 'Настройки' ?></td>
            <td><strong><?= Web::escape($record['filename']) ?></strong><small class="muted backup-hash">SHA-256 <?= Web::escape(substr((string) $record['sha256'], 0, 16)) ?>…</small></td>
            <td><?= number_format((int) $record['size_bytes'] / 1048576, 2, ',', ' ') ?> МБ</td>
            <td><span class="status <?= $record['status'] === 'sent' ? 'active' : ($record['status'] === 'failed' ? 'failed' : 'pending') ?>"><?= Web::escape($statusLabels[$record['status']] ?? $record['status']) ?></span><?php if (!empty($record['error_message'])): ?><small class="backup-error"><?= Web::escape($record['error_message']) ?></small><?php endif; ?></td>
            <td><div class="actions backup-row-actions">
                <?php if (!empty($record['storage_path'])): ?><a class="button secondary small" href="/admin/backups/<?= Web::escape($record['id']) ?>/download">Скачать</a><?php endif; ?>
                <?php if ($isOwner && !empty($record['storage_path'])): ?><form method="post" action="/admin/backups/<?= Web::escape($record['id']) ?>/send"><input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><button class="button secondary small">В Telegram</button></form><?php endif; ?>
            </div></td>
        </tr>
    <?php endforeach; ?>
    <?php if ($records === []): ?><tr><td colspan="6" class="muted">Резервные копии ещё не создавались.</td></tr><?php endif; ?>
    </tbody></table></div>
</section>

<section class="panel" id="import-users">
    <div class="panel-head"><div><h2>Перенос пользователей из старого бота</h2><p class="muted">Можно одновременно выбрать базу роутеров и базу мобильных клиентов.</p></div><span class="tag">SQLite / ZIP</span></div>
    <form class="stack legacy-upload-form" method="post" action="/admin/backups/imports/analyze" enctype="multipart/form-data">
        <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
        <label class="update-dropzone legacy-dropzone">
            <input type="file" name="legacy_backups[]" accept=".zip,.db,.sqlite,.sqlite3,application/zip" multiple required>
            <span class="update-dropzone-icon"><i class="ph ph-database" aria-hidden="true"></i></span>
            <strong>Выберите один или несколько архивов</strong>
            <span>Из ZIP читается только <code>vpn_bot.db</code>; файл <code>.env</code> всегда игнорируется.</span>
            <small>До 100 МБ на один архив</small>
        </label>
        <div class="help">Сначала выполняется проверка без изменения основной базы. Пользователи объединяются только по точному Telegram ID. Совпадение email само по себе не объединяет аккаунты.</div>
        <div><button class="button" <?= !$isOwner ? 'disabled' : '' ?>>Проверить архивы</button></div>
    </form>
</section>

<?php foreach ($imports as $import): ?>
    <?php
    $preview = $previews[(string) $import['id']] ?? null;
    $summary = $import['summary'] ?? [];
    $result = $import['result'] ?? [];
    $isRecheck = ($import['import_mode'] ?? '') === 'recheck' || $import['status'] === 'recheck_ready';
    ?>
    <section class="panel legacy-import-panel">
        <div class="panel-head"><div><h2><?= Web::escape($import['archive_name']) ?></h2><p class="muted">SHA-256 <?= Web::escape(substr((string) $import['source_hash'], 0, 24)) ?>… · <?= Web::escape($import['created_at']) ?></p></div><span class="status <?= $import['status'] === 'completed' ? 'active' : ($import['status'] === 'failed' ? 'failed' : 'pending') ?>"><?= Web::escape($statusLabels[$import['status']] ?? $import['status']) ?></span></div>
        <?php if ($summary): ?>
            <div class="legacy-summary-grid">
                <div><span>Пользователей</span><strong><?= (int) ($summary['users'] ?? 0) ?></strong></div>
                <div><span>Действуют по сроку</span><strong><?= (int) ($summary['active'] ?? 0) ?></strong></div>
                <div><span>Реферальных связей</span><strong><?= (int) ($summary['referrals'] ?? 0) ?></strong></div>
                <div><span>Баланс</span><strong><?= number_format((float) ($summary['balance'] ?? 0), 2, ',', ' ') ?> ₽</strong></div>
            </div>
        <?php endif; ?>
        <?php if ((int) ($summary['flagMismatch'] ?? 0) > 0): ?>
            <div class="help legacy-recheck-note">Найдено расхождений старого флага <code>is_active</code> со сроком: <?= (int) $summary['flagMismatch'] ?>. При переносе главным считается срок окончания подписки.</div>
        <?php endif; ?>
        <?php if (!empty($import['error_message'])): ?><div class="flash error"><?= Web::escape($import['error_message']) ?></div><?php endif; ?>
        <?php if ($import['status'] === 'completed'): ?>
            <div class="help">Новых пользователей: <?= (int) ($result['new_users'] ?? 0) ?>; объединено: <?= (int) ($result['merged_users'] ?? 0) ?>; подписок создано: <?= (int) ($result['new_subscriptions'] ?? 0) ?>; продлено: <?= (int) ($result['extended_subscriptions'] ?? 0) ?>; восстановлено: <?= (int) ($result['subscriptions_repaired'] ?? 0) ?>; ожидают выпуска доступа: <?= (int) ($result['subscriptions_waiting_access'] ?? 0) ?>; перенесён баланс: <?= number_format((float) ($result['balance_imported_rub'] ?? 0), 2, ',', ' ') ?> ₽.</div>
            <?php if ($isOwner): ?>
                <form class="legacy-recheck-form" method="post" action="/admin/backups/imports/<?= Web::escape($import['id']) ?>/recheck" enctype="multipart/form-data">
                    <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
                    <label><strong>Повторно проверить эту базу</strong><span>Загрузите тот же ZIP или SQLite. Система сверит подписки, не дублируя балансы, рефералов и начисления.</span><input class="field" type="file" name="legacy_backup" accept=".zip,.db,.sqlite,.sqlite3,application/zip" required></label>
                    <button class="button secondary small">Загрузить для сверки</button>
                </form>
            <?php endif; ?>
        <?php elseif ($preview !== null): ?>
            <form class="stack" method="post" action="/admin/backups/imports/<?= Web::escape($import['id']) ?>">
                <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
                <div class="legacy-import-options">
                    <label>Тариф по умолчанию<select class="field" name="default_plan_id" required><option value="">Выберите тариф</option><?php foreach ($plans as $plan): ?><option value="<?= (int) $plan['id'] ?>" <?= (int) ($import['selected_plan_id'] ?? 0) === (int) $plan['id'] ? 'selected' : '' ?>><?= Web::escape($plan['name']) ?> · <?= (int) $plan['device_limit'] ?> устройств<?= (int) $plan['traffic_gb'] > 0 ? ' · ' . (int) $plan['traffic_gb'] . ' ГБ' : '' ?><?= (int) $plan['is_active'] ? '' : ' · скрыт' ?></option><?php endforeach; ?></select></label>
                    <label class="checkbox legacy-provision-toggle"><input type="checkbox" name="provision_accesses" checked> <?= $isRecheck ? 'Восстановить' : 'Выпустить' ?> новые доступы в 3X-UI для всех действующих по сроку подписок</label>
                </div>
                <div class="help"><?= $isRecheck ? 'Повторная сверка повторит выдачу только там, где в нашей системе нет активного доступа.' : 'Пользователи, тарифы и сроки будут перенесены, а для действующих сроков будут выпущены новые доступы.' ?> Старые VPN-ключи и Remnawave не импортируются.</div>
                <details class="legacy-users-details"><summary>Индивидуально изменить тарифы <span><?= count($preview['users']) ?> клиентов</span></summary>
                    <div class="table-wrap"><table class="legacy-users-table"><thead><tr><th>Клиент</th><th>Подписка в базе</th><th>Статус у нас</th><th>Рефер</th><th>Баланс</th><th>Тариф</th></tr></thead><tbody>
                    <?php foreach ($preview['users'] as $user): ?>
                        <tr><td><strong><?= Web::escape($user['real_username'] ?: $user['username'] ?: 'Клиент') ?></strong><small class="muted">Telegram <?= Web::escape($user['telegram_id']) ?></small></td><td><strong><?= Web::escape($user['subscription_end_date'] ?: 'нет') ?></strong><small class="muted"><?= !empty($user['source_subscription_active']) ? 'действует по сроку' : 'срок истёк или не указан' ?></small></td><td><?= !empty($user['target_subscription_status']) ? Web::escape((string) $user['target_subscription_status']) . ' · ' . (int) ($user['target_active_accesses'] ?? 0) . ' доступов' : 'нет подписки' ?></td><td><?= Web::escape($user['invited_by'] ?: '—') ?></td><td><?= number_format((float) ($user['partner_balance_rub'] ?? 0), 2, ',', ' ') ?> ₽</td><td><select class="field" name="user_plan[<?= Web::escape($user['telegram_id']) ?>]"><option value="">По умолчанию</option><?php foreach ($plans as $plan): ?><option value="<?= (int) $plan['id'] ?>" <?= (int) ($user['previous_plan_id'] ?? 0) === (int) $plan['id'] ? 'selected' : '' ?>><?= Web::escape($plan['name']) ?></option><?php endforeach; ?></select></td></tr>
                    <?php endforeach; ?>
                    </tbody></table></div>
                </details>
                <label class="checkbox legacy-confirm"><input type="checkbox" required> <?= $isRecheck ? 'Подтверждаю повторную сверку и восстановление отсутствующих доступов' : 'Подтверждаю объединение совпадающих Telegram ID и добавление реферальных балансов из этой независимой базы' ?></label>
                <div><button class="button" <?= !$isOwner ? 'disabled' : '' ?>><?= in_array($import['status'], ['paused', 'failed'], true) ? 'Продолжить с checkpoint' : ($isRecheck ? 'Сверить и восстановить подписки' : 'Импортировать пользователей') ?></button></div>
            </form>
        <?php endif; ?>
    </section>
<?php endforeach; ?>
