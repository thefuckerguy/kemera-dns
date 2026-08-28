<?php

use Vpn\Cabinet\Core\StatusLabel;
use Vpn\Cabinet\Core\Web;
use Vpn\Cabinet\Payment\FinanceMetricsService;

$filters = (array) $register['filters'];
$query = static function (array $overrides = []) use ($filters): string {
    $values = array_merge($filters, $overrides);
    return http_build_query(array_filter($values, static fn (mixed $value): bool => $value !== '' && $value !== null));
};
$exportFilters = $filters;
unset($exportFilters['page'], $exportFilters['per_page']);
$formatMoney = static fn (string $value): string => number_format((float) $value, 2, ',', ' ');
$providerLabels = [
    'yookassa' => 'ЮKassa',
    'cryptopay' => 'Crypto Pay',
    'referral_balance' => 'Реферальный баланс',
    'free' => 'Бесплатно',
    'manual' => 'Ручная операция',
    'legacy_import' => 'Legacy import',
];
?>
<div class="panel-head finance-page-head">
    <div>
        <div class="eyebrow">Finance read model</div>
        <h1>Финансовый реестр <span class="title-count"><?= (int) $register['total'] ?></span></h1>
        <p class="muted">Покупки, продления, устройства, трафик и каталог в одном read-only представлении.</p>
    </div>
    <a class="button secondary" href="/admin/finance/export.csv?<?= Web::escape(http_build_query(array_filter($exportFilters, static fn (mixed $value): bool => $value !== '' && $value !== null))) ?>"><i class="ph ph-download-simple" aria-hidden="true"></i> Скачать CSV</a>
</div>

<?php if ($filterError): ?><div class="flash error"><?= Web::escape($filterError) ?></div><?php endif; ?>

<form class="panel finance-filters" method="get" action="/admin/finance">
    <label>С даты<input class="field" type="date" name="date_from" value="<?= Web::escape($filters['date_from']) ?>"></label>
    <label>По дату<input class="field" type="date" name="date_to" value="<?= Web::escape($filters['date_to']) ?>"></label>
    <label>Клиент<input class="field" type="search" name="user" value="<?= Web::escape($filters['user']) ?>" placeholder="ID, Telegram, имя, email"></label>
    <label>Провайдер<select name="provider"><option value="">Все</option><?php foreach ($filterOptions['providers'] as $provider): ?><option value="<?= Web::escape($provider) ?>" <?= $filters['provider'] === $provider ? 'selected' : '' ?>><?= Web::escape($providerLabels[$provider] ?? $provider) ?></option><?php endforeach; ?></select></label>
    <label>Тип<select name="type"><option value="">Все</option><?php foreach (FinanceMetricsService::PAYABLE_KINDS as $kind => $definition): ?><option value="<?= Web::escape($kind) ?>" <?= $filters['type'] === $kind ? 'selected' : '' ?>><?= Web::escape($definition['label']) ?></option><?php endforeach; ?></select></label>
    <label>Статус<select name="status"><option value="">Все</option><?php foreach ($filterOptions['statuses'] as $status): ?><option value="<?= Web::escape($status) ?>" <?= $filters['status'] === $status ? 'selected' : '' ?>><?= Web::escape(StatusLabel::get($status)) ?></option><?php endforeach; ?></select></label>
    <label>Валюта<select name="currency"><option value="">Все, без общего итога</option><?php foreach ($filterOptions['currencies'] as $currency): ?><option value="<?= Web::escape($currency) ?>" <?= $filters['currency'] === $currency ? 'selected' : '' ?>><?= Web::escape($currency) ?></option><?php endforeach; ?></select></label>
    <label>Внешний ID<input class="field" type="search" name="external_id" value="<?= Web::escape($filters['external_id']) ?>" placeholder="External или source ID"></label>
    <label>На странице<select name="per_page"><?php foreach ([25, 50, 100] as $perPage): ?><option value="<?= $perPage ?>" <?= (int) $filters['per_page'] === $perPage ? 'selected' : '' ?>><?= $perPage ?></option><?php endforeach; ?></select></label>
    <div class="actions finance-filter-actions"><button class="button" type="submit">Применить</button><a class="button secondary" href="/admin/finance">Сбросить</a></div>
</form>

<?php if ($register['totals']): ?>
    <section class="finance-totals" aria-label="Итоги в <?= Web::escape($register['totals']['currency']) ?>">
        <div><span>Операций</span><strong><?= (int) $register['totals']['operation_count'] ?></strong></div>
        <div><span>Gross</span><strong><?= Web::escape($formatMoney($register['totals']['gross'])) ?> <?= Web::escape($register['totals']['currency']) ?></strong></div>
        <div><span>Скидка</span><strong><?= Web::escape($formatMoney($register['totals']['discount'])) ?> <?= Web::escape($register['totals']['currency']) ?></strong></div>
        <div><span>Referral component</span><strong><?= Web::escape($formatMoney($register['totals']['referral_component'])) ?> <?= Web::escape($register['totals']['currency']) ?></strong></div>
    </section>
    <div class="help finance-currency-note">Totals суммируют текущую выборку; для выручки выберите статус «оплачен».</div>
<?php else: ?>
    <div class="help finance-currency-note">Итоговые суммы не смешивают валюты. Выберите одну валюту, чтобы увидеть totals.</div>
<?php endif; ?>

<section class="panel finance-register-panel">
    <div class="table-wrap">
        <table class="finance-register-table">
            <thead><tr><th>Дата / операция</th><th>Клиент</th><th>Источник</th><th>Провайдер</th><th>Суммы</th><th>Статус / события</th></tr></thead>
            <tbody>
            <?php foreach ($register['rows'] as $operation): $user = $operation['user']; $source = $operation['source_order']; ?>
                <tr>
                    <td><strong><?= Web::escape($operation['created_at']) ?></strong><small><?= Web::escape($operation['operation_type_label']) ?> · <?= Web::escape($operation['item_name']) ?></small><code><?= Web::escape($operation['operation_id']) ?></code></td>
                    <td><a href="/admin/users/<?= (int) $user['id'] ?>?tab=payments"><strong><?= Web::escape($user['display_name']) ?></strong></a><small><?= $user['username'] !== '' ? '@' . Web::escape($user['username']) . ' · ' : '' ?>TG <?= Web::escape($user['telegram_id']) ?></small></td>
                    <td><code><?= Web::escape($source['id']) ?></code><small><?= Web::escape($source['table']) ?></small><div class="finance-source-links"><?php if ($source['subscription_id']): ?><a href="/admin/users/<?= (int) $user['id'] ?>?tab=subscriptions">Подписка #<?= (int) $source['subscription_id'] ?></a><?php endif; ?><?php if ($source['ticket_id']): ?><a href="/admin/tickets/<?= (int) $source['ticket_id'] ?>">Тикет #<?= (int) $source['ticket_id'] ?></a><?php endif; ?></div></td>
                    <td><strong><?= Web::escape($providerLabels[$operation['provider']] ?? $operation['provider']) ?></strong><small>External ID</small><code><?= $operation['external_reference'] !== '' ? Web::escape($operation['external_reference']) : '—' ?></code></td>
                    <td><strong><?= Web::escape($formatMoney($operation['gross'])) ?> <?= Web::escape($operation['currency']) ?></strong><small>Скидка: <?= Web::escape($formatMoney($operation['discount'])) ?></small><small>Referral: <?= Web::escape($formatMoney($operation['referral_component'])) ?></small></td>
                    <td><span class="status <?= Web::escape($operation['status']) ?>"><?= Web::escape(StatusLabel::get($operation['status'])) ?></span><small>Оплачен: <?= Web::escape($operation['paid_at'] ?: '—') ?></small><small>Отменён: <?= Web::escape($operation['canceled_at'] ?: '—') ?></small><small>Возвращён: <?= Web::escape($operation['refunded_at'] ?: '—') ?></small><?php if ($operation['referral_reversal_status'] === 'required'): ?><span class="status pending">нужен referral reversal</span><?php endif; ?><?php if ($operation['error_message'] !== ''): ?><small class="status error"><?= Web::escape($operation['error_message']) ?></small><?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if ($register['rows'] === []): ?><tr><td colspan="6"><div class="empty-state"><strong>Операции не найдены</strong><span>Измените фильтры или сбросьте их.</span></div></td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</section>

<?php if ((int) $register['pages'] > 1): ?>
<nav class="finance-pagination" aria-label="Страницы финансового реестра">
    <?php if ((int) $register['page'] > 1): ?><a class="button secondary small" href="/admin/finance?<?= Web::escape($query(['page' => (int) $register['page'] - 1])) ?>">← Назад</a><?php endif; ?>
    <span>Страница <?= (int) $register['page'] ?> из <?= (int) $register['pages'] ?></span>
    <?php if ((int) $register['page'] < (int) $register['pages']): ?><a class="button secondary small" href="/admin/finance?<?= Web::escape($query(['page' => (int) $register['page'] + 1])) ?>">Вперёд →</a><?php endif; ?>
</nav>
<?php endif; ?>
