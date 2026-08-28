<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Payment;

use InvalidArgumentException;

/**
 * T14 defines the vocabulary and legal transitions only. It deliberately does
 * not execute provider refunds, entitlement changes or referral reversals.
 */
final class FinancialStateModel
{
    public const RECONCILIATION = 'reconciliation';
    public const REFUND = 'refund';
    public const CHARGEBACK = 'chargeback';
    public const REFERRAL_REVERSAL = 'referral_reversal';

    public const RECONCILIATION_NOT_CHECKED = 'not_checked';
    public const RECONCILIATION_MATCHED = 'matched';
    public const RECONCILIATION_DISCREPANCY = 'discrepancy';
    public const RECONCILIATION_RESOLVED = 'resolved';

    public const REFUND_NONE = 'none';
    public const REFUND_REQUESTED = 'requested';
    public const REFUND_PENDING = 'pending';
    public const REFUND_PARTIAL = 'partially_refunded';
    public const REFUND_FULL = 'refunded';
    public const REFUND_REJECTED = 'rejected';
    public const REFUND_FAILED = 'failed';
    public const REFUND_CANCELED = 'canceled';

    public const CHARGEBACK_NONE = 'none';
    public const CHARGEBACK_OPENED = 'opened';
    public const CHARGEBACK_WON = 'won';
    public const CHARGEBACK_LOST = 'lost';

    public const REFERRAL_REVERSAL_NOT_REQUIRED = 'not_required';
    public const REFERRAL_REVERSAL_REQUIRED = 'required';
    public const REFERRAL_REVERSAL_PENDING = 'pending';
    public const REFERRAL_REVERSAL_REVERSED = 'reversed';
    public const REFERRAL_REVERSAL_FAILED = 'failed';

    /** @var array<string,array<string,list<string>>> */
    private const TRANSITIONS = [
        self::RECONCILIATION => [
            self::RECONCILIATION_NOT_CHECKED => [self::RECONCILIATION_MATCHED, self::RECONCILIATION_DISCREPANCY],
            self::RECONCILIATION_MATCHED => [self::RECONCILIATION_DISCREPANCY],
            self::RECONCILIATION_DISCREPANCY => [self::RECONCILIATION_MATCHED, self::RECONCILIATION_RESOLVED],
            self::RECONCILIATION_RESOLVED => [self::RECONCILIATION_MATCHED, self::RECONCILIATION_DISCREPANCY],
        ],
        self::REFUND => [
            self::REFUND_NONE => [self::REFUND_REQUESTED],
            self::REFUND_REQUESTED => [self::REFUND_PENDING, self::REFUND_REJECTED, self::REFUND_CANCELED],
            self::REFUND_PENDING => [self::REFUND_PARTIAL, self::REFUND_FULL, self::REFUND_FAILED],
            self::REFUND_PARTIAL => [self::REFUND_PENDING, self::REFUND_FULL],
            self::REFUND_FAILED => [self::REFUND_PENDING, self::REFUND_CANCELED],
            self::REFUND_REJECTED => [self::REFUND_REQUESTED],
            self::REFUND_CANCELED => [self::REFUND_REQUESTED],
            self::REFUND_FULL => [],
        ],
        self::CHARGEBACK => [
            self::CHARGEBACK_NONE => [self::CHARGEBACK_OPENED],
            self::CHARGEBACK_OPENED => [self::CHARGEBACK_WON, self::CHARGEBACK_LOST],
            self::CHARGEBACK_WON => [],
            self::CHARGEBACK_LOST => [],
        ],
        self::REFERRAL_REVERSAL => [
            self::REFERRAL_REVERSAL_NOT_REQUIRED => [self::REFERRAL_REVERSAL_REQUIRED],
            self::REFERRAL_REVERSAL_REQUIRED => [self::REFERRAL_REVERSAL_PENDING],
            self::REFERRAL_REVERSAL_PENDING => [self::REFERRAL_REVERSAL_REVERSED, self::REFERRAL_REVERSAL_FAILED],
            self::REFERRAL_REVERSAL_FAILED => [self::REFERRAL_REVERSAL_PENDING],
            self::REFERRAL_REVERSAL_REVERSED => [],
        ],
    ];

    public static function canTransition(string $workflow, string $from, string $to): bool
    {
        return in_array($to, self::TRANSITIONS[$workflow][$from] ?? [], true);
    }

    public static function assertTransition(string $workflow, string $from, string $to): void
    {
        if (!self::canTransition($workflow, $from, $to)) {
            throw new InvalidArgumentException('Недопустимый переход финансового состояния.');
        }
    }
}
