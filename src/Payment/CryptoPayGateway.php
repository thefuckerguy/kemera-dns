<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Payment;

use RuntimeException;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\HttpClient;

final class CryptoPayGateway
{
    public function __construct(private readonly HttpClient $http = new HttpClient())
    {
    }

    public function createInvoice(array $order, array $plan): array
    {
        $token = (string) Config::get('cryptopay.token');
        if ($token === '') {
            throw new RuntimeException('CRYPTOPAY_TOKEN не задан');
        }
        $description = (string) ($plan['payment_description'] ?? ('DNS «' . $plan['name'] . '», ' . $plan['duration_days'] . ' дней'));
        $payload = [
            'currency_type' => 'crypto',
            'asset' => strtoupper((string) $plan['crypto_asset']),
            'amount' => self::decimal($order['amount']),
            'description' => mb_substr($description, 0, 1024),
            'payload' => (string) $order['public_id'],
            'expires_in' => 3600,
            'allow_comments' => false,
            'allow_anonymous' => false,
            'paid_btn_name' => 'callback',
            'paid_btn_url' => (string) ($plan['return_url'] ?? (rtrim((string) Config::get('app.cabinet_url'), '/') . '/payment/success?order=' . rawurlencode((string) $order['public_id']))),
        ];
        $response = $this->http->request(
            'POST',
            (string) Config::get('cryptopay.api_url') . '/createInvoice',
            ['Crypto-Pay-API-Token' => $token],
            $payload
        );
        $json = $response['json'];
        if ($response['status'] !== 200 || !is_array($json) || ($json['ok'] ?? false) !== true || !is_array($json['result'] ?? null)) {
            throw new RuntimeException('Crypto Pay отклонил создание счета: ' . self::apiError($json, $response['body']));
        }
        return $json['result'];
    }

    public function verifyWebhook(string $rawBody, string $signature): bool
    {
        $token = (string) Config::get('cryptopay.token');
        if ($token === '' || $signature === '') {
            return false;
        }
        $secret = hash('sha256', $token, true);
        $expected = hash_hmac('sha256', $rawBody, $secret);
        return hash_equals($expected, strtolower(trim($signature)));
    }

    private static function decimal(mixed $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 8, '.', ''), '0'), '.');
    }

    private static function apiError(mixed $json, string $fallback): string
    {
        if (is_array($json)) {
            return (string) ($json['error']['name'] ?? $json['error']['code'] ?? $json['error'] ?? 'неизвестная ошибка');
        }
        return mb_substr($fallback, 0, 500);
    }
}
