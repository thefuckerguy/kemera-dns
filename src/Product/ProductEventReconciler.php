<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Product;

use PDO;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;

final class ProductEventReconciler
{
    public function __construct(private readonly ProductEventService $events = new ProductEventService())
    {
    }

    /** @return array{recorded:int,pruned:int} */
    public function run(?int $limit = null): array
    {
        $limit = max(1, min(1000, $limit ?? (int) Config::get('activation.reconcile_limit', 200)));
        $recorded = 0;

        $users = Database::connection()->query(
            'SELECT u.id,u.created_at,CASE WHEN ea.user_id IS NULL THEN "telegram" ELSE "web" END event_origin
             FROM users u LEFT JOIN email_accounts ea ON ea.user_id=u.id
             WHERE NOT EXISTS (
                 SELECT 1 FROM product_events e WHERE e.event_name="REGISTERED" AND e.subject_type="user" AND e.subject_id=u.id
             ) ORDER BY u.id LIMIT ' . $limit
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($users as $user) {
            $recorded += $this->events->recordSafely(
                ProductEventTaxonomy::REGISTERED,
                (int) $user['id'],
                'user',
                (int) $user['id'],
                (string) $user['event_origin'],
                [],
                (string) $user['created_at'],
            ) ? 1 : 0;
        }

        $verified = Database::connection()->query(
            'SELECT id,email_verified_at FROM users
             WHERE email_verified_at IS NOT NULL AND NOT EXISTS (
                 SELECT 1 FROM product_events e WHERE e.event_name="EMAIL_VERIFIED" AND e.subject_type="user" AND e.subject_id=users.id
             ) ORDER BY id LIMIT ' . $limit
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($verified as $user) {
            $recorded += $this->events->recordSafely(
                ProductEventTaxonomy::EMAIL_VERIFIED,
                (int) $user['id'],
                'user',
                (int) $user['id'],
                'web',
                [],
                (string) $user['email_verified_at'],
            ) ? 1 : 0;
        }

        $orderFilter = "COALESCE(o.provider_payload,'') NOT LIKE '%\"manual\":true%' AND COALESCE(o.provider_payload,'') NOT LIKE '%legacy_import%'";
        $recorded += $this->projectOrders(ProductEventTaxonomy::CHECKOUT_STARTED, $orderFilter, '', 'created_at', $limit);
        $recorded += $this->projectOrders(
            ProductEventTaxonomy::PAYMENT_CREATED,
            $orderFilter,
            ' AND o.status IN ("pending","paid")',
            'created_at',
            $limit,
        );
        $recorded += $this->projectOrders(
            ProductEventTaxonomy::PAID,
            $orderFilter,
            ' AND o.status="paid" AND o.paid_at IS NOT NULL',
            'paid_at',
            $limit,
        );

        $subscriptions = Database::connection()->query(
            'SELECT s.id,s.created_at,s.provisioned_at,s.status
             FROM subscriptions s JOIN orders o ON o.id=s.source_order_id
             WHERE ' . $orderFilter . ' AND (
                NOT EXISTS (SELECT 1 FROM product_events e WHERE e.event_name="PROVISIONING_STARTED" AND e.subject_type="subscription" AND e.subject_id=s.id)
                OR (s.provisioned_at IS NOT NULL AND NOT EXISTS (SELECT 1 FROM product_events e WHERE e.event_name="PROVISIONED" AND e.subject_type="subscription" AND e.subject_id=s.id))
             ) ORDER BY s.id LIMIT ' . $limit
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($subscriptions as $subscription) {
            $recorded += $this->events->recordForSubscriptionSafely(
                ProductEventTaxonomy::PROVISIONING_STARTED,
                (int) $subscription['id'],
                'reconciled',
                [],
                (string) $subscription['created_at'],
            ) ? 1 : 0;
            if (!empty($subscription['provisioned_at']) && (string) $subscription['status'] === 'active') {
                $recorded += $this->events->recordForSubscriptionSafely(
                    ProductEventTaxonomy::PROVISIONED,
                    (int) $subscription['id'],
                    'reconciled',
                    [],
                    (string) $subscription['provisioned_at'],
                ) ? 1 : 0;
            }
        }

        $connections = Database::connection()->query(
            'SELECT a.subscription_id,MIN(COALESCE(a.last_online_at,a.synced_at)) first_seen
             FROM vpn_connection_activity a
             WHERE (a.is_online=1 OR a.last_online_at IS NOT NULL OR a.upload_bytes>0 OR a.download_bytes>0 OR a.active_ip_count>0)
               AND NOT EXISTS (
                   SELECT 1 FROM product_events e WHERE e.event_name="FIRST_CONNECTION" AND e.subject_type="subscription" AND e.subject_id=a.subscription_id
               )
             GROUP BY a.subscription_id ORDER BY a.subscription_id LIMIT ' . $limit
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($connections as $connection) {
            $recorded += $this->events->recordForSubscriptionSafely(
                ProductEventTaxonomy::FIRST_CONNECTION,
                (int) $connection['subscription_id'],
                'reconciled',
                ['signal' => 'server_activity'],
                (string) $connection['first_seen'],
            ) ? 1 : 0;
        }

        $retentionDays = max(30, (int) Config::get('activation.event_retention_days', 400));
        $prune = Database::connection()->prepare('DELETE FROM product_events WHERE occurred_at<?');
        $prune->execute([Database::after('-' . $retentionDays . ' days')]);
        return ['recorded' => $recorded, 'pruned' => $prune->rowCount()];
    }

    private function projectOrders(
        string $event,
        string $baseFilter,
        string $extraFilter,
        string $timestampColumn,
        int $limit,
    ): int {
        $rows = Database::connection()->query(
            'SELECT o.id,o.' . $timestampColumn . ' occurred_at
             FROM orders o WHERE ' . $baseFilter . $extraFilter . '
               AND NOT EXISTS (
                   SELECT 1 FROM product_events e WHERE e.event_name=' . Database::connection()->quote($event) . ' AND e.subject_type="order" AND e.subject_id=o.id
               ) ORDER BY o.id LIMIT ' . $limit
        )->fetchAll(PDO::FETCH_ASSOC);
        $recorded = 0;
        foreach ($rows as $row) {
            $recorded += $this->events->recordForOrderSafely(
                $event,
                (int) $row['id'],
                'reconciled',
                [],
                (string) $row['occurred_at'],
            ) ? 1 : 0;
        }
        return $recorded;
    }
}
