<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Http;

use Throwable;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\View;
use Vpn\Cabinet\Core\Web;
use Vpn\Cabinet\Vpn\SubscriptionLinkNamer;
use Vpn\Cabinet\Vpn\SubscriptionAccessException;
use Vpn\Cabinet\Vpn\SubscriptionService;
use Vpn\Cabinet\Vpn\ConnectionActivityService;
use Vpn\Cabinet\Vpn\Subscription\InvalidSubscriptionFormat;
use Vpn\Cabinet\Vpn\Subscription\SubscriptionOutputRenderer;
use Vpn\Cabinet\Vpn\Subscription\SubscriptionRedirectPolicy;
use Vpn\Cabinet\Vpn\Subscription\SubscriptionResponseDecision;
use Vpn\Cabinet\Vpn\Subscription\SubscriptionResponseRuleService;
use Vpn\Cabinet\Product\ProductEventService;
use Vpn\Cabinet\Product\ProductEventTaxonomy;

final class SubscriptionController
{
    public function __construct(
        private readonly SubscriptionService $subscriptions = new SubscriptionService(),
        private readonly ConnectionActivityService $connections = new ConnectionActivityService(),
        private readonly ProductEventService $productEvents = new ProductEventService(),
        private readonly SubscriptionResponseRuleService $responseRules = new SubscriptionResponseRuleService(),
        private readonly SubscriptionOutputRenderer $outputRenderer = new SubscriptionOutputRenderer(),
        private readonly SubscriptionRedirectPolicy $redirects = new SubscriptionRedirectPolicy(),
    )
    {
    }

    public function show(string $token): void
    {
        $subscription = $this->subscriptions->find($token);
        if ($subscription === null) {
            $deleted = $this->subscriptions->findTombstone($token);
            if ($deleted !== null) {
                try {
                    $decision = $this->decision('deleted');
                    if ($this->sendRedirect($decision, $token)) {
                        return;
                    }
                    $this->sendNotice('deleted', $deleted, $decision);
                } catch (InvalidSubscriptionFormat $exception) {
                    http_response_code(400);
                    $this->plain($exception->getMessage());
                }
                return;
            }
            http_response_code(404);
            $this->plain('Подписка не найдена');
            return;
        }

        try {
            $isHead = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'HEAD';
            $state = $this->subscriptionState($subscription);
            $decision = $this->decision($state);
            if ($this->sendRedirect($decision, $token)) {
                return;
            }
            if ($state === 'expired') {
                $this->sendNotice('expired', $subscription, $decision);
                return;
            }
            if ($state === 'inactive') {
                if ($decision->ruleId === null) {
                    throw new \RuntimeException('Подписка пока неактивна');
                }
                $this->sendNotice('inactive', $subscription, $decision);
                return;
            }
            http_response_code($decision->status);
            $contentType = SubscriptionOutputRenderer::contentType($decision->format);
            $filename = SubscriptionOutputRenderer::filename($decision->format);
            $payload = '';
            if (!$isHead && $decision->status !== 204) {
                if ($decision->format === 'legacy') {
                    $payload = $this->subscriptions->clientPayload($subscription);
                } else {
                    $model = $this->subscriptions->normalizedModel($subscription);
                    $generated = $this->outputRenderer->render(
                        $model,
                        $decision->format,
                        $decision->template ?? [],
                        $decision->templateKey,
                        $decision->templateVersion,
                    );
                    $payload = $generated->body;
                    $contentType = $generated->contentType;
                    $filename = $generated->filename;
                }
            }
            if (!$isHead && $decision->status >= 200 && $decision->status < 300 && $decision->status !== 204) {
                $this->productEvents->recordForSubscriptionSafely(
                    ProductEventTaxonomy::CONFIG_IMPORTED,
                    (int) $subscription['id'],
                    'subscription_client',
                );
            }
            $this->sendSubscriptionHeaders($subscription, $contentType, $filename, $decision);
            if (!$isHead && $decision->status !== 204) {
                echo $payload;
            }
        } catch (InvalidSubscriptionFormat $exception) {
            http_response_code(400);
            $this->plain($exception->getMessage());
        } catch (SubscriptionAccessException $exception) {
            $this->sendNotice($exception->reason, $subscription, $decision ?? new SubscriptionResponseDecision());
        } catch (Throwable $exception) {
            $message = $exception->getMessage();
            $status = match (true) {
                str_contains($message, 'неактивна'), str_contains($message, 'истекла') => 410,
                str_contains($message, 'лимит устройств') => 429,
                str_contains($message, 'нет доступных конфигураций'),
                str_contains($message, 'шаблон'),
                str_contains($message, 'generator'),
                str_contains($message, 'response rule') => 503,
                default => 502,
            };
            http_response_code($status);
            if ($status === 503) {
                header('Retry-After: 30');
            }
            $this->plain($exception->getMessage());
        }
    }

    public function view(string $token): void
    {
        $subscription = $this->subscriptions->find($token);
        if ($subscription === null) {
            $deleted = $this->subscriptions->findTombstone($token);
            if ($deleted === null) {
                http_response_code(404);
                $this->plain('Подписка не найдена');
                return;
            }
            $subscription = [
                'status' => 'deleted',
                'subscription_token' => $token,
                'plan_name' => trim((string) ($deleted['plan_name'] ?? '')) ?: 'DNS',
                'subscription_name' => null,
                'display_name' => trim((string) ($deleted['plan_name'] ?? '')) ?: 'DNS',
                'device_limit' => 0,
                'device_count' => 0,
                'traffic_gb' => 0,
                'expires_at' => (string) ($deleted['deleted_at'] ?? date('Y-m-d H:i:s')),
                'keys' => [],
                'devices' => [],
                'connection_activity' => null,
                'apps' => [],
                'public_url' => '',
                'invalid_reason' => 'deleted',
                'notice' => $this->subscriptions->noticeText('deleted'),
                'notices' => $this->subscriptions->customNoticesForPlan(null),
            ];
            View::render('subscription/show', ['title' => 'DNS-подписка удалена', 'subscription' => $subscription], 'layouts/subscription');
            return;
        }
        $expired = $subscription['status'] === 'expired' || !empty($subscription['revocation_pending_at']) || strtotime((string) $subscription['expires_at']) <= time();
        $inactive = !$expired && $subscription['status'] !== 'active';
        $subscription['invalid_reason'] = $expired ? 'expired' : ($inactive ? 'inactive' : null);
        if (!$expired && !$inactive) {
            $this->productEvents->recordForSubscriptionSafely(
                ProductEventTaxonomy::SUBSCRIPTION_PAGE_OPENED,
                (int) $subscription['id'],
                'subscription_page',
            );
        }
        $subscription['notices'] = $this->subscriptions->customNoticesForPlan((int) $subscription['plan_id']);
        $subscription['notice'] = $expired
            ? $this->subscriptions->noticeText('expired')
            : ($inactive ? 'Подписка ещё готовится. Обновите страницу через несколько минут.' : '');
        $subscription['public_url'] = ($expired || $inactive) ? '' : rtrim((string) Config::get('app.subscription_url'), '/') . '/s/' . $subscription['subscription_token'];
        $subscription['device_count'] = $this->subscriptions->deviceCount((int) $subscription['id']);
        $subscription['devices'] = ($expired || $inactive) ? [] : $this->subscriptions->devices((int) $subscription['id']);
        $subscription['connection_activity'] = ($expired || $inactive)
            ? null
            : $this->connections->summary((int) $subscription['id']);
        $subscription['keys'] = [];
        if (!$expired && !$inactive && ((int) ($subscription['show_keys'] ?? 0) === 1 || (int) ($subscription['plan_show_keys'] ?? 0) === 1)) {
            foreach ($this->subscriptions->visibleLinks((int) $subscription['id']) as $index => $key) {
                $subscription['keys'][] = [
                    'name' => SubscriptionLinkNamer::displayName($key, $index + 1),
                    'value' => $key,
                ];
            }
        }
        $displayName = trim((string) ($subscription['subscription_name'] ?? '')) ?: (string) $subscription['plan_name'];
        $subscription['display_name'] = $displayName;
        $profileName = trim((string) Config::get('app.name', 'DNS')) . ' · ' . $displayName;
        $encodedUrl = rawurlencode((string) $subscription['public_url']);
        $encodedName = rawurlencode($profileName);
        $websiteUrl = $this->websiteUrl();
        $supportUrl = $this->supportUrl();
        $subscription['apps'] = ($expired || $inactive) ? [] : [
            [
                'name' => 'Karing',
                'platforms' => 'Android · iOS · Windows · macOS',
                'import_url' => 'karing://install-config?url=' . $encodedUrl . '&name=' . $encodedName . '&isp-name=' . rawurlencode((string) Config::get('app.name', 'DNS')) . '&isp-url=' . rawurlencode($websiteUrl) . '&isp-faq=' . rawurlencode($supportUrl),
            ],
            [
                'name' => 'Hiddify',
                'platforms' => 'Android · iOS · Windows · macOS · Linux',
                'import_url' => 'hiddify://import/' . (string) $subscription['public_url'] . '#' . $encodedName,
            ],
            [
                'name' => 'v2rayNG',
                'platforms' => 'Android',
                'import_url' => 'v2rayng://install-sub?url=' . $encodedUrl,
            ],
            [
                'name' => 'INCY',
                'platforms' => 'Android · iOS · Windows · macOS · Linux',
                'import_url' => 'incy://import/' . (string) $subscription['public_url'],
            ],
        ];
        View::render('subscription/show', ['title' => 'Ваша DNS-подписка', 'subscription' => $subscription], 'layouts/subscription');
    }

    public function deleteDevice(string $token, string $deviceId): void
    {
        Web::requireCsrf();
        $subscription = $this->subscriptions->find($token);
        if ($subscription === null) {
            http_response_code(404);
            $this->plain('Подписка не найдена');
            return;
        }
        $removed = $this->subscriptions->removeDevice((int) $subscription['id'], (int) $deviceId);
        $status = $removed ? 'removed' : 'missing';
        Web::redirect('/s/' . rawurlencode($token) . '/view?device=' . $status . '#devices');
    }

    private function plain(string $message): void
    {
        header('Content-Type: text/plain; charset=utf-8');
        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'HEAD') {
            echo $message;
        }
    }

    private function sendSubscriptionHeaders(
        array $subscription,
        string $contentType,
        string $filename,
        SubscriptionResponseDecision $decision,
    ): void
    {
        foreach ($this->subscriptionHeaders($subscription, $contentType, $filename, $decision) as $name => $value) {
            header($name . ': ' . $value);
        }
    }

    private function sendNotice(string $reason, array $subscription, ?SubscriptionResponseDecision $decision = null): void
    {
        $decision ??= new SubscriptionResponseDecision();
        http_response_code($decision->status);
        $notice = $this->subscriptions->noticeText($reason);
        $planName = trim((string) ($subscription['subscription_name'] ?? $subscription['plan_name'] ?? '')) ?: 'DNS';
        $appName = trim((string) Config::get('app.name', 'DNS')) ?: 'DNS';
        $headers = [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="dns-subscription.txt"',
            'Cache-Control' => 'private, no-store, no-cache, must-revalidate',
            'X-Content-Type-Options' => 'nosniff',
            'Subscription-Userinfo' => 'upload=0; download=0; total=0; expire=' . time(),
            'Profile-Title' => 'base64:' . base64_encode($appName . ' · ' . $planName),
            'Subscription-Name' => 'base64:' . base64_encode($appName . ' · ' . $planName),
            'Announce' => 'base64:' . base64_encode($this->combinedAnnouncement($subscription, $notice)),
            'Profile-Update-Interval' => '12',
            'Profile-Web-Page-Url' => $this->websiteUrl(),
            'Support-Url' => $this->supportUrl(),
        ];
        foreach ($decision->headers as $name => $value) {
            $headers[$name] = $value;
        }
        foreach ($headers as $name => $value) {
            header($name . ': ' . $value);
        }
        if ($decision->status !== 204 && strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'HEAD') {
            echo $this->subscriptions->noticePayload($reason);
        }
    }

    /** @return array<string,string> */
    private function subscriptionHeaders(
        array $subscription,
        string $contentType = 'text/plain; charset=utf-8',
        string $filename = 'dns-subscription.txt',
        ?SubscriptionResponseDecision $decision = null,
    ): array
    {
        $decision ??= new SubscriptionResponseDecision();
        $expire = strtotime((string) $subscription['expires_at']);
        $total = (int) $subscription['traffic_gb'] > 0 ? (int) $subscription['traffic_gb'] * 1073741824 : 0;
        $websiteUrl = $this->websiteUrl();
        $supportUrl = $this->supportUrl();
        $appName = (string) Config::get('app.name', 'DNS Cabinet');
        $displayName = trim((string) ($subscription['subscription_name'] ?? '')) ?: (string) $subscription['plan_name'];
        $headers = [
            'Content-Type' => $contentType,
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Cache-Control' => 'private, no-store, no-cache, must-revalidate',
            'X-Content-Type-Options' => 'nosniff',
            'Subscription-Userinfo' => 'upload=0; download=0; total=' . $total . '; expire=' . $expire,
            'Profile-Title' => 'base64:' . base64_encode($appName . ' · ' . $displayName),
            'Subscription-Name' => 'base64:' . base64_encode($appName . ' · ' . $displayName),
            'Profile-Update-Interval' => '12',
            'Profile-Web-Page-Url' => $websiteUrl,
            'Support-Url' => $supportUrl,
            'isp-name' => rawurlencode($appName),
            'isp-url' => $websiteUrl,
            'isp-faq' => $supportUrl,
        ];
        $announcement = $this->combinedAnnouncement($subscription, (string) Config::get('subscriptions.announcement', ''));
        if ($announcement !== '') {
            $headers['Announce'] = 'base64:' . base64_encode($announcement);
        }
        if ($decision->templateKey !== null && $decision->templateVersion !== null) {
            $headers['X-Subscription-Template'] = $decision->templateKey . '@' . $decision->templateVersion;
        }
        foreach ($decision->headers as $name => $value) {
            $headers[$name] = $value;
        }
        return $headers;
    }

    private function subscriptionState(array $subscription): string
    {
        if (($subscription['status'] ?? null) === 'expired'
            || !empty($subscription['revocation_pending_at'])
            || strtotime((string) ($subscription['expires_at'] ?? '')) <= time()) {
            return 'expired';
        }
        return ($subscription['status'] ?? null) === 'active' ? 'active' : 'inactive';
    }

    private function decision(string $state): SubscriptionResponseDecision
    {
        $format = null;
        if (array_key_exists('format', $_GET)) {
            if (!is_string($_GET['format'])) {
                throw new InvalidSubscriptionFormat('Параметр format должен быть строкой.');
            }
            $format = $_GET['format'];
        }
        return $this->responseRules->resolve(
            $format,
            (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''),
            $state,
        );
    }

    private function sendRedirect(SubscriptionResponseDecision $decision, string $token): bool
    {
        if ($decision->redirectDestination === null) {
            return false;
        }
        $location = $this->redirects->resolve($decision->redirectDestination, $token);
        http_response_code($decision->status);
        header('Cache-Control: private, no-store, no-cache, must-revalidate');
        header('X-Content-Type-Options: nosniff');
        foreach ($decision->headers as $name => $value) {
            header($name . ': ' . $value);
        }
        header('Location: ' . $location);
        return true;
    }

    private function combinedAnnouncement(array $subscription, string $lead = ''): string
    {
        $parts = [];
        $lead = trim($lead);
        if ($lead !== '') {
            $parts[] = $lead;
        }
        $planId = isset($subscription['plan_id']) && (int) $subscription['plan_id'] > 0
            ? (int) $subscription['plan_id']
            : null;
        foreach ($this->subscriptions->customNoticesForPlan($planId) as $notice) {
            $title = trim((string) ($notice['title'] ?? ''));
            $body = trim((string) ($notice['body'] ?? ''));
            if ($body === '') {
                continue;
            }
            $parts[] = $title !== '' ? $title . ': ' . $body : $body;
        }
        return mb_substr(implode("\n\n", $parts), 0, 1000);
    }

    private function websiteUrl(): string
    {
        return $this->safeExternalUrl(
            (string) Config::get('subscriptions.website_url', ''),
            (string) Config::get('app.cabinet_url', Config::get('app.url', ''))
        );
    }

    private function supportUrl(): string
    {
        $cabinetUrl = rtrim((string) Config::get('app.cabinet_url', Config::get('app.url', '')), '/');
        return $this->safeExternalUrl(
            (string) Config::get('subscriptions.support_url', ''),
            $cabinetUrl . '/support'
        );
    }

    private function safeExternalUrl(string $configured, string $fallback): string
    {
        foreach ([$configured, $fallback] as $url) {
            $url = trim($url);
            if ($url === '' || preg_match('/[\r\n]/', $url) === 1 || filter_var($url, FILTER_VALIDATE_URL) === false) {
                continue;
            }
            $parts = parse_url($url);
            if (is_array($parts)
                && in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
                && trim((string) ($parts['host'] ?? '')) !== ''
                && !isset($parts['user'], $parts['pass'])) {
                return rtrim($url, '/');
            }
        }
        return 'https://localhost';
    }
}
