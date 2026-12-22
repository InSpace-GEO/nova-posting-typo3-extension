<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Delivery;

use InSpace\NovaPublishing\Configuration\Settings;
use InSpace\NovaPublishing\Connection\Connection;
use InSpace\NovaPublishing\Connection\ConnectionRepository;
use InSpace\NovaPublishing\Event\EventOutbox;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Locking\LockFactory;
use TYPO3\CMS\Core\Locking\LockingStrategyInterface;

/**
 * One batch for one connection, under one lock (as the WordPress plugin does):
 * discover when a wake is pending, the backstop is due or an admin asked (with "Polling only":
 * on every run) → process jobs → replay the event outbox.
 */
final class DeliveryRunner
{
    private const BACKSTOP_SECONDS = 900;
    private const WAKE_RETENTION_SECONDS = 30 * 86400;

    public function __construct(
        private readonly ConnectionRepository $connections,
        private readonly DiscoveryWorker $discovery,
        private readonly DeliveryProcessor $processor,
        private readonly EventOutbox $outbox,
        private readonly ConnectionPool $connectionPool,
        private readonly LockFactory $lockFactory,
        private readonly Settings $settings,
    ) {}

    /** @return list<string> log lines */
    public function run(Connection $connection, bool $forceDiscovery = false): array
    {
        if (!$connection->isComplete()) {
            return ['Connection is incomplete.'];
        }
        $capabilities = LockingStrategyInterface::LOCK_CAPABILITY_EXCLUSIVE | LockingStrategyInterface::LOCK_CAPABILITY_NOBLOCK;
        $lock = $this->lockFactory->createLocker('nova_publishing_' . $connection->uid, $capabilities);
        try {
            if (!$lock->acquire($capabilities)) {
                return ['Another run is in progress; it will pick up new work.'];
            }
        } catch (\Throwable) {
            return ['Another run is in progress; it will pick up new work.'];
        }

        $log = [];
        try {
            $wakes = $this->pendingWakes($connection->uid);
            $due = $this->settings->pollingOnly
                || time() - $this->connections->lastDiscoveryAt($connection->uid) > self::BACKSTOP_SECONDS;
            if ($forceDiscovery || $wakes !== [] || $due) {
                try {
                    $fresh = $this->connections->findByUid($connection->uid) ?? $connection; // current cursor
                    $found = $this->discovery->discover($fresh);
                    $this->markDrained($wakes);
                    $log[] = sprintf('Discovery: %d announcement(s).', $found);
                } catch (RetryLater $e) {
                    $log[] = $e->getMessage();
                } catch (\RuntimeException $e) {
                    $log[] = 'Discovery failed: ' . $e->getMessage();
                }
            }
            $this->processor->processPending($connection);
            $this->outbox->drain($connection);
        } finally {
            $lock->release();
        }
        return $log;
    }

    /** @return list<int> */
    private function pendingWakes(int $connectionUid): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable('tx_novapublishing_wake');
        return array_map('intval', $qb->select('uid')->from('tx_novapublishing_wake')
            ->where($qb->expr()->eq('connection', $connectionUid), $qb->expr()->eq('drained_at', 0))
            ->executeQuery()->fetchFirstColumn());
    }

    /** @param list<int> $uids */
    private function markDrained(array $uids): void
    {
        $db = $this->connectionPool->getConnectionForTable('tx_novapublishing_wake');
        foreach ($uids as $uid) {
            $db->update('tx_novapublishing_wake', ['drained_at' => time()], ['uid' => $uid]);
        }
        // Wakes are only "poll now" hints: drop handled ones after 30 days so the table stays small.
        $qb = $this->connectionPool->getQueryBuilderForTable('tx_novapublishing_wake');
        $qb->delete('tx_novapublishing_wake')
            ->where(
                $qb->expr()->gt('drained_at', 0),
                $qb->expr()->lt('drained_at', $qb->createNamedParameter(time() - self::WAKE_RETENTION_SECONDS, \Doctrine\DBAL\ParameterType::INTEGER)),
            )
            ->executeStatement();
    }
}
