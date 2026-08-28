<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Payment;

use RuntimeException;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\HttpClient;
use Vpn\Cabinet\Domain\UserService;

final class YooKassaGateway
{
    private const API_URL = 'https://api.yookassa.ru/v3';

    public function __construct(private readonly HttpClient $http = new HttpClient())
    {
    }

    public function createPayment(array $order, array $plan, array $user): array
    {
        $this->assertConfigured();
        $amount = number_format((float) $order['amount'], 2, '.', '');
        $description = mb_substr((string) ($plan['payment_description'] ?? ('DNS «' . $plan['name'] . '», ' . $plan['duration_days'] . ' дней')), 0, 128);
        $payload = [
            'amount' => ['value' => $amount, 'currency' => 'RUB'],
            'capture' => true,
            'confirmation' => [
                'type' => 'redirect',
                'return_url' => (string) ($plan['return_url'] ?? (rtrim((string) Config::get('app.cabinet_url'), '/') . '/payment/success?order=' . rawurlencode((string) $order['public_id']))),
            ],
            'description' => $description,
            'metadata' => [
                'order_id' => (string) $order['public_id'],
                'user_id' => (string) $user['id'],
                'plan_id' => (string) ($plan['id'] ?? 0),
                'payment_type' => (string) ($plan['payment_type'] ?? 'subscription'),
            ],
        ];

        if (Config::get('yookassa.receipt_enabled', true)) {
            $email = UserService::receiptEmail($user);
            if ($email === '') {
                throw new RuntimeException('Для оплаты через ЮKassa сначала укажите email для чека');
            }
            $receiptDescription = trim((string) Config::get('yookassa.receipt_description', ''));
            if ($receiptDescription !== '') {
                $receiptDescription = strtr($receiptDescription, [
                    '{name}' => (string) ($plan['name'] ?? ''),
                    '{days}' => (string) ($plan['duration_days'] ?? 0),
                    '{order}' => (string) ($order['public_id'] ?? ''),
                ]);
            } else {
                $receiptDescription = $description;
            }
            $payload['receipt'] = [
                'customer' => ['email' => $email],
                'items' => [[
                    'description' => mb_substr($receiptDescription, 0, 128),
                    'quantity' => '1.00',
                    'amount' => ['value' => $amount, 'currency' => 'RUB'],
                    'vat_code' => (int) Config::get('yookassa.vat_code', 1),
                    'payment_mode' => 'full_payment',
                    'payment_subject' => 'service',
                ]],
            ];
            $taxSystemCode = (int) Config::get('yookassa.tax_system_code', 0);
            if ($taxSystemCode >= 1 && $taxSystemCode <= 6) {
                $payload['receipt']['tax_system_code'] = $taxSystemCode;
            }
        }

        $response = $this->http->request(
            'POST',
            self::API_URL . '/payments',
            ['Idempotence-Key' => (string) $order['idempotency_key']],
            $payload,
            true,
            $this->basicAuth()
        );
        if ($response['status'] < 200 || $response['status'] >= 300 || !is_array($response['json'])) {
            throw new RuntimeException('ЮKassa отклонила создание платежа: ' . $this->apiError($response));
        }
        return $response['json'];
    }

    /**
     * Starts a zero-amount saved-method binding on the hosted YooKassa page.
     * Card data never crosses the Cabinet boundary.
     *
     * @return array<string,mixed>
     */
    public function createPaymentMethodBinding(
        string $mandateId,
        string $idempotencyKey,
        string $returnUrl,
    ): array {
        $this->assertConfigured();
        $response = $this->http->request(
            'POST',
            self::API_URL . '/payment_methods',
            ['Idempotence-Key' => $idempotencyKey],
            [
                'type' => 'bank_card',
                'confirmation' => [
                    'type' => 'redirect',
                    'return_url' => $returnUrl,
                ],
                'metadata' => ['recurring_mandate_id' => $mandateId],
            ],
            true,
            $this->basicAuth(),
        );
        if ($response['status'] < 200 || $response['status'] >= 300 || !is_array($response['json'])) {
            throw new RuntimeException('ЮKassa отклонила привязку способа оплаты: ' . $this->apiError($response));
        }
        return $response['json'];
    }

    /** @return array<string,mixed> */
    public function getPaymentMethod(string $paymentMethodId): array
    {
        $this->assertConfigured();
        $response = $this->http->request(
            'GET',
            self::API_URL . '/payment_methods/' . rawurlencode($paymentMethodId),
            [],
            null,
            true,
            $this->basicAuth(),
        );
        if ($response['status'] !== 200 || !is_array($response['json'])) {
            throw new RuntimeException('Не удалось подтвердить привязку в ЮKassa: ' . $this->apiError($response));
        }
        return $response['json'];
    }

    /**
     * Creates an off-session payment with a saved provider method. The
     * idempotency key belongs to a single renewal_attempt and is reused after
     * transport timeouts or local crashes.
     *
     * @param array<string,mixed> $attempt
     * @param array<string,mixed> $mandate
     * @param array<string,mixed> $user
     * @param array<string,mixed> $plan
     * @return array<string,mixed>
     */
    public function createRecurringPayment(array $attempt, array $mandate, array $user, array $plan): array
    {
        $this->assertConfigured();
        $amount = number_format((float) $attempt['expected_amount'], 2, '.', '');
        $description = mb_substr(
            'Автопродление «' . (string) $plan['name'] . '» на ' . (int) $attempt['renewal_period_days'] . ' дней',
            0,
            128,
        );
        $payload = [
            'amount' => ['value' => $amount, 'currency' => (string) $attempt['currency']],
            'capture' => true,
            'payment_method_id' => (string) $mandate['provider_payment_method_ref'],
            'description' => $description,
            'metadata' => [
                'recurring_attempt_id' => (string) $attempt['id'],
                'subscription_id' => (string) $attempt['subscription_id'],
            ],
        ];
        if (Config::get('yookassa.receipt_enabled', true)) {
            $email = UserService::receiptEmail($user);
            if ($email === '') {
                throw new RuntimeException('Для автопродления через ЮKassa требуется email для чека');
            }
            $payload['receipt'] = [
                'customer' => ['email' => $email],
                'items' => [[
                    'description' => $description,
                    'quantity' => '1.00',
                    'amount' => ['value' => $amount, 'currency' => (string) $attempt['currency']],
                    'vat_code' => (int) Config::get('yookassa.vat_code', 1),
                    'payment_mode' => 'full_payment',
                    'payment_subject' => 'service',
                ]],
            ];
            $taxSystemCode = (int) Config::get('yookassa.tax_system_code', 0);
            if ($taxSystemCode >= 1 && $taxSystemCode <= 6) {
                $payload['receipt']['tax_system_code'] = $taxSystemCode;
            }
        }
        $response = $this->http->request(
            'POST',
            self::API_URL . '/payments',
            ['Idempotence-Key' => (string) $attempt['idempotency_key']],
            $payload,
            true,
            $this->basicAuth(),
        );
        if ($response['status'] < 200 || $response['status'] >= 300 || !is_array($response['json'])) {
            throw new RuntimeException('ЮKassa отклонила автопродление: ' . $this->apiError($response));
        }
        return $response['json'];
    }

    public function getPayment(string $paymentId): array
    {
        $this->assertConfigured();
        $response = $this->http->request('GET', self::API_URL . '/payments/' . rawurlencode($paymentId), [], null, true, $this->basicAuth());
        if ($response['status'] !== 200 || !is_array($response['json'])) {
            throw new RuntimeException('Не удалось подтвердить платеж в ЮKassa: ' . $this->apiError($response));
        }
        return $response['json'];
    }

    /** @return array<string,mixed> */
    public function getRefund(string $refundId): array
    {
        $this->assertConfigured();
        $response = $this->http->request('GET', self::API_URL . '/refunds/' . rawurlencode($refundId), [], null, true, $this->basicAuth());
        if ($response['status'] !== 200 || !is_array($response['json'])) {
            throw new RuntimeException('Не удалось подтвердить возврат в ЮKassa: ' . $this->apiError($response));
        }
        return $response['json'];
    }

    private function assertConfigured(): void
    {
        if ((string) Config::get('yookassa.shop_id') === '' || (string) Config::get('yookassa.secret_key') === '') {
            throw new RuntimeException('YOOKASSA_SHOP_ID или YOOKASSA_SECRET_KEY не задан');
        }
    }

    private function basicAuth(): string
    {
        return (string) Config::get('yookassa.shop_id') . ':' . (string) Config::get('yookassa.secret_key');
    }

    private function apiError(array $response): string
    {
        $json = $response['json'];
        if (is_array($json)) {
            return (string) ($json['description'] ?? $json['code'] ?? 'неизвестная ошибка');
        }
        return 'HTTP ' . $response['status'] . ' ' . mb_substr((string) $response['body'], 0, 300);
    }
}
