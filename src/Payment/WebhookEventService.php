<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Payment;

use Closure;
use PDO;
use RuntimeException;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Core\Id;
use Vpn\Cabinet\Operations\CorrelationContext;

final class WebhookEventService
{
    public const RECEIVED = 'RECEIVED';
    public const VERIFIED = 'VERIFIED';
    public const PROCESSING = 'PROCESSING';
    public const RETRYABLE = 'RETRYABLE';
    public const FINALIZED = 'FINALIZED';
    public const FAILED = 'FAILED';

    private readonly Closure $clock;
    private readonly Closure $tokenFactory;

    public function __construct(?callable $clock = null, ?callable $tokenFactory = null)
    {
        $this->clock = $clock !== null ? Closure::fromCallable($clock) : static fn (): int => time();
        $this->tokenFactory = $tokenFactory !== null ? Closure::fromCallable($tokenFactory) : static fn (): string => Id::uuid();
    }

    /**
     * Persists receipt and conditionally acquires its processing lease.
     *
     * VERIFIED/PROCESSING rows retain their verified provider payload so a
     * stale worker can resume without spending another provider call. A
     * RETRYABLE row starts a fresh verification attempt.
     *
     * @return array<string,mixed>|null
     */
    public function receiveAndClaim(
        string $provider,
        string $eventKey,
        array $payload,
        ?string $providerState = null,
        ?string $providerRevision = null,
    ): ?array {
        $provider = strtolower(trim($provider));
        $eventKey = trim($eventKey);
        if (preg_match('/^[a-z0-9_-]{2,32}$/', $provider) !== 1 || $eventKey === '' || strlen($eventKey) > 190) {
            throw new RuntimeException('Некорректный идентификатор webhook event.');
        }

        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $now = $this->now();
        $leaseUntil = date('Y-m-d H:i:s', ($this->clock)() + $this->leaseSeconds());
        $leaseToken = (string) ($this->tokenFactory)();
        if ($leaseToken === '' || strlen($leaseToken) > 96) {
            throw new RuntimeException('Некорректный lease token webhook event.');
        }

        return Database::transaction(function (PDO $pdo) use (
            $provider,
            $eventKey,
            $encoded,
            $providerState,
            $providerRevision,
            $now,
            $leaseUntil,
            $leaseToken,
        ): ?array {
            $insert = Database::isSqlite()
                ? 'INSERT INTO webhook_events
                   (provider,event_key,payload,correlation_id,state,provider_state,provider_revision,received_at,updated_at)
                   VALUES (?,?,?,? ,"RECEIVED",?,?,?,?)
                   ON CONFLICT(provider,event_key) DO NOTHING'
                : 'INSERT IGNORE INTO webhook_events
                   (provider,event_key,payload,correlation_id,state,provider_state,provider_revision,received_at,updated_at)
                   VALUES (?,?,?,? ,"RECEIVED",?,?,?,?)';
            $pdo->prepare($insert)->execute([
                $provider,
                $eventKey,
                $encoded,
                CorrelationContext::ensure(),
                self::bounded($providerState, 64),
                self::bounded($providerRevision, 190),
                $now,
                $now,
            ]);

            $select = $pdo->prepare(Database::forUpdate('SELECT * FROM webhook_events WHERE provider=? AND event_key=?'));
            $select->execute([$provider, $eventKey]);
            $event = $select->fetch(PDO::FETCH_ASSOC);
            if (!$event) {
                throw new RuntimeException('Webhook event не найден после получения.');
            }
            if (in_array((string) $event['state'], [self::FINALIZED, self::FAILED], true)) {
                return null;
            }
            if (!empty($event['lease_token']) && (string) ($event['lease_until'] ?? '') > $now) {
                throw new WebhookLeaseBusy('Webhook event уже обрабатывается; требуется повтор после lease expiry.');
            }

            $resumeVerified = in_array((string) $event['state'], [self::VERIFIED, self::PROCESSING], true)
                && trim((string) ($event['provider_payload'] ?? '')) !== '';
            if ($resumeVerified) {
                $claim = $pdo->prepare(
                    'UPDATE webhook_events
                     SET payload=?,correlation_id=COALESCE(correlation_id,?),lease_token=?,lease_until=?,attempts=attempts+1,last_error=NULL,updated_at=?
                     WHERE id=? AND state NOT IN ("FINALIZED","FAILED") AND (lease_until IS NULL OR lease_until<=?)'
                );
                $claim->execute([$encoded, CorrelationContext::ensure(), $leaseToken, $leaseUntil, $now, $event['id'], $now]);
            } else {
                $claim = $pdo->prepare(
                    'UPDATE webhook_events
                     SET state="RECEIVED",payload=?,correlation_id=COALESCE(correlation_id,?),provider_state=?,provider_revision=?,provider_payload=NULL,
                         lease_token=?,lease_until=?,attempts=attempts+1,last_error=NULL,received_at=COALESCE(received_at,?),updated_at=?
                     WHERE id=? AND state NOT IN ("FINALIZED","FAILED") AND (lease_until IS NULL OR lease_until<=?)'
                );
                $claim->execute([
                    $encoded,
                    CorrelationContext::ensure(),
                    self::bounded($providerState, 64),
                    self::bounded($providerRevision, 190),
                    $leaseToken,
                    $leaseUntil,
                    $now,
                    $now,
                    $event['id'],
                    $now,
                ]);
            }
            if ($claim->rowCount() !== 1) {
                throw new WebhookLeaseBusy('Webhook event lease не был получен.');
            }
            $select->execute([$provider, $eventKey]);
            return $select->fetch(PDO::FETCH_ASSOC) ?: null;
        });
    }

    public function markVerified(array $lease, array $providerPayload, string $providerState, string $providerRevision): void
    {
        $this->transition(
            $lease,
            'UPDATE webhook_events
             SET state="VERIFIED",provider_payload=?,provider_state=?,provider_revision=?,updated_at=?
             WHERE id=? AND lease_token=? AND state="RECEIVED"',
            [
                json_encode($providerPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                self::bounded($providerState, 64),
                self::bounded($providerRevision, 190),
                $this->now(),
            ],
            'RECEIVED → VERIFIED',
        );
    }

    public function markProcessing(array $lease): void
    {
        $this->transition(
            $lease,
            'UPDATE webhook_events SET state="PROCESSING",updated_at=? WHERE id=? AND lease_token=? AND state="VERIFIED"',
            [$this->now()],
            'VERIFIED → PROCESSING',
        );
    }

    public function finalize(array $lease): void
    {
        $now = $this->now();
        $this->transition(
            $lease,
            'UPDATE webhook_events
             SET state="FINALIZED",lease_token=NULL,lease_until=NULL,last_error=NULL,processed_at=?,finalized_at=?,updated_at=?
             WHERE id=? AND lease_token=? AND state="PROCESSING"',
            [$now, $now, $now],
            'PROCESSING → FINALIZED',
        );
    }

    public function retryable(array $lease, string $error): void
    {
        $stmt = Database::connection()->prepare(
            'UPDATE webhook_events
             SET state="RETRYABLE",lease_token=NULL,lease_until=NULL,last_error=?,updated_at=?
             WHERE id=? AND lease_token=? AND state NOT IN ("FINALIZED","FAILED")'
        );
        $stmt->execute([self::bounded($error, 2000), $this->now(), $lease['id'], $lease['lease_token']]);
    }

    public function fail(array $lease, string $error): void
    {
        $now = $this->now();
        $stmt = Database::connection()->prepare(
            'UPDATE webhook_events
             SET state="FAILED",lease_token=NULL,lease_until=NULL,last_error=?,finalized_at=?,updated_at=?
             WHERE id=? AND lease_token=? AND state NOT IN ("FINALIZED","FAILED")'
        );
        $stmt->execute([self::bounded($error, 2000), $now, $now, $lease['id'], $lease['lease_token']]);
    }

    /** @return array<string,mixed>|null */
    public function find(string $provider, string $eventKey): ?array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM webhook_events WHERE provider=? AND event_key=?');
        $stmt->execute([$provider, $eventKey]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function transition(array $lease, string $sql, array $values, string $name): void
    {
        $stmt = Database::connection()->prepare($sql);
        $stmt->execute([...$values, $lease['id'], $lease['lease_token']]);
        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException('Недопустимый или потерянный переход webhook: ' . $name . '.');
        }
    }

    private function leaseSeconds(): int
    {
        return max(10, min(900, (int) Config::get('webhooks.lease_seconds', 60)));
    }

    private function now(): string
    {
        return date('Y-m-d H:i:s', (int) ($this->clock)());
    }

    private static function bounded(?string $value, int $length): ?string
    {
        if ($value === null) {
            return null;
        }
        return mb_substr(trim($value), 0, $length);
    }
}
