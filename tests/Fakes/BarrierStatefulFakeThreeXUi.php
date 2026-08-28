<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Tests\Fakes;

use RuntimeException;

/**
 * Process-shared 3X-UI model for deterministic lease/reconciliation tests.
 *
 * Remote clients, calls, effective mutations, and one-shot faults live in one
 * JSON file guarded by flock. The optional control file lets a test hold a
 * lease winner inside the remote call until the peer has attempted takeover.
 */
final class BarrierStatefulFakeThreeXUi
{
    public function __construct(
        private readonly string $statePath,
        private readonly string $controlPath,
        private readonly string $workerId,
        private readonly string $mode,
        private readonly int $nodeId,
    ) {
    }

    /**
     * @param list<array{node_id:int,key:string,email:string,enabled:bool}> $clients
     * @param array<string,list<string>> $faults keyed by "node_id:operation"
     */
    public static function initialize(string $statePath, array $clients, array $faults = []): void
    {
        $remote = [];
        foreach ($clients as $client) {
            $key = self::clientKey((int) $client['node_id'], (string) $client['key']);
            $remote[$key] = [
                'node_id' => (int) $client['node_id'],
                'key' => (string) $client['key'],
                'email' => (string) $client['email'],
                'enabled' => (bool) $client['enabled'],
            ];
        }
        $state = ['clients' => $remote, 'calls' => [], 'effects' => [], 'faults' => $faults];
        $encoded = json_encode($state, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (file_put_contents($statePath, $encoded, LOCK_EX) === false) {
            throw new RuntimeException('Cannot initialize process-shared fake 3X-UI state.');
        }
        @chmod($statePath, 0600);
    }

    /** @return array{clients:array<string,array<string,mixed>>,calls:list<array<string,mixed>>,effects:list<array<string,mixed>>,faults:array<string,list<string>>} */
    public static function state(string $statePath): array
    {
        return self::lockedState($statePath, static fn (array $state): array => [$state, $state]);
    }

    public function disable(string $email, string $uuid, array $inboundIds): array
    {
        return $this->mutate('disable', $email, $uuid, static function (array &$state, string $clientKey): bool {
            if (!isset($state['clients'][$clientKey]) || !$state['clients'][$clientKey]['enabled']) {
                return false;
            }
            $state['clients'][$clientKey]['enabled'] = false;
            return true;
        });
    }

    public function delete(string $email, string $uuid, array $inboundIds): array
    {
        return $this->mutate('delete', $email, $uuid, static function (array &$state, string $clientKey): bool {
            if (!isset($state['clients'][$clientKey])) {
                return false;
            }
            unset($state['clients'][$clientKey]);
            return true;
        });
    }

    /** @param callable(array<string,mixed>&,string):bool $effect */
    private function mutate(string $operation, string $email, string $uuid, callable $effect): array
    {
        $uuid = trim($uuid);
        if ($uuid === '') {
            throw new RuntimeException('Process-shared fake remote idempotency key is empty.');
        }
        $clientKey = self::clientKey($this->nodeId, $uuid);
        $faultKey = $this->nodeId . ':' . $operation;
        $fault = self::lockedState($this->statePath, function (array $state) use ($operation, $email, $uuid, $faultKey): array {
            $state['calls'][] = [
                'operation' => $operation,
                'node_id' => $this->nodeId,
                'key' => $uuid,
                'email' => $email,
                'worker' => $this->workerId,
            ];
            $queue = $state['faults'][$faultKey] ?? [];
            $fault = array_shift($queue);
            $state['faults'][$faultKey] = $queue;
            return [$state, is_string($fault) ? $fault : null];
        });

        $this->appendControl('remote-enter:' . $this->workerId . ':' . $operation . ':' . $this->nodeId);
        if ($fault === 'timeout_before') {
            throw new RuntimeException('Synthetic process-shared 3X-UI timeout before effect');
        }

        if ($this->mode === 'parallel') {
            $this->waitForControl(function (array $events): bool {
                foreach ($events as $event) {
                    if ((str_starts_with($event, 'local-done:') || str_starts_with($event, 'remote-enter:'))
                        && !str_contains($event, ':' . $this->workerId)
                    ) {
                        return true;
                    }
                }
                return false;
            }, 'Parallel revoke peer did not attempt the lease while the winner was inside 3X-UI.');
        } elseif ($this->mode === 'hung-handoff' && $this->workerId === 'worker-a') {
            $this->appendControl('hung-owner-leased');
            $this->waitForControl(
                static fn (array $events): bool => in_array('handoff-release', $events, true),
                'Hung revoke owner was not released by the lease reclaimer.',
            );
        }

        $changed = self::lockedState($this->statePath, function (array $state) use ($effect, $operation, $clientKey, $uuid): array {
            $changed = $effect($state, $clientKey);
            if ($changed) {
                $state['effects'][] = [
                    'operation' => $operation,
                    'node_id' => $this->nodeId,
                    'key' => $uuid,
                    'worker' => $this->workerId,
                ];
            }
            return [$state, $changed];
        });
        if ($fault === 'timeout_after') {
            throw new RuntimeException('Synthetic process-shared 3X-UI timeout after effect');
        }
        return ['success' => true, 'verified' => true, 'changed' => $changed];
    }

    private function appendControl(string $event): void
    {
        if (file_put_contents($this->controlPath, $event . PHP_EOL, FILE_APPEND | LOCK_EX) === false) {
            throw new RuntimeException('Cannot append process-shared fake barrier event.');
        }
    }

    /** @param callable(list<string>):bool $predicate */
    private function waitForControl(callable $predicate, string $error): void
    {
        $deadline = microtime(true) + 10;
        do {
            $events = is_file($this->controlPath)
                ? (file($this->controlPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [])
                : [];
            if ($predicate(array_values(array_unique($events)))) {
                return;
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        throw new RuntimeException($error);
    }

    /**
     * @template T
     * @param callable(array<string,mixed>):array{0:array<string,mixed>,1:T} $callback
     * @return T
     */
    private static function lockedState(string $statePath, callable $callback): mixed
    {
        $handle = fopen($statePath, 'c+');
        if ($handle === false || !flock($handle, LOCK_EX)) {
            throw new RuntimeException('Cannot lock process-shared fake 3X-UI state.');
        }
        try {
            rewind($handle);
            $contents = stream_get_contents($handle);
            $state = is_string($contents) && trim($contents) !== '' ? json_decode($contents, true) : null;
            if (!is_array($state)) {
                throw new RuntimeException('Process-shared fake 3X-UI state is invalid.');
            }
            [$state, $result] = $callback($state);
            $encoded = json_encode($state, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            rewind($handle);
            if (!ftruncate($handle, 0) || fwrite($handle, $encoded) === false || !fflush($handle)) {
                throw new RuntimeException('Cannot persist process-shared fake 3X-UI state.');
            }
            return $result;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    private static function clientKey(int $nodeId, string $uuid): string
    {
        return $nodeId . ':' . trim($uuid);
    }
}
