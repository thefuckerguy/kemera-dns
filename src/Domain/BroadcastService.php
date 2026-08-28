<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Domain;

use Closure;
use PDO;
use RuntimeException;
use Throwable;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Core\Id;
use Vpn\Cabinet\Core\Logger;
use Vpn\Cabinet\Operations\CorrelationContext;
use Vpn\Cabinet\Telegram\TelegramApi;

final class BroadcastService
{
    public const DELIVERY_PENDING = 'PENDING';
    public const DELIVERY_PROCESSING = 'PROCESSING';
    public const DELIVERY_SENT = 'SENT';
    public const DELIVERY_RETRYABLE_FAILED = 'RETRYABLE_FAILED';
    public const DELIVERY_FINAL_FAILED = 'FINAL_FAILED';

    private readonly ?Closure $faultInjector;

    public function __construct(
        private readonly TelegramApi $telegram = new TelegramApi(),
        private readonly NewsMediaStorage $mediaStorage = new NewsMediaStorage(),
        ?callable $faultInjector = null,
    )
    {
        $this->faultInjector = $faultInjector !== null ? Closure::fromCallable($faultInjector) : null;
    }

    /** @param array<string,mixed>|null $upload */
    public function createAndQueue(
        int $adminId,
        string $title,
        string $message,
        string $audience = 'all',
        ?array $upload = null,
        string $channelChatId = '',
        array $buttons = [],
        int $repeatEvery = 0,
        string $repeatUnit = 'days',
        string $repeatUntil = '',
    ): int
    {
        $title = trim($title);
        $message = trim($message);
        $channelChatId = trim($channelChatId);
        if ($title === '' || $message === '') {
            throw new RuntimeException('Укажите заголовок и текст новости');
        }
        if (mb_strlen($title) > 190) {
            throw new RuntimeException('Заголовок новости не должен превышать 190 символов');
        }
        if (mb_strlen($message) > 3500) {
            throw new RuntimeException('Текст рассылки не должен превышать 3500 символов');
        }
        if (!in_array($audience, ['all', 'active', 'expired'], true)) {
            throw new RuntimeException('Неизвестная аудитория рассылки');
        }
        if ($channelChatId !== '' && preg_match('/^(?:@[A-Za-z0-9_]{5,32}|-100\d{6,20})$/', $channelChatId) !== 1) {
            throw new RuntimeException('Канал должен иметь вид @channel или -100...');
        }

        $buttons = $this->normalizeButtons($buttons);
        $repeatIntervalHours = $this->repeatIntervalHours($repeatEvery, $repeatUnit);
        $repeatUntil = trim($repeatUntil);
        if ($repeatIntervalHours > 0) {
            if ($channelChatId !== '') {
                throw new RuntimeException('Повторяющиеся сообщения можно отправлять только клиентам, без Telegram‑канала.');
            }
            $repeatTimestamp = strtotime($repeatUntil);
            if ($repeatTimestamp === false || $repeatTimestamp <= time()) {
                throw new RuntimeException('Укажите будущую дату завершения повторов.');
            }
            if ($repeatTimestamp > strtotime('+2 years')) {
                throw new RuntimeException('Повторы можно запланировать не более чем на 2 года.');
            }
            $repeatUntil = date('Y-m-d H:i:s', $repeatTimestamp);
        } else {
            $repeatUntil = '';
        }

        $media = $this->mediaStorage->storeUploaded($adminId, $upload);
        if ($media !== null && mb_strlen($title . "\n\n" . $message) > 1000) {
            $this->mediaStorage->discard($media['filename']);
            throw new RuntimeException('Для новости с фото или видео заголовок и текст вместе не должны превышать 1000 символов');
        }

        $now = Database::now();
        try {
            return Database::transaction(function (PDO $pdo) use ($adminId, $title, $message, $audience, $media, $channelChatId, $buttons, $repeatIntervalHours, $repeatUntil, $now): int {
                $stmt = $pdo->prepare(
                    'INSERT INTO broadcasts
                        (admin_id,title,message,media_type,media_filename,channel_chat_id,channel_status,audience,buttons_json,repeat_interval_hours,repeat_until,status,scheduled_at)
                     VALUES (?,?,?,?,?,?,?,?,?,?,?,"queued",?)'
                );
                $stmt->execute([
                    $adminId,
                    $title,
                    $message,
                    $media['type'] ?? null,
                    $media['filename'] ?? null,
                    $channelChatId !== '' ? $channelChatId : null,
                    $channelChatId !== '' ? 'pending' : 'none',
                    $audience,
                    $buttons !== [] ? json_encode($buttons, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) : null,
                    $repeatIntervalHours,
                    $repeatUntil !== '' ? $repeatUntil : null,
                    $now,
                ]);
                $broadcastId = (int) $pdo->lastInsertId();
                if ($media !== null) {
                    $this->mediaStorage->attach($pdo, (string) $media['filename'], $broadcastId, $adminId);
                }
                $total = self::populateDeliveries($pdo, $broadcastId, $audience, $now);
                $pdo->prepare('UPDATE broadcasts SET total_count=? WHERE id=?')->execute([$total, $broadcastId]);
                $pdo->prepare('INSERT INTO jobs (type, payload, dedupe_key, correlation_id) VALUES ("send_broadcast", ?, ?, ?)')
                    ->execute([json_encode(['broadcast_id' => $broadcastId], JSON_THROW_ON_ERROR), 'broadcast:' . $broadcastId . ':initial', CorrelationContext::ensure()]);
                return $broadcastId;
            });
        } catch (Throwable $exception) {
            if ($media !== null) {
                $this->mediaStorage->discard((string) $media['filename']);
            }
            throw $exception;
        }
    }

    public function processBatch(int $broadcastId, int $limit = 25): void
    {
        $stmt = Database::connection()->prepare('SELECT * FROM broadcasts WHERE id=?');
        $stmt->execute([$broadcastId]);
        $broadcast = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if (!$broadcast || in_array($broadcast['status'], ['sent', 'canceled'], true)) {
            return;
        }

        if ((int) ($broadcast['repeat_count'] ?? 0) > 0 && (int) ($broadcast['total_count'] ?? 0) === 0) {
            Database::transaction(static function (PDO $pdo) use ($broadcastId, $broadcast): void {
                $pdo->prepare('DELETE FROM broadcast_deliveries WHERE broadcast_id=?')->execute([$broadcastId]);
                $total = self::populateDeliveries($pdo, $broadcastId, (string) $broadcast['audience'], Database::now());
                $pdo->prepare('UPDATE broadcasts SET total_count=? WHERE id=?')->execute([$total, $broadcastId]);
            });
            $stmt->execute([$broadcastId]);
            $broadcast = $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            if (!$broadcast) {
                return;
            }
        }
        Database::connection()->prepare('UPDATE broadcasts SET status="sending", started_at=COALESCE(started_at,?) WHERE id=?')->execute([Database::now(), $broadcastId]);

        $deliveries = $this->claimDeliveries($broadcastId, max(1, min($limit, 100)));
        if ($deliveries !== []) {
            $this->injectFault('after_batch_claim', $deliveries[0]);
        }
        $text = '<b>' . self::e($broadcast['title']) . "</b>\n\n" . self::sanitizeTelegramHtml((string) $broadcast['message']);

        if ((int) ($broadcast['repeat_interval_hours'] ?? 0) === 0 && ($broadcast['channel_status'] ?? 'none') === 'pending' && trim((string) ($broadcast['channel_chat_id'] ?? '')) !== '') {
            try {
                $sent = $this->sendBroadcast((string) $broadcast['channel_chat_id'], $broadcast, $text);
                Database::connection()->prepare('UPDATE broadcasts SET channel_status="sent",channel_message_id=?,channel_error=NULL WHERE id=?')
                    ->execute([(int) ($sent['message_id'] ?? 0), $broadcastId]);
            } catch (Throwable $exception) {
                Database::connection()->prepare('UPDATE broadcasts SET channel_status="failed",channel_error=? WHERE id=?')
                    ->execute([mb_substr($exception->getMessage(), 0, 2000), $broadcastId]);
                Logger::warning('Broadcast channel delivery failed', ['broadcast_id' => $broadcastId, 'error' => $exception->getMessage()]);
            }
        }

        foreach ($deliveries as $delivery) {
            $deliveryId = (int) $delivery['id'];
            $leaseToken = (string) $delivery['lease_token'];
            if (($delivery['reclaimed_stale_lease'] ?? false) === true) {
                Logger::warning('Broadcast delivery stale lease reclaimed with unknown remote outcome', [
                    'broadcast_id' => $broadcastId,
                    'delivery_id' => $deliveryId,
                    'attempt_count' => (int) $delivery['attempt_count'],
                ]);
            }
            $this->injectFault('before_lease_check', $delivery);
            if (!$this->ownsActiveLease($deliveryId, $leaseToken)) {
                Logger::warning('Broadcast delivery skipped because worker no longer owns an active lease', [
                    'broadcast_id' => $broadcastId,
                    'delivery_id' => $deliveryId,
                ]);
                continue;
            }
            try {
                $this->injectFault('before_remote_send', $delivery);
                $sent = $this->sendBroadcast((int) $delivery['telegram_id'], $broadcast, $text);
                $this->injectFault('after_remote_success', $delivery);
                if (!$this->finalizeSent($deliveryId, $leaseToken, (int) ($sent['message_id'] ?? 0))) {
                    Logger::warning('Broadcast delivery success could not be finalized by stale lease owner', [
                        'broadcast_id' => $broadcastId,
                        'delivery_id' => $deliveryId,
                    ]);
                }
            } catch (Throwable $exception) {
                $retryable = (int) $delivery['attempt_count'] < $this->maxAttempts()
                    && self::isRetryableFailure($exception);
                if (!$this->finalizeFailure($deliveryId, $leaseToken, $exception, $retryable)) {
                    Logger::warning('Broadcast delivery failure ignored because lease ownership changed', [
                        'broadcast_id' => $broadcastId,
                        'delivery_id' => $deliveryId,
                        'type' => $exception::class,
                    ]);
                    continue;
                }
                Logger::warning('Broadcast delivery failed', [
                    'broadcast_id' => $broadcastId,
                    'delivery_id' => $deliveryId,
                    'retryable' => $retryable,
                    'type' => $exception::class,
                ]);
                usleep(150000);
            }
        }

        $counts = Database::connection()->prepare(
            'SELECT COUNT(*) total_count,
                    COALESCE(SUM(CASE WHEN delivery_state="SENT" THEN 1 ELSE 0 END),0) sent_count,
                    COALESCE(SUM(CASE WHEN delivery_state="FINAL_FAILED" THEN 1 ELSE 0 END),0) failed_count,
                    COALESCE(SUM(CASE WHEN delivery_state NOT IN ("SENT","FINAL_FAILED") THEN 1 ELSE 0 END),0) pending_count
             FROM broadcast_deliveries WHERE broadcast_id=?'
        );
        $counts->execute([$broadcastId]);
        $summary = $counts->fetch(PDO::FETCH_ASSOC);
        $counts->closeCursor();
        Database::connection()->prepare('UPDATE broadcasts SET sent_count=?, failed_count=? WHERE id=?')
            ->execute([(int) $summary['sent_count'], (int) $summary['failed_count'], $broadcastId]);
        if ((int) $summary['pending_count'] === 0) {
            if ($this->scheduleNextRepeat($broadcast)) {
                return;
            }
            Database::connection()->prepare('UPDATE broadcasts SET status="sent", finished_at=?, repeat_count=repeat_count+1 WHERE id=?')->execute([Database::now(), $broadcastId]);
            return;
        }
        Database::connection()->prepare('INSERT INTO jobs (type, payload, dedupe_key, correlation_id, available_at) VALUES ("send_broadcast", ?, ?, ?, ?)')
            ->execute([
                json_encode(['broadcast_id' => $broadcastId], JSON_THROW_ON_ERROR),
                'broadcast:' . $broadcastId . ':' . Id::token(8),
                CorrelationContext::ensure(),
                Database::after('+2 seconds'),
            ]);
    }

    /** @return list<array<string,mixed>> */
    private function claimDeliveries(int $broadcastId, int $limit): array
    {
        $leaseUntil = Database::after('+' . $this->leaseSeconds() . ' seconds');
        $now = Database::now();
        $leaseToken = Id::token(24);

        return Database::retryingTransaction(static function (PDO $pdo) use ($broadcastId, $limit, $leaseUntil, $now, $leaseToken): array {
            $candidate = $pdo->prepare(Database::forUpdate(
                'SELECT id,delivery_state FROM broadcast_deliveries
                 WHERE broadcast_id=? AND (
                    delivery_state IN ("PENDING","RETRYABLE_FAILED")
                    OR (delivery_state="PROCESSING" AND (lease_until IS NULL OR lease_until<?))
                 )
                 ORDER BY id LIMIT ' . $limit
            ));
            $candidate->execute([$broadcastId, $now]);
            $candidates = $candidate->fetchAll(PDO::FETCH_ASSOC);
            $candidate->closeCursor();
            if ($candidates === []) {
                return [];
            }

            $claimedIds = [];
            $reclaimed = [];
            $claim = $pdo->prepare(
                'UPDATE broadcast_deliveries
                 SET last_error=CASE WHEN delivery_state="PROCESSING"
                         THEN "Previous lease expired; remote outcome may be unknown" ELSE last_error END,
                     delivery_state="PROCESSING",lease_token=?,lease_until=?,
                     attempt_count=attempt_count+1,attempts=attempts+1,
                     processing_started_at=?
                 WHERE id=? AND broadcast_id=? AND (
                    delivery_state IN ("PENDING","RETRYABLE_FAILED")
                    OR (delivery_state="PROCESSING" AND (lease_until IS NULL OR lease_until<?))
                 )'
            );
            foreach ($candidates as $row) {
                $claim->execute([$leaseToken, $leaseUntil, $now, $row['id'], $broadcastId, $now]);
                if ($claim->rowCount() !== 1) {
                    continue;
                }
                $id = (int) $row['id'];
                $claimedIds[] = $id;
                $reclaimed[$id] = (string) $row['delivery_state'] === self::DELIVERY_PROCESSING;
            }
            if ($claimedIds === []) {
                return [];
            }

            $deliveries = $pdo->prepare(
                'SELECT d.*,u.telegram_id FROM broadcast_deliveries d
                 JOIN users u ON u.id=d.user_id
                 WHERE d.broadcast_id=? AND d.delivery_state="PROCESSING" AND d.lease_token=?
                 ORDER BY d.id'
            );
            $deliveries->execute([$broadcastId, $leaseToken]);
            $rows = $deliveries->fetchAll(PDO::FETCH_ASSOC);
            $deliveries->closeCursor();
            foreach ($rows as &$row) {
                $row['reclaimed_stale_lease'] = $reclaimed[(int) $row['id']] ?? false;
            }
            unset($row);
            return $rows;
        });
    }

    private function ownsActiveLease(int $deliveryId, string $leaseToken): bool
    {
        $stmt = Database::connection()->prepare(
            'SELECT COUNT(*) FROM broadcast_deliveries
             WHERE id=? AND delivery_state="PROCESSING" AND lease_token=? AND lease_until>?'
        );
        $stmt->execute([$deliveryId, $leaseToken, Database::now()]);
        $owned = (int) $stmt->fetchColumn() === 1;
        $stmt->closeCursor();
        return $owned;
    }

    private function finalizeSent(int $deliveryId, string $leaseToken, int $messageId): bool
    {
        $stmt = Database::connection()->prepare(
            'UPDATE broadcast_deliveries
             SET delivery_state="SENT",status="sent",lease_token=NULL,lease_until=NULL,
                 telegram_message_id=?,sent_at=?,last_error=NULL,error_message=NULL
             WHERE id=? AND delivery_state="PROCESSING" AND lease_token=?'
        );
        $stmt->execute([$messageId, Database::now(), $deliveryId, $leaseToken]);
        return $stmt->rowCount() === 1;
    }

    private function finalizeFailure(
        int $deliveryId,
        string $leaseToken,
        Throwable $exception,
        bool $retryable,
    ): bool {
        $state = $retryable ? self::DELIVERY_RETRYABLE_FAILED : self::DELIVERY_FINAL_FAILED;
        $legacyStatus = $retryable ? 'pending' : 'failed';
        $error = mb_substr($exception->getMessage(), 0, 2000);
        $stmt = Database::connection()->prepare(
            'UPDATE broadcast_deliveries
             SET delivery_state=?,status=?,lease_token=NULL,lease_until=NULL,last_error=?,error_message=?
             WHERE id=? AND delivery_state="PROCESSING" AND lease_token=?'
        );
        $stmt->execute([$state, $legacyStatus, $error, $error, $deliveryId, $leaseToken]);
        return $stmt->rowCount() === 1;
    }

    private function leaseSeconds(): int
    {
        // TelegramApi has a 25-second default timeout. The production floor
        // leaves enough time to finish the request and fence the local result.
        return max(30, min(900, (int) Config::get('broadcast.delivery_lease_seconds', 90)));
    }

    private function maxAttempts(): int
    {
        return max(1, min(10, (int) Config::get('broadcast.max_attempts', 4)));
    }

    private static function isRetryableFailure(Throwable $exception): bool
    {
        $message = $exception->getMessage();
        if (preg_match('/Telegram API [A-Za-z0-9_]+: HTTP (\d{3})/D', $message, $match) !== 1) {
            // Network/DNS/TLS/timeout failures have an ambiguous remote result.
            return true;
        }
        $status = (int) $match[1];
        return $status === 408 || $status === 429 || $status >= 500 || $status < 200;
    }

    /** @param array<string,mixed> $delivery */
    private function injectFault(string $point, array $delivery): void
    {
        if ($this->faultInjector !== null) {
            ($this->faultInjector)($point, $delivery);
        }
    }

    /** @return list<array<string,mixed>> */
    public function latestForUser(int $userId, int $limit = 5): array
    {
        $limit = max(1, min($limit, 5));
        $stmt = Database::connection()->prepare(
            'SELECT b.* FROM broadcasts b
             JOIN broadcast_deliveries d ON d.broadcast_id=b.id
             WHERE d.user_id=? AND b.status!="canceled"
             ORDER BY b.id DESC LIMIT ' . $limit
        );
        $stmt->execute([$userId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @param array<string,mixed> $broadcast */
    private function sendBroadcast(int|string $chatId, array $broadcast, string $text): array
    {
        $replyMarkup = $this->replyMarkup($broadcast);
        $filename = trim((string) ($broadcast['media_filename'] ?? ''));
        $mediaType = (string) ($broadcast['media_type'] ?? '');
        if ($filename !== '' && in_array($mediaType, ['photo', 'video'], true)) {
            $url = rtrim((string) Config::get('app.cabinet_url'), '/') . '/news/media/' . rawurlencode($filename);
            return $mediaType === 'photo'
                ? $this->telegram->sendPhoto($chatId, $url, $text, $replyMarkup)
                : $this->telegram->sendVideo($chatId, $url, $text, $replyMarkup);
        }
        return $this->telegram->sendMessage($chatId, $text, $replyMarkup);
    }

    /** @param list<array<string,mixed>> $buttons @return list<array<string,string>> */
    private function normalizeButtons(array $buttons): array
    {
        $normalized = [];
        foreach ($buttons as $button) {
            if (!is_array($button)) {
                continue;
            }
            $type = trim((string) ($button['type'] ?? ''));
            $text = trim((string) ($button['text'] ?? ''));
            if ($text === '') {
                continue;
            }
            if (mb_strlen($text) > 64) {
                throw new RuntimeException('Текст кнопки не должен превышать 64 символа.');
            }
            if ($type === 'url') {
                $url = trim((string) ($button['url'] ?? ''));
                $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
                if (!filter_var($url, FILTER_VALIDATE_URL) || !in_array($scheme, ['http', 'https'], true)) {
                    throw new RuntimeException('Для кнопки‑ссылки укажите полный URL с http:// или https://.');
                }
                $normalized[] = ['type' => 'url', 'text' => $text, 'url' => $url];
            } elseif ($type === 'promo') {
                $code = strtoupper(trim((string) ($button['code'] ?? '')));
                if (preg_match('/^[A-Z0-9_-]{4,32}$/', $code) !== 1) {
                    throw new RuntimeException('Выберите корректный промокод для кнопки.');
                }
                $stmt = Database::connection()->prepare(
                    'SELECT COUNT(*) FROM promo_codes WHERE code=? AND is_active=1 AND used_count<max_uses AND (expires_at IS NULL OR expires_at>?)'
                );
                $stmt->execute([$code, Database::now()]);
                if ((int) $stmt->fetchColumn() !== 1) {
                    throw new RuntimeException('Выбранный промокод выключен, истёк или полностью использован.');
                }
                $normalized[] = ['type' => 'promo', 'text' => $text, 'code' => $code];
            } elseif ($type === 'renew') {
                $normalized[] = ['type' => 'renew', 'text' => $text];
            }
            if (count($normalized) > 10) {
                throw new RuntimeException('К одной новости можно добавить не более 10 кнопок.');
            }
        }
        return $normalized;
    }

    private function repeatIntervalHours(int $repeatEvery, string $repeatUnit): int
    {
        if ($repeatEvery <= 0) {
            return 0;
        }
        if ($repeatEvery > 365) {
            throw new RuntimeException('Интервал повтора слишком большой.');
        }
        $multiplier = match ($repeatUnit) {
            'hours' => 1,
            'days' => 24,
            'weeks' => 168,
            default => throw new RuntimeException('Неизвестная единица интерва повтора.'),
        };
        return min(17520, $repeatEvery * $multiplier);
    }

    /** @param array<string,mixed> $broadcast */
    private function replyMarkup(array $broadcast): ?array
    {
        $decoded = json_decode((string) ($broadcast['buttons_json'] ?? ''), true);
        if (!is_array($decoded) || $decoded === []) {
            return null;
        }
        $keyboard = [];
        foreach ($decoded as $button) {
            if (!is_array($button) || trim((string) ($button['text'] ?? '')) === '') {
                continue;
            }
            $item = ['text' => (string) $button['text']];
            if (($button['type'] ?? '') === 'url') {
                $item['url'] = (string) ($button['url'] ?? '');
            } elseif (($button['type'] ?? '') === 'promo') {
                $item['callback_data'] = 'promo:code:' . (string) ($button['code'] ?? '');
            } elseif (($button['type'] ?? '') === 'renew') {
                $item['callback_data'] = 'renew:list';
            } else {
                continue;
            }
            $keyboard[] = [$item];
        }
        return $keyboard !== [] ? ['inline_keyboard' => $keyboard] : null;
    }

    /** @param array<string,mixed> $broadcast */
    private function scheduleNextRepeat(array $broadcast): bool
    {
        $intervalHours = (int) ($broadcast['repeat_interval_hours'] ?? 0);
        $untilTimestamp = strtotime((string) ($broadcast['repeat_until'] ?? ''));
        if ($intervalHours <= 0 || $untilTimestamp === false) {
            return false;
        }
        $nextTimestamp = time() + ($intervalHours * 3600);
        if ($nextTimestamp > $untilTimestamp) {
            return false;
        }
        $next = date('Y-m-d H:i:s', $nextTimestamp);
        Database::transaction(static function (PDO $pdo) use ($broadcast, $next): void {
            $broadcastId = (int) $broadcast['id'];
            $pdo->prepare(
                'UPDATE broadcasts SET status="queued",total_count=0,sent_count=0,failed_count=0,scheduled_at=?,started_at=NULL,finished_at=?,repeat_count=repeat_count+1,channel_chat_id=NULL,channel_status="none",channel_message_id=NULL,channel_error=NULL WHERE id=?'
            )->execute([$next, Database::now(), $broadcastId]);
            $pdo->prepare('INSERT INTO jobs (type,payload,dedupe_key,correlation_id,available_at) VALUES ("send_broadcast",?,?,?,?)')
                ->execute([
                    json_encode(['broadcast_id' => $broadcastId], JSON_THROW_ON_ERROR),
                    'broadcast:' . $broadcastId . ':repeat:' . Id::token(8),
                    CorrelationContext::ensure(),
                    $next,
                ]);
        });
        return true;
    }

    private static function populateDeliveries(PDO $pdo, int $broadcastId, string $audience, string $now): int
    {
        $audienceWhere = match ($audience) {
            'active' => 'AND EXISTS (SELECT 1 FROM subscriptions s WHERE s.user_id=u.id AND s.status="active" AND s.expires_at>?)',
            'expired' => 'AND NOT EXISTS (SELECT 1 FROM subscriptions s WHERE s.user_id=u.id AND s.status="active" AND s.expires_at>?)',
            default => '',
        };
        $delivery = $pdo->prepare(
            'INSERT INTO broadcast_deliveries (broadcast_id,user_id)
             SELECT ?,u.id FROM users u WHERE u.is_blocked=0 ' . $audienceWhere
        );
        $delivery->execute($audience === 'all' ? [$broadcastId] : [$broadcastId, $now]);
        $count = $pdo->prepare('SELECT COUNT(*) FROM broadcast_deliveries WHERE broadcast_id=?');
        $count->execute([$broadcastId]);
        return (int) $count->fetchColumn();
    }

    private static function sanitizeTelegramHtml(string $text): string
    {
        // Telegram сохраняет обычные переводы строк, а HTML-тег <br> его
        // Bot API не поддерживает и отклоняет всё сообщение с HTTP 400.
        return self::e($text);
    }

    private static function e(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
