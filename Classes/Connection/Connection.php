<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Connection;

/**
 * One TYPO3 site ↔ one NOVA site on one posting-service environment.
 * Layouts, cursor, jobs and history are isolated per connection (standard §5).
 */
final class Connection
{
    public function __construct(
        public readonly int $uid,
        public readonly string $typo3Site,
        public readonly string $baseUrl,
        public readonly string $novaSiteId,
        #[\SensitiveParameter] public readonly string $token,
        #[\SensitiveParameter] public readonly string $webhookSecret,
        public readonly int $postingBackendUser,
        public readonly int $parentPage,
        public readonly string $publicationPolicy,
        public readonly bool $paused,
        public readonly ?string $discoveryCursor,
    ) {}

    public function isComplete(): bool
    {
        return $this->baseUrl !== '' && $this->novaSiteId !== '' && $this->token !== ''
            && $this->webhookSecret !== '' && $this->postingBackendUser > 0;
    }

    public function maskedToken(): string
    {
        return $this->token === '' ? '' : substr($this->token, 0, 8) . '…' . substr($this->token, -4);
    }
}
