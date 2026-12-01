<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Delivery;

final class RetryLater extends \RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $retryAfter = '')
    {
        parent::__construct($status === 401 || $status === 403
            ? sprintf('posting-service refused access (HTTP %d): site paused or suspended in NOVA, or token revoked. Retrying in 5 minutes.', $status)
            : sprintf('posting-service asked to retry later (HTTP %d).', $status));
    }
}
