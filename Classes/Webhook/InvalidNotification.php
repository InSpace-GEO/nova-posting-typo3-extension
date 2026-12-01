<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Webhook;

final class InvalidNotification extends \RuntimeException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
