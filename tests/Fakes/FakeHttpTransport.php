<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Tests\Fakes;

use RuntimeException;
use Vpn\Cabinet\Core\OutboundUrlPolicy;

final class FakeHttpTransport
{
    /** @var list<array{match:callable,response:array|callable}> */
    private array $queue = [];
    /** @var list<array{method:string,url:string,header_names:list<string>,body_type:string,tls:bool,basic_auth:bool,idempotency_key_hash:?string}> */
    private array $calls = [];

    public function enqueue(string|callable $match, array|callable $response): self
    {
        $matcher = is_string($match)
            ? static fn (string $method, string $url): bool => str_contains($url, $match)
            : $match;
        $this->queue[] = ['match' => $matcher, 'response' => $response];
        return $this;
    }

    public function enqueueJson(string $match, array $payload, int $status = 200, array $headers = []): self
    {
        return $this->enqueue($match, [
            'status' => $status,
            'headers' => $headers,
            'body' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'json' => $payload,
        ]);
    }

    public function __invoke(
        string $method,
        string $url,
        array $headers,
        array|string|null $body,
        bool $verifyTls,
        ?string $basicAuth,
        int $timeout,
        object $prepared,
    ): array {
        $this->calls[] = [
            'method' => $method,
            'url' => self::redact($url),
            'header_names' => array_values(array_map('strtolower', array_keys($headers))),
            'body_type' => is_array($body) ? 'array' : get_debug_type($body),
            'tls' => $verifyTls,
            'basic_auth' => $basicAuth !== null,
            'idempotency_key_hash' => isset($headers['Idempotence-Key'])
                ? hash('sha256', (string) $headers['Idempotence-Key'])
                : null,
        ];
        foreach ($this->queue as $index => $queued) {
            if (($queued['match'])($method, $url, $headers, $body, $prepared)) {
                array_splice($this->queue, $index, 1);
                $response = is_callable($queued['response'])
                    ? ($queued['response'])($method, $url, $headers, $body, $verifyTls, $basicAuth, $timeout, $prepared)
                    : $queued['response'];
                return $response;
            }
        }
        throw new RuntimeException('Fake transport has no response for ' . $method . ' ' . self::redact($url));
    }

    /** @return list<array{method:string,url:string,header_names:list<string>,body_type:string,tls:bool,basic_auth:bool,idempotency_key_hash:?string}> */
    public function calls(): array
    {
        return $this->calls;
    }

    public function pendingResponses(): int
    {
        return count($this->queue);
    }

    public static function policy(): OutboundUrlPolicy
    {
        return new OutboundUrlPolicy(
            resolver: static fn (string $host): array => ['93.184.216.34'],
            allowedSchemes: ['https'],
            allowedHttpsPorts: [443, 8443],
        );
    }

    private static function redact(string $url): string
    {
        return preg_replace('#/bot[^/]+/#', '/bot[redacted]/', $url) ?? $url;
    }
}
