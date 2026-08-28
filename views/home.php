<?php

use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Web;

$canYoo = trim((string) Config::get('yookassa.shop_id')) !== '' && trim((string) Config::get('yookassa.secret_key')) !== '';
$canCrypto = trim((string) Config::get('cryptopay.token')) !== '';
$cryptoPrice = static fn (mixed $value): string => rtrim(rtrim(number_format((float) $value, 8, '.', ''), '0'), '.');
$isRouterPlan = static function (array $plan): bool {
    $code = mb_strtolower(trim((string) ($plan['code'] ?? '')));
    $name = mb_strtolower(trim((string) ($plan['name'] ?? '')));

    return str_contains($code, 'router') || str_contains($name, 'роутер');
};
$standardPlans = array_values(array_filter($plans, static fn (array $plan): bool => !$isRouterPlan($plan)));
$routerPlans = array_values(array_filter($plans, $isRouterPlan));
$planGroups = array_values(array_filter([
    ['key' => 'standard', 'title' => '', 'description' => '', 'plans' => $standardPlans],
    ['key' => 'router', 'title' => 'Тарифы для роутеров', 'description' => 'Два отдельных варианта для домашнего роутера: общий или расширенный доступ.', 'plans' => $routerPlans],
], static fn (array $group): bool => $group['plans'] !== []));
$aboutEnabled = (bool) Config::get('about.enabled', false);
$aboutTitle = trim((string) Config::get('about.title', 'О нас')) ?: 'О нас';
$aboutText = trim((string) Config::get('about.text', ''));
$safeArticleUrl = static function (mixed $value): string {
    $url = trim((string) $value);
    if ($url === '' || preg_match('/[\r\n]/', $url) === 1) {
        return '';
    }
    if (str_starts_with($url, '/')) {
        return !str_starts_with($url, '//') && !str_contains($url, '\\') ? $url : '';
    }
    $parts = parse_url($url);
    return is_array($parts)
        && in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
        && trim((string) ($parts['host'] ?? '')) !== ''
        && !isset($parts['user'], $parts['pass'])
            ? $url
            : '';
};
$privacyUrl = $safeArticleUrl(Config::get('about.privacy_url', ''));
$termsUrl = $safeArticleUrl(Config::get('about.terms_url', ''));
?>
<section class="hero"><div class="container hero-grid"><div><div class="eyebrow">DNS без лишних сложностей</div><h1>Один доступ.<br>Все ваши устройства.</h1><p class="lead">Выберите тариф, оплатите удобным способом и получите собственную ссылку подписки. Управление, инструкции и живая поддержка — в одном месте.</p><div class="hero-actions"><a class="button" href="#plans">Выбрать тариф</a><?php if ($user): ?><a class="button secondary" href="/cabinet">Открыть кабинет</a><?php else: ?><a class="button secondary" href="/login">Войти через Telegram</a><?php endif; ?></div></div><div class="hero-card"><div class="eyebrow">Подключение</div><strong class="hero-number">3</strong><h2>шага до готового DNS</h2><p class="muted">Оплатите тариф, откройте личную ссылку и добавьте её в любое совместимое приложение.</p></div></div></section>
<section class="section" id="plans"><div class="container"><h2 class="section-title">Тарифы</h2><p class="section-copy">Выберите удобный срок покупки. Сроки и цены продления могут отличаться и отображаются в личном кабинете.</p>
<?php foreach ($planGroups as $group): ?>
<div class="plan-group plan-group--<?= Web::escape($group['key']) ?>">
<?php if ($group['title'] !== ''): ?><div class="plan-group-head"><div class="eyebrow">DNS для дома</div><h3><?= Web::escape($group['title']) ?></h3><p class="muted"><?= Web::escape($group['description']) ?></p></div><?php endif; ?>
<div class="grid plan-grid plan-grid--<?= Web::escape($group['key']) ?>">
<?php foreach ($group['plans'] as $plan): ?>
    <article class="card plan-card">
        <div class="eyebrow"><?= Web::escape($plan['code']) ?></div>
        <h2><?= Web::escape($plan['name']) ?></h2>
        <p class="muted"><?= Web::escape($plan['description']) ?></p>
        <div class="meta"><span class="pill">до <?= (int) $plan['device_limit'] ?> устройств</span><span class="pill"><?= (int) $plan['traffic_gb'] ? (int) $plan['traffic_gb'] . ' ГБ' : 'безлимитный трафик' ?></span><span class="pill"><?= (int) $plan['show_keys'] ? 'ключи видны' : 'ключи скрыты' ?></span></div>
        <div class="plan-purchase-periods">
            <?php foreach ($plan['purchase_periods'] as $period): $isFree = (int) ($period['is_free'] ?? 0) === 1; $hasRub = !$isFree && (float) $period['price_rub'] > 0; $hasCrypto = !$isFree && (float) $period['price_crypto'] > 0; $periodKey = (string) ($period['period_key'] ?: '0'); ?>
                <section class="plan-purchase-period">
                    <div class="plan-period-summary"><strong><?= (int) $period['duration_days'] ?> дней</strong><span class="muted"><?php if ($isFree): ?>Бесплатно<?php elseif ($hasRub): ?><?= number_format((float) $period['price_rub'], 2, ',', ' ') ?> ₽<?php endif; ?><?php if (!$isFree && $hasRub && $hasCrypto): ?> · <?php endif; ?><?php if (!$isFree && $hasCrypto): ?><?= Web::escape($cryptoPrice($period['price_crypto'])) ?> <?= Web::escape($period['crypto_asset']) ?><?php endif; ?><?php if (!$isFree && !$hasRub && !$hasCrypto): ?>по промокоду<?php endif; ?></span></div>
                    <?php if ($user): ?><div class="actions plan-period-actions">
                        <?php if ($isFree): ?><form method="post" action="/checkout/<?= (int) $plan['id'] ?>/free"><input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><input type="hidden" name="period_key" value="<?= Web::escape($periodKey) ?>"><button class="button small">Подключить бесплатно</button></form><?php endif; ?>
                        <?php if ($hasRub && $canYoo): ?><form method="post" action="/checkout/<?= (int) $plan['id'] ?>/yookassa"><input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><input type="hidden" name="period_key" value="<?= Web::escape($periodKey) ?>"><button class="button small">ЮKassa</button></form><?php endif; ?>
                        <?php if ($hasCrypto && $canCrypto): ?><form method="post" action="/checkout/<?= (int) $plan['id'] ?>/cryptopay"><input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><input type="hidden" name="period_key" value="<?= Web::escape($periodKey) ?>"><button class="button secondary small">Crypto Bot</button></form><?php endif; ?>
                        <?php if ($hasRub && $referralProfile && $referralBalancePaymentsEnabled): $enoughBalance = (float) $referralProfile['balance_rub'] + 0.00001 >= (float) $period['price_rub']; ?><form method="post" action="/checkout/<?= (int) $plan['id'] ?>/referral_balance"><input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>"><input type="hidden" name="period_key" value="<?= Web::escape($periodKey) ?>"><button class="button secondary small" <?= $enoughBalance ? '' : 'disabled title="Недостаточно средств"' ?>>Баланс · <?= number_format((float) $referralProfile['balance_rub'], 2, ',', ' ') ?> ₽</button></form><?php endif; ?>
                    </div><?php endif; ?>
                </section>
            <?php endforeach; ?>
        </div>
        <?php if ($user): ?><a class="button secondary" href="/cabinet#promo-code">Активировать промокод</a><?php else: ?><a class="button" href="/login">Войти для покупки</a><?php endif; ?>
    </article>
<?php endforeach; ?>
</div></div>
<?php endforeach; ?>
</div></section>
<?php if ($aboutEnabled): ?>
<section class="section about-section" id="about"><div class="container"><div class="about-card">
    <div class="about-content">
        <div class="eyebrow">О сервисе</div>
        <h2><?= Web::escape($aboutTitle) ?></h2>
        <?php if ($aboutText !== ''): ?><p><?= nl2br(Web::escape($aboutText)) ?></p><?php endif; ?>
    </div>
    <?php if ($privacyUrl !== '' || $termsUrl !== ''): ?><div class="about-actions" aria-label="Правовые документы">
        <?php if ($privacyUrl !== ''): ?><a class="button secondary" href="<?= Web::escape($privacyUrl) ?>"><i class="ph ph-shield-check" aria-hidden="true"></i><span>Политика конфиденциальности</span><i class="ph ph-arrow-up-right" aria-hidden="true"></i></a><?php endif; ?>
        <?php if ($termsUrl !== ''): ?><a class="button secondary" href="<?= Web::escape($termsUrl) ?>"><i class="ph ph-file-text" aria-hidden="true"></i><span>Пользовательское соглашение</span><i class="ph ph-arrow-up-right" aria-hidden="true"></i></a><?php endif; ?>
    </div><?php endif; ?>
</div></div></section>
<?php endif; ?>
