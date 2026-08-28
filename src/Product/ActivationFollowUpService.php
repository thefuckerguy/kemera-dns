<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Product;

use Closure;
use PDO;
use PDOException;
use RuntimeException;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Core\Id;

final class ActivationFollowUpService
{
    public const OPEN = 'open';
    public const RESOLVED = 'resolved';
    public const SUPPRESSED = 'suppressed';

    private readonly Closure $clock;

    public function __construct(?callable $clock = null)
    {
        $this->clock = $clock !== null ? Closure::fromCallable($clock) : static fn (): int => time();
    }

    /** @return array{created:int,resolved:int,limited:int} */
    public function run(): array
    {
        $now = date('Y-m-d H:i:s', ($this->clock)());
        $resolve = Database::connection()->prepare(
            'UPDATE activation_followups SET status=?,resolved_at=?,updated_at=?
             WHERE status=? AND EXISTS (
                SELECT 1 FROM product_events e
                WHERE e.event_name=? AND e.subject_type="subscription" AND e.subject_id=activation_followups.subscription_id
             )'
        );
        $resolve->execute([self::RESOLVED, $now, $now, self::OPEN, ProductEventTaxonomy::FIRST_CONNECTION]);
        $resolved = $resolve->rowCount();

        $graceHours = max(1, min(24 * 30, (int) Config::get('activation.followup_grace_hours', 24)));
        $limit = max(1, min(1000, (int) Config::get('activation.followup_max_per_run', 100)));
        $cutoff = date('Y-m-d H:i:s', ($this->clock)() - ($graceHours * 3600));
        $stmt = Database::connection()->prepare(
            'SELECT s.id subscription_id,s.user_id,s.source_order_id,o.paid_at
             FROM subscriptions s JOIN orders o ON o.id=s.source_order_id
             WHERE o.status="paid" AND o.paid_at IS NOT NULL AND o.paid_at<=? AND o.amount>0
               AND s.expires_at>? AND COALESCE(o.provider_payload,\'\') NOT LIKE \'%"manual":true%\'
               AND COALESCE(o.provider_payload,\'\') NOT LIKE \'%legacy_import%\'
               AND NOT EXISTS (SELECT 1 FROM product_events e WHERE e.event_name=? AND e.subject_type="subscription" AND e.subject_id=s.id)
               AND NOT EXISTS (SELECT 1 FROM activation_followups f WHERE f.subscription_id=s.id)
               AND NOT EXISTS (SELECT 1 FROM activation_followup_suppressions x WHERE x.user_id=s.user_id AND x.suppress_until>?)
             ORDER BY o.paid_at,s.id LIMIT ' . $limit
        );
        $stmt->execute([$cutoff, $now, ProductEventTaxonomy::FIRST_CONNECTION, $now]);
        $created = 0;
        $limited = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $candidate) {
            $outcome = $this->createCandidate($candidate, $now, $cutoff, $graceHours);
            $created += $outcome === 'created' ? 1 : 0;
            $limited += $outcome === 'limited' ? 1 : 0;
        }
        Database::connection()->prepare('DELETE FROM activation_followup_suppressions WHERE suppress_until<=?')->execute([$now]);
        return ['created' => $created, 'resolved' => $resolved, 'limited' => $limited];
    }

    /** @return list<array<string,mixed>> */
    public function openQueue(int $limit = 100): array
    {
        $limit = max(1, min(500, $limit));
        return Database::connection()->query(
            'SELECT f.*,u.telegram_id,u.username,u.first_name,u.email,s.status subscription_status,p.name plan_name,o.paid_at
             FROM activation_followups f
             JOIN users u ON u.id=f.user_id
             JOIN subscriptions s ON s.id=f.subscription_id
             JOIN plans p ON p.id=s.plan_id
             LEFT JOIN orders o ON o.id=f.order_id
             WHERE f.status="open" ORDER BY f.due_at,f.created_at LIMIT ' . $limit
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    public function suppress(string $followUpId, int $adminId, int $days = 30): void
    {
        if (preg_match('/^[a-f0-9-]{36}$/i', $followUpId) !== 1 || $adminId < 1) {
            throw new RuntimeException('Operational follow-up не найден.');
        }
        $days = max(1, min(365, $days));
        $until = date('Y-m-d H:i:s', ($this->clock)() + ($days * 86400));
        $now = date('Y-m-d H:i:s', ($this->clock)());
        Database::transaction(static function (PDO $pdo) use ($followUpId, $adminId, $until, $now): void {
            $stmt = $pdo->prepare(Database::forUpdate('SELECT user_id FROM activation_followups WHERE id=?'));
            $stmt->execute([$followUpId]);
            $userId = (int) ($stmt->fetchColumn() ?: 0);
            if ($userId < 1) {
                throw new RuntimeException('Operational follow-up не найден.');
            }
            $exists = $pdo->prepare(Database::forUpdate('SELECT user_id FROM activation_followup_suppressions WHERE user_id=?'));
            $exists->execute([$userId]);
            if ($exists->fetchColumn()) {
                $pdo->prepare(
                    'UPDATE activation_followup_suppressions SET suppress_until=?,reason="admin",updated_by_admin_id=?,updated_at=? WHERE user_id=?'
                )->execute([$until, $adminId, $now, $userId]);
            } else {
                $pdo->prepare(
                    'INSERT INTO activation_followup_suppressions
                     (user_id,suppress_until,reason,updated_by_admin_id,created_at,updated_at) VALUES (?,? ,"admin",?,?,?)'
                )->execute([$userId, $until, $adminId, $now, $now]);
            }
            $pdo->prepare(
                'UPDATE activation_followups SET status=?,suppressed_until=?,resolved_at=?,updated_at=? WHERE user_id=? AND status=?'
            )->execute([self::SUPPRESSED, $until, $now, $now, $userId, self::OPEN]);
        });
    }

    /** @param array<string,mixed> $candidate */
    private function createCandidate(array $candidate, string $now, string $cutoff, int $graceHours): string
    {
        $maxPerUser = max(1, min(20, (int) Config::get('activation.followup_max_per_user', 3)));
        $paidAt = strtotime((string) ($candidate['paid_at'] ?? ''));
        if ($paidAt === false) {
            return 'skipped';
        }
        $dueAt = date('Y-m-d H:i:s', $paidAt + ($graceHours * 3600));
        try {
            return Database::transaction(static function (PDO $pdo) use ($candidate, $now, $cutoff, $maxPerUser, $dueAt): string {
                $user = $pdo->prepare(Database::forUpdate('SELECT id FROM users WHERE id=?'));
                $user->execute([(int) $candidate['user_id']]);
                if (!$user->fetchColumn()) {
                    return 'skipped';
                }
                $eligible = $pdo->prepare(
                    'SELECT s.id FROM subscriptions s JOIN orders o ON o.id=s.source_order_id
                     WHERE s.id=? AND s.user_id=? AND o.status="paid" AND o.paid_at IS NOT NULL AND o.paid_at<=? AND o.amount>0 AND s.expires_at>?
                       AND NOT EXISTS (SELECT 1 FROM product_events e WHERE e.event_name=? AND e.subject_type="subscription" AND e.subject_id=s.id)
                       AND NOT EXISTS (SELECT 1 FROM activation_followups f WHERE f.subscription_id=s.id)
                       AND NOT EXISTS (SELECT 1 FROM activation_followup_suppressions x WHERE x.user_id=s.user_id AND x.suppress_until>?)'
                );
                $eligible->execute([
                    (int) $candidate['subscription_id'],
                    (int) $candidate['user_id'],
                    $cutoff,
                    $now,
                    ProductEventTaxonomy::FIRST_CONNECTION,
                    $now,
                ]);
                if (!$eligible->fetchColumn()) {
                    return 'skipped';
                }
                $count = $pdo->prepare('SELECT COUNT(*) FROM activation_followups WHERE user_id=?');
                $count->execute([(int) $candidate['user_id']]);
                if ((int) $count->fetchColumn() >= $maxPerUser) {
                    return 'limited';
                }
                $key = hash('sha256', 'activation-followup:v1|subscription:' . (int) $candidate['subscription_id']);
                $pdo->prepare(
                    'INSERT INTO activation_followups
                     (id,idempotency_key,user_id,subscription_id,order_id,status,reason,channel,is_marketing,attempt_count,due_at,created_at,updated_at)
                     VALUES (?,?,?,?,?,? ,"paid_without_first_connection","internal",0,0,?,?,?)'
                )->execute([
                    Id::uuid(),
                    $key,
                    (int) $candidate['user_id'],
                    (int) $candidate['subscription_id'],
                    (int) $candidate['source_order_id'],
                    self::OPEN,
                    $dueAt,
                    $now,
                    $now,
                ]);
                return 'created';
            });
        } catch (PDOException $exception) {
            $check = Database::connection()->prepare('SELECT 1 FROM activation_followups WHERE subscription_id=?');
            $check->execute([(int) $candidate['subscription_id']]);
            if ($check->fetchColumn()) {
                return 'skipped';
            }
            throw $exception;
        }
    }
}
