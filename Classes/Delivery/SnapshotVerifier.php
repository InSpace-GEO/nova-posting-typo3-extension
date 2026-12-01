<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Delivery;

use InSpace\NovaPublishing\Webhook\ReadyNotificationVerifier;

/**
 * Checks a fetched delivery snapshot before anything is written or reported.
 *
 *  1. ETag == '"' . sha256(exact response bytes) . '"' (lowercase). This is NOT source_sha256.
 *  2. Site, delivery, source version and source digest match the trusted discovery record.
 *  3. X-Nova-Attempt-Id is present; without it, stop and contact NOVA.
 *
 * Full JSON-schema validation against Resources/Private/delivery-v1.json is a TODO
 * (pick a validator, e.g. opis/json-schema, once we agree on dependencies).
 */
final class SnapshotVerifier
{
    public static function expectedEtag(string $rawBytes): string
    {
        return '"' . hash('sha256', $rawBytes) . '"';
    }

    /**
     * @param array{delivery_id: string, content_item_version_id: string, source_sha256: string} $discovered
     * @return array<string, mixed> the decoded snapshot
     * @throws SnapshotRejected
     */
    public static function verify(
        string $rawBytes,
        ?string $etagHeader,
        ?string $attemptIdHeader,
        string $siteId,
        array $discovered,
    ): array {
        if ($etagHeader === null || !hash_equals(self::expectedEtag($rawBytes), $etagHeader)) {
            throw new SnapshotRejected('etag_mismatch', 'Snapshot ETag does not match the SHA-256 of the received bytes.', reportable: false);
        }
        if ($attemptIdHeader === null || !ReadyNotificationVerifier::isUuid($attemptIdHeader)) {
            // Without an attempt identity we cannot send a trustworthy pull_failed either.
            throw new SnapshotRejected('attempt_missing', 'X-Nova-Attempt-Id is missing; stop and contact NOVA.', reportable: false);
        }

        $snapshot = json_decode($rawBytes, true, 512, JSON_BIGINT_AS_STRING);
        if (!is_array($snapshot)) {
            throw new SnapshotRejected('invalid_json', 'Snapshot body is not a JSON object.');
        }

        $checks = [
            'site_id' => $siteId,
            'id' => $discovered['delivery_id'],
            'content_item_version_id' => $discovered['content_item_version_id'],
            'source_sha256' => $discovered['source_sha256'],
        ];
        foreach ($checks as $field => $expected) {
            $actual = $snapshot[$field] ?? null;
            if (!is_string($actual) || strtolower($actual) !== strtolower($expected)) {
                throw new SnapshotRejected('identity_mismatch', sprintf('Snapshot %s does not match the discovery record.', $field));
            }
        }
        if (!is_int($snapshot['version_number'] ?? null) || $snapshot['version_number'] < 1) {
            throw new SnapshotRejected('invalid_version', 'Snapshot version_number must be an integer of at least 1.');
        }
        if (!is_array($snapshot['content'] ?? null)) {
            throw new SnapshotRejected('invalid_content', 'Snapshot content must be an object.');
        }

        return $snapshot;
    }
}
