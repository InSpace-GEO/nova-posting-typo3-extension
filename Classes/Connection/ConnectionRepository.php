<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Connection;

use TYPO3\CMS\Core\Database\ConnectionPool;

final class ConnectionRepository
{
    public const TABLE = 'tx_novapublishing_connection';
    public const POLICIES = ['draft_only', 'draft_and_publish'];

    public function __construct(private readonly ConnectionPool $connectionPool) {}

    /** @return list<Connection> */
    public function findAll(): array
    {
        $rows = $this->connectionPool->getQueryBuilderForTable(self::TABLE)
            ->select('*')->from(self::TABLE)->orderBy('typo3_site')
            ->executeQuery()->fetchAllAssociative();
        return array_map($this->map(...), $rows);
    }

    public function findByUid(int $uid): ?Connection
    {
        $row = $this->connectionPool->getConnectionForTable(self::TABLE)->select(['*'], self::TABLE, ['uid' => $uid])->fetchAssociative();
        return $row ? $this->map($row) : null;
    }

    public function findByTypo3Site(string $identifier): ?Connection
    {
        $row = $this->connectionPool->getConnectionForTable(self::TABLE)->select(['*'], self::TABLE, ['typo3_site' => $identifier])->fetchAssociative();
        return $row ? $this->map($row) : null;
    }

    public function findByNovaSiteId(string $novaSiteId): ?Connection
    {
        $row = $this->connectionPool->getConnectionForTable(self::TABLE)
            ->select(['*'], self::TABLE, ['nova_site_id' => strtolower($novaSiteId)])->fetchAssociative();
        return $row ? $this->map($row) : null;
    }

    /**
     * Create or update the connection of one TYPO3 site. Blank secrets keep the stored
     * values (standard §6: saving unrelated settings preserves stored secrets).
     *
     * Current limitation: one connection per TYPO3 site. Switching service URL or NOVA
     * site ID should isolate layouts/queue/history per environment (standard §5); not yet.
     *
     * @param array<string, mixed> $values
     */
    public function save(array $values): int
    {
        $site = (string)$values['typo3_site'];
        $existing = $this->connectionPool->getConnectionForTable(self::TABLE)
            ->select(['uid'], self::TABLE, ['typo3_site' => $site])->fetchOne();
        $box = SecretBox::fromGlobals();

        $row = [
            'typo3_site' => $site,
            'base_url' => rtrim(trim((string)($values['base_url'] ?? '')), '/'),
            'nova_site_id' => strtolower(trim((string)($values['nova_site_id'] ?? ''))),
            'posting_be_user' => (int)($values['posting_be_user'] ?? 0),
            'parent_page' => (int)($values['parent_page'] ?? 0),
            'publication_policy' => in_array($values['publication_policy'] ?? '', self::POLICIES, true) ? $values['publication_policy'] : 'draft_only',
            'paused' => !empty($values['paused']) ? 1 : 0,
            'updated' => time(),
        ];
        foreach (['token' => 'token_encrypted', 'webhook_secret' => 'webhook_secret_encrypted'] as $field => $column) {
            $plain = trim((string)($values[$field] ?? ''));
            if ($plain !== '') {
                $row[$column] = $box->seal($plain);
            }
        }

        $db = $this->connectionPool->getConnectionForTable(self::TABLE);
        if ($existing !== false) {
            $db->update(self::TABLE, $row, ['uid' => (int)$existing]);
            return (int)$existing;
        }
        $db->insert(self::TABLE, $row + ['created' => time(), 'discovery_cursor' => '']);
        return (int)$db->lastInsertId();
    }

    public function saveCursor(int $uid, ?string $cursor): void
    {
        $this->connectionPool->getConnectionForTable(self::TABLE)
            ->update(self::TABLE, ['discovery_cursor' => $cursor ?? '', 'last_discovery_at' => time(), 'updated' => time()], ['uid' => $uid]);
    }

    public function lastDiscoveryAt(int $uid): int
    {
        return (int)$this->connectionPool->getConnectionForTable(self::TABLE)
            ->select(['last_discovery_at'], self::TABLE, ['uid' => $uid])->fetchOne();
    }

    /** @param array<string, mixed> $row */
    private function map(array $row): Connection
    {
        $box = SecretBox::fromGlobals();
        return new Connection(
            uid: (int)$row['uid'],
            typo3Site: (string)$row['typo3_site'],
            baseUrl: rtrim((string)$row['base_url'], '/'),
            novaSiteId: strtolower((string)$row['nova_site_id']),
            token: $box->open((string)($row['token_encrypted'] ?? '')),
            webhookSecret: $box->open((string)($row['webhook_secret_encrypted'] ?? '')),
            postingBackendUser: (int)$row['posting_be_user'],
            parentPage: (int)$row['parent_page'],
            publicationPolicy: (string)$row['publication_policy'],
            paused: (bool)$row['paused'],
            discoveryCursor: ($row['discovery_cursor'] ?? '') !== '' ? (string)$row['discovery_cursor'] : null,
        );
    }
}
