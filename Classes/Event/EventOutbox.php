<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Event;

use InSpace\NovaPublishing\Api\PostingClient;
use InSpace\NovaPublishing\Connection\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;

/**
 * Persist-then-send. The stored body is the only body ever sent for that event_id.
 * 202 (or a replay returning the original 202) = accepted. 409 = investigate, never re-mint.
 */
final class EventOutbox
{
    private const TABLE = 'tx_novapublishing_event';
    private const MAX_ATTEMPTS = 12;

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly PostingClient $client,
    ) {}

    /** @param array<string, mixed> $event built by EventFactory */
    public function enqueue(int $jobUid, array $event): void
    {
        $this->connectionPool->getConnectionForTable(self::TABLE)->insert(self::TABLE, [
            'job' => $jobUid,
            'event_id' => $event['event_id'],
            'kind' => $event['kind'],
            'body' => json_encode($event, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'status' => 'pending',
        ]);
    }

    public function drain(Connection $connection): void
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $rows = $qb->select('e.*', 'j.delivery_id')
            ->from(self::TABLE, 'e')
            ->join('e', 'tx_novapublishing_job', 'j', 'j.uid = e.job')
            ->where(
                $qb->expr()->eq('j.connection', $connection->uid),
                $qb->expr()->eq('e.status', $qb->createNamedParameter('pending')),
                $qb->expr()->lte('e.next_try', time()),
            )
            ->orderBy('e.uid')
            ->setMaxResults(50)
            ->executeQuery()->fetchAllAssociative();

        $db = $this->connectionPool->getConnectionForTable(self::TABLE);
        foreach ($rows as $row) {
            $response = $this->client->postEvent($connection, (string)$row['delivery_id'], (string)$row['body']);
            $code = $response->getStatusCode();
            $attempts = (int)$row['attempts'] + 1;
            $update = ['attempts' => $attempts, 'last_response' => substr($code . ' ' . (string)$response->getBody(), 0, 2000)];

            if ($code === 202) {
                $update['status'] = 'accepted';
            } elseif ($code === 409 || $code === 400 || $code === 422) {
                $update['status'] = 'needs_review'; // surface in the delivery log
            } elseif ($code === 401 || $code === 403) {
                // Site paused or suspended in NOVA, or token revoked: keep the receipt and retry; never exhaust it.
                $update['attempts'] = (int)$row['attempts'];
                $update['next_try'] = time() + 300;
            } elseif ($attempts >= self::MAX_ATTEMPTS) {
                $update['status'] = 'exhausted';
            } else {
                $retryAfter = (int)$response->getHeaderLine('Retry-After');
                $backoff = $retryAfter > 0 ? $retryAfter : min(3600, (2 ** $attempts) * 15) + random_int(0, 15);
                $update['next_try'] = time() + $backoff;
            }
            $db->update(self::TABLE, $update, ['uid' => (int)$row['uid']]);
            if ($code === 429) {
                break;
            }
        }
    }
}
