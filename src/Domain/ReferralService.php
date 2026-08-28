<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Domain;

use PDO;
use RuntimeException;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Core\Id;

final class ReferralService
{
    public function createCampaign(array $owner, string $name): array
    {
        $name = mb_substr(trim($name), 0, 190);
        if ($name === '') {
            throw new RuntimeException('Укажите название кампании.');
        }
        $this->ensureProfile((int) $owner['id']);
        $id = Id::uuid();
        $code = 'c' . bin2hex(random_bytes(6));
        Database::connection()->prepare(
            'INSERT INTO referral_campaigns (id,owner_user_id,name,code,is_active,created_at,updated_at) VALUES (?,?,?,?,1,?,?)'
        )->execute([$id, (int) $owner['id'], $name, $code, Database::now(), Database::now()]);
        $stmt = Database::connection()->prepare('SELECT * FROM referral_campaigns WHERE id=?');
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Кампания не создана.');
    }

    public function attribute(int $userId, string $startParameter): bool
    {
        if (!(bool) Config::get('referrals.enabled', true)) {
            return false;
        }
        if (!preg_match('/^ref_([a-zA-Z0-9_-]{3,32})$/', $startParameter, $match)) {
            return false;
        }
        $stmt = Database::connection()->prepare('SELECT * FROM referral_campaigns WHERE code=? AND is_active=1');
        $stmt->execute([$match[1]]);
        $campaign = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$campaign) {
            $stmt = Database::connection()->prepare('SELECT user_id FROM referral_profiles WHERE referral_code=? AND is_enabled=1');
            $stmt->execute([$match[1]]);
            $ownerId = (int) ($stmt->fetchColumn() ?: 0);
            if ($ownerId > 0 && $ownerId !== $userId) {
                $campaign = $this->defaultCampaign($ownerId);
            }
        }
        if (!$campaign || (int) $campaign['owner_user_id'] === $userId) {
            return false;
        }
        try {
            Database::connection()->prepare('INSERT INTO referral_attributions (user_id,campaign_id,created_at) VALUES (?,?,?)')
                ->execute([$userId, $campaign['id'], Database::now()]);
            return true;
        } catch (\PDOException $exception) {
            if ((string) $exception->getCode() === '23000') {
                return false;
            }
            throw $exception;
        }
    }

    public function creditPaidOrder(int $orderId): void
    {
        if (!(bool) Config::get('referrals.enabled', true)) {
            return;
        }
        $stmt = Database::connection()->prepare(
            'SELECT o.id,o.user_id,o.amount,o.currency,o.provider_payload,ra.campaign_id,c.owner_user_id
             FROM orders o
             JOIN referral_attributions ra ON ra.user_id=o.user_id
             JOIN referral_campaigns c ON c.id=ra.campaign_id
             WHERE o.id=? AND o.status="paid" AND c.is_active=1'
        );
        $stmt->execute([$orderId]);
        $order = $stmt->fetch(PDO::FETCH_ASSOC);
        $payload = $order ? json_decode((string) ($order['provider_payload'] ?? ''), true) : null;
        if (
            !$order
            || strtoupper((string) $order['currency']) !== 'RUB'
            || (int) $order['owner_user_id'] === (int) $order['user_id']
            || (is_array($payload) && ($payload['kind'] ?? '') === 'legacy_import')
            || (is_array($payload) && ($payload['payment_method'] ?? '') === 'referral_balance')
        ) {
            return;
        }
        if ((float) $order['amount'] < max(0, (float) Config::get('referrals.minimum_order_rub', 0))) {
            return;
        }
        $profile = $this->ensureProfile((int) $order['owner_user_id']);
        if ((int) $profile['is_enabled'] !== 1) {
            return;
        }
        $percent = max(0, min(100, (float) $profile['commission_percent']));
        $commission = round((float) $order['amount'] * $percent / 100, 2);
        if ($commission <= 0) {
            return;
        }
        try {
            Database::transaction(static function (PDO $pdo) use ($order, $profile, $percent, $commission): void {
                $pdo->prepare(
                    'INSERT INTO referral_commissions (order_id,campaign_id,partner_user_id,referred_user_id,amount_rub,commission_percent,status,created_at)
                     VALUES (?,?,?,?,?,?,"credited",?)'
                )->execute([
                    (int) $order['id'],
                    $order['campaign_id'],
                    (int) $order['owner_user_id'],
                    (int) $order['user_id'],
                    $commission,
                    $percent,
                    Database::now(),
                ]);
                $pdo->prepare('UPDATE referral_profiles SET balance_rub=balance_rub+?,updated_at=? WHERE user_id=?')
                    ->execute([$commission, Database::now(), (int) $profile['user_id']]);
                $pdo->prepare(
                    'INSERT INTO referral_balance_transactions (id,user_id,order_id,transaction_type,amount_rub,note,created_at)
                     VALUES (?,?,?,?,?,?,?)'
                )->execute([
                    Id::uuid(),
                    (int) $profile['user_id'],
                    (int) $order['id'],
                    'commission',
                    $commission,
                    'Вознаграждение за покупку приглашённого пользователя',
                    Database::now(),
                ]);
            });
        } catch (\PDOException $exception) {
            if ((string) $exception->getCode() !== '23000') {
                throw $exception;
            }
        }
    }

    public function ensureProfile(int $userId): array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM referral_profiles WHERE user_id=?');
        $stmt->execute([$userId]);
        $profile = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($profile) {
            return $profile;
        }
        $percent = max(0, min(100, (float) Config::get('referrals.default_percent', 10)));
        $code = 'p' . bin2hex(random_bytes(6));
        try {
            Database::connection()->prepare(
                'INSERT INTO referral_profiles (user_id,commission_percent,balance_rub,referral_code,is_enabled,created_at,updated_at)
                 VALUES (?,?,0,?,1,?,?)'
            )->execute([$userId, $percent, $code, Database::now(), Database::now()]);
        } catch (\PDOException $exception) {
            if ((string) $exception->getCode() !== '23000') {
                throw $exception;
            }
        }
        $stmt->execute([$userId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Не удалось создать партнёрский профиль.');
    }

    public function updateProfile(int $userId, float $percent, bool $enabled): array
    {
        $profile = $this->ensureProfile($userId);
        Database::connection()->prepare('UPDATE referral_profiles SET commission_percent=?,is_enabled=?,updated_at=? WHERE user_id=?')
            ->execute([max(0, min(100, $percent)), $enabled ? 1 : 0, Database::now(), $userId]);
        $stmt = Database::connection()->prepare('SELECT * FROM referral_profiles WHERE user_id=?');
        $stmt->execute([$userId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: $profile;
    }

    /**
     * @return array<string,mixed>
     */
    public function adjustBalance(int $userId, string $mode, float $amount, string $comment): array
    {
        if (!in_array($mode, ['add', 'subtract', 'set'], true)) {
            throw new RuntimeException('Выберите способ изменения баланса.');
        }
        $amount = round($amount, 2);
        $maximum = 999999999.99;
        if ($amount < 0 || $amount > $maximum || ($mode !== 'set' && $amount <= 0)) {
            throw new RuntimeException('Укажите корректную сумму от 0,01 до 999 999 999,99 ₽.');
        }
        $comment = mb_substr(trim($comment), 0, 500);
        if ($comment === '') {
            throw new RuntimeException('Укажите причину корректировки баланса.');
        }
        $this->ensureProfile($userId);

        $result = Database::transaction(static function (PDO $pdo) use ($userId, $mode, $amount, $comment, $maximum): array {
            $stmt = $pdo->prepare(Database::forUpdate('SELECT * FROM referral_profiles WHERE user_id=?'));
            $stmt->execute([$userId]);
            $profile = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$profile) {
                throw new RuntimeException('Реферальный профиль не найден.');
            }
            $before = round((float) $profile['balance_rub'], 2);
            $after = match ($mode) {
                'add' => $before + $amount,
                'subtract' => $before - $amount,
                default => $amount,
            };
            $after = round($after, 2);
            if ($after < 0) {
                throw new RuntimeException('Нельзя списать больше доступного реферального баланса.');
            }
            if ($after > $maximum) {
                throw new RuntimeException('Итоговый баланс превышает допустимый предел.');
            }
            $delta = round($after - $before, 2);
            if (abs($delta) < 0.001) {
                throw new RuntimeException('Баланс уже имеет указанное значение.');
            }
            $pdo->prepare('UPDATE referral_profiles SET balance_rub=?,updated_at=? WHERE user_id=?')
                ->execute([$after, Database::now(), $userId]);
            $pdo->prepare(
                'INSERT INTO referral_balance_transactions (id,user_id,transaction_type,amount_rub,note,created_at)
                 VALUES (?,?,?,?,?,?)'
            )->execute([
                Id::uuid(),
                $userId,
                'admin_adjustment',
                $delta,
                'Ручная корректировка: ' . $comment,
                Database::now(),
            ]);
            $profile['balance_rub'] = $after;
            $profile['previous_balance_rub'] = $before;
            $profile['adjustment_rub'] = $delta;
            return $profile;
        });

        return $result;
    }

    /** @return list<array<string,mixed>> */
    public function balanceTransactions(int $userId, int $limit = 100): array
    {
        $limit = max(1, min(500, $limit));
        $stmt = Database::connection()->prepare(
            'SELECT id,transaction_type,amount_rub,note,created_at
             FROM referral_balance_transactions WHERE user_id=? ORDER BY created_at DESC,id DESC LIMIT ' . $limit
        );
        $stmt->execute([$userId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array{attracted:int,paid:int,earned:float} */
    public function summary(int $userId): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT COUNT(DISTINCT a.user_id) attracted,
                    COUNT(DISTINCT CASE WHEN o.status="paid" THEN o.user_id END) paid,
                    COALESCE((SELECT SUM(c.amount_rub) FROM referral_commissions c WHERE c.partner_user_id=? AND c.status="credited"),0)
                    + COALESCE((SELECT SUM(l.bonus_rub) FROM legacy_referral_accruals l WHERE l.partner_user_id=?),0) earned
             FROM referral_campaigns rc
             LEFT JOIN referral_attributions a ON a.campaign_id=rc.id
             LEFT JOIN orders o ON o.user_id=a.user_id AND COALESCE(o.provider_payload,"") NOT LIKE "%legacy_import%"
             WHERE rc.owner_user_id=?'
        );
        $stmt->execute([$userId, $userId, $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        return [
            'attracted' => (int) ($row['attracted'] ?? 0),
            'paid' => (int) ($row['paid'] ?? 0),
            'earned' => (float) ($row['earned'] ?? 0),
        ];
    }

    public function payoutAccount(int $userId): ?array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM referral_payout_accounts WHERE user_id=?');
        $stmt->execute([$userId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function savePayoutPhone(int $userId, string $phone): array
    {
        $phone = self::normalizePhone($phone);
        $sql = Database::isSqlite()
            ? 'INSERT INTO referral_payout_accounts (user_id,phone,created_at,updated_at) VALUES (?,?,?,?) ON CONFLICT(user_id) DO UPDATE SET phone=excluded.phone,updated_at=excluded.updated_at'
            : 'INSERT INTO referral_payout_accounts (user_id,phone,created_at,updated_at) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE phone=VALUES(phone),updated_at=VALUES(updated_at)';
        Database::connection()->prepare($sql)->execute([$userId, $phone, Database::now(), Database::now()]);
        return $this->payoutAccount($userId) ?: throw new RuntimeException('Не удалось сохранить номер телефона.');
    }

    public function requestWithdrawal(int $userId, float $amount): array
    {
        if (!(bool) Config::get('referrals.enabled', true) || !(bool) Config::get('referrals.withdrawals_enabled', true)) {
            throw new RuntimeException('Вывод реферального баланса сейчас недоступен.');
        }
        $amount = round($amount, 2);
        $minimum = max(1, (float) Config::get('referrals.minimum_withdrawal_rub', 500));
        if ($amount < $minimum) {
            throw new RuntimeException('Минимальная сумма вывода — ' . number_format($minimum, 2, ',', ' ') . ' ₽.');
        }
        $account = $this->payoutAccount($userId);
        if ($account === null) {
            throw new RuntimeException('Сначала добавьте номер телефона для СБП.');
        }
        $id = Id::uuid();
        Database::transaction(static function (PDO $pdo) use ($userId, $amount, $account, $id): void {
            $pending = $pdo->prepare(Database::forUpdate('SELECT id FROM referral_withdrawals WHERE user_id=? AND status="pending" LIMIT 1'));
            $pending->execute([$userId]);
            if ($pending->fetchColumn() !== false) {
                throw new RuntimeException('Предыдущая заявка на вывод ещё обрабатывается.');
            }
            $profile = $pdo->prepare(Database::forUpdate('SELECT balance_rub,is_enabled FROM referral_profiles WHERE user_id=?'));
            $profile->execute([$userId]);
            $row = $profile->fetch(PDO::FETCH_ASSOC);
            if (!$row || (int) $row['is_enabled'] !== 1) {
                throw new RuntimeException('Реферальная программа недоступна.');
            }
            if ((float) $row['balance_rub'] + 0.00001 < $amount) {
                throw new RuntimeException('Недостаточно средств на реферальном балансе.');
            }
            $pdo->prepare('UPDATE referral_profiles SET balance_rub=balance_rub-?,updated_at=? WHERE user_id=?')
                ->execute([$amount, Database::now(), $userId]);
            $pdo->prepare(
                'INSERT INTO referral_withdrawals (id,user_id,amount_rub,phone,status,requested_at) VALUES (?,?,?, ?,"pending",?)'
            )->execute([$id, $userId, $amount, $account['phone'], Database::now()]);
            $pdo->prepare(
                'INSERT INTO referral_balance_transactions (id,user_id,withdrawal_id,transaction_type,amount_rub,note,created_at)
                 VALUES (?,?,?,?,?,?,?)'
            )->execute([Id::uuid(), $userId, $id, 'withdrawal_hold', -$amount, 'Резерв по заявке на вывод через СБП', Database::now()]);
        });
        $stmt = Database::connection()->prepare('SELECT * FROM referral_withdrawals WHERE id=?');
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Заявка на вывод не создана.');
    }

    /** @return list<array<string,mixed>> */
    public function withdrawals(?int $userId = null, int $limit = 200): array
    {
        $limit = max(1, min(500, $limit));
        if ($userId !== null) {
            $stmt = Database::connection()->prepare('SELECT * FROM referral_withdrawals WHERE user_id=? ORDER BY requested_at DESC LIMIT ' . $limit);
            $stmt->execute([$userId]);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
        return Database::connection()->query(
            'SELECT w.*,u.telegram_id,u.username,u.first_name,u.last_name
             FROM referral_withdrawals w JOIN users u ON u.id=w.user_id
             ORDER BY CASE WHEN w.status="pending" THEN 0 ELSE 1 END,w.requested_at DESC LIMIT ' . $limit
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    public function pendingWithdrawalCount(): int
    {
        return (int) Database::connection()->query(
            'SELECT COUNT(*) FROM referral_withdrawals WHERE status="pending"'
        )->fetchColumn();
    }

    public function processWithdrawal(string $id, string $action, int $adminId, string $comment = ''): array
    {
        if (!in_array($action, ['paid', 'rejected'], true)) {
            throw new RuntimeException('Неизвестное действие с заявкой.');
        }
        $comment = mb_substr(trim($comment), 0, 500);
        Database::transaction(static function (PDO $pdo) use ($id, $action, $adminId, $comment): void {
            $stmt = $pdo->prepare(Database::forUpdate('SELECT * FROM referral_withdrawals WHERE id=?'));
            $stmt->execute([$id]);
            $withdrawal = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$withdrawal) {
                throw new RuntimeException('Заявка на вывод не найдена.');
            }
            if ((string) $withdrawal['status'] !== 'pending') {
                throw new RuntimeException('Эта заявка уже обработана.');
            }
            $pdo->prepare('UPDATE referral_withdrawals SET status=?,processed_by_admin_id=?,processed_at=?,admin_comment=? WHERE id=?')
                ->execute([$action, $adminId, Database::now(), $comment !== '' ? $comment : null, $id]);
            if ($action === 'rejected') {
                $amount = (float) $withdrawal['amount_rub'];
                $pdo->prepare('UPDATE referral_profiles SET balance_rub=balance_rub+?,updated_at=? WHERE user_id=?')
                    ->execute([$amount, Database::now(), (int) $withdrawal['user_id']]);
                $pdo->prepare(
                    'INSERT INTO referral_balance_transactions (id,user_id,withdrawal_id,transaction_type,amount_rub,note,created_at)
                     VALUES (?,?,?,?,?,?,?)'
                )->execute([Id::uuid(), (int) $withdrawal['user_id'], $id, 'withdrawal_refund', $amount, 'Возврат после отклонения заявки на вывод', Database::now()]);
            }
        });
        $stmt = Database::connection()->prepare('SELECT * FROM referral_withdrawals WHERE id=?');
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Заявка на вывод не найдена.');
    }

    public static function normalizePhone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if (strlen($digits) === 10) {
            $digits = '7' . $digits;
        } elseif (strlen($digits) === 11 && $digits[0] === '8') {
            $digits = '7' . substr($digits, 1);
        }
        if (preg_match('/^7\d{10}$/', $digits) !== 1) {
            throw new RuntimeException('Укажите российский номер телефона в формате +7 900 000-00-00.');
        }
        return '+' . $digits;
    }

    public static function maskPhone(string $phone): string
    {
        $phone = self::normalizePhone($phone);
        return substr($phone, 0, 3) . ' *** ***-' . substr($phone, -4, 2) . '-' . substr($phone, -2);
    }

    private function defaultCampaign(int $ownerUserId): array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM referral_campaigns WHERE owner_user_id=? AND name=? LIMIT 1');
        $stmt->execute([$ownerUserId, 'Персональная ссылка']);
        $campaign = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($campaign) {
            return $campaign;
        }
        $profile = $this->ensureProfile($ownerUserId);
        $id = Id::uuid();
        try {
            Database::connection()->prepare('INSERT INTO referral_campaigns (id,owner_user_id,name,code,is_active,created_at,updated_at) VALUES (?,?,?, ?,1,?,?)')
                ->execute([$id, $ownerUserId, 'Персональная ссылка', $profile['referral_code'], Database::now(), Database::now()]);
        } catch (\PDOException $exception) {
            if ((string) $exception->getCode() !== '23000') {
                throw $exception;
            }
        }
        $stmt = Database::connection()->prepare('SELECT * FROM referral_campaigns WHERE owner_user_id=? AND code=? LIMIT 1');
        $stmt->execute([$ownerUserId, $profile['referral_code']]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Не удалось создать персональную реферальную ссылку.');
    }
}
