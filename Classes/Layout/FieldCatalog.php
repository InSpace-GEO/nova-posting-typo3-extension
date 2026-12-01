<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Layout;

use InSpace\NovaPublishing\Database\RawRecords;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;

/**
 * Captures an example record and lists its writable fields, driven by TCA.
 *
 * Destinations:
 *   news  one tx_news_domain_model_news record (+ file references, categories)
 *   page  one page + its default-language content elements, in render order
 *
 * The capture (structure) is stored with every layout revision, so deliveries keep
 * using the frozen design even if the example is edited or deleted later.
 */
final class FieldCatalog
{
    public const NEWS = 'news';
    public const PAGE = 'page';
    public const DESTINATIONS = [
        self::NEWS => ['label' => 'News article (EXT:news)', 'table' => 'tx_news_domain_model_news'],
        self::PAGE => ['label' => 'Page with content elements', 'table' => 'pages'],
    ];

    private const NEWS_FIELDS = [
        'title' => 'Title', 'alternative_title' => 'Alternative title', 'teaser' => 'Teaser',
        'bodytext' => 'Text', 'description' => 'Meta description', 'keywords' => 'Keywords',
        'author' => 'Author', 'author_email' => 'Author email', 'path_segment' => 'URL segment',
        'fal_media' => 'Media', 'categories' => 'Categories',
    ];
    private const PAGE_FIELDS = [
        'title' => 'Page title', 'nav_title' => 'Navigation title', 'seo_title' => 'SEO title',
        'description' => 'Meta description', 'og_title' => 'Open Graph title', 'og_description' => 'Open Graph description',
        'slug' => 'URL path', 'og_image' => 'Open Graph image',
    ];
    private const ELEMENT_FIELDS = [
        'header' => 'Header', 'subheader' => 'Subheader', 'bodytext' => 'Text',
        'image' => 'Images', 'assets' => 'Media', 'header_link' => 'Header link',
    ];
    /** Columns never copied from the example into a new record. */
    public const SYSTEM_COLUMNS = [
        'uid', 'pid', 'tstamp', 'crdate', 'deleted', 'hidden', 'starttime', 'endtime', 'sorting', 'editlock',
        't3ver_oid', 't3ver_wsid', 't3ver_state', 't3ver_stage', 'l10n_parent', 'l18n_parent', 'l10n_source',
        'l10n_state', 'l10n_diffsource', 'l18n_diffsource', 'sys_language_uid', 'tx_novapublishing_operation',
        'import_id', 'import_source', 'perms_userid', 'perms_groupid', 'perms_user', 'perms_group', 'perms_everybody',
        'cruser_id', 'SYS_LASTCHANGED', 'rowDescription', 'notes',
    ];

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly RawRecords $raw,
    ) {}

    /**
     * @return array{structure: array<string, mixed>, fields: array<string, array<string, mixed>>}
     */
    public function capture(string $destination, int $exampleUid): array
    {
        return $destination === self::NEWS ? $this->captureNews($exampleUid) : $this->capturePage($exampleUid);
    }

    private function captureNews(int $uid): array
    {
        $table = 'tx_news_domain_model_news';
        $row = $this->row($table, $uid);
        $fields = [];
        foreach (self::NEWS_FIELDS as $column => $label) {
            if (!isset($GLOBALS['TCA'][$table]['columns'][$column])) {
                continue;
            }
            $fields["$table:$uid:$column"] = $this->descriptor($table, $uid, $column, $label, 'Article', $row, null, $column === 'title');
        }
        return [
            'structure' => [
                'destination' => self::NEWS,
                'record' => $row,
                'files' => ['fal_media' => $this->fileReferences($table, $uid, 'fal_media')],
                'categories' => $this->categoryUids($table, $uid),
            ],
            'fields' => $fields,
        ];
    }

    private function capturePage(int $uid): array
    {
        $page = $this->row('pages', $uid);
        $fields = [];
        foreach (self::PAGE_FIELDS as $column => $label) {
            if (isset($GLOBALS['TCA']['pages']['columns'][$column])) {
                $fields["pages:$uid:$column"] = $this->descriptor('pages', $uid, $column, $label, 'Page', $page, null, $column === 'title');
            }
        }

        $qb = $this->connectionPool->getQueryBuilderForTable('tt_content');
        $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());
        $elements = $qb->select('*')->from('tt_content')
            ->where(
                $qb->expr()->eq('pid', $uid),
                $qb->expr()->eq('sys_language_uid', 0),
                $qb->expr()->eq('hidden', 0),
            )
            ->orderBy('colPos')->addOrderBy('sorting')
            ->executeQuery()->fetchAllAssociative();

        $files = ['pages' => ['og_image' => $this->fileReferences('pages', $uid, 'og_image')], 'tt_content' => []];
        foreach ($elements as $position => $element) {
            $ctype = (string)$element['CType'];
            $shown = $this->shownColumns('tt_content', $ctype);
            $group = sprintf('Element %d · %s', $position + 1, $this->ctypeLabel($ctype));
            foreach (self::ELEMENT_FIELDS as $column => $label) {
                if (!in_array($column, $shown, true)) {
                    continue;
                }
                $fields["tt_content:{$element['uid']}:$column"] = $this->descriptor('tt_content', (int)$element['uid'], $column, $label, $group, $element, (int)$element['uid'], false);
            }
            foreach (['image', 'assets'] as $fileColumn) {
                if (in_array($fileColumn, $shown, true)) {
                    $files['tt_content'][$element['uid']][$fileColumn] = $this->fileReferences('tt_content', (int)$element['uid'], $fileColumn);
                }
            }
        }

        return [
            'structure' => ['destination' => self::PAGE, 'record' => $page, 'elements' => $elements, 'files' => $files],
            'fields' => $fields,
        ];
    }

    /** @param array<string, mixed> $row */
    private function descriptor(string $table, int $uid, string $column, string $label, string $group, array $row, ?int $element, bool $required): array
    {
        $type = $this->fieldType($table, $column, (string)($row['CType'] ?? ''));
        $value = $row[$column] ?? '';
        $sample = match ($type) {
            'image' => $this->firstFileName($table, $uid, $column),
            'relation' => $this->categoryTitles($table, $uid),
            default => trim(html_entity_decode(strip_tags(str_replace(['</p>', '<br>', '</li>', '</h2>', '</h3>'], ' ', (string)$value)), ENT_QUOTES | ENT_HTML5)),
        };
        return [
            'key' => "$table:$uid:$column",
            'table' => $table, 'uid' => $uid, 'column' => $column,
            'label' => $label, 'group' => $group, 'type' => $type,
            'sample' => mb_substr((string)$sample, 0, 160),
            'element' => $element,
            'required' => $required,
            'purposes' => Purposes::forType($type),
        ];
    }

    /** text | rich_text | image | slug | link | relation */
    private function fieldType(string $table, string $column, string $ctype): string
    {
        $config = $GLOBALS['TCA'][$table]['columns'][$column]['config'] ?? [];
        if ($ctype !== '') {
            $config = array_replace_recursive($config, $GLOBALS['TCA'][$table]['types'][$ctype]['columnsOverrides'][$column]['config'] ?? []);
        }
        return match ($config['type'] ?? '') {
            'file' => 'image',
            'slug' => 'slug',
            'link' => 'link',
            'category', 'select', 'group' => 'relation',
            'text' => !empty($config['enableRichtext']) ? 'rich_text' : 'text',
            default => 'text',
        };
    }

    /** @return list<string> columns visible for a record type, palettes expanded */
    private function shownColumns(string $table, string $type): array
    {
        $showitem = (string)($GLOBALS['TCA'][$table]['types'][$type]['showitem'] ?? '');
        $columns = [];
        foreach (explode(',', $showitem) as $item) {
            $parts = array_map('trim', explode(';', $item));
            if ($parts[0] === '--palette--' && isset($parts[2])) {
                foreach (explode(',', (string)($GLOBALS['TCA'][$table]['palettes'][$parts[2]]['showitem'] ?? '')) as $paletteItem) {
                    $columns[] = trim(explode(';', $paletteItem)[0]);
                }
            } elseif ($parts[0] !== '' && !str_starts_with($parts[0], '--')) {
                $columns[] = $parts[0];
            }
        }
        return $columns;
    }

    private function ctypeLabel(string $ctype): string
    {
        foreach ($GLOBALS['TCA']['tt_content']['columns']['CType']['config']['items'] ?? [] as $item) {
            if (($item['value'] ?? null) === $ctype) {
                $label = (string)($item['label'] ?? $ctype);
                return str_starts_with($label, 'LLL:') && isset($GLOBALS['LANG']) ? $GLOBALS['LANG']->sL($label) : $ctype;
            }
        }
        return $ctype;
    }

    /** @return array<string, mixed> */
    private function row(string $table, int $uid): array
    {
        $row = $this->raw->row($table, ['uid' => $uid]); // hidden examples are valid designs
        if ($row === null) {
            throw new \RuntimeException(sprintf('Example %s:%d not found.', $table, $uid));
        }
        return $row;
    }

    /** @return list<array<string, mixed>> */
    public function fileReferences(string $table, int $uid, string $field): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable('sys_file_reference');
        $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());
        return $qb->select('uid_local', 'title', 'description', 'alternative', 'link', 'crop', 'autoplay', 'showinpreview')
            ->from('sys_file_reference')
            ->where(
                $qb->expr()->eq('tablenames', $qb->createNamedParameter($table)),
                $qb->expr()->eq('fieldname', $qb->createNamedParameter($field)),
                $qb->expr()->eq('uid_foreign', $uid),
            )
            ->orderBy('sorting_foreign')
            ->executeQuery()->fetchAllAssociative();
    }

    private function firstFileName(string $table, int $uid, string $field): string
    {
        $refs = $this->fileReferences($table, $uid, $field);
        if ($refs === []) {
            return '';
        }
        return (string)$this->connectionPool->getConnectionForTable('sys_file')
            ->select(['name'], 'sys_file', ['uid' => (int)$refs[0]['uid_local']])->fetchOne();
    }

    /** @return list<int> */
    private function categoryUids(string $table, int $uid): array
    {
        return array_map('intval', $this->connectionPool->getConnectionForTable('sys_category_record_mm')
            ->select(['uid_local'], 'sys_category_record_mm', ['tablenames' => $table, 'fieldname' => 'categories', 'uid_foreign' => $uid], [], ['sorting_foreign' => 'ASC'])
            ->fetchFirstColumn());
    }

    private function categoryTitles(string $table, int $uid): string
    {
        $titles = [];
        foreach ($this->categoryUids($table, $uid) as $categoryUid) {
            $titles[] = (string)$this->connectionPool->getConnectionForTable('sys_category')
                ->select(['title'], 'sys_category', ['uid' => $categoryUid])->fetchOne();
        }
        return implode(', ', $titles);
    }

    /** Suggested first-time rules, so the editor starts from something sensible. */
    public static function suggest(string $destination, array $fields): array
    {
        $rules = [];
        $news = ['title' => 'h1', 'alternative_title' => 'title', 'description' => 'meta_description', 'teaser' => 'top_content',
            'bodytext' => 'bottom_content', 'author' => 'author_name', 'fal_media' => 'image_url', 'path_segment' => 'url'];
        $page = ['title' => 'h1', 'seo_title' => 'title', 'description' => 'meta_description', 'slug' => 'url'];
        $headlineDone = $introDone = $imageDone = false;
        foreach ($fields as $key => $field) {
            $purpose = null;
            if ($destination === self::NEWS) {
                $purpose = $news[$field['column']] ?? null;
            } elseif ($field['table'] === 'pages') {
                $purpose = $page[$field['column']] ?? null;
            } elseif ($field['column'] === 'header' && !$headlineDone) {
                $purpose = 'h1'; $headlineDone = true;
            } elseif ($field['column'] === 'bodytext' && !$introDone) {
                $purpose = 'top_content'; $introDone = true;
            } elseif (in_array($field['column'], ['image', 'assets'], true) && !$imageDone && $field['sample'] !== '') {
                $purpose = 'image_url'; $imageDone = true;
            }
            $rules[$key] = $purpose !== null && Purposes::fits($purpose, $field['type'])
                ? ['mode' => 'map', 'purpose' => $purpose]
                : ['mode' => 'keep', 'purpose' => ''];
        }
        return $rules;
    }
}
