<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Delivery;

use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Attaches file references to records that already exist.
 *
 * Verified on TYPO3 13.4: references created in the same datamap as a NEW parent stay
 * orphaned (tablenames/uid_foreign empty). The documented pattern, references with
 * explicit foreign fields against an existing parent, works; DataHandler then leaves the
 * parent's counter column at 0, so it is synced here from the actual relation count.
 */
final class FileReferences
{
    public function __construct(private readonly ConnectionPool $connectionPool) {}

    /**
     * @param list<array{table: string, uid: int, field: string, pid: int, refs: list<array<string, mixed>>}> $targets
     */
    /** @return list<string> TYPO3 messages for references it refused (empty when all were saved) */
    public function attach(array $targets, ?BackendUserAuthentication $actor = null): array
    {
        $data = [];
        $i = 0;
        foreach ($targets as $target) {
            $ids = [];
            foreach ($target['refs'] as $ref) {
                $id = 'NEW_fileref_' . $i++;
                $ids[] = $id;
                $data['sys_file_reference'][$id] = [
                    'pid' => $target['pid'],
                    'tablenames' => $target['table'],
                    'fieldname' => $target['field'],
                    'uid_foreign' => $target['uid'],
                ] + array_filter($ref, static fn ($v) => $v !== null);
            }
            if ($ids !== []) {
                $data[$target['table']][$target['uid']][$target['field']] = implode(',', $ids);
            }
        }
        if ($data === []) {
            return [];
        }
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start($data, [], $actor);
        $dataHandler->process_datamap();
        $warnings = array_map(static fn (string $m): string => 'Images: ' . DataHandlerMessages::clean($m), $dataHandler->errorLog);
        foreach ($targets as $target) {
            $count = $this->connectionPool->getConnectionForTable('sys_file_reference')->count('uid', 'sys_file_reference', [
                'tablenames' => $target['table'], 'fieldname' => $target['field'], 'uid_foreign' => $target['uid'], 'deleted' => 0,
            ]);
            // Counter column only, so the backend shows the right number of files.
            $this->connectionPool->getConnectionForTable($target['table'])
                ->update($target['table'], [$target['field'] => $count], ['uid' => $target['uid']]);
        }
        return $warnings;
    }
}
