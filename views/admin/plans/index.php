<?php use Vpn\Cabinet\Core\Web; ?>

<div class="panel-head">
    <div>
        <h1>Тарифы</h1>
        <p class="muted">Стрелки меняют порядок тарифов на сайте и в Telegram-боте.</p>
    </div>
    <a class="button" href="/admin/plans/new">Новый тариф</a>
</div>

<section class="panel">
    <div class="table-wrap">
        <table>
            <thead><tr><th>Порядок</th><th>Тариф</th><th>Базовая цена</th><th>Варианты сроков</th><th>Лимиты</th><th>Допуслуги</th><th>Узлы</th><th>Статус</th></tr></thead>
            <tbody>
            <?php foreach ($plans as $index => $plan): ?>
                <tr>
                    <td>
                        <div class="plan-order-actions" aria-label="Порядок тарифа">
                            <form method="post" action="/admin/plans/<?= (int) $plan['id'] ?>/move">
                                <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
                                <input type="hidden" name="direction" value="up">
                                <button type="submit" title="Поднять выше" aria-label="Поднять тариф выше" <?= $index === 0 ? 'disabled' : '' ?>>↑</button>
                            </form>
                            <span><?= $index + 1 ?></span>
                            <form method="post" action="/admin/plans/<?= (int) $plan['id'] ?>/move">
                                <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
                                <input type="hidden" name="direction" value="down">
                                <button type="submit" title="Опустить ниже" aria-label="Опустить тариф ниже" <?= $index === count($plans) - 1 ? 'disabled' : '' ?>>↓</button>
                            </form>
                        </div>
                    </td>
                    <td>
                        <a href="/admin/plans/<?= (int) $plan['id'] ?>"><strong><?= Web::escape($plan['name']) ?></strong></a>
                        <div class="muted"><?= Web::escape($plan['code']) ?><?= (int) $plan['auto_demo_enabled'] ? ' · автодемо' : '' ?></div>
                    </td>
                    <td><?= Web::escape($plan['price_rub']) ?> ₽<br><?= Web::escape($plan['price_crypto'] . ' ' . $plan['crypto_asset']) ?></td>
                    <td>
                        <strong>Покупка: <?= (int) $plan['purchase_period_count'] ?: 1 ?></strong><?= (int) $plan['free_purchase_count'] ? ' <span class="tag">бесплатно</span>' : '' ?><br>
                        <span class="muted">Продление: <?= (int) $plan['renewal_period_count'] ?: 1 ?><?= (int) $plan['free_renewal_count'] ? ' · бесплатно' : '' ?><?= !(int) $plan['purchase_period_count'] || !(int) $plan['renewal_period_count'] ? ' · базовый ' . (int) $plan['duration_days'] . ' дн.' : '' ?></span>
                    </td>
                    <td><?= (int) $plan['device_limit'] ?> устр.<br><span class="muted"><?= (int) $plan['traffic_gb'] > 0 ? (int) $plan['traffic_gb'] . ' ГБ' : 'безлимит' ?><?= (int) $plan['auto_traffic_reset'] ? ' · автосброс' : '' ?></span></td>
                    <td><?= (int) $plan['device_addon_enabled'] ? 'устройства<br>' : '' ?><?= (int) $plan['traffic_addon_enabled'] ? 'трафик<br>' : '' ?><?= (int) $plan['traffic_reset_enabled'] ? 'сброс' : '' ?><?= !(int) $plan['device_addon_enabled'] && !(int) $plan['traffic_addon_enabled'] && !(int) $plan['traffic_reset_enabled'] ? '—' : '' ?></td>
                    <td><?= (int) $plan['target_count'] ?></td>
                    <td><span class="status <?= (int) $plan['is_active'] ? 'active' : 'canceled' ?>"><?= (int) $plan['is_active'] ? 'активен' : 'выключен' ?></span></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
