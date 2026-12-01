<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Delivery;

use InSpace\NovaPublishing\Api\PostingClient;
use InSpace\NovaPublishing\Connection\Connection;
use InSpace\NovaPublishing\Connection\ConnectionRepository;
use TYPO3\CMS\Core\Database\ConnectionPool;

/**
 * Reads the delivery feed from the saved cursor.
 *
 * Invariant: every returned item is enqueued BEFORE next_cursor is saved, in one DB
 * transaction, so a crash never skips work. A delivery ID announced again (new attempt)
 * is enqueued again; never filter by "already seen".
 */
final class DiscoveryWorker
{
    private const JOB_TABLE = 'tx_novapublishing_job';
    private const MAX_PAGES_PER_RUN = 20;

    public function __construct(
        private readonly PostingClient $client,
        private readonly ConnectionRepository $connections,
        private readonly ConnectionPool $connectionPool,
    ) {}

    /** @return int number of announcements enqueued */
    public function discover(Connection $connection): int
    {
        $cursor = $connection->discoveryCursor;
        $enqueued = 0;

        for ($page = 0; $page < self::MAX_PAGES_PER_RUN; $page++) {
            $response = $this->client->listDeliveries($connection, $cursor);
            $status = $response->getStatusCode();
            if ($status === 429 || $status >= 500) {
                throw new RetryLater($status, $response->getHeaderLine('Retry-After'));
            }
            if ($status === 401 || $status === 403) {
                // Site paused or suspended in NOVA, or token revoked: the cursor stays, the next run tries again.
                throw new RetryLater($status, '300');
            }
            if ($status !== 200) {
                throw new \RuntimeException(sprintf('Delivery feed returned HTTP %d.', $status));
            }
            $page_ = json_decode((string)$response->getBody(), true, 512, JSON_BIGINT_AS_STRING);
            $items = $page_['items'] ?? null;
            if (!is_array($items)) {
                throw new \RuntimeException('Delivery feed response has no items array.');
            }
            $next = $page_['next_cursor'] ?? null;

            $db = $this->connectionPool->getConnectionForTable(self::JOB_TABLE);
            $db->transactional(function () use ($db, $connection, $items, $next): void {
                foreach ($items as $item) {
                    $db->insert(self::JOB_TABLE, [
                        'connection' => $connection->uid,
                        'delivery_id' => (string)$item['id'],
                        'content_item_version_id' => (string)$item['content_item_version_id'],
                        'source_sha256' => (string)$item['source_sha256'],
                        'announced_at' => (string)$item['created_at'],
                        'state' => 'discovered',
                        'created' => time(),
                        'updated' => time(),
                    ]);
                }
                // Same transaction as the inserts.
                $this->connections->saveCursor($connection->uid, is_string($next) ? $next : null);
            });

            $enqueued += count($items);
            $cursor = is_string($next) ? $next : $cursor;
            if ($items === []) {
                break; // terminal page; keep its checkpoint
            }
        }

        // TODO: collapse duplicate "discovered" rows for the same delivery_id into one job that
        // refetches once and compares attempts, instead of processing each announcement.
        return $enqueued;
    }
}
