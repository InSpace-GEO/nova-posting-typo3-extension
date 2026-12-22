<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Delivery;

use InSpace\NovaPublishing\Configuration\Settings;
use InSpace\NovaPublishing\Connection\Connection;
use InSpace\NovaPublishing\Database\RawRecords;
use InSpace\NovaPublishing\Layout\FieldCatalog;
use InSpace\NovaPublishing\Layout\LayoutRepository;
use InSpace\NovaPublishing\Layout\TemplateProjector;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Writes a delivery that was released against a synchronized layout revision.
 *
 * New native item = the frozen example structure, with each field per its saved rule:
 *   keep → the example's value · map → the delivered value · omit → empty
 * Current limits: creates new items only (no updates of earlier deliveries), default
 * language only, FlexForm/inline-child columns of copied elements are not carried over.
 */
final class LayoutWriter implements NativeWriterInterface
{
    public function __construct(
        private readonly LayoutRepository $layouts,
        private readonly ImageImporter $images,
        private readonly ConnectionPool $connectionPool,
        private readonly SiteFinder $siteFinder,
        private readonly RawRecords $raw,
        private readonly FileReferences $fileReferences,
        private readonly Settings $settings,
    ) {}

    public function supports(array $snapshot): bool
    {
        return is_array($snapshot['configuration'] ?? null);
    }

    public function write(Connection $connection, array $snapshot, string $operationMarker): NativeResult
    {
        $config = $snapshot['configuration'];
        $revision = $this->layouts->findByRemote((string)$config['id'], (int)$config['revision']);
        if ($revision === null) {
            throw new NativeWriteFailed('layout_unknown', sprintf('No local layout revision matches template %s revision %d.', $config['id'], $config['revision']));
        }
        $layout = $this->layouts->find((int)$revision['layout']);
        $structure = $revision['capture']['structure'];
        $destination = (string)$structure['destination'];
        $table = FieldCatalog::DESTINATIONS[$destination]['table'];

        $existing = $this->findByMarker($table, $operationMarker);
        if ($existing !== null) {
            return $this->result($connection, $destination, $existing, $snapshot);
        }
        $this->assertLayoutOfSite($connection, $layout, $structure, $destination);
        $draft = PublicationIntent::isDraft($snapshot, $this->settings->forceDraft);

        $values = $this->resolveValues($revision, $snapshot);
        [$data, $files] = $destination === FieldCatalog::NEWS
            ? $this->newsData($layout, $structure, $revision['rules'], $values, $draft, $operationMarker)
            : $this->pageData($layout, $structure, $revision['rules'], $values, $draft, $operationMarker);

        $actor = PostingActor::for($connection, $this->settings, $this->siteFinder);
        if ($draft) {
            self::assertMayHide($actor, $table);
        }
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start($data, [], $actor);
        try {
            $dataHandler->process_datamap();
        } catch (\Throwable $e) {
            // Another extension's save hook crashed. If nothing was written, NOVA learns why.
            if ($this->findByMarker($table, $operationMarker) === null) {
                throw new NativeWriteFailed('typo3_refused', DataHandlerMessages::refusal(
                    ['The save was stopped by an error: ' . $e->getMessage()]));
            }
            throw new NativeWriteUncertain('Save crashed after the item was created: ' . $e->getMessage());
        }
        $ids = $dataHandler->substNEWwithIDs;
        $uid = (int)($ids['NEW_item'] ?? 0) ?: ($this->findByMarker($table, $operationMarker) ?? 0);
        $messages = array_map(DataHandlerMessages::clean(...), $dataHandler->errorLog);
        if ($uid <= 0) {
            // TYPO3 refused the item (permissions, or another extension's save hook). Nothing was
            // written: NOVA gets TYPO3's reason; the site's extension list stays on the connection screen.
            throw new NativeWriteFailed('typo3_refused', DataHandlerMessages::refusal($messages));
        }
        if ($draft) {
            $this->ensureHidden($table, $uid);
        }
        // Second step: file references against the records that now exist (see FileReferences).
        // Known gap: a crash between the two steps leaves the item without its images.
        foreach ($files as &$target) {
            $target['uid'] = (int)$ids[$target['uid']];
            $target['pid'] = is_string($target['pid']) ? (int)$ids[$target['pid']] : $target['pid'];
        }
        $warnings = $this->fileReferences->attach($files, $actor);
        return $this->result($connection, $destination, $uid, $snapshot)->withWarnings([...$messages, ...$warnings]);
    }

    /**
     * DataHandler silently skips fields the user may not edit, so without the "hidden" field the
     * item would be saved visible. Refuse before writing anything.
     *
     * @throws NativeWriteFailed
     */
    private static function assertMayHide(BackendUserAuthentication $actor, string $table): void
    {
        $exclude = (bool)($GLOBALS['TCA'][$table]['columns']['hidden']['exclude'] ?? false);
        if ($exclude && !$actor->check('non_exclude_fields', $table . ':hidden')) {
            throw new NativeWriteFailed('draft_rights', sprintf(
                'The posting user may not edit the field %s:hidden, so the item can\'t be saved as a draft. Allow that field in the posting user\'s backend group (Access Rights → Allowed excludefields).',
                $table,
            ));
        }
    }

    /**
     * After the save: a draft must really be hidden, whatever another extension's save hook did.
     *
     * @throws NativeWriteUncertain
     */
    private function ensureHidden(string $table, int $uid): void
    {
        if ((int)$this->raw->value($table, 'hidden', ['uid' => $uid]) === 1) {
            return;
        }
        $this->connectionPool->getConnectionForTable($table)->update($table, ['hidden' => 1], ['uid' => $uid]);
        if ((int)$this->raw->value($table, 'hidden', ['uid' => $uid]) !== 1) {
            throw new NativeWriteUncertain(sprintf('%s:%d was saved but could not be hidden as a draft.', $table, $uid));
        }
    }

    /**
     * In a TYPO3 install with several sites, a delivery may only use a layout of the site its
     * connection belongs to, and a new page may only be created inside that site. News storage
     * folders are not tied to a site (one folder is often shared by several sites), so news
     * layouts are checked by their site only.
     *
     * @throws NativeWriteFailed
     */
    private function assertLayoutOfSite(Connection $connection, ?array $layout, array $structure, string $destination): void
    {
        if ($layout === null) {
            throw new NativeWriteFailed('layout_site', 'The layout of this delivery was deleted in TYPO3.');
        }
        if ((string)$layout['typo3_site'] !== $connection->typo3Site) {
            throw new NativeWriteFailed('layout_site', sprintf(
                'The layout belongs to TYPO3 site "%s", not to "%s" that this connection serves.', $layout['typo3_site'], $connection->typo3Site));
        }
        if ($destination !== FieldCatalog::PAGE) {
            return;
        }
        $pid = (int)$layout['storage_pid'] ?: (int)($structure['record']['pid'] ?? 0);
        try {
            $pageSite = $this->siteFinder->getSiteByPageId($pid)->getIdentifier();
        } catch (\Throwable) {
            $pageSite = null;
        }
        if ($pageSite !== $connection->typo3Site) {
            throw new NativeWriteFailed('layout_site', sprintf(
                'The page would be created under page %d, which is not part of TYPO3 site "%s".', $pid, $connection->typo3Site));
        }
    }

    /**
     * Delivered value per field key, converted to the native field type.
     * @return array<string, mixed>
     */
    private function resolveValues(array $revision, array $snapshot): array
    {
        $values = [];
        foreach ($revision['capture']['fields'] as $key => $field) {
            $rule = $revision['rules'][$key] ?? ['mode' => 'keep'];
            if ($rule['mode'] !== 'map') {
                continue;
            }
            $raw = $snapshot['content'][TemplateProjector::fieldId($key)] ?? null;
            if ($raw === null || $raw === '' || $raw === []) {
                if ($field['required']) {
                    throw new NativeWriteFailed('missing_field', sprintf('The delivery has no value for required field "%s".', $field['label']));
                }
                continue; // absent optional value: leave the field empty rather than inventing one
            }
            $raw = is_array($raw) ? (string)reset($raw) : (string)$raw;
            // Delivered content is cleaned before it is saved (see ContentSanitizer).
            $values[$key] = match ($field['type']) {
                'rich_text' => ContentSanitizer::richText($raw),
                'image' => ['file' => $this->images->import($raw), 'alt' => ContentSanitizer::plainText((string)($snapshot['content'][TemplateProjector::altFieldId($key)] ?? ''))],
                'slug' => self::slugSegment($raw),
                'text' => ContentSanitizer::plainText($raw),
                // Layouts only map purposes that fit text, rich text, image or slug fields (Purposes::fits).
                default => throw new NativeWriteFailed('field_type', sprintf('NOVA cannot write into "%s" (field type %s).', $field['label'], $field['type'])),
            };
        }
        return $values;
    }

    private function newsData(array $layout, array $structure, array $rules, array $values, bool $draft, string $marker): array
    {
        $table = 'tx_news_domain_model_news';
        $example = $structure['record'];
        $pid = (int)$layout['storage_pid'] ?: (int)$example['pid'];
        $row = $this->copyable($table, $example);
        $files = [];
        $categories = implode(',', $structure['categories'] ?? []);

        foreach ($rules as $key => $rule) {
            [, , $column] = explode(':', $key);
            if ($column === 'fal_media') {
                $files[] = ['table' => $table, 'uid' => 'NEW_item', 'field' => 'fal_media', 'pid' => $pid,
                    'refs' => $this->fileRefs($rule, $values[$key] ?? null, $structure['files']['fal_media'] ?? [], true)];
                continue;
            }
            if ($column === 'categories') {
                $categories = $rule['mode'] === 'omit' ? '' : $categories;
                continue;
            }
            $row[$column] = $this->applyRule($rule, $key, $values, $example[$column] ?? '');
        }
        if (($row['path_segment'] ?? '') !== '' && ($rules["$table:{$example['uid']}:path_segment"]['mode'] ?? 'keep') !== 'map') {
            $row['path_segment'] = ''; // never reuse the example's URL; let TYPO3 generate one from the title
        }
        if (($row['path_segment'] ?? '') !== '') {
            $this->assertFree($table, ['path_segment' => $row['path_segment'], 'pid' => $pid], $row['path_segment']);
        }

        $row = ['pid' => $pid, 'hidden' => $draft ? 1 : 0, 'datetime' => time(), 'categories' => $categories,
            'tx_novapublishing_operation' => $marker] + $row;
        return [[$table => ['NEW_item' => $row]], $files];
    }

    private function pageData(array $layout, array $structure, array $rules, array $values, bool $draft, string $marker): array
    {
        $example = $structure['record'];
        $pid = (int)$layout['storage_pid'] ?: (int)$example['pid'];
        $page = $this->copyable('pages', $example);
        $page['slug'] = '';
        $files = [];
        $content = [];

        foreach ($rules as $key => $rule) {
            [$table, $uid, $column] = explode(':', $key);
            if ($table !== 'pages') {
                continue;
            }
            if ($column === 'og_image') {
                $files[] = ['table' => 'pages', 'uid' => 'NEW_item', 'field' => 'og_image', 'pid' => 'NEW_item',
                    'refs' => $this->fileRefs($rule, $values[$key] ?? null, $structure['files']['pages']['og_image'] ?? [], false)];
                continue;
            }
            $page[$column] = $this->applyRule($rule, $key, $values, $example[$column] ?? '');
        }
        if ($page['slug'] !== '') {
            $parentSlug = (string)$this->raw->value('pages', 'slug', ['uid' => $pid]);
            $page['slug'] = rtrim($parentSlug, '/') . '/' . $page['slug'];
            $this->assertFree('pages', ['slug' => $page['slug'], 'sys_language_uid' => 0], $page['slug']);
        }

        // DataHandler places every new element at the top of its page, so insert last-to-first;
        // each element keeps its own colPos (unlike "-NEW" after-placement, which copies colPos).
        foreach (array_reverse($structure['elements'], true) as $position => $element) {
            $id = 'NEW_ce' . $position;
            $row = $this->copyable('tt_content', $element);
            $row['pid'] = 'NEW_item';
            foreach (['image', 'assets'] as $fileColumn) {
                if (!array_key_exists($fileColumn, $structure['files']['tt_content'][$element['uid']] ?? [])) {
                    continue;
                }
                $key = "tt_content:{$element['uid']}:$fileColumn";
                $files[] = ['table' => 'tt_content', 'uid' => $id, 'field' => $fileColumn, 'pid' => 'NEW_item',
                    'refs' => $this->fileRefs($rules[$key] ?? ['mode' => 'keep'], $values[$key] ?? null,
                        $structure['files']['tt_content'][$element['uid']][$fileColumn], false)];
            }
            foreach (['header', 'subheader', 'bodytext', 'header_link'] as $column) {
                $key = "tt_content:{$element['uid']}:$column";
                if (isset($rules[$key])) {
                    $row[$column] = $this->applyRule($rules[$key], $key, $values, $element[$column] ?? '');
                }
            }
            $content[$id] = $row;
        }

        $page = ['pid' => $pid, 'hidden' => $draft ? 1 : 0, 'tx_novapublishing_operation' => $marker] + $page;
        return [array_filter(['pages' => ['NEW_item' => $page], 'tt_content' => $content]), $files];
    }

    private function applyRule(array $rule, string $key, array $values, mixed $exampleValue): mixed
    {
        return match ($rule['mode']) {
            'map' => $values[$key] ?? '',
            'omit' => '',
            default => $exampleValue,
        };
    }

    /**
     * Reference rows for one file field.
     * keep → the example's references (same files, same alt texts) · map → the imported file · omit → none
     * @return list<array<string, mixed>>
     */
    private function fileRefs(array $rule, ?array $imported, array $exampleRefs, bool $preview): array
    {
        if ($rule['mode'] === 'map') {
            return $imported !== null
                ? [['uid_local' => $imported['file'], 'alternative' => $imported['alt']] + ($preview ? ['showinpreview' => 1] : [])]
                : [];
        }
        return $rule['mode'] === 'keep' ? array_values($exampleRefs) : [];
    }

    /** Example columns that can be copied as plain values into a new record. */
    private function copyable(string $table, array $row): array
    {
        $out = [];
        foreach ($row as $column => $value) {
            $type = $GLOBALS['TCA'][$table]['columns'][$column]['config']['type'] ?? null;
            if ($type === null || in_array($column, FieldCatalog::SYSTEM_COLUMNS, true)
                || in_array($type, ['inline', 'file', 'category', 'flex', 'passthrough', 'none'], true)) {
                continue;
            }
            $out[$column] = $value;
        }
        return $out;
    }

    /** Standard §7: an occupied URL stops the write for review instead of replacing content. */
    private function assertFree(string $table, array $where, string $url): void
    {
        $qb = $this->connectionPool->getQueryBuilderForTable($table);
        $qb->getRestrictions()->removeAll();
        $qb->select('uid')->from($table)->where($qb->expr()->eq('deleted', 0));
        foreach ($where as $column => $value) {
            $qb->andWhere($qb->expr()->eq($column, $qb->createNamedParameter($value)));
        }
        if ($qb->executeQuery()->fetchOne() !== false) {
            throw new NativeWriteFailed('url_occupied', sprintf('The URL "%s" is already used. Review the existing item before NOVA writes here.', $url));
        }
    }

    private function findByMarker(string $table, string $marker): ?int
    {
        $uid = $this->raw->value($table, 'uid', ['tx_novapublishing_operation' => $marker]);
        return $uid === null ? null : (int)$uid;
    }

    private function result(Connection $connection, string $destination, int $uid, array $snapshot): NativeResult
    {
        $table = FieldCatalog::DESTINATIONS[$destination]['table'];
        $record = $this->raw->row($table, ['uid' => $uid]) ?? throw new NativeWriteUncertain(sprintf('%s:%d disappeared after writing.', $table, $uid));
        $draft = (int)$record['hidden'] === 1;
        return new NativeResult(
            publicationRef: sprintf('typo3:%s:%d;operation:%s', $table, $uid, $record['tx_novapublishing_operation']),
            confirmedAt: new \DateTimeImmutable('@' . (int)$record['tstamp']),
            cmsStatus: $draft ? 'draft' : 'published',
            url: $this->publicUrl($connection, $destination, $record),
            urlStatus: $draft ? 'provisional' : 'final',
        );
    }

    /** The path URL the item has (or will have once published), or null if it has none. */
    private function publicUrl(Connection $connection, string $destination, array $record): ?string
    {
        try {
            $base = rtrim((string)$this->siteFinder->getSiteByIdentifier($connection->typo3Site)->getBase(), '/');
        } catch (\Throwable) {
            return null;
        }
        if ($destination === FieldCatalog::PAGE) {
            return $record['slug'] !== '' ? $base . $record['slug'] : null;
        }
        // News: detail page path + path_segment (matches a PersistedAliasMapper route enhancer).
        $detailPid = $this->raw->value('tt_content', 'pid', ['CType' => 'news_newsdetail', 'hidden' => 0]);
        if ($detailPid === null || ($record['path_segment'] ?? '') === '') {
            return null;
        }
        $detailSlug = (string)$this->raw->value('pages', 'slug', ['uid' => (int)$detailPid]);
        return $base . rtrim($detailSlug, '/') . '/' . $record['path_segment'];
    }

    public static function slugSegment(string $url): string
    {
        $path = trim((string)(parse_url($url, PHP_URL_PATH) ?? $url), '/');
        $segment = mb_strtolower(basename($path));
        $segment = strtr($segment, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
        $segment = preg_replace('/\.html?$/', '', $segment);
        return trim(preg_replace('/[^a-z0-9]+/', '-', $segment), '-');
    }
}
