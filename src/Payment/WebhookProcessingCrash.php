<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Payment;

use RuntimeException;

/** Deliberate hard-crash seam used by isolated fault-injection tests. */
final class WebhookProcessingCrash extends RuntimeException
{
}
