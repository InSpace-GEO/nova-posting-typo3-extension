<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Connection;

use InSpace\NovaPublishing\Security\OutboundUrlGuard;
use TYPO3\CMS\Core\Database\ConnectionPool;

final class ConnectionRepository
{
    public const TABLE = 'tx_novapublishing_connection';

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
        $baseUrl = rtrim(trim((string)($values['base_url'] ?? '')), '/');
        OutboundUrlGuard::fromEnvironment()->assertServiceUrl($baseUrl);
        $novaSiteId = strtolower(trim((string)($values['nova_site_id'] ?? '')));
        $stored = $this->connectionPool->getConnectionForTable(self::TABLE)
            ->select(['uid', 'base_url', 'nova_site_id', 'token_encrypted', 'webhook_secret_encrypted'], self::TABLE, ['typo3_site' => $site])->fetchAssociative();
        $existing = $stored === false ? false : $stored['uid'];
        // Stored secrets only stay with the service they were issued for: after a change of service URL
        // or NOVA site ID they must be entered again, so the token is never sent to a new address.
        if ($stored !== false
            && (rtrim((string)$stored['base_url'], '/') !== $baseUrl || strtolower((string)$stored['nova_site_id']) !== $novaSiteId)) {
            foreach (['api_token' => 'token_encrypted', 'webhook_secret' => 'webhook_secret_encrypted'] as $field => $column) {
                if ((string)$stored[$column] !== '' && trim((string)($values[$field] ?? '')) === '') {
                    throw new \InvalidArgumentException('You changed the service URL or NOVA site ID: enter the API token and webhook signing secret again.');
                }
            }
        }
        $box = SecretBox::fromGlobals();

        $row = [
            'typo3_site' => $site,
            'base_url' => $baseUrl,
            'nova_site_id' => $novaSiteId,
            'posting_be_user' => (int)($values['posting_be_user'] ?? 0),
            'updated' => time(),
        ];
        // Form field "api_token", not "token": TYPO3 reads a POSTed "token" as its own backend route token.
        foreach (['api_token' => 'token_encrypted', 'webhook_secret' => 'webhook_secret_encrypted'] as $field => $column) {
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
            discoveryCursor: ($row['discovery_cursor'] ?? '') !== '' ? (string)$row['discovery_cursor'] : null,
        );
    }
}
