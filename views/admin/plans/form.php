<?php

use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Web;

$value = static fn (string $key, mixed $default = ''): string => Web::escape(Web::old($key, $plan[$key] ?? $default));
$hasOldInput = Web::hasOldInput();
$oldNodes = $hasOldInput && is_array(Web::old('target_nodes', [])) ? array_map('intval', Web::old('target_nodes', [])) : [];
$oldInbounds = $hasOldInput && is_array(Web::old('target_inbounds', [])) ? Web::old('target_inbounds', []) : [];
$sberAutoEnabled = (bool) Config::get('pricing.sber_usdt_enabled', true);
$sberRate = (float) Config::get('pricing.sber_usd_sell_rate', 0);
$defaultPeriod = static fn (): array => [
    'period_key' => '',
    'duration_days' => (int) ($plan['duration_days'] ?? 30),
    'price_rub' => (float) ($plan['price_rub'] ?? 0),
    'price_crypto' => (float) ($plan['price_crypto'] ?? 0),
    'crypto_asset' => (string) ($plan['crypto_asset'] ?? 'USDT'),
];
$purchasePeriods = $hasOldInput && is_array(Web::old('purchase_periods', []))
    ? Web::old('purchase_periods', [])
    : ($purchasePeriods !== [] ? $purchasePeriods : [$defaultPeriod()]);
$renewalPeriods = $hasOldInput && is_array(Web::old('renewal_periods', []))
    ? Web::old('renewal_periods', [])
    : ($renewalPeriods !== [] ? $renewalPeriods : [$defaultPeriod()]);
$periodGroups = [
    'purchase_periods' => ['title' => 'Сроки первой покупки', 'description' => 'Варианты, которые увидит новый клиент при покупке тарифа.', 'rows' => $purchasePeriods],
    'renewal_periods' => ['title' => 'Сроки продления', 'description' => 'Отдельные сроки и цены для продления уже действующей подписки.', 'rows' => $renewalPeriods],
];
?>
<div class="panel-head">
    <h1><?= $plan ? 'Редактирование тарифа' : 'Новый тариф' ?></h1>
    <a class="button secondary" href="/admin/plans">Назад</a>
</div>
<form class="panel form-grid" method="post">
    <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
    <input type="hidden" name="targets_ui" value="1">
    <label>Код тарифа<input class="field" name="code" value="<?= $value('code') ?>" pattern="[a-z0-9_-]{2,64}" required></label>
    <label>Название<input class="field" name="name" value="<?= $value('name') ?>" required></label>
    <label class="wide">Описание<textarea name="description"><?= $value('description') ?></textarea></label>
    <label>Базовый срок, дней<input class="field" type="number" min="1" name="duration_days" value="<?= $value('duration_days', 30) ?>" required></label>
    <label>Лимит устройств/IP<input class="field" type="number" min="1" name="device_limit" value="<?= $value('device_limit', 1) ?>" required></label>
    <label>Цена, ₽<input class="field" type="number" step="0.01" min="0" name="price_rub" value="<?= $value('price_rub', 0) ?>"></label>
    <label>Цена в USDT<input class="field" type="number" step="0.01" min="0" name="price_crypto" value="<?= $value('price_crypto', 0) ?>" <?= $sberAutoEnabled ? 'readonly' : '' ?>></label>
    <label>Криптоактив<input class="field" name="crypto_asset" value="<?= $value('crypto_asset', 'USDT') ?>" <?= $sberAutoEnabled ? 'readonly' : '' ?>></label>
    <?php if ($sberAutoEnabled): ?><div class="help wide">Цена USDT рассчитывается автоматически по рублевой цене<?= $sberRate > 0 ? ' и курсу 1 USDT = ' . number_format($sberRate, 2, ',', ' ') . ' ₽' : '; сначала обновите курс в «Настройках»' ?>.</div><?php endif; ?>
    <label>Трафик, ГБ (0 = безлимит)<input class="field" type="number" min="0" name="traffic_gb" value="<?= $value('traffic_gb', 0) ?>"></label>
    <label>Порядок<input class="field" type="number" name="sort_order" value="<?= $value('sort_order', 100) ?>"></label>
    <div>
        <label class="checkbox"><input type="checkbox" name="show_keys" <?= $hasOldInput ? (Web::old('show_keys', '') !== '' ? 'checked' : '') : ((int) ($plan['show_keys'] ?? 0) ? 'checked' : '') ?>> Показывать отдельные ключи</label>
        <label class="checkbox"><input type="checkbox" name="is_active" <?= $hasOldInput ? (Web::old('is_active', '') !== '' ? 'checked' : '') : (!isset($plan) || (int) $plan['is_active'] ? 'checked' : '') ?>> Тариф активен</label>
    </div>

    <section class="wide plan-addon-settings stack">
        <div><h2>Дополнения к тарифу</h2><p class="muted">Цены и доступность допуслуг задаются отдельно для каждого тарифа.</p></div>
        <div class="form-grid">
            <div class="wide"><label class="checkbox"><input type="checkbox" name="device_addon_enabled" <?= $hasOldInput ? (Web::old('device_addon_enabled', '') !== '' ? 'checked' : '') : (!empty($plan['device_addon_enabled']) ? 'checked' : '') ?>> Платное расширение лимита устройств</label></div>
            <label>Цена за 1 устройство, ₽<input class="field" type="number" min="0" step="0.01" name="device_price_rub" value="<?= $value('device_price_rub', 0) ?>"></label>
            <label>Цена за 1 устройство в USDT<input class="field" type="number" min="0" step="0.01" name="device_price_crypto" value="<?= $value('device_price_crypto', 0) ?>" <?= $sberAutoEnabled ? 'readonly' : '' ?>></label>

            <div class="wide"><label class="checkbox"><input type="checkbox" name="traffic_addon_enabled" <?= $hasOldInput ? (Web::old('traffic_addon_enabled', '') !== '' ? 'checked' : '') : (!empty($plan['traffic_addon_enabled']) ? 'checked' : '') ?>> Платные пакеты трафика</label></div>
            <label>Размер пакета, ГБ<input class="field" type="number" min="1" max="100000" name="traffic_package_gb" value="<?= $value('traffic_package_gb', 10) ?>"></label>
            <label>Цена пакета, ₽<input class="field" type="number" min="0" step="0.01" name="traffic_price_rub" value="<?= $value('traffic_price_rub', 0) ?>"></label>
            <label>Цена пакета в USDT<input class="field" type="number" min="0" step="0.01" name="traffic_price_crypto" value="<?= $value('traffic_price_crypto', 0) ?>" <?= $sberAutoEnabled ? 'readonly' : '' ?>></label>

            <div class="wide"><label class="checkbox"><input type="checkbox" name="traffic_reset_enabled" <?= $hasOldInput ? (Web::old('traffic_reset_enabled', '') !== '' ? 'checked' : '') : (!empty($plan['traffic_reset_enabled']) ? 'checked' : '') ?>> Платный сброс использованного трафика</label></div>
            <label>Цена сброса, ₽<input class="field" type="number" min="0" step="0.01" name="traffic_reset_price_rub" value="<?= $value('traffic_reset_price_rub', 0) ?>"></label>
            <label>Цена сброса в USDT<input class="field" type="number" min="0" step="0.01" name="traffic_reset_price_crypto" value="<?= $value('traffic_reset_price_crypto', 0) ?>" <?= $sberAutoEnabled ? 'readonly' : '' ?>></label>
        </div>
    </section>

    <section class="wide plan-addon-settings stack">
        <div><h2>Автоматика тарифа</h2><p class="muted">Сброс обнуляет счётчики 3X‑UI, не меняя лимит ГБ.</p></div>
        <div class="form-grid">
            <label class="checkbox"><input type="checkbox" name="auto_traffic_reset" <?= $hasOldInput ? (Web::old('auto_traffic_reset', '') !== '' ? 'checked' : '') : (!empty($plan['auto_traffic_reset']) ? 'checked' : '') ?>> Автоматический сброс трафика</label>
            <label>Период сброса, дней<input class="field" type="number" min="1" max="365" name="traffic_reset_interval_days" value="<?= $value('traffic_reset_interval_days', 30) ?>"></label>
            <label class="checkbox"><input type="checkbox" name="auto_demo_enabled" <?= $hasOldInput ? (Web::old('auto_demo_enabled', '') !== '' ? 'checked' : '') : (!empty($plan['auto_demo_enabled']) ? 'checked' : '') ?>> Автоматический демо‑доступ новым пользователям</label>
            <label>Срок демо, дней<input class="field" type="number" min="1" max="30" name="demo_duration_days" value="<?= $value('demo_duration_days', 1) ?>"></label>
            <div class="wide help">Демо использует лимиты устройств и трафика этого тарифа. Автодемо может быть включено только у одного тарифа.</div>
        </div>
    </section>

    <div class="wide plan-periods-shell" data-plan-periods>
        <div class="help">Базовые срок и цены выше сохраняются для совместимости. Клиентам показываются варианты из списков ниже. Отметка «Бесплатно» отключает оплату только для выбранного срока.</div>
        <div class="plan-period-groups">
            <?php foreach ($periodGroups as $fieldName => $group): ?>
                <section class="plan-period-editor" data-period-editor="<?= Web::escape($fieldName) ?>">
                    <div class="plan-period-heading">
                        <div><h2><?= Web::escape($group['title']) ?></h2><p class="muted"><?= Web::escape($group['description']) ?></p></div>
                        <button class="button secondary small" type="button" data-add-period>+ Добавить срок</button>
                    </div>
                    <div class="plan-period-list" data-period-list>
                        <?php foreach (array_values($group['rows']) as $index => $period): ?>
                            <div class="plan-period-row" data-period-row>
                                <input type="hidden" name="<?= Web::escape($fieldName) ?>[<?= $index ?>][period_key]" value="<?= Web::escape($period['period_key'] ?? '') ?>">
                                <label>Дней<input class="field" type="number" min="1" max="3650" name="<?= Web::escape($fieldName) ?>[<?= $index ?>][duration_days]" value="<?= Web::escape($period['duration_days'] ?? '') ?>" required></label>
                                <label>Цена, ₽<input class="field" type="number" min="0" step="0.01" name="<?= Web::escape($fieldName) ?>[<?= $index ?>][price_rub]" value="<?= Web::escape($period['price_rub'] ?? 0) ?>"></label>
                                <label>Цена в USDT<input class="field" type="number" min="0" step="0.01" name="<?= Web::escape($fieldName) ?>[<?= $index ?>][price_crypto]" value="<?= Web::escape($period['price_crypto'] ?? 0) ?>" <?= $sberAutoEnabled ? 'readonly' : '' ?>></label>
                                <label>Актив<input class="field" name="<?= Web::escape($fieldName) ?>[<?= $index ?>][crypto_asset]" value="<?= Web::escape($period['crypto_asset'] ?? 'USDT') ?>" <?= $sberAutoEnabled ? 'readonly' : '' ?>></label>
                                <label class="checkbox period-free"><input type="checkbox" name="<?= Web::escape($fieldName) ?>[<?= $index ?>][is_free]" value="1" <?= !empty($period['is_free']) ? 'checked' : '' ?>> Бесплатно</label>
                                <button class="period-remove" type="button" data-remove-period aria-label="Удалить срок">×</button>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <template data-period-template>
                        <div class="plan-period-row" data-period-row>
                            <input type="hidden" name="<?= Web::escape($fieldName) ?>[__INDEX__][period_key]" value="">
                            <label>Дней<input class="field" type="number" min="1" max="3650" name="<?= Web::escape($fieldName) ?>[__INDEX__][duration_days]" value="30" required></label>
                            <label>Цена, ₽<input class="field" type="number" min="0" step="0.01" name="<?= Web::escape($fieldName) ?>[__INDEX__][price_rub]" value="0"></label>
                            <label>Цена в USDT<input class="field" type="number" min="0" step="0.01" name="<?= Web::escape($fieldName) ?>[__INDEX__][price_crypto]" value="0" <?= $sberAutoEnabled ? 'readonly' : '' ?>></label>
                            <label>Актив<input class="field" name="<?= Web::escape($fieldName) ?>[__INDEX__][crypto_asset]" value="USDT" <?= $sberAutoEnabled ? 'readonly' : '' ?>></label>
                            <label class="checkbox period-free"><input type="checkbox" name="<?= Web::escape($fieldName) ?>[__INDEX__][is_free]" value="1"> Бесплатно</label>
                            <button class="period-remove" type="button" data-remove-period aria-label="Удалить срок">×</button>
                        </div>
                    </template>
                </section>
            <?php endforeach; ?>
        </div>
    </div>

    <div class="wide stack">
        <div>
            <h2>Серверы тарифа</h2>
            <p class="muted">Выберите нужные узлы. Серверы каждого узла свернуты и доступны по нажатию.</p>
        </div>
        <div class="target-grid">
            <?php foreach ($nodes as $node): $nodeId = (int) $node['id']; $nodeInbounds = $inboundsByNode[$nodeId] ?? []; $nodeSelected = $hasOldInput ? in_array($nodeId, $oldNodes, true) : (($selectedTargets[$nodeId] ?? []) !== []); ?>
                <section class="target-node">
                    <div class="target-node-head">
                        <label class="node-choice"><input type="checkbox" name="target_nodes[]" value="<?= $nodeId ?>" <?= $nodeSelected ? 'checked' : '' ?>> <strong>Включить узел «<?= Web::escape($node['name']) ?>»</strong></label>
                        <span class="status <?= (int) $node['is_active'] ? 'active' : 'canceled' ?>"><?= (int) $node['is_active'] ? 'узел активен' : 'узел выключен' ?></span>
                    </div>
                    <details class="target-node-servers">
                        <summary><span>Серверы узла</span><small><?= count($nodeInbounds) ?> <?= count($nodeInbounds) === 1 ? 'сервер' : (in_array(count($nodeInbounds) % 10, [2, 3, 4], true) && !in_array(count($nodeInbounds) % 100, [12, 13, 14], true) ? 'сервера' : 'серверов') ?></small></summary>
                    <?php if ($nodeInbounds === []): ?>
                        <div class="help">Серверы не загружены. <a href="/admin/nodes/<?= $nodeId ?>">Откройте узел и выполните синхронизацию</a>.</div>
                    <?php else: ?>
                        <div class="inbound-options">
                            <div class="muted">Если не отмечать серверы ниже, в тариф войдут все доступные inbound этого узла.</div>
                            <?php foreach ($nodeInbounds as $inbound):
                                $inboundId = (int) $inbound['inbound_id'];
                                $oldNodeInbounds = is_array($oldInbounds[$nodeId] ?? null) ? array_map('intval', $oldInbounds[$nodeId]) : [];
                                $checked = $hasOldInput ? in_array($inboundId, $oldNodeInbounds, true) : in_array($inboundId, $selectedTargets[$nodeId] ?? [], true);
                                $publicName = trim((string) ($inbound['display_name'] ?? '')) ?: (string) $inbound['source_name'];
                            ?>
                                <label class="inbound-option <?= (int) $inbound['is_available'] ? '' : 'unavailable' ?>">
                                    <input type="checkbox" name="target_inbounds[<?= $nodeId ?>][]" value="<?= $inboundId ?>" <?= $checked ? 'checked' : '' ?>>
                                    <span><strong><?= Web::escape($publicName) ?></strong><small>ID <?= $inboundId ?> · <?= Web::escape(strtoupper((string) $inbound['protocol'])) ?> · порт <?= (int) $inbound['port'] ?><?= (int) $inbound['is_available'] ? '' : ' · сейчас не найден' ?></small></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                    </details>
                </section>
            <?php endforeach; ?>
        </div>
    </div>
    <div class="wide"><button class="button">Сохранить тариф</button></div>
</form>
