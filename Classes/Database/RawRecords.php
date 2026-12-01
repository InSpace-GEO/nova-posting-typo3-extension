<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Database;

use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;

/**
 * Record lookups that see hidden/scheduled records (drafts!) but never deleted ones.
 * TYPO3's Connection::select() applies the frontend enable-field restrictions, which
 * would make NOVA's own hidden drafts invisible to replay detection.
 */
final class RawRecords
{
    public function __construct(private readonly ConnectionPool $connectionPool) {}

    /**
     * @param array<string, scalar> $where
     * @return array<string, mixed>|null
     */
    public function row(string $table, array $where, array $columns = ['*']): ?array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable($table);
        $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());
        $qb->select(...$columns)->from($table)->setMaxResults(1);
        foreach ($where as $column => $value) {
            $qb->andWhere($qb->expr()->eq($column, $qb->createNamedParameter($value)));
        }
        $row = $qb->executeQuery()->fetchAssociative();
        return $row === false ? null : $row;
    }

    /** @param array<string, scalar> $where */
    public function value(string $table, string $column, array $where): mixed
    {
        return $this->row($table, $where, [$column])[$column] ?? null;
    }
}
