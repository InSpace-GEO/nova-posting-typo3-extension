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
    ) {}
}
