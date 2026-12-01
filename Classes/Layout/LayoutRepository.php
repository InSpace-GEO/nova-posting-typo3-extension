<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Layout;

use TYPO3\CMS\Core\Database\ConnectionPool;

/**
 * Layouts and their frozen revisions. A revision = captured structure + field list + rules,
 * plus the template identity posting-service confirmed when it was synchronized.
 */
final class LayoutRepository
{
    private const LAYOUT = 'tx_novapublishing_layout';
    private const REVISION = 'tx_novapublishing_layout_revision';

    public function __construct(private readonly ConnectionPool $connectionPool) {}

    /** @return list<array<string, mixed>> layouts with their latest revision's sync state */
    public function findAllWithState(): array
    {
        $layouts = $this->connectionPool->getConnectionForTable(self::LAYOUT)
            ->select(['*'], self::LAYOUT, [], [], ['name' => 'ASC'])->fetchAllAssociative();
        foreach ($layouts as &$layout) {
            $latest = $this->latestRevision((int)$layout['uid']);
            $layout['synced'] = $latest !== null && (int)$latest['synced_at'] > 0;
            $layout['remote_revision'] = $latest['remote_revision'] ?? 0;
        }
        return $layouts;
    }

    public function find(int $uid): ?array
    {
        return $this->connectionPool->getConnectionForTable(self::LAYOUT)->select(['*'], self::LAYOUT, ['uid' => $uid])->fetchAssociative() ?: null;
    }

    public function findByExample(string $typo3Site, string $destination, int $exampleUid): ?array
    {
        return $this->connectionPool->getConnectionForTable(self::LAYOUT)
            ->select(['*'], self::LAYOUT, ['typo3_site' => $typo3Site, 'destination' => $destination, 'example_uid' => $exampleUid])
            ->fetchAssociative() ?: null;
    }

    /** @param array<string, mixed> $values */
    public function create(array $values): int
    {
        $db = $this->connectionPool->getConnectionForTable(self::LAYOUT);
        $db->insert(self::LAYOUT, $values + ['current_revision' => 0, 'created' => time(), 'updated' => time()]);
        return (int)$db->lastInsertId();
    }

    /**
     * Saves one coherent revision (standard §2: "Save the layout as one revision").
     * @param array<string, mixed> $capture  ['structure' => ..., 'fields' => ...]
     * @param array<string, array{mode: string, purpose: string}> $rules
     */
    public function addRevision(int $layoutUid, array $capture, array $rules, string $name): int
    {
        $layout = $this->find($layoutUid);
        $revision = (int)$layout['current_revision'] + 1;
        $this->connectionPool->getConnectionForTable(self::REVISION)->insert(self::REVISION, [
            'layout' => $layoutUid,
            'revision' => $revision,
            'captured_structure' => json_encode($capture, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'rules' => json_encode($rules, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'created' => time(),
        ]);
        $this->connectionPool->getConnectionForTable(self::LAYOUT)
            ->update(self::LAYOUT, ['current_revision' => $revision, 'name' => $name, 'updated' => time()], ['uid' => $layoutUid]);
        return $revision;
    }

    public function latestRevision(int $layoutUid): ?array
    {
        $row = $this->connectionPool->getConnectionForTable(self::REVISION)
            ->select(['*'], self::REVISION, ['layout' => $layoutUid], [], ['revision' => 'DESC'], 1)->fetchAssociative();
        return $row ? $this->decode($row) : null;
    }

    /** The newest earlier revision that posting-service already knows, to update its template in place. */
    public function lastSyncedRevision(int $layoutUid): ?array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(self::REVISION);
        $row = $qb->select('*')->from(self::REVISION)
            ->where($qb->expr()->eq('layout', $layoutUid), $qb->expr()->gt('synced_at', 0))
            ->orderBy('revision', 'DESC')->setMaxResults(1)
            ->executeQuery()->fetchAssociative();
        return $row ? $this->decode($row) : null;
    }

    /** Resolves the frozen revision a delivery was released against. */
    public function findByRemote(string $templateId, int $remoteRevision): ?array
    {
        $row = $this->connectionPool->getConnectionForTable(self::REVISION)
            ->select(['*'], self::REVISION, ['remote_template_id' => strtolower($templateId), 'remote_revision' => $remoteRevision])
            ->fetchAssociative();
        return $row ? $this->decode($row) : null;
    }

    public function markSynced(int $revisionUid, string $templateId, int $remoteRevision): void
    {
        $this->connectionPool->getConnectionForTable(self::REVISION)->update(self::REVISION, [
            'remote_template_id' => strtolower($templateId),
            'remote_revision' => $remoteRevision,
            'synced_at' => time(),
        ], ['uid' => $revisionUid]);
    }

    /** @param array<string, mixed> $row */
    private function decode(array $row): array
    {
        $row['capture'] = json_decode((string)$row['captured_structure'], true) ?: [];
        $row['rules'] = json_decode((string)$row['rules'], true) ?: [];
        return $row;
    }
}
