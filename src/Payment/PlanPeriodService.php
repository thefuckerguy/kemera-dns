<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Payment;

use PDO;
use RuntimeException;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Core\Id;

final class PlanPeriodService
{
    public const PURCHASE = 'purchase';
    public const RENEWAL = 'renewal';

    public function forPlan(int $planId, string $type, bool $activeOnly = true): array
    {
        self::assertType($type);
        $sql = 'SELECT * FROM plan_periods WHERE plan_id=? AND period_type=?';
        if ($activeOnly) {
            $sql .= ' AND is_active=1';
        }
        $sql .= ' ORDER BY sort_order,duration_days,period_key';
        $stmt = Database::connection()->prepare($sql);
        $stmt->execute([$planId, $type]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function resolve(array $plan, string $type, ?string $periodKey = null): array
    {
        self::assertType($type);
        $periodKey = trim((string) $periodKey);
        $periods = $this->forPlan((int) $plan['id'], $type);
        if ($periods === []) {
            return self::fallback($plan, $type);
        }
        if ($periodKey === '' || $periodKey === '0') {
            return $periods[0];
        }
        foreach ($periods as $period) {
            if (hash_equals((string) $period['period_key'], $periodKey)) {
                return $period;
            }
        }
        throw new RuntimeException('Выбранный срок больше недоступен. Обновите страницу и выберите срок заново.');
    }

    public static function fallback(array $plan, string $type): array
    {
        self::assertType($type);
        return [
            'period_key' => '',
            'plan_id' => (int) $plan['id'],
            'period_type' => $type,
            'duration_days' => max(1, (int) ($plan['duration_days'] ?? 30)),
            'price_rub' => max(0, (float) ($plan['price_rub'] ?? 0)),
            'price_crypto' => max(0, (float) ($plan['price_crypto'] ?? 0)),
            'crypto_asset' => strtoupper(trim((string) ($plan['crypto_asset'] ?? 'USDT'))) ?: 'USDT',
            'is_free' => 0,
            'sort_order' => 100,
            'is_active' => 1,
        ];
    }

    public static function normalizePosted(mixed $rows, string $type): array
    {
        self::assertType($type);
        if (!is_array($rows)) {
            return [];
        }
        $result = [];
        $durations = [];
        $sberEnabled = (bool) Config::get('pricing.sber_usdt_enabled', true);
        $sberRate = (float) Config::get('pricing.sber_usd_sell_rate', 0);
        foreach (array_values($rows) as $index => $row) {
            if (!is_array($row)) {
                continue;
            }
            $durationRaw = trim((string) ($row['duration_days'] ?? ''));
            $rubRaw = trim((string) ($row['price_rub'] ?? ''));
            $cryptoRaw = trim((string) ($row['price_crypto'] ?? ''));
            if ($durationRaw === '' && $rubRaw === '' && $cryptoRaw === '') {
                continue;
            }
            $duration = (int) $durationRaw;
            if ($duration < 1 || $duration > 3650) {
                throw new RuntimeException('Срок должен быть от 1 до 3650 дней.');
            }
            if (isset($durations[$duration])) {
                throw new RuntimeException('Срок ' . $duration . ' дней указан дважды в одном списке.');
            }
            $durations[$duration] = true;
            $rub = self::price($rubRaw);
            $crypto = self::price($cryptoRaw);
            $isFree = !empty($row['is_free']) ? 1 : 0;
            $asset = strtoupper(trim((string) ($row['crypto_asset'] ?? 'USDT')));
            if (!preg_match('/^[A-Z0-9]{2,16}$/', $asset)) {
                throw new RuntimeException('Укажите корректное название криптоактива.');
            }
            if ($sberEnabled && $sberRate > 0) {
                $crypto = SberUsdtPricingService::convertRub($rub, $sberRate);
                $asset = 'USDT';
            }
            if ($isFree === 1) {
                $rub = 0.0;
                $crypto = 0.0;
            }
            $key = trim((string) ($row['period_key'] ?? ''));
            if (!preg_match('/^[a-f0-9-]{36}$/i', $key)) {
                $key = Id::uuid();
            }
            $result[] = [
                'period_key' => $key,
                'period_type' => $type,
                'duration_days' => $duration,
                'price_rub' => $rub,
                'price_crypto' => $crypto,
                'crypto_asset' => $asset,
                'is_free' => $isFree,
                'sort_order' => ($index + 1) * 10,
                'is_active' => 1,
            ];
        }
        return $result;
    }

    public static function replace(PDO $pdo, int $planId, array $purchasePeriods, array $renewalPeriods): void
    {
        $pdo->prepare('DELETE FROM plan_periods WHERE plan_id=?')->execute([$planId]);
        $stmt = $pdo->prepare(
            'INSERT INTO plan_periods
             (period_key,plan_id,period_type,duration_days,price_rub,price_crypto,crypto_asset,is_free,sort_order,is_active,updated_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?)'
        );
        foreach (array_merge($purchasePeriods, $renewalPeriods) as $period) {
            $stmt->execute([
                $period['period_key'],
                $planId,
                $period['period_type'],
                $period['duration_days'],
                $period['price_rub'],
                $period['price_crypto'],
                $period['crypto_asset'],
                $period['is_free'] ?? 0,
                $period['sort_order'],
                $period['is_active'],
                Database::now(),
            ]);
        }
    }

    private static function price(string $value): float
    {
        $normalized = str_replace([' ', ','], ['', '.'], $value);
        if ($normalized === '') {
            return 0.0;
        }
        if (!is_numeric($normalized) || (float) $normalized < 0) {
            throw new RuntimeException('Цена должна быть числом не меньше нуля.');
        }
        return round((float) $normalized, 8);
    }

    private static function assertType(string $type): void
    {
        if (!in_array($type, [self::PURCHASE, self::RENEWAL], true)) {
            throw new RuntimeException('Неизвестный тип срока тарифа.');
        }
    }
}
