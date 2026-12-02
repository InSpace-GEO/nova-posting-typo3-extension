<?php

declare(strict_types=1);

namespace InSpace\NovaPocSite\Command;

use InSpace\NovaPublishing\Connection\ConnectionRepository;
use InSpace\NovaPublishing\Delivery\FileReferences;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\CMS\Core\Configuration\SiteWriter;
use TYPO3\CMS\Core\Core\Bootstrap;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Resource\StorageRepository;
use TYPO3\CMS\Core\Resource\Enum\DuplicationBehavior;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Seeds a small fictional customer site ("Muster Reinigung GmbH") for the PoC:
 *   Home · Leistungen → Gebäudereinigung (example service page) · Blog (news list) → Artikel (detail)
 *   News folder with one example article, a category and an image
 *   NOVA connection pointing at the fake posting-service from env vars.
 */
#[AsCommand(name: 'nova:poc:seed', description: 'Seed the NOVA PoC demo site (idempotent: skips when already seeded).')]
final class SeedCommand extends Command
{
    public function __construct(
        private readonly SiteFinder $siteFinder,
        private readonly SiteWriter $siteWriter,
        private readonly ConnectionPool $connectionPool,
        private readonly StorageRepository $storageRepository,
        private readonly ConnectionRepository $connections,
        private readonly FileReferences $fileReferences,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        Bootstrap::initializeBackendAuthentication();
        $site = $this->siteFinder->getSiteByIdentifier('main');
        $root = $site->getRootPageId();

        if ($this->countRows('tx_news_domain_model_news') > 0) {
            $output->writeln('Already seeded.');
            return Command::SUCCESS;
        }

        // Rely on site sets for TypoScript: remove the starter sys_template, if any.
        $this->connectionPool->getConnectionForTable('sys_template')->delete('sys_template', ['pid' => $root]);
        $this->connectionPool->getConnectionForTable('pages')->update('pages', ['title' => 'Home', 'slug' => '/'], ['uid' => $root]);

        $image = $this->exampleImage();

        // Step 1: pages and the category (relations below need real UIDs).
        $ids = $this->process([
            'pages' => [
                'NEW_services' => ['pid' => $root, 'hidden' => 0, 'title' => 'Leistungen', 'slug' => '/leistungen'],
                'NEW_cleaning' => ['pid' => 'NEW_services', 'hidden' => 0, 'title' => 'Gebäudereinigung', 'slug' => '/leistungen/gebaeudereinigung',
                    'seo_title' => 'Gebäudereinigung für Unternehmen | Muster Reinigung GmbH',
                    'description' => 'Professionelle Gebäudereinigung für Büros, Praxen und Gewerbeflächen.'],
                'NEW_blog' => ['pid' => $root, 'hidden' => 0, 'title' => 'Blog', 'slug' => '/blog'],
                'NEW_detail' => ['pid' => 'NEW_blog', 'hidden' => 0, 'title' => 'Artikel', 'slug' => '/blog/artikel', 'nav_hide' => 1],
                'NEW_folder' => ['pid' => $root, 'hidden' => 0, 'title' => 'News', 'doktype' => 254],
            ],
        ]);
        $ids += $this->process(['sys_category' => ['NEW_cat' => ['pid' => $ids['NEW_folder'], 'title' => 'Ratgeber']]]);

        // Step 2: content and the example article.
        $ids += $this->process([
            'tt_content' => [
                'NEW_home' => ['pid' => $root, 'CType' => 'text', 'colPos' => 0, 'header' => 'Willkommen bei Muster Reinigung GmbH', 'header_layout' => 1,
                    'bodytext' => '<p>Sauberkeit, Sicherheit und Service aus einer Hand.</p>'],
                // Example service page: the design an editor will map in Layouts.
                // DataHandler puts each new element on top, so they are listed last-to-first.
                'NEW_c3' => ['pid' => $ids['NEW_cleaning'], 'CType' => 'text', 'colPos' => 0, 'header' => 'Jetzt unverbindlich anfragen', 'header_layout' => 2,
                    'header_link' => 't3://page?uid=' . $root, 'bodytext' => '<p>Rufen Sie uns an: 0800 123 456</p>', 'frame_class' => 'ruler-before'],
                'NEW_c2' => ['pid' => $ids['NEW_cleaning'], 'CType' => 'text', 'colPos' => 0, 'header' => 'Unsere Leistungen', 'header_layout' => 2,
                    'bodytext' => '<ul><li>Unterhaltsreinigung</li><li>Glas- und Fensterreinigung</li><li>Grundreinigung</li></ul><p>Alle Leistungen werden individuell abgestimmt.</p>'],
                'NEW_c1' => ['pid' => $ids['NEW_cleaning'], 'CType' => 'textpic', 'colPos' => 0, 'header' => 'Gebäudereinigung für Unternehmen', 'header_layout' => 1,
                    'imageorient' => 25, 'bodytext' => '<p>Wir sorgen für saubere Büros, Praxen und Gewerbeflächen – zuverlässig und planbar.</p>'],
                'NEW_list' => ['pid' => $ids['NEW_blog'], 'CType' => 'news_pi1', 'colPos' => 0, 'pages' => (string)$ids['NEW_folder'],
                    'pi_flexform' => $this->flexform(['settings.detailPid' => (string)$ids['NEW_detail']])],
                'NEW_det' => ['pid' => $ids['NEW_detail'], 'CType' => 'news_newsdetail', 'colPos' => 0],
            ],
            'tx_news_domain_model_news' => [
                'NEW_news' => ['pid' => $ids['NEW_folder'], 'hidden' => 0, 'title' => 'Fensterreinigung im Frühjahr: darauf kommt es an',
                    'alternative_title' => 'Fensterreinigung im Frühjahr | Ratgeber',
                    'teaser' => 'Nach dem Winter brauchen Glasflächen besondere Pflege. So gehen Profis vor.',
                    'bodytext' => '<h2>Warum im Frühjahr?</h2><p>Streusalz und Pollen setzen sich auf Glas ab.</p><h2>Unser Vorgehen</h2><ul><li>Rahmen zuerst</li><li>Dann die Scheiben</li></ul>',
                    'description' => 'Tipps zur Fensterreinigung im Frühjahr vom Profi.',
                    'author' => 'Anna Beispiel', 'author_email' => 'redaktion@example.test',
                    'datetime' => time(), 'path_segment' => 'fensterreinigung-im-fruehjahr',
                    'categories' => (string)$ids['NEW_cat']],
            ],
        ]);
        // The pi_flexform XML is stored verbatim (DataHandler would expect an array).
        $this->connectionPool->getConnectionForTable('tt_content')->update('tt_content',
            ['pi_flexform' => $this->flexform(['settings.detailPid' => (string)$ids['NEW_detail']])], ['uid' => $ids['NEW_list']]);

        // Step 3: images, against the records that now exist.
        $this->fileReferences->attach([
            ['table' => 'tt_content', 'uid' => $ids['NEW_c1'], 'field' => 'image', 'pid' => $ids['NEW_cleaning'],
                'refs' => [['uid_local' => $image, 'alternative' => 'Reinigungskraft im Büro']]],
            ['table' => 'tx_news_domain_model_news', 'uid' => $ids['NEW_news'], 'field' => 'fal_media', 'pid' => $ids['NEW_folder'],
                'refs' => [['uid_local' => $image, 'alternative' => 'Saubere Fensterfront', 'showinpreview' => 1]]],
        ]);

        $config = $site->getConfiguration();
        $config['dependencies'] = ['inspace/nova-poc-site'];
        $config['routeEnhancers'] = [
            'News' => [
                'type' => 'Extbase', 'extension' => 'News', 'plugin' => 'Pi1',
                'limitToPages' => [$ids['NEW_detail']],
                'routes' => [['routePath' => '/{news-title}', '_controller' => 'News::detail', '_arguments' => ['news-title' => 'news']]],
                'defaultController' => 'News::detail',
                'aspects' => ['news-title' => ['type' => 'PersistedAliasMapper', 'tableName' => 'tx_news_domain_model_news', 'routeFieldName' => 'path_segment']],
            ],
        ];
        $this->siteWriter->write('main', $config);

        $postingUser = $this->createPostingUser($root, $ids['NEW_folder'], $ids['NEW_services']);
        $this->connections->save([
            'typo3_site' => 'main',
            'base_url' => (string)getenv('NOVA_POC_SERVICE_URL'),
            'nova_site_id' => (string)getenv('NOVA_POC_SITE_ID'),
            'api_token' => (string)getenv('NOVA_POC_TOKEN'),
            'webhook_secret' => (string)getenv('NOVA_POC_WEBHOOK_SECRET'),
            'posting_be_user' => $postingUser,
        ]);

        $output->writeln(sprintf('Seeded: example page %d, example news %d, news folder %d, detail page %d, posting user %d (nova).',
            $ids['NEW_cleaning'], $ids['NEW_news'], $ids['NEW_folder'], $ids['NEW_detail'], $postingUser));
        return Command::SUCCESS;
    }

    /**
     * A restricted posting user, set up the way a client would: no admin, one group with
     * - page access to the site, "show + edit content" on the news folder, "show + new page +
     *   edit page + edit content" on the services parent,
     * - table and field rights for news, content, file references and categories,
     * - a file mount on the folder NOVA imports images into (fileadmin/nova/).
     */
    private function createPostingUser(int $root, int $newsFolder, int $servicesParent): int
    {
        $storage = $this->storageRepository->getDefaultStorage();
        if (!$storage->hasFolder('nova')) {
            $storage->createFolder('nova');
        }
        $tables = ['pages', 'tt_content', 'tx_news_domain_model_news', 'sys_file_reference', 'sys_category'];
        $fields = [];
        foreach ($tables as $table) {
            foreach ($GLOBALS['TCA'][$table]['columns'] ?? [] as $field => $config) {
                if (!empty($config['exclude'])) {
                    $fields[] = $table . ':' . $field;
                }
            }
        }
        $contentTypes = [];
        foreach ($GLOBALS['TCA']['tt_content']['columns']['CType']['config']['items'] ?? [] as $item) {
            $value = $item['value'] ?? $item[1] ?? '';
            if (is_string($value) && $value !== '' && $value !== '--div--') {
                $contentTypes[] = 'tt_content:CType:' . $value;
            }
        }
        $ids = $this->process(['sys_filemounts' => ['NEW_mount' => [
            'pid' => 0, 'title' => 'NOVA images', 'identifier' => $storage->getUid() . ':/nova/']]]);
        $ids += $this->process(['be_groups' => ['NEW_group' => [
            'pid' => 0, 'title' => 'NOVA posting',
            'tables_select' => implode(',', $tables), 'tables_modify' => implode(',', $tables),
            'non_exclude_fields' => implode(',', $fields),
            'explicit_allowdeny' => implode(',', $contentTypes),
            'pagetypes_select' => '1,254',
            'db_mountpoints' => (string)$root,
            'file_mountpoints' => (string)$ids['NEW_mount'],
            'file_permissions' => 'readFolder,readFile,addFile,writeFile',
        ]]]);
        $ids += $this->process(['be_users' => ['NEW_user' => [
            'pid' => 0, 'disable' => 0, 'username' => 'nova', 'password' => 'Nova-' . bin2hex(random_bytes(12)) . '!',
            'usergroup' => (string)$ids['NEW_group'], 'options' => 3]]]);

        $pages = $this->connectionPool->getConnectionForTable('pages');
        $pages->update('pages', ['perms_groupid' => $ids['NEW_group'], 'perms_group' => 1], ['uid' => $root]);
        $pages->update('pages', ['perms_groupid' => $ids['NEW_group'], 'perms_group' => 1 | 16], ['uid' => $newsFolder]);
        $pages->update('pages', ['perms_groupid' => $ids['NEW_group'], 'perms_group' => 1 | 2 | 8 | 16], ['uid' => $servicesParent]);
        return $ids['NEW_user'];
    }

    /** @return array<string, int> NEW id => uid */
    private function process(array $data): array
    {
        $dh = GeneralUtility::makeInstance(DataHandler::class);
        $dh->start($data, []);
        $dh->process_datamap();
        if ($dh->errorLog !== []) {
            throw new \RuntimeException(implode("\n", $dh->errorLog));
        }
        return array_map('intval', $dh->substNEWwithIDs);
    }

    private function exampleImage(): int
    {
        $tmp = Environment::getVarPath() . '/transient/poc-example.png';
        GeneralUtility::mkdir_deep(dirname($tmp));
        $img = imagecreatetruecolor(800, 450);
        for ($x = 0; $x < 800; $x++) {
            imageline($img, $x, 0, $x, 449, imagecolorallocate($img, 18, (int)(64 + $x / 8), 107));
        }
        imagestring($img, 5, 300, 215, 'Beispielbild', imagecolorallocate($img, 255, 255, 255));
        imagepng($img, $tmp);
        $storage = $this->storageRepository->getDefaultStorage();
        $folder = $storage->hasFolder('poc') ? $storage->getFolder('poc') : $storage->createFolder('poc');
        return $storage->addFile($tmp, $folder, 'beispielbild.png', DuplicationBehavior::REPLACE)->getUid();
    }

    /** @param array<string, string> $settings */
    private function flexform(array $settings): string
    {
        $fields = '';
        foreach ($settings as $name => $value) {
            $fields .= '<field index="' . htmlspecialchars($name) . '"><value index="vDEF">' . htmlspecialchars($value) . '</value></field>';
        }
        return '<?xml version="1.0" encoding="utf-8" standalone="yes" ?><T3FlexForms><data><sheet index="sDEF"><language index="lDEF">'
            . $fields . '</language></sheet></data></T3FlexForms>';
    }

    private function countRows(string $table): int
    {
        return (int)$this->connectionPool->getConnectionForTable($table)->count('uid', $table, []);
    }
}
