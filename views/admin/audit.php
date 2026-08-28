<?php

use Vpn\Cabinet\Core\Web;
use Vpn\Cabinet\Security\AdminAuditService;

$filters = (array) $register['filters'];
$query = static function (array $overrides = []) use ($filters): string {
    $values = array_merge($filters, $overrides);
    return http_build_query(array_filter($values, static fn (mixed $value): bool => $value !== '' && $value !== 0 && $value !== null));
};
$exportFilters = $filters;
unset($exportFilters['page'], $exportFilters['per_page']);
?>
<div class="panel-head finance-page-head"><div><div class="eyebrow">Read-only security evidence</div><h1>Журнал безопасности <span class="title-count"><?= (int) $register['total'] ?></span></h1><p class="muted">Actor, action, target, result, timestamp и correlation ID без редактирования событий.</p></div><?php if ($canExport): ?><a class="button secondary" href="/admin/audit/export.csv?<?= Web::escape(http_build_query(array_filter($exportFilters))) ?>"><i class="ph ph-download-simple" aria-hidden="true"></i> Скачать CSV</a><?php endif; ?></div>
<?php if ($filterError): ?><div class="flash error"><?= Web::escape($filterError) ?></div><?php endif; ?>
<form class="panel audit-filters" method="get" action="/admin/audit">
    <label>С даты<input class="field" type="date" name="date_from" value="<?= Web::escape($filters['date_from']) ?>"></label>
    <label>По дату<input class="field" type="date" name="date_to" value="<?= Web::escape($filters['date_to']) ?>"></label>
    <label>Actor<select name="admin_id"><option value="0">Все</option><?php foreach ($actors as $actor): ?><option value="<?= (int) $actor['id'] ?>" <?= (int) $filters['admin_id'] === (int) $actor['id'] ? 'selected' : '' ?>><?= Web::escape($actor['display_name'] . ' @' . $actor['username']) ?></option><?php endforeach; ?></select></label>
    <label>Action prefix<input class="field" name="action" value="<?= Web::escape($filters['action']) ?>" placeholder="admin.session"></label>
    <label>Target type<input class="field" name="target_type" value="<?= Web::escape($filters['target_type']) ?>" placeholder="admin"></label>
    <label>Result<select name="result"><option value="">Все</option><?php foreach (AdminAuditService::RESULTS as $result): ?><option value="<?= Web::escape($result) ?>" <?= $filters['result'] === $result ? 'selected' : '' ?>><?= Web::escape($result) ?></option><?php endforeach; ?></select></label>
    <label>Correlation ID<input class="field" name="correlation_id" value="<?= Web::escape($filters['correlation_id']) ?>"></label>
    <label>На странице<select name="per_page"><?php foreach ([25, 50, 100] as $perPage): ?><option value="<?= $perPage ?>" <?= (int) $filters['per_page'] === $perPage ? 'selected' : '' ?>><?= $perPage ?></option><?php endforeach; ?></select></label>
    <div class="actions"><button class="button">Применить</button><a class="button secondary" href="/admin/audit">Сбросить</a></div>
</form>
<section class="panel audit-register"><div class="table-wrap"><table><thead><tr><th>Timestamp</th><th>Actor</th><th>Action</th><th>Target</th><th>Result</th><th>Correlation ID</th></tr></thead><tbody>
<?php foreach ($register['rows'] as $event): ?><tr><td><?= Web::escape($event['created_at']) ?></td><td><?= $event['admin_id'] ? '#' . (int) $event['admin_id'] . ' ' . Web::escape($event['actor_name'] ?: $event['actor_username']) : 'system' ?></td><td><code><?= Web::escape($event['action']) ?></code></td><td><?= Web::escape($event['entity_type'] ?: '—') ?><?= $event['entity_id'] ? ' #' . Web::escape($event['entity_id']) : '' ?></td><td><span class="status <?= $event['result'] === 'success' ? 'active' : ($event['result'] === 'denied' ? 'pending' : 'failed') ?>"><?= Web::escape($event['result']) ?></span></td><td><code><?= Web::escape($event['correlation_id'] ?: '—') ?></code></td></tr><?php endforeach; ?>
<?php if ($register['rows'] === []): ?><tr><td colspan="6"><div class="empty-state"><strong>События не найдены</strong><span>Измените фильтры или сбросьте их.</span></div></td></tr><?php endif; ?>
</tbody></table></div></section>
<?php if ((int) $register['pages'] > 1): ?><nav class="finance-pagination" aria-label="Страницы audit log"><?php if ((int) $register['page'] > 1): ?><a class="button secondary small" href="/admin/audit?<?= Web::escape($query(['page' => (int) $register['page'] - 1])) ?>">← Назад</a><?php endif; ?><span>Страница <?= (int) $register['page'] ?> из <?= (int) $register['pages'] ?></span><?php if ((int) $register['page'] < (int) $register['pages']): ?><a class="button secondary small" href="/admin/audit?<?= Web::escape($query(['page' => (int) $register['page'] + 1])) ?>">Вперёд →</a><?php endif; ?></nav><?php endif; ?>
