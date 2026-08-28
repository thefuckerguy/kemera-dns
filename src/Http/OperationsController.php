<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Http;

use Throwable;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Logger;
use Vpn\Cabinet\Operations\PrometheusExporter;

final class OperationsController
{
    public function __construct(private readonly ?PrometheusExporter $exporter = null)
    {
    }

    public function metrics(): void
    {
        $status = self::accessStatus(
            (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? ''),
            (string) Config::get('observability.metrics_token_hash', ''),
        );
        header('Cache-Control: no-store, max-age=0');
        header('X-Content-Type-Options: nosniff');
        if ($status !== 200) {
            http_response_code($status);
            header('Content-Type: text/plain; charset=utf-8');
            if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'HEAD') {
                echo $status === 404 ? "Not Found\n" : "Forbidden\n";
            }
            return;
        }

        try {
            $exporter = $this->exporter ?? new PrometheusExporter(
                maxBytes: (int) Config::get('observability.metrics_max_bytes', 65536),
            );
            $payload = $exporter->render();
            http_response_code(200);
            header('Content-Type: text/plain; version=0.0.4; charset=utf-8');
            if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'HEAD') {
                echo $payload;
            }
        } catch (Throwable $exception) {
            Logger::error('Operations metrics scrape failed', ['type' => $exception::class]);
            http_response_code(503);
            header('Content-Type: text/plain; charset=utf-8');
            if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'HEAD') {
                echo "Metrics unavailable\n";
            }
        }
    }

    public static function accessStatus(string $authorization, string $expectedHash): int
    {
        $expectedHash = strtolower(trim($expectedHash));
        if (preg_match('/^[a-f0-9]{64}$/D', $expectedHash) !== 1) {
            return 404;
        }
        if (preg_match('/^Bearer ([^\s]{16,512})$/D', trim($authorization), $match) !== 1) {
            return 403;
        }
        return hash_equals($expectedHash, hash('sha256', (string) $match[1])) ? 200 : 403;
    }
}
