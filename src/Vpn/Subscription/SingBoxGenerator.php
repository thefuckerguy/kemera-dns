<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Vpn\Subscription;

use RuntimeException;

final class SingBoxGenerator implements SubscriptionGenerator
{
    public function generate(NormalizedSubscription $subscription, array $template): string
    {
        $outbounds = [];
        $tags = [];
        foreach ($subscription->endpoints as $index => $endpoint) {
            $tag = 'proxy-' . ($index + 1);
            $tags[] = $tag;
            $outbounds[] = $this->outbound($endpoint, $tag);
        }
        $selector = (string) $template['selector_tag'];
        array_unshift($outbounds, [
            'type' => 'selector',
            'tag' => $selector,
            'outbounds' => $tags,
            'default' => $tags[0],
        ]);
        $outbounds[] = ['type' => 'direct', 'tag' => 'direct'];

        $payload = [
            'log' => ['level' => (string) $template['log_level']],
            'inbounds' => [[
                'type' => 'mixed',
                'tag' => 'mixed-in',
                'listen' => (string) $template['listen'],
                'listen_port' => (int) $template['listen_port'],
            ]],
            'outbounds' => $outbounds,
            'route' => [
                'rules' => [],
                'final' => (string) $template['route_final'],
                'auto_detect_interface' => true,
            ],
        ];
        return json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    }

    /** @return array<string,mixed> */
    private function outbound(NormalizedEndpoint $endpoint, string $tag): array
    {
        if ($endpoint->network === 'xhttp') {
            throw new RuntimeException('Sing-box generator v1 не поддерживает transport xhttp.');
        }
        $outbound = [
            'type' => $endpoint->protocol,
            'tag' => $tag,
            'server' => $endpoint->server,
            'server_port' => $endpoint->port,
        ];
        if ($endpoint->protocol === 'vless') {
            $outbound['uuid'] = $endpoint->userId;
            if ($endpoint->flow !== '') {
                $outbound['flow'] = $endpoint->flow;
            }
            $outbound['packet_encoding'] = 'xudp';
        } elseif ($endpoint->protocol === 'trojan') {
            $outbound['password'] = $endpoint->password;
        } else {
            $outbound['uuid'] = $endpoint->userId;
            $outbound['security'] = $endpoint->encryption !== '' ? $endpoint->encryption : 'auto';
            $outbound['alter_id'] = $endpoint->alterId;
        }

        if ($endpoint->security !== 'none' || $endpoint->protocol === 'trojan') {
            $tls = [
                'enabled' => true,
                'server_name' => $endpoint->serverName !== '' ? $endpoint->serverName : $endpoint->server,
                'insecure' => $endpoint->allowInsecure,
            ];
            if ($endpoint->alpn !== []) {
                $tls['alpn'] = $endpoint->alpn;
            }
            if ($endpoint->fingerprint !== '') {
                $tls['utls'] = ['enabled' => true, 'fingerprint' => $endpoint->fingerprint];
            }
            if ($endpoint->security === 'reality') {
                $tls['reality'] = array_filter([
                    'enabled' => true,
                    'public_key' => $endpoint->publicKey,
                    'short_id' => $endpoint->shortId,
                ], static fn (mixed $value): bool => $value !== '');
            }
            $outbound['tls'] = $tls;
        }

        $transport = $this->transport($endpoint);
        if ($transport !== null) {
            $outbound['transport'] = $transport;
        }
        return $outbound;
    }

    /** @return array<string,mixed>|null */
    private function transport(NormalizedEndpoint $endpoint): ?array
    {
        return match ($endpoint->network) {
            'ws' => array_filter([
                'type' => 'ws',
                'path' => $endpoint->path !== '' ? $endpoint->path : '/',
                'headers' => $endpoint->host !== '' ? ['Host' => $endpoint->host] : [],
            ], static fn (mixed $value): bool => $value !== []),
            'grpc' => ['type' => 'grpc', 'service_name' => $endpoint->serviceName],
            'http', 'h2' => array_filter([
                'type' => 'http',
                'host' => $endpoint->host !== '' ? [$endpoint->host] : [],
                'path' => $endpoint->path !== '' ? $endpoint->path : '/',
            ], static fn (mixed $value): bool => $value !== []),
            'httpupgrade' => array_filter([
                'type' => 'httpupgrade',
                'host' => $endpoint->host,
                'path' => $endpoint->path !== '' ? $endpoint->path : '/',
            ], static fn (string $value): bool => $value !== ''),
            default => null,
        };
    }
}
