<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Vpn;

final class ProvisioningReconciliationService
{
    public function __construct(private readonly ProvisioningService $provisioning = new ProvisioningService())
    {
    }

    /** @return array{processed:int,applied:int,failed:int,busy:int,stale:int,pending:int} */
    public function run(int $limit = 100): array
    {
        return $this->provisioning->reconcilePending($limit);
    }
}
