<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Domain;

use DateTimeImmutable;
use PDO;
use Throwable;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Core\Logger;
use Vpn\Cabinet\Telegram\TelegramApi;

final class SubscriptionReminderService
{
    public const DAYS = [7, 3, 1, 0];

    public function __construct(private readonly TelegramApi $telegram = new TelegramApi())
    {
    }

    /** @return array{enabled:bool,sent:int,failed:int,skipped:int} */
    public function run(?DateTimeImmutable $moment = null, bool $force = false): array
    {
        $result = ['enabled' => (bool) Config::get('subscriptions.reminders_enabled', true), 'sent' => 0, 'failed' => 0, 'skipped' => 0];
        if (!$result['enabled']) {
            return $result;
        }

        $moment ??= new DateTimeImmutable();
        $sendHour = max(0, min(23, (int) Config::get('subscriptions.reminder_send_hour', 10)));
        if (!$force && (int) $moment->format('G') < $sendHour) {
            return $result;
        }

        foreach (self::DAYS as $days) {
            $targetStart = $moment->setTime(0, 0)->modify('+' . $days . ' days');
            $rows = $this->due($days, $targetStart, $targetStart->modify('+1 day'));
            foreach ($rows as $row) {
                if (!$this->claim($row, $days)) {
                    $result['skipped']++;
                    continue;
                }
                try {
                    $sent = $this->telegram->sendMessage(
                        (int) $row['telegram_id'],
                        $this->render($row, $days),
                        $this->replyMarkup($row),
                    );
                    Database::connection()->prepare(
                        'UPDATE subscription_reminders
                         SET status="sent",telegram_message_id=?,error_message=NULL,sent_at=?,updated_at=?
                         WHERE subscription_id=? AND reminder_days=? AND expires_at=?'
                    )->execute([
                        (int) ($sent['message_id'] ?? 0),
                        Database::now(),
                        Database::now(),
                        (int) $row['subscription_id'],
                        $days,
                        (string) $row['expires_at'],
                    ]);
                    $result['sent']++;
                } catch (Throwable $exception) {
                    Database::connection()->prepare(
                        'UPDATE subscription_reminders
                         SET status="failed",error_message=?,updated_at=?
                         WHERE subscription_id=? AND reminder_days=? AND expires_at=?'
                    )->execute([
                        mb_substr($exception->getMessage(), 0, 2000),
                        Database::now(),
                        (int) $row['subscription_id'],
                        $days,
                        (string) $row['expires_at'],
                    ]);
                    Logger::warning('Subscription reminder delivery failed', [
                        'subscription_id' => (int) $row['subscription_id'],
                        'days' => $days,
                        'error' => $exception->getMessage(),
                    ]);
                    $result['failed']++;
                }
            }
        }
        return $result;
    }

    /** @return list<array<string,mixed>> */
    public function recent(int $limit = 100): array
    {
        $limit = max(1, min($limit, 300));
        return Database::connection()->query(
            'SELECT r.*,u.telegram_id,u.username,p.name plan_name,
                    COALESCE(NULLIF(sn.display_name,""),p.name) subscription_name
             FROM subscription_reminders r
             JOIN subscriptions s ON s.id=r.subscription_id
             JOIN users u ON u.id=s.user_id
             JOIN plans p ON p.id=s.plan_id
             LEFT JOIN subscription_names sn ON sn.subscription_id=s.id
             ORDER BY r.created_at DESC,r.subscription_id DESC,r.reminder_days DESC
             LIMIT ' . $limit
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function defaultText(int $days): string
    {
        return match ($days) {
            7 => "Напоминаем: подписка «{subscription}» закончится через 7 дней.\n\nТариф: {plan}\nДата окончания: {expires}",
            3 => "До окончания подписки «{subscription}» осталось 3 дня.\n\nТариф: {plan}\nДата окончания: {expires}",
            1 => "Подписка «{subscription}» закончится завтра.\n\nТариф: {plan}\nДата окончания: {expires}",
            0 => "Сегодня заканчивается подписка «{subscription}». Продлите её, чтобы сохранить доступ.\n\nТариф: {plan}\nДата окончания: {expires}",
            default => "До окончания подписки «{subscription}» осталось {days} дней.\n\nДата окончания: {expires}",
        };
    }

    /** @return list<array<string,mixed>> */
    private function due(int $days, DateTimeImmutable $start, DateTimeImmutable $end): array
    {
        $statusWhere = $days === 0 ? 's.status IN ("active","expired")' : 's.status="active"';
        $stmt = Database::connection()->prepare(
            'SELECT s.id subscription_id,s.subscription_token,s.expires_at,s.status,
                    p.name plan_name,p.is_active plan_is_active,u.telegram_id,
                    COALESCE(NULLIF(sn.display_name,""),p.name) subscription_name
             FROM subscriptions s
             JOIN users u ON u.id=s.user_id
             JOIN plans p ON p.id=s.plan_id
             LEFT JOIN subscription_names sn ON sn.subscription_id=s.id
             LEFT JOIN subscription_reminders r
               ON r.subscription_id=s.id AND r.reminder_days=? AND r.expires_at=s.expires_at
             WHERE s.expires_at>=? AND s.expires_at<?
               AND u.is_blocked=0 AND u.telegram_id>0
               AND ' . $statusWhere . '
               AND (r.subscription_id IS NULL
                    OR (r.status="failed" AND r.attempts<3)
                    OR (r.status="processing" AND r.updated_at<?))
             ORDER BY s.expires_at,s.id
             LIMIT 200'
        );
        $stmt->execute([
            $days,
            $start->format('Y-m-d H:i:s'),
            $end->format('Y-m-d H:i:s'),
            (new DateTimeImmutable())->modify('-10 minutes')->format('Y-m-d H:i:s'),
        ]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @param array<string,mixed> $row */
    private function claim(array $row, int $days): bool
    {
        return Database::transaction(static function (PDO $pdo) use ($row, $days): bool {
            $select = $pdo->prepare(Database::forUpdate(
                'SELECT status,attempts,updated_at FROM subscription_reminders
                 WHERE subscription_id=? AND reminder_days=? AND expires_at=?'
            ));
            $key = [(int) $row['subscription_id'], $days, (string) $row['expires_at']];
            $select->execute($key);
            $existing = $select->fetch(PDO::FETCH_ASSOC);
            $now = Database::now();
            if (!$existing) {
                $insert = $pdo->prepare(
                    'INSERT INTO subscription_reminders
                     (subscription_id,reminder_days,expires_at,status,attempts,created_at,updated_at)
                     VALUES (?,?,?,"processing",1,?,?)'
                );
                $insert->execute([...$key, $now, $now]);
                return true;
            }
            if ((string) $existing['status'] === 'sent' || (int) $existing['attempts'] >= 3) {
                return false;
            }
            $stale = strtotime((string) $existing['updated_at']) <= strtotime('-10 minutes');
            if ((string) $existing['status'] === 'processing' && !$stale) {
                return false;
            }
            $update = $pdo->prepare(
                'UPDATE subscription_reminders
                 SET status="processing",attempts=attempts+1,error_message=NULL,updated_at=?
                 WHERE subscription_id=? AND reminder_days=? AND expires_at=?'
            );
            $update->execute([$now, ...$key]);
            return true;
        });
    }

    /** @param array<string,mixed> $row */
    private function render(array $row, int $days): string
    {
        $key = 'subscriptions.reminder_' . $days . '_text';
        $template = trim((string) Config::get($key, ''));
        if ($template === '') {
            $template = self::defaultText($days);
        }
        $text = strtr(str_replace('\\n', "\n", $template), [
            '{subscription}' => (string) $row['subscription_name'],
            '{plan}' => (string) $row['plan_name'],
            '{expires}' => date('d.m.Y H:i', strtotime((string) $row['expires_at'])),
            '{days}' => (string) $days,
        ]);
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** @param array<string,mixed> $row */
    private function replyMarkup(array $row): ?array
    {
        $keyboard = [];
        if ((int) $row['plan_is_active'] === 1) {
            $keyboard[] = [['text' => 'Продлить подписку', 'callback_data' => 'renew:' . (int) $row['subscription_id']]];
        }
        $baseUrl = rtrim((string) Config::get('app.subscription_url'), '/');
        if ($baseUrl !== '') {
            $keyboard[] = [[
                'text' => 'Открыть подписку',
                'url' => $baseUrl . '/s/' . rawurlencode((string) $row['subscription_token']) . '/view',
            ]];
        }
        return $keyboard === [] ? null : ['inline_keyboard' => $keyboard];
    }
}
