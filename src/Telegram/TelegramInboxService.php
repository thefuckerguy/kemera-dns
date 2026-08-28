<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Telegram;

use Closure;
use PDO;
use RuntimeException;
use Throwable;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Core\Id;

final class TelegramInboxService
{
    public const RECEIVED = 'received';
    public const PROCESSING = 'processing';
    public const PROCESSED = 'processed';
    public const FAILED = 'failed';
    public const DENIED = 'denied';
    public const DUPLICATE = 'duplicate';

    private readonly Closure $clock;
    private readonly Closure $tokenFactory;

    public function __construct(?callable $clock = null, ?callable $tokenFactory = null)
    {
        $this->clock = $clock !== null ? Closure::fromCallable($clock) : static fn (): int => time();
        $this->tokenFactory = $tokenFactory !== null ? Closure::fromCallable($tokenFactory) : static fn (): string => Id::uuid();
    }

    /**
     * @param array<string,mixed> $context
     * @return array{status:string,lease:?array<string,mixed>,reason:string,quota_checked:bool,context:array<string,mixed>}
     */
    public function receiveAndClaim(array $context): array
    {
        $now = $this->now();
        $leaseUntil = date('Y-m-d H:i:s', ($this->clock)() + $this->leaseSeconds());
        $leaseToken = (string) ($this->tokenFactory)();
        if ($leaseToken === '' || strlen($leaseToken) > 96) {
            throw new RuntimeException('Некорректный Telegram inbox lease token.');
        }

        return Database::transaction(function (PDO $pdo) use ($context, $now, $leaseUntil, $leaseToken): array {
            $insert = Database::isSqlite()
                ? 'INSERT INTO telegram_inbox
                   (update_id,received_at,processing_state,actor_type,actor_id,action_type,target_type,target_id,action_key,updated_at)
                   VALUES (?,?,?,?,?,?,?,?,?,?) ON CONFLICT(update_id) DO NOTHING'
                : 'INSERT IGNORE INTO telegram_inbox
                   (update_id,received_at,processing_state,actor_type,actor_id,action_type,target_type,target_id,action_key,updated_at)
                   VALUES (?,?,?,?,?,?,?,?,?,?)';
            $pdo->prepare($insert)->execute([
                $context['update_id'],
                $now,
                self::RECEIVED,
                $context['actor_type'],
                $context['actor_id'],
                $context['action_type'],
                $context['target_type'],
                $context['target_id'],
                $context['action_key'],
                $now,
            ]);

            $selectInbox = $pdo->prepare(Database::forUpdate('SELECT * FROM telegram_inbox WHERE update_id=?'));
            $selectInbox->execute([$context['update_id']]);
            $inbox = $selectInbox->fetch(PDO::FETCH_ASSOC);
            if (!$inbox) {
                throw new RuntimeException('Telegram inbox row не найден после получения.');
            }
            $storedContext = $this->storedContext($inbox);
            if (in_array((string) $inbox['processing_state'], [self::PROCESSED, self::DENIED, self::DUPLICATE], true)) {
                return ['status' => self::DUPLICATE, 'lease' => null, 'reason' => 'duplicate_update', 'quota_checked' => true, 'context' => $storedContext];
            }
            if ($this->hasActiveLease($inbox, $now)) {
                throw new TelegramUpdateBusy('Telegram update уже обрабатывается.');
            }

            $action = null;
            if (is_string($storedContext['action_key']) && $storedContext['action_key'] !== '') {
                $insertAction = Database::isSqlite()
                    ? 'INSERT INTO telegram_callback_actions
                       (action_key,first_update_id,processing_state,updated_at)
                       VALUES (?,?,?,?) ON CONFLICT(action_key) DO NOTHING'
                    : 'INSERT IGNORE INTO telegram_callback_actions
                       (action_key,first_update_id,processing_state,updated_at)
                       VALUES (?,?,?,?)';
                $pdo->prepare($insertAction)->execute([$storedContext['action_key'], $storedContext['update_id'], self::RECEIVED, $now]);
                $selectAction = $pdo->prepare(Database::forUpdate('SELECT * FROM telegram_callback_actions WHERE action_key=?'));
                $selectAction->execute([$storedContext['action_key']]);
                $action = $selectAction->fetch(PDO::FETCH_ASSOC);
                if (!$action) {
                    throw new RuntimeException('Telegram callback action не найден после получения.');
                }
                if (in_array((string) $action['processing_state'], [self::PROCESSED, self::DENIED], true)) {
                    $this->markDuplicate($pdo, (int) $context['update_id'], $now, 'duplicate_callback');
                    return ['status' => self::DUPLICATE, 'lease' => null, 'reason' => 'duplicate_callback', 'quota_checked' => true, 'context' => $storedContext];
                }
                if ($this->hasActiveLease($action, $now)) {
                    throw new TelegramUpdateBusy('Telegram callback action уже обрабатывается.');
                }
            }

            $claimInbox = $pdo->prepare(
                'UPDATE telegram_inbox
                 SET processing_state=?,attempts=attempts+1,lease_token=?,lease_until=?,last_error_code=NULL,
                     quota_checked_at=COALESCE(quota_checked_at,?),updated_at=?
                 WHERE update_id=? AND processing_state NOT IN (?,?,?) AND (lease_until IS NULL OR lease_until<=?)'
            );
            $inheritedQuota = $action !== null && !empty($action['quota_checked_at']) ? (string) $action['quota_checked_at'] : null;
            $claimInbox->execute([
                self::PROCESSING,
                $leaseToken,
                $leaseUntil,
                $inheritedQuota,
                $now,
                $context['update_id'],
                self::PROCESSED,
                self::DENIED,
                self::DUPLICATE,
                $now,
            ]);
            if ($claimInbox->rowCount() !== 1) {
                throw new TelegramUpdateBusy('Telegram inbox lease не был получен.');
            }

            if ($action !== null) {
                $claimAction = $pdo->prepare(
                    'UPDATE telegram_callback_actions
                     SET processing_state=?,attempts=attempts+1,lease_token=?,lease_until=?,last_error_code=NULL,updated_at=?
                     WHERE action_key=? AND processing_state NOT IN (?,?) AND (lease_until IS NULL OR lease_until<=?)'
                );
                $claimAction->execute([
                    self::PROCESSING,
                    $leaseToken,
                    $leaseUntil,
                    $now,
                    $storedContext['action_key'],
                    self::PROCESSED,
                    self::DENIED,
                    $now,
                ]);
                if ($claimAction->rowCount() !== 1) {
                    throw new TelegramUpdateBusy('Telegram callback action lease не был получен.');
                }
            }

            $selectInbox->execute([$context['update_id']]);
            $lease = $selectInbox->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Telegram inbox lease потерян.');
            return [
                'status' => self::PROCESSING,
                'lease' => $lease,
                'reason' => 'claimed',
                'quota_checked' => !empty($lease['quota_checked_at']),
                'context' => $storedContext,
            ];
        });
    }

    /** @param array<string,mixed> $lease */
    public function markQuotaChecked(array $lease): void
    {
        Database::transaction(fn (PDO $pdo): mixed => $this->markQuotaCheckedInTransaction($pdo, $lease));
    }

    /** @param array<string,mixed> $lease */
    public function markQuotaCheckedInTransaction(PDO $pdo, array $lease): void
    {
        $now = $this->now();
        $stmt = $pdo->prepare(
            'UPDATE telegram_inbox SET quota_checked_at=COALESCE(quota_checked_at,?),updated_at=?
             WHERE update_id=? AND lease_token=? AND processing_state=?'
        );
        $stmt->execute([$now, $now, $lease['update_id'], $lease['lease_token'], self::PROCESSING]);
        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException('Telegram inbox quota transition потерян.');
        }
        if (!empty($lease['action_key'])) {
            $action = $pdo->prepare(
                'UPDATE telegram_callback_actions SET quota_checked_at=COALESCE(quota_checked_at,?),updated_at=?
                 WHERE action_key=? AND lease_token=? AND processing_state=?'
            );
            $action->execute([$now, $now, $lease['action_key'], $lease['lease_token'], self::PROCESSING]);
            if ($action->rowCount() !== 1) {
                throw new RuntimeException('Telegram callback quota transition потерян.');
            }
        }
    }

    /** @param array<string,mixed> $lease */
    public function complete(array $lease): void
    {
        $this->terminal($lease, self::PROCESSED, null);
    }

    /** @param array<string,mixed> $lease */
    public function deny(array $lease, string $reason): void
    {
        $this->terminal($lease, self::DENIED, self::errorCode($reason));
    }

    /** @param array<string,mixed> $lease */
    public function denyInTransaction(PDO $pdo, array $lease, string $reason): void
    {
        $this->terminalInTransaction($pdo, $lease, self::DENIED, self::errorCode($reason), $this->now());
    }

    /** @param array<string,mixed> $lease */
    public function retryable(array $lease, Throwable $exception): void
    {
        $now = $this->now();
        $errorCode = self::errorCode($exception::class);
        Database::transaction(function (PDO $pdo) use ($lease, $now, $errorCode): void {
            $stmt = $pdo->prepare(
                'UPDATE telegram_inbox
                 SET processing_state=?,lease_token=NULL,lease_until=NULL,last_error_code=?,updated_at=?
                 WHERE update_id=? AND lease_token=? AND processing_state=?'
            );
            $stmt->execute([self::FAILED, $errorCode, $now, $lease['update_id'], $lease['lease_token'], self::PROCESSING]);
            if (!empty($lease['action_key'])) {
                $action = $pdo->prepare(
                    'UPDATE telegram_callback_actions
                     SET processing_state=?,lease_token=NULL,lease_until=NULL,last_error_code=?,updated_at=?
                     WHERE action_key=? AND lease_token=? AND processing_state=?'
                );
                $action->execute([self::FAILED, $errorCode, $now, $lease['action_key'], $lease['lease_token'], self::PROCESSING]);
            }
        });
    }

    /** @return array{inbox:int,callbacks:int} */
    public function pruneTerminal(): array
    {
        $days = max(1, min(365, (int) Config::get('telegram.inbox_retention_days', 30)));
        $cutoff = date('Y-m-d H:i:s', ($this->clock)() - ($days * 86400));
        return Database::transaction(static function (PDO $pdo) use ($cutoff): array {
            $inbox = $pdo->prepare(
                'DELETE FROM telegram_inbox WHERE processing_state IN (?,?,?) AND processed_at<?'
            );
            $inbox->execute([self::PROCESSED, self::DENIED, self::DUPLICATE, $cutoff]);
            $callbacks = $pdo->prepare(
                'DELETE FROM telegram_callback_actions WHERE processing_state IN (?,?) AND completed_at<?'
            );
            $callbacks->execute([self::PROCESSED, self::DENIED, $cutoff]);
            return ['inbox' => $inbox->rowCount(), 'callbacks' => $callbacks->rowCount()];
        });
    }

    /** @param array<string,mixed> $lease */
    private function terminal(array $lease, string $state, ?string $errorCode): void
    {
        $now = $this->now();
        Database::transaction(fn (PDO $pdo): mixed => $this->terminalInTransaction($pdo, $lease, $state, $errorCode, $now));
    }

    /** @param array<string,mixed> $lease */
    private function terminalInTransaction(PDO $pdo, array $lease, string $state, ?string $errorCode, string $now): void
    {
        $stmt = $pdo->prepare(
            'UPDATE telegram_inbox
             SET processing_state=?,lease_token=NULL,lease_until=NULL,last_error_code=?,processed_at=?,updated_at=?
             WHERE update_id=? AND lease_token=? AND processing_state=?'
        );
        $stmt->execute([$state, $errorCode, $now, $now, $lease['update_id'], $lease['lease_token'], self::PROCESSING]);
        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException('Telegram inbox terminal transition потерян.');
        }
        if (!empty($lease['action_key'])) {
            $action = $pdo->prepare(
                'UPDATE telegram_callback_actions
                 SET processing_state=?,lease_token=NULL,lease_until=NULL,last_error_code=?,completed_at=?,updated_at=?
                 WHERE action_key=? AND lease_token=? AND processing_state=?'
            );
            $action->execute([$state, $errorCode, $now, $now, $lease['action_key'], $lease['lease_token'], self::PROCESSING]);
            if ($action->rowCount() !== 1) {
                throw new RuntimeException('Telegram callback terminal transition потерян.');
            }
        }
    }

    private function markDuplicate(PDO $pdo, int $updateId, string $now, string $reason): void
    {
        $pdo->prepare(
            'UPDATE telegram_inbox
             SET processing_state=?,last_error_code=?,processed_at=?,updated_at=? WHERE update_id=?'
        )->execute([self::DUPLICATE, self::errorCode($reason), $now, $now, $updateId]);
    }

    /** @param array<string,mixed> $row */
    private function hasActiveLease(array $row, string $now): bool
    {
        return !empty($row['lease_token']) && (string) ($row['lease_until'] ?? '') > $now;
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function storedContext(array $row): array
    {
        return [
            'update_id' => (int) $row['update_id'],
            'actor_type' => (string) $row['actor_type'],
            'actor_id' => (string) $row['actor_id'],
            'action_type' => (string) $row['action_type'],
            'target_type' => (string) $row['target_type'],
            'target_id' => (string) $row['target_id'],
            'action_key' => !empty($row['action_key']) ? (string) $row['action_key'] : null,
            'is_callback' => !empty($row['action_key']),
        ];
    }

    private function leaseSeconds(): int
    {
        return max(10, min(900, (int) Config::get('telegram.update_lease_seconds', 60)));
    }

    private function now(): string
    {
        return date('Y-m-d H:i:s', (int) ($this->clock)());
    }

    private static function errorCode(string $value): string
    {
        $short = str_contains($value, '\\') ? substr($value, (int) strrpos($value, '\\') + 1) : $value;
        $safe = preg_replace('/[^A-Za-z0-9_.:-]/', '_', $short) ?: 'processing_error';
        return mb_substr($safe, 0, 120);
    }
}
