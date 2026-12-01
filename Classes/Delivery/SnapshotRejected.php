<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Delivery;

final class SnapshotRejected extends \RuntimeException
{
    /**
     * @param bool $reportable whether a `pull_failed` event may be sent (needs a trustworthy attempt ID and ETag)
     */
    public function __construct(public readonly string $reason, string $message, public readonly bool $reportable = true)
    {
        parent::__construct($message);
    }
}
