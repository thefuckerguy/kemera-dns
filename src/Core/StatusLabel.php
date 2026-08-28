<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Core;

final class StatusLabel
{
    /** @var array<string, string> */
    private const LABELS = [
        'active' => 'активен',
        'blocked' => 'заблокирован',
        'canceled' => 'отменён',
        'cancelled' => 'отменён',
        'closed' => 'закрыт',
        'completed' => 'завершено',
        'created' => 'создан',
        'creating' => 'создаётся',
        'draft' => 'черновик',
        'error' => 'ошибка',
        'expired' => 'истёк',
        'failed' => 'ошибка',
        'installed' => 'установлено',
        'installing' => 'устанавливается',
        'new' => 'новый',
        'ok' => 'успешно',
        'open' => 'открыт',
        'paid' => 'оплачен',
        'pending' => 'ожидает оплаты',
        'processing' => 'выполняется',
        'provisioning' => 'выдаётся доступ',
        'queued' => 'в очереди',
        'rejected' => 'отклонён',
        'rolled_back' => 'выполнен откат',
        'running' => 'выполняется',
        'sent' => 'отправлено',
        'suspended' => 'приостановлен',
        'waiting_support' => 'ожидает поддержки',
        'waiting_user' => 'ожидает клиента',
    ];

    public static function get(?string $status, string $fallback = 'не задан'): string
    {
        $normalized = strtolower(trim((string) $status));
        if ($normalized === '') {
            return $fallback;
        }

        return self::LABELS[$normalized] ?? (string) $status;
    }
}
