<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Payment;

use DateTimeImmutable;
use PDO;
use RuntimeException;
use Vpn\Cabinet\Core\Database;

final class FinanceMetricsService
{
    /**
     * A payable operation contributes to gross metrics only after it reaches
     * status=paid and has a paid_at inside the requested period. Stored amount
     * is gross before provider fees; currencies are never converted or merged.
     *
     * @var array<string,array{table:string,label:string}>
     */
    public const PAYABLE_KINDS = [
        'purchase' => ['table' => 'orders', 'label' => 'Покупка тарифа'],
        'subscription_renewal' => ['table' => 'subscription_renewal_orders', 'label' => 'Продление'],
        'device_upgrade' => ['table' => 'device_upgrade_orders', 'label' => 'Расширение устройств'],
        'traffic_addon' => ['table' => 'traffic_addon_orders', 'label' => 'Трафик или сброс'],
        'catalog' => ['table' => 'catalog_orders', 'label' => 'Каталог'],
        'recurring_renewal' => ['table' => 'renewal_attempts', 'label' => 'Автопродление'],
    ];

    public function __construct(private readonly ?PDO $pdo = null)
    {
    }

    /**
     * @return array{
     *   operation_count:int,
     *   currencies:list<array{currency:string,operation_count:int,gross_amount:float}>,
     *   kinds:array<string,array{kind:string,label:string,operation_count:int,currencies:list<array{currency:string,operation_count:int,gross_amount:float}>}>
     * }
     */
    public function paidSince(string $since): array
    {
        $this->assertTimestamp($since);
        [$union, $parameters] = $this->paidUnion($since);
        $pdo = $this->connection();

        $totals = $pdo->prepare(
            'SELECT currency,COUNT(*) operation_count,COALESCE(SUM(amount),0) gross_amount
             FROM (' . $union . ') payable_operations
             GROUP BY currency ORDER BY currency'
        );
        $totals->execute($parameters);
        $currencies = array_map([$this, 'normalizeAggregate'], $totals->fetchAll(PDO::FETCH_ASSOC));

        $byKind = $pdo->prepare(
            'SELECT kind,currency,COUNT(*) operation_count,COALESCE(SUM(amount),0) gross_amount
             FROM (' . $union . ') payable_operations
             GROUP BY kind,currency ORDER BY kind,currency'
        );
        $byKind->execute($parameters);

        $kinds = [];
        foreach (self::PAYABLE_KINDS as $kind => $definition) {
            $kinds[$kind] = [
                'kind' => $kind,
                'label' => $definition['label'],
                'operation_count' => 0,
                'currencies' => [],
            ];
        }
        foreach ($byKind->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $kind = (string) $row['kind'];
            if (!isset($kinds[$kind])) {
                continue;
            }
            $aggregate = $this->normalizeAggregate($row);
            $kinds[$kind]['operation_count'] += $aggregate['operation_count'];
            $kinds[$kind]['currencies'][] = $aggregate;
        }

        return [
            'operation_count' => array_sum(array_column($currencies, 'operation_count')),
            'currencies' => $currencies,
            'kinds' => $kinds,
        ];
    }

    /** @return list<array<string,mixed>> */
    public function recent(int $limit = 10): array
    {
        $limit = max(1, min(50, $limit));
        $sql = <<<'SQL'
SELECT * FROM (
    SELECT 'purchase' kind,o.public_id,u.id user_id,u.telegram_id,u.username,p.name item_name,o.provider,o.amount,o.currency,o.status,o.paid_at,o.created_at
    FROM orders o JOIN users u ON u.id=o.user_id JOIN plans p ON p.id=o.plan_id
    WHERE COALESCE(o.provider_payload,'') NOT LIKE '%legacy_import%'
    UNION ALL
    SELECT 'subscription_renewal',o.public_id,u.id,u.telegram_id,u.username,p.name,o.provider,o.amount,o.currency,o.status,o.paid_at,o.created_at
    FROM subscription_renewal_orders o JOIN users u ON u.id=o.user_id JOIN plans p ON p.id=o.plan_id
    UNION ALL
    SELECT 'device_upgrade',o.public_id,u.id,u.telegram_id,u.username,p.name,o.provider,o.amount,o.currency,o.status,o.paid_at,o.created_at
    FROM device_upgrade_orders o JOIN users u ON u.id=o.user_id JOIN subscriptions s ON s.id=o.subscription_id JOIN plans p ON p.id=s.plan_id
    UNION ALL
    SELECT 'traffic_addon',o.public_id,u.id,u.telegram_id,u.username,p.name,o.provider,o.amount,o.currency,o.status,o.paid_at,o.created_at
    FROM traffic_addon_orders o JOIN users u ON u.id=o.user_id JOIN plans p ON p.id=o.plan_id
    UNION ALL
    SELECT 'catalog',o.public_id,u.id,u.telegram_id,u.username,p.name,o.provider,o.amount,o.currency,o.status,o.paid_at,o.created_at
    FROM catalog_orders o JOIN users u ON u.id=o.user_id JOIN catalog_products p ON p.code=o.product_code
    UNION ALL
    SELECT 'recurring_renewal',a.id,u.id,u.telegram_id,u.username,p.name,a.provider,a.expected_amount,a.currency,
           LOWER(a.state),a.succeeded_at,a.created_at
    FROM renewal_attempts a JOIN subscriptions s ON s.id=a.subscription_id JOIN users u ON u.id=s.user_id JOIN plans p ON p.id=s.plan_id
) payable_operations
ORDER BY created_at DESC
LIMIT :limit
SQL;
        $stmt = $this->connection()->prepare($sql);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $kind = (string) $row['kind'];
            $row['kind_label'] = self::PAYABLE_KINDS[$kind]['label'] ?? $kind;
            $row['currency'] = $this->normalizeCurrency((string) $row['currency']);
        }
        unset($row);
        return $rows;
    }

    /** @return array{0:string,1:list<string>} */
    private function paidUnion(string $since): array
    {
        $parts = [];
        $parameters = [];
        foreach (self::PAYABLE_KINDS as $kind => $definition) {
            // Table and kind are closed constants above, never request input.
            if ($kind === 'recurring_renewal') {
                $parts[] = "SELECT 'recurring_renewal' kind,"
                    . "CASE WHEN TRIM(currency)='' THEN 'UNKNOWN' ELSE UPPER(TRIM(currency)) END currency,expected_amount amount "
                    . "FROM renewal_attempts WHERE state='SUCCEEDED' AND succeeded_at>=?";
            } else {
                $parts[] = "SELECT '" . $kind . "' kind,"
                    . "CASE WHEN TRIM(currency)='' THEN 'UNKNOWN' ELSE UPPER(TRIM(currency)) END currency,amount "
                    . 'FROM ' . $definition['table'] . " WHERE status='paid' AND paid_at>=?";
            }
            $parameters[] = $since;
        }
        return [implode(' UNION ALL ', $parts), $parameters];
    }

    /** @param array<string,mixed> $row @return array{currency:string,operation_count:int,gross_amount:float} */
    private function normalizeAggregate(array $row): array
    {
        return [
            'currency' => $this->normalizeCurrency((string) ($row['currency'] ?? '')),
            'operation_count' => (int) ($row['operation_count'] ?? 0),
            'gross_amount' => (float) ($row['gross_amount'] ?? 0),
        ];
    }

    private function normalizeCurrency(string $currency): string
    {
        $currency = strtoupper(trim($currency));
        return $currency !== '' ? mb_substr($currency, 0, 16) : 'UNKNOWN';
    }

    private function assertTimestamp(string $timestamp): void
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $timestamp);
        $errors = DateTimeImmutable::getLastErrors();
        if (
            $parsed === false
            || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $parsed->format('Y-m-d H:i:s') !== $timestamp
        ) {
            throw new RuntimeException('Некорректная граница финансового периода.');
        }
    }

    private function connection(): PDO
    {
        return $this->pdo ?? Database::connection();
    }
}
