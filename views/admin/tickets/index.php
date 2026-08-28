<?php

use Vpn\Cabinet\Core\Web;
use Vpn\Cabinet\Domain\SupportQueueService;
use Vpn\Cabinet\Domain\TicketService;

$filters = (array) $queue['filters'];
$query = static function (array $overrides = []) use ($filters): string {
    $values = array_merge($filters, $overrides);
    return http_build_query(array_filter($values, static fn (mixed $value): bool => $value !== '' && $value !== null));
};
?>
<div class="panel-head support-queue-head">
    <div>
        <div class="eyebrow">Support queue v1</div>
        <h1>Тикеты <span class="title-count"><?= (int) $queue['total'] ?></span></h1>
        <p>Приоритет, назначение, SLA и непрочитанные сообщения в единой очереди.</p>
    </div>
</div>

<?php if ($filterError): ?><div class="flash error"><?= Web::escape($filterError) ?></div><?php endif; ?>

<form class="panel support-queue-filters" method="get" action="/admin/tickets">
    <label>Поиск<input class="field" type="search" name="q" value="<?= Web::escape($filters['q']) ?>" placeholder="Тикет, клиент, Telegram, email"></label>
    <label>Статус<select name="status"><option value="">Все</option><?php foreach (SupportQueueService::STATUSES as $status): ?><option value="<?= Web::escape($status) ?>" <?= $filters['status'] === $status ? 'selected' : '' ?>><?= Web::escape(TicketService::statusLabel($status)) ?></option><?php endforeach; ?></select></label>
    <label>Приоритет<select name="priority"><option value="">Все</option><?php foreach (SupportQueueService::PRIORITIES as $priority): ?><option value="<?= Web::escape($priority) ?>" <?= $filters['priority'] === $priority ? 'selected' : '' ?>><?= Web::escape(SupportQueueService::priorityLabel($priority)) ?></option><?php endforeach; ?></select></label>
    <label>Исполнитель<select name="assignee"><option value="">Все</option><option value="unassigned" <?= $filters['assignee'] === 'unassigned' ? 'selected' : '' ?>>Не назначен</option><?php foreach ($assignees as $assignee): ?><option value="<?= (int) $assignee['id'] ?>" <?= $filters['assignee'] === (string) $assignee['id'] ? 'selected' : '' ?>><?= Web::escape($assignee['display_name']) ?></option><?php endforeach; ?></select></label>
    <label>SLA<select name="sla"><option value="">Все</option><?php foreach (SupportQueueService::SLA_FILTERS as $sla): ?><option value="<?= Web::escape($sla) ?>" <?= $filters['sla'] === $sla ? 'selected' : '' ?>><?= Web::escape(SupportQueueService::slaLabel($sla)) ?></option><?php endforeach; ?></select></label>
    <label>На странице<select name="per_page"><?php foreach (SupportQueueService::PER_PAGE_OPTIONS as $perPage): ?><option value="<?= $perPage ?>" <?= (int) $filters['per_page'] === $perPage ? 'selected' : '' ?>><?= $perPage ?></option><?php endforeach; ?></select></label>
    <div class="actions support-queue-filter-actions"><button class="button" type="submit">Применить</button><a class="button secondary" href="/admin/tickets">Сбросить</a></div>
</form>

<section class="panel support-queue-panel">
    <div class="table-wrap">
        <table class="support-queue-table">
            <thead><tr><th>Тикет</th><th>Клиент</th><th>Тема</th><th>Статус</th><th>Приоритет / SLA</th><th>Исполнитель</th><th>Обновлён</th></tr></thead>
            <tbody>
            <?php foreach ($tickets as $ticket): ?>
                <tr class="<?= (int) ($ticket['unread_count'] ?? 0) > 0 ? 'ticket-row-unread' : '' ?>">
                    <td>
                        <a href="/admin/tickets/<?= (int) $ticket['id'] ?>"><strong>#<?= Web::escape($ticket['public_id']) ?></strong></a>
                        <?php if ((int) ($ticket['unread_count'] ?? 0) > 0): ?><span class="ticket-unread-badge" title="Новые сообщения">💬 <?= (int) $ticket['unread_count'] ?></span><?php endif; ?>
                    </td>
                    <td><a href="/admin/users/<?= (int) $ticket['user_id'] ?>"><strong><?= Web::escape(trim((string) $ticket['first_name'] . ' ' . (string) $ticket['last_name']) ?: 'Клиент') ?></strong></a><small><?= $ticket['username'] ? '@' . Web::escape($ticket['username']) : 'TG ' . Web::escape($ticket['telegram_id']) ?></small></td>
                    <td><?= Web::escape($ticket['subject']) ?></td>
                    <td><span class="status <?= Web::escape($ticket['status']) ?>"><?= Web::escape(TicketService::statusLabel((string) $ticket['status'])) ?></span></td>
                    <td><span class="support-priority support-priority--<?= Web::escape($ticket['priority']) ?>"><?= Web::escape(SupportQueueService::priorityLabel((string) $ticket['priority'])) ?></span><small class="support-sla support-sla--<?= Web::escape($ticket['sla_status']) ?>"><?= Web::escape(SupportQueueService::slaLabel((string) $ticket['sla_status'])) ?></small><?php if ($ticket['sla_due_at']): ?><small>до <?= Web::escape((string) $ticket['sla_due_at']) ?></small><?php endif; ?></td>
                    <td><?= $ticket['assignee_name'] ? Web::escape($ticket['assignee_name']) : '<span class="muted">Не назначен</span>' ?></td>
                    <td><?= date('d.m.Y H:i', strtotime((string) $ticket['last_message_at'])) ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if ($tickets === []): ?><tr><td colspan="7"><div class="empty-state"><strong>Тикеты не найдены</strong><span>Измените фильтры или сбросьте их.</span></div></td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</section>

<?php if ((int) $queue['pages'] > 1): ?>
<nav class="support-queue-pagination" aria-label="Страницы очереди поддержки">
    <?php if ((int) $queue['page'] > 1): ?><a class="button secondary small" href="/admin/tickets?<?= Web::escape($query(['page' => (int) $queue['page'] - 1])) ?>">← Назад</a><?php endif; ?>
    <span>Страница <?= (int) $queue['page'] ?> из <?= (int) $queue['pages'] ?></span>
    <?php if ((int) $queue['page'] < (int) $queue['pages']): ?><a class="button secondary small" href="/admin/tickets?<?= Web::escape($query(['page' => (int) $queue['page'] + 1])) ?>">Вперёд →</a><?php endif; ?>
</nav>
<?php endif; ?>
