<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Product;

use InvalidArgumentException;
use PDO;
use RuntimeException;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;

final class GuidedActivationService
{
    /** @var array<string,array{name:string,platforms:string,instructions:list<string>}> */
    private const CLIENTS = [
        'karing' => [
            'name' => 'Karing',
            'platforms' => 'Android · iOS · Windows · macOS',
            'instructions' => ['Установите и откройте Karing.', 'Нажмите «Добавить подписку» ниже.', 'Разрешите импорт и обновите список серверов.'],
        ],
        'hiddify' => [
            'name' => 'Hiddify',
            'platforms' => 'Android · iOS · Windows · macOS · Linux',
            'instructions' => ['Установите и откройте Hiddify.', 'Нажмите «Добавить подписку» ниже.', 'Подтвердите новый профиль и включите подключение.'],
        ],
        'v2rayng' => [
            'name' => 'v2rayNG',
            'platforms' => 'Android',
            'instructions' => ['Установите v2rayNG на Android.', 'Нажмите «Добавить подписку» ниже.', 'Обновите подписку и выберите сервер.'],
        ],
        'incy' => [
            'name' => 'INCY',
            'platforms' => 'Android · iOS · Windows · macOS · Linux',
            'instructions' => ['Установите и откройте INCY.', 'Нажмите «Добавить подписку» ниже.', 'Подтвердите импорт и активируйте профиль.'],
        ],
    ];

    public function __construct(private readonly ProductEventService $events = new ProductEventService())
    {
    }

    /** @return array<string,mixed> */
    public function stateFor(int $userId, int $subscriptionId, string $clientCode = ''): array
    {
        if ($userId < 1 || $subscriptionId < 1) {
            throw new RuntimeException('Подписка не найдена.');
        }
        $stmt = Database::connection()->prepare(
            'SELECT s.*,p.name plan_name,o.status order_status,o.paid_at
             FROM subscriptions s JOIN plans p ON p.id=s.plan_id JOIN orders o ON o.id=s.source_order_id
             WHERE s.id=? AND s.user_id=?'
        );
        $stmt->execute([$subscriptionId, $userId]);
        $subscription = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$subscription) {
            throw new RuntimeException('Подписка не найдена.');
        }
        $clientCode = strtolower(trim($clientCode));
        if ($clientCode !== '' && !isset(self::CLIENTS[$clientCode])) {
            throw new InvalidArgumentException('Неизвестный VPN-клиент.');
        }

        $this->events->recordForSubscriptionSafely(
            ProductEventTaxonomy::ONBOARDING_STARTED,
            $subscriptionId,
            'web',
        );
        if ($clientCode !== '') {
            $subject = $subscriptionId . ':' . $clientCode;
            $this->events->recordSafely(
                ProductEventTaxonomy::ONBOARDING_CLIENT_SELECTED,
                $userId,
                'subscription_client',
                $subject,
                'web',
                ['client' => $clientCode, 'plan_id' => (int) $subscription['plan_id']],
            );
            $this->events->recordSafely(
                ProductEventTaxonomy::ONBOARDING_INSTRUCTION_OPENED,
                $userId,
                'subscription_client',
                $subject,
                'web',
                ['client' => $clientCode, 'plan_id' => (int) $subscription['plan_id']],
            );
        }

        $events = Database::connection()->prepare(
            'SELECT event_name,MIN(occurred_at) occurred_at FROM product_events
             WHERE user_id=? AND subject_type="subscription" AND subject_id=? GROUP BY event_name'
        );
        $events->execute([$userId, (string) $subscriptionId]);
        $eventTimes = $events->fetchAll(PDO::FETCH_KEY_PAIR);
        $publicUrl = rtrim((string) Config::get('app.subscription_url'), '/') . '/s/' . $subscription['subscription_token'];
        $client = $clientCode === '' ? null : self::CLIENTS[$clientCode];
        if ($client !== null) {
            $client['code'] = $clientCode;
            $client['import_url'] = $this->importUrl($clientCode, $publicUrl, (string) $subscription['plan_name']);
        }

        return [
            'subscription' => $subscription,
            'clients' => self::CLIENTS,
            'selected_client' => $client,
            'steps' => [
                'created' => true,
                'provisioned' => (string) $subscription['status'] === 'active' && !empty($subscription['provisioned_at']),
                'client_selected' => $client !== null,
                'instruction_opened' => $client !== null,
                'imported' => isset($eventTimes[ProductEventTaxonomy::CONFIG_IMPORTED]),
                'first_connection' => isset($eventTimes[ProductEventTaxonomy::FIRST_CONNECTION]),
            ],
            'event_times' => $eventTimes,
            'public_url' => $publicUrl,
        ];
    }

    private function importUrl(string $client, string $publicUrl, string $planName): string
    {
        $encodedUrl = rawurlencode($publicUrl);
        $encodedName = rawurlencode(trim((string) Config::get('app.name', 'VPN')) . ' · ' . $planName);
        return match ($client) {
            'karing' => 'karing://install-config?url=' . $encodedUrl . '&name=' . $encodedName,
            'hiddify' => 'hiddify://import/' . $publicUrl . '#' . $encodedName,
            'v2rayng' => 'v2rayng://install-sub?url=' . $encodedUrl,
            'incy' => 'incy://import/' . $publicUrl,
            default => throw new InvalidArgumentException('Неизвестный VPN-клиент.'),
        };
    }
}
