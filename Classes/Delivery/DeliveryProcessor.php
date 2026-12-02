<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Delivery;

use InSpace\NovaPublishing\Api\PostingClient;
use InSpace\NovaPublishing\Connection\Connection;
use InSpace\NovaPublishing\Event\EventFactory;
use InSpace\NovaPublishing\Event\EventOutbox;
use TYPO3\CMS\Core\Database\ConnectionPool;

/**
 * One job = one delivery announcement. Each phase is persisted so a crash resumes
 * at the right step:
 *
 *   discovered → fetched (raw bytes + ETag + attempt, received_complete queued)
 *             → writing (operation marker persisted BEFORE the DataHandler call)
 *             → done (publication_succeeded queued) | failed (publication_failed queued, reason shown)
 *   side exits: blocked (needs an editor/support decision), retry (transient), uncertain (reconcile)
 */
final class DeliveryProcessor
{
    private const TABLE = 'tx_novapublishing_job';

    public function __construct(
        private readonly PostingClient $client,
        private readonly EventOutbox $outbox,
        private readonly ConnectionPool $connectionPool,
        private readonly LayoutWriter $layoutWriter,
    ) {}

    public function processPending(Connection $connection, int $limit = 10): void
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $jobs = $qb->select('*')->from(self::TABLE)
            ->where(
                $qb->expr()->eq('connection', $connection->uid),
                $qb->expr()->in('state', $qb->createNamedParameter(['discovered', 'fetched', 'writing'], \Doctrine\DBAL\ArrayParameterType::STRING)),
                $qb->expr()->lte('retry_at', time()),
            )
            ->orderBy('uid')->setMaxResults($limit)
            ->executeQuery()->fetchAllAssociative();

        foreach ($jobs as $job) {
            $this->process($connection, $job);
        }
    }

    /** @param array<string, mixed> $job */
    private function process(Connection $connection, array $job): void
    {
        try {
            if ($job['state'] === 'discovered') {
                $job = $this->fetch($connection, $job);
            }
            $snapshot = json_decode((string)$job['raw_snapshot'], true, 512, JSON_BIGINT_AS_STRING);
            $this->publish($connection, $job, $snapshot);
        } catch (RetryLater $e) {
            $this->update($job, ['retry_at' => time() + max(30, (int)$e->retryAfter), 'last_error' => $e->getMessage()]);
        } catch (SnapshotRejected $e) {
            // TODO: when $e->reportable and the attempt/ETag are trustworthy, queue pull_failed.
            $this->update($job, ['state' => $e->reason === 'withdrawn' ? 'withdrawn' : 'blocked', 'last_error' => $e->reason . ': ' . $e->getMessage()]);
        } catch (NativeWriteUncertain $e) {
            $this->update($job, ['state' => 'uncertain', 'last_error' => $e->getMessage()]);
        } catch (\Throwable $e) {
            // Unexpected: if a write may have started, reconcile by marker; otherwise retry later.
            $fresh = $this->connectionPool->getConnectionForTable(self::TABLE)->select(['state'], self::TABLE, ['uid' => (int)$job['uid']])->fetchOne();
            $this->update($job, $fresh === 'writing'
                ? ['state' => 'uncertain', 'last_error' => get_class($e) . ': ' . $e->getMessage()]
                : ['retry_at' => time() + 300, 'last_error' => get_class($e) . ': ' . $e->getMessage()]);
        }
    }

    /** @param array<string, mixed> $job */
    private function fetch(Connection $connection, array $job): array
    {
        $response = $this->client->fetchDelivery($connection, (string)$job['delivery_id']);
        $status = $response->getStatusCode();
        if ($status === 429 || $status >= 500) {
            throw new RetryLater($status, $response->getHeaderLine('Retry-After'));
        }
        if ($status === 401 || $status === 403) {
            // Site paused or suspended in NOVA, or token revoked: wait and try again, never give up the item.
            throw new RetryLater($status, '300');
        }
        if ($status === 410 || $status === 404) {
            // superseded / payload_purged: drop without substituting anything.
            throw new SnapshotRejected('withdrawn', 'Delivery is no longer available (HTTP ' . $status . ').', reportable: false);
        }
        if ($status !== 200) {
            throw new SnapshotRejected('http_' . $status, 'Unexpected HTTP status fetching the delivery.', reportable: false);
        }

        $raw = (string)$response->getBody(); // exact bytes, before any parsing
        $etag = $response->getHeaderLine('ETag') ?: null;
        $attempt = $response->getHeaderLine('X-Nova-Attempt-Id') ?: null;
        $snapshot = SnapshotVerifier::verify($raw, $etag, $attempt, $connection->novaSiteId, [
            'delivery_id' => (string)$job['delivery_id'],
            'content_item_version_id' => (string)$job['content_item_version_id'],
            'source_sha256' => (string)$job['source_sha256'],
        ]);

        // A delivery announced again (new attempt) inherits the operation marker of any earlier
        // job for it, so the writer finds the native item it already created instead of making
        // a second one (standard §7), and only the outcome is reported again for this attempt.
        $changes = ['state' => 'fetched', 'raw_snapshot' => $raw, 'delivery_etag' => $etag, 'attempt_id' => strtolower($attempt)];
        $qb = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $earlierMarker = $qb->select('operation_marker')->from(self::TABLE)
            ->where(
                $qb->expr()->eq('connection', $connection->uid),
                $qb->expr()->eq('delivery_id', $qb->createNamedParameter((string)$job['delivery_id'])),
                $qb->expr()->neq('operation_marker', $qb->createNamedParameter('')),
                $qb->expr()->neq('uid', (int)$job['uid']),
            )
            ->orderBy('uid', 'DESC')->setMaxResults(1)
            ->executeQuery()->fetchOne();
        if ($earlierMarker !== false && (string)$job['operation_marker'] === '') {
            $changes['operation_marker'] = (string)$earlierMarker;
        }
        $this->update($job, $changes);
        $job = $changes + $job;

        $this->outbox->enqueue((int)$job['uid'], EventFactory::build(
            EventFactory::RECEIVED_COMPLETE, self::uuid(),
            $connection->novaSiteId, $snapshot, $job['attempt_id'], $job['delivery_etag'],
        ));
        return $job;
    }

    /**
     * @param array<string, mixed> $job
     * @param array<string, mixed> $snapshot
     */
    private function publish(Connection $connection, array $job, array $snapshot): void
    {
        $base = fn (string $kind, array $evidence) => EventFactory::build(
            $kind, self::uuid(), $connection->novaSiteId, $snapshot, (string)$job['attempt_id'], (string)$job['delivery_etag'], $evidence,
        );

        // Every item is written through a synced layout; without one, NOVA is told why.
        if (!$this->layoutWriter->supports($snapshot)) {
            $message = 'No layout is synced for this content type. Set one up in NOVA → Layouts and sync it, then send the item again.';
            $this->outbox->enqueue((int)$job['uid'], $base(EventFactory::PUBLICATION_FAILED, ['reason' => 'no_layout: ' . $message]));
            $this->update($job, ['state' => 'failed', 'last_error' => $message]);
            return;
        }
        $writer = $this->layoutWriter;

        $marker = (string)$job['operation_marker'];
        if ($marker === '') {
            $marker = self::uuid();
            $this->update($job, ['state' => 'writing', 'operation_marker' => $marker]);
        }

        try {
            $result = $writer->write($connection, $snapshot, $marker);
        } catch (NativeWriteFailed $e) {
            $this->outbox->enqueue((int)$job['uid'], $base(EventFactory::PUBLICATION_FAILED, ['reason' => $e->reason . ': ' . $e->getMessage()]));
            $this->update($job, ['state' => 'failed', 'last_error' => $e->getMessage()]);
            return;
        }

        $evidence = [
            'published_at' => $result->confirmedAt->format(\DateTimeInterface::RFC3339),
            'publication_ref' => $result->publicationRef,
        ];
        if ($result->url !== null) {
            $evidence['publication'] = ['url' => $result->url, 'url_status' => $result->urlStatus];
        }
        $this->outbox->enqueue((int)$job['uid'], $base(EventFactory::PUBLICATION_SUCCEEDED, $evidence));
        $this->update($job, ['state' => 'done', 'native_ref' => $result->publicationRef,
            'last_error' => $result->warnings === [] ? null : 'Written, but TYPO3 did not save everything: ' . implode(' | ', $result->warnings)]);
    }

    /** @param array<string, mixed> $job */
    private function update(array $job, array $changes): void
    {
        $this->connectionPool->getConnectionForTable(self::TABLE)
            ->update(self::TABLE, $changes + ['updated' => time()], ['uid' => (int)$job['uid']]);
    }

    private static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
}
