<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Payment;

use Closure;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Core\Id;
use Vpn\Cabinet\Core\Logger;
use Vpn\Cabinet\Core\MailService;
use Vpn\Cabinet\Telegram\TelegramApi;

final class RecurringNotificationOutbox
{
    private readonly Closure $mailSender;

    /** @param callable(string,string,string):void|null $mailSender */
    public function __construct(
        private readonly TelegramApi $telegram = new TelegramApi(),
        ?callable $mailSender = null,
    ) {
        $this->mailSender = $mailSender !== null
            ? Closure::fromCallable($mailSender)
            : static function (string $to, string $subject, string $body): void {
                (new MailService())->send($to, $subject, $body);
            };
    }

    public function enqueue(
        PDO $pdo,
        string $policyId,
        int $userId,
        ?string $attemptId,
        string $effectKey,
        string $notificationType,
        string $message,
    ): void {
        try {
            $pdo->prepare(
                'INSERT INTO renewal_notification_outbox
                 (id,attempt_id,policy_id,user_id,effect_key,notification_type,message_text,status,available_at,created_at)
                 VALUES (?,?,?,?,?,?,?,"pending",?,?)'
            )->execute([
                Id::uuid(),
                $attemptId,
                $policyId,
                $userId,
                $effectKey,
                $notificationType,
                mb_substr($message, 0, 3500),
                Database::now(),
                Database::now(),
            ]);
        } catch (PDOException $exception) {
            if ((string) $exception->getCode() !== '23000') {
                throw $exception;
            }
        }
    }

    /** @return array{processed:int,failed:int} */
    public function run(int $limit = 50): array
    {
        $limit = max(1, min(500, $limit));
        Database::connection()->prepare(
            'UPDATE renewal_notification_outbox SET status="pending",lease_token=NULL,lease_until=NULL
             WHERE status="processing" AND lease_until<?'
        )->execute([Database::now()]);
        $processed = 0;
        $failed = 0;
        while ($processed + $failed < $limit) {
            $row = $this->claim();
            if ($row === null) {
                break;
            }
            try {
                $this->deliver($row);
                $done = Database::connection()->prepare(
                    'UPDATE renewal_notification_outbox
                     SET status="done",lease_token=NULL,lease_until=NULL,last_error=NULL,completed_at=?
                     WHERE id=? AND status="processing" AND lease_token=?'
                );
                $done->execute([Database::now(), $row['id'], $row['lease_token']]);
                if ($done->rowCount() !== 1) {
                    throw new RuntimeException('Recurring notification lease потерян при завершении.');
                }
                $processed++;
            } catch (Throwable $exception) {
                $delay = min(3600, 2 ** min(10, max(1, (int) $row['attempts'])));
                Database::connection()->prepare(
                    'UPDATE renewal_notification_outbox
                     SET status="pending",available_at=?,lease_token=NULL,lease_until=NULL,last_error=?
                     WHERE id=? AND status="processing" AND lease_token=?'
                )->execute([
                    date('Y-m-d H:i:s', time() + $delay),
                    mb_substr($exception->getMessage(), 0, 5000),
                    $row['id'],
                    $row['lease_token'],
                ]);
                Logger::warning('Recurring notification delivery failed', [
                    'notification_type' => (string) $row['notification_type'],
                    'attempt_id' => (string) ($row['attempt_id'] ?? ''),
                    'type' => $exception::class,
                ]);
                $failed++;
            }
        }
        return ['processed' => $processed, 'failed' => $failed];
    }

    /** @return array<string,mixed>|null */
    private function claim(): ?array
    {
        $leaseSeconds = max(10, min(600, (int) Config::get('recurring.notification_lease_seconds', 60)));
        return Database::transaction(static function (PDO $pdo) use ($leaseSeconds): ?array {
            $stmt = $pdo->prepare(Database::forUpdate(
                'SELECT * FROM renewal_notification_outbox
                 WHERE status="pending" AND available_at<=? ORDER BY created_at,id LIMIT 1'
            ));
            $stmt->execute([Database::now()]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                return null;
            }
            $token = Id::token(24);
            $claim = $pdo->prepare(
                'UPDATE renewal_notification_outbox
                 SET status="processing",attempts=attempts+1,lease_token=?,lease_until=?
                 WHERE id=? AND status="pending"'
            );
            $claim->execute([$token, Database::after('+' . $leaseSeconds . ' seconds'), $row['id']]);
            if ($claim->rowCount() !== 1) {
                return null;
            }
            $row['lease_token'] = $token;
            $row['attempts'] = (int) $row['attempts'] + 1;
            return $row;
        });
    }

    /** @param array<string,mixed> $row */
    private function deliver(array $row): void
    {
        $stmt = Database::connection()->prepare(
            'SELECT telegram_id,COALESCE(NULLIF(email,""),receipt_email) email FROM users WHERE id=?'
        );
        $stmt->execute([(int) $row['user_id']]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Получатель recurring notification не найден.');
        if ((int) ($user['telegram_id'] ?? 0) > 0) {
            $sent = $this->telegram->sendMessage((int) $user['telegram_id'], (string) $row['message_text']);
            Database::connection()->prepare(
                'UPDATE renewal_notification_outbox SET telegram_message_id=? WHERE id=? AND lease_token=?'
            )->execute([(int) ($sent['message_id'] ?? 0), $row['id'], $row['lease_token']]);
            return;
        }
        $email = trim((string) ($user['email'] ?? ''));
        if ($email === '') {
            throw new RuntimeException('У клиента нет доступного канала уведомлений.');
        }
        ($this->mailSender)($email, self::subject((string) $row['notification_type']), strip_tags((string) $row['message_text']));
    }

    private static function subject(string $type): string
    {
        return match ($type) {
            'mandate_active' => 'Автопродление подключено',
            'renewal_succeeded' => 'Подписка автоматически продлена',
            'renewal_retry' => 'Не удалось выполнить автопродление',
            'renewal_final_failed' => 'Автопродление отключено',
            'refund', 'chargeback' => 'Изменение платежа автопродления',
            default => 'Автопродление подписки',
        };
    }
}
