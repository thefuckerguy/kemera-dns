<?php

use Vpn\Cabinet\Core\Web;

$isOwner = ($admin['role'] ?? '') === 'owner';
$field = static fn (string $postKey, string $settingKey): string => Web::escape(Web::old($postKey, $values[$settingKey] ?? ''));
$detectedForumId = trim((string) ($values['telegram.detected_support_forum_id'] ?? ''));
$detectedForumTitle = trim((string) ($values['telegram.detected_support_forum_title'] ?? ''));
$confirmedForumId = trim((string) ($values['telegram.support_forum_id'] ?? ''));
$forumConfirmed = $detectedForumId !== '' && $detectedForumId === $confirmedForumId;
$captchaChecked = Web::hasOldInput()
    ? Web::old('telegram_gate_captcha_enabled', '') !== ''
    : in_array((string) ($values['telegram.gate_captcha_enabled'] ?? ''), ['1', 'true'], true);
$subscriptionChecked = Web::hasOldInput()
    ? Web::old('telegram_gate_subscription_enabled', '') !== ''
    : in_array((string) ($values['telegram.gate_subscription_enabled'] ?? ''), ['1', 'true'], true);
?>
<div class="panel-head"><div><div class="eyebrow">Маркетинг и бот</div><h1>Настройки Telegram‑бота</h1><p class="muted">Подключение бота и форума поддержки отделено от системных и тарифных настроек.</p></div><a class="button secondary" href="/admin/bot-menu">Меню и тексты бота</a></div>

<section class="panel forum-detection-card settings-status-card">
    <div class="panel-head"><div><h2>Telegram‑форум поддержки</h2><p class="muted">Добавьте бота в супергруппу с включёнными темами — ID появится автоматически.</p></div><?php if ($forumConfirmed): ?><span class="status active">группа подтверждена</span><?php elseif ($detectedForumId !== ''): ?><span class="status pending">ожидает подтверждения</span><?php endif; ?></div>
    <?php if ($detectedForumId === ''): ?><div class="help">Если событие добавления уже прошло, отправьте в группе <code>/forumid</code>.</div><?php else: ?>
        <div class="forum-detected-grid"><div><span class="muted">Группа</span><strong><?= Web::escape($detectedForumTitle ?: 'Без названия') ?></strong></div><div><span class="muted">ID</span><code><?= Web::escape($detectedForumId) ?></code></div><div><span class="muted">Обнаружена</span><strong><?= Web::escape($values['telegram.detected_support_forum_at'] ?? '') ?></strong></div></div>
        <?php if ($isOwner && !$forumConfirmed): ?><form method="post" action="/admin/bot-settings/confirm-forum" class="actions forum-confirm-action"><input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><button class="button">Подтвердить эту группу</button></form><?php endif; ?>
    <?php endif; ?>
</section>

<form class="panel form-grid" method="post">
    <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
    <label>Username бота<input class="field" name="telegram_username" value="<?= $field('telegram_username', 'telegram.username') ?>" placeholder="my_dns_bot"></label>
    <label>ID форума поддержки<input class="field" name="telegram_support_forum_id" value="<?= $field('telegram_support_forum_id', 'telegram.support_forum_id') ?>" placeholder="-100..."></label>
    <label class="wide">Bot token <?= trim((string) ($values['telegram.token'] ?? '')) !== '' ? '· <span class="status active">сохранён</span>' : '' ?><input class="field" type="password" name="telegram_token" autocomplete="new-password" placeholder="Оставьте пустым, чтобы не менять"></label>
    <div class="wide"><div class="panel-head"><div><h2>Защита от ботов</h2><p class="muted">До главного меню можно включить CAPTCHA, обязательную подписку или обе проверки.</p></div></div></div>
    <label class="checkbox"><input type="checkbox" name="telegram_gate_captcha_enabled" value="1" <?= $captchaChecked ? 'checked' : '' ?>> CAPTCHA с одноразовым примером</label>
    <label class="checkbox"><input type="checkbox" name="telegram_gate_subscription_enabled" value="1" <?= $subscriptionChecked ? 'checked' : '' ?>> Проверять подписку на каналы</label>
    <label class="wide">Обязательные каналы
        <textarea name="telegram_gate_channels" rows="5" placeholder="TOCHKA | @tochka_channel | https://t.me/tochka_channel"><?= Web::escape(Web::old('telegram_gate_channels', $values['telegram.gate_channels'] ?? '')) ?></textarea>
        <small>Один канал на строку: <code>Название | @username | https://t.me/username</code>. Для публичного канала достаточно <code>@username</code>. Для закрытого канала укажите название, ID <code>-100…</code> и invite-ссылку.</small>
    </label>
    <div class="wide help"><strong>Важно:</strong> добавьте бота администратором в каждый обязательный канал. Иначе Telegram не гарантирует проверку статуса чужого пользователя.</div>
    <div class="wide help">Webhook: <code><?= Web::escape(rtrim((string) $cabinetUrl, '/') . '/webhooks/telegram') ?></code></div>
    <?php if ($isOwner): ?><div class="actions wide"><button class="button secondary" name="action" value="save">Сохранить</button><button class="button" name="action" value="save_webhook">Сохранить и подключить webhook</button></div><?php else: ?><div class="help wide">Менять подключение может только владелец.</div><?php endif; ?>
</form>
