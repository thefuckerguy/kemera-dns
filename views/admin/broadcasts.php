<?php

use Vpn\Cabinet\Core\StatusLabel;
use Vpn\Cabinet\Core\Web;

$oldAudience = (string) Web::old('audience', 'all');
$oldRepeatAudience = (string) Web::old('repeat_audience', $oldAudience);
$oldLinkTexts = Web::old('link_button_text', ['']);
$oldLinkUrls = Web::old('link_button_url', ['']);
$oldLinkTexts = is_array($oldLinkTexts) ? array_values($oldLinkTexts) : [''];
$oldLinkUrls = is_array($oldLinkUrls) ? array_values($oldLinkUrls) : [''];
$oldLinkCount = max(1, min(8, max(count($oldLinkTexts), count($oldLinkUrls))));
$audienceLabels = ['all' => 'Все клиенты', 'active' => 'С активной подпиской', 'expired' => 'С неактивной или без подписки'];
$channelLabels = ['none' => '—', 'pending' => 'Ожидает', 'sent' => 'Опубликовано', 'failed' => 'Ошибка'];
?>
<div class="panel-head">
    <div><div class="eyebrow">Контент</div><h1>Рассылки новостей</h1><p class="muted">Отправляйте новости с кнопками, промокодом или продлением подписки. Повторы идут только клиентам.</p></div>
</div>

<section class="panel broadcast-compose">
    <div class="panel-head"><div><h2>Новая рассылка</h2><p class="muted">Добавьте одно фото или MP4‑видео. Вложение будет одинаковым в боте, канале и кабинете.</p></div></div>
    <form class="form-grid" method="post" enctype="multipart/form-data">
        <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
        <label>Заголовок<input class="field" name="title" value="<?= Web::escape(Web::old('title')) ?>" maxlength="190" required></label>
        <label>Аудитория<select name="audience" data-broadcast-main-audience><?php foreach ($audienceLabels as $value => $label): ?><option value="<?= Web::escape($value) ?>" <?= $oldAudience === $value ? 'selected' : '' ?>><?= Web::escape($label) ?></option><?php endforeach; ?></select></label>
        <label class="wide">Текст новости<textarea name="message" maxlength="3500" rows="7" required><?= Web::escape(Web::old('message')) ?></textarea></label>
        <section class="wide broadcast-buttons-editor" data-broadcast-buttons-editor>
            <div class="broadcast-section-head"><div><h3>Кнопки поста</h3><small class="muted">Каждая кнопка будет показана отдельной строкой под сообщением.</small></div><button class="button secondary small" type="button" data-broadcast-link-add><i class="ph ph-plus" aria-hidden="true"></i> Добавить ссылку</button></div>
            <div class="broadcast-link-list" data-broadcast-link-list>
                <?php for ($index = 0; $index < $oldLinkCount; $index++): ?>
                    <div class="broadcast-link-row" data-broadcast-link-row><input class="field" name="link_button_text[]" maxlength="64" value="<?= Web::escape((string) ($oldLinkTexts[$index] ?? '')) ?>" placeholder="Текст кнопки"><input class="field" type="url" name="link_button_url[]" maxlength="1000" value="<?= Web::escape((string) ($oldLinkUrls[$index] ?? '')) ?>" placeholder="https://example.ru"><button class="icon-button" type="button" data-broadcast-link-remove aria-label="Удалить кнопку"><i class="ph ph-trash" aria-hidden="true"></i></button></div>
                <?php endfor; ?>
            </div>
            <div class="broadcast-action-grid">
                <div class="broadcast-action-card">
                    <label class="checkbox"><input type="checkbox" name="promo_button_enabled" data-broadcast-action-toggle="promo" <?= Web::old('promo_button_enabled', '') !== '' ? 'checked' : '' ?>> Кнопка активации промокода</label>
                    <div class="broadcast-action-fields" data-broadcast-action-fields="promo">
                        <label>Промокод<select name="promo_code"><option value="">Выберите код</option><?php foreach (($promoCodes ?? []) as $promo): ?><option value="<?= Web::escape($promo['code']) ?>" <?= (string) Web::old('promo_code') === (string) $promo['code'] ? 'selected' : '' ?>><?= Web::escape($promo['code']) ?> · <?= Web::escape($promo['plan_name']) ?> · <?= (int) $promo['duration_days'] ?> дн.</option><?php endforeach; ?></select></label>
                        <label>Текст кнопки<input class="field" name="promo_button_text" maxlength="64" value="<?= Web::escape(Web::old('promo_button_text', 'Активировать промокод')) ?>"></label>
                    </div>
                    <?php if (($promoCodes ?? []) === []): ?><small class="muted">Нет активных неисчерпанных промокодов.</small><?php endif; ?>
                </div>
                <div class="broadcast-action-card">
                    <label class="checkbox"><input type="checkbox" name="renew_button_enabled" data-broadcast-action-toggle="renew" <?= Web::old('renew_button_enabled', '') !== '' ? 'checked' : '' ?>> Кнопка продления подписки</label>
                    <div class="broadcast-action-fields" data-broadcast-action-fields="renew"><label>Текст кнопки<input class="field" name="renew_button_text" maxlength="64" value="<?= Web::escape(Web::old('renew_button_text', 'Продлить подписку')) ?>"></label><small class="muted">Если подписок несколько, бот предложит выбор.</small></div>
                </div>
            </div>
        </section>
        <label class="broadcast-media-field"><span>Фото или видео</span><span class="broadcast-media-picker" data-broadcast-media-picker><i class="ph ph-image-square" aria-hidden="true"></i><span><strong data-broadcast-media-name>Выбрать файл</strong><small data-broadcast-media-meta>JPG, PNG, WEBP до 10 МБ или MP4 до 50 МБ</small></span><input type="file" name="media" accept="image/jpeg,image/png,image/webp,video/mp4" data-broadcast-media-input></span></label>
        <div class="broadcast-channel-field" data-broadcast-channel-fields>
            <label class="checkbox"><input type="checkbox" name="publish_to_channel" data-broadcast-channel-toggle <?= Web::old('publish_to_channel', '') !== '' ? 'checked' : '' ?>> Отправить также в Telegram‑канал</label>
            <label>Канал<input class="field" name="channel_chat_id" maxlength="64" value="<?= Web::escape(Web::old('channel_chat_id')) ?>" placeholder="@channel или -100..."></label>
            <small class="muted">Бот должен быть администратором канала с правом публикации.</small>
        </div>
        <div class="wide broadcast-repeat-field" data-broadcast-repeat>
            <label class="checkbox"><input type="checkbox" name="repeat_enabled" data-broadcast-repeat-toggle <?= Web::old('repeat_enabled', '') !== '' ? 'checked' : '' ?>> Повторять сообщение клиентам</label>
            <div class="broadcast-repeat-controls" data-broadcast-repeat-controls>
                <label>Кому повторять<select name="repeat_audience"><?php foreach ($audienceLabels as $value => $label): ?><option value="<?= Web::escape($value) ?>" <?= $oldRepeatAudience === $value ? 'selected' : '' ?>><?= Web::escape($label) ?></option><?php endforeach; ?></select></label>
                <label>Каждые<input class="field" type="number" name="repeat_every" min="1" max="365" value="<?= (int) Web::old('repeat_every', 1) ?>"></label>
                <label>Единица<select name="repeat_unit"><option value="hours" <?= Web::old('repeat_unit', 'days') === 'hours' ? 'selected' : '' ?>>часов</option><option value="days" <?= Web::old('repeat_unit', 'days') === 'days' ? 'selected' : '' ?>>дней</option><option value="weeks" <?= Web::old('repeat_unit', 'days') === 'weeks' ? 'selected' : '' ?>>недель</option></select></label>
                <label>Повторять до<input class="field" type="datetime-local" name="repeat_until" min="<?= date('Y-m-d\\TH:i', strtotime('+1 hour')) ?>" value="<?= Web::escape(Web::old('repeat_until')) ?>"></label>
            </div>
            <small class="muted">Первая отправка начнётся сразу. Перед каждым повтором список клиентов по выбранному статусу подписки собирается заново. В Telegram‑канал такие сообщения не публикуются.</small>
        </div>
        <div class="wide help">С медиафайлом Telegram разрешает до 1000 символов в заголовке и тексте вместе. Без вложения — до 3500 символов. Перед запуском проверьте текст: уже доставленные сообщения отозвать нельзя.</div>
        <div class="wide"><button class="button"><i class="ph ph-paper-plane-tilt" aria-hidden="true"></i>Опубликовать и запустить рассылку</button></div>
    </form>
</section>

<section class="panel"><h2>История</h2><div class="table-wrap"><table><thead><tr><th>ID</th><th>Новость</th><th>Аудитория</th><th>Статус</th><th>Доставлено</th><th>Повтор</th><th>Канал</th><th>Создана</th></tr></thead><tbody>
<?php foreach ($broadcasts as $row): $channelStatus = (string) ($row['channel_status'] ?? 'none'); ?>
    <tr>
        <td><?= (int) $row['id'] ?></td>
        <td><strong><?= Web::escape($row['title']) ?></strong><?php if (($row['media_type'] ?? '') !== ''): ?><div class="broadcast-media-badge"><i class="ph <?= $row['media_type'] === 'video' ? 'ph-video' : 'ph-image' ?>" aria-hidden="true"></i><?= $row['media_type'] === 'video' ? 'Видео' : 'Фото' ?></div><?php endif; ?><?php if (trim((string) ($row['buttons_json'] ?? '')) !== ''): ?><div class="broadcast-media-badge"><i class="ph ph-cursor-click" aria-hidden="true"></i>Кнопки</div><?php endif; ?></td>
        <td><?= Web::escape($audienceLabels[(string) $row['audience']] ?? (string) $row['audience']) ?></td>
        <td><span class="status <?= Web::escape($row['status']) ?>"><?= Web::escape(StatusLabel::get((string) $row['status'])) ?></span></td>
        <td><?= (int) $row['sent_count'] ?> / <?= (int) $row['total_count'] ?><?php if ((int) $row['failed_count'] > 0): ?><small class="broadcast-error-count">ошибок: <?= (int) $row['failed_count'] ?></small><?php endif; ?></td>
        <td><?php if ((int) ($row['repeat_interval_hours'] ?? 0) > 0): ?><strong>Циклов: <?= (int) ($row['repeat_count'] ?? 0) ?></strong><small class="muted broadcast-repeat-summary">след.: <?= Web::escape((string) ($row['scheduled_at'] ?? '—')) ?><br>до <?= Web::escape((string) ($row['repeat_until'] ?? '—')) ?></small><?php else: ?>—<?php endif; ?></td>
        <td><?php if (trim((string) ($row['channel_chat_id'] ?? '')) !== ''): ?><strong><?= Web::escape($row['channel_chat_id']) ?></strong><span class="status <?= Web::escape($channelStatus) ?>"><?= Web::escape($channelLabels[$channelStatus] ?? $channelStatus) ?></span><?php else: ?>—<?php endif; ?><?php if (trim((string) ($row['channel_error'] ?? '')) !== ''): ?><small class="broadcast-error-count" title="<?= Web::escape($row['channel_error']) ?>">см. ошибку</small><?php endif; ?></td>
        <td><?= Web::escape($row['created_at']) ?></td>
    </tr>
<?php endforeach; ?>
<?php if (!$broadcasts): ?><tr><td colspan="8">Рассылок пока нет.</td></tr><?php endif; ?>
</tbody></table></div></section>
