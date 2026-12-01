<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Event;

/**
 * Builds lifecycle event bodies for POST /v1/sites/{site_id}/deliveries/{delivery_id}/events.
 *
 * The body is built ONCE, persisted in tx_novapublishing_event, and replayed byte-for-byte
 * on retry. Never rebuild an event for the same logical outcome; that would mint a new
 * event_id and conflict (409).
 *
 * Conditional rules OpenAPI does not fully encode:
 *  - pull_failed / publication_failed require `reason` (1–1024 chars), nothing else extra
 *  - publication_succeeded requires `published_at` + `publication_ref`; optional `publication`
 *    with `url` + `url_status` (use "provisional" for drafts)
 *  - received_complete takes no extra fields
 */
final class EventFactory
{
    public const RECEIVED_COMPLETE = 'received_complete';
    public const PULL_FAILED = 'pull_failed';
    public const PUBLICATION_SUCCEEDED = 'publication_succeeded';
    public const PUBLICATION_FAILED = 'publication_failed';

    private const EXTRA_FIELDS = [
        self::RECEIVED_COMPLETE => [[], []],
        self::PULL_FAILED => [['reason'], []],
        self::PUBLICATION_FAILED => [['reason'], []],
        self::PUBLICATION_SUCCEEDED => [['published_at', 'publication_ref'], ['publication']],
    ];

    /**
     * @param array<string, mixed> $snapshot verified snapshot
     * @param array<string, mixed> $evidence kind-specific fields
     * @return array<string, mixed>
     */
    public static function build(
        string $kind,
        string $eventId,
        string $siteId,
        array $snapshot,
        string $attemptId,
        string $deliveryEtag,
        array $evidence = [],
    ): array {
        if (!isset(self::EXTRA_FIELDS[$kind])) {
            throw new \InvalidArgumentException('Unknown event kind ' . $kind);
        }
        [$required, $optional] = self::EXTRA_FIELDS[$kind];
        $unexpected = array_diff(array_keys($evidence), $required, $optional);
        if ($unexpected !== []) {
            throw new \InvalidArgumentException(sprintf('%s does not accept: %s', $kind, implode(', ', $unexpected)));
        }
        foreach ($required as $field) {
            if (!isset($evidence[$field])) {
                throw new \InvalidArgumentException(sprintf('%s requires %s', $kind, $field));
            }
        }
        foreach (['reason', 'publication_ref'] as $field) {
            if (isset($evidence[$field]) && (!is_string($evidence[$field]) || $evidence[$field] === '' || mb_strlen($evidence[$field]) > 1024)) {
                throw new \InvalidArgumentException($field . ' must be a non-empty string of at most 1024 characters');
            }
        }
        if (isset($evidence['publication'])) {
            $publication = $evidence['publication'];
            if (!is_array($publication) || !isset($publication['url'], $publication['url_status'])) {
                throw new \InvalidArgumentException('publication requires url and url_status');
            }
        }

        return [
            'event_id' => strtolower($eventId),
            'kind' => $kind,
            'site_id' => $siteId,
            'delivery_id' => $snapshot['id'],
            'content_item_version_id' => (string)$snapshot['content_item_version_id'],
            'version_number' => $snapshot['version_number'],
            'source_sha256' => $snapshot['source_sha256'],
            'attempt_id' => $attemptId,
            'delivery_etag' => $deliveryEtag,
        ] + $evidence;
    }
}
