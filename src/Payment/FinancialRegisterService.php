<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Payment;

use DateTimeImmutable;
use DateTimeZone;
use Generator;
use InvalidArgumentException;
use PDO;
use Vpn\Cabinet\Core\Database;

final class FinancialRegisterService
{
    public const DEFAULT_PER_PAGE = 50;
    public const PER_PAGE_OPTIONS = [25, 50, 100];
    public const MAX_EXPORT_ROWS = 50000;

    public function __construct(private readonly ?PDO $pdo = null)
    {
    }

    /**
     * @param array<string,mixed> $input
     * @return array{
     *   rows:list<array<string,mixed>>,
     *   total:int,
     *   page:int,
     *   per_page:int,
     *   pages:int,
     *   filters:array<string,mixed>,
     *   totals:?array{currency:string,operation_count:int,gross:string,discount:string,referral_component:string}
     * }
     */
    public function paginate(array $input): array
    {
        $filters = $this->normalizeFilters($input);
        [$filteredSql, $parameters] = $this->filteredSql($filters);
        $count = $this->connection()->prepare('SELECT COUNT(*) FROM (' . $filteredSql . ') financial_operations');
        $count->execute($parameters);
        $total = (int) $count->fetchColumn();
        $pages = max(1, (int) ceil($total / $filters['per_page']));
        $page = min($filters['page'], $pages);
        $offset = ($page - 1) * $filters['per_page'];

        $sql = 'SELECT * FROM (' . $filteredSql . ') financial_operations '
            . 'ORDER BY created_at DESC,operation_type,source_order_id '
            . 'LIMIT ' . $filters['per_page'] . ' OFFSET ' . $offset;
        $stmt = $this->connection()->prepare($sql);
        $stmt->execute($parameters);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rows[] = $this->normalizeRow($row);
        }

        $totals = null;
        if ($filters['currency'] !== '') {
            $aggregate = $this->connection()->prepare(
                'SELECT COUNT(*) operation_count,COALESCE(SUM(gross_amount),0) gross,'
                . 'COALESCE(SUM(discount_amount),0) discount,'
                . 'COALESCE(SUM(referral_component),0) referral_component '
                . 'FROM (' . $filteredSql . ') financial_operations'
            );
            $aggregate->execute($parameters);
            $row = $aggregate->fetch(PDO::FETCH_ASSOC) ?: [];
            $totals = [
                'currency' => $filters['currency'],
                'operation_count' => (int) ($row['operation_count'] ?? 0),
                'gross' => $this->money($row['gross'] ?? 0),
                'discount' => $this->money($row['discount'] ?? 0),
                'referral_component' => $this->money($row['referral_component'] ?? 0),
            ];
        }

        $filters['page'] = $page;
        return [
            'rows' => $rows,
            'total' => $total,
            'page' => $page,
            'per_page' => $filters['per_page'],
            'pages' => $pages,
            'filters' => $filters,
            'totals' => $totals,
        ];
    }

    /** @param array<string,mixed> $input @return Generator<int,array<string,mixed>> */
    public function exportRows(array $input, int $limit = self::MAX_EXPORT_ROWS + 1): Generator
    {
        $filters = $this->normalizeFilters($input);
        [$filteredSql, $parameters] = $this->filteredSql($filters);
        $limit = max(1, min(self::MAX_EXPORT_ROWS + 1, $limit));
        $stmt = $this->connection()->prepare(
            'SELECT * FROM (' . $filteredSql . ') financial_operations '
            . 'ORDER BY created_at DESC,operation_type,source_order_id LIMIT ' . $limit
        );
        $stmt->execute($parameters);
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            yield $this->normalizeRow($row);
        }
    }

    /** @return array{providers:list<string>,statuses:list<string>,currencies:list<string>} */
    public function filterOptions(): array
    {
        $union = $this->unionSql();
        $options = [];
        foreach (['provider' => 'providers', 'status' => 'statuses', 'currency' => 'currencies'] as $column => $key) {
            $rows = $this->connection()->query(
                'SELECT DISTINCT ' . $column . ' FROM (' . $union . ') financial_operations '
                . 'WHERE ' . $column . ' IS NOT NULL AND TRIM(' . $column . ")<>'' ORDER BY " . $column
            )->fetchAll(PDO::FETCH_COLUMN);
            $options[$key] = array_values(array_map('strval', $rows));
        }
        return $options;
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public function normalizeFilters(array $input): array
    {
        $dateFrom = trim((string) ($input['date_from'] ?? ''));
        $dateTo = trim((string) ($input['date_to'] ?? ''));
        foreach (['date_from' => $dateFrom, 'date_to' => $dateTo] as $field => $date) {
            if ($date !== '' && !$this->validDate($date)) {
                throw new InvalidArgumentException('Некорректный фильтр даты: ' . $field . '.');
            }
        }
        if ($dateFrom !== '' && $dateTo !== '' && $dateFrom > $dateTo) {
            throw new InvalidArgumentException('Дата начала не может быть позже даты окончания.');
        }

        $type = strtolower(trim((string) ($input['type'] ?? '')));
        if ($type !== '' && !isset(FinanceMetricsService::PAYABLE_KINDS[$type])) {
            throw new InvalidArgumentException('Неизвестный тип финансовой операции.');
        }
        $provider = strtolower(trim((string) ($input['provider'] ?? '')));
        $status = strtolower(trim((string) ($input['status'] ?? '')));
        foreach (['provider' => $provider, 'status' => $status] as $field => $value) {
            if ($value !== '' && preg_match('/^[a-z0-9_.:-]{1,32}$/', $value) !== 1) {
                throw new InvalidArgumentException('Некорректный фильтр: ' . $field . '.');
            }
        }
        $currency = strtoupper(trim((string) ($input['currency'] ?? '')));
        if ($currency !== '' && preg_match('/^[A-Z0-9_.-]{1,16}$/', $currency) !== 1) {
            throw new InvalidArgumentException('Некорректный фильтр валюты.');
        }
        $perPage = (int) ($input['per_page'] ?? self::DEFAULT_PER_PAGE);
        if (!in_array($perPage, self::PER_PAGE_OPTIONS, true)) {
            $perPage = self::DEFAULT_PER_PAGE;
        }

        return [
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'user' => mb_substr(trim((string) ($input['user'] ?? '')), 0, 120),
            'provider' => $provider,
            'type' => $type,
            'status' => $status,
            'currency' => $currency,
            'external_id' => mb_substr(trim((string) ($input['external_id'] ?? '')), 0, 190),
            'page' => max(1, min(1000000, (int) ($input['page'] ?? 1))),
            'per_page' => $perPage,
        ];
    }

    /** @param array<string,mixed> $filters @return array{0:string,1:list<mixed>} */
    private function filteredSql(array $filters): array
    {
        $conditions = [];
        $parameters = [];
        if ($filters['date_from'] !== '') {
            $conditions[] = 'created_at>=?';
            $parameters[] = $filters['date_from'] . ' 00:00:00';
        }
        if ($filters['date_to'] !== '') {
            $conditions[] = 'created_at<?';
            $parameters[] = (new DateTimeImmutable($filters['date_to'] . ' 00:00:00'))->modify('+1 day')->format('Y-m-d H:i:s');
        }
        if ($filters['user'] !== '') {
            if (ctype_digit($filters['user'])) {
                $conditions[] = '(user_id=? OR telegram_id=?)';
                $parameters[] = (int) $filters['user'];
                $parameters[] = $filters['user'];
            } else {
                $needle = '%' . mb_strtolower($filters['user']) . '%';
                $conditions[] = '(LOWER(COALESCE(username,\'\')) LIKE ? OR LOWER(COALESCE(email,\'\')) LIKE ? '
                    . 'OR LOWER(COALESCE(first_name,\'\')) LIKE ? OR LOWER(COALESCE(last_name,\'\')) LIKE ?)';
                array_push($parameters, $needle, $needle, $needle, $needle);
            }
        }
        foreach (['provider', 'operation_type' => 'type', 'status', 'currency'] as $column => $filter) {
            if (is_int($column)) {
                $column = $filter;
            }
            if ($filters[$filter] !== '') {
                $conditions[] = $column . '=?';
                $parameters[] = $filters[$filter];
            }
        }
        if ($filters['external_id'] !== '') {
            $conditions[] = '(external_reference LIKE ? OR source_order_id LIKE ?)';
            $needle = '%' . $filters['external_id'] . '%';
            $parameters[] = $needle;
            $parameters[] = $needle;
        }
        $sql = $this->unionSql();
        if ($conditions !== []) {
            $sql = 'SELECT * FROM (' . $sql . ') unfiltered_financial_operations WHERE ' . implode(' AND ', $conditions);
        }
        return [$sql, $parameters];
    }

    private function unionSql(): string
    {
        return <<<'SQL'
SELECT 'purchase' operation_type,'orders' source_table,o.public_id source_order_id,o.id source_order_db_id,
       o.user_id,u.telegram_id,u.username,u.first_name,u.last_name,COALESCE(NULLIF(u.email,''),u.receipt_email) email,
       CASE
         WHEN COALESCE(o.provider_payload,'') LIKE '%"payment_method":"referral_balance"%' THEN 'referral_balance'
         WHEN COALESCE(o.provider_payload,'') LIKE '%"payment_method":"free"%' THEN 'free'
         WHEN COALESCE(o.provider_payload,'') LIKE '%"kind":"legacy_import"%' THEN 'legacy_import'
         WHEN COALESCE(o.provider_payload,'') LIKE '%"manual":true%' THEN 'manual'
         ELSE LOWER(TRIM(o.provider))
       END provider,
       o.external_id external_reference,CASE WHEN TRIM(o.currency)='' THEN 'UNKNOWN' ELSE UPPER(TRIM(o.currency)) END currency,
       o.amount gross_amount,0 discount_amount,
       CASE WHEN UPPER(TRIM(o.currency))='RUB' THEN COALESCE(rc.amount_rub,0) ELSE 0 END referral_component,
       o.status,o.created_at,o.paid_at,
       o.updated_at source_updated_at,o.provider_payload,p.name item_name,
       (SELECT MIN(s.id) FROM subscriptions s WHERE s.source_order_id=o.id) subscription_id,NULL ticket_id,o.error_message
FROM orders o JOIN users u ON u.id=o.user_id JOIN plans p ON p.id=o.plan_id
LEFT JOIN referral_commissions rc ON rc.order_id=o.id
UNION ALL
SELECT 'subscription_renewal','subscription_renewal_orders',o.public_id,o.public_id,
       o.user_id,u.telegram_id,u.username,u.first_name,u.last_name,COALESCE(NULLIF(u.email,''),u.receipt_email),
       LOWER(TRIM(o.provider)),o.external_id,CASE WHEN TRIM(o.currency)='' THEN 'UNKNOWN' ELSE UPPER(TRIM(o.currency)) END,
       o.amount,0,0,o.status,o.created_at,o.paid_at,NULL,o.provider_payload,p.name,o.subscription_id,NULL,o.error_message
FROM subscription_renewal_orders o JOIN users u ON u.id=o.user_id JOIN plans p ON p.id=o.plan_id
UNION ALL
SELECT 'device_upgrade','device_upgrade_orders',o.public_id,o.public_id,
       o.user_id,u.telegram_id,u.username,u.first_name,u.last_name,COALESCE(NULLIF(u.email,''),u.receipt_email),
       LOWER(TRIM(o.provider)),o.external_id,CASE WHEN TRIM(o.currency)='' THEN 'UNKNOWN' ELSE UPPER(TRIM(o.currency)) END,
       o.amount,0,0,o.status,o.created_at,o.paid_at,NULL,o.provider_payload,p.name,o.subscription_id,NULL,o.error_message
FROM device_upgrade_orders o JOIN users u ON u.id=o.user_id JOIN subscriptions s ON s.id=o.subscription_id JOIN plans p ON p.id=s.plan_id
UNION ALL
SELECT 'traffic_addon','traffic_addon_orders',o.public_id,o.public_id,
       o.user_id,u.telegram_id,u.username,u.first_name,u.last_name,COALESCE(NULLIF(u.email,''),u.receipt_email),
       LOWER(TRIM(o.provider)),o.external_id,CASE WHEN TRIM(o.currency)='' THEN 'UNKNOWN' ELSE UPPER(TRIM(o.currency)) END,
       o.amount,0,0,o.status,o.created_at,o.paid_at,NULL,o.provider_payload,p.name,o.subscription_id,NULL,o.error_message
FROM traffic_addon_orders o JOIN users u ON u.id=o.user_id JOIN plans p ON p.id=o.plan_id
UNION ALL
SELECT 'catalog','catalog_orders',o.public_id,o.public_id,
       o.user_id,u.telegram_id,u.username,u.first_name,u.last_name,COALESCE(NULLIF(u.email,''),u.receipt_email),
       LOWER(TRIM(o.provider)),o.external_id,CASE WHEN TRIM(o.currency)='' THEN 'UNKNOWN' ELSE UPPER(TRIM(o.currency)) END,
       o.amount,0,0,o.status,o.created_at,o.paid_at,NULL,o.provider_payload,p.name,NULL,o.ticket_id,o.error_message
FROM catalog_orders o JOIN users u ON u.id=o.user_id JOIN catalog_products p ON p.code=o.product_code
UNION ALL
SELECT 'recurring_renewal','renewal_attempts',a.id,a.id,
       s.user_id,u.telegram_id,u.username,u.first_name,u.last_name,COALESCE(NULLIF(u.email,''),u.receipt_email),
       LOWER(TRIM(a.provider)),a.provider_payment_id,CASE WHEN TRIM(a.currency)='' THEN 'UNKNOWN' ELSE UPPER(TRIM(a.currency)) END,
       a.expected_amount,0,0,
       CASE WHEN a.financial_state='REFUNDED' THEN 'refunded' WHEN a.financial_state='CHARGEBACK' THEN 'chargeback' ELSE LOWER(a.state) END,
       a.created_at,a.succeeded_at,
       (SELECT MAX(e.occurred_at) FROM recurring_financial_events e WHERE e.attempt_id=a.id),NULL,p.name,a.subscription_id,NULL,a.failure_code
FROM renewal_attempts a JOIN subscriptions s ON s.id=a.subscription_id JOIN users u ON u.id=s.user_id JOIN plans p ON p.id=s.plan_id
SQL;
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function normalizeRow(array $row): array
    {
        $status = strtolower((string) ($row['status'] ?? ''));
        $payload = json_decode((string) ($row['provider_payload'] ?? ''), true);
        $payload = is_array($payload) ? $payload : [];
        $canceledAt = null;
        $refundedAt = null;
        if ($status === 'canceled') {
            $canceledAt = $this->firstTimestamp([
                $payload['canceled_at'] ?? null,
                $payload['updated_at'] ?? null,
            ]);
        }
        if ($status === 'refunded') {
            $refund = is_array($payload['refund'] ?? null) ? $payload['refund'] : [];
            $refundedAt = $this->firstTimestamp([
                $payload['refunded_at'] ?? null,
                $refund['created_at'] ?? null,
                $row['source_updated_at'] ?? null,
            ]);
        }
        $referral = $this->money($row['referral_component'] ?? 0);
        $referralReversal = $status === 'refunded' && (float) $referral > 0
            ? FinancialStateModel::REFERRAL_REVERSAL_REQUIRED
            : FinancialStateModel::REFERRAL_REVERSAL_NOT_REQUIRED;
        $displayName = trim((string) ($row['first_name'] ?? '') . ' ' . (string) ($row['last_name'] ?? ''));
        if ($displayName === '') {
            $displayName = trim((string) ($row['username'] ?? ''));
        }

        return [
            'operation_id' => (string) $row['operation_type'] . ':' . (string) $row['source_order_id'],
            'operation_type' => (string) $row['operation_type'],
            'operation_type_label' => FinanceMetricsService::PAYABLE_KINDS[(string) $row['operation_type']]['label'] ?? (string) $row['operation_type'],
            'user' => [
                'id' => (int) $row['user_id'],
                'telegram_id' => (string) $row['telegram_id'],
                'username' => (string) ($row['username'] ?? ''),
                'email' => (string) ($row['email'] ?? ''),
                'display_name' => $displayName !== '' ? $displayName : 'Клиент #' . (int) $row['user_id'],
            ],
            'source_order' => [
                'table' => (string) $row['source_table'],
                'id' => (string) $row['source_order_id'],
                'db_id' => (string) $row['source_order_db_id'],
                'subscription_id' => isset($row['subscription_id']) ? (int) $row['subscription_id'] : null,
                'ticket_id' => isset($row['ticket_id']) ? (int) $row['ticket_id'] : null,
            ],
            'provider' => (string) $row['provider'],
            'external_reference' => (string) ($row['external_reference'] ?? ''),
            'currency' => (string) $row['currency'],
            'gross' => $this->money($row['gross_amount'] ?? 0),
            'discount' => $this->money($row['discount_amount'] ?? 0),
            'referral_component' => $referral,
            'status' => $status,
            'created_at' => (string) $row['created_at'],
            'paid_at' => $row['paid_at'] !== null ? (string) $row['paid_at'] : null,
            'canceled_at' => $canceledAt,
            'refunded_at' => $refundedAt,
            'reconciliation_status' => (string) ($row['source_table'] ?? '') === 'renewal_attempts'
                ? FinancialStateModel::RECONCILIATION_MATCHED
                : FinancialStateModel::RECONCILIATION_NOT_CHECKED,
            'refund_status' => $status === 'refunded' ? FinancialStateModel::REFUND_FULL : FinancialStateModel::REFUND_NONE,
            'chargeback_status' => $status === 'chargeback' ? FinancialStateModel::CHARGEBACK_LOST : FinancialStateModel::CHARGEBACK_NONE,
            'referral_reversal_status' => $referralReversal,
            'item_name' => (string) ($row['item_name'] ?? ''),
            'error_message' => (string) ($row['error_message'] ?? ''),
        ];
    }

    /** @param list<mixed> $values */
    private function firstTimestamp(array $values): ?string
    {
        foreach ($values as $value) {
            if (!is_scalar($value) || trim((string) $value) === '') {
                continue;
            }
            try {
                return (new DateTimeImmutable((string) $value))
                    ->setTimezone(new DateTimeZone(date_default_timezone_get()))
                    ->format('Y-m-d H:i:s');
            } catch (\Throwable) {
                continue;
            }
        }
        return null;
    }

    private function money(mixed $value): string
    {
        $formatted = number_format((float) $value, 8, '.', '');
        $formatted = rtrim(rtrim($formatted, '0'), '.');
        return $formatted !== '' && $formatted !== '-0' ? $formatted : '0';
    }

    private function validDate(string $date): bool
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        $errors = DateTimeImmutable::getLastErrors();
        return $parsed !== false
            && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))
            && $parsed->format('Y-m-d') === $date;
    }

    private function connection(): PDO
    {
        return $this->pdo ?? Database::connection();
    }
}
