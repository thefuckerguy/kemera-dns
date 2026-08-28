<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Tests\Fakes;

use Vpn\Cabinet\Core\HttpClient;
use Vpn\Cabinet\Payment\CryptoPayGateway;

final class FakeCryptoPay
{
    public readonly FakeHttpTransport $transport;
    public readonly CryptoPayGateway $gateway;

    public function __construct()
    {
        $this->transport = new FakeHttpTransport();
        $this->gateway = new CryptoPayGateway(new HttpClient(FakeHttpTransport::policy(), $this->transport));
    }

    public function invoice(array $invoice): self
    {
        $this->transport->enqueueJson('/createInvoice', ['ok' => true, 'result' => $invoice]);
        return $this;
    }
}
