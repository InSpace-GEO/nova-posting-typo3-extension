<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Delivery;

use InSpace\NovaPublishing\Connection\Connection;

/**
 * Applies a verified, frozen delivery to TYPO3 through DataHandler.
 *
 * Implementations must be idempotent per $operationMarker: if a record carrying the
 * marker already exists (crash after commit, replay), return that result instead of
 * creating a second native item.
 */
interface NativeWriterInterface
{
    /** @param array<string, mixed> $snapshot */
    public function supports(array $snapshot): bool;

    /** @param array<string, mixed> $snapshot */
    public function write(Connection $connection, array $snapshot, string $operationMarker): NativeResult;
}
