<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Payment;

use PDO;
use RuntimeException;
use Throwable;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Core\HttpClient;
use Vpn\Cabinet\Core\Logger;
use Vpn\Cabinet\Core\SettingsService;
use Vpn\Cabinet\Release\ReleaseIdentity;

final class SberUsdtPricingService
{
    public function __construct(
        private readonly HttpClient $http = new HttpClient(),
        private readonly SettingsService $settings = new SettingsService(),
    ) {
    }

    /**
     * @return array{status:string,rate:float,updated_at:string,error:string,plans:int,periods:int,catalog:int}
     */
    public function refresh(bool $force = false): array
    {
        $stored = $this->settings->all();
        $enabled = $this->boolean($stored['pricing.sber_usdt_enabled'] ?? Config::get('pricing.sber_usdt_enabled', true));
        $remoteEnabled = $this->boolean($stored['pricing.sber_remote_refresh_enabled'] ?? Config::get('pricing.sber_remote_refresh_enabled', true));
        $lastRate = (float) ($stored['pricing.sber_usd_sell_rate'] ?? Config::get('pricing.sber_usd_sell_rate', 0));
        $updatedAt = (string) ($stored['pricing.sber_rate_updated_at'] ?? Config::get('pricing.sber_rate_updated_at', ''));
        $source = (string) ($stored['pricing.sber_rate_source'] ?? Config::get('pricing.sber_rate_source', ''));
        if (!$enabled && !$force) {
            return $this->result('disabled', $lastRate, $updatedAt);
        }
        if (!$remoteEnabled && !$force) {
            return $this->result($source === 'manual' ? 'manual' : 'cached', $lastRate, $updatedAt);
        }

        $refreshSeconds = max(300, (int) Config::get('pricing.sber_rate_refresh_seconds', 3600));
        if (!$force && $lastRate > 0 && $updatedAt !== '' && strtotime($updatedAt) !== false && strtotime($updatedAt) > time() - $refreshSeconds) {
            return $this->result('cached', $lastRate, $updatedAt);
        }

        try {
            $response = $this->http->request(
                'GET',
                (string) Config::get('pricing.sber_rate_url'),
                [
                    'Accept' => 'application/json, text/plain, */*',
                    'Accept-Language' => 'ru-RU,ru;q=0.9',
                    'Referer' => 'https://www.sberbank.ru/ru/quotes/currencies',
                    'User-Agent' => 'Mozilla/5.0 (compatible; ' . ReleaseIdentity::current()->userAgent() . '; +https://www.sberbank.ru/ru/quotes/currencies)',
                ],
                null,
                true,
                null,
                20
            );
            if ($response['status'] < 200 || $response['status'] >= 300) {
                if ($response['status'] === 404) {
                    throw new RuntimeException('Публичный источник курса СберБанка больше недоступен (HTTP 404)');
                }
                throw new RuntimeException('Публичный источник СберБанка вернул HTTP ' . $response['status']);
            }
            if (!is_array($response['json'])) {
                throw new RuntimeException($this->nonJsonError($response));
            }
            $rate = self::rateFromPayload($response['json']);
            if ($rate === null || $rate < 10 || $rate > 1000) {
                throw new RuntimeException('В ответе СберБанка не найден корректный курс продажи USD');
            }

            $updatedAt = Database::now();
            $this->settings->saveMany([
                'pricing.sber_usdt_enabled' => $enabled,
                'pricing.sber_usd_sell_rate' => $rate,
                'pricing.sber_rate_updated_at' => $updatedAt,
                'pricing.sber_rate_error' => '',
                'pricing.sber_rate_source' => 'sber',
            ]);
            Config::set('pricing.sber_usdt_enabled', $enabled);
            Config::set('pricing.sber_usd_sell_rate', $rate);
            Config::set('pricing.sber_rate_updated_at', $updatedAt);
            Config::set('pricing.sber_rate_error', '');
            Config::set('pricing.sber_rate_source', 'sber');
            $counts = $this->applyRate($rate);

            return $this->result('updated', $rate, $updatedAt, '', $counts);
        } catch (Throwable $exception) {
            $message = mb_substr($exception->getMessage(), 0, 500);
            try {
                $this->settings->saveMany(['pricing.sber_rate_error' => $message]);
                Config::set('pricing.sber_rate_error', $message);
            } catch (Throwable $settingsException) {
                Logger::warning('Could not save Sber rate error', ['error' => $settingsException->getMessage()]);
            }
            Logger::warning('Sber USDT pricing refresh failed', ['error' => $message, 'last_rate' => $lastRate]);
            return $this->result('failed', $lastRate, $updatedAt, $message);
        }
    }

    /**
     * @return array{status:string,rate:float,updated_at:string,error:string,plans:int,periods:int,catalog:int}
     */
    public function applyManualRate(float $rate): array
    {
        if (!is_finite($rate) || $rate < 10 || $rate > 1000) {
            throw new RuntimeException('Укажите курс от 10 до 1000 ₽ за 1 USDT');
        }

        $rate = round($rate, 4);
        $updatedAt = Database::now();
        $this->settings->saveMany([
            'pricing.sber_usdt_enabled' => true,
            'pricing.sber_remote_refresh_enabled' => false,
            'pricing.sber_usd_sell_rate' => $rate,
            'pricing.sber_rate_updated_at' => $updatedAt,
            'pricing.sber_rate_error' => '',
            'pricing.sber_rate_source' => 'manual',
        ]);
        Config::set('pricing.sber_usdt_enabled', true);
        Config::set('pricing.sber_remote_refresh_enabled', false);
        Config::set('pricing.sber_usd_sell_rate', $rate);
        Config::set('pricing.sber_rate_updated_at', $updatedAt);
        Config::set('pricing.sber_rate_error', '');
        Config::set('pricing.sber_rate_source', 'manual');

        return $this->result('manual', $rate, $updatedAt, '', $this->applyRate($rate));
    }

    /** @return array{plans:int,periods:int,catalog:int} */
    public function applyCachedRate(): array
    {
        if (!(bool) Config::get('pricing.sber_usdt_enabled', true)) {
            return ['plans' => 0, 'periods' => 0, 'catalog' => 0];
        }
        $rate = (float) Config::get('pricing.sber_usd_sell_rate', 0);
        return $rate > 0 ? $this->applyRate($rate) : ['plans' => 0, 'periods' => 0, 'catalog' => 0];
    }

    public static function convertRub(float $rub, float $usdSellRate): float
    {
        if ($rub <= 0 || $usdSellRate <= 0) {
            return 0.0;
        }
        return round($rub / $usdSellRate, 2);
    }

    public static function rateFromPayload(array $payload): ?float
    {
        return self::walkForRate($payload, false);
    }

    /** @return array{plans:int,periods:int,catalog:int} */
    private function applyRate(float $rate): array
    {
        $counts = Database::transaction(static function (PDO $pdo) use ($rate): array {
            $plans = $pdo->query('SELECT id,price_rub,device_price_rub,traffic_price_rub,traffic_reset_price_rub FROM plans')->fetchAll(PDO::FETCH_ASSOC);
            $planUpdate = $pdo->prepare(
                'UPDATE plans SET price_crypto=?,device_price_crypto=?,traffic_price_crypto=?,traffic_reset_price_crypto=?,crypto_asset=? WHERE id=?'
            );
            foreach ($plans as $plan) {
                $planUpdate->execute([
                    self::convertRub((float) $plan['price_rub'], $rate),
                    self::convertRub((float) $plan['device_price_rub'], $rate),
                    self::convertRub((float) $plan['traffic_price_rub'], $rate),
                    self::convertRub((float) $plan['traffic_reset_price_rub'], $rate),
                    'USDT',
                    $plan['id'],
                ]);
            }

            $periods = $pdo->query('SELECT period_key,price_rub FROM plan_periods')->fetchAll(PDO::FETCH_ASSOC);
            $periodUpdate = $pdo->prepare('UPDATE plan_periods SET price_crypto=?,crypto_asset=?,updated_at=? WHERE period_key=?');
            foreach ($periods as $period) {
                $periodUpdate->execute([self::convertRub((float) $period['price_rub'], $rate), 'USDT', Database::now(), $period['period_key']]);
            }

            $catalog = $pdo->query('SELECT code,price_rub FROM catalog_products')->fetchAll(PDO::FETCH_ASSOC);
            $catalogUpdate = $pdo->prepare('UPDATE catalog_products SET price_crypto=?,crypto_asset=?,updated_at=? WHERE code=?');
            foreach ($catalog as $product) {
                $catalogUpdate->execute([self::convertRub((float) $product['price_rub'], $rate), 'USDT', Database::now(), $product['code']]);
            }
            return ['plans' => count($plans), 'periods' => count($periods), 'catalog' => count($catalog)];
        });

        return $counts;
    }

    private static function walkForRate(mixed $value, bool $usdHint): ?float
    {
        if (!is_array($value)) {
            return null;
        }

        $isUsd = $usdHint;
        foreach ($value as $key => $item) {
            $normalizedKey = self::normalizeKey((string) $key);
            if (in_array($normalizedKey, ['isocur', 'isocode', 'currencycode', 'charcode', 'currency', 'code'], true)) {
                $identifier = strtoupper(trim((string) $item));
                if ($identifier === 'USD' || $identifier === '840') {
                    $isUsd = true;
                }
            }
        }

        if ($isUsd) {
            foreach ($value as $key => $item) {
                $normalizedKey = self::normalizeKey((string) $key);
                if (in_array($normalizedKey, ['sell', 'sellvalue', 'sellrate', 'ratesell', 'sale', 'salevalue', 'salerate'], true)) {
                    $rate = self::numericValue($item);
                    if ($rate !== null) {
                        return $rate;
                    }
                }
            }
        }

        foreach ($value as $key => $item) {
            $childHint = $isUsd || in_array(strtoupper(trim((string) $key)), ['USD', '840'], true);
            $rate = self::walkForRate($item, $childHint);
            if ($rate !== null) {
                return $rate;
            }
        }
        return null;
    }

    private static function numericValue(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        if (is_string($value)) {
            $normalized = str_replace([' ', ','], ['', '.'], trim($value));
            return is_numeric($normalized) ? (float) $normalized : null;
        }
        if (is_array($value)) {
            foreach (['value', 'rate', 'amount'] as $key) {
                if (array_key_exists($key, $value)) {
                    return self::numericValue($value[$key]);
                }
            }
        }
        return null;
    }

    private static function normalizeKey(string $key): string
    {
        return strtolower((string) preg_replace('/[^a-z0-9]/i', '', $key));
    }

    private function boolean(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1';
    }

    /** @param array{status:int,headers:array<string,string>,body:string,json:mixed} $response */
    private function nonJsonError(array $response): string
    {
        $contentType = strtolower((string) ($response['headers']['content-type'] ?? ''));
        $body = mb_strtolower(mb_substr(trim($response['body']), 0, 4000));
        $isHtml = str_contains($contentType, 'text/html')
            || str_starts_with($body, '<!doctype html')
            || str_starts_with($body, '<html');
        if ($isHtml && (str_contains($body, 'waf') || str_contains($body, 'user_blocked') || str_contains($body, 'возникла проблема'))) {
            return 'Публичный источник СберБанка заблокировал серверный запрос (WAF)';
        }
        if ($isHtml) {
            return 'Публичный источник СберБанка вернул HTML вместо данных курса';
        }
        return 'Публичный источник СберБанка вернул ответ неизвестного формата';
    }

    /**
     * @param array{plans:int,periods:int,catalog:int} $counts
     * @return array{status:string,rate:float,updated_at:string,error:string,plans:int,periods:int,catalog:int}
     */
    private function result(string $status, float $rate, string $updatedAt, string $error = '', array $counts = ['plans' => 0, 'periods' => 0, 'catalog' => 0]): array
    {
        return [
            'status' => $status,
            'rate' => $rate,
            'updated_at' => $updatedAt,
            'error' => $error,
            'plans' => $counts['plans'],
            'periods' => $counts['periods'],
            'catalog' => $counts['catalog'],
        ];
    }
}
