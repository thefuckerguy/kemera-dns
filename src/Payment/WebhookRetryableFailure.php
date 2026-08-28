<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Payment;

use RuntimeException;

final class WebhookRetryableFailure extends RuntimeException
{
}
