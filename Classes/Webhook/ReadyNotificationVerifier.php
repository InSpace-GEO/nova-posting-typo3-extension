<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Webhook;

/**
 * Verifies a posting-service `content.ready` notification.
 *
 * Contract (posting-service integration guideline, "Treat a webhook as a prompt to poll"):
 *   X-Nova-Timestamp: integer Unix seconds, within the agreed tolerance
 *   X-Nova-Signature: "sha256=" . lowercase hex HMAC-SHA256(secret, timestamp . "." . raw_body)
 *   body: {"event":"content.ready","content_id":"…","site":"<uuid>","version":1}
 *
 * `content_id` is a source content ID, not a delivery ID. A verified notification
 * only means "poll now"; it never proves receipt or publication.
 */
final class ReadyNotificationVerifier
{
    public const MAX_BODY_BYTES = 16384;
    public const DEFAULT_TOLERANCE_SECONDS = 300;

    /**
     * Reads the claimed site from an unverified body. Use it ONLY to choose
     * which connection's secret to verify with.
     */
    public static function claimedSite(string $rawBody): ?string
    {
        if (strlen($rawBody) > self::MAX_BODY_BYTES) {
            return null;
        }
        $decoded = json_decode($rawBody, true);
        $site = is_array($decoded) ? ($decoded['site'] ?? null) : null;
        return is_string($site) && self::isUuid($site) ? strtolower($site) : null;
    }

    /**
     * @return array{content_id: string, site: string} the verified notification
     * @throws InvalidNotification
     */
    public static function verify(
        string $rawBody,
        ?string $timestampHeader,
        ?string $signatureHeader,
        string $secret,
        string $expectedSiteId,
        int $now,
        int $toleranceSeconds = self::DEFAULT_TOLERANCE_SECONDS,
    ): array {
        if ($secret === '') {
            throw new InvalidNotification('no_secret', 'No webhook signing secret is configured for this connection.');
        }
        if (strlen($rawBody) > self::MAX_BODY_BYTES) {
            throw new InvalidNotification('too_large', 'Notification body exceeds the size limit.');
        }
        if ($timestampHeader === null || preg_match('/^[0-9]{1,12}$/', $timestampHeader) !== 1) {
            throw new InvalidNotification('timestamp', 'Missing or malformed X-Nova-Timestamp.');
        }
        if (abs($now - (int)$timestampHeader) > $toleranceSeconds) {
            throw new InvalidNotification('timestamp', 'X-Nova-Timestamp is outside the accepted window.');
        }
        $expected = 'sha256=' . hash_hmac('sha256', $timestampHeader . '.' . $rawBody, $secret);
        if ($signatureHeader === null || !hash_equals($expected, $signatureHeader)) {
            throw new InvalidNotification('signature', 'X-Nova-Signature does not match.');
        }

        $decoded = json_decode($rawBody, true);
        if (!is_array($decoded) || ($decoded['event'] ?? null) !== 'content.ready') {
            throw new InvalidNotification('event', 'Not a content.ready notification.');
        }
        $site = $decoded['site'] ?? null;
        if (!is_string($site) || strtolower($site) !== strtolower($expectedSiteId)) {
            throw new InvalidNotification('site', 'Notification is for a different NOVA site.');
        }
        $contentId = $decoded['content_id'] ?? '';

        return [
            'content_id' => is_scalar($contentId) ? (string)$contentId : '',
            'site' => strtolower($site),
        ];
    }

    public static function isUuid(string $value): bool
    {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value) === 1;
    }
}
