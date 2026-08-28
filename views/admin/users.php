<?php
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Web;
$returnQuery = http_build_query(array_filter([
    'q' => (string) ($filters['q'] ?? ''),
    'status' => (string) ($filters['status'] ?? 'all') !== 'all' ? (string) $filters['status'] : '',
    'plan_id' => (int) ($filters['plan_id'] ?? 0) > 0 ? (string) (int) $filters['plan_id'] : '',
    'tag' => (string) ($filters['tag'] ?? ''),
], static fn (string $value): bool => $value !== ''));
$returnTo = '/admin/users' . ($returnQuery !== '' ? '?' . $returnQuery : '');
?>
<div class="panel-head clients-page-head">
    <div><h1>Клиенты <span class="title-count"><?= count($users) ?></span></h1><p class="muted">Пользователи бота и личного кабинета. Нажмите на имя, чтобы открыть карточку.</p></div>
    <div class="actions"><a class="button small" href="/admin/users/new">Создать клиента</a><?php if ($selectedUser): ?><a class="button secondary small" href="/admin/users/<?= (int) $selectedUser['id'] ?>#manual-subscription">Создать подписку</a><a class="button secondary small" href="/admin/users/<?= (int) $selectedUser['id'] ?>#demo-subscription">Выдать демо</a><?php endif; ?></div>
</div>

<form class="panel client-filters" method="get">
    <input class="field" type="search" name="q" value="<?= Web::escape($filters['q']) ?>" placeholder="ID, @username, email, тег или имя…">
    <select name="status">
        <option value="all" <?= $filters['status'] === 'all' ? 'selected' : '' ?>>Все статусы</option>
        <option value="active" <?= $filters['status'] === 'active' ? 'selected' : '' ?>>С активной подпиской</option>
        <option value="expired" <?= $filters['status'] === 'expired' ? 'selected' : '' ?>>Без активной подписки</option>
        <option value="without" <?= $filters['status'] === 'without' ? 'selected' : '' ?>>Без подписок</option>
        <option value="blocked" <?= $filters['status'] === 'blocked' ? 'selected' : '' ?>>Заблокированные</option>
    </select>
    <select name="plan_id"><option value="">Все тарифы</option><?php foreach (($filterPlans ?? $plans ?? []) as $filterPlan): ?><option value="<?= (int) $filterPlan['id'] ?>" <?= (int) ($filters['plan_id'] ?? 0) === (int) $filterPlan['id'] ? 'selected' : '' ?>><?= Web::escape($filterPlan['name']) ?><?= isset($filterPlan['is_active']) && !(int) $filterPlan['is_active'] ? ' (архив)' : '' ?></option><?php endforeach; ?></select>
    <select name="tag"><option value="">Все теги</option><?php foreach ($tags as $tag): ?><option value="<?= Web::escape($tag) ?>" <?= $filters['tag'] === $tag ? 'selected' : '' ?>><?= Web::escape($tag) ?></option><?php endforeach; ?></select>
    <button class="button">Найти</button><a class="button secondary" href="/admin/users">Сброс</a>
</form>

<form id="bulk-users-form" method="post" action="/admin/users/bulk" class="panel bulk-client-bar" data-bulk-users-form>
    <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
    <input type="hidden" name="return_to" value="<?= Web::escape($returnTo) ?>">
    <div class="bulk-client-summary">
        <strong>Массовые действия</strong>
        <label class="bulk-select-all"><input type="checkbox" data-bulk-users-select-all> Выбрать всех в списке</label>
        <span class="muted" data-bulk-users-count>Выбрано: 0</span>
    </div>
    <div class="bulk-client-controls">
        <label>Действие
            <select name="action" data-bulk-users-action>
                <option value="">Выберите действие</option>
                <option value="device_limit">Изменить лимит устройств</option>
                <option value="change_plan">Изменить тариф</option>
                <option value="extend">Продлить подписку</option>
                <option value="unblock">Разблокировать клиентов</option>
                <option value="block">Заблокировать клиентов</option>
            </select>
        </label>
        <label data-bulk-users-field="device_limit" hidden>Новый лимит
            <input class="field" type="number" name="device_limit" min="1" max="100" value="1" disabled>
        </label>
        <label data-bulk-users-field="change_plan" hidden>Новый тариф
            <select name="plan_id" disabled><option value="">Выберите тариф</option><?php foreach (($plans ?? []) as $plan): ?><option value="<?= (int) $plan['id'] ?>" <?= (int) $plan['target_count'] < 1 ? 'disabled' : '' ?>><?= Web::escape($plan['name']) ?> · <?= (int) $plan['device_limit'] ?> устр.<?= (int) $plan['target_count'] < 1 ? ' · нет узлов' : '' ?></option><?php endforeach; ?></select>
        </label>
        <label data-bulk-users-field="extend" hidden>Добавить дней
            <input class="field" type="number" name="days" min="1" max="3650" value="30" disabled>
        </label>
        <button class="button small" type="submit">Применить</button>
    </div>
    <small class="muted bulk-client-note">Изменение подписки применяется к основной подписке каждого клиента: действующей с самым поздним сроком или последней, если активной нет.</small>
</form>

<datalist id="client-tags"><?php foreach ($tags as $tag): ?><option value="<?= Web::escape($tag) ?>"><?php endforeach; ?></datalist>
<div class="clients-workspace <?= $selectedUser ? 'has-client-preview' : '' ?>"><section class="panel client-table-panel">
    <div class="table-wrap"><table class="clients-table">
        <thead><tr><th><input type="checkbox" aria-label="Выбрать всех клиентов в списке" data-bulk-users-select-all></th><th>Telegram ID</th><th>Клиент</th><th>Тег</th><th>С нами</th><th>Подписка</th><th>Лимит</th><th>Трафик</th><th>Онлайн</th><th>Статус</th></tr></thead>
        <tbody>
        <?php foreach ($users as $user):
            $withUs = max(0, (int) floor((time() - strtotime((string) $user['created_at'])) / 86400));
            $expiresAt = (string) ($user['latest_expires_at'] ?? '');
            $days = $expiresAt !== '' ? (int) ceil((strtotime($expiresAt) - time()) / 86400) : null;
            $online = $user['last_seen_at'] && strtotime((string) $user['last_seen_at']) >= time() - 600;
        ?>
            <tr class="<?= (int) $user['is_blocked'] ? 'blocked-row' : '' ?>">
                <td><input type="checkbox" form="bulk-users-form" name="user_ids[]" value="<?= (int) $user['id'] ?>" data-bulk-user-checkbox></td>
                <td><code><?= Web::escape($user['telegram_id']) ?></code><br><small class="muted">Telegram</small></td>
                <td><a href="/admin/users?selected=<?= (int) $user['id'] ?>"><strong><?= Web::escape($user['username'] ?: trim((string) $user['first_name'] . ' ' . (string) $user['last_name']) ?: 'Без имени') ?></strong></a><br><small class="muted"><?= Web::escape($user['email'] ?: ($user['receipt_email'] ?? '')) ?></small></td>
                <td>
                    <form class="quick-tag" method="post" action="/admin/users/<?= (int) $user['id'] ?>/tag">
                        <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><input type="hidden" name="return_to" value="/admin/users">
                        <input class="field" list="client-tags" name="tag" value="<?= Web::escape($user['tag']) ?>" placeholder="без тега"><button class="icon-button" title="Сохранить">✓</button>
                    </form>
                </td>
                <td><strong><?= $withUs ?> д.</strong></td>
                <td><?php if ($days === null): ?><span class="muted">—</span><?php elseif ($days > 0 && (int) $user['active_count'] > 0): ?><strong class="status active"><?= $days ?> дн.</strong><?php else: ?><strong class="status canceled"><?= abs($days) ?> дн. назад</strong><?php endif; ?><?php if (trim((string) ($user['latest_plan_name'] ?? '')) !== ''): ?><small class="muted client-plan-name"><?= Web::escape($user['latest_plan_name']) ?></small><?php endif; ?></td>
                <td><span class="metric-badge"><?= (int) ($user['latest_device_limit'] ?? 0) ?: '—' ?></span></td>
                <td><?= (int) ($user['latest_traffic_gb'] ?? 0) > 0 ? (int) $user['latest_traffic_gb'] . ' ГБ' : '<span class="muted">∞</span>' ?></td>
                <td><span class="online-dot <?= $online ? 'is-online' : '' ?>"></span><?= $online ? ' сейчас' : '<span class="muted">—</span>' ?></td>
                <td><?= (int) $user['is_blocked'] ? '<span class="status canceled">заблокирован</span>' : ((int) $user['active_count'] ? '<span class="status active">активен</span>' : '<span class="muted">без подписки</span>') ?></td>
            </tr>
        <?php endforeach; ?>
        <?php if ($users === []): ?><tr><td colspan="10"><div class="empty-state"><strong>Клиенты не найдены</strong><span>Измените параметры поиска.</span></div></td></tr><?php endif; ?>
        </tbody>
    </table></div>
</section>
<?php if ($selectedUser):
    $selectedName = trim((string) $selectedUser['first_name'] . ' ' . (string) $selectedUser['last_name']) ?: ($selectedUser['username'] ?: 'Клиент #' . $selectedUser['id']);
    $selectedDays = $selectedUser['expires_at'] ? (int) ceil((strtotime((string) $selectedUser['expires_at']) - time()) / 86400) : null;
    $selectedActive = $selectedDays !== null && $selectedDays > 0 && $selectedUser['subscription_status'] === 'active';
    $selectedSource = json_decode((string) ($selectedUser['source_provider_payload'] ?? ''), true);
    $selectedDemo = is_array($selectedSource) && ($selectedSource['kind'] ?? '') === 'demo';
    $selectedSubscriptionUrl = $selectedUser['subscription_token'] ? rtrim((string) Config::get('app.subscription_url'), '/') . '/s/' . $selectedUser['subscription_token'] : '';
?>
<aside class="client-preview">
    <div class="client-preview-head"><span class="client-avatar"><?= Web::escape(mb_strtoupper(mb_substr($selectedName, 0, 1))) ?></span><div><strong><?= Web::escape($selectedName) ?></strong><small>ID <?= Web::escape($selectedUser['telegram_id']) ?></small></div><a class="preview-close" href="/admin/users" aria-label="Закрыть">×</a></div>
    <div class="preview-status"><span class="status <?= $selectedActive ? 'active' : 'canceled' ?>"><?= $selectedActive ? 'активная подписка' : 'нет активной подписки' ?></span><?php if ($selectedDemo): ?><span class="tag">Демо</span><?php endif; ?></div>
    <div class="preview-days"><strong><?= $selectedDays === null ? '—' : max(0, $selectedDays) ?></strong><span><?= $selectedDays === null ? 'подписка не создана' : 'дней доступа' ?></span></div>
    <dl class="preview-details"><div><dt>Тариф</dt><dd><?= Web::escape($selectedUser['plan_name'] ?: '—') ?></dd></div><div><dt>Устройства</dt><dd><?= $selectedUser['device_limit'] ? (int) $selectedUser['device_limit'] : '—' ?></dd></div><div><dt>Трафик</dt><dd><?= $selectedUser['traffic_gb'] === null ? '—' : ((int) $selectedUser['traffic_gb'] > 0 ? (int) $selectedUser['traffic_gb'] . ' ГБ' : 'Безлимит') ?></dd></div><div><dt>Тег</dt><dd><?= Web::escape($selectedUser['tag'] ?: 'Без тега') ?></dd></div></dl>
    <?php if ($selectedUser['subscription_id']): ?><div class="preview-actions"><?php foreach ([30 => '+30 дней', 7 => '+7 дней'] as $days => $label): ?><form method="post" action="/admin/subscriptions/<?= (int) $selectedUser['subscription_id'] ?>/days"><input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><input type="hidden" name="user_id" value="<?= (int) $selectedUser['id'] ?>"><input type="hidden" name="days" value="<?= $days ?>"><button class="button <?= $days === 7 ? 'secondary' : '' ?> small"><?= $label ?></button></form><?php endforeach; ?></div><?php endif; ?>
    <div class="preview-links"><a class="button" href="/admin/users/<?= (int) $selectedUser['id'] ?>"><?= $selectedUser['subscription_id'] ? 'Открыть карточку' : 'Создать подписку' ?></a><?php if ($selectedSubscriptionUrl !== ''): ?><a class="button secondary" href="<?= Web::escape($selectedSubscriptionUrl . '/view') ?>" target="_blank" rel="noopener">Подключение</a><?php endif; ?></div>
</aside>
<?php endif; ?></div>
