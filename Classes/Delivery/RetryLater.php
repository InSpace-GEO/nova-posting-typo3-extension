<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Delivery;

final class RetryLater extends \RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $retryAfter = '')
    {
        parent::__construct(sprintf('posting-service asked to retry later (HTTP %d).', $status));
    }
}
