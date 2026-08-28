<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Security;

use RuntimeException;

final class RateLimitExceeded extends RuntimeException
{
    public function __construct(
        private readonly string $action,
        private readonly int $retryAfter,
    ) {
        parent::__construct('Слишком много запросов. Повторите попытку позже.');
    }

    public function action(): string
    {
        return $this->action;
    }

    public function retryAfter(): int
    {
        return $this->retryAfter;
    }
}
