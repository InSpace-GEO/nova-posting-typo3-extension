<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Delivery;

final class NativeResult
{
    public function __construct(
        public readonly string $publicationRef,      // e.g. "typo3:pages:123;operation:<uuid>"
        public readonly \DateTimeImmutable $confirmedAt,
        public readonly string $cmsStatus,          // "draft" | "published"
        public readonly ?string $url = null,
        public readonly string $urlStatus = 'provisional',
        /** @var list<string> TYPO3 messages for parts it did not save (a field, an image); the item itself exists. */
        public readonly array $warnings = [],
    ) {}

    /** @param list<string> $warnings */
    public function withWarnings(array $warnings): self
    {
        return new self($this->publicationRef, $this->confirmedAt, $this->cmsStatus, $this->url, $this->urlStatus, [...$this->warnings, ...$warnings]);
    }
}
