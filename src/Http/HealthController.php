<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Http;

use Vpn\Cabinet\Health\OperationalHealthService;
use Vpn\Cabinet\Release\ReleaseIdentity;

final class HealthController
{
    public function __construct(private readonly OperationalHealthService $health = new OperationalHealthService())
    {
    }

    public function live(): void
    {
        $identity = ReleaseIdentity::current();
        $this->respond([
            'status' => OperationalHealthService::HEALTHY,
            'live' => true,
            'app_version' => $identity->appVersion(),
            'schema_version' => $identity->schemaVersion(),
            'checked_at' => date('c'),
        ], 200);
    }

    public function ready(): void
    {
        $payload = $this->health->readiness();
        $this->respond($payload, $payload['ready'] ? 200 : 503);
    }

    /** Backward-compatible URL with truthful readiness semantics. */
    public function legacy(): void
    {
        $this->ready();
    }

    /** @param array<string,mixed> $payload */
    private function respond(array $payload, int $status): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, max-age=0');
        header('X-Content-Type-Options: nosniff');
        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'HEAD') {
            echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }
    }
}
