<?php

use Vpn\Cabinet\Core\Web;

$callbackLabels = [
    'start' => 'Главное меню (/start)',
    'back' => 'Назад',
    'main' => 'Главное меню',
    'plans' => 'Тарифы и покупка',
    'access' => 'Мой DNS',
    'referral' => 'Реферальная программа',
    'promo' => 'Промокод',
    'instructions' => 'Инструкции',
    'support' => 'Поддержка',
    'web' => 'Личный кабинет',
    'password_reset' => 'Восстановление пароля',
];
$editorButtons = array_map(static fn (array $button): array => [
    'id' => (string) $button['id'],
    'menu_type' => (string) $button['menu_type'],
    'row_number' => (int) $button['row_number'],
    'column_number' => (int) $button['column_number'],
    'label' => (string) $button['label'],
    'emoji' => (string) ($button['emoji'] ?? ''),
    'custom_emoji_id' => (string) ($button['custom_emoji_id'] ?? ''),
    'button_style' => (string) $button['button_style'],
    'action_type' => (string) $button['action_type'],
    'action_value' => (string) $button['action_value'],
    'is_active' => (int) $button['is_active'],
], $buttons);
$oldEditor = [
    'id' => (string) Web::old('id', ''),
    'menu_type' => (string) Web::old('menu_type', 'inline'),
    'row_number' => (int) Web::old('row_number', 1),
    'column_number' => (int) Web::old('column_number', 1),
    'label' => (string) Web::old('label', ''),
    'emoji' => (string) Web::old('emoji', ''),
    'custom_emoji_id' => (string) Web::old('custom_emoji_id', ''),
    'button_style' => (string) Web::old('button_style', 'default'),
    'action_type' => (string) Web::old('action_type', 'callback'),
    'action_value' => (string) Web::old('action_value', 'main'),
    'is_active' => Web::old('is_active_present', '') !== '' ? (Web::old('is_active', '') !== '' ? 1 : 0) : 1,
];
$oldTexts = Web::old('texts', $botTexts);
$oldTexts = is_array($oldTexts) ? $oldTexts : $botTexts;
$oldEnabled = Web::hasOldInput() && Web::old('text_enabled_present', '') !== ''
    ? (array) Web::old('text_enabled', [])
    : ($botTextEnabled ?? array_fill_keys(array_keys($textDefinitions), true));
$openTextEditor = is_array(Web::old('texts', null));
$textGroups = [];
foreach ($textDefinitions as $key => $definition) {
    $textGroups[$definition['category']][$key] = $definition;
}
?>
<div class="panel-head bot-menu-page-head">
    <div><h1>Меню Telegram-бота</h1><p class="muted">Настройте кнопки и сразу посмотрите, как клавиатура будет выглядеть в Telegram.</p></div>
    <button class="button" type="button" data-bot-menu-new>+ Новая кнопка</button>
</div>

<div class="bot-menu-editor" data-bot-menu-editor data-buttons="<?= Web::escape(json_encode($editorButtons, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)) ?>" data-initial="<?= Web::escape(json_encode($oldEditor, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)) ?>">
    <section class="bot-menu-preview-panel" aria-label="Предпросмотр меню Telegram">
        <div class="bot-preview-toolbar">
            <div><span class="eyebrow">Живой предпросмотр</span><strong>Telegram</strong></div>
            <div class="bot-preview-tabs" role="tablist"><button class="active" type="button" data-menu-tab="inline">Под сообщением</button><button type="button" data-menu-tab="reply">Под вводом</button></div>
        </div>
        <div class="telegram-phone">
            <div class="telegram-phone-top"><span class="telegram-phone-avatar">D</span><div><strong>DNS-бот</strong><small>бот</small></div></div>
            <div class="telegram-chat-preview"><div class="telegram-message-preview"><strong>Главное меню</strong><span>Выберите нужный раздел</span></div><div class="telegram-menu-preview" data-menu-canvas></div></div>
            <div class="telegram-input-preview"><span data-reply-hint>Сообщение</span><i>➤</i></div>
        </div>
        <p class="muted bot-preview-note">Нажмите на кнопку в макете, чтобы открыть её настройки. Изменения появляются здесь до сохранения.</p>
    </section>

    <section class="panel bot-menu-form-panel">
        <div class="panel-head"><div><span class="eyebrow">Настройки кнопки</span><h2 data-editor-title>Новая кнопка</h2></div><span class="tag" data-editor-state>не сохранена</span></div>
        <form class="form-grid" method="post" data-bot-menu-form>
            <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><input type="hidden" name="id" value="<?= Web::escape($oldEditor['id']) ?>">
            <label>Расположение<select name="menu_type"><option value="inline">Под сообщением</option><option value="reply">Под полем ввода</option></select></label>
            <label>Подпись<input class="field" name="label" maxlength="64" placeholder="Например, Поддержка" required></label>
            <label>Эмодзи<input class="field" name="emoji" maxlength="16" placeholder="💬"></label>
            <label>Цвет<select name="button_style"><option value="default">Стандартный</option><option value="primary">Синий</option><option value="success">Зелёный</option><option value="danger">Красный</option></select></label>
            <label>Тип действия<select name="action_type"><option value="callback">Раздел бота</option><option value="url">Внешняя ссылка</option></select></label>
            <label>Действие / URL<input class="field" name="action_value" list="bot-actions" placeholder="Выберите раздел или укажите https://..." required><datalist id="bot-actions"><?php foreach ($callbacks as $callback): ?><option value="<?= Web::escape($callback) ?>"><?= Web::escape($callbackLabels[$callback] ?? $callback) ?></option><?php endforeach; ?></datalist></label>
            <div class="wide bot-system-actions"><span>Быстрые системные кнопки</span><button type="button" class="button secondary small" data-quick-action="back" data-quick-label="Назад" data-quick-emoji="‹">‹ Назад</button><button type="button" class="button secondary small" data-quick-action="start" data-quick-label="Главное меню" data-quick-emoji="⌂">⌂ Главное /start</button></div>
            <label>Строка<input class="field" type="number" min="1" max="20" name="row_number" value="1"></label>
            <label>Колонка<input class="field" type="number" min="1" max="8" name="column_number" value="1"></label>
            <div class="wide bot-position-controls"><span>Переместить в макете</span><button type="button" aria-label="Выше" data-move="up">↑</button><button type="button" aria-label="Ниже" data-move="down">↓</button><button type="button" aria-label="Левее" data-move="left">←</button><button type="button" aria-label="Правее" data-move="right">→</button></div>
            <label>Custom emoji ID<input class="field" name="custom_emoji_id" maxlength="64" placeholder="Необязательно"></label>
            <label class="checkbox"><input type="hidden" name="is_active_present" value="1"><input type="checkbox" name="is_active" value="1"> Показывать кнопку пользователям</label>
            <div class="actions wide bot-editor-actions"><button class="button" data-save-button>Добавить кнопку</button><button class="button secondary" type="button" data-bot-menu-reset>Отменить изменения</button></div>
        </form>
    </section>
</div>

<section class="panel bot-menu-list-panel">
    <div class="panel-head"><div><h2>Все кнопки</h2><p class="muted">Выберите кнопку для редактирования или удалите её.</p></div><span class="muted"><?= count($buttons) ?></span></div>
    <div class="bot-button-list">
        <?php foreach ($buttons as $button): ?>
            <article class="bot-button-list-item" data-select-button="<?= Web::escape($button['id']) ?>">
                <button type="button" class="bot-button-summary"><span class="telegram-button-color <?= Web::escape($button['button_style']) ?>"></span><strong><?= Web::escape(trim((string) $button['emoji'] . ' ' . (string) $button['label'])) ?></strong><small><?= $button['menu_type'] === 'inline' ? 'под сообщением' : 'под вводом' ?> · <?= (int) $button['row_number'] ?>:<?= (int) $button['column_number'] ?> · <?= Web::escape($callbackLabels[$button['action_value']] ?? $button['action_value']) ?></small><?php if ((int) $button['is_active'] === 0): ?><span class="tag">выключена</span><?php endif; ?></button>
                <form method="post" action="/admin/bot-menu/<?= Web::escape($button['id']) ?>/delete" onsubmit="return confirm('Удалить эту кнопку?')"><input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><button class="button danger small">Удалить</button></form>
            </article>
        <?php endforeach; ?>
    </div>
</section>

<details class="panel bot-texts-panel" id="bot-texts" <?= $openTextEditor ? 'open' : '' ?>>
    <summary class="bot-texts-summary"><div><span class="eyebrow">Сообщения и подписи</span><h2>Все тексты бота</h2><p class="muted">Раскройте блок, чтобы отредактировать сообщения, подписи и служебные кнопки.</p></div><span class="tag"><?= count($textDefinitions) ?> текстов</span></summary>
    <form class="stack" method="post" action="/admin/bot-menu/texts">
        <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
        <input type="hidden" name="text_enabled_present" value="1">
        <div class="bot-text-groups">
            <?php foreach ($textGroups as $category => $definitions): ?>
                <details class="bot-text-group" <?= $category === array_key_first($textGroups) ? 'open' : '' ?>>
                    <summary><span><?= Web::escape($category) ?></span><small><?= count($definitions) ?></small></summary>
                    <div class="bot-text-grid">
                        <?php foreach ($definitions as $key => $definition): $variables = $definition['variables'] ?? []; $canDisable = \Vpn\Cabinet\Domain\BotTextService::canDisable($key); ?>
                            <div class="bot-text-field <?= $category === 'Кнопки действий' ? 'bot-text-field--compact' : '' ?>">
                                <div class="bot-text-field-head"><span><?= Web::escape($definition['title']) ?></span><?php if ($canDisable): ?><label class="bot-text-toggle"><input type="checkbox" name="text_enabled[<?= Web::escape($key) ?>]" value="1" <?= !empty($oldEnabled[$key]) ? 'checked' : '' ?>><span>Показывать</span></label><?php endif; ?></div>
                                <?php if ($category === 'Кнопки действий'): ?>
                                    <input class="field" name="texts[<?= Web::escape($key) ?>]" maxlength="4000" value="<?= Web::escape($oldTexts[$key] ?? $definition['default']) ?>" required>
                                <?php else: ?>
                                    <textarea name="texts[<?= Web::escape($key) ?>]" maxlength="4000" required><?= Web::escape($oldTexts[$key] ?? $definition['default']) ?></textarea>
                                <?php endif; ?>
                                <?php if ($variables !== []): ?><small>Переменные: <?php foreach ($variables as $variable): ?><code>{<?= Web::escape($variable) ?>}</code> <?php endforeach; ?></small><?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </details>
            <?php endforeach; ?>
        </div>
        <div class="help">Выключенный текст сохраняется в редакторе, но не показывается пользователю. Кнопки сообщения продолжают работать. Поддерживается разметка Telegram: <code>&lt;b&gt;</code>, <code>&lt;i&gt;</code>, <code>&lt;code&gt;</code> и переносы строк.</div>
        <div><button class="button">Сохранить все тексты</button></div>
    </form>
</details>

<div class="help bot-menu-help">Обычные эмодзи работают у всех. Цвета и Custom emoji ID отображаются только в версиях Telegram, которые поддерживают соответствующие поля Bot API.</div>
