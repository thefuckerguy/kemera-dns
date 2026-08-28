<?php

use Vpn\Cabinet\Core\Web;

$isOwner = ($admin['role'] ?? '') === 'owner';
$has = static fn (string $key): bool => trim((string) ($values[$key] ?? '')) !== '';
$field = static fn (string $postKey, string $settingKey, mixed $default = ''): string => Web::escape(Web::old($postKey, $values[$settingKey] ?? $default));
$sberAutoEnabled = Web::hasOldInput()
    ? Web::old('sber_usdt_enabled', '') !== ''
    : (!isset($values['pricing.sber_usdt_enabled']) || !empty($values['pricing.sber_usdt_enabled']));
$sberRemoteEnabled = Web::hasOldInput()
    ? Web::old('sber_remote_refresh_enabled', '') !== ''
    : (!isset($values['pricing.sber_remote_refresh_enabled']) || !empty($values['pricing.sber_remote_refresh_enabled']));
$sberRate = (float) ($values['pricing.sber_usd_sell_rate'] ?? 0);
$sberUpdatedAt = trim((string) ($values['pricing.sber_rate_updated_at'] ?? ''));
$sberError = trim((string) ($values['pricing.sber_rate_error'] ?? ''));
$sberSource = trim((string) ($values['pricing.sber_rate_source'] ?? ''));
?>
<div class="panel-head">
    <div><div class="eyebrow">Центр управления</div><h1>Настройки</h1><p class="muted">Параметры собраны по тем же категориям, что и основное меню.</p></div>
</div>

<nav class="settings-category-nav" aria-label="Категории настроек">
    <a href="#settings-general"><span>01</span>Сервис</a>
    <a href="#settings-payments"><span>02</span>Оплата и цены</a>
    <a href="#settings-lifecycle"><span>03</span>Подписки</a>
    <a href="#settings-email"><span>04</span>Коммуникации</a>
    <a href="#settings-security"><span>05</span>Система</a>
</nav>

<form class="stack" method="post">
    <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
    <section class="panel form-grid settings-panel settings-panel--service" id="settings-general">
        <div class="settings-panel-head wide"><span>01 · Сервис</span><h2>Основные параметры</h2></div>
        <label class="wide">Название<input class="field" name="app_name" value="<?= $field('app_name', 'app.name', 'DNS Cabinet') ?>" required></label>
    </section>
    <section class="panel form-grid settings-panel settings-panel--service" id="settings-about">
        <div class="settings-panel-head wide"><span>Сервис</span><h2>Публичный блок «О нас»</h2></div>
        <label class="checkbox wide"><input type="checkbox" name="about_enabled" <?= Web::hasOldInput() ? (Web::old('about_enabled', '') !== '' ? 'checked' : '') : (!empty($values['about.enabled']) ? 'checked' : '') ?>> Показывать блок на главной странице</label>
        <label class="wide">Заголовок<input class="field" maxlength="120" name="about_title" value="<?= $field('about_title', 'about.title', 'О нас') ?>" placeholder="О нас"></label>
        <label class="wide">Текст<textarea class="field" rows="6" maxlength="5000" name="about_text" placeholder="Расскажите о сервисе, его задачах и принципах работы"><?= $field('about_text', 'about.text') ?></textarea></label>
        <label>Политика конфиденциальности<input class="field" type="text" inputmode="url" maxlength="1000" name="about_privacy_url" value="<?= $field('about_privacy_url', 'about.privacy_url') ?>" placeholder="/instructions/privacy или https://..."></label>
        <label>Пользовательское соглашение<input class="field" type="text" inputmode="url" maxlength="1000" name="about_terms_url" value="<?= $field('about_terms_url', 'about.terms_url') ?>" placeholder="/instructions/terms или https://..."></label>
        <div class="wide help">Можно указать путь к статье в разделе «Инструкции» или полную HTTP(S)-ссылку. Если поле пустое, соответствующая кнопка не показывается.</div>
    </section>
    <section class="panel form-grid settings-panel">
        <div class="settings-panel-head wide"><span>Сервис</span><h2>Оформление в DNS‑приложениях</h2></div>
        <label class="wide">Текст анонса<textarea class="field" rows="4" maxlength="1000" name="subscription_announcement" placeholder="Например: Добавили новые серверы — обновите подписку"><?= $field('subscription_announcement', 'subscriptions.announcement') ?></textarea></label>
        <label>Кнопка «Вебсайт»<input class="field" type="url" maxlength="1000" name="subscription_website_url" value="<?= $field('subscription_website_url', 'subscriptions.website_url', $cabinetUrl) ?>" placeholder="https://example.ru"></label>
        <label>Кнопка «Поддержка»<input class="field" type="url" maxlength="1000" name="subscription_support_url" value="<?= $field('subscription_support_url', 'subscriptions.support_url', rtrim((string) $cabinetUrl, '/') . '/support') ?>" placeholder="https://t.me/example_support"></label>
        <div class="wide help">Анонс и кнопки передаются в стандартных заголовках <code>Announce</code>, <code>Profile-Web-Page-Url</code> и <code>Support-Url</code>. Их покажут совместимые DNS‑приложения после обновления подписки.</div>
    </section>
    <section class="panel form-grid settings-panel" id="settings-payments">
        <div class="settings-panel-head wide"><span>02 · Оплата и цены</span><h2>Платёжные системы и чеки</h2></div>
        <label class="wide">Crypto Pay token · <?= $has('cryptopay.token') ? '<span class="status active">сохранён</span>' : '' ?><input class="field" type="password" name="cryptopay_token" autocomplete="new-password" placeholder="Оставьте пустым, чтобы не менять"></label>
        <label>ЮKassa Shop ID<input class="field" name="yookassa_shop_id" value="<?= $field('yookassa_shop_id', 'yookassa.shop_id') ?>"></label>
        <label>Ставка НДС<select name="yookassa_vat_code"><?php foreach ([1=>'Без НДС',2=>'НДС 0%',3=>'НДС 10%',4=>'НДС 20%',5=>'Расчётная 10/110',6=>'Расчётная 20/120',7=>'НДС 5%',8=>'НДС 7%',9=>'Расчётная 5/105',10=>'Расчётная 7/107',11=>'НДС 22%',12=>'Расчётная 22/122'] as $vatCode => $vatLabel): ?><option value="<?= $vatCode ?>" <?= (int) Web::old('yookassa_vat_code', $values['yookassa.vat_code'] ?? 1) === $vatCode ? 'selected' : '' ?>><?= Web::escape($vatLabel) ?></option><?php endforeach; ?></select></label>
        <label>Налоговый режим<select name="yookassa_tax_system_code"><?php foreach ([0=>'Не передавать',1=>'ОСН',2=>'УСН — доходы',3=>'УСН — доходы минус расходы',4=>'ЕНВД',5=>'ЕСХН',6=>'Патент'] as $taxCode => $taxLabel): ?><option value="<?= $taxCode ?>" <?= (int) Web::old('yookassa_tax_system_code', $values['yookassa.tax_system_code'] ?? 0) === $taxCode ? 'selected' : '' ?>><?= Web::escape($taxLabel) ?></option><?php endforeach; ?></select></label>
        <label class="wide">Текст позиции в чеке<input class="field" maxlength="128" name="yookassa_receipt_description" value="<?= $field('yookassa_receipt_description', 'yookassa.receipt_description') ?>" placeholder="Например: Доступ DNS «{name}» на {days} дней"></label>
        <div class="wide help">Можно использовать <code>{name}</code> — название тарифа или товара, <code>{days}</code> — срок и <code>{order}</code> — номер заказа. Если поле пустое, название сформируется автоматически.</div>
        <label class="wide">ЮKassa secret key · <?= $has('yookassa.secret_key') ? '<span class="status active">сохранён</span>' : '' ?><input class="field" type="password" name="yookassa_secret_key" autocomplete="new-password" placeholder="Оставьте пустым, чтобы не менять"></label>
        <label class="checkbox wide"><input type="checkbox" name="yookassa_receipt_enabled" <?= Web::hasOldInput() ? (Web::old('yookassa_receipt_enabled', '') !== '' ? 'checked' : '') : (!isset($values['yookassa.receipt_enabled']) || (bool) $values['yookassa.receipt_enabled'] ? 'checked' : '') ?>> Формировать чек ЮKassa</label>
        <div class="wide help">Crypto Pay webhook: <code><?= Web::escape(rtrim((string) $cabinetUrl, '/') . '/webhooks/cryptopay') ?></code><br>ЮKassa webhook: <code><?= Web::escape(rtrim((string) $cabinetUrl, '/') . '/webhooks/yookassa') ?></code></div>
    </section>
    <section class="panel form-grid settings-panel" id="settings-pricing">
        <div class="panel-head wide">
            <div><h2>Цена в USDT</h2><p class="muted">Цены считаются из рублевых по сохранённому курсу продажи USD.</p></div>
            <?php if ($sberRate > 0): ?><span class="status active">1 USDT = <?= number_format($sberRate, 2, ',', ' ') ?> ₽</span><?php else: ?><span class="status pending">курс ещё не получен</span><?php endif; ?>
        </div>
        <label class="checkbox wide"><input type="checkbox" name="sber_usdt_enabled" <?= $sberAutoEnabled ? 'checked' : '' ?>> Автоматически пересчитывать цены в USDT по сохранённому курсу</label>
        <label class="checkbox wide"><input type="checkbox" name="sber_remote_refresh_enabled" <?= $sberRemoteEnabled ? 'checked' : '' ?>> Проверять публичный источник СберБанка раз в час</label>
        <div class="wide help">Публичный адрес СберБанка может блокировать серверные запросы. В этом случае отключите онлайн-проверку и примените курс продажи вручную — пересчёт тарифов, вариантов сроков, товаров, услуг и всех дополнений к тарифам останется автоматическим. Сумма уже созданного заказа не меняется.</div>
        <label>Курс продажи USD, ₽ за 1 USDT<input class="field" type="text" inputmode="decimal" name="sber_manual_rate" value="<?= Web::escape(Web::old('sber_manual_rate', $sberRate > 0 ? number_format($sberRate, 4, '.', '') : '')) ?>" placeholder="Например, 93,75"></label>
        <div class="help">Источник текущего курса: <?= $sberSource === 'manual' ? 'задан вручную' : ($sberSource === 'sber' ? 'СберБанк' : 'не определён') ?>.</div>
        <?php if ($sberUpdatedAt !== ''): ?><div class="muted wide">Последнее успешное обновление: <?= Web::escape($sberUpdatedAt) ?></div><?php endif; ?>
        <?php if ($sberError !== ''): ?><div class="flash error wide">Последняя ошибка: <?= Web::escape($sberError) ?>. Сохранённый курс и цены не изменены.</div><?php endif; ?>
        <?php if ($isOwner): ?><div class="actions wide"><button class="button" type="submit" formaction="/admin/settings/apply-sber-rate">Применить указанный курс</button><button class="button secondary" type="submit" formaction="/admin/settings/refresh-sber-rate">Проверить онлайн-источник</button></div><?php endif; ?>
    </section>
    <section class="panel form-grid settings-panel" id="settings-lifecycle">
        <div class="settings-panel-head wide"><span>03 · Подписки</span><h2>Истекшие подписки</h2></div>
        <label class="checkbox wide"><input type="checkbox" name="expired_cleanup_enabled" <?= Web::hasOldInput() ? (Web::old('expired_cleanup_enabled', '') !== '' ? 'checked' : '') : (!empty($values['subscriptions.expired_cleanup_enabled']) ? 'checked' : '') ?>> Автоматически удалять подписки через 7 дней после окончания</label>
        <div class="wide help">Cron удалит только подписки со статусом «Истекла», которые не были продлены в течение 7 дней. Перед удалением клиенты будут отозваны на всех узлах 3X‑UI. При ошибке узла подписка останется в панели.</div>
        <?php if ($isOwner): ?><div class="actions wide"><button class="button secondary" type="submit" formaction="/admin/settings/cleanup-expired" onclick="return confirm('Удалить все подписки, срок которых закончился более 7 дней назад? Доступы будут отозваны в 3X-UI.')">Удалить подходящие сейчас</button></div><?php endif; ?>
    </section>
    <section class="panel form-grid settings-panel" id="settings-email">
        <div class="settings-panel-head wide"><span>04 · Коммуникации</span><h2>Email и коды подтверждения</h2></div>
        <label>Email отправителя<input class="field" type="email" name="mail_from_email" value="<?= $field('mail_from_email', 'mail.from_email') ?>" placeholder="no-reply@example.ru"></label>
        <label>Имя отправителя<input class="field" name="mail_from_name" value="<?= $field('mail_from_name', 'mail.from_name', $values['app.name'] ?? 'DNS Cabinet') ?>"></label>
        <label>SMTP host<input class="field" name="mail_smtp_host" value="<?= $field('mail_smtp_host', 'mail.smtp_host') ?>" placeholder="smtp.example.ru"></label>
        <label>SMTP port<input class="field" type="number" min="1" max="65535" name="mail_smtp_port" value="<?= (int) Web::old('mail_smtp_port', $values['mail.smtp_port'] ?? 587) ?>"></label>
        <label>Шифрование<select name="mail_smtp_encryption"><option value="tls" <?= Web::old('mail_smtp_encryption', $values['mail.smtp_encryption'] ?? 'tls') === 'tls' ? 'selected' : '' ?>>STARTTLS</option><option value="ssl" <?= Web::old('mail_smtp_encryption', $values['mail.smtp_encryption'] ?? '') === 'ssl' ? 'selected' : '' ?>>SSL/TLS</option><option value="none" <?= Web::old('mail_smtp_encryption', $values['mail.smtp_encryption'] ?? '') === 'none' ? 'selected' : '' ?>>Без шифрования</option></select></label>
        <label>SMTP username<input class="field" name="mail_smtp_username" value="<?= $field('mail_smtp_username', 'mail.smtp_username') ?>"></label>
        <label class="wide">SMTP password · <?= $has('mail.smtp_password') ? '<span class="status active">сохранён</span>' : '' ?><input class="field" type="password" name="mail_smtp_password" autocomplete="new-password" placeholder="Оставьте пустым, чтобы не менять"></label>
        <div class="wide help">Если SMTP host не задан, используется системная PHP-почта. Для регистрации по email адрес отправителя обязателен.</div>
    </section>
    <section class="panel form-grid settings-panel" id="settings-security">
        <div class="settings-panel-head wide"><span>05 · Система</span><h2>Планировщик cron</h2></div>
        <label class="wide">Команда для aaPanel Shell Script<input class="field" readonly value="<?= Web::escape($cronCommand) ?>" onclick="this.select()"></label>
        <div class="wide help">Запускайте команду раз в минуту от системного пользователя сайта. URL-задачи cron и secret в адресе больше не поддерживаются. Пароль текущего администратора меняется в разделе <a href="/admin/profile">«Профиль»</a>.</div>
    </section>
    <?php if ($isOwner): ?>
        <div class="actions"><button class="button" name="action" value="save">Сохранить</button></div>
    <?php else: ?>
        <div class="help">Менять интеграции может только владелец.</div>
    <?php endif; ?>
</form>
