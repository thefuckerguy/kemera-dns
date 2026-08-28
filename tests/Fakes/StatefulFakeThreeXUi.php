<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Tests\Fakes;

use RuntimeException;

/**
 * In-process stateful 3X-UI model for retry/fault tests. It distinguishes API
 * calls from remote effects, so timeout-after-commit can be verified without
 * pretending a second idempotent request created a second client.
 */
final class StatefulFakeThreeXUi
{
    /** @var array<string,array{email:string,sub_id:string,enabled:bool,inbound_ids:list<int>}> */
    private array $clients = [];
    /** @var list<array{operation:string,key:string}> */
    private array $calls = [];
    /** @var list<array{operation:string,key:string}> */
    private array $effects = [];
    /** @var array<string,list<string>> */
    private array $faults = [];

    public function __construct(private bool $available = true)
    {
    }

    public function setAvailable(bool $available): self
    {
        $this->available = $available;
        return $this;
    }

    public function fault(string $operation, string $fault): self
    {
        if (!in_array($operation, ['provision', 'disable', 'delete'], true)) {
            throw new RuntimeException('Unknown stateful fake operation.');
        }
        if (!in_array($fault, ['timeout_before', 'timeout_after'], true)) {
            throw new RuntimeException('Unknown stateful fake fault.');
        }
        $this->faults[$operation][] = $fault;
        return $this;
    }

    public function provision(array $client, array $inboundIds): array
    {
        $key = $this->key((string) ($client['id'] ?? ''));
        $this->recordCall('provision', $key);
        $fault = $this->before('provision');
        if (!isset($this->clients[$key])) {
            $this->clients[$key] = [
                'email' => (string) ($client['email'] ?? ''),
                'sub_id' => (string) ($client['subId'] ?? ''),
                'enabled' => true,
                'inbound_ids' => array_values(array_unique(array_map('intval', $inboundIds))),
            ];
            $this->recordEffect('provision', $key);
        } else {
            $this->clients[$key]['enabled'] = true;
            $this->clients[$key]['inbound_ids'] = array_values(array_unique(array_map('intval', $inboundIds)));
        }
        $this->after('provision', $fault);
        return [
            'verified' => [
                'client' => ['subId' => $this->clients[$key]['sub_id']],
                'inboundIds' => $this->clients[$key]['inbound_ids'],
            ],
        ];
    }

    public function clientLinks(string $email, string $subId): array
    {
        return ['vless://' . rawurlencode($subId) . '@vpn.example.test:443#stateful-fixture'];
    }

    public function update(string $email, string $uuid, array $inboundIds, array $changes): array
    {
        if (array_key_exists('enable', $changes) && !$changes['enable']) {
            $this->disable($email, $uuid, $inboundIds);
        }
        return ['success' => true];
    }

    public function disable(string $email, string $uuid, array $inboundIds): array
    {
        $key = $this->key($uuid);
        $this->recordCall('disable', $key);
        $fault = $this->before('disable');
        if (isset($this->clients[$key]) && $this->clients[$key]['enabled']) {
            $this->clients[$key]['enabled'] = false;
            $this->recordEffect('disable', $key);
        }
        $this->after('disable', $fault);
        return ['success' => true, 'verified' => !($this->clients[$key]['enabled'] ?? false)];
    }

    public function delete(string $email, string $uuid, array $inboundIds): array
    {
        $key = $this->key($uuid);
        $this->recordCall('delete', $key);
        $fault = $this->before('delete');
        if (isset($this->clients[$key])) {
            unset($this->clients[$key]);
            $this->recordEffect('delete', $key);
        }
        $this->after('delete', $fault);
        return ['success' => true, 'verified' => !isset($this->clients[$key])];
    }

    public function isEnabled(string $key): bool
    {
        return (bool) ($this->clients[$key]['enabled'] ?? false);
    }

    /** @return list<array{operation:string,key:string}> */
    public function calls(): array
    {
        return $this->calls;
    }

    /** @return list<array{operation:string,key:string}> */
    public function effects(): array
    {
        return $this->effects;
    }

    public function effectCount(string $operation): int
    {
        return count(array_filter($this->effects, static fn (array $effect): bool => $effect['operation'] === $operation));
    }

    private function before(string $operation): ?string
    {
        if (!$this->available) {
            throw new RuntimeException('Synthetic 3X-UI node unavailable');
        }
        $faults = $this->faults[$operation] ?? [];
        $fault = array_shift($faults);
        $this->faults[$operation] = $faults;
        if ($fault === 'timeout_before') {
            throw new RuntimeException('Synthetic 3X-UI timeout before effect');
        }
        return $fault;
    }

    private function after(string $operation, ?string $fault): void
    {
        if ($fault === 'timeout_after') {
            throw new RuntimeException('Synthetic 3X-UI timeout after effect');
        }
    }

    private function key(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            throw new RuntimeException('Stateful fake remote idempotency key is empty.');
        }
        return $value;
    }

    private function recordCall(string $operation, string $key): void
    {
        $this->calls[] = ['operation' => $operation, 'key' => $key];
    }

    private function recordEffect(string $operation, string $key): void
    {
        $this->effects[] = ['operation' => $operation, 'key' => $key];
    }
}
