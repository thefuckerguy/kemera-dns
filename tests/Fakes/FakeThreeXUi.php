<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Tests\Fakes;

use RuntimeException;

final class FakeThreeXUi
{
    /** @var list<array{operation:string,email:string}> */
    private array $calls = [];

    private readonly ?\Closure $beforeEffect;

    public function __construct(private bool $fail = false, private readonly ?string $callLog = null, ?callable $beforeEffect = null)
    {
        $this->beforeEffect = $beforeEffect !== null ? \Closure::fromCallable($beforeEffect) : null;
    }

    public function provision(array $client, array $inboundIds): array
    {
        $this->record('provision', (string) $client['email']);
        $this->maybeFail();
        return ['verified' => ['client' => ['subId' => (string) $client['subId']], 'inboundIds' => $inboundIds]];
    }

    public function clientLinks(string $email, string $subId): array
    {
        return ['vless://' . rawurlencode($subId) . '@vpn.example.test:443#fixture'];
    }

    public function update(string $email, string $uuid, array $inboundIds, array $changes): array
    {
        $this->record('update', $email);
        $this->maybeFail();
        return ['success' => true];
    }

    public function resetTraffic(string $email, array $inboundIds): void
    {
        $this->record('reset', $email);
        $this->maybeFail();
    }

    public function disable(string $email, string $uuid, array $inboundIds): array
    {
        $this->record('disable', $email);
        $this->maybeFail();
        return ['success' => true];
    }

    public function delete(string $email, string $uuid, array $inboundIds): array
    {
        $this->record('delete', $email);
        $this->maybeFail();
        return ['success' => true];
    }

    /** @return list<array{operation:string,email:string}> */
    public function calls(): array
    {
        return $this->calls;
    }

    private function record(string $operation, string $email): void
    {
        $this->calls[] = ['operation' => $operation, 'email' => $email];
        if ($this->callLog !== null) {
            file_put_contents($this->callLog, $operation . ':' . $email . PHP_EOL, FILE_APPEND | LOCK_EX);
        }
        if ($this->beforeEffect !== null) {
            ($this->beforeEffect)($operation, $email);
        }
    }

    private function maybeFail(): void
    {
        if ($this->fail) {
            throw new RuntimeException('Synthetic 3X-UI timeout');
        }
    }
}
