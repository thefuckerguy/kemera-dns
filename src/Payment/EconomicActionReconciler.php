<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Payment;

use PDO;
use Vpn\Cabinet\Core\Database;

final class EconomicActionReconciler
{
    public function __construct(private readonly EconomicActionService $actions = new EconomicActionService())
    {
    }

    /** @return array{repaired:int,pending_applied:int,outbox_processed:int,paid_without_entitlement:int} */
    public function run(int $limit = 100): array
    {
        $limit = max(1, min(500, $limit));
        $repaired = $this->repairPaidSources($limit);
        $pendingApplied = 0;
        foreach ($this->actions->pendingActions($limit) as $action) {
            $this->actions->apply(
                (string) $action['action_id'],
                (string) $action['source_type'],
                (string) $action['source_order_id'],
                (int) $action['subscription_id'],
                (string) $action['delta_type'],
                (int) $action['delta_value'],
            );
            $pendingApplied++;
        }
        $outboxProcessed = $this->actions->processPending($limit);
        Database::connection()->exec(
            'UPDATE promo_redemptions
             SET status="active",error_message=NULL
             WHERE economic_action_id IS NOT NULL
               AND status<>"active"
               AND EXISTS (
                   SELECT 1 FROM economic_action_outbox o
                   WHERE o.action_id=promo_redemptions.economic_action_id AND o.status="done"
               )'
        );
        return [
            'repaired' => $repaired,
            'pending_applied' => $pendingApplied,
            'outbox_processed' => $outboxProcessed,
            'paid_without_entitlement' => $this->paidWithoutEntitlementCount(),
        ];
    }

    public function paidWithoutEntitlementCount(): int
    {
        $pdo = Database::connection();
        $total = 0;
        foreach ([
            'SELECT COUNT(*) FROM device_upgrade_orders s LEFT JOIN economic_actions a ON a.action_id=s.economic_action_id WHERE s.status="paid" AND s.economic_action_id IS NOT NULL AND (a.action_id IS NULL OR a.status<>"applied")',
            'SELECT COUNT(*) FROM traffic_addon_orders s LEFT JOIN economic_actions a ON a.action_id=s.economic_action_id WHERE s.status="paid" AND s.addon_type="traffic" AND s.economic_action_id IS NOT NULL AND (a.action_id IS NULL OR a.status<>"applied")',
            'SELECT COUNT(*) FROM subscription_renewal_orders s LEFT JOIN economic_actions a ON a.action_id=s.economic_action_id WHERE s.status="paid" AND s.economic_action_id IS NOT NULL AND (a.action_id IS NULL OR a.status<>"applied")',
            'SELECT COUNT(*) FROM promo_redemptions s LEFT JOIN economic_actions a ON a.action_id=s.economic_action_id WHERE s.economic_action_id IS NOT NULL AND (a.action_id IS NULL OR a.status<>"applied")',
        ] as $sql) {
            $total += (int) $pdo->query($sql)->fetchColumn();
        }
        return $total;
    }

    private function repairPaidSources(int $limit): int
    {
        $repaired = 0;
        $pdo = Database::connection();
        $sources = [
            [
                'sql' => 'SELECT public_id source_order_id,economic_action_id action_id,subscription_id,quantity delta_value FROM device_upgrade_orders s WHERE status="paid" AND economic_action_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM economic_actions a WHERE a.action_id=s.economic_action_id) ORDER BY created_at LIMIT ' . $limit,
                'source' => EconomicActionService::SOURCE_DEVICE_UPGRADE,
                'delta' => EconomicActionService::DELTA_DEVICE_LIMIT,
            ],
            [
                'sql' => 'SELECT public_id source_order_id,economic_action_id action_id,subscription_id,(unit_gb*quantity) delta_value FROM traffic_addon_orders s WHERE status="paid" AND addon_type="traffic" AND economic_action_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM economic_actions a WHERE a.action_id=s.economic_action_id) ORDER BY created_at LIMIT ' . $limit,
                'source' => EconomicActionService::SOURCE_TRAFFIC_ADDON,
                'delta' => EconomicActionService::DELTA_TRAFFIC_GB,
            ],
            [
                'sql' => 'SELECT public_id source_order_id,economic_action_id action_id,subscription_id,duration_days delta_value FROM subscription_renewal_orders s WHERE status="paid" AND economic_action_id IS NOT NULL AND subscription_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM economic_actions a WHERE a.action_id=s.economic_action_id) ORDER BY created_at LIMIT ' . $limit,
                'source' => EconomicActionService::SOURCE_RENEWAL,
                'delta' => EconomicActionService::DELTA_EXPIRES_DAYS,
            ],
            [
                'sql' => 'SELECT CAST(r.order_id AS CHAR) source_order_id,r.economic_action_id action_id,r.subscription_id,c.duration_days delta_value FROM promo_redemptions r JOIN promo_codes c ON c.code=r.promo_code WHERE r.economic_action_id IS NOT NULL AND r.subscription_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM economic_actions a WHERE a.action_id=r.economic_action_id) ORDER BY r.redeemed_at LIMIT ' . $limit,
                'source' => EconomicActionService::SOURCE_PROMO,
                'delta' => EconomicActionService::DELTA_EXPIRES_DAYS,
            ],
        ];
        foreach ($sources as $source) {
            foreach ($pdo->query($source['sql'])->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $this->actions->apply(
                    (string) $row['action_id'],
                    (string) $source['source'],
                    (string) $row['source_order_id'],
                    (int) $row['subscription_id'],
                    (string) $source['delta'],
                    (int) $row['delta_value'],
                );
                $repaired++;
            }
        }
        return $repaired;
    }
}
