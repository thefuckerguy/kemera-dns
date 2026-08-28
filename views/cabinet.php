<?php

use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Web;

$statusLabel = static fn (string $status): string => match ($status) {
    'active', 'paid' => 'Активно',
    'provisioning', 'creating', 'processing' => 'Выполняется',
    'pending' => 'Ожидает оплаты',
    'suspended' => 'Приостановлено',
    'expired' => 'Истекло',
    'canceled' => 'Отменено',
    'failed', 'error' => 'Ошибка',
    default => $status,
};
$canYoo = trim((string) Config::get('yookassa.shop_id')) !== '' && trim((string) Config::get('yookassa.secret_key')) !== '';
$canCrypto = trim((string) Config::get('cryptopay.token')) !== '';
$paymentMethod = static function (array $order): string {
    $payload = json_decode((string) ($order['provider_payload'] ?? ''), true);
    if (is_array($payload) && ($payload['payment_method'] ?? '') === 'referral_balance') {
        return 'Реферальный баланс';
    }
    if (is_array($payload) && ($payload['payment_method'] ?? '') === 'free') {
        return 'Бесплатно';
    }
    return (string) ($order['provider'] ?? '');
};
$activeSubscriptions = array_values(array_filter($subscriptions, static fn (array $subscription): bool => ($subscription['status'] ?? '') === 'active' && strtotime((string) ($subscription['expires_at'] ?? '')) > time()));
$activeSubscriptionCount = count($activeSubscriptions);
$trafficAddonOrders = $trafficAddonOrders ?? [];
$operationCount = count($orders) + count($deviceOrders) + count($trafficAddonOrders) + count($renewalOrders) + count($catalogOrders);
$latestNews = $latestNews ?? [];
$emailAccount = $emailAccount ?? null;
$pendingProfileEmail = (string) ($pendingProfileEmail ?? '');
$telegramLinkUrl = (string) ($telegramLinkUrl ?? '');
$referralCabinetUrl = (string) ($referralCabinetUrl ?? '');
$profileEmail = mb_strtolower(trim((string) ($user['email'] ?? '')));
$profileEmailVerified = !empty($user['email_verified_at']);
$telegramLinked = (int) ($user['telegram_id'] ?? 0) > 0;
?>
<section class="page cabinet-page"><div class="container">
    <section class="cabinet-hero" id="cabinet-top">
        <div class="cabinet-hero-copy">
            <div class="eyebrow">Личный кабинет</div>
            <h1>Добрый день, <?= Web::escape($user['first_name'] ?: 'клиент') ?></h1>
            <p>Ваш доступ, устройства, платежи и поддержка собраны в одном месте.</p>
            <div class="cabinet-hero-metrics"><span><strong><?= $activeSubscriptionCount ?></strong> активных</span><span><strong><?= count($subscriptions) ?></strong> всего</span><span><strong><?= $operationCount ?></strong> операций</span></div>
        </div>
        <div class="cabinet-signal-stage" aria-hidden="true">
            <img class="cabinet-orbital-image" src="/assets/images/night-orbital.png" alt="" width="640" height="427">
            <span class="cabinet-signal-label"><i class="ph <?= $activeSubscriptionCount > 0 ? 'ph-shield-check' : 'ph-clock' ?>" aria-hidden="true"></i><?= $activeSubscriptionCount > 0 ? 'Защита активна' : 'Ожидает подключения' ?></span>
        </div>
    </section>

    <nav class="cabinet-menu" aria-label="Разделы личного кабинета">
        <a href="#subscriptions"><span><i class="ph ph-shield-check" aria-hidden="true"></i></span>Подписки <b><?= count($subscriptions) ?></b></a>
        <a href="#news"><span><i class="ph ph-newspaper" aria-hidden="true"></i></span>Новости <b><?= count($latestNews) ?></b></a>
        <?php if ($catalogProducts): ?><a href="#catalog"><span><i class="ph ph-shopping-bag" aria-hidden="true"></i></span>Товары и услуги</a><?php endif; ?>
        <a href="#promo-code"><span><i class="ph ph-ticket" aria-hidden="true"></i></span>Промокод</a>
        <a href="#operations"><span><i class="ph ph-credit-card" aria-hidden="true"></i></span>Платежи <b><?= $operationCount ?></b></a>
        <a href="#profile"><span><i class="ph ph-user-circle" aria-hidden="true"></i></span>Профиль</a>
        <a href="/support"><span><i class="ph ph-chats-circle" aria-hidden="true"></i></span>Поддержка</a>
    </nav>

    <div class="two-col"><div class="stack" id="subscriptions">
        <div class="section-head cabinet-section-head"><div><div class="eyebrow">Доступ</div><h2>Мои подписки</h2></div><a class="button secondary small" href="/#plans">Новый тариф</a></div>
        <?php if (!$subscriptions): ?><div class="card"><p class="muted">Активных и прошлых подписок пока нет.</p><a class="button" href="/#plans">Выбрать тариф</a></div><?php endif; ?>
        <?php foreach ($subscriptions as $sub): ?>
            <?php $subscriptionName = (string) ($sub['subscription_name'] ?? ''); $subscriptionNameInput = (int) Web::old('subscription_id', 0) === (int) $sub['id'] ? (string) Web::old('subscription_name', $subscriptionName) : $subscriptionName; ?>
            <article class="card cabinet-subscription-card" id="subscription-<?= (int) $sub['id'] ?>">
                <div class="page-head"><div><h2><?= Web::escape($subscriptionName !== '' ? $subscriptionName : $sub['plan_name']) ?></h2><?php if ($subscriptionName !== ''): ?><p class="muted subscription-plan-name">Тариф «<?= Web::escape($sub['plan_name']) ?>»</p><?php endif; ?><span class="status <?= Web::escape($sub['status']) ?>"><?= Web::escape($statusLabel($sub['status'])) ?></span></div><div class="actions"><?php if (in_array($sub['status'], ['active','provisioning','error'], true)): ?><a class="button secondary small" href="/cabinet/onboarding/<?= (int)$sub['id'] ?>">Настроить</a><?php endif; ?><a class="button small" href="<?= Web::escape($sub['view_url']) ?>">Открыть</a></div></div>
                <div class="meta"><span class="pill">до <?= date('d.m.Y H:i', strtotime($sub['expires_at'])) ?></span><span class="pill"><?= (int) $sub['device_limit'] ?> устройств</span><span class="pill"><?= (int) $sub['traffic_gb'] > 0 ? (int) $sub['traffic_gb'] . ' ГБ' : 'безлимитный трафик' ?></span><?php if (!empty($sub['auto_traffic_reset'])): ?><span class="pill">автосброс раз в <?= (int) $sub['traffic_reset_interval_days'] ?> дн.</span><?php endif; ?></div>
                <form class="subscription-name-form" method="post" action="/cabinet/subscriptions/<?= (int) $sub['id'] ?>/name"><input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><input type="hidden" name="subscription_id" value="<?= (int) $sub['id'] ?>"><label>Название подписки<span class="subscription-name-controls"><input class="field" name="subscription_name" maxlength="80" value="<?= Web::escape($subscriptionNameInput) ?>" placeholder="Например, Рабочий ноутбук"><button class="button secondary small">Сохранить</button></span></label></form>
                <label>Ссылка подписки<input class="field" readonly value="<?= Web::escape($sub['public_url']) ?>" onclick="this.select()"></label>
                <?php if ($sub['keys']): ?><details class="subscription-keys-disclosure"><summary><strong>Отдельные ключи</strong><span class="pill"><?= count($sub['keys']) ?></span></summary><div class="key-list"><?php foreach ($sub['keys'] as $key): ?><div class="subscription-key"><strong class="subscription-key-name"><?= Web::escape($key['name']) ?></strong><button type="button" class="button secondary small subscription-key-copy" data-copy-kind="key" data-copy-text="<?= Web::escape($key['value']) ?>"><span data-copy-label>Скопировать</span></button></div><?php endforeach; ?></div></details><?php endif; ?>
                <?php $renewalAvailable = false; foreach ($sub['renewal_periods'] as $period) { if ((int) ($period['is_free'] ?? 0) === 1 || ($canYoo && (float) $period['price_rub'] > 0) || ($canCrypto && (float) $period['price_crypto'] > 0)) { $renewalAvailable = true; break; } } ?>
                <?php if ((int) $sub['plan_is_active'] === 1 && $renewalAvailable): ?>
                    <div class="subscription-renewal"><h3>Продлить подписку</h3><p class="muted">Выберите срок. Он прибавится к текущей дате окончания, а для истёкшей подписки начнётся с момента оплаты.</p><div class="renewal-period-list">
                        <?php foreach ($sub['renewal_periods'] as $period): $periodKey = (string) ($period['period_key'] ?: '0'); ?>
                            <section class="renewal-period"><strong><?= (int) $period['duration_days'] ?> дней</strong><div class="actions">
                                <?php if ((int) ($period['is_free'] ?? 0) === 1): ?><form method="post" action="/cabinet/subscriptions/<?= (int) $sub['id'] ?>/renew/free"><input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><input type="hidden" name="period_key" value="<?= Web::escape($periodKey) ?>"><button class="button small">Продлить бесплатно</button></form><?php endif; ?>
                                <?php if ($canYoo && (float) $period['price_rub'] > 0): ?><form method="post" action="/cabinet/subscriptions/<?= (int) $sub['id'] ?>/renew/yookassa"><input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><input type="hidden" name="period_key" value="<?= Web::escape($periodKey) ?>"><button class="button small"><?= number_format((float) $period['price_rub'], 2, ',', ' ') ?> ₽</button></form><?php endif; ?>
                                <?php if ($canCrypto && (float) $period['price_crypto'] > 0): ?><form method="post" action="/cabinet/subscriptions/<?= (int) $sub['id'] ?>/renew/cryptopay"><input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><input type="hidden" name="period_key" value="<?= Web::escape($periodKey) ?>"><button class="button secondary small"><?= Web::escape($period['price_crypto'] . ' ' . $period['crypto_asset']) ?></button></form><?php endif; ?>
                            </div></section>
                        <?php endforeach; ?>
                    </div></div>
                <?php endif; ?>
                <?php $recurringPolicy = is_array($sub['recurring_policy'] ?? null) ? $sub['recurring_policy'] : null; ?>
                <?php if ($recurringPilotEnabled && $canYoo && (int) $sub['plan_is_active'] === 1): ?>
                    <div class="subscription-renewal">
                        <h3>Автопродление</h3>
                        <?php if ($recurringPolicy && (int) $recurringPolicy['enabled'] === 1 && ($recurringPolicy['mandate_status'] ?? '') === 'ACTIVE'): ?>
                            <p class="muted">Включено: <?= number_format((float) $recurringPolicy['amount'], 2, ',', ' ') ?> ₽ за <?= (int) $recurringPolicy['renewal_period_days'] ?> дней. Следующая попытка <?= date('d.m.Y H:i', strtotime((string) $recurringPolicy['next_attempt_at'])) ?>.</p>
                            <form method="post" action="/cabinet/subscriptions/<?= (int) $sub['id'] ?>/auto-renew/disable"><input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><button class="button secondary small">Отключить автопродление</button></form>
                        <?php elseif ($recurringPolicy && ($recurringPolicy['mandate_status'] ?? '') === 'PENDING'): ?>
                            <p class="muted">Ожидается подтверждение привязки способа оплаты в ЮKassa. Списания ещё не разрешены.</p>
                        <?php else: ?>
                            <p class="muted">Карта привязывается на защищённой странице ЮKassa без списания. Реквизиты карты в кабинете не хранятся.</p>
                            <form class="stack" method="post" action="/cabinet/subscriptions/<?= (int) $sub['id'] ?>/auto-renew">
                                <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
                                <input type="hidden" name="consent_version" value="<?= Web::escape($recurringConsentVersion) ?>">
                                <label>Срок автопродления<select class="field" name="period_key" required><?php foreach ($sub['renewal_periods'] as $period): if ((int) ($period['is_free'] ?? 0) === 1 || (float) $period['price_rub'] <= 0) { continue; } $periodKey = (string) ($period['period_key'] ?: '0'); ?><option value="<?= Web::escape($periodKey) ?>"><?= (int) $period['duration_days'] ?> дней · <?= number_format((float) $period['price_rub'], 2, ',', ' ') ?> ₽</option><?php endforeach; ?></select></label>
                                <label><input type="checkbox" name="consent_accepted" value="1" required> Я согласен сохранить способ оплаты в ЮKassa и выполнять списание выбранной суммы при окончании подписки. Отключение доступно здесь в любое время.</label>
                                <button class="button small">Привязать карту и включить</button>
                            </form>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
                <?php if ($sub['status'] === 'active' && !empty($sub['device_addon_enabled']) && (($canYoo && (float) $sub['device_price_rub'] > 0) || ($canCrypto && (float) $sub['device_price_crypto'] > 0))): ?>
                    <div class="device-upgrade"><h3>Добавить устройства</h3><p class="muted">Лимит увеличится сразу после оплаты и будет действовать до окончания этой подписки.</p>
                        <form class="device-upgrade-form" method="post"><input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><label class="device-upgrade-quantity">Количество<input class="field" type="number" name="quantity" min="1" max="50" value="1" required></label>
                            <div class="device-upgrade-actions">
                                <?php if ($canYoo && (float) $sub['device_price_rub'] > 0): ?><button class="button small" formaction="/cabinet/subscriptions/<?= (int) $sub['id'] ?>/devices/yookassa">ЮKassa · <?= number_format((float) $sub['device_price_rub'], 2, ',', ' ') ?> ₽/шт.</button><?php endif; ?>
                                <?php if ($canCrypto && (float) $sub['device_price_crypto'] > 0): ?><button class="button secondary small" formaction="/cabinet/subscriptions/<?= (int) $sub['id'] ?>/devices/cryptopay">Crypto Bot · <?= Web::escape($sub['device_price_crypto'] . ' ' . $sub['crypto_asset']) ?>/шт.</button><?php endif; ?>
                            </div>
                        </form>
                    </div>
                <?php endif; ?>
                <?php if ($sub['status'] === 'active' && (int) $sub['traffic_gb'] > 0 && !empty($sub['traffic_addon_enabled']) && (int) $sub['traffic_package_gb'] > 0 && (($canYoo && (float) $sub['traffic_price_rub'] > 0) || ($canCrypto && (float) $sub['traffic_price_crypto'] > 0))): ?>
                    <div class="device-upgrade"><h3>Добавить трафик</h3><p class="muted">Один пакет добавит <?= (int) $sub['traffic_package_gb'] ?> ГБ к лимиту этой подписки.</p><form class="device-upgrade-form" method="post"><input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><label class="device-upgrade-quantity">Пакетов<input class="field" type="number" name="quantity" min="1" max="100" value="1" required></label><div class="device-upgrade-actions"><?php if ($canYoo && (float) $sub['traffic_price_rub'] > 0): ?><button class="button small" formaction="/cabinet/subscriptions/<?= (int) $sub['id'] ?>/traffic/yookassa">ЮKassa · <?= number_format((float) $sub['traffic_price_rub'], 2, ',', ' ') ?> ₽/пакет</button><?php endif; ?><?php if ($canCrypto && (float) $sub['traffic_price_crypto'] > 0): ?><button class="button secondary small" formaction="/cabinet/subscriptions/<?= (int) $sub['id'] ?>/traffic/cryptopay">Crypto Bot · <?= Web::escape($sub['traffic_price_crypto'] . ' ' . $sub['crypto_asset']) ?>/пакет</button><?php endif; ?></div></form></div>
                <?php endif; ?>
                <?php if ($sub['status'] === 'active' && !empty($sub['traffic_reset_enabled']) && (($canYoo && (float) $sub['traffic_reset_price_rub'] > 0) || ($canCrypto && (float) $sub['traffic_reset_price_crypto'] > 0))): ?>
                    <div class="device-upgrade"><h3>Сбросить трафик</h3><p class="muted">Счётчики использования на всех узлах 3X‑UI будут обнулены сразу после оплаты.</p><form class="actions" method="post"><input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><?php if ($canYoo && (float) $sub['traffic_reset_price_rub'] > 0): ?><button class="button small" formaction="/cabinet/subscriptions/<?= (int) $sub['id'] ?>/traffic-reset/yookassa">Сбросить · <?= number_format((float) $sub['traffic_reset_price_rub'], 2, ',', ' ') ?> ₽</button><?php endif; ?><?php if ($canCrypto && (float) $sub['traffic_reset_price_crypto'] > 0): ?><button class="button secondary small" formaction="/cabinet/subscriptions/<?= (int) $sub['id'] ?>/traffic-reset/cryptopay">Сбросить · <?= Web::escape($sub['traffic_reset_price_crypto'] . ' ' . $sub['crypto_asset']) ?></button><?php endif; ?></form></div>
                <?php endif; ?>
                <?php if ($sub['status'] === 'error'): ?><div class="flash error"><?= Web::escape($sub['last_error']) ?></div><?php endif; ?>
            </article>
        <?php endforeach; ?>
    </div>

    <aside class="stack">
        <div class="card cabinet-side-card" id="promo-code"><div class="side-card-number">03</div><h2>Промокод</h2>
            <?php if ($promoOffer): ?>
                <p class="muted">Код <code><?= Web::escape($promoOffer['code']) ?></code> даёт тариф «<?= Web::escape($promoOffer['plan_name']) ?>» на <?= (int) $promoOffer['duration_days'] ?> дней.</p>
                <form class="stack promo-choice-form" method="post" action="/cabinet/promo-code">
                    <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><input type="hidden" name="promo_code" value="<?= Web::escape($promoOffer['code']) ?>">
                    <fieldset class="promo-choice-list"><legend>Как применить промокод?</legend>
                        <?php foreach ($promoOffer['subscriptions'] as $promoSubscription): ?>
                            <label class="promo-choice"><input type="radio" name="promo_action" value="extend:<?= (int) $promoSubscription['id'] ?>" required><span><strong>Продлить «<?= Web::escape($promoSubscription['display_name']) ?>» #<?= (int) $promoSubscription['id'] ?></strong><small>Сейчас до <?= date('d.m.Y H:i', strtotime((string) $promoSubscription['expires_at'])) ?></small></span></label>
                        <?php endforeach; ?>
                        <label class="promo-choice"><input type="radio" name="promo_action" value="new" required><span><strong>Получить новую подписку</strong><small>Будет создан отдельный доступ</small></span></label>
                    </fieldset>
                    <button class="button" type="submit">Применить промокод</button>
                </form>
                <form method="post" action="/cabinet/promo-code"><input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><input type="hidden" name="promo_action" value="cancel"><button class="button secondary small" type="submit">Ввести другой код</button></form>
            <?php else: ?>
                <p class="muted">Введите код. Если такой тариф уже есть, можно продлить выбранную подписку или получить новую.</p><form class="stack" method="post" action="/cabinet/promo-code"><input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><label>Код<input class="field" name="promo_code" value="<?= Web::escape(Web::old('promo_code')) ?>" maxlength="32" autocomplete="off" placeholder="DNS-XXXXXXXXXX" required></label><button class="button">Продолжить</button></form>
            <?php endif; ?>
        </div>
        <div class="card cabinet-side-card cabinet-profile-card" id="profile">
            <div class="side-card-number">ПР</div><h2>Профиль</h2>
            <div class="cabinet-profile-statuses">
                <div><i class="ph ph-envelope-simple" aria-hidden="true"></i><span><small>Email кабинета</small><strong><?= $profileEmail !== '' ? Web::escape($profileEmail) : 'не добавлен' ?></strong></span><b class="<?= $profileEmailVerified ? 'is-ready' : '' ?>"><?= $profileEmailVerified ? 'подтверждён' : 'не подтверждён' ?></b></div>
                <div><i class="ph ph-telegram-logo" aria-hidden="true"></i><span><small>Telegram</small><strong><?= $telegramLinked ? (trim((string) ($user['username'] ?? '')) !== '' ? '@' . Web::escape($user['username']) : 'ID ' . (int) $user['telegram_id']) : 'не связан' ?></strong></span><b class="<?= $telegramLinked ? 'is-ready' : '' ?>"><?= $telegramLinked ? 'подключён' : 'доступна привязка' ?></b></div>
                <div><i class="ph ph-password" aria-hidden="true"></i><span><small>Вход по паролю</small><strong><?= $emailAccount ? 'настроен' : 'не настроен' ?></strong></span><b class="<?= $emailAccount ? 'is-ready' : '' ?>"><?= $emailAccount ? 'защищён' : 'можно установить' ?></b></div>
            </div>

            <details class="cabinet-profile-setting" <?= $pendingProfileEmail !== '' ? 'open' : '' ?>>
                <summary><span><i class="ph ph-envelope-simple" aria-hidden="true"></i>Email кабинета</span><i class="ph ph-caret-down" aria-hidden="true"></i></summary>
                <?php if (($recentAuthRequired ?? false) && !$emailAccount): ?><p class="muted">Для изменения recovery email заново войдите по свежей ссылке из Telegram-бота.</p><?php endif; ?>
                <?php if ($pendingProfileEmail !== ''): ?>
                    <p class="muted">Введите шестизначный код, отправленный на <strong><?= Web::escape($pendingProfileEmail) ?></strong>.</p>
                    <form class="stack" method="post" action="/cabinet/profile/email/verify"><input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><?php if (($recentAuthRequired ?? false) && $emailAccount): ?><label>Текущий пароль<input class="field" type="password" name="current_password" autocomplete="current-password" required></label><?php endif; ?><label>Код подтверждения<input class="field" name="code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required></label><button class="button">Подтвердить email</button></form>
                    <form class="stack cabinet-profile-secondary-form" method="post" action="/cabinet/profile/email/request"><input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><?php if (($recentAuthRequired ?? false) && $emailAccount): ?><label>Текущий пароль<input class="field" type="password" name="current_password" autocomplete="current-password" required></label><?php endif; ?><label>Другой email<input class="field" type="email" name="email" maxlength="190" autocomplete="email" required></label><button class="button secondary small">Отправить код на другой адрес</button></form>
                <?php else: ?>
                    <p class="muted">Новый адрес начнёт использоваться только после повторной аутентификации и подтверждения кодом.</p>
                    <form class="stack" method="post" action="/cabinet/profile/email/request"><input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><?php if (($recentAuthRequired ?? false) && $emailAccount): ?><label>Текущий пароль<input class="field" type="password" name="current_password" autocomplete="current-password" required></label><?php endif; ?><label><?= $profileEmail === '' ? 'Добавить email' : 'Новый email' ?><input class="field" type="email" name="email" value="<?= Web::escape(Web::old('email', $profileEmail)) ?>" maxlength="190" autocomplete="email" required></label><button class="button"><?= $profileEmail === '' ? 'Добавить и подтвердить' : 'Изменить email' ?></button></form>
                <?php endif; ?>
            </details>

            <details class="cabinet-profile-setting">
                <summary><span><i class="ph ph-password" aria-hidden="true"></i><?= $emailAccount ? 'Изменить пароль' : 'Установить пароль' ?></span><i class="ph ph-caret-down" aria-hidden="true"></i></summary>
                <?php if ($profileEmailVerified): ?>
                    <form class="stack" method="post" action="/cabinet/profile/password"><input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><?php if ($emailAccount): ?><label>Текущий пароль<input class="field" type="password" name="current_password" autocomplete="current-password" required></label><?php endif; ?><label>Новый пароль<input class="field" type="password" name="new_password" minlength="10" maxlength="200" autocomplete="new-password" required></label><label>Повторите новый пароль<input class="field" type="password" name="new_password_confirmation" minlength="10" maxlength="200" autocomplete="new-password" required></label><button class="button"><?= $emailAccount ? 'Изменить пароль' : 'Установить пароль' ?></button></form>
                <?php else: ?><p class="muted">Сначала добавьте и подтвердите email кабинета.</p><?php endif; ?>
            </details>

            <details class="cabinet-profile-setting">
                <summary><span><i class="ph ph-telegram-logo" aria-hidden="true"></i>Telegram-аккаунт</span><i class="ph ph-caret-down" aria-hidden="true"></i></summary>
                <?php if ($telegramLinked): ?><p class="muted">Telegram уже связан с кабинетом. Через него можно получать сообщения, обращаться в поддержку и восстанавливать пароль.</p>
                <?php elseif ($telegramLinkUrl !== ''): ?><p class="muted">Ссылка действует 15 минут. Откройте бота и нажмите Start — профиль свяжется автоматически.</p><a class="button" href="<?= Web::escape($telegramLinkUrl) ?>" target="_blank" rel="noopener"><i class="ph ph-telegram-logo" aria-hidden="true"></i>Связать Telegram</a>
                <?php else: ?><p class="muted">Для привязки сначала подтвердите email и установите пароль, затем обновите страницу.</p><?php endif; ?>
            </details>
        </div>
        <?php if ($referralProfile && (int) $referralProfile['is_enabled'] === 1): ?><div class="card cabinet-side-card cabinet-referral-card" id="referrals"><div class="side-card-number">РФ</div><h2>Реферальная программа</h2><div class="meta"><span class="pill"><?= Web::escape($referralProfile['commission_percent']) ?>%</span><span class="pill"><?= (int) $referralStats['attracted'] ?> приглашено</span><span class="pill">доступно <?= number_format((float) $referralProfile['balance_rub'], 2, ',', ' ') ?> ₽</span><span class="pill">заработано <?= number_format((float) $referralStats['earned'], 2, ',', ' ') ?> ₽</span></div><div class="cabinet-referral-links"><label>Ссылка на личный кабинет<span><input class="field" readonly value="<?= Web::escape($referralCabinetUrl) ?>" onclick="this.select()"><button class="button secondary small" type="button" data-copy-text="<?= Web::escape($referralCabinetUrl) ?>"><i class="ph ph-copy" aria-hidden="true"></i><b data-copy-label>Скопировать</b></button></span></label><label>Ссылка через Telegram-бота<span><input class="field" readonly value="<?= Web::escape($referralUrl) ?>" onclick="this.select()"><button class="button secondary small" type="button" data-copy-text="<?= Web::escape($referralUrl) ?>"><i class="ph ph-copy" aria-hidden="true"></i><b data-copy-label>Скопировать</b></button></span></label></div><p class="muted">Баланс можно использовать при покупке тарифа. Заявка на вывод по СБП создаётся в Telegram-боте.</p><?php if ($referralRules !== ''): ?><p class="muted"><?= nl2br(Web::escape($referralRules), false) ?></p><?php endif; ?></div><?php endif; ?>
        <div class="card cabinet-side-card cabinet-support-card"><div class="side-card-number">05</div><h2>Нужна помощь?</h2><p class="muted">Диалог синхронизируется с Telegram и веб‑кабинетом.</p><a class="button secondary" href="/support">Открыть поддержку</a></div>
    </aside></div>

    <section class="section cabinet-news" id="news">
        <div class="section-head cabinet-section-head"><div><div class="eyebrow">Важное</div><h2>Последние новости</h2></div><span class="pill">последние 5</span></div>
        <?php if ($latestNews): ?><div class="cabinet-news-grid">
            <?php foreach ($latestNews as $news): $newsMedia = trim((string) ($news['media_filename'] ?? '')); ?>
                <article class="card cabinet-news-card <?= $newsMedia !== '' ? 'cabinet-news-card--media' : '' ?>">
                    <?php if ($newsMedia !== '' && ($news['media_type'] ?? '') === 'photo'): ?><img class="cabinet-news-media" src="/news/media/<?= rawurlencode($newsMedia) ?>" alt="" loading="lazy"><?php endif; ?>
                    <?php if ($newsMedia !== '' && ($news['media_type'] ?? '') === 'video'): ?><video class="cabinet-news-media" controls preload="metadata"><source src="/news/media/<?= rawurlencode($newsMedia) ?>" type="video/mp4"></video><?php endif; ?>
                    <div class="cabinet-news-body"><div class="cabinet-news-meta"><span><i class="ph ph-calendar-blank" aria-hidden="true"></i><?= date('d.m.Y H:i', strtotime((string) $news['created_at'])) ?></span></div><h3><?= Web::escape($news['title']) ?></h3><p><?= nl2br(Web::escape($news['message']), false) ?></p></div>
                </article>
            <?php endforeach; ?>
        </div><?php else: ?><div class="card cabinet-news-empty"><i class="ph ph-newspaper" aria-hidden="true"></i><div><strong>Новостей пока нет</strong><span>Здесь появятся важные обновления сервиса.</span></div></div><?php endif; ?>
    </section>

    <?php if ($catalogProducts): ?><div class="section" id="catalog"><div class="section-head"><div><div class="eyebrow">Дополнительно</div><h2>Услуги и товары</h2></div></div><div class="pricing-grid">
        <?php foreach ($catalogProducts as $product): ?><article class="card"><span class="pill"><?= $product['item_type'] === 'product' ? 'Товар' : 'Услуга' ?></span><h2><?= Web::escape($product['name']) ?></h2><p class="muted"><?= nl2br(Web::escape($product['description']), false) ?></p><form class="actions" method="post"><input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><?php if ($canYoo && (float) $product['price_rub'] > 0): ?><button class="button" formaction="/cabinet/catalog/<?= rawurlencode($product['code']) ?>/yookassa"><?= number_format((float) $product['price_rub'], 2, ',', ' ') ?> ₽</button><?php endif; ?><?php if ($canCrypto && (float) $product['price_crypto'] > 0): ?><button class="button secondary" formaction="/cabinet/catalog/<?= rawurlencode($product['code']) ?>/cryptopay"><?= Web::escape($product['price_crypto'] . ' ' . $product['crypto_asset']) ?></button><?php endif; ?></form></article><?php endforeach; ?>
    </div><p class="muted">После успешной оплаты автоматически создастся обращение в поддержку с данными заказа.</p></div><?php endif; ?>

    <div class="section cabinet-operations" id="operations"><div class="section-head cabinet-section-head"><div><div class="eyebrow">История</div><h2>Последние операции</h2></div></div><div class="table-wrap"><table><thead><tr><th>Заказ</th><th>Назначение</th><th>Сумма</th><th>Способ</th><th>Статус</th><th>Дата</th></tr></thead><tbody>
        <?php foreach ($orders as $order): $method = $paymentMethod($order); ?><tr><td><code><?= Web::escape(substr($order['public_id'], 0, 8)) ?></code></td><td><?= Web::escape($order['plan_name']) ?></td><td><?= $method === 'Бесплатно' ? '—' : Web::escape($order['amount'] . ' ' . $order['currency']) ?></td><td><?= Web::escape($method) ?></td><td><span class="status <?= Web::escape($order['status']) ?>"><?= Web::escape($statusLabel($order['status'])) ?></span></td><td><?= date('d.m.Y H:i', strtotime($order['created_at'])) ?></td></tr><?php endforeach; ?>
        <?php foreach ($deviceOrders as $order): ?><tr><td><code><?= Web::escape(substr($order['public_id'], 0, 8)) ?></code></td><td>+<?= (int) $order['quantity'] ?> устройств</td><td><?= Web::escape($order['amount'] . ' ' . $order['currency']) ?></td><td><?= Web::escape($order['provider']) ?></td><td><span class="status <?= Web::escape($order['status']) ?>"><?= Web::escape($statusLabel($order['status'])) ?></span></td><td><?= date('d.m.Y H:i', strtotime($order['created_at'])) ?></td></tr><?php endforeach; ?>
        <?php foreach ($trafficAddonOrders as $order): ?><tr><td><code><?= Web::escape(substr($order['public_id'], 0, 8)) ?></code></td><td><?= $order['addon_type'] === 'traffic_reset' ? 'Сброс трафика' : '+' . ((int) $order['quantity'] * (int) $order['unit_gb']) . ' ГБ трафика' ?></td><td><?= Web::escape($order['amount'] . ' ' . $order['currency']) ?></td><td><?= Web::escape($order['provider']) ?></td><td><span class="status <?= Web::escape($order['status']) ?>"><?= Web::escape($statusLabel($order['status'])) ?></span></td><td><?= date('d.m.Y H:i', strtotime($order['created_at'])) ?></td></tr><?php endforeach; ?>
        <?php foreach ($renewalOrders as $order): $isFreeRenewal = ($order['provider'] ?? '') === 'free'; ?><tr><td><code><?= Web::escape(substr($order['public_id'], 0, 8)) ?></code></td><td>Продление «<?= Web::escape($order['plan_name']) ?>» на <?= (int) $order['duration_days'] ?> дней</td><td><?= $isFreeRenewal ? '—' : Web::escape($order['amount'] . ' ' . $order['currency']) ?></td><td><?= $isFreeRenewal ? 'Бесплатно' : Web::escape($order['provider']) ?></td><td><span class="status <?= Web::escape($order['status']) ?>"><?= Web::escape($statusLabel($order['status'])) ?></span></td><td><?= date('d.m.Y H:i', strtotime($order['created_at'])) ?></td></tr><?php endforeach; ?>
        <?php foreach ($catalogOrders as $order): ?><tr><td><code><?= Web::escape(substr($order['public_id'], 0, 8)) ?></code></td><td><?= Web::escape($order['product_name']) ?></td><td><?= Web::escape($order['amount'] . ' ' . $order['currency']) ?></td><td><?= Web::escape($order['provider']) ?></td><td><span class="status <?= Web::escape($order['status']) ?>"><?= Web::escape($statusLabel($order['status'])) ?></span></td><td><?= date('d.m.Y H:i', strtotime($order['created_at'])) ?></td></tr><?php endforeach; ?>
        <?php if (!$orders && !$deviceOrders && !$trafficAddonOrders && !$renewalOrders && !$catalogOrders): ?><tr><td colspan="6">Операций пока нет.</td></tr><?php endif; ?>
    </tbody></table></div></div>
</div></section>
