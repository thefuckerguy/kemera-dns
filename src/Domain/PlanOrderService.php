<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Domain;

use PDO;
use RuntimeException;
use Vpn\Cabinet\Core\Database;

final class PlanOrderService
{
    public function move(int $planId, string $direction): bool
    {
        if (!in_array($direction, ['up', 'down'], true)) {
            throw new RuntimeException('Неизвестное направление перемещения тарифа.');
        }

        return Database::transaction(static function (PDO $pdo) use ($planId, $direction): bool {
            $stmt = $pdo->query(Database::forUpdate('SELECT id FROM plans ORDER BY sort_order,id'));
            $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
            $position = array_search($planId, $ids, true);
            if ($position === false) {
                throw new RuntimeException('Тариф не найден.');
            }

            $target = $direction === 'up' ? $position - 1 : $position + 1;
            if (!isset($ids[$target])) {
                return false;
            }
            [$ids[$position], $ids[$target]] = [$ids[$target], $ids[$position]];

            $update = $pdo->prepare('UPDATE plans SET sort_order=?,updated_at=? WHERE id=?');
            foreach ($ids as $index => $id) {
                $update->execute([($index + 1) * 10, Database::now(), $id]);
            }
            return true;
        });
    }
}
