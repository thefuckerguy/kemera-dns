<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Tests\Fakes;

use Vpn\Cabinet\Core\HttpClient;
use Vpn\Cabinet\Telegram\TelegramApi;

final class FakeTelegram
{
    public readonly FakeHttpTransport $transport;
    public readonly TelegramApi $api;

    public function __construct()
    {
        $this->transport = new FakeHttpTransport();
        $this->api = new TelegramApi(
            '000000000:test-fixture-token',
            new HttpClient(FakeHttpTransport::policy(), $this->transport),
        );
    }

    public function reply(string $method, mixed $result = true): self
    {
        $this->transport->enqueueJson('/' . $method, ['ok' => true, 'result' => $result]);
        return $this;
    }
}
