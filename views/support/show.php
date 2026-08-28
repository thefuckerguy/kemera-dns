<?php
use Vpn\Cabinet\Core\Web;
use Vpn\Cabinet\Domain\TicketService;
?>
<section class="page">
    <div class="container ticket-user-page">
        <div class="page-head ticket-page-head">
            <div>
                <div class="eyebrow">Обращение #<?= Web::escape($ticket['public_id']) ?></div>
                <h1><?= Web::escape($ticket['subject']) ?></h1>
                <span class="status <?= Web::escape($ticket['status']) ?>" data-ticket-status><?= Web::escape(TicketService::statusLabel((string) $ticket['status'])) ?></span>
            </div>
            <a class="button secondary" href="/support">Все обращения</a>
        </div>

        <section class="card ticket-chat-card">
            <div
                class="ticket-chat"
                data-ticket-chat
                data-role="user"
                data-feed-url="/support/<?= (int) $ticket['id'] ?>/messages"
                data-before-cursor="<?= (int) ($messagePage['before_cursor'] ?? 0) ?>"
                data-has-older="<?= $messagePage['has_older'] ? '1' : '0' ?>"
            >
                <button class="ticket-load-older" type="button" data-ticket-load-older <?= $messagePage['has_older'] ? '' : 'hidden' ?>>Показать более ранние сообщения</button>
                <?php foreach ($messages as $message):
                    $mine = $message['sender_type'] === 'user';
                    $system = $message['sender_type'] === 'system';
                    $senderLabel = $mine ? 'Вы' : TicketService::senderLabel((string) $message['sender_type']);
                ?>
                    <article class="ticket-chat-message <?= $mine ? 'ticket-chat-message--mine' : ($system ? 'ticket-chat-message--system' : 'ticket-chat-message--other') ?>" data-message-id="<?= (int) $message['id'] ?>" data-message-body="<?= Web::escape($message['body']) ?>" data-message-sender="<?= Web::escape($senderLabel) ?>">
                        <div class="ticket-bubble">
                            <?php if (!empty($message['reply_to_message_id'])): ?>
                                <button type="button" class="ticket-quote" data-scroll-message="<?= (int) $message['reply_to_message_id'] ?>">
                                    <strong><?= Web::escape(($message['reply_sender_type'] ?? '') === 'user' ? 'Вы' : TicketService::senderLabel((string) ($message['reply_sender_type'] ?? ''))) ?></strong>
                                    <span><?= Web::escape(mb_substr((string) ($message['reply_body'] ?? ''), 0, 180)) ?></span>
                                </button>
                            <?php endif; ?>
                            <div class="ticket-message-meta"><?= Web::escape($senderLabel) ?> · <?= date('d.m.Y H:i', strtotime((string) $message['created_at'])) ?></div>
                            <div class="ticket-message-body"><?= nl2br(Web::escape($message['body'])) ?></div>
                            <?php if (!$system && $ticket['status'] !== 'closed'): ?><button type="button" class="ticket-reply-button" data-reply-message="<?= (int) $message['id'] ?>">↩ Ответить</button><?php endif; ?>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>

            <?php if ($ticket['status'] !== 'closed'): ?>
                <form class="ticket-composer" method="post" action="/support/<?= (int) $ticket['id'] ?>" data-ticket-chat-form>
                    <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
                    <input type="hidden" name="ticket_version" value="<?= (int) ($ticket['version'] ?? 0) ?>" data-ticket-version-input>
                    <input type="hidden" name="reply_to_message_id" value="0" data-reply-input>
                    <div class="ticket-reply-preview" data-reply-preview hidden>
                        <div><strong data-reply-preview-sender></strong><span data-reply-preview-body></span></div>
                        <button type="button" aria-label="Отменить ответ" data-reply-clear>×</button>
                    </div>
                    <div class="ticket-composer-row">
                        <textarea name="message" required maxlength="3500" placeholder="Напишите сообщение…" data-ticket-message></textarea>
                        <button class="button" type="submit">Отправить</button>
                    </div>
                    <div class="ticket-chat-error" data-ticket-error hidden></div>
                </form>
            <?php else: ?>
                <div class="ticket-closed-note">✅ Диалог закрыт. Если появился новый вопрос, создайте новое обращение.</div>
            <?php endif; ?>
        </section>
    </div>
</section>
