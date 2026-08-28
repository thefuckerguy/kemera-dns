<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Vpn\Subscription;

final class MihomoGenerator implements SubscriptionGenerator
{
    public function generate(NormalizedSubscription $subscription, array $template): string
    {
        $proxies = array_map(fn (NormalizedEndpoint $endpoint): array => $this->proxy($endpoint), $subscription->endpoints);
        $names = array_map(static fn (NormalizedEndpoint $endpoint): string => $endpoint->name, $subscription->endpoints);
        $group = (string) $template['proxy_group'];
        return YamlEncoder::encode([
            'mixed-port' => (int) $template['mixed_port'],
            'allow-lan' => (bool) $template['allow_lan'],
            'mode' => (string) $template['mode'],
            'log-level' => (string) $template['log_level'],
            'proxies' => $proxies,
            'proxy-groups' => [[
                'name' => $group,
                'type' => 'select',
                'proxies' => $names,
            ]],
            'rules' => ['MATCH,' . $group],
        ]);
    }

    /** @return array<string,mixed> */
    private function proxy(NormalizedEndpoint $endpoint): array
    {
        if ($endpoint->network === 'xhttp' && $endpoint->protocol !== 'vless') {
            throw new \RuntimeException('Mihomo generator v1 поддерживает transport xhttp только для VLESS.');
        }
        $proxy = [
            'name' => $endpoint->name,
            'type' => $endpoint->protocol,
            'server' => $endpoint->server,
            'port' => $endpoint->port,
            'udp' => true,
        ];
        if ($endpoint->protocol === 'vless') {
            $proxy['uuid'] = $endpoint->userId;
            $proxy['encryption'] = $endpoint->encryption;
            if ($endpoint->flow !== '') {
                $proxy['flow'] = $endpoint->flow;
            }
        } elseif ($endpoint->protocol === 'trojan') {
            $proxy['password'] = $endpoint->password;
        } else {
            $proxy['uuid'] = $endpoint->userId;
            $proxy['alterId'] = $endpoint->alterId;
            $proxy['cipher'] = $endpoint->encryption !== '' ? $endpoint->encryption : 'auto';
        }

        $proxy['network'] = $endpoint->network === 'httpupgrade' ? 'ws' : $endpoint->network;
        if ($endpoint->security !== 'none' || $endpoint->protocol === 'trojan') {
            $proxy['tls'] = true;
        }
        if ($endpoint->serverName !== '') {
            $proxy['servername'] = $endpoint->serverName;
        }
        if ($endpoint->alpn !== []) {
            $proxy['alpn'] = $endpoint->alpn;
        }
        if ($endpoint->fingerprint !== '') {
            $proxy['client-fingerprint'] = $endpoint->fingerprint;
        }
        if ($endpoint->allowInsecure) {
            $proxy['skip-cert-verify'] = true;
        }
        if ($endpoint->security === 'reality') {
            $proxy['reality-opts'] = array_filter([
                'public-key' => $endpoint->publicKey,
                'short-id' => $endpoint->shortId,
            ], static fn (string $value): bool => $value !== '');
        }
        if (in_array($endpoint->network, ['ws', 'httpupgrade'], true)) {
            $wsOptions = array_filter([
                'path' => $endpoint->path !== '' ? $endpoint->path : '/',
                'headers' => $endpoint->host !== '' ? ['Host' => $endpoint->host] : [],
            ], static fn (mixed $value): bool => $value !== [] && $value !== '');
            if ($endpoint->network === 'httpupgrade') {
                $wsOptions['v2ray-http-upgrade'] = true;
            }
            $proxy['ws-opts'] = $wsOptions;
        } elseif ($endpoint->network === 'grpc') {
            $proxy['grpc-opts'] = ['grpc-service-name' => $endpoint->serviceName];
        } elseif ($endpoint->network === 'http') {
            $proxy['http-opts'] = array_filter([
                'path' => [$endpoint->path !== '' ? $endpoint->path : '/'],
                'headers' => $endpoint->host !== '' ? ['Host' => [$endpoint->host]] : [],
            ], static fn (array $value): bool => $value !== []);
        } elseif ($endpoint->network === 'h2') {
            $proxy['h2-opts'] = array_filter([
                'host' => $endpoint->host !== '' ? [$endpoint->host] : [],
                'path' => $endpoint->path !== '' ? $endpoint->path : '/',
            ], static fn (mixed $value): bool => $value !== [] && $value !== '');
        } elseif ($endpoint->network === 'xhttp') {
            $proxy['xhttp-opts'] = array_filter([
                'path' => $endpoint->path !== '' ? $endpoint->path : '/',
                'host' => $endpoint->host,
            ], static fn (string $value): bool => $value !== '');
        }
        return $proxy;
    }
}
