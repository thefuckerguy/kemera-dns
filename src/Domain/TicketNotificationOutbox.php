<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Domain;

use PDO;
use PDOException;
use RuntimeException;
use Throwable;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Core\Id;
use Vpn\Cabinet\Core\Logger;
use Vpn\Cabinet\Operations\CorrelationContext;
use Vpn\Cabinet\Telegram\TelegramApi;

final class TicketNotificationOutbox
{
    public const FORUM_INIT = 'forum_init';
    public const FORUM_MESSAGE = 'forum_message';
    public const USER_MESSAGE = 'user_message';
    public const USER_CLOSED = 'user_closed';
    public const FORUM_RENAME_CLOSED = 'forum_rename_closed';
    public const FORUM_CLOSE = 'forum_close';

    public function __construct(
        private readonly TelegramApi $telegram = new TelegramApi(),
        private readonly BotTextService $botTexts = new BotTextService(),
    ) {
    }

    public function enqueue(PDO $pdo, int $ticketId, ?int $messageId, string $effectType, string $effectKey): void
    {
        if (!in_array($effectType, [
            self::FORUM_INIT,
            self::FORUM_MESSAGE,
            self::USER_MESSAGE,
            self::USER_CLOSED,
            self::FORUM_RENAME_CLOSED,
            self::FORUM_CLOSE,
        ], true)) {
            throw new RuntimeException('Неизвестный тип ticket notification.');
        }
        try {
            $pdo->prepare(
                'INSERT INTO ticket_notification_outbox
                 (id,ticket_id,message_id,effect_key,effect_type,status,correlation_id,available_at,created_at)
                 VALUES (?,?,?,?,?,"pending",?,?,?)'
            )->execute([Id::uuid(), $ticketId, $messageId, $effectKey, $effectType, CorrelationContext::ensure(), Database::now(), Database::now()]);
        } catch (PDOException $exception) {
            if ((string) $exception->getCode() !== '23000') {
                throw $exception;
            }
        }
    }

    /** @return array{processed:int,failed:int} */
    public function dispatchTicket(int $ticketId, int $limit = 20): array
    {
        return $this->dispatch(max(1, min(100, $limit)), $ticketId);
    }

    /** @return array{processed:int,failed:int} */
    public function run(int $limit = 50): array
    {
        return $this->dispatch(max(1, min(500, $limit)), null);
    }

    /** @return array{processed:int,failed:int} */
    private function dispatch(int $limit, ?int $ticketId): array
    {
        Database::connection()->prepare(
            'UPDATE ticket_notification_outbox SET status="pending",lease_token=NULL,lease_until=NULL
             WHERE status="processing" AND lease_until<?'
        )->execute([Database::now()]);
        $processed = 0;
        $failed = 0;
        while ($processed + $failed < $limit) {
            $row = $this->claim($ticketId);
            if ($row === null) {
                break;
            }
            try {
                CorrelationContext::run((string) ($row['correlation_id'] ?? ''), function () use ($row): void {
                    $this->handle($row);
                    $this->complete((string) $row['id'], (string) $row['lease_token']);
                });
                $processed++;
            } catch (Throwable $exception) {
                CorrelationContext::run((string) ($row['correlation_id'] ?? ''), function () use ($row, $exception): void {
                    $this->retry($row, $exception);
                    Logger::warning('Ticket notification delivery failed', [
                        'ticket_id' => (int) $row['ticket_id'],
                        'effect_type' => (string) $row['effect_type'],
                        'type' => $exception::class,
                    ]);
                });
                $failed++;
            }
        }
        return ['processed' => $processed, 'failed' => $failed];
    }

    /** @return array<string,mixed>|null */
    private function claim(?int $ticketId): ?array
    {
        $leaseSeconds = max(10, min(600, (int) Config::get('support.notification_lease_seconds', 60)));
        return Database::transaction(static function (PDO $pdo) use ($ticketId, $leaseSeconds): ?array {
            $sql = 'SELECT * FROM ticket_notification_outbox
                    WHERE status="pending" AND available_at<=?';
            $parameters = [Database::now()];
            if ($ticketId !== null) {
                $sql .= ' AND ticket_id=?';
                $parameters[] = $ticketId;
            }
            $sql .= ' ORDER BY created_at,CASE effect_type
                        WHEN "forum_init" THEN 10
                        WHEN "user_message" THEN 20
                        WHEN "forum_message" THEN 30
                        WHEN "user_closed" THEN 40
                        WHEN "forum_rename_closed" THEN 50
                        WHEN "forum_close" THEN 60
                        ELSE 100 END,id LIMIT 1';
            $stmt = $pdo->prepare(Database::forUpdate($sql));
            $stmt->execute($parameters);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                return null;
            }
            $leaseToken = Id::token(24);
            $claim = $pdo->prepare(
                'UPDATE ticket_notification_outbox
                 SET status="processing",attempts=attempts+1,lease_token=?,lease_until=?
                 WHERE id=? AND status="pending"'
            );
            $claim->execute([$leaseToken, date('Y-m-d H:i:s', time() + $leaseSeconds), $row['id']]);
            if ($claim->rowCount() !== 1) {
                return null;
            }
            $row['lease_token'] = $leaseToken;
            $row['attempts'] = (int) $row['attempts'] + 1;
            return $row;
        });
    }

    /** @param array<string,mixed> $row */
    private function handle(array $row): void
    {
        $ticket = $this->ticket((int) $row['ticket_id']);
        $user = $this->ticketUser((int) $ticket['user_id']);
        $message = isset($row['message_id']) && (int) $row['message_id'] > 0
            ? $this->message((int) $row['message_id'], (int) $ticket['id'])
            : null;
        switch ((string) $row['effect_type']) {
            case self::FORUM_INIT:
                $this->initializeForum($ticket, $user);
                return;
            case self::FORUM_MESSAGE:
                if ($message === null || (int) ($message['forum_message_id'] ?? 0) > 0) {
                    return;
                }
                if (trim((string) Config::get('telegram.support_forum_id')) === '') {
                    return;
                }
                [$forumId, $threadId] = $this->requireForumTarget($this->ticket((int) $ticket['id']));
                if ((string) $message['sender_type'] === 'user' && (int) ($message['telegram_message_id'] ?? 0) > 0) {
                    try {
                        $sent = $this->telegram->forwardMessage(
                            $forumId,
                            $user['telegram_id'],
                            (int) $message['telegram_message_id'],
                            $threadId,
                        );
                    } catch (Throwable) {
                        $sent = $this->telegram->copyMessage(
                            $forumId,
                            $user['telegram_id'],
                            (int) $message['telegram_message_id'],
                            $threadId,
                        );
                    }
                } else {
                    $target = $this->replyTransport((int) ($message['reply_to_message_id'] ?? 0));
                    $sent = $this->telegram->sendMessage(
                        $forumId,
                        self::e((string) ($message['body'] ?? '')),
                        null,
                        $threadId,
                        (int) ($target['forum_message_id'] ?? 0),
                    );
                }
                Database::connection()->prepare(
                    'UPDATE ticket_messages SET forum_message_id=? WHERE id=? AND forum_message_id IS NULL'
                )->execute([(int) ($sent['message_id'] ?? 0), (int) $message['id']]);
                return;
            case self::USER_MESSAGE:
                if ($message === null || (int) ($message['telegram_message_id'] ?? 0) > 0) {
                    return;
                }
                $target = $this->replyTransport((int) ($message['reply_to_message_id'] ?? 0));
                $forumTarget = $this->forumTarget($ticket);
                if ((int) ($message['forum_message_id'] ?? 0) > 0 && $forumTarget !== null) {
                    $sent = $this->telegram->copyMessage(
                        (int) $user['telegram_id'],
                        $forumTarget[0],
                        (int) $message['forum_message_id'],
                        null,
                        (int) ($target['telegram_message_id'] ?? 0),
                        $this->openTicketMarkup($ticket),
                    );
                } else {
                    $sent = $this->telegram->sendMessage(
                        (int) $user['telegram_id'],
                        $this->botTexts->render('ticket_operator_reply', [
                            'id' => self::e($ticket['public_id']),
                            'message' => self::e((string) ($message['body'] ?? '')),
                        ]),
                        $this->openTicketMarkup($ticket),
                        null,
                        (int) ($target['telegram_message_id'] ?? 0),
                    );
                }
                Database::connection()->prepare(
                    'UPDATE ticket_messages SET telegram_message_id=? WHERE id=? AND telegram_message_id IS NULL'
                )->execute([(int) ($sent['message_id'] ?? 0), (int) $message['id']]);
                return;
            case self::USER_CLOSED:
                $closedText = $this->botTexts->render('ticket_closed', ['id' => self::e($ticket['public_id'])]);
                $this->telegram->sendMessage(
                    (int) $user['telegram_id'],
                    str_contains($closedText, '✅') ? $closedText : '✅ ' . $closedText,
                    $this->closedTicketMarkup(),
                );
                return;
            case self::FORUM_RENAME_CLOSED:
                if (trim((string) Config::get('telegram.support_forum_id')) === '') {
                    return;
                }
                [$forumId, $threadId] = $this->requireForumTarget($ticket);
                $this->telegram->editForumTopic($forumId, $threadId, self::topicName($user, true));
                return;
            case self::FORUM_CLOSE:
                if (trim((string) Config::get('telegram.support_forum_id')) === '') {
                    return;
                }
                [$forumId, $threadId] = $this->requireForumTarget($ticket);
                $this->telegram->closeForumTopic($forumId, $threadId);
                return;
        }
    }

    private function initializeForum(array $ticket, array $user): void
    {
        $configuredForum = trim((string) Config::get('telegram.support_forum_id'));
        if ($configuredForum === '') {
            return;
        }
        $target = $this->forumTarget($ticket);
        if ($target === null) {
            if (($ticket['forum_mapping_status'] ?? TicketService::FORUM_MAPPING_UNMAPPED) !== TicketService::FORUM_MAPPING_UNMAPPED) {
                throw new RuntimeException('Forum mapping тикета не может быть активирован автоматически.');
            }
            $topic = $this->telegram->createForumTopic($configuredForum, self::topicName($user, false));
            $threadId = (int) ($topic['message_thread_id'] ?? 0);
            if ($threadId < 1) {
                throw new RuntimeException('Telegram не вернул ID темы.');
            }
            Database::connection()->prepare(
                'UPDATE tickets SET forum_chat_id=?,forum_topic_id=?,forum_mapping_status=?
                 WHERE id=? AND forum_mapping_status=?'
            )->execute([
                $configuredForum,
                $threadId,
                TicketService::FORUM_MAPPING_ACTIVE,
                (int) $ticket['id'],
                TicketService::FORUM_MAPPING_UNMAPPED,
            ]);
            $target = [$configuredForum, $threadId];
        }
        $this->telegram->sendMessage($target[0], self::clientCard($user), null, $target[1]);
    }

    private function complete(string $id, string $leaseToken): void
    {
        $stmt = Database::connection()->prepare(
            'UPDATE ticket_notification_outbox
             SET status="done",lease_token=NULL,lease_until=NULL,last_error=NULL,completed_at=?
             WHERE id=? AND status="processing" AND lease_token=?'
        );
        $stmt->execute([Database::now(), $id, $leaseToken]);
        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException('Ticket outbox lease потерян при завершении.');
        }
    }

    /** @param array<string,mixed> $row */
    private function retry(array $row, Throwable $exception): void
    {
        $delay = min(3600, 2 ** min(10, max(1, (int) $row['attempts'])));
        Database::connection()->prepare(
            'UPDATE ticket_notification_outbox
             SET status="pending",available_at=?,lease_token=NULL,lease_until=NULL,last_error=?
             WHERE id=? AND status="processing" AND lease_token=?'
        )->execute([
            date('Y-m-d H:i:s', time() + $delay),
            mb_substr($exception->getMessage(), 0, 5000),
            $row['id'],
            $row['lease_token'],
        ]);
    }

    /** @return array<string,mixed> */
    private function ticket(int $ticketId): array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM tickets WHERE id=?');
        $stmt->execute([$ticketId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Тикет notification outbox не найден.');
    }

    /** @return array<string,mixed> */
    private function ticketUser(int $userId): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT id,telegram_id,username,first_name,last_name FROM users WHERE id=?'
        );
        $stmt->execute([$userId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Клиент ticket outbox не найден.');
    }

    /** @return array<string,mixed> */
    private function message(int $messageId, int $ticketId): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT m.*,r.reply_to_message_id
             FROM ticket_messages m LEFT JOIN ticket_message_replies r ON r.message_id=m.id
             WHERE m.id=? AND m.ticket_id=?'
        );
        $stmt->execute([$messageId, $ticketId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Сообщение ticket outbox не найдено.');
    }

    /** @return array<string,mixed> */
    private function replyTransport(int $messageId): array
    {
        if ($messageId < 1) {
            return [];
        }
        $stmt = Database::connection()->prepare('SELECT telegram_message_id,forum_message_id FROM ticket_messages WHERE id=?');
        $stmt->execute([$messageId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    /** @return array{0:string,1:int} */
    private function requireForumTarget(array $ticket): array
    {
        $target = $this->forumTarget($ticket);
        if ($target === null) {
            throw new RuntimeException('Forum mapping тикета не активен.');
        }
        return $target;
    }

    /** @return array{0:string,1:int}|null */
    private function forumTarget(array $ticket): ?array
    {
        $forumId = trim((string) ($ticket['forum_chat_id'] ?? ''));
        $topicId = (int) ($ticket['forum_topic_id'] ?? 0);
        if (
            ($ticket['forum_mapping_status'] ?? TicketService::FORUM_MAPPING_UNMAPPED) !== TicketService::FORUM_MAPPING_ACTIVE
            || preg_match('/^-?[1-9]\d{0,18}$/', $forumId) !== 1
            || $topicId < 1
        ) {
            return null;
        }
        return [$forumId, $topicId];
    }

    private function openTicketMarkup(array $ticket): array
    {
        return ['inline_keyboard' => [
            [['text' => $this->botTexts->render('button_close_ticket'), 'callback_data' => 'ticket:close:' . (int) $ticket['id']]],
            [['text' => $this->botTexts->render('button_back_support'), 'callback_data' => 'support']],
        ]];
    }

    private function closedTicketMarkup(): array
    {
        return ['inline_keyboard' => [
            [['text' => $this->botTexts->render('button_new_ticket'), 'callback_data' => 'ticket:new']],
            [['text' => $this->botTexts->render('button_back_support'), 'callback_data' => 'support']],
        ]];
    }

    private static function topicName(array $user, bool $closed): string
    {
        $name = trim((string) ($user['first_name'] ?? '') . ' ' . (string) ($user['last_name'] ?? ''));
        if ($name === '') {
            $name = trim((string) ($user['username'] ?? ''));
        }
        if ($name === '') {
            $name = 'Клиент ' . (string) ($user['telegram_id'] ?? $user['id'] ?? '');
        }
        return ($closed ? '✅ ' : '💬 ') . mb_substr($name, 0, 120);
    }

    private static function clientCard(array $user): string
    {
        $telegramId = (string) ($user['telegram_id'] ?? '');
        $username = ltrim(trim((string) ($user['username'] ?? '')), '@');
        $usernameLine = $username !== ''
            ? '<a href="https://t.me/' . rawurlencode($username) . '">@' . self::e($username) . '</a>'
            : '—';
        $profileUrl = rtrim((string) Config::get('app.admin_url'), '/') . '/admin/users/' . (int) $user['id'];
        $userIdLine = (int) $telegramId > 0
            ? '<a href="tg://user?id=' . self::e($telegramId) . '"><code>' . self::e($telegramId) . '</code></a>'
            : '<code>email</code>';
        return '👤 <b>User ID:</b> ' . $userIdLine
            . "\n🔗 <b>Username:</b> " . $usernameLine
            . "\n🛠 <b>Профиль:</b> <a href=\"" . self::e($profileUrl) . '">открыть в админке</a>';
    }

    private static function e(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
