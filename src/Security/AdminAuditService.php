<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Security;

use PDO;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Operations\CorrelationContext;

final class AdminAuditService
{
    public const RESULTS = ['success', 'denied', 'failure'];
    public const MAX_EXPORT_ROWS = 50000;

    public function __construct(private readonly ?PDO $pdo = null)
    {
    }

    public function record(
        ?int $adminId,
        string $action,
        ?string $entityType = null,
        ?string $entityId = null,
        array $context = [],
        ?int $userId = null,
        string $result = 'success',
        ?string $ipAddress = null,
        ?string $correlationId = null,
    ): void {
        if (!in_array($result, self::RESULTS, true)) {
            throw new \InvalidArgumentException('Некорректный результат audit event.');
        }
        $this->connection()->prepare(
            'INSERT INTO audit_log
             (admin_id,user_id,action,entity_type,entity_id,context,ip_address,result,correlation_id)
             VALUES (?,?,?,?,?,?,?,?,?)'
        )->execute([
            $adminId,
            $userId,
            mb_substr(trim($action), 0, 120),
            $entityType !== null ? mb_substr($entityType, 0, 64) : null,
            $entityId !== null ? mb_substr($entityId, 0, 64) : null,
            $context !== [] ? json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) : null,
            $ipAddress !== null && $ipAddress !== '' ? mb_substr($ipAddress, 0, 64) : null,
            $result,
            mb_substr($correlationId ?? CorrelationContext::ensure(), 0, 64),
        ]);
    }

    /** @return array<string,mixed> */
    public function normalizeFilters(array $input): array
    {
        $dateFrom = trim((string) ($input['date_from'] ?? ''));
        $dateTo = trim((string) ($input['date_to'] ?? ''));
        foreach ([$dateFrom, $dateTo] as $date) {
            if ($date !== '' && !$this->isDate($date)) {
                throw new \InvalidArgumentException('Некорректный период audit log.');
            }
        }
        if ($dateFrom !== '' && $dateTo !== '' && $dateFrom > $dateTo) {
            throw new \InvalidArgumentException('Начало периода не может быть позже окончания.');
        }
        $action = mb_substr(trim((string) ($input['action'] ?? '')), 0, 120);
        $targetType = mb_substr(trim((string) ($input['target_type'] ?? '')), 0, 64);
        foreach ([$action, $targetType] as $value) {
            if ($value !== '' && preg_match('/^[A-Za-z0-9_.:-]+$/', $value) !== 1) {
                throw new \InvalidArgumentException('Audit filter содержит недопустимые символы.');
            }
        }
        $result = trim((string) ($input['result'] ?? ''));
        if ($result !== '' && !in_array($result, self::RESULTS, true)) {
            throw new \InvalidArgumentException('Неизвестный результат audit event.');
        }
        $correlationId = mb_substr(trim((string) ($input['correlation_id'] ?? '')), 0, 64);
        if ($correlationId !== '' && preg_match('/^[A-Za-z0-9_-]+$/', $correlationId) !== 1) {
            throw new \InvalidArgumentException('Некорректный correlation ID.');
        }
        $perPage = (int) ($input['per_page'] ?? 50);
        $perPage = in_array($perPage, [25, 50, 100], true) ? $perPage : 50;
        return [
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'admin_id' => max(0, (int) ($input['admin_id'] ?? 0)),
            'action' => $action,
            'target_type' => $targetType,
            'result' => $result,
            'correlation_id' => $correlationId,
            'page' => max(1, (int) ($input['page'] ?? 1)),
            'per_page' => $perPage,
        ];
    }

    /** @return array{rows:list<array<string,mixed>>,total:int,page:int,pages:int,filters:array<string,mixed>} */
    public function paginate(array $input): array
    {
        $filters = $this->normalizeFilters($input);
        [$where, $parameters] = $this->where($filters);
        $count = $this->connection()->prepare('SELECT COUNT(*) FROM audit_log l' . $where);
        $count->execute($parameters);
        $total = (int) $count->fetchColumn();
        $pages = max(1, (int) ceil($total / $filters['per_page']));
        $filters['page'] = min($filters['page'], $pages);
        $offset = ($filters['page'] - 1) * $filters['per_page'];
        $stmt = $this->connection()->prepare(
            'SELECT l.id,l.admin_id,l.action,l.entity_type,l.entity_id,l.result,l.correlation_id,l.created_at,
                    a.username actor_username,a.display_name actor_name
             FROM audit_log l LEFT JOIN admins a ON a.id=l.admin_id'
             . $where . ' ORDER BY l.id DESC LIMIT ' . (int) $filters['per_page'] . ' OFFSET ' . (int) $offset
        );
        $stmt->execute($parameters);
        return [
            'rows' => $stmt->fetchAll(PDO::FETCH_ASSOC),
            'total' => $total,
            'page' => (int) $filters['page'],
            'pages' => $pages,
            'filters' => $filters,
        ];
    }

    /** @return list<array<string,mixed>> */
    public function exportRows(array $input, int $limit = self::MAX_EXPORT_ROWS + 1): array
    {
        $filters = $this->normalizeFilters($input);
        [$where, $parameters] = $this->where($filters);
        $limit = max(1, min(self::MAX_EXPORT_ROWS + 1, $limit));
        $stmt = $this->connection()->prepare(
            'SELECT l.created_at,l.admin_id,a.username actor_username,a.display_name actor_name,
                    l.action,l.entity_type,l.entity_id,l.result,l.correlation_id
             FROM audit_log l LEFT JOIN admins a ON a.id=l.admin_id'
             . $where . ' ORDER BY l.id DESC LIMIT ' . $limit
        );
        $stmt->execute($parameters);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @param resource $stream @param list<array<string,mixed>> $rows */
    public function writeCsv($stream, array $rows): int
    {
        fputcsv($stream, ['timestamp', 'actor_id', 'actor_username', 'actor_name', 'action', 'target_type', 'target_id', 'result', 'correlation_id'], ',', '"', '');
        foreach ($rows as $row) {
            fputcsv($stream, array_map(self::csvCell(...), [
                (string) $row['created_at'],
                (string) ($row['admin_id'] ?? ''),
                (string) ($row['actor_username'] ?? ''),
                (string) ($row['actor_name'] ?? ''),
                (string) $row['action'],
                (string) ($row['entity_type'] ?? ''),
                (string) ($row['entity_id'] ?? ''),
                (string) $row['result'],
                (string) ($row['correlation_id'] ?? ''),
            ]), ',', '"', '');
        }
        return count($rows);
    }

    /** @return list<array{id:int,username:string,display_name:string}> */
    public function actors(): array
    {
        return $this->connection()->query(
            'SELECT id,username,display_name FROM admins ORDER BY display_name,username'
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array{0:string,1:list<mixed>} */
    private function where(array $filters): array
    {
        $clauses = [];
        $parameters = [];
        if ($filters['date_from'] !== '') {
            $clauses[] = 'l.created_at>=?';
            $parameters[] = $filters['date_from'] . ' 00:00:00';
        }
        if ($filters['date_to'] !== '') {
            $clauses[] = 'l.created_at<?';
            $parameters[] = date('Y-m-d 00:00:00', strtotime($filters['date_to'] . ' +1 day'));
        }
        if ($filters['admin_id'] > 0) {
            $clauses[] = 'l.admin_id=?';
            $parameters[] = $filters['admin_id'];
        }
        if ($filters['action'] !== '') {
            $clauses[] = "l.action LIKE ? ESCAPE '!'";
            $parameters[] = str_replace(['!', '_', '%'], ['!!', '!_', '!%'], $filters['action']) . '%';
        }
        if ($filters['target_type'] !== '') {
            $clauses[] = 'l.entity_type=?';
            $parameters[] = $filters['target_type'];
        }
        if ($filters['result'] !== '') {
            $clauses[] = 'l.result=?';
            $parameters[] = $filters['result'];
        }
        if ($filters['correlation_id'] !== '') {
            $clauses[] = 'l.correlation_id=?';
            $parameters[] = $filters['correlation_id'];
        }
        return [$clauses !== [] ? ' WHERE ' . implode(' AND ', $clauses) : '', $parameters];
    }

    private static function csvCell(string $value): string
    {
        $value = str_replace(["\0", "\r"], ['', ''], $value);
        return preg_match('/^[=+\-@]/', ltrim($value)) === 1 ? "'" . $value : $value;
    }

    private function isDate(string $value): bool
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $date !== false && $date->format('Y-m-d') === $value;
    }

    private function connection(): PDO
    {
        return $this->pdo ?? Database::connection();
    }
}
