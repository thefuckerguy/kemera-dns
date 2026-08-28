<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Domain;

use DateTimeImmutable;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;

final class SupportQueueService
{
    public const PRIORITIES = ['low', 'normal', 'high'];
    public const STATUSES = ['open', 'waiting_support', 'waiting_user', 'closed'];
    public const SLA_FILTERS = ['on_track', 'at_risk', 'breached', 'met', 'none'];
    public const PER_PAGE_OPTIONS = [25, 50, 100];

    public function __construct(private readonly ?PDO $pdo = null)
    {
    }

    /** @return array<string,mixed> */
    public function paginate(array $input): array
    {
        $filters = $this->normalizeFilters($input);
        [$where, $parameters] = $this->where($filters);
        $count = $this->connection()->prepare('SELECT COUNT(*) FROM tickets t JOIN users u ON u.id=t.user_id ' . $where);
        $count->execute($parameters);
        $total = (int) $count->fetchColumn();
        $pages = max(1, (int) ceil($total / $filters['per_page']));
        $page = min($filters['page'], $pages);
        $offset = ($page - 1) * $filters['per_page'];

        $sql = 'SELECT t.*,u.telegram_id,u.username,u.first_name,u.last_name,u.email,u.receipt_email,
                       a.display_name assignee_name,
                       (SELECT COUNT(*) FROM ticket_messages m
                        LEFT JOIN ticket_read_state rs ON rs.ticket_id=m.ticket_id
                        WHERE m.ticket_id=t.id AND m.sender_type="user" AND m.id>COALESCE(rs.admin_read_message_id,0)) unread_count
                FROM tickets t JOIN users u ON u.id=t.user_id
                LEFT JOIN admins a ON a.id=t.assignee_admin_id '
            . $where
            . ' ORDER BY (t.status="closed"),CASE t.priority WHEN "high" THEN 0 WHEN "normal" THEN 1 ELSE 2 END,
                        (t.sla_due_at IS NULL),t.sla_due_at,t.last_message_at DESC,t.id DESC
                LIMIT ' . $filters['per_page'] . ' OFFSET ' . $offset;
        $stmt = $this->connection()->prepare($sql);
        $stmt->execute($parameters);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row['sla_status'] = self::slaStatus($row);
        }
        unset($row);
        $filters['page'] = $page;
        return [
            'rows' => $rows,
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
            'per_page' => $filters['per_page'],
            'filters' => $filters,
        ];
    }

    /** @return list<array<string,mixed>> */
    public function assignees(): array
    {
        return $this->connection()->query(
            'SELECT a.id,a.display_name,a.username,a.role
             FROM admins a
             WHERE a.is_active=1 AND (a.role="owner" OR EXISTS (
                 SELECT 1 FROM admin_permissions p WHERE p.admin_id=a.id AND p.section_key="support"
             )) ORDER BY a.display_name,a.id'
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string,mixed> */
    public function update(array $ticket, string $priority, ?int $assigneeId, int $expectedVersion): array
    {
        $priority = strtolower(trim($priority));
        if (!in_array($priority, self::PRIORITIES, true)) {
            throw new InvalidArgumentException('Неизвестный приоритет тикета.');
        }
        $assigneeId = ($assigneeId ?? 0) > 0 ? $assigneeId : null;
        $createdAt = (string) ($ticket['created_at'] ?? Database::now());
        $deadline = $this->deadline($createdAt, $priority);

        Database::transaction(function (PDO $pdo) use ($ticket, $priority, $assigneeId, $expectedVersion, $deadline): void {
            if ($assigneeId !== null) {
                $stmt = $pdo->prepare(
                    'SELECT COUNT(*) FROM admins a WHERE a.id=? AND a.is_active=1 AND (
                       a.role="owner" OR EXISTS (SELECT 1 FROM admin_permissions p WHERE p.admin_id=a.id AND p.section_key="support")
                     )'
                );
                $stmt->execute([$assigneeId]);
                if ((int) $stmt->fetchColumn() !== 1) {
                    throw new RuntimeException('Исполнитель не найден или не имеет доступа к поддержке.');
                }
            }
            $stmt = $pdo->prepare(
                'UPDATE tickets SET priority=?,assignee_admin_id=?,sla_due_at=?,version=version+1,updated_at=?
                 WHERE id=? AND version=?'
            );
            $stmt->execute([$priority, $assigneeId, $deadline, Database::now(), (int) $ticket['id'], $expectedVersion]);
            if ($stmt->rowCount() !== 1) {
                throw new TicketConflict();
            }
        });
        $fresh = $this->find((int) $ticket['id']);
        $fresh['sla_status'] = self::slaStatus($fresh);
        return $fresh;
    }

    /** @return array<string,mixed> */
    public function normalizeFilters(array $input): array
    {
        $status = strtolower(trim((string) ($input['status'] ?? '')));
        $priority = strtolower(trim((string) ($input['priority'] ?? '')));
        $sla = strtolower(trim((string) ($input['sla'] ?? '')));
        if ($status !== '' && !in_array($status, self::STATUSES, true)) {
            throw new InvalidArgumentException('Неизвестный фильтр статуса.');
        }
        if ($priority !== '' && !in_array($priority, self::PRIORITIES, true)) {
            throw new InvalidArgumentException('Неизвестный фильтр приоритета.');
        }
        if ($sla !== '' && !in_array($sla, self::SLA_FILTERS, true)) {
            throw new InvalidArgumentException('Неизвестный SLA-фильтр.');
        }
        $assignee = trim((string) ($input['assignee'] ?? ''));
        if ($assignee !== '' && $assignee !== 'unassigned' && (!ctype_digit($assignee) || (int) $assignee < 1)) {
            throw new InvalidArgumentException('Некорректный фильтр исполнителя.');
        }
        $perPage = (int) ($input['per_page'] ?? 50);
        if (!in_array($perPage, self::PER_PAGE_OPTIONS, true)) {
            $perPage = 50;
        }
        return [
            'q' => mb_substr(trim((string) ($input['q'] ?? '')), 0, 120),
            'status' => $status,
            'priority' => $priority,
            'assignee' => $assignee,
            'sla' => $sla,
            'page' => max(1, min(1000000, (int) ($input['page'] ?? 1))),
            'per_page' => $perPage,
        ];
    }

    public static function slaStatus(array $ticket, ?int $now = null): string
    {
        $deadline = strtotime((string) ($ticket['sla_due_at'] ?? ''));
        if ($deadline === false || $deadline < 1) {
            return 'none';
        }
        $closedAt = strtotime((string) ($ticket['closed_at'] ?? ''));
        if ($closedAt !== false && $closedAt > 0) {
            return $closedAt <= $deadline ? 'met' : 'breached';
        }
        $now ??= time();
        if ($now > $deadline) {
            return 'breached';
        }
        $riskSeconds = max(300, min(86400, (int) Config::get('support.sla_at_risk_seconds', 7200)));
        return ($deadline - $now) <= $riskSeconds ? 'at_risk' : 'on_track';
    }

    public static function slaLabel(string $status): string
    {
        return match ($status) {
            'on_track' => 'SLA в норме',
            'at_risk' => 'SLA под риском',
            'breached' => 'SLA нарушен',
            'met' => 'SLA выполнен',
            default => 'SLA не задан',
        };
    }

    public static function priorityLabel(string $priority): string
    {
        return match ($priority) {
            'low' => 'Низкий',
            'high' => 'Высокий',
            default => 'Обычный',
        };
    }

    /** @return array{0:string,1:list<mixed>} */
    private function where(array $filters): array
    {
        $conditions = [];
        $parameters = [];
        if ($filters['q'] !== '') {
            if (ctype_digit($filters['q'])) {
                $conditions[] = '(t.id=? OR u.id=? OR u.telegram_id=? OR t.public_id LIKE ?)';
                array_push($parameters, (int) $filters['q'], (int) $filters['q'], $filters['q'], '%' . $filters['q'] . '%');
            } else {
                $needle = '%' . mb_strtolower($filters['q']) . '%';
                $conditions[] = '(LOWER(t.public_id) LIKE ? OR LOWER(t.subject) LIKE ? OR LOWER(COALESCE(u.username,"")) LIKE ?
                                  OR LOWER(COALESCE(u.first_name,"")) LIKE ? OR LOWER(COALESCE(u.last_name,"")) LIKE ?
                                  OR LOWER(COALESCE(u.email,"")) LIKE ? OR LOWER(COALESCE(u.receipt_email,"")) LIKE ?)';
                array_push($parameters, $needle, $needle, $needle, $needle, $needle, $needle, $needle);
            }
        }
        foreach (['status', 'priority'] as $field) {
            if ($filters[$field] !== '') {
                $conditions[] = 't.' . $field . '=?';
                $parameters[] = $filters[$field];
            }
        }
        if ($filters['assignee'] === 'unassigned') {
            $conditions[] = 't.assignee_admin_id IS NULL';
        } elseif ($filters['assignee'] !== '') {
            $conditions[] = 't.assignee_admin_id=?';
            $parameters[] = (int) $filters['assignee'];
        }
        if ($filters['sla'] !== '') {
            $now = Database::now();
            $risk = date('Y-m-d H:i:s', time() + max(300, min(86400, (int) Config::get('support.sla_at_risk_seconds', 7200))));
            if ($filters['sla'] === 'none') {
                $conditions[] = 't.sla_due_at IS NULL';
            } elseif ($filters['sla'] === 'met') {
                $conditions[] = 't.closed_at IS NOT NULL AND t.sla_due_at IS NOT NULL AND t.closed_at<=t.sla_due_at';
            } elseif ($filters['sla'] === 'breached') {
                $conditions[] = 't.sla_due_at IS NOT NULL AND COALESCE(t.closed_at,?)>t.sla_due_at';
                $parameters[] = $now;
            } elseif ($filters['sla'] === 'at_risk') {
                $conditions[] = 't.closed_at IS NULL AND t.sla_due_at IS NOT NULL AND t.sla_due_at>=? AND t.sla_due_at<=?';
                array_push($parameters, $now, $risk);
            } else {
                $conditions[] = 't.closed_at IS NULL AND t.sla_due_at IS NOT NULL AND t.sla_due_at>?';
                $parameters[] = $risk;
            }
        }
        return [$conditions === [] ? '' : 'WHERE ' . implode(' AND ', $conditions), $parameters];
    }

    private function deadline(string $createdAt, string $priority): string
    {
        $hours = match ($priority) {
            'high' => max(1, min(720, (int) Config::get('support.sla_high_hours', 4))),
            'low' => max(1, min(720, (int) Config::get('support.sla_low_hours', 72))),
            default => max(1, min(720, (int) Config::get('support.sla_normal_hours', 24))),
        };
        try {
            return (new DateTimeImmutable($createdAt))->modify('+' . $hours . ' hours')->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            return Database::after('+' . $hours . ' hours');
        }
    }

    /** @return array<string,mixed> */
    private function find(int $ticketId): array
    {
        $stmt = $this->connection()->prepare('SELECT * FROM tickets WHERE id=?');
        $stmt->execute([$ticketId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Тикет не найден после обновления.');
    }

    private function connection(): PDO
    {
        return $this->pdo ?? Database::connection();
    }
}
