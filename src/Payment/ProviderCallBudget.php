<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Payment;

use RuntimeException;
use Vpn\Cabinet\Core\Config;

final class ProviderCallBudget
{
    private int $used = 0;

    public function __construct(private readonly ?int $limit = null)
    {
    }

    public function consume(): void
    {
        $limit = $this->limit ?? (int) Config::get('webhooks.provider_call_budget', 1);
        $limit = max(0, min(3, $limit));
        if ($this->used >= $limit) {
            throw new RuntimeException('Исчерпан provider-call budget webhook.');
        }
        $this->used++;
    }

    public function used(): int
    {
        return $this->used;
    }
}
