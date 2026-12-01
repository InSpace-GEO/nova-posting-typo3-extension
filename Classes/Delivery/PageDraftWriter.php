<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Delivery;

use InSpace\NovaPublishing\Connection\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Phase 0 writer: a delivery WITHOUT a template (`configuration: null`) becomes a new,
 * hidden page under the connection's parent page with one Text element.
 *
 * Deliberately narrow: new pages only, default language only, no images yet.
 * Anything else is refused so we never touch existing live content.
 */
final class PageDraftWriter implements NativeWriterInterface
{
    public function __construct(private readonly ConnectionPool $connectionPool) {}

    public function supports(array $snapshot): bool
    {
        return ($snapshot['configuration'] ?? null) === null;
    }

    public function write(Connection $connection, array $snapshot, string $operationMarker): NativeResult
    {
        $existing = $this->findByMarker($operationMarker);
        if ($existing !== null) {
            return $this->result($existing, $operationMarker);
        }
        if ($connection->parentPage <= 0) {
            throw new NativeWriteFailed('no_parent_page', 'Choose a parent page for new NOVA pages on the connection screen.');
        }
        if (($snapshot['publication_status'] ?? 'draft') !== 'draft' && $connection->publicationPolicy === 'draft_only') {
            throw new NativeWriteFailed('policy', 'This installation only creates drafts; NOVA requested publication.');
        }

        $content = $snapshot['content'];
        $h1 = trim((string)($content['h1'] ?? $content['title'] ?? ''));
        if ($h1 === '') {
            throw new NativeWriteFailed('missing_h1', 'Delivery has neither h1 nor title.');
        }
        // `content` usually already contains the <h1>; then the element gets no header of its own.
        $body = (string)($content['content'] ?? '');
        $bodyHasH1 = preg_match('/<h1[\s>]/i', $body) === 1;

        $page = [
            'pid' => $connection->parentPage,
            'title' => $h1,
            'hidden' => 1,
            'tx_novapublishing_operation' => $operationMarker,
        ];
        if (isset($content['meta_description'])) {
            $page['description'] = (string)$content['meta_description'];
        }
        if (isset($content['title']) && isset($GLOBALS['TCA']['pages']['columns']['seo_title'])) {
            $page['seo_title'] = (string)$content['title'];
        }
        // TODO: slug from $snapshot['url'] (strip the site language base, check uniqueness in
        // the site, stop for review if occupied). For now DataHandler generates one from the title.

        $data = [
            'pages' => ['NEW_page' => $page],
            'tt_content' => ['NEW_text' => [
                'pid' => 'NEW_page',
                'CType' => 'text',
                'colPos' => 0,
                'header' => $bodyHasH1 ? '' : $h1,
                'header_layout' => $bodyHasH1 ? 100 : 1,
                // DataHandler applies the RTE transformation of the site's preset on save.
                'bodytext' => $body,
            ]],
        ];

        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start($data, [], PostingActor::for($connection));
        $dataHandler->process_datamap();
        if ($dataHandler->errorLog !== []) {
            // Possible partial commit; the processor must reconcile via the marker before reporting.
            throw new NativeWriteUncertain(implode('; ', $dataHandler->errorLog));
        }
        $pageUid = (int)($dataHandler->substNEWwithIDs['NEW_page'] ?? 0);
        if ($pageUid <= 0) {
            throw new NativeWriteUncertain('DataHandler returned no page ID.');
        }
        return $this->result($pageUid, $operationMarker);
    }

    private function findByMarker(string $marker): ?int
    {
        $qb = $this->connectionPool->getQueryBuilderForTable('pages');
        $qb->getRestrictions()->removeAll();
        $uid = $qb->select('uid')->from('pages')
            ->where(
                $qb->expr()->eq('tx_novapublishing_operation', $qb->createNamedParameter($marker)),
                $qb->expr()->eq('deleted', 0),
            )
            ->executeQuery()->fetchOne();
        return $uid === false ? null : (int)$uid;
    }

    private function result(int $pageUid, string $marker): NativeResult
    {
        // TODO: generate the preview/intended URL with PageRouter for the publication report.
        return new NativeResult(
            publicationRef: 'typo3:pages:' . $pageUid . ';operation:' . $marker,
            confirmedAt: new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            cmsStatus: 'draft',
        );
    }
}
