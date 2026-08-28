<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Payment;

use RuntimeException;

final class FinanceCsvExporter
{
    public const HEADERS = [
        'operation_id',
        'operation_type',
        'user_id',
        'telegram_id',
        'username',
        'source_table',
        'source_order_id',
        'subscription_id',
        'ticket_id',
        'provider',
        'external_reference',
        'currency',
        'gross',
        'discount',
        'referral_component',
        'status',
        'created_at',
        'paid_at',
        'canceled_at',
        'refunded_at',
        'reconciliation_status',
        'refund_status',
        'chargeback_status',
        'referral_reversal_status',
    ];

    /** @param resource $stream @param iterable<array<string,mixed>> $rows */
    public function write($stream, iterable $rows): int
    {
        if (!is_resource($stream)) {
            throw new RuntimeException('CSV stream недоступен.');
        }
        if (fwrite($stream, "\xEF\xBB\xBF") === false || fputcsv($stream, self::HEADERS, ',', '"', '') === false) {
            throw new RuntimeException('Не удалось начать CSV export.');
        }
        $count = 0;
        foreach ($rows as $row) {
            $user = (array) ($row['user'] ?? []);
            $source = (array) ($row['source_order'] ?? []);
            $values = [
                $row['operation_id'] ?? '',
                $row['operation_type'] ?? '',
                $user['id'] ?? '',
                $user['telegram_id'] ?? '',
                $user['username'] ?? '',
                $source['table'] ?? '',
                $source['id'] ?? '',
                $source['subscription_id'] ?? '',
                $source['ticket_id'] ?? '',
                $row['provider'] ?? '',
                $row['external_reference'] ?? '',
                $row['currency'] ?? '',
                $row['gross'] ?? '',
                $row['discount'] ?? '',
                $row['referral_component'] ?? '',
                $row['status'] ?? '',
                $row['created_at'] ?? '',
                $row['paid_at'] ?? '',
                $row['canceled_at'] ?? '',
                $row['refunded_at'] ?? '',
                $row['reconciliation_status'] ?? '',
                $row['refund_status'] ?? '',
                $row['chargeback_status'] ?? '',
                $row['referral_reversal_status'] ?? '',
            ];
            $values = array_map([self::class, 'safeCell'], $values);
            if (fputcsv($stream, $values, ',', '"', '') === false) {
                throw new RuntimeException('Не удалось записать CSV export.');
            }
            $count++;
        }
        return $count;
    }

    public static function safeCell(mixed $value): string
    {
        $value = str_replace("\0", '', (string) ($value ?? ''));
        if (preg_match('/^[\x00-\x20]*[=+\-@]/u', $value) === 1) {
            return "'" . $value;
        }
        return $value;
    }
}
