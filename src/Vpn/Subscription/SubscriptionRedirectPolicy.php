<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Vpn\Subscription;

use RuntimeException;
use Vpn\Cabinet\Core\Config;

final class SubscriptionRedirectPolicy
{
    public function resolve(string $destination, string $token): string
    {
        $url = match ($destination) {
            'website' => trim((string) Config::get('subscriptions.website_url', '')) ?: (string) Config::get('app.url'),
            'support' => trim((string) Config::get('subscriptions.support_url', '')) ?: rtrim((string) Config::get('app.cabinet_url'), '/') . '/support',
            'cabinet' => (string) Config::get('app.cabinet_url'),
            'subscription_view' => rtrim((string) Config::get('app.subscription_url'), '/') . '/s/' . rawurlencode($token) . '/view',
            default => throw new RuntimeException('Redirect destination не разрешён.'),
        };
        $url = trim($url);
        if ($url === '' || strlen($url) > 1200 || preg_match('/[\r\n\x00-\x1F\x7F]/', $url) === 1) {
            throw new RuntimeException('Allowlisted redirect destination настроен некорректно.');
        }
        $parts = parse_url($url);
        if (!is_array($parts) || isset($parts['user']) || isset($parts['pass'])) {
            throw new RuntimeException('Allowlisted redirect destination настроен некорректно.');
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $loopback = in_array($host, ['localhost', '127.0.0.1', '::1'], true);
        if ($host === '' || ($scheme !== 'https' && !($scheme === 'http' && $loopback))) {
            throw new RuntimeException('Redirect destination должен использовать HTTPS или loopback HTTP.');
        }
        return $url;
    }
}
