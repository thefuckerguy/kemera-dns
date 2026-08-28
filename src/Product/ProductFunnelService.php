<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Product;

use PDO;
use Vpn\Cabinet\Core\Database;

final class ProductFunnelService
{
    /** @return array<string,mixed> */
    public function summary(int $days = 30): array
    {
        $days = in_array($days, [7, 30, 60, 90], true) ? $days : 30;
        $from = Database::after('-' . $days . ' days');
        $to = Database::now();
        $events = array_keys(ProductEventTaxonomy::ADMIN_FUNNEL);
        $placeholders = implode(',', array_fill(0, count($events), '?'));
        $stmt = Database::connection()->prepare(
            'SELECT e.user_id,e.event_name,MIN(e.occurred_at) occurred_at
             FROM product_events e
             JOIN (
                SELECT user_id,MIN(occurred_at) registered_at
                FROM product_events
                WHERE event_name=? AND occurred_at>=? AND occurred_at<=? AND origin<>"admin"
                GROUP BY user_id
             ) cohort ON cohort.user_id=e.user_id
             WHERE e.event_name IN (' . $placeholders . ') AND e.occurred_at>=cohort.registered_at AND e.occurred_at<=? AND e.origin<>"admin"
             GROUP BY e.user_id,e.event_name ORDER BY e.user_id'
        );
        $stmt->execute([ProductEventTaxonomy::REGISTERED, $from, $to, ...$events, $to]);
        $byUser = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $byUser[(int) $row['user_id']][(string) $row['event_name']] = (string) $row['occurred_at'];
        }

        $counts = array_fill_keys($events, 0);
        $activationSeconds = [];
        foreach ($byUser as $journey) {
            $previous = null;
            foreach ($events as $event) {
                $at = $journey[$event] ?? null;
                if ($at === null || ($previous !== null && strtotime($at) < strtotime($previous))) {
                    break;
                }
                $counts[$event]++;
                $previous = $at;
            }
            if (isset($journey[ProductEventTaxonomy::PAID], $journey[ProductEventTaxonomy::FIRST_CONNECTION])) {
                $seconds = strtotime($journey[ProductEventTaxonomy::FIRST_CONNECTION]) - strtotime($journey[ProductEventTaxonomy::PAID]);
                if ($seconds >= 0) {
                    $activationSeconds[] = $seconds;
                }
            }
        }

        $stages = [];
        $previousCount = null;
        foreach (ProductEventTaxonomy::ADMIN_FUNNEL as $event => $label) {
            $count = (int) $counts[$event];
            $stages[] = [
                'event' => $event,
                'label' => $label,
                'count' => $count,
                'conversion_from_previous' => $previousCount === null || $previousCount === 0
                    ? null
                    : round($count / $previousCount * 100, 1),
                'dropoff' => $previousCount === null ? 0 : max(0, $previousCount - $count),
            ];
            $previousCount = $count;
        }

        $onboarding = [];
        foreach ([
            ProductEventTaxonomy::ONBOARDING_STARTED,
            ProductEventTaxonomy::ONBOARDING_CLIENT_SELECTED,
            ProductEventTaxonomy::ONBOARDING_INSTRUCTION_OPENED,
            ProductEventTaxonomy::SUBSCRIPTION_PAGE_OPENED,
            ProductEventTaxonomy::CONFIG_IMPORTED,
            ProductEventTaxonomy::FIRST_CONNECTION,
        ] as $event) {
            $count = Database::connection()->prepare(
                'SELECT COUNT(DISTINCT user_id) FROM product_events WHERE event_name=? AND occurred_at>=? AND occurred_at<=? AND origin<>"admin"'
            );
            $count->execute([$event, $from, $to]);
            $onboarding[$event] = (int) $count->fetchColumn();
        }

        sort($activationSeconds);
        $median = null;
        $size = count($activationSeconds);
        if ($size > 0) {
            $middle = intdiv($size, 2);
            $median = $size % 2 === 1
                ? $activationSeconds[$middle]
                : (int) round(($activationSeconds[$middle - 1] + $activationSeconds[$middle]) / 2);
        }
        $followUps = Database::connection()->query(
            'SELECT status,COUNT(*) total FROM activation_followups GROUP BY status'
        )->fetchAll(PDO::FETCH_KEY_PAIR);
        $assisted = (int) Database::connection()->query(
            'SELECT COUNT(*) FROM activation_followups f
             WHERE EXISTS (
                SELECT 1 FROM product_events e
                WHERE e.event_name="FIRST_CONNECTION" AND e.subject_type="subscription" AND e.subject_id=f.subscription_id AND e.occurred_at>=f.created_at
             )'
        )->fetchColumn();

        return [
            'days' => $days,
            'from' => $from,
            'to' => $to,
            'stages' => $stages,
            'onboarding' => $onboarding,
            'median_paid_to_first_seconds' => $median,
            'followups' => [
                'open' => (int) ($followUps[ActivationFollowUpService::OPEN] ?? 0),
                'resolved' => (int) ($followUps[ActivationFollowUpService::RESOLVED] ?? 0),
                'suppressed' => (int) ($followUps[ActivationFollowUpService::SUPPRESSED] ?? 0),
                'assisted' => $assisted,
            ],
        ];
    }
}
