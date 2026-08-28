<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Domain;

use PDO;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Core\StatusLabel;

final class CustomerContextService
{
    public function __construct(private readonly ?PDO $pdo = null)
    {
    }

    /** @return array{subscription:?array,payment:?array,events:list<array<string,string>>} */
    public function forTicket(array $ticket): array
    {
        $userId = (int) $ticket['user_id'];
        $subscription = $this->currentSubscription($userId);
        $payment = $subscription !== null
            ? $this->sourcePayment((int) $subscription['source_order_id'])
            : $this->latestPayment($userId);
        return [
            'subscription' => $subscription,
            'payment' => $payment,
            'events' => $this->events($userId, (int) $ticket['id']),
        ];
    }

    /** @return array<string,mixed>|null */
    private function currentSubscription(int $userId): ?array
    {
        $stmt = $this->connection()->prepare(
            'SELECT s.id,s.plan_id,s.source_order_id,s.status,s.starts_at,s.expires_at,s.provisioned_at,s.updated_at,
                    p.name plan_name,
                    (SELECT COUNT(*) FROM vpn_accesses a WHERE a.subscription_id=s.id) access_count,
                    (SELECT COUNT(*) FROM vpn_accesses a WHERE a.subscription_id=s.id AND a.status="active") active_access_count,
                    (SELECT COUNT(*) FROM vpn_accesses a WHERE a.subscription_id=s.id AND (a.status="error" OR a.reconciliation_state="error")) error_access_count,
                    (SELECT COUNT(*) FROM vpn_accesses a WHERE a.subscription_id=s.id AND a.reconciliation_state IN ("pending","processing","revocation_pending")) pending_access_count
             FROM subscriptions s JOIN plans p ON p.id=s.plan_id
             WHERE s.user_id=?
             ORDER BY CASE s.status WHEN "active" THEN 0 WHEN "provisioning" THEN 1 WHEN "error" THEN 2 WHEN "suspended" THEN 3 ELSE 4 END,
                      s.expires_at DESC,s.id DESC LIMIT 1'
        );
        $stmt->execute([$userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $status = (string) $row['status'];
        $provisioning = match (true) {
            (int) $row['error_access_count'] > 0 || $status === 'error' => 'error',
            $status === 'provisioning' || (int) $row['pending_access_count'] > 0 => 'processing',
            $status === 'active' && (int) $row['active_access_count'] > 0 => 'active',
            default => $status,
        };
        return [
            'id' => (int) $row['id'],
            'status' => $status,
            'status_label' => StatusLabel::get($status),
            'expires_at' => (string) $row['expires_at'],
            'plan_id' => (int) $row['plan_id'],
            'plan_name' => (string) $row['plan_name'],
            'provisioning_status' => $provisioning,
            'provisioning_label' => StatusLabel::get($provisioning),
            'access_count' => (int) $row['access_count'],
            'active_access_count' => (int) $row['active_access_count'],
            'error_access_count' => (int) $row['error_access_count'],
            'source_order_id' => (int) $row['source_order_id'],
        ];
    }

    /** @return array<string,mixed>|null */
    private function sourcePayment(int $orderId): ?array
    {
        $stmt = $this->connection()->prepare(
            'SELECT id,public_id,provider,amount,currency,status,paid_at,created_at FROM orders WHERE id=?'
        );
        $stmt->execute([$orderId]);
        return $this->paymentRow($stmt->fetch(PDO::FETCH_ASSOC) ?: null);
    }

    /** @return array<string,mixed>|null */
    private function latestPayment(int $userId): ?array
    {
        $stmt = $this->connection()->prepare(
            'SELECT id,public_id,provider,amount,currency,status,paid_at,created_at
             FROM orders WHERE user_id=? ORDER BY created_at DESC,id DESC LIMIT 1'
        );
        $stmt->execute([$userId]);
        return $this->paymentRow($stmt->fetch(PDO::FETCH_ASSOC) ?: null);
    }

    /** @return array<string,mixed>|null */
    private function paymentRow(?array $row): ?array
    {
        if ($row === null) {
            return null;
        }
        return [
            'id' => (int) $row['id'],
            'public_id' => (string) $row['public_id'],
            'provider' => (string) $row['provider'],
            'amount' => (string) $row['amount'],
            'currency' => (string) $row['currency'],
            'status' => (string) $row['status'],
            'status_label' => StatusLabel::get((string) $row['status']),
            'paid_at' => $row['paid_at'] !== null ? (string) $row['paid_at'] : null,
            'created_at' => (string) $row['created_at'],
        ];
    }

    /** @return list<array<string,string>> */
    private function events(int $userId, int $ticketId): array
    {
        $events = [];
        $stmt = $this->connection()->prepare(
            'SELECT s.id,s.status,s.updated_at,p.name plan_name
             FROM subscriptions s JOIN plans p ON p.id=s.plan_id WHERE s.user_id=? ORDER BY s.updated_at DESC LIMIT 4'
        );
        $stmt->execute([$userId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $events[] = [
                'at' => (string) $row['updated_at'],
                'type' => 'subscription',
                'label' => 'Подписка #' . (int) $row['id'] . ': ' . StatusLabel::get((string) $row['status']),
                'detail' => (string) $row['plan_name'],
            ];
        }
        $stmt = $this->connection()->prepare(
            'SELECT public_id,status,provider,amount,currency,COALESCE(paid_at,updated_at,created_at) event_at
             FROM orders WHERE user_id=? ORDER BY created_at DESC,id DESC LIMIT 4'
        );
        $stmt->execute([$userId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $events[] = [
                'at' => (string) $row['event_at'],
                'type' => 'payment',
                'label' => 'Платёж: ' . StatusLabel::get((string) $row['status']),
                'detail' => (string) $row['amount'] . ' ' . (string) $row['currency'] . ' · ' . (string) $row['provider'],
            ];
        }
        $stmt = $this->connection()->prepare(
            'SELECT a.status,a.reconciliation_state,a.updated_at,n.name node_name
             FROM vpn_accesses a JOIN subscriptions s ON s.id=a.subscription_id JOIN vpn_nodes n ON n.id=a.node_id
             WHERE s.user_id=? ORDER BY a.updated_at DESC,a.id DESC LIMIT 4'
        );
        $stmt->execute([$userId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $state = (string) $row['reconciliation_state'];
            $events[] = [
                'at' => (string) $row['updated_at'],
                'type' => 'provisioning',
                'label' => 'Доступ: ' . StatusLabel::get((string) $row['status']),
                'detail' => (string) $row['node_name'] . ' · reconcile ' . StatusLabel::get($state, $state),
            ];
        }
        $stmt = $this->connection()->prepare(
            'SELECT l.action,l.created_at,a.display_name
             FROM audit_log l LEFT JOIN admins a ON a.id=l.admin_id
             WHERE l.user_id=? OR (l.entity_type="ticket" AND l.entity_id=?)
             ORDER BY l.created_at DESC,l.id DESC LIMIT 6'
        );
        $stmt->execute([$userId, (string) $ticketId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $events[] = [
                'at' => (string) $row['created_at'],
                'type' => 'support',
                'label' => self::auditLabel((string) $row['action']),
                'detail' => trim((string) ($row['display_name'] ?? '')),
            ];
        }
        usort($events, static fn (array $a, array $b): int => strcmp($b['at'], $a['at']));
        return array_slice($events, 0, 8);
    }

    private static function auditLabel(string $action): string
    {
        return match ($action) {
            'ticket.close' => 'Тикет закрыт',
            'ticket.reply' => 'Ответ поддержки',
            'ticket.queue_update' => 'Очередь тикета обновлена',
            default => 'Операция: ' . $action,
        };
    }

    private function connection(): PDO
    {
        return $this->pdo ?? Database::connection();
    }
}
