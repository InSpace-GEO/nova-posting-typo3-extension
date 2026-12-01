<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Delivery;

/** Confirmed: nothing was written. Safe to report publication_failed. */
final class NativeWriteFailed extends \RuntimeException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
