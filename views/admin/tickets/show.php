<?php

use Vpn\Cabinet\Core\StatusLabel;
use Vpn\Cabinet\Core\Web;
use Vpn\Cabinet\Domain\SupportQueueService;
use Vpn\Cabinet\Domain\TicketService;

$oldTemplateId = (int) Web::old('template_id', 0);
$clientName = trim((string) ($ticketUser['first_name'] ?? '') . ' ' . (string) ($ticketUser['last_name'] ?? '')) ?: 'Клиент';
$subscription = $customerContext['subscription'];
$payment = $customerContext['payment'];
?>
<div class="panel-head ticket-page-head">
    <div>
        <div class="eyebrow">Тикет #<?= Web::escape($ticket['public_id']) ?> · версия <span data-ticket-version-label><?= (int) $ticket['version'] ?></span></div>
        <h1><?= Web::escape($clientName) ?></h1>
        <p><?= Web::escape($ticket['subject']) ?> · <span class="status <?= Web::escape($ticket['status']) ?>" data-ticket-status><?= Web::escape(TicketService::statusLabel((string) $ticket['status'])) ?></span> · <span class="support-priority support-priority--<?= Web::escape($ticket['priority']) ?>"><?= Web::escape(SupportQueueService::priorityLabel((string) $ticket['priority'])) ?></span> · <span class="support-sla support-sla--<?= Web::escape($ticket['sla_status']) ?>"><?= Web::escape(SupportQueueService::slaLabel((string) $ticket['sla_status'])) ?></span></p>
    </div>
    <div class="ticket-head-actions">
        <a class="button secondary" href="/admin/users/<?= (int) $ticket['user_id'] ?>">Профиль клиента</a>
        <a class="button secondary" href="/admin/tickets">Все тикеты</a>
    </div>
</div>

<div class="support-ticket-workspace">
    <div>
        <section class="panel ticket-chat-card">
            <div
                class="ticket-chat"
                data-ticket-chat
                data-role="admin"
                data-feed-url="/admin/tickets/<?= (int) $ticket['id'] ?>/messages"
                data-before-cursor="<?= (int) ($messagePage['before_cursor'] ?? 0) ?>"
                data-has-older="<?= $messagePage['has_older'] ? '1' : '0' ?>"
            >
                <button class="ticket-load-older" type="button" data-ticket-load-older <?= $messagePage['has_older'] ? '' : 'hidden' ?>>Показать более ранние сообщения</button>
                <?php foreach ($messages as $message):
                    $mine = $message['sender_type'] === 'operator';
                    $system = $message['sender_type'] === 'system';
                ?>
                    <article class="ticket-chat-message <?= $mine ? 'ticket-chat-message--mine' : ($system ? 'ticket-chat-message--system' : 'ticket-chat-message--other') ?>" data-message-id="<?= (int) $message['id'] ?>" data-message-body="<?= Web::escape($message['body']) ?>" data-message-sender="<?= Web::escape(TicketService::senderLabel((string) $message['sender_type'])) ?>">
                        <div class="ticket-bubble">
                            <?php if (!empty($message['reply_to_message_id'])): ?>
                                <button type="button" class="ticket-quote" data-scroll-message="<?= (int) $message['reply_to_message_id'] ?>">
                                    <strong><?= Web::escape(TicketService::senderLabel((string) ($message['reply_sender_type'] ?? ''))) ?></strong>
                                    <span><?= Web::escape(mb_substr((string) ($message['reply_body'] ?? ''), 0, 180)) ?></span>
                                </button>
                            <?php endif; ?>
                            <div class="ticket-message-meta"><?= Web::escape(TicketService::senderLabel((string) $message['sender_type'])) ?> · <?= date('d.m.Y H:i', strtotime((string) $message['created_at'])) ?></div>
                            <div class="ticket-message-body"><?= nl2br(Web::escape($message['body'])) ?></div>
                            <?php if (!$system && $ticket['status'] !== 'closed'): ?><button type="button" class="ticket-reply-button" data-reply-message="<?= (int) $message['id'] ?>">↩ Ответить</button><?php endif; ?>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>

            <?php if ($ticket['status'] !== 'closed'): ?>
                <form class="ticket-composer" method="post" action="/admin/tickets/<?= (int) $ticket['id'] ?>/reply" data-ticket-chat-form>
                    <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
                    <input type="hidden" name="ticket_version" value="<?= (int) $ticket['version'] ?>" data-ticket-version-input>
                    <input type="hidden" name="reply_to_message_id" value="0" data-reply-input>
                    <div class="ticket-reply-preview" data-reply-preview hidden>
                        <div><strong data-reply-preview-sender></strong><span data-reply-preview-body></span></div>
                        <button type="button" aria-label="Отменить ответ" data-reply-clear>×</button>
                    </div>
                    <div class="ticket-composer-tools">
                        <label>Быстрый шаблон
                            <select name="template_id" data-ticket-template>
                                <option value="0" data-body="">Без шаблона</option>
                                <?php foreach ($templates as $tpl): ?><option value="<?= (int) $tpl['id'] ?>" data-body="<?= Web::escape($tpl['body']) ?>" <?= $oldTemplateId === (int) $tpl['id'] ? 'selected' : '' ?>><?= Web::escape($tpl['title']) ?></option><?php endforeach; ?>
                            </select>
                        </label>
                    </div>
                    <div class="ticket-composer-row">
                        <textarea name="message" maxlength="3500" placeholder="Напишите ответ…" data-ticket-message><?= Web::escape(Web::old('message')) ?></textarea>
                        <button class="button" type="submit">Отправить</button>
                    </div>
                    <div class="ticket-chat-error" data-ticket-error hidden></div>
                </form>
            <?php else: ?>
                <div class="ticket-closed-note">✅ Диалог закрыт</div>
            <?php endif; ?>
        </section>

        <?php if ($ticket['status'] !== 'closed'): ?>
        <form class="ticket-close-form" method="post" action="/admin/tickets/<?= (int) $ticket['id'] ?>/close">
            <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
            <input type="hidden" name="ticket_version" value="<?= (int) $ticket['version'] ?>" data-ticket-version-input>
            <button class="button danger" type="submit">Закрыть диалог</button>
        </form>
        <?php endif; ?>
    </div>

    <aside class="support-ticket-sidebar">
        <section class="panel support-queue-editor">
            <div class="panel-head"><div><h2>Очередь</h2><p class="muted">SLA считается от создания тикета.</p></div></div>
            <form class="stack" method="post" action="/admin/tickets/<?= (int) $ticket['id'] ?>/queue">
                <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
                <input type="hidden" name="ticket_version" value="<?= (int) $ticket['version'] ?>" data-ticket-version-input>
                <label>Приоритет<select name="priority"><?php foreach (SupportQueueService::PRIORITIES as $priority): ?><option value="<?= Web::escape($priority) ?>" <?= $ticket['priority'] === $priority ? 'selected' : '' ?>><?= Web::escape(SupportQueueService::priorityLabel($priority)) ?></option><?php endforeach; ?></select></label>
                <label>Исполнитель<select name="assignee_admin_id"><option value="0">Не назначен</option><?php foreach ($assignees as $assignee): ?><option value="<?= (int) $assignee['id'] ?>" <?= (int) ($ticket['assignee_admin_id'] ?? 0) === (int) $assignee['id'] ? 'selected' : '' ?>><?= Web::escape($assignee['display_name']) ?></option><?php endforeach; ?></select></label>
                <div class="support-sla-summary"><span><?= Web::escape(SupportQueueService::slaLabel((string) $ticket['sla_status'])) ?></span><strong><?= $ticket['sla_due_at'] ? Web::escape((string) $ticket['sla_due_at']) : 'Не задан' ?></strong><small>Первый ответ: <?= $ticket['first_response_at'] ? Web::escape((string) $ticket['first_response_at']) : '—' ?></small></div>
                <button class="button" type="submit">Сохранить очередь</button>
            </form>
        </section>

        <section class="panel customer-context-card">
            <div class="panel-head"><div><h2>Контекст клиента</h2><p class="muted">Только операционные поля, без ключей и provider payload.</p></div></div>
            <?php if ($subscription): ?>
                <dl class="customer-context-list">
                    <div><dt>Подписка</dt><dd><a href="/admin/users/<?= (int) $ticket['user_id'] ?>?tab=subscriptions">#<?= (int) $subscription['id'] ?></a> · <?= Web::escape($subscription['status_label']) ?></dd></div>
                    <div><dt>Тариф</dt><dd><?= Web::escape($subscription['plan_name']) ?></dd></div>
                    <div><dt>Истекает</dt><dd><?= Web::escape($subscription['expires_at']) ?></dd></div>
                    <div><dt>Provisioning</dt><dd><span class="status <?= Web::escape($subscription['provisioning_status']) ?>"><?= Web::escape($subscription['provisioning_label']) ?></span><small><?= (int) $subscription['active_access_count'] ?> active / <?= (int) $subscription['access_count'] ?> всего</small></dd></div>
                </dl>
            <?php else: ?><p class="muted">Подписок нет.</p><?php endif; ?>
            <?php if ($payment): ?>
                <div class="customer-payment-summary"><span>Оплата</span><strong class="status <?= Web::escape($payment['status']) ?>"><?= Web::escape($payment['status_label']) ?></strong><small><?= Web::escape($payment['amount']) ?> <?= Web::escape($payment['currency']) ?> · <?= Web::escape($payment['provider']) ?></small></div>
            <?php else: ?><p class="muted">Платежей нет.</p><?php endif; ?>
        </section>

        <section class="panel customer-events-card">
            <div class="panel-head"><div><h2>Последние события</h2></div></div>
            <ol class="customer-event-list">
                <?php foreach ($customerContext['events'] as $event): ?><li><time><?= Web::escape($event['at']) ?></time><strong><?= Web::escape($event['label']) ?></strong><?php if ($event['detail'] !== ''): ?><span><?= Web::escape($event['detail']) ?></span><?php endif; ?></li><?php endforeach; ?>
                <?php if ($customerContext['events'] === []): ?><li class="muted">Событий пока нет.</li><?php endif; ?>
            </ol>
        </section>
    </aside>
</div>
