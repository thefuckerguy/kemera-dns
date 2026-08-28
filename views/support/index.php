<?php
use Vpn\Cabinet\Core\Web;
use Vpn\Cabinet\Domain\TicketService;
?>
<section class="page">
    <div class="container">
        <div class="page-head">
            <div><div class="eyebrow">Техническая поддержка</div><h1>Обращения</h1></div>
            <a class="button secondary" href="/cabinet">В кабинет</a>
        </div>
        <div class="two-col support-layout">
            <div class="stack">
                <?php foreach ($tickets as $ticket): ?>
                    <a class="card support-ticket-card <?= (int) ($ticket['unread_count'] ?? 0) > 0 ? 'support-ticket-card--unread' : '' ?>" href="/support/<?= (int) $ticket['id'] ?>">
                        <div class="page-head">
                            <div>
                                <div class="support-ticket-id">#<?= Web::escape($ticket['public_id']) ?> <?php if ((int) ($ticket['unread_count'] ?? 0) > 0): ?><span class="ticket-unread-badge">💬 <?= (int) $ticket['unread_count'] ?></span><?php endif; ?></div>
                                <h3><?= Web::escape($ticket['subject']) ?></h3>
                            </div>
                            <span class="status <?= Web::escape($ticket['status']) ?>"><?= Web::escape(TicketService::statusLabel((string) $ticket['status'])) ?></span>
                        </div>
                        <small class="muted"><?= date('d.m.Y H:i', strtotime((string) $ticket['last_message_at'])) ?></small>
                    </a>
                <?php endforeach; ?>
                <?php if (!$tickets): ?><div class="card muted">Обращений пока нет.</div><?php endif; ?>
            </div>
            <div class="card support-new-ticket">
                <h2>Новое обращение</h2>
                <p class="muted">Опишите вопрос — ответ появится здесь и в Telegram.</p>
                <form class="stack" method="post" action="/support">
                    <input type="hidden" name="_csrf" value="<?= Web::escape(Web::csrfToken()) ?>">
                    <label>Ваш вопрос<textarea name="message" required maxlength="3500"></textarea></label>
                    <button class="button">Отправить</button>
                </form>
            </div>
        </div>
        <?php if ($faqCategories): ?><section class="section support-faq"><div class="section-head"><div><div class="eyebrow">Быстрые ответы</div><h2>Вопросы и ответы</h2></div></div><?php foreach ($faqCategories as $category): ?><div class="card"><h3><?= Web::escape($category['title']) ?></h3><div class="stack"><?php foreach ($faqItems[$category['code']] ?? [] as $item): ?><details class="faq-item"><summary><?= Web::escape($item['question']) ?></summary><div class="faq-answer"><?= nl2br(Web::escape($item['answer']), false) ?></div></details><?php endforeach; ?></div></div><?php endforeach; ?></section><?php endif; ?>
    </div>
</section>
