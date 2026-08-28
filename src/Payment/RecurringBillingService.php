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
use Vpn\Cabinet\Operations\CorrelationContext;

final class RecurringBillingService
{
    public const PROVIDER = 'yookassa';

    public const MANDATE_PENDING = 'PENDING';
    public const MANDATE_ACTIVE = 'ACTIVE';
    public const MANDATE_REVOKED = 'REVOKED';
    public const MANDATE_FAILED = 'FAILED';

    public const SCHEDULED = 'SCHEDULED';
    public const PROCESSING = 'PROCESSING';
    public const SUCCEEDED = 'SUCCEEDED';
    public const RETRYABLE_FAILED = 'RETRYABLE_FAILED';
    public const RETRY = 'RETRY';
    public const FINAL_FAILED = 'FINAL_FAILED';

    public const FINANCIAL_PENDING = 'PENDING';
    public const FINANCIAL_SETTLED = 'SETTLED';
    public const FINANCIAL_REFUNDED = 'REFUNDED';
    public const FINANCIAL_CHARGEBACK = 'CHARGEBACK';

    private readonly Closure $clock;
    private readonly ?Closure $faultInjector;

    public function __construct(
        private readonly YooKassaGateway $provider = new YooKassaGateway(),
        private readonly EconomicActionService $economicActions = new EconomicActionService(),
        private readonly WebhookEventService $webhookEvents = new WebhookEventService(),
        private readonly RecurringNotificationOutbox $notifications = new RecurringNotificationOutbox(),
        private readonly PlanPeriodService $planPeriods = new PlanPeriodService(),
        ?callable $clock = null,
        ?callable $faultInjector = null,
    ) {
        $this->clock = $clock !== null ? Closure::fromCallable($clock) : static fn (): int => time();
        $this->faultInjector = $faultInjector !== null ? Closure::fromCallable($faultInjector) : null;
    }

    /**
     * Starts a distinct zero-amount binding. No one-time payable row is
     * created or converted into recurring state.
     *
     * @param array<string,mixed> $user
     * @return array{id:string,confirmation_url:string,status:string}
     */
    public function beginMandate(
        array $user,
        int $subscriptionId,
        string $periodKey,
        string $consentVersion,
        bool $consentAccepted,
    ): array {
        $this->assertPilotEnabled();
        $expectedConsent = trim((string) Config::get('recurring.consent_version', ''));
        if (!$consentAccepted || $expectedConsent === '' || !hash_equals($expectedConsent, trim($consentVersion))) {
            throw new RuntimeException('Для автопродления требуется явное согласие актуальной версии.');
        }
        $subscription = $this->ownedSubscription((int) ($user['id'] ?? 0), $subscriptionId);
        if (!in_array((string) $subscription['status'], ['active', 'provisioning', 'error'], true)) {
            throw new RuntimeException('Автопродление можно подключить только к действующей подписке.');
        }
        $period = $this->planPeriods->resolve($subscription, PlanPeriodService::RENEWAL, $periodKey);
        $amount = round((float) ($period['price_rub'] ?? 0), 2);
        if ($amount <= 0 || (int) ($period['is_free'] ?? 0) === 1) {
            throw new RuntimeException('Для автопродления нужен платный срок в рублях.');
        }
        $mandateId = Id::uuid();
        $idempotencyKey = Id::uuid();
        $policyId = Id::uuid();
        $now = $this->now();
        $graceDays = max(0, min(30, (int) Config::get('recurring.grace_period_days', 3)));
        $nextAttemptAt = (string) $subscription['expires_at'];
        $graceUntil = $this->plusDays($nextAttemptAt, $graceDays);

        Database::transaction(static function (PDO $pdo) use (
            $mandateId,
            $idempotencyKey,
            $policyId,
            $user,
            $subscription,
            $consentVersion,
            $now,
            $nextAttemptAt,
            $period,
            $graceDays,
            $graceUntil,
            $amount,
        ): void {
            $lock = $pdo->prepare(Database::forUpdate(
                'SELECT p.* FROM subscription_renewal_policies p WHERE p.subscription_id=?'
            ));
            $lock->execute([(int) $subscription['id']]);
            $existing = $lock->fetch(PDO::FETCH_ASSOC);
            if ($existing && (int) $existing['enabled'] === 1) {
                throw new RuntimeException('Автопродление для этой подписки уже включено.');
            }
            $pdo->prepare(
                'INSERT INTO recurring_mandates
                 (id,user_id,provider,status,consent_version,consented_at,setup_idempotency_key,provider_state,created_at,updated_at)
                 VALUES (?,?,?,"PENDING",?,?,?,"pending",?,?)'
            )->execute([
                $mandateId,
                (int) $user['id'],
                self::PROVIDER,
                $consentVersion,
                $now,
                $idempotencyKey,
                $now,
                $now,
            ]);
            if (!$existing) {
                $pdo->prepare(
                    'INSERT INTO subscription_renewal_policies
                     (id,subscription_id,mandate_id,enabled,next_attempt_at,renewal_period_days,grace_period_days,grace_until,amount,currency,revision,disabled_reason,created_at,updated_at)
                     VALUES (?,?,?,0,?,?,?,?,?,"RUB",1,"awaiting_mandate",?,?)'
                )->execute([
                    $policyId,
                    (int) $subscription['id'],
                    $mandateId,
                    $nextAttemptAt,
                    (int) $period['duration_days'],
                    $graceDays,
                    $graceUntil,
                    $amount,
                    $now,
                    $now,
                ]);
            } else {
                $pdo->prepare(
                    'UPDATE subscription_renewal_policies
                     SET mandate_id=?,enabled=0,next_attempt_at=?,renewal_period_days=?,grace_period_days=?,grace_until=?,
                         amount=?,currency="RUB",revision=revision+1,disabled_at=NULL,disabled_reason="awaiting_mandate",updated_at=?
                     WHERE id=? AND enabled=0'
                )->execute([
                    $mandateId,
                    $nextAttemptAt,
                    (int) $period['duration_days'],
                    $graceDays,
                    $graceUntil,
                    $amount,
                    $now,
                    $existing['id'],
                ]);
            }
        });

        $returnUrl = rtrim((string) Config::get('app.cabinet_url'), '/')
            . '/cabinet/auto-renew/return?mandate=' . rawurlencode($mandateId);
        try {
            $binding = $this->provider->createPaymentMethodBinding($mandateId, $idempotencyKey, $returnUrl);
            $reference = $this->providerReference($binding);
            $confirmationUrl = trim((string) ($binding['confirmation']['confirmation_url'] ?? ''));
            if ($confirmationUrl === '') {
                throw new RuntimeException('ЮKassa не вернула ссылку подтверждения привязки.');
            }
            $this->assertMandateMetadata($binding, $mandateId);
            $updated = Database::connection()->prepare(
                'UPDATE recurring_mandates SET provider_payment_method_ref=?,provider_state=?,updated_at=?
                 WHERE id=? AND status="PENDING"'
            );
            $updated->execute([$reference, (string) ($binding['status'] ?? 'pending'), $this->now(), $mandateId]);
            if ($updated->rowCount() !== 1) {
                throw new RuntimeException('Mandate потерял ожидаемое состояние после привязки.');
            }
            return ['id' => $mandateId, 'confirmation_url' => $confirmationUrl, 'status' => self::MANDATE_PENDING];
        } catch (Throwable $exception) {
            Database::connection()->prepare(
                'UPDATE recurring_mandates SET status="FAILED",provider_state="setup_failed",updated_at=?
                 WHERE id=? AND status="PENDING"'
            )->execute([$this->now(), $mandateId]);
            throw $exception;
        }
    }

    public function confirmMandateForUser(int $userId, string $mandateId): bool
    {
        $mandate = $this->mandate($mandateId);
        if ((int) $mandate['user_id'] !== $userId) {
            throw new RuntimeException('Привязка способа оплаты не найдена.');
        }
        if ((string) $mandate['status'] === self::MANDATE_ACTIVE) {
            return true;
        }
        if ((string) $mandate['status'] !== self::MANDATE_PENDING) {
            return false;
        }
        $reference = trim((string) ($mandate['provider_payment_method_ref'] ?? ''));
        if ($reference === '') {
            return false;
        }
        $verified = $this->provider->getPaymentMethod($reference);
        $this->verifyActiveMandate($verified, $mandate);
        $this->activateVerifiedMandate($mandate, $verified);
        return true;
    }

    public function acceptMandateWebhook(array $notification): void
    {
        $object = $notification['object'] ?? null;
        if (($notification['event'] ?? null) !== 'payment_method.active' || !is_array($object)) {
            throw new WebhookPermanentFailure('Некорректная схема payment_method.active.');
        }
        $reference = $this->providerReference($object);
        $mandate = $this->mandateByProviderReference($reference);
        $revision = $this->providerRevision($object);
        $storedNotification = [
            'type' => 'notification',
            'event' => 'payment_method.active',
            'object' => $this->minimizePaymentMethod($object),
        ];
        $lease = $this->webhookEvents->receiveAndClaim(
            self::PROVIDER,
            'payment_method.active:' . $reference,
            $storedNotification,
            'payment_method.active',
            $revision,
        );
        if ($lease === null) {
            return;
        }
        try {
            if (in_array((string) $lease['state'], [WebhookEventService::VERIFIED, WebhookEventService::PROCESSING], true)) {
                $verified = $this->verifiedPayload($lease);
            } else {
                $verified = $this->provider->getPaymentMethod($reference);
                $this->verifyActiveMandate($verified, $mandate);
                $verified = $this->minimizePaymentMethod($verified);
                $this->webhookEvents->markVerified($lease, $verified, (string) ($verified['status'] ?? ''), $this->providerRevision($verified));
            }
            if ((string) $lease['state'] !== WebhookEventService::PROCESSING) {
                $this->webhookEvents->markProcessing($lease);
            }
            $this->activateVerifiedMandate($mandate, $verified);
            $this->webhookEvents->finalize($lease);
        } catch (WebhookPermanentFailure $exception) {
            $this->webhookEvents->fail($lease, $exception->getMessage());
            throw $exception;
        } catch (Throwable $exception) {
            $this->webhookEvents->retryable($lease, $exception->getMessage());
            throw $exception;
        }
    }

    /** Returns false when the verified refund belongs to a non-recurring payment. */
    public function acceptRefundWebhook(array $notification): bool
    {
        $object = $notification['object'] ?? null;
        if (($notification['event'] ?? null) !== 'refund.succeeded' || !is_array($object)) {
            throw new WebhookPermanentFailure('Некорректная схема refund.succeeded.');
        }
        $refundId = $this->providerObjectId($object, 'refund');
        $paymentId = trim((string) ($object['payment_id'] ?? ''));
        if ($paymentId === '') {
            throw new WebhookPermanentFailure('Возврат ЮKassa не содержит payment_id.');
        }
        $attempt = $this->findAttemptByProviderPayment(self::PROVIDER, $paymentId);
        if ($attempt === null) {
            return false;
        }
        $storedNotification = [
            'type' => 'notification',
            'event' => 'refund.succeeded',
            'object' => $this->minimizeRefund($object),
        ];
        $lease = $this->webhookEvents->receiveAndClaim(
            self::PROVIDER,
            'refund.succeeded:' . $refundId,
            $storedNotification,
            'refund.succeeded',
            $this->providerRevision($object),
        );
        if ($lease === null) {
            return true;
        }
        try {
            if (in_array((string) $lease['state'], [WebhookEventService::VERIFIED, WebhookEventService::PROCESSING], true)) {
                $verified = $this->verifiedPayload($lease);
            } else {
                $verified = $this->provider->getRefund($refundId);
                $this->verifyRefund($verified, $attempt, $refundId);
                $verified = $this->minimizeRefund($verified);
                $this->webhookEvents->markVerified($lease, $verified, (string) ($verified['status'] ?? ''), $this->providerRevision($verified));
            }
            if ((string) $lease['state'] !== WebhookEventService::PROCESSING) {
                $this->webhookEvents->markProcessing($lease);
            }
            $this->recordFinancialEvent(
                (string) $attempt['id'],
                'refund',
                $refundId,
                (float) $verified['amount']['value'],
                (string) $verified['amount']['currency'],
                (string) ($verified['created_at'] ?? $this->now()),
            );
            $this->webhookEvents->finalize($lease);
            return true;
        } catch (WebhookPermanentFailure $exception) {
            $this->webhookEvents->fail($lease, $exception->getMessage());
            throw $exception;
        } catch (Throwable $exception) {
            $this->webhookEvents->retryable($lease, $exception->getMessage());
            throw $exception;
        }
    }

    /** @return array<int,array<string,mixed>> keyed by subscription id */
    public function policiesForUser(int $userId): array
    {
        if (!(bool) Config::get('recurring.enabled', false)) {
            return [];
        }
        $stmt = Database::connection()->prepare(
            'SELECT p.*,m.status mandate_status,m.display_label,m.consent_version,m.consented_at
             FROM subscription_renewal_policies p
             JOIN subscriptions s ON s.id=p.subscription_id
             JOIN recurring_mandates m ON m.id=p.mandate_id
             WHERE s.user_id=?'
        );
        $stmt->execute([$userId]);
        $result = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $result[(int) $row['subscription_id']] = $row;
        }
        return $result;
    }

    public function disableForUser(int $userId, int $subscriptionId): bool
    {
        return Database::transaction(function (PDO $pdo) use ($userId, $subscriptionId): bool {
            $stmt = $pdo->prepare(Database::forUpdate(
                'SELECT p.*,s.user_id FROM subscription_renewal_policies p
                 JOIN subscriptions s ON s.id=p.subscription_id WHERE p.subscription_id=?'
            ));
            $stmt->execute([$subscriptionId]);
            $policy = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$policy || (int) $policy['user_id'] !== $userId) {
                throw new RuntimeException('Политика автопродления не найдена.');
            }
            if ((int) $policy['enabled'] !== 1 && (string) ($policy['disabled_reason'] ?? '') === 'user') {
                return false;
            }
            $now = $this->now();
            $pdo->prepare(
                'UPDATE subscription_renewal_policies
                 SET enabled=0,disabled_at=?,disabled_reason="user",grace_until=?,revision=revision+1,updated_at=?
                 WHERE id=?'
            )->execute([$now, $now, $now, $policy['id']]);
            $pdo->prepare(
                'UPDATE renewal_attempts
                 SET state="FINAL_FAILED",failure_classification="DISABLED",failure_code="user_disabled",finalized_at=?,updated_at=?
                 WHERE policy_id=? AND state IN ("SCHEDULED","RETRY")'
            )->execute([$now, $now, $policy['id']]);
            return true;
        });
    }

    public function revokeMandateForUser(int $userId, string $mandateId): bool
    {
        return Database::transaction(function (PDO $pdo) use ($userId, $mandateId): bool {
            $stmt = $pdo->prepare(Database::forUpdate('SELECT * FROM recurring_mandates WHERE id=?'));
            $stmt->execute([$mandateId]);
            $mandate = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$mandate || (int) $mandate['user_id'] !== $userId) {
                throw new RuntimeException('Mandate не найден.');
            }
            if ((string) $mandate['status'] === self::MANDATE_REVOKED) {
                return false;
            }
            $now = $this->now();
            $pdo->prepare(
                'UPDATE recurring_mandates SET status="REVOKED",provider_state="revoked_local",revoked_at=?,updated_at=? WHERE id=?'
            )->execute([$now, $now, $mandateId]);
            $pdo->prepare(
                'UPDATE subscription_renewal_policies
                 SET enabled=0,disabled_at=?,disabled_reason="mandate_revoked",grace_until=?,revision=revision+1,updated_at=?
                 WHERE mandate_id=?'
            )->execute([$now, $now, $now, $mandateId]);
            $pdo->prepare(
                'UPDATE renewal_attempts
                 SET state="FINAL_FAILED",failure_classification="MANDATE_REVOKED",failure_code="mandate_revoked",finalized_at=?,updated_at=?
                 WHERE mandate_id=? AND state IN ("SCHEDULED","RETRY")'
            )->execute([$now, $now, $mandateId]);
            return true;
        });
    }

    /** @return array{scheduled:int,processed:int,succeeded:int,retryable_failed:int,final_failed:int,pending:int,errors:int,reconciled:int} */
    public function run(int $limit = 50): array
    {
        $limit = max(1, min(500, $limit));
        if (!(bool) Config::get('recurring.enabled', false)
            || !(bool) Config::get('recurring.zero_amount_binding_enabled', false)
            || strtolower((string) Config::get('recurring.provider', self::PROVIDER)) !== self::PROVIDER
        ) {
            return ['scheduled' => 0, 'processed' => 0, 'succeeded' => 0, 'retryable_failed' => 0, 'final_failed' => 0, 'pending' => 0, 'errors' => 0, 'reconciled' => 0];
        }
        $this->closeExpiredGrace();
        $scheduled = $this->scheduleDue($limit);
        $result = ['scheduled' => $scheduled, 'processed' => 0, 'succeeded' => 0, 'retryable_failed' => 0, 'final_failed' => 0, 'pending' => 0, 'errors' => 0, 'reconciled' => 0];
        while ($result['processed'] < $limit) {
            $attempt = $this->claimNext();
            if ($attempt === null) {
                break;
            }
            $result['processed']++;
            try {
                $state = CorrelationContext::run((string) ($attempt['correlation_id'] ?? ''), fn (): string => $this->executeClaimed($attempt));
                match ($state) {
                    self::SUCCEEDED => $result['succeeded']++,
                    self::RETRYABLE_FAILED => $result['retryable_failed']++,
                    self::FINAL_FAILED => $result['final_failed']++,
                    default => $result['pending']++,
                };
            } catch (Throwable $exception) {
                $result['errors']++;
                Logger::warning('Recurring renewal attempt needs reconciliation', [
                    'attempt_id' => (string) $attempt['id'],
                    'type' => $exception::class,
                ]);
            }
        }
        $result['reconciled'] = $this->reconcileSettled(max(1, min(20, $limit)));
        return $result;
    }

    /** @return array<string,mixed>|null */
    public function findAttemptByProviderPayment(string $provider, string $providerPaymentId): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT a.*,p.renewal_period_days,p.grace_period_days,p.amount policy_amount,p.currency policy_currency,
                    a.id public_id,a.expected_amount amount,"recurring_attempt_id" metadata_field
             FROM renewal_attempts a JOIN subscription_renewal_policies p ON p.id=a.policy_id
             WHERE a.provider=? AND a.provider_payment_id=?'
        );
        $stmt->execute([$provider, $providerPaymentId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** @return array<string,mixed>|null */
    public function findAttemptForWebhook(string $provider, string $providerPaymentId, ?string $attemptId = null): ?array
    {
        $attempt = $this->findAttemptByProviderPayment($provider, $providerPaymentId);
        if ($attempt !== null || $attemptId === null || $attemptId === '') {
            return $attempt;
        }
        $stmt = Database::connection()->prepare(
            'SELECT a.*,p.renewal_period_days,p.grace_period_days,p.amount policy_amount,p.currency policy_currency,
                    a.id public_id,a.expected_amount amount,"recurring_attempt_id" metadata_field
             FROM renewal_attempts a JOIN subscription_renewal_policies p ON p.id=a.policy_id
             WHERE a.provider=? AND a.id=?'
        );
        $stmt->execute([$provider, $attemptId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** @param array<string,mixed> $attempt @param array<string,mixed> $payment */
    public function completeFromProvider(array $attempt, array $payment): void
    {
        $this->verifyPayment($payment, $attempt);
        $this->persistProviderObservation($attempt, $payment, null);
        $this->finalizeSucceeded((string) $attempt['id'], $payment);
    }

    /** @param array<string,mixed> $attempt @param array<string,mixed> $payment */
    public function cancelFromProvider(array $attempt, array $payment): void
    {
        $this->verifyPayment($payment, $attempt);
        $this->persistProviderObservation($attempt, $payment, null);
        $reason = trim((string) ($payment['cancellation_details']['reason'] ?? 'provider_canceled'));
        if ($this->isRetryableReason($reason)) {
            $this->finalizeRetryable((string) $attempt['id'], $reason, $payment);
            return;
        }
        $this->finalizeFailed((string) $attempt['id'], 'FINAL', $reason, true);
    }

    public function recordFinancialEvent(
        string $attemptId,
        string $eventType,
        string $providerEventId,
        float $amount,
        string $currency,
        string $occurredAt,
    ): bool {
        $eventType = strtolower(trim($eventType));
        if (!in_array($eventType, ['refund', 'chargeback'], true) || $amount <= 0) {
            throw new RuntimeException('Некорректное recurring financial event.');
        }
        return Database::transaction(function (PDO $pdo) use ($attemptId, $eventType, $providerEventId, $amount, $currency, $occurredAt): bool {
            $stmt = $pdo->prepare(Database::forUpdate(
                'SELECT a.*,s.user_id FROM renewal_attempts a
                 JOIN subscriptions s ON s.id=a.subscription_id
                 JOIN users p ON p.id=s.user_id WHERE a.id=?'
            ));
            $stmt->execute([$attemptId]);
            $attempt = $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Recurring attempt не найден.');
            if ((string) $attempt['state'] !== self::SUCCEEDED) {
                throw new RuntimeException('Возврат или chargeback допустим только для успешного recurring payment.');
            }
            if (strtoupper(trim($currency)) !== strtoupper((string) $attempt['currency']) || $amount - (float) $attempt['expected_amount'] > 0.001) {
                throw new RuntimeException('Сумма recurring financial event не совпадает с платежом.');
            }
            if ($eventType === 'refund') {
                $refunded = $pdo->prepare(
                    'SELECT COALESCE(SUM(amount),0) FROM recurring_financial_events WHERE attempt_id=? AND event_type="refund"'
                );
                $refunded->execute([$attemptId]);
                if ((float) $refunded->fetchColumn() + $amount - (float) $attempt['expected_amount'] > 0.001) {
                    throw new RuntimeException('Суммарный возврат превышает recurring payment.');
                }
            }
            try {
                $pdo->prepare(
                    'INSERT INTO recurring_financial_events
                     (id,attempt_id,provider,provider_event_id,event_type,amount,currency,occurred_at,created_at)
                     VALUES (?,?,?,?,?,?,?,?,?)'
                )->execute([
                    Id::uuid(),
                    $attemptId,
                    self::PROVIDER,
                    $providerEventId,
                    $eventType,
                    $amount,
                    strtoupper($currency),
                    $this->normalizeProviderTime($occurredAt),
                    $this->now(),
                ]);
            } catch (PDOException $exception) {
                if ((string) $exception->getCode() === '23000') {
                    return false;
                }
                throw $exception;
            }
            $financialState = $eventType === 'chargeback' ? self::FINANCIAL_CHARGEBACK : self::FINANCIAL_REFUNDED;
            $now = $this->now();
            $pdo->prepare('UPDATE renewal_attempts SET financial_state=?,updated_at=? WHERE id=?')
                ->execute([$financialState, $now, $attemptId]);
            $pdo->prepare(
                'UPDATE subscription_renewal_policies
                 SET enabled=0,disabled_at=?,disabled_reason=?,grace_until=?,revision=revision+1,updated_at=? WHERE id=?'
            )->execute([$now, $eventType, $now, $now, $attempt['policy_id']]);
            if ($eventType === 'chargeback') {
                $pdo->prepare(
                    'UPDATE recurring_mandates SET status="REVOKED",provider_state="chargeback",revoked_at=?,updated_at=? WHERE id=?'
                )->execute([$now, $now, $attempt['mandate_id']]);
            }
            $this->notifications->enqueue(
                $pdo,
                (string) $attempt['policy_id'],
                (int) $attempt['user_id'],
                $attemptId,
                $eventType . ':' . self::PROVIDER . ':' . $providerEventId,
                $eventType,
                $eventType === 'chargeback'
                    ? 'По автопродлению зарегистрирован chargeback. Автопродление и способ оплаты отключены; обратитесь в поддержку.'
                    : 'По платежу автопродления зарегистрирован возврат. Новые автосписания отключены; срок доступа автоматически не сокращался.',
            );
            return true;
        });
    }

    private function scheduleDue(int $limit): int
    {
        $stmt = Database::connection()->prepare(
            'SELECT p.id FROM subscription_renewal_policies p
             JOIN recurring_mandates m ON m.id=p.mandate_id
             WHERE p.enabled=1 AND p.next_attempt_at<=? AND p.grace_until>=? AND m.status="ACTIVE"
             ORDER BY p.next_attempt_at,p.subscription_id LIMIT ' . $limit
        );
        $stmt->execute([$this->now(), $this->now()]);
        $scheduled = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $policyId) {
            if ($this->schedulePolicy((string) $policyId)) {
                $scheduled++;
            }
        }
        return $scheduled;
    }

    private function schedulePolicy(string $policyId): bool
    {
        return Database::retryingTransaction(function (PDO $pdo) use ($policyId): bool {
            $stmt = $pdo->prepare(Database::forUpdate(
                'SELECT p.*,m.status mandate_status,m.provider,s.user_id
                 FROM subscription_renewal_policies p
                 JOIN recurring_mandates m ON m.id=p.mandate_id
                 JOIN subscriptions s ON s.id=p.subscription_id WHERE p.id=?'
            ));
            $stmt->execute([$policyId]);
            $policy = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$policy || (int) $policy['enabled'] !== 1 || (string) $policy['mandate_status'] !== self::MANDATE_ACTIVE
                || strtotime((string) $policy['next_attempt_at']) > ($this->clock)()
                || strtotime((string) $policy['grace_until']) < ($this->clock)()
            ) {
                return false;
            }
            $cycleKey = hash('sha256', $policyId . ':' . (string) $policy['next_attempt_at']);
            $existing = $pdo->prepare('SELECT id FROM renewal_attempts WHERE policy_id=? AND renewal_cycle_key=? LIMIT 1');
            $existing->execute([$policyId, $cycleKey]);
            if ($existing->fetchColumn()) {
                return false;
            }
            $id = Id::uuid();
            $now = $this->now();
            $pdo->prepare(
                'INSERT INTO renewal_attempts
                 (id,renewal_cycle_key,policy_id,mandate_id,subscription_id,expected_amount,currency,provider,state,attempt_number,
                  idempotency_key,scheduled_at,available_at,correlation_id,created_at,updated_at)
                 VALUES (?,?,?,?,?,?,?, ?,"SCHEDULED",1,?,?,?,?,?,?)'
            )->execute([
                $id,
                $cycleKey,
                $policyId,
                $policy['mandate_id'],
                (int) $policy['subscription_id'],
                $policy['amount'],
                $policy['currency'],
                $policy['provider'],
                Id::uuid(),
                $now,
                $now,
                CorrelationContext::ensure(),
                $now,
                $now,
            ]);
            return true;
        });
    }

    /** @return array<string,mixed>|null */
    private function claimNext(): ?array
    {
        $leaseSeconds = max(10, min(600, (int) Config::get('recurring.lease_seconds', 60)));
        return Database::retryingTransaction(function (PDO $pdo) use ($leaseSeconds): ?array {
            $stmt = $pdo->prepare(Database::forUpdate(
                'SELECT * FROM renewal_attempts
                 WHERE ((state IN ("SCHEDULED","RETRY") AND available_at<=?) OR (state="PROCESSING" AND lease_until IS NOT NULL AND lease_until<=?))
                 ORDER BY available_at,created_at,id LIMIT 1'
            ));
            $stmt->execute([$this->now(), $this->now()]);
            $attempt = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$attempt) {
                return null;
            }
            $token = Id::token(24);
            $claim = $pdo->prepare(
                'UPDATE renewal_attempts
                 SET state="PROCESSING",lease_token=?,lease_until=?,execution_count=execution_count+1,updated_at=?
                 WHERE id=? AND ((state IN ("SCHEDULED","RETRY") AND available_at<=?) OR (state="PROCESSING" AND lease_until<=?))'
            );
            $claim->execute([
                $token,
                $this->after(max(10, $leaseSeconds)),
                $this->now(),
                $attempt['id'],
                $this->now(),
                $this->now(),
            ]);
            if ($claim->rowCount() !== 1) {
                return null;
            }
            $attempt['state'] = self::PROCESSING;
            $attempt['lease_token'] = $token;
            $attempt['lease_until'] = $this->after($leaseSeconds);
            $attempt['execution_count'] = (int) $attempt['execution_count'] + 1;
            return $attempt;
        });
    }

    /** @param array<string,mixed> $claimed */
    private function executeClaimed(array $claimed): string
    {
        $context = $this->attemptContext((string) $claimed['id']);
        if ((int) $context['enabled'] !== 1) {
            $this->finalizeFailed((string) $claimed['id'], 'DISABLED', 'policy_disabled', false);
            return self::FINAL_FAILED;
        }
        if ((string) $context['mandate_status'] !== self::MANDATE_ACTIVE) {
            $this->finalizeFailed((string) $claimed['id'], 'MANDATE_REVOKED', 'mandate_not_active', true);
            return self::FINAL_FAILED;
        }
        if (strtotime((string) $context['grace_until']) < ($this->clock)()) {
            $this->finalizeFailed((string) $claimed['id'], 'GRACE_EXPIRED', 'grace_expired', true);
            return self::FINAL_FAILED;
        }
        try {
            $payment = trim((string) ($context['provider_payment_id'] ?? '')) !== ''
                ? $this->provider->getPayment((string) $context['provider_payment_id'])
                : $this->provider->createRecurringPayment($context, $context, $context, $context);
            $this->injectFault('after_provider_effect');
            $this->verifyPayment($payment, $context);
            $this->persistProviderObservation($context, $payment, (string) $claimed['lease_token']);
            $status = (string) $payment['status'];
            if ($status === 'succeeded') {
                if (($payment['paid'] ?? false) !== true) {
                    throw new WebhookPermanentFailure('ЮKassa recurring succeeded payment не имеет paid=true.');
                }
                $this->finalizeSucceeded((string) $claimed['id'], $payment);
                return self::SUCCEEDED;
            }
            if ($status === 'canceled') {
                $reason = trim((string) ($payment['cancellation_details']['reason'] ?? 'provider_canceled'));
                if ($this->isRetryableReason($reason)) {
                    return $this->finalizeRetryable((string) $claimed['id'], $reason, $payment);
                }
                $this->finalizeFailed((string) $claimed['id'], 'FINAL', $reason, true);
                return self::FINAL_FAILED;
            }
            $this->leaveProcessing((string) $claimed['id'], (string) $claimed['lease_token'], 'provider_pending', null);
            return self::PROCESSING;
        } catch (WebhookPermanentFailure $exception) {
            $this->finalizeFailed((string) $claimed['id'], 'FINAL', 'provider_mismatch', true);
            throw $exception;
        } catch (Throwable $exception) {
            // The transport may have charged successfully. Keep PROCESSING and
            // reconcile with GET or repeat the exact same idempotent POST.
            $this->leaveProcessing(
                (string) $claimed['id'],
                (string) $claimed['lease_token'],
                'unknown_provider_result',
                $exception::class,
            );
            throw $exception;
        }
    }

    /** @return array<string,mixed> */
    private function attemptContext(string $attemptId): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT a.*,p.enabled,p.next_attempt_at,p.renewal_period_days,p.grace_period_days,p.grace_until,
                    m.status mandate_status,m.provider_payment_method_ref,
                    s.user_id,s.plan_id,s.expires_at subscription_expires_at,
                    u.telegram_id,u.email,u.receipt_email,
                    pl.name
             FROM renewal_attempts a
             JOIN subscription_renewal_policies p ON p.id=a.policy_id
             JOIN recurring_mandates m ON m.id=a.mandate_id
             JOIN subscriptions s ON s.id=a.subscription_id
             JOIN users u ON u.id=s.user_id
             JOIN plans pl ON pl.id=s.plan_id WHERE a.id=?'
        );
        $stmt->execute([$attemptId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Recurring attempt context не найден.');
    }

    /** @param array<string,mixed> $payment */
    private function finalizeSucceeded(string $attemptId, array $payment): void
    {
        $actionId = Database::transaction(function (PDO $pdo) use ($attemptId, $payment): string {
            $stmt = $pdo->prepare(Database::forUpdate(
                'SELECT a.*,p.renewal_period_days,p.grace_period_days,s.user_id
                 FROM renewal_attempts a
                 JOIN subscription_renewal_policies p ON p.id=a.policy_id
                 JOIN subscriptions s ON s.id=a.subscription_id WHERE a.id=?'
            ));
            $stmt->execute([$attemptId]);
            $attempt = $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Recurring attempt не найден.');
            if ((string) $attempt['state'] === self::SUCCEEDED) {
                return EconomicActionService::actionId(EconomicActionService::SOURCE_RENEWAL, 'recurring:' . $attemptId);
            }
            if (!in_array((string) $attempt['state'], [self::PROCESSING, self::SCHEDULED], true)) {
                throw new RuntimeException('Recurring attempt нельзя завершить из состояния ' . $attempt['state'] . '.');
            }
            $actionId = EconomicActionService::actionId(EconomicActionService::SOURCE_RENEWAL, 'recurring:' . $attemptId);
            $applied = $this->economicActions->applyInTransaction(
                $pdo,
                $actionId,
                EconomicActionService::SOURCE_RENEWAL,
                'recurring:' . $attemptId,
                (int) $attempt['subscription_id'],
                EconomicActionService::DELTA_EXPIRES_DAYS,
                (int) $attempt['renewal_period_days'],
            );
            $now = $this->now();
            $next = (string) $applied['entitlement']['expires_at'];
            $graceUntil = $this->plusDays($next, (int) $attempt['grace_period_days']);
            $pdo->prepare(
                'UPDATE renewal_attempts
                 SET state="SUCCEEDED",provider_payment_id=COALESCE(provider_payment_id,?),provider_state="succeeded",
                     provider_revision=?,failure_classification=NULL,failure_code=NULL,financial_state="SETTLED",
                     lease_token=NULL,lease_until=NULL,finalized_at=?,succeeded_at=?,updated_at=? WHERE id=?'
            )->execute([
                (string) $payment['id'],
                $this->providerRevision($payment),
                $now,
                $now,
                $now,
                $attemptId,
            ]);
            $pdo->prepare(
                'UPDATE subscription_renewal_policies
                 SET next_attempt_at=?,grace_until=?,revision=revision+1,
                     disabled_at=CASE WHEN enabled=1 THEN NULL ELSE disabled_at END,
                     disabled_reason=CASE WHEN enabled=1 THEN NULL ELSE disabled_reason END,updated_at=?
                 WHERE id=?'
            )->execute([$next, $graceUntil, $now, $attempt['policy_id']]);
            $this->notifications->enqueue(
                $pdo,
                (string) $attempt['policy_id'],
                (int) $attempt['user_id'],
                $attemptId,
                'renewal_succeeded:' . $attemptId,
                'renewal_succeeded',
                'Автопродление выполнено. Подписка продлена на ' . (int) $attempt['renewal_period_days'] . ' дней, до '
                    . date('d.m.Y H:i', strtotime($next)) . '.',
            );
            return $actionId;
        });
        try {
            $this->economicActions->dispatchAction($actionId);
        } catch (Throwable $exception) {
            Logger::warning('Recurring entitlement outbox remains pending', ['attempt_id' => $attemptId, 'type' => $exception::class]);
            throw $exception;
        }
    }

    /** @param array<string,mixed> $payment */
    private function finalizeRetryable(string $attemptId, string $reason, array $payment): string
    {
        return Database::transaction(function (PDO $pdo) use ($attemptId, $reason, $payment): string {
            $stmt = $pdo->prepare(Database::forUpdate(
                'SELECT a.*,p.grace_until,p.enabled,p.grace_period_days,s.user_id
                 FROM renewal_attempts a
                 JOIN subscription_renewal_policies p ON p.id=a.policy_id
                 JOIN subscriptions s ON s.id=a.subscription_id WHERE a.id=?'
            ));
            $stmt->execute([$attemptId]);
            $attempt = $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Recurring attempt не найден.');
            if ((string) $attempt['state'] === self::RETRYABLE_FAILED) {
                return self::RETRYABLE_FAILED;
            }
            if (!in_array((string) $attempt['state'], [self::PROCESSING, self::SCHEDULED], true)) {
                return (string) $attempt['state'];
            }
            $now = $this->now();
            $maxAttempts = max(1, min(10, (int) Config::get('recurring.max_attempts', 4)));
            $nextNumber = (int) $attempt['attempt_number'] + 1;
            $delay = $this->retryDelay((int) $attempt['attempt_number']);
            $retryAt = $this->after($delay);
            $canRetry = (int) $attempt['enabled'] === 1
                && $nextNumber <= $maxAttempts
                && strtotime($retryAt) <= strtotime((string) $attempt['grace_until']);
            $pdo->prepare(
                'UPDATE renewal_attempts
                 SET state="RETRYABLE_FAILED",provider_payment_id=COALESCE(provider_payment_id,?),provider_state="canceled",
                     provider_revision=?,failure_classification="RETRYABLE",failure_code=?,lease_token=NULL,lease_until=NULL,
                     finalized_at=?,updated_at=? WHERE id=?'
            )->execute([
                (string) ($payment['id'] ?? ''),
                $this->providerRevision($payment),
                mb_substr($reason, 0, 96),
                $now,
                $now,
                $attemptId,
            ]);
            if ($canRetry) {
                try {
                    $pdo->prepare(
                        'INSERT INTO renewal_attempts
                         (id,renewal_cycle_key,policy_id,mandate_id,subscription_id,expected_amount,currency,provider,state,attempt_number,
                          idempotency_key,scheduled_at,available_at,correlation_id,created_at,updated_at)
                         VALUES (?,?,?,?,?,?,?, ?,"RETRY",?,?,?,?,?,?,?)'
                    )->execute([
                        Id::uuid(),
                        $attempt['renewal_cycle_key'],
                        $attempt['policy_id'],
                        $attempt['mandate_id'],
                        (int) $attempt['subscription_id'],
                        $attempt['expected_amount'],
                        $attempt['currency'],
                        $attempt['provider'],
                        $nextNumber,
                        Id::uuid(),
                        $now,
                        $retryAt,
                        $attempt['correlation_id'],
                        $now,
                        $now,
                    ]);
                } catch (PDOException $exception) {
                    if ((string) $exception->getCode() !== '23000') {
                        throw $exception;
                    }
                }
                $this->notifications->enqueue(
                    $pdo,
                    (string) $attempt['policy_id'],
                    (int) $attempt['user_id'],
                    $attemptId,
                    'renewal_retry:' . $attemptId,
                    'renewal_retry',
                    'Автопродление не прошло (' . self::safeReason($reason) . '). Повторная попытка: '
                        . date('d.m.Y H:i', strtotime($retryAt)) . '. До этого времени действует льготный период.',
                );
                return self::RETRYABLE_FAILED;
            }
            $pdo->prepare(
                'UPDATE renewal_attempts
                 SET state="FINAL_FAILED",failure_classification="RETRY_EXHAUSTED",failure_code=?,finalized_at=?,updated_at=? WHERE id=?'
            )->execute([mb_substr($reason, 0, 96), $now, $now, $attemptId]);
            $pdo->prepare(
                'UPDATE subscription_renewal_policies
                 SET enabled=0,disabled_at=?,disabled_reason="retry_exhausted",grace_until=?,revision=revision+1,updated_at=? WHERE id=?'
            )->execute([$now, $now, $now, $attempt['policy_id']]);
            $this->notifications->enqueue(
                $pdo,
                (string) $attempt['policy_id'],
                (int) $attempt['user_id'],
                $attemptId,
                'renewal_final_failed:' . $attemptId,
                'renewal_final_failed',
                'Автопродление не выполнено: попытки исчерпаны. Автосписания отключены.',
            );
            return self::FINAL_FAILED;
        });
    }

    private function finalizeFailed(string $attemptId, string $classification, string $reason, bool $disablePolicy): void
    {
        Database::transaction(function (PDO $pdo) use ($attemptId, $classification, $reason, $disablePolicy): void {
            $stmt = $pdo->prepare(Database::forUpdate(
                'SELECT a.*,s.user_id FROM renewal_attempts a JOIN subscriptions s ON s.id=a.subscription_id WHERE a.id=?'
            ));
            $stmt->execute([$attemptId]);
            $attempt = $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Recurring attempt не найден.');
            if (in_array((string) $attempt['state'], [self::SUCCEEDED, self::FINAL_FAILED], true)) {
                return;
            }
            $now = $this->now();
            $pdo->prepare(
                'UPDATE renewal_attempts
                 SET state="FINAL_FAILED",failure_classification=?,failure_code=?,lease_token=NULL,lease_until=NULL,finalized_at=?,updated_at=?
                 WHERE id=?'
            )->execute([$classification, mb_substr($reason, 0, 96), $now, $now, $attemptId]);
            if ($disablePolicy) {
                $pdo->prepare(
                    'UPDATE subscription_renewal_policies
                     SET enabled=0,disabled_at=?,disabled_reason=?,grace_until=?,revision=revision+1,updated_at=? WHERE id=?'
                )->execute([$now, mb_substr(strtolower($classification), 0, 64), $now, $now, $attempt['policy_id']]);
                $this->notifications->enqueue(
                    $pdo,
                    (string) $attempt['policy_id'],
                    (int) $attempt['user_id'],
                    $attemptId,
                    'renewal_final_failed:' . $attemptId,
                    'renewal_final_failed',
                    'Автопродление остановлено (' . self::safeReason($reason) . '). Новых списаний не будет.',
                );
            }
        });
    }

    private function leaveProcessing(string $attemptId, string $leaseToken, string $classification, ?string $code): void
    {
        $stmt = Database::connection()->prepare(
            'UPDATE renewal_attempts
             SET state="PROCESSING",failure_classification=?,failure_code=?,lease_token=NULL,lease_until=?,available_at=?,updated_at=?
             WHERE id=? AND state="PROCESSING" AND lease_token=?'
        );
        $next = $this->after(max(10, min(3600, (int) Config::get('recurring.reconcile_delay_seconds', 60))));
        $stmt->execute([$classification, $code !== null ? mb_substr($code, 0, 96) : null, $next, $next, $this->now(), $attemptId, $leaseToken]);
    }

    /** @param array<string,mixed> $attempt @param array<string,mixed> $payment */
    private function persistProviderObservation(array $attempt, array $payment, ?string $leaseToken): void
    {
        $parameters = [
            (string) $payment['id'],
            (string) $payment['status'],
            $this->providerRevision($payment),
            $this->now(),
            $attempt['id'],
        ];
        $where = '';
        if ($leaseToken !== null) {
            $where = ' AND lease_token=?';
            $parameters[] = $leaseToken;
        }
        $stmt = Database::connection()->prepare(
            'UPDATE renewal_attempts
             SET provider_payment_id=COALESCE(provider_payment_id,?),provider_state=?,provider_revision=?,updated_at=?
             WHERE id=?' . $where
        );
        $stmt->execute($parameters);
        if ($leaseToken !== null && $stmt->rowCount() !== 1) {
            throw new RuntimeException('Recurring attempt lease потерян после provider response.');
        }
    }

    private function closeExpiredGrace(): int
    {
        $stmt = Database::connection()->prepare(
            'SELECT p.id,s.user_id FROM subscription_renewal_policies p
             JOIN subscriptions s ON s.id=p.subscription_id
             WHERE p.enabled=1 AND p.next_attempt_at<=? AND p.grace_until<?'
        );
        $stmt->execute([$this->now(), $this->now()]);
        $count = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $closed = Database::transaction(function (PDO $pdo) use ($row): bool {
                $lock = $pdo->prepare(Database::forUpdate('SELECT * FROM subscription_renewal_policies WHERE id=?'));
                $lock->execute([$row['id']]);
                $policy = $lock->fetch(PDO::FETCH_ASSOC);
                if (!$policy || (int) $policy['enabled'] !== 1 || strtotime((string) $policy['grace_until']) >= ($this->clock)()) {
                    return false;
                }
                $now = $this->now();
                $pdo->prepare(
                    'UPDATE subscription_renewal_policies
                     SET enabled=0,disabled_at=?,disabled_reason="grace_expired",revision=revision+1,updated_at=? WHERE id=?'
                )->execute([$now, $now, $policy['id']]);
                $pdo->prepare(
                    'UPDATE renewal_attempts
                     SET state="FINAL_FAILED",failure_classification="GRACE_EXPIRED",failure_code="grace_expired",finalized_at=?,updated_at=?
                     WHERE policy_id=? AND state IN ("SCHEDULED","RETRY")'
                )->execute([$now, $now, $policy['id']]);
                $this->notifications->enqueue(
                    $pdo,
                    (string) $policy['id'],
                    (int) $row['user_id'],
                    null,
                    'renewal_final_failed:grace:' . $policy['id'],
                    'renewal_final_failed',
                    'Льготный период автопродления завершён. Автосписания отключены; подписка будет остановлена.',
                );
                return true;
            });
            $count += $closed ? 1 : 0;
        }
        return $count;
    }

    private function reconcileSettled(int $limit): int
    {
        $cutoff = $this->after(-max(300, (int) Config::get('recurring.settled_reconcile_seconds', 21600)));
        $stmt = Database::connection()->prepare(
            'SELECT * FROM renewal_attempts
             WHERE state="SUCCEEDED" AND financial_state="SETTLED" AND provider_payment_id IS NOT NULL AND updated_at<=?
             ORDER BY updated_at,id LIMIT ' . $limit
        );
        $stmt->execute([$cutoff]);
        $count = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $attempt) {
            try {
                $payment = $this->provider->getPayment((string) $attempt['provider_payment_id']);
                $this->verifyPayment($payment, $attempt);
                $refunded = (float) ($payment['refunded_amount']['value'] ?? 0);
                if ($refunded > 0) {
                    $recorded = Database::connection()->prepare(
                        'SELECT COALESCE(SUM(amount),0) FROM recurring_financial_events WHERE attempt_id=? AND event_type="refund"'
                    );
                    $recorded->execute([$attempt['id']]);
                    $delta = round($refunded - (float) $recorded->fetchColumn(), 8);
                    if ($delta > 0.00000001) {
                        $this->recordFinancialEvent(
                            (string) $attempt['id'],
                            'refund',
                            'reconcile-refund:' . hash('sha256', (string) $attempt['provider_payment_id'] . ':' . $this->providerRevision($payment)),
                            $delta,
                            (string) ($payment['refunded_amount']['currency'] ?? $attempt['currency']),
                            (string) ($payment['updated_at'] ?? $this->now()),
                        );
                    }
                } else {
                    Database::connection()->prepare('UPDATE renewal_attempts SET provider_revision=?,updated_at=? WHERE id=?')
                        ->execute([$this->providerRevision($payment), $this->now(), $attempt['id']]);
                }
                $count++;
            } catch (Throwable $exception) {
                Logger::warning('Recurring settled reconciliation failed', ['attempt_id' => $attempt['id'], 'type' => $exception::class]);
            }
        }
        return $count;
    }

    /** @param array<string,mixed> $verified */
    private function activateVerifiedMandate(array $mandate, array $verified): void
    {
        Database::transaction(function (PDO $pdo) use ($mandate, $verified): void {
            $stmt = $pdo->prepare(Database::forUpdate('SELECT * FROM recurring_mandates WHERE id=?'));
            $stmt->execute([$mandate['id']]);
            $locked = $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Mandate не найден.');
            if ((string) $locked['status'] === self::MANDATE_ACTIVE) {
                return;
            }
            if ((string) $locked['status'] === self::MANDATE_REVOKED) {
                return;
            }
            if ((string) $locked['status'] !== self::MANDATE_PENDING) {
                throw new RuntimeException('Mandate нельзя активировать из состояния ' . $locked['status'] . '.');
            }
            $now = $this->now();
            $label = mb_substr(trim((string) ($verified['title'] ?? 'Сохранённый способ оплаты')), 0, 96);
            $pdo->prepare(
                'UPDATE recurring_mandates
                 SET status="ACTIVE",provider_state="active",display_label=?,updated_at=? WHERE id=?'
            )->execute([$label, $now, $locked['id']]);
            $policyStmt = $pdo->prepare(Database::forUpdate(
                'SELECT p.*,s.user_id FROM subscription_renewal_policies p
                 JOIN subscriptions s ON s.id=p.subscription_id WHERE p.mandate_id=?'
            ));
            $policyStmt->execute([$locked['id']]);
            $policy = $policyStmt->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Renewal policy для mandate не найдена.');
            if ((string) ($policy['disabled_reason'] ?? '') === 'awaiting_mandate') {
                $pdo->prepare(
                    'UPDATE subscription_renewal_policies
                     SET enabled=1,disabled_at=NULL,disabled_reason=NULL,revision=revision+1,updated_at=? WHERE id=?'
                )->execute([$now, $policy['id']]);
                $this->notifications->enqueue(
                    $pdo,
                    (string) $policy['id'],
                    (int) $policy['user_id'],
                    null,
                    'mandate_active:' . $locked['id'],
                    'mandate_active',
                    'Автопродление подключено. Следующее списание запланировано на '
                        . date('d.m.Y H:i', strtotime((string) $policy['next_attempt_at']))
                        . '. Отключить его можно в личном кабинете.',
                );
            }
        });
    }

    /** @return array<string,mixed> */
    private function ownedSubscription(int $userId, int $subscriptionId): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT s.*,p.name,p.duration_days,p.price_rub,p.price_crypto,p.crypto_asset,p.is_active plan_is_active
             FROM subscriptions s JOIN plans p ON p.id=s.plan_id WHERE s.id=? AND s.user_id=?'
        );
        $stmt->execute([$subscriptionId, $userId]);
        $subscription = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$subscription || (int) $subscription['plan_is_active'] !== 1) {
            throw new RuntimeException('Подписка или активный тариф не найдены.');
        }
        return $subscription;
    }

    /** @return array<string,mixed> */
    private function mandate(string $id): array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM recurring_mandates WHERE id=?');
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Mandate не найден.');
    }

    /** @return array<string,mixed> */
    private function mandateByProviderReference(string $reference): array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM recurring_mandates WHERE provider=? AND provider_payment_method_ref=?');
        $stmt->execute([self::PROVIDER, $reference]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new WebhookPermanentFailure('Mandate для payment method не найден.');
    }

    /** @param array<string,mixed> $verified */
    private function verifyActiveMandate(array $verified, array $mandate): void
    {
        $reference = $this->providerReference($verified);
        if ($reference !== (string) $mandate['provider_payment_method_ref']
            || (string) ($verified['status'] ?? '') !== 'active'
            || ($verified['saved'] ?? false) !== true
        ) {
            throw new WebhookPermanentFailure('ЮKassa не подтвердила активный saved payment method.');
        }
        $this->assertMandateMetadata($verified, (string) $mandate['id']);
    }

    /** @param array<string,mixed> $payload */
    private function assertMandateMetadata(array $payload, string $mandateId): void
    {
        $metadata = $payload['metadata'] ?? null;
        if (!is_array($metadata) || (string) ($metadata['recurring_mandate_id'] ?? '') !== $mandateId) {
            throw new WebhookPermanentFailure('Metadata ЮKassa не совпадает с mandate.');
        }
    }

    /** @param array<string,mixed> $payment @param array<string,mixed> $attempt */
    private function verifyPayment(array $payment, array $attempt): void
    {
        $id = $this->providerObjectId($payment, 'payment');
        if (isset($attempt['provider_payment_id']) && trim((string) $attempt['provider_payment_id']) !== ''
            && $id !== (string) $attempt['provider_payment_id']
        ) {
            throw new WebhookPermanentFailure('ID recurring payment не совпадает с попыткой.');
        }
        $metadata = $payment['metadata'] ?? null;
        $amount = $payment['amount'] ?? null;
        if (!is_array($metadata) || (string) ($metadata['recurring_attempt_id'] ?? '') !== (string) $attempt['id'] || !is_array($amount)) {
            throw new WebhookPermanentFailure('Metadata recurring payment не совпадает с попыткой.');
        }
        if (!isset($amount['value']) || !is_numeric($amount['value'])
            || abs((float) $amount['value'] - (float) $attempt['expected_amount']) > 0.001
            || strtoupper((string) ($amount['currency'] ?? '')) !== strtoupper((string) $attempt['currency'])
        ) {
            throw new WebhookPermanentFailure('Сумма или валюта recurring payment не совпадает с попыткой.');
        }
        if (!in_array((string) ($payment['status'] ?? ''), ['pending', 'succeeded', 'canceled'], true)) {
            throw new WebhookPermanentFailure('ЮKassa вернула неизвестный recurring payment state.');
        }
    }

    /** @param array<string,mixed> $refund @param array<string,mixed> $attempt */
    private function verifyRefund(array $refund, array $attempt, string $refundId): void
    {
        if ($this->providerObjectId($refund, 'refund') !== $refundId
            || (string) ($refund['status'] ?? '') !== 'succeeded'
            || (string) ($refund['payment_id'] ?? '') !== (string) $attempt['provider_payment_id']
            || !is_array($refund['amount'] ?? null)
            || !isset($refund['amount']['value'])
            || !is_numeric($refund['amount']['value'])
            || (float) $refund['amount']['value'] <= 0
            || (float) $refund['amount']['value'] - (float) $attempt['expected_amount'] > 0.001
            || strtoupper((string) ($refund['amount']['currency'] ?? '')) !== strtoupper((string) $attempt['currency'])
        ) {
            throw new WebhookPermanentFailure('Подтверждённый возврат ЮKassa не совпадает с recurring payment.');
        }
    }

    /** @param array<string,mixed> $payload */
    private function providerReference(array $payload): string
    {
        return $this->providerObjectId($payload, 'payment method');
    }

    /** @param array<string,mixed> $payload */
    private function providerObjectId(array $payload, string $kind): string
    {
        $id = $payload['id'] ?? null;
        if (!is_scalar($id) || preg_match('/^[A-Za-z0-9_-]{1,190}$/', (string) $id) !== 1) {
            throw new WebhookPermanentFailure('Некорректный ID ЮKassa ' . $kind . '.');
        }
        return (string) $id;
    }

    /** @return array<string,mixed> */
    private function verifiedPayload(array $lease): array
    {
        $payload = json_decode((string) ($lease['provider_payload'] ?? ''), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($payload)) {
            throw new RuntimeException('Сохранённый verified recurring payload повреждён.');
        }
        return $payload;
    }

    /** @param array<string,mixed> $payload */
    private function providerRevision(array $payload): string
    {
        foreach (['updated_at', 'captured_at', 'canceled_at', 'created_at', 'status'] as $field) {
            if (isset($payload[$field]) && is_scalar($payload[$field]) && trim((string) $payload[$field]) !== '') {
                return mb_substr((string) $payload[$field], 0, 190);
            }
        }
        return hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /** @param array<string,mixed> $payload @return array<string,mixed> */
    private function minimizePaymentMethod(array $payload): array
    {
        $safe = [];
        foreach (['id', 'status', 'saved', 'title', 'metadata', 'created_at', 'updated_at'] as $field) {
            if (array_key_exists($field, $payload)) {
                $safe[$field] = $payload[$field];
            }
        }
        return $safe;
    }

    /** @param array<string,mixed> $payload @return array<string,mixed> */
    private function minimizeRefund(array $payload): array
    {
        $safe = [];
        foreach (['id', 'status', 'payment_id', 'amount', 'created_at', 'updated_at'] as $field) {
            if (array_key_exists($field, $payload)) {
                $safe[$field] = $payload[$field];
            }
        }
        return $safe;
    }

    private function retryDelay(int $completedAttemptNumber): int
    {
        $configured = Config::get('recurring.retry_backoff_seconds', [3600, 21600, 86400]);
        $values = is_array($configured) ? array_values(array_map('intval', $configured)) : [3600, 21600, 86400];
        $values = array_values(array_filter($values, static fn (int $value): bool => $value > 0));
        if ($values === []) {
            $values = [3600, 21600, 86400];
        }
        return min(604800, $values[min(count($values) - 1, max(0, $completedAttemptNumber - 1))]);
    }

    private function isRetryableReason(string $reason): bool
    {
        return in_array($reason, [
            'insufficient_funds',
            'general_decline',
            'issuer_unavailable',
            'payment_method_limit_exceeded',
            'temporarily_unavailable',
        ], true);
    }

    private function assertPilotEnabled(): void
    {
        if (!(bool) Config::get('recurring.enabled', false)) {
            throw new RuntimeException('Pilot автопродления отключён.');
        }
        if (!(bool) Config::get('recurring.zero_amount_binding_enabled', false)) {
            throw new RuntimeException('Привязка способа оплаты не подтверждена для production-магазина ЮKassa.');
        }
        if (strtolower((string) Config::get('recurring.provider', self::PROVIDER)) !== self::PROVIDER) {
            throw new RuntimeException('Pilot поддерживает только ЮKassa.');
        }
    }

    private function now(): string
    {
        return date('Y-m-d H:i:s', (int) ($this->clock)());
    }

    private function after(int $seconds): string
    {
        return date('Y-m-d H:i:s', (int) ($this->clock)() + $seconds);
    }

    private function plusDays(string $dateTime, int $days): string
    {
        $base = strtotime($dateTime);
        if ($base === false) {
            throw new RuntimeException('Некорректная дата renewal policy.');
        }
        return date('Y-m-d H:i:s', $base + ($days * 86400));
    }

    private function normalizeProviderTime(string $value): string
    {
        $timestamp = strtotime($value);
        return date('Y-m-d H:i:s', $timestamp !== false ? $timestamp : (int) ($this->clock)());
    }

    private function injectFault(string $point): void
    {
        if ($this->faultInjector !== null) {
            ($this->faultInjector)($point);
        }
    }

    private static function safeReason(string $reason): string
    {
        return match ($reason) {
            'insufficient_funds' => 'недостаточно средств',
            'general_decline' => 'банк отклонил платёж',
            'issuer_unavailable', 'temporarily_unavailable' => 'банк временно недоступен',
            'payment_method_limit_exceeded' => 'превышен лимит способа оплаты',
            'provider_canceled' => 'платёж отменён провайдером',
            default => 'платёж не выполнен',
        };
    }
}
