<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Tests\Fakes;

use Vpn\Cabinet\Core\HttpClient;
use Vpn\Cabinet\Payment\YooKassaGateway;

final class FakeYooKassa
{
    public readonly FakeHttpTransport $transport;
    public readonly YooKassaGateway $gateway;

    public function __construct()
    {
        $this->transport = new FakeHttpTransport();
        $this->gateway = new YooKassaGateway(new HttpClient(FakeHttpTransport::policy(), $this->transport));
    }

    public function payment(array $payment): self
    {
        $this->transport->enqueueJson('/payments/', $payment);
        return $this;
    }

    public function binding(array $paymentMethod): self
    {
        $this->transport->enqueue(
            static fn (string $method, string $url): bool => $method === 'POST' && str_ends_with($url, '/payment_methods'),
            [
                'status' => 200,
                'headers' => [],
                'body' => json_encode($paymentMethod, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                'json' => $paymentMethod,
            ],
        );
        return $this;
    }

    public function paymentMethod(array $paymentMethod): self
    {
        $this->transport->enqueueJson('/payment_methods/', $paymentMethod);
        return $this;
    }

    public function recurring(array|callable $response): self
    {
        $this->transport->enqueue(
            static fn (string $method, string $url): bool => $method === 'POST' && str_ends_with($url, '/payments'),
            $response,
        );
        return $this;
    }

    public function refund(array $refund): self
    {
        $this->transport->enqueueJson('/refunds/', $refund);
        return $this;
    }
}
