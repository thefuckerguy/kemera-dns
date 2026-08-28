<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Domain;

use DateTimeImmutable;
use PDO;
use PDOException;
use RuntimeException;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Core\Id;
use Vpn\Cabinet\Telegram\TelegramApi;

final class TicketService
{
    public const STATUS_OPEN = 'open';
    public const STATUS_WAITING_USER = 'waiting_user';
    public const STATUS_WAITING_SUPPORT = 'waiting_support';
    public const STATUS_CLOSED = 'closed';
    public const FORUM_MAPPING_UNMAPPED = 'unmapped';
    public const FORUM_MAPPING_ACTIVE = 'active';
    public const FORUM_MAPPING_QUARANTINED = 'quarantined';
    public const FORUM_RESOLUTION_ACTIVE = 'active';
    public const FORUM_RESOLUTION_MISSING = 'missing';
    public const FORUM_RESOLUTION_QUARANTINED = 'quarantined';
    public const FORUM_RESOLUTION_AMBIGUOUS = 'ambiguous';
    public const DEFAULT_HISTORY_PAGE = 50;
    public const ABSOLUTE_HISTORY_PAGE_LIMIT = 100;

    private readonly TicketNotificationOutbox $outbox;
    private readonly SupportQuotaService $quotas;

    public function __construct(
        TelegramApi $telegram = new TelegramApi(),
        BotTextService $botTexts = new BotTextService(),
        ?TicketNotificationOutbox $outbox = null,
        ?SupportQuotaService $quotas = null,
    ) {
        $this->outbox = $outbox ?? new TicketNotificationOutbox($telegram, $botTexts);
        $this->quotas = $quotas ?? new SupportQuotaService();
    }

    public function create(array $user, string $message, ?array $telegramMessage = null): array
    {
        return $this->createWithSource($user, $message, $telegramMessage, null);
    }

    public function createForCatalogOrder(array $user, string $message, string $catalogOrderId): array
    {
        $catalogOrderId = trim($catalogOrderId);
        if ($catalogOrderId === '' || strlen($catalogOrderId) > 64) {
            throw new RuntimeException('Некорректный source catalog order для обращения.');
        }
        return $this->createWithSource($user, $message, null, $catalogOrderId);
    }

    private function createWithSource(array $user, string $message, ?array $telegramMessage, ?string $catalogOrderId): array
    {
        $message = trim($message);
        if ($message === '') {
            throw new RuntimeException('Сообщение обращения не может быть пустым');
        }
        if (mb_strlen($message) > 3500) {
            throw new RuntimeException('Сообщение обращения не должно превышать 3500 символов');
        }
        $userId = (int) ($user['id'] ?? 0);
        if ($userId < 1) {
            throw new RuntimeException('Клиент обращения не найден.');
        }
        $subject = mb_substr(preg_replace('/\s+/', ' ', $message) ?: $message, 0, 100);
        $publicId = Id::publicTicket();
        $now = Database::now();
        $slaDueAt = $this->slaDeadline($now, 'normal');
        try {
            $created = Database::transaction(function (PDO $pdo) use (
                $userId,
                $subject,
                $publicId,
                $message,
                $telegramMessage,
                $catalogOrderId,
                $now,
                $slaDueAt,
            ): array {
                if ($catalogOrderId !== null) {
                    $existing = $pdo->prepare(Database::forUpdate('SELECT id FROM tickets WHERE source_catalog_order_id=?'));
                    $existing->execute([$catalogOrderId]);
                    $existingId = (int) $existing->fetchColumn();
                    if ($existingId > 0) {
                        return ['ticket_id' => $existingId, 'message_id' => 0, 'created' => false];
                    }
                } else {
                    $this->quotas->consumeCreate($pdo, $userId);
                }
                $stmt = $pdo->prepare(
                    'INSERT INTO tickets (public_id,user_id,subject,status,priority,sla_due_at,last_message_at,source_catalog_order_id)
                     VALUES (?,?,?,"waiting_support","normal",?,?,?)'
                );
                $stmt->execute([$publicId, $userId, $subject, $slaDueAt, $now, $catalogOrderId]);
                $ticketId = (int) $pdo->lastInsertId();
                $stmt = $pdo->prepare(
                    'INSERT INTO ticket_messages (ticket_id,sender_type,user_id,body,content_type,telegram_message_id)
                     VALUES (?,"user",?,?,?,?)'
                );
                $stmt->execute([
                    $ticketId,
                    $userId,
                    $message,
                    self::contentType($telegramMessage),
                    $telegramMessage['message_id'] ?? null,
                ]);
                $messageId = (int) $pdo->lastInsertId();
                $this->outbox->enqueue($pdo, $ticketId, null, TicketNotificationOutbox::FORUM_INIT, 'ticket:' . $ticketId . ':forum_init');
                $this->outbox->enqueue($pdo, $ticketId, $messageId, TicketNotificationOutbox::FORUM_MESSAGE, 'message:' . $messageId . ':forum');
                return ['ticket_id' => $ticketId, 'message_id' => $messageId, 'created' => true];
            });
        } catch (PDOException $exception) {
            if ($catalogOrderId === null || (string) $exception->getCode() !== '23000') {
                throw $exception;
            }
            $existing = Database::connection()->prepare('SELECT id FROM tickets WHERE source_catalog_order_id=?');
            $existing->execute([$catalogOrderId]);
            $existingId = (int) $existing->fetchColumn();
            if ($existingId < 1) {
                throw $exception;
            }
            $created = ['ticket_id' => $existingId, 'message_id' => 0, 'created' => false];
        }
        $ticketId = (int) $created['ticket_id'];
        if ($created['created'] === true) {
            $this->outbox->dispatchTicket($ticketId);
        }
        return $this->find($ticketId) ?? throw new RuntimeException('Тикет не найден после создания');
    }

    public function addUserMessage(
        array $ticket,
        array $user,
        string $message,
        ?array $telegramMessage = null,
        ?int $replyToMessageId = null,
        ?int $expectedVersion = null,
    ): void {
        $message = trim($message);
        if ($message === '' || mb_strlen($message) > 3500) {
            throw new RuntimeException('Сообщение должно содержать от 1 до 3500 символов');
        }
        $ticketId = (int) $ticket['id'];
        $userId = (int) $user['id'];
        $expectedVersion ??= (int) ($ticket['version'] ?? 0);
        $replyToMessageId = $replyToMessageId ?: $this->replyFromTelegram($ticket, $telegramMessage, 'telegram_message_id');
        $replyToMessageId = $this->validateReply($ticketId, $replyToMessageId);
        $now = Database::now();
        Database::transaction(function (PDO $pdo) use (
            $ticketId,
            $userId,
            $message,
            $telegramMessage,
            $replyToMessageId,
            $expectedVersion,
            $now,
        ): void {
            $this->quotas->consumeUserMessage($pdo, $userId);
            $transition = $pdo->prepare(
                'UPDATE tickets SET status="waiting_support",last_message_at=?,version=version+1,updated_at=?
                 WHERE id=? AND user_id=? AND version=? AND status<>"closed"'
            );
            $transition->execute([$now, $now, $ticketId, $userId, $expectedVersion]);
            if ($transition->rowCount() !== 1) {
                throw new TicketConflict();
            }
            $stmt = $pdo->prepare(
                'INSERT INTO ticket_messages (ticket_id,sender_type,user_id,body,content_type,telegram_message_id)
                 VALUES (?,"user",?,?,?,?)'
            );
            $stmt->execute([$ticketId, $userId, $message, self::contentType($telegramMessage), $telegramMessage['message_id'] ?? null]);
            $messageId = (int) $pdo->lastInsertId();
            $this->attachReply($pdo, $messageId, $replyToMessageId);
            $this->outbox->enqueue($pdo, $ticketId, $messageId, TicketNotificationOutbox::FORUM_MESSAGE, 'message:' . $messageId . ':forum');
        });
        $this->outbox->dispatchTicket($ticketId);
    }

    public function addOperatorMessage(
        array $ticket,
        string $message,
        ?int $adminId = null,
        ?array $forumMessage = null,
        ?int $replyToMessageId = null,
        ?int $expectedVersion = null,
    ): void {
        $message = trim($message);
        if ($message === '' || mb_strlen($message) > 3500) {
            throw new RuntimeException('Ответ должен содержать от 1 до 3500 символов');
        }
        $ticketId = (int) $ticket['id'];
        $expectedVersion ??= (int) ($ticket['version'] ?? 0);
        $replyToMessageId = $replyToMessageId ?: $this->replyFromTelegram($ticket, $forumMessage, 'forum_message_id');
        $replyToMessageId = $this->validateReply($ticketId, $replyToMessageId);
        $now = Database::now();
        Database::transaction(function (PDO $pdo) use (
            $ticketId,
            $message,
            $adminId,
            $forumMessage,
            $replyToMessageId,
            $expectedVersion,
            $now,
        ): void {
            $transition = $pdo->prepare(
                'UPDATE tickets SET status="waiting_user",last_message_at=?,first_response_at=COALESCE(first_response_at,?),
                                    version=version+1,updated_at=?
                 WHERE id=? AND version=? AND status<>"closed"'
            );
            $transition->execute([$now, $now, $now, $ticketId, $expectedVersion]);
            if ($transition->rowCount() !== 1) {
                throw new TicketConflict();
            }
            $stmt = $pdo->prepare(
                'INSERT INTO ticket_messages (ticket_id,sender_type,admin_id,body,content_type,forum_message_id)
                 VALUES (?,"operator",?,?,?,?)'
            );
            $stmt->execute([$ticketId, $adminId, $message, self::contentType($forumMessage), $forumMessage['message_id'] ?? null]);
            $messageId = (int) $pdo->lastInsertId();
            $this->attachReply($pdo, $messageId, $replyToMessageId);
            $this->outbox->enqueue($pdo, $ticketId, $messageId, TicketNotificationOutbox::USER_MESSAGE, 'message:' . $messageId . ':user');
            if ($forumMessage === null) {
                $this->outbox->enqueue($pdo, $ticketId, $messageId, TicketNotificationOutbox::FORUM_MESSAGE, 'message:' . $messageId . ':forum');
            }
        });
        $this->outbox->dispatchTicket($ticketId);
    }

    public function close(array $ticket, ?int $adminId = null, ?int $expectedVersion = null): void
    {
        $ticketId = (int) $ticket['id'];
        $expectedVersion ??= (int) ($ticket['version'] ?? 0);
        $now = Database::now();
        Database::transaction(function (PDO $pdo) use ($ticketId, $adminId, $expectedVersion, $now): void {
            $transition = $pdo->prepare(
                'UPDATE tickets SET status="closed",closed_at=?,version=version+1,updated_at=?
                 WHERE id=? AND version=? AND status<>"closed"'
            );
            $transition->execute([$now, $now, $ticketId, $expectedVersion]);
            if ($transition->rowCount() !== 1) {
                throw new TicketConflict();
            }
            $pdo->prepare(
                'INSERT INTO ticket_messages (ticket_id,sender_type,admin_id,body) VALUES (?,"system",?,"Обращение закрыто")'
            )->execute([$ticketId, $adminId]);
            $version = $expectedVersion + 1;
            $this->outbox->enqueue($pdo, $ticketId, null, TicketNotificationOutbox::USER_CLOSED, 'ticket:' . $ticketId . ':closed:' . $version . ':user');
            $this->outbox->enqueue($pdo, $ticketId, null, TicketNotificationOutbox::FORUM_RENAME_CLOSED, 'ticket:' . $ticketId . ':closed:' . $version . ':rename');
            $this->outbox->enqueue($pdo, $ticketId, null, TicketNotificationOutbox::FORUM_CLOSE, 'ticket:' . $ticketId . ':closed:' . $version . ':forum_close');
        });
        $this->outbox->dispatchTicket($ticketId);
    }

    public function find(int $id): ?array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM tickets WHERE id=?');
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** @return array{state:string,ticket:?array,candidate_count:int} */
    public function resolveForumTopic(string $forumChatId, int $topicId): array
    {
        if (preg_match('/^-?[1-9]\d{0,18}$/', $forumChatId) !== 1 || $topicId < 1) {
            return ['state' => self::FORUM_RESOLUTION_MISSING, 'ticket' => null, 'candidate_count' => 0];
        }
        $stmt = Database::connection()->prepare(
            'SELECT * FROM tickets WHERE forum_chat_id=? AND forum_topic_id=? AND forum_mapping_status=? LIMIT 2'
        );
        $stmt->execute([$forumChatId, $topicId, self::FORUM_MAPPING_ACTIVE]);
        $exact = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (count($exact) === 1) {
            return ['state' => self::FORUM_RESOLUTION_ACTIVE, 'ticket' => $exact[0], 'candidate_count' => 1];
        }
        if (count($exact) > 1) {
            return ['state' => self::FORUM_RESOLUTION_AMBIGUOUS, 'ticket' => null, 'candidate_count' => count($exact)];
        }
        $stmt = Database::connection()->prepare(
            'SELECT * FROM tickets WHERE forum_topic_id=? AND forum_mapping_status=? ORDER BY id LIMIT 2'
        );
        $stmt->execute([$topicId, self::FORUM_MAPPING_QUARANTINED]);
        $quarantined = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($quarantined !== []) {
            return [
                'state' => self::FORUM_RESOLUTION_QUARANTINED,
                'ticket' => count($quarantined) === 1 ? $quarantined[0] : null,
                'candidate_count' => count($quarantined),
            ];
        }
        return ['state' => self::FORUM_RESOLUTION_MISSING, 'ticket' => null, 'candidate_count' => 0];
    }

    /** @return array{messages:list<array<string,mixed>>,before_cursor:?int,after_cursor:?int,has_older:bool,has_newer:bool,limit:int} */
    public function messagePage(int $ticketId, ?int $beforeId = null, ?int $afterId = null, ?int $requestedLimit = null): array
    {
        $configured = max(1, min(self::ABSOLUTE_HISTORY_PAGE_LIMIT, (int) Config::get('support.history_page_limit', self::DEFAULT_HISTORY_PAGE)));
        $limit = max(1, min($configured, $requestedLimit ?? $configured));
        $parameters = [$ticketId];
        $condition = '';
        $direction = 'DESC';
        if (($afterId ?? 0) > 0) {
            $condition = ' AND m.id>?';
            $parameters[] = (int) $afterId;
            $direction = 'ASC';
        } elseif (($beforeId ?? 0) > 0) {
            $condition = ' AND m.id<?';
            $parameters[] = (int) $beforeId;
        }
        $stmt = Database::connection()->prepare(
            'SELECT m.*,x.reply_to_message_id,r.sender_type reply_sender_type,r.body reply_body
             FROM ticket_messages m
             LEFT JOIN ticket_message_replies x ON x.message_id=m.id
             LEFT JOIN ticket_messages r ON r.id=x.reply_to_message_id
             WHERE m.ticket_id=?' . $condition . ' ORDER BY m.id ' . $direction . ' LIMIT ' . ($limit + 1)
        );
        $stmt->execute($parameters);
        $messages = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $hasExtra = count($messages) > $limit;
        if ($hasExtra) {
            array_pop($messages);
        }
        if ($direction === 'DESC') {
            $messages = array_reverse($messages);
        }
        $firstId = $messages !== [] ? (int) $messages[0]['id'] : null;
        $lastId = $messages !== [] ? (int) $messages[count($messages) - 1]['id'] : null;
        return [
            'messages' => $messages,
            'before_cursor' => $firstId,
            'after_cursor' => $lastId,
            'has_older' => $direction === 'DESC' && $hasExtra,
            'has_newer' => $direction === 'ASC' && $hasExtra,
            'limit' => $limit,
        ];
    }

    /** @return list<array<string,mixed>> */
    public function messages(int $ticketId, int $afterId = 0): array
    {
        return $this->messagePage($ticketId, null, $afterId > 0 ? $afterId : null)['messages'];
    }

    public function markRead(int $ticketId, string $viewer, ?int $upToMessageId = null): void
    {
        if (!in_array($viewer, ['admin', 'user'], true)) {
            throw new RuntimeException('Неизвестный тип читателя');
        }
        $stmt = Database::connection()->prepare('SELECT COALESCE(MAX(id),0) FROM ticket_messages WHERE ticket_id=?');
        $stmt->execute([$ticketId]);
        $lastId = (int) $stmt->fetchColumn();
        if ($upToMessageId !== null) {
            $lastId = min($lastId, max(0, $upToMessageId));
        }
        $column = $viewer === 'admin' ? 'admin_read_message_id' : 'user_read_message_id';
        if (Database::isSqlite()) {
            Database::connection()->prepare(
                'INSERT INTO ticket_read_state (ticket_id,' . $column . ',updated_at) VALUES (?,?,?)
                 ON CONFLICT(ticket_id) DO UPDATE SET ' . $column . '=MAX(' . $column . ',excluded.' . $column . '),updated_at=excluded.updated_at'
            )->execute([$ticketId, $lastId, Database::now()]);
            return;
        }
        Database::connection()->prepare(
            'INSERT INTO ticket_read_state (ticket_id,' . $column . ',updated_at) VALUES (?,?,?)
             ON DUPLICATE KEY UPDATE ' . $column . '=GREATEST(' . $column . ',VALUES(' . $column . ')),updated_at=VALUES(updated_at)'
        )->execute([$ticketId, $lastId, Database::now()]);
    }

    public function unreadForAdmin(?int $ticketId = null): int
    {
        $sql = 'SELECT COUNT(*) FROM ticket_messages m
                LEFT JOIN ticket_read_state rs ON rs.ticket_id=m.ticket_id
                WHERE m.sender_type="user" AND m.id>COALESCE(rs.admin_read_message_id,0)';
        $parameters = [];
        if ($ticketId !== null) {
            $sql .= ' AND m.ticket_id=?';
            $parameters[] = $ticketId;
        }
        $stmt = Database::connection()->prepare($sql);
        $stmt->execute($parameters);
        return (int) $stmt->fetchColumn();
    }

    public function unreadForUser(int $userId, ?int $ticketId = null): int
    {
        $sql = 'SELECT COUNT(*) FROM ticket_messages m
                JOIN tickets t ON t.id=m.ticket_id
                LEFT JOIN ticket_read_state rs ON rs.ticket_id=m.ticket_id
                WHERE t.user_id=? AND m.sender_type<>"user" AND m.id>COALESCE(rs.user_read_message_id,0)';
        $parameters = [$userId];
        if ($ticketId !== null) {
            $sql .= ' AND m.ticket_id=?';
            $parameters[] = $ticketId;
        }
        $stmt = Database::connection()->prepare($sql);
        $stmt->execute($parameters);
        return (int) $stmt->fetchColumn();
    }

    public static function statusLabel(string $status): string
    {
        return match ($status) {
            self::STATUS_OPEN => 'Открыт',
            self::STATUS_WAITING_SUPPORT => 'Ожидает поддержки',
            self::STATUS_WAITING_USER => 'Ожидает клиента',
            self::STATUS_CLOSED => 'Закрыт',
            default => 'Неизвестен',
        };
    }

    public static function senderLabel(string $sender): string
    {
        return match ($sender) {
            'user' => 'Клиент',
            'operator' => 'Поддержка',
            'system' => 'Система',
            default => 'Сообщение',
        };
    }

    private function validateReply(int $ticketId, ?int $messageId): ?int
    {
        if ($messageId === null || $messageId < 1) {
            return null;
        }
        $stmt = Database::connection()->prepare('SELECT id FROM ticket_messages WHERE id=? AND ticket_id=?');
        $stmt->execute([$messageId, $ticketId]);
        return $stmt->fetchColumn() === false ? null : $messageId;
    }

    private function attachReply(PDO $pdo, int $messageId, ?int $replyToMessageId): void
    {
        if ($replyToMessageId === null) {
            return;
        }
        $pdo->prepare('INSERT INTO ticket_message_replies (message_id,reply_to_message_id) VALUES (?,?)')
            ->execute([$messageId, $replyToMessageId]);
    }

    private function replyFromTelegram(array $ticket, ?array $message, string $transportColumn): ?int
    {
        $telegramReplyId = (int) ($message['reply_to_message']['message_id'] ?? 0);
        if ($telegramReplyId < 1 || !in_array($transportColumn, ['telegram_message_id', 'forum_message_id'], true)) {
            return null;
        }
        $stmt = Database::connection()->prepare(
            'SELECT id FROM ticket_messages WHERE ticket_id=? AND ' . $transportColumn . '=? LIMIT 1'
        );
        $stmt->execute([(int) $ticket['id'], $telegramReplyId]);
        $id = $stmt->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    private function slaDeadline(string $createdAt, string $priority): string
    {
        $hours = match ($priority) {
            'high' => max(1, min(720, (int) Config::get('support.sla_high_hours', 4))),
            'low' => max(1, min(720, (int) Config::get('support.sla_low_hours', 72))),
            default => max(1, min(720, (int) Config::get('support.sla_normal_hours', 24))),
        };
        return (new DateTimeImmutable($createdAt))->modify('+' . $hours . ' hours')->format('Y-m-d H:i:s');
    }

    private static function contentType(?array $message): string
    {
        if ($message === null) {
            return 'text';
        }
        foreach (['photo', 'document', 'video', 'voice', 'audio', 'animation', 'sticker'] as $type) {
            if (isset($message[$type])) {
                return $type;
            }
        }
        return 'text';
    }
}
