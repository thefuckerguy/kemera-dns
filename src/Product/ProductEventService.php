<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Product;

use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use PDO;
use PDOException;
use Throwable;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Core\Id;
use Vpn\Cabinet\Core\Logger;

final class ProductEventService
{
    private const SUBJECTS = [
        'user' => '/^[1-9][0-9]{0,19}$/',
        'order' => '/^[1-9][0-9]{0,19}$/',
        'subscription' => '/^[1-9][0-9]{0,19}$/',
        'subscription_client' => '/^[1-9][0-9]{0,19}:[a-z0-9_-]{2,32}$/',
    ];

    /** @var array<string,string> */
    private const CONTEXT_FIELDS = [
        'plan_id' => 'integer',
        'provider' => 'string',
        'client' => 'string',
        'signal' => 'string',
        'payment_mode' => 'string',
    ];

    /** @var array<string,list<string>> */
    private const CONTEXT_VALUES = [
        'provider' => ['cryptopay', 'yookassa'],
        'client' => ['karing', 'hiddify', 'v2rayng', 'incy'],
        'signal' => ['online', 'last_seen', 'traffic', 'address_seen', 'server_activity'],
        'payment_mode' => ['gateway', 'free', 'referral_balance'],
    ];

    private readonly ?Closure $afterRecord;

    public function __construct(?callable $afterRecord = null)
    {
        $this->afterRecord = $afterRecord !== null ? Closure::fromCallable($afterRecord) : null;
    }

    /**
     * Returns true only when this call inserted the event. A duplicate with the
     * same deterministic key is a successful no-op and returns false.
     *
     * @param array<string,mixed> $context
     */
    public function record(
        string $event,
        int $userId,
        string $subjectType,
        string|int $subjectId,
        string $origin,
        array $context = [],
        ?string $occurredAt = null,
    ): bool {
        if (!ProductEventTaxonomy::isKnown($event)) {
            throw new InvalidArgumentException('Unknown product event.');
        }
        if ($userId < 1) {
            throw new InvalidArgumentException('Invalid product event user.');
        }
        $subjectId = trim((string) $subjectId);
        if (!isset(self::SUBJECTS[$subjectType]) || preg_match(self::SUBJECTS[$subjectType], $subjectId) !== 1) {
            throw new InvalidArgumentException('Unsafe product event subject.');
        }
        $origin = strtolower(trim($origin));
        if (preg_match('/^[a-z][a-z0-9_-]{1,31}$/', $origin) !== 1) {
            throw new InvalidArgumentException('Invalid product event origin.');
        }
        $safeContext = $this->safeContext($context);
        $occurredAt = $this->normalizeOccurredAt($occurredAt);
        $idempotencyKey = self::idempotencyKey($event, $userId, $subjectType, $subjectId);
        $encodedContext = $safeContext === []
            ? null
            : json_encode($safeContext, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        try {
            Database::connection()->prepare(
                'INSERT INTO product_events
                 (id,taxonomy_version,event_name,idempotency_key,user_id,subject_type,subject_id,origin,context_json,occurred_at,created_at)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?)'
            )->execute([
                Id::uuid(),
                ProductEventTaxonomy::VERSION,
                $event,
                $idempotencyKey,
                $userId,
                $subjectType,
                $subjectId,
                $origin,
                $encodedContext,
                $occurredAt,
                Database::now(),
            ]);
        } catch (PDOException $exception) {
            $existing = $this->byKey($idempotencyKey);
            if ($existing === null) {
                throw $exception;
            }
            if (
                (string) $existing['event_name'] !== $event
                || (int) $existing['user_id'] !== $userId
                || (string) $existing['subject_type'] !== $subjectType
                || (string) $existing['subject_id'] !== $subjectId
            ) {
                throw new PDOException('Product event idempotency collision.', 0, $exception);
            }
            return false;
        }

        if ($this->afterRecord !== null) {
            ($this->afterRecord)($event, $idempotencyKey);
        }
        return true;
    }

    /** @param array<string,mixed> $context */
    public function recordSafely(
        string $event,
        int $userId,
        string $subjectType,
        string|int $subjectId,
        string $origin,
        array $context = [],
        ?string $occurredAt = null,
    ): bool {
        try {
            return $this->record($event, $userId, $subjectType, $subjectId, $origin, $context, $occurredAt);
        } catch (Throwable $exception) {
            Logger::warning('Product event recording failed', [
                'event' => $event,
                'subject_type' => $subjectType,
                'type' => $exception::class,
            ]);
            return false;
        }
    }

    /** @param array<string,mixed> $context */
    public function recordForOrder(
        string $event,
        int $orderId,
        string $origin = 'checkout',
        array $context = [],
        ?string $occurredAt = null,
    ): bool {
        $stmt = Database::connection()->prepare('SELECT user_id,plan_id,provider FROM orders WHERE id=?');
        $stmt->execute([$orderId]);
        $order = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$order) {
            throw new InvalidArgumentException('Product event order not found.');
        }
        $context += ['plan_id' => (int) $order['plan_id'], 'provider' => (string) $order['provider']];
        return $this->record($event, (int) $order['user_id'], 'order', $orderId, $origin, $context, $occurredAt);
    }

    /** @param array<string,mixed> $context */
    public function recordForOrderSafely(
        string $event,
        int $orderId,
        string $origin = 'checkout',
        array $context = [],
        ?string $occurredAt = null,
    ): bool {
        try {
            return $this->recordForOrder($event, $orderId, $origin, $context, $occurredAt);
        } catch (Throwable $exception) {
            Logger::warning('Order product event recording failed', [
                'event' => $event,
                'order_id' => $orderId,
                'type' => $exception::class,
            ]);
            return false;
        }
    }

    /** @param array<string,mixed> $context */
    public function recordForSubscription(
        string $event,
        int $subscriptionId,
        string $origin = 'system',
        array $context = [],
        ?string $occurredAt = null,
    ): bool {
        $stmt = Database::connection()->prepare('SELECT user_id,plan_id FROM subscriptions WHERE id=?');
        $stmt->execute([$subscriptionId]);
        $subscription = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$subscription) {
            throw new InvalidArgumentException('Product event subscription not found.');
        }
        $context += ['plan_id' => (int) $subscription['plan_id']];
        return $this->record(
            $event,
            (int) $subscription['user_id'],
            'subscription',
            $subscriptionId,
            $origin,
            $context,
            $occurredAt,
        );
    }

    /** @param array<string,mixed> $context */
    public function recordForSubscriptionSafely(
        string $event,
        int $subscriptionId,
        string $origin = 'system',
        array $context = [],
        ?string $occurredAt = null,
    ): bool {
        try {
            return $this->recordForSubscription($event, $subscriptionId, $origin, $context, $occurredAt);
        } catch (Throwable $exception) {
            Logger::warning('Subscription product event recording failed', [
                'event' => $event,
                'subscription_id' => $subscriptionId,
                'type' => $exception::class,
            ]);
            return false;
        }
    }

    public function hasForSubscription(string $event, int $subscriptionId): bool
    {
        $stmt = Database::connection()->prepare(
            'SELECT 1 FROM product_events WHERE event_name=? AND subject_type="subscription" AND subject_id=? LIMIT 1'
        );
        $stmt->execute([$event, (string) $subscriptionId]);
        return (bool) $stmt->fetchColumn();
    }

    public static function idempotencyKey(string $event, int $userId, string $subjectType, string|int $subjectId): string
    {
        return hash(
            'sha256',
            'product-event:' . ProductEventTaxonomy::VERSION . '|' . $event . '|user:' . $userId . '|' . $subjectType . ':' . (string) $subjectId,
        );
    }

    /** @return array<string,mixed>|null */
    private function byKey(string $key): ?array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM product_events WHERE idempotency_key=?');
        $stmt->execute([$key]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** @param array<string,mixed> $context @return array<string,int|string> */
    private function safeContext(array $context): array
    {
        $safe = [];
        foreach ($context as $key => $value) {
            $key = (string) $key;
            if (preg_match('/token|credential|secret|password|payload|url|link|hwid|fingerprint|(?:^|_)ip(?:_|$)/i', $key)) {
                throw new InvalidArgumentException('Sensitive product event context is forbidden.');
            }
            $type = self::CONTEXT_FIELDS[$key] ?? null;
            if ($type === null) {
                throw new InvalidArgumentException('Product event context field is not allowlisted.');
            }
            if ($type === 'integer') {
                if (!is_int($value) && !(is_string($value) && preg_match('/^[0-9]+$/', $value) === 1)) {
                    throw new InvalidArgumentException('Invalid product event integer context.');
                }
                $safe[$key] = max(0, (int) $value);
                continue;
            }
            if (!is_scalar($value)) {
                throw new InvalidArgumentException('Invalid product event string context.');
            }
            $string = strtolower(trim((string) $value));
            if (!in_array($string, self::CONTEXT_VALUES[$key] ?? [], true)) {
                throw new InvalidArgumentException('Product event context value is not allowlisted.');
            }
            $safe[$key] = $string;
        }
        ksort($safe);
        return $safe;
    }

    private function normalizeOccurredAt(?string $occurredAt): string
    {
        if ($occurredAt === null || trim($occurredAt) === '') {
            return Database::now();
        }
        $timestamp = strtotime($occurredAt);
        if ($timestamp === false || $timestamp < strtotime('2000-01-01 00:00:00') || $timestamp > time() + 300) {
            throw new InvalidArgumentException('Invalid product event timestamp.');
        }
        return (new DateTimeImmutable('@' . $timestamp))->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');
    }
}
