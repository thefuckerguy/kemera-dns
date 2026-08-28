<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Vpn\Subscription;

final class XrayGenerator implements SubscriptionGenerator
{
    public function generate(NormalizedSubscription $subscription, array $template): string
    {
        $outbounds = [];
        foreach ($subscription->endpoints as $index => $endpoint) {
            $outbounds[] = $this->outbound($endpoint, 'proxy-' . ($index + 1));
        }
        $outbounds[] = ['protocol' => 'freedom', 'tag' => 'direct', 'settings' => new \stdClass()];
        $payload = [
            'log' => ['loglevel' => (string) $template['loglevel']],
            'inbounds' => [[
                'listen' => (string) $template['socks_listen'],
                'port' => (int) $template['socks_port'],
                'protocol' => 'socks',
                'tag' => 'socks-in',
                'settings' => ['auth' => 'noauth', 'udp' => true],
            ]],
            'outbounds' => $outbounds,
            'routing' => [
                'domainStrategy' => (string) $template['routing_domain_strategy'],
                'rules' => [[
                    'type' => 'field',
                    'inboundTag' => ['socks-in'],
                    'balancerTag' => 'subscription-balancer',
                ]],
                'balancers' => [[
                    'tag' => 'subscription-balancer',
                    'selector' => ['proxy-'],
                    'strategy' => ['type' => 'random'],
                ]],
            ],
        ];
        return json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    }

    /** @return array<string,mixed> */
    private function outbound(NormalizedEndpoint $endpoint, string $tag): array
    {
        $settings = [
            'address' => $endpoint->server,
            'port' => $endpoint->port,
        ];
        if ($endpoint->protocol === 'vless') {
            $settings['id'] = $endpoint->userId;
            $settings['encryption'] = $endpoint->encryption;
            if ($endpoint->flow !== '') {
                $settings['flow'] = $endpoint->flow;
            }
        } elseif ($endpoint->protocol === 'trojan') {
            $settings['password'] = $endpoint->password;
        } else {
            $settings['id'] = $endpoint->userId;
            $settings['security'] = $endpoint->encryption !== '' ? $endpoint->encryption : 'auto';
        }

        $stream = [
            'method' => match ($endpoint->network) {
                'tcp' => 'raw',
                'ws' => 'websocket',
                'http', 'h2' => 'xhttp',
                default => $endpoint->network,
            },
            'security' => $endpoint->security,
        ];
        if ($endpoint->security === 'tls') {
            $stream['tlsSettings'] = array_filter([
                'serverName' => $endpoint->serverName !== '' ? $endpoint->serverName : $endpoint->server,
                'allowInsecure' => $endpoint->allowInsecure,
                'alpn' => $endpoint->alpn,
                'fingerprint' => $endpoint->fingerprint,
            ], static fn (mixed $value): bool => $value !== '' && $value !== [] && $value !== false);
        } elseif ($endpoint->security === 'reality') {
            $stream['realitySettings'] = array_filter([
                'serverName' => $endpoint->serverName,
                'fingerprint' => $endpoint->fingerprint !== '' ? $endpoint->fingerprint : 'chrome',
                'password' => $endpoint->publicKey,
                'shortId' => $endpoint->shortId,
            ], static fn (string $value): bool => $value !== '');
        }
        if ($endpoint->network === 'ws') {
            $stream['wsSettings'] = array_filter([
                'path' => $endpoint->path !== '' ? $endpoint->path : '/',
                'host' => $endpoint->host,
            ], static fn (string $value): bool => $value !== '');
        } elseif ($endpoint->network === 'grpc') {
            $stream['grpcSettings'] = ['serviceName' => $endpoint->serviceName];
        } elseif (in_array($endpoint->network, ['http', 'h2', 'xhttp'], true)) {
            $stream['xhttpSettings'] = ['path' => $endpoint->path !== '' ? $endpoint->path : '/'];
        } elseif ($endpoint->network === 'httpupgrade') {
            $stream['httpupgradeSettings'] = array_filter([
                'path' => $endpoint->path !== '' ? $endpoint->path : '/',
                'host' => $endpoint->host,
            ], static fn (string $value): bool => $value !== '');
        }

        return [
            'protocol' => $endpoint->protocol,
            'tag' => $tag,
            'settings' => $settings,
            'streamSettings' => $stream,
        ];
    }
}
