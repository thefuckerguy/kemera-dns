<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Tests\Fakes;

use RuntimeException;

final class FakeSmtp
{
    /** @var list<array{to:string,subject:string,body:string}> */
    private array $messages = [];

    public function send(string $to, string $subject, string $body): void
    {
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Fake SMTP rejected invalid recipient.');
        }
        $this->messages[] = ['to' => strtolower($to), 'subject' => $subject, 'body' => $body];
    }

    /** @return list<array{to:string,subject:string,body:string}> */
    public function messages(): array
    {
        return $this->messages;
    }
}
