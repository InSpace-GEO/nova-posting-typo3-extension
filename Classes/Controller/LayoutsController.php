<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Controller;

use InSpace\NovaPublishing\Connection\ConnectionRepository;
use InSpace\NovaPublishing\Database\RawRecords;
use InSpace\NovaPublishing\Layout\FieldCatalog;
use InSpace\NovaPublishing\Layout\LayoutRepository;
use InSpace\NovaPublishing\Layout\LayoutSync;
use InSpace\NovaPublishing\Layout\Purposes;
use InSpace\NovaPublishing\Security\BackendAccess;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Backend\Template\ModuleTemplate;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Http\RedirectResponse;
use TYPO3\CMS\Core\Messaging\FlashMessage;
use TYPO3\CMS\Core\Messaging\FlashMessageService;
use TYPO3\CMS\Core\Page\PageRenderer;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;

/**
 * NOVA → Layouts (standard §1–§5), guided like the WordPress plugin:
 *   index        saved layouts with their saved/synchronized state
 *   destination  1. Destination & approach: TYPO3 site, NOVA type, native destination
 *   design       2. Choose a design: search an example record
 *   rules        3. Content rules: preview + inspector, keep / map / omit, Save layout
 *   save, sync   POST actions
 * Works without credentials; synchronizing needs a connection.
 */
final class LayoutsController
{
    private const NOVA_TYPES = ['informative' => 'Informative', 'service' => 'Service', 'category' => 'Category'];

    public function __construct(
        private readonly ModuleTemplateFactory $moduleTemplateFactory,
        private readonly ConnectionRepository $connections,
        private readonly ConnectionPool $connectionPool,
        private readonly PageRenderer $pageRenderer,
        private readonly SiteFinder $siteFinder,
        private readonly LayoutRepository $layouts,
        private readonly FieldCatalog $catalog,
        private readonly LayoutSync $sync,
        private readonly UriBuilder $uriBuilder,
        private readonly FlashMessageService $flashMessages,
        private readonly RawRecords $raw,
        private readonly BackendAccess $access,
    ) {}

    public function indexAction(ServerRequestInterface $request): ResponseInterface
    {
        $params = array_merge($request->getQueryParams(), (array)$request->getParsedBody());
        $action = (string)($params['action'] ?? 'index');
        try {
            if (in_array($action, ['save', 'sync'], true) && $request->getMethod() !== 'POST') {
                throw new \RuntimeException('Saving and synchronizing only work from the form.');
            }
            return match ($action) {
                'destination' => $this->destination($request, $params),
                'design' => $this->design($request, $params),
                'rules' => $this->rules($request, $params),
                'save' => $this->save($params),
                'sync' => $this->doSync($params),
                default => $this->list($request),
            };
        } catch (\Throwable $e) {
            if (!in_array($action, ['destination', 'design', 'rules', 'save', 'sync'], true)) {
                throw $e; // The overview itself failed: redirecting to it would loop.
            }
            $this->flash($e->getMessage(), ContextualFeedbackSeverity::ERROR);
            return $this->redirect([]);
        }
    }

    private function list(ServerRequestInterface $request): ResponseInterface
    {
        $layouts = array_values(array_filter(
            $this->layouts->findAllWithState(),
            fn (array $layout): bool => $this->access->canUseSite((string)$layout['typo3_site']),
        ));
        foreach ($layouts as &$layout) {
            $layout['destinationLabel'] = FieldCatalog::DESTINATIONS[$layout['destination']]['label'] ?? $layout['destination'];
            $layout['example'] = $this->exampleTitle((string)$layout['destination'], (int)$layout['example_uid']);
        }
        $view = $this->view($request, 'Layouts');
        $view->assignMultiple(['layouts' => $layouts, 'hasConnection' => $this->hasConnection()]);
        return $view->renderResponse('Layouts/Index');
    }

    private function destination(ServerRequestInterface $request, array $params): ResponseInterface
    {
        $sites = [];
        foreach ($this->siteFinder->getAllSites() as $site) {
            if (!$this->access->canUseSite($site->getIdentifier())) {
                continue;
            }
            $sites[$site->getIdentifier()] = $site->getIdentifier() . ' (' . $site->getBase() . ')';
        }
        $view = $this->view($request, 'Layout setup');
        $view->assignMultiple([
            'step' => 1, 'sites' => $sites, 'novaTypes' => self::NOVA_TYPES,
            'destinations' => array_map(static fn ($d) => $d['label'], FieldCatalog::DESTINATIONS),
            'current' => $params,
        ]);
        return $view->renderResponse('Layouts/Destination');
    }

    private function design(ServerRequestInterface $request, array $params): ResponseInterface
    {
        $setup = $this->setupParams($params);
        $query = trim((string)($params['q'] ?? ''));
        $view = $this->view($request, 'Layout setup');
        $view->assignMultiple([
            'step' => 2, 'setup' => $setup, 'q' => $query,
            'candidates' => $this->candidates($setup['site'], $setup['destination'], $query),
            'destinationLabel' => FieldCatalog::DESTINATIONS[$setup['destination']]['label'],
        ]);
        return $view->renderResponse('Layouts/Design');
    }

    private function rules(ServerRequestInterface $request, array $params): ResponseInterface
    {
        $setup = $this->setupParams($params);
        $example = (int)($params['example'] ?? 0);
        $this->assertExample($setup['site'], $setup['destination'], $example);
        $capture = $this->catalog->capture($setup['destination'], $example);
        $layout = $this->layouts->findByExample($setup['site'], $setup['destination'], $example);
        $revision = $layout ? $this->layouts->latestRevision((int)$layout['uid']) : null;

        $rules = $revision['rules'] ?? FieldCatalog::suggest($setup['destination'], $capture['fields']);
        // Standard §4: saved rules whose field disappeared must be shown, never silently redirected.
        $missing = [];
        foreach ($revision['rules'] ?? [] as $key => $rule) {
            if (!isset($capture['fields'][$key]) && $rule['mode'] !== 'keep') {
                $missing[] = ['key' => $key, 'label' => $revision['capture']['fields'][$key]['group'] . ' → ' . $revision['capture']['fields'][$key]['label'], 'purpose' => Purposes::ALL[$rule['purpose']]['label'] ?? $rule['mode']];
            }
        }

        $groups = [];
        foreach ($capture['fields'] as $key => $field) {
            $field['rule'] = $rules[$key] ?? ['mode' => 'keep', 'purpose' => ''];
            $field['md5'] = md5($key);
            $field['domId'] = 'f-' . $field['md5'];
            $groups[$field['group']][] = $field;
        }

        $this->pageRenderer->loadJavaScriptModule('@inspace/nova-publishing/layout-rules.js');
        $view = $this->view($request, 'Layout setup');
        $view->assignMultiple([
            'step' => 3, 'setup' => $setup, 'example' => $example,
            'exampleTitle' => $this->exampleTitle($setup['destination'], $example),
            'previewUrl' => $this->previewUrl($setup['site'], $setup['destination'], $example),
            'groups' => $groups, 'missing' => $missing, 'layout' => $layout, 'revision' => $revision,
            'synced' => $revision !== null && (int)$revision['synced_at'] > 0,
            'hasConnection' => $this->hasConnection($setup['site']),
            'name' => $layout['name'] ?? sprintf('%s · %s', self::NOVA_TYPES[$setup['type']] ?? $setup['type'], $this->exampleTitle($setup['destination'], $example)),
        ]);
        return $view->renderResponse('Layouts/Rules');
    }

    private function save(array $params): ResponseInterface
    {
        $setup = $this->setupParams($params);
        $example = (int)($params['example'] ?? 0);
        $this->assertExample($setup['site'], $setup['destination'], $example);
        $capture = $this->catalog->capture($setup['destination'], $example);

        $rules = [];
        foreach ($capture['fields'] as $key => $field) {
            $posted = $params['rules'][md5($key)] ?? [];
            $mode = in_array($posted['mode'] ?? '', ['keep', 'map', 'omit'], true) ? $posted['mode'] : 'keep';
            $purpose = (string)($posted['purpose'] ?? '');
            if ($mode === 'map' && !Purposes::fits($purpose, $field['type'])) {
                throw new \InvalidArgumentException(sprintf('Choose what NOVA should write into "%s → %s", or keep it.', $field['group'], $field['label']));
            }
            if ($mode === 'omit' && $field['required']) {
                throw new \InvalidArgumentException(sprintf('"%s" is required by TYPO3 and cannot be omitted.', $field['label']));
            }
            $rules[$key] = ['mode' => $mode, 'purpose' => $mode === 'map' ? $purpose : ''];
        }

        $name = trim((string)($params['name'] ?? '')) ?: 'Layout';
        $layout = $this->layouts->findByExample($setup['site'], $setup['destination'], $example);
        $layoutUid = $layout !== null ? (int)$layout['uid'] : $this->layouts->create([
            'typo3_site' => $setup['site'], 'name' => $name, 'nova_page_type' => $setup['type'],
            'destination' => $setup['destination'], 'example_uid' => $example,
            // Not taken from the request: new items go where the example lives (LayoutWriter).
            'storage_pid' => 0,
        ]);
        $revision = $this->layouts->addRevision($layoutUid, $capture, $rules, $name);
        $this->flash(sprintf('Saved locally as revision %d. Synchronize it so NOVA uses it.', $revision), ContextualFeedbackSeverity::OK);
        return $this->redirect(['action' => 'rules', 'example' => $example] + $setup);
    }

    private function doSync(array $params): ResponseInterface
    {
        $layout = $this->layouts->find((int)($params['layout'] ?? 0)) ?? throw new \RuntimeException('Layout not found.');
        $this->access->assertSite((string)$layout['typo3_site']);
        $connection = $this->connections->findByTypo3Site((string)$layout['typo3_site']);
        if ($connection === null || !$connection->isComplete()) {
            throw new \RuntimeException('Set up the NOVA connection for this site before synchronizing.');
        }
        $this->flash($this->sync->sync($connection, (int)$layout['uid']), ContextualFeedbackSeverity::OK);
        return $this->redirect(['action' => 'rules', 'example' => $layout['example_uid'], 'site' => $layout['typo3_site'],
            'type' => $layout['nova_page_type'], 'destination' => $layout['destination']]);
    }

    /** @return array{site: string, type: string, destination: string} */
    private function setupParams(array $params): array
    {
        $destination = (string)($params['destination'] ?? '');
        if (!isset(FieldCatalog::DESTINATIONS[$destination])) {
            throw new \InvalidArgumentException('Choose a destination first.');
        }
        $type = (string)($params['type'] ?? '');
        if (!preg_match('/^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/', $type)) {
            throw new \InvalidArgumentException('Choose a NOVA content type first.');
        }
        $site = $this->siteFinder->getSiteByIdentifier((string)($params['site'] ?? ''))->getIdentifier();
        $this->access->assertSite($site);
        return ['site' => $site, 'type' => $type, 'destination' => $destination];
    }

    /** @return list<array<string, mixed>> */
    private function candidates(string $site, string $destination, string $query): array
    {
        $table = FieldCatalog::DESTINATIONS[$destination]['table'];
        $qb = $this->connectionPool->getQueryBuilderForTable($table);
        $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());
        $qb->select('uid', 'pid', 'title', 'hidden')->from($table)
            ->where($qb->expr()->eq('sys_language_uid', 0), $qb->expr()->eq('tx_novapublishing_operation', $qb->createNamedParameter('')))
            ->orderBy('title')->setMaxResults(100);
        if ($destination === FieldCatalog::PAGE) {
            $qb->addSelect('slug')->andWhere($qb->expr()->eq('doktype', 1));
        } else {
            $qb->addSelect('path_segment');
        }
        if ($query !== '') {
            $like = '%' . $qb->escapeLikeWildcards($query) . '%';
            $qb->andWhere($qb->expr()->or(
                $qb->expr()->like('title', $qb->createNamedParameter($like)),
                $qb->expr()->like($destination === FieldCatalog::PAGE ? 'slug' : 'path_segment', $qb->createNamedParameter($like)),
            ));
        }
        $out = [];
        foreach ($qb->executeQuery()->fetchAllAssociative() as $row) {
            $pageUid = $destination === FieldCatalog::PAGE ? (int)$row['uid'] : (int)$row['pid'];
            if (!$this->access->canShowPage($pageUid) || !$this->belongsToSite($site, $destination, $pageUid)) {
                continue;
            }
            $row['path'] = $destination === FieldCatalog::PAGE ? $row['slug'] : $this->pageTitle((int)$row['pid']) . ' / ' . $row['path_segment'];
            $row['previewUrl'] = $this->previewUrl($site, $destination, (int)$row['uid']);
            $out[] = $row;
        }
        return $out;
    }

    /**
     * The example record must fit the chosen site (see belongsToSite) and sit on a page the user may show:
     * capturing it reads the whole record.
     */
    private function assertExample(string $site, string $destination, int $uid): void
    {
        $table = FieldCatalog::DESTINATIONS[$destination]['table'];
        $pid = $this->raw->value($table, $destination === FieldCatalog::PAGE ? 'uid' : 'pid', ['uid' => $uid]);
        $pageUid = (int)($pid ?? 0);
        if ($pageUid <= 0 || !$this->belongsToSite($site, $destination, $pageUid) || !$this->access->canShowPage($pageUid)) {
            throw new \RuntimeException('Choose an example from this site that you have access to.');
        }
    }

    /**
     * A page example must be a page of the chosen site. A news example may sit in any storage
     * folder: EXT:news storage is not tied to a site (one folder is often shared by several sites).
     */
    private function belongsToSite(string $site, string $destination, int $pageUid): bool
    {
        if ($destination !== FieldCatalog::PAGE) {
            return true;
        }
        try {
            return $this->siteFinder->getSiteByPageId($pageUid)->getIdentifier() === $site;
        } catch (\Throwable) {
            return false;
        }
    }

    private function previewUrl(string $site, string $destination, int $uid): ?string
    {
        $base = rtrim((string)$this->siteFinder->getSiteByIdentifier($site)->getBase(), '/');
        if ($destination === FieldCatalog::PAGE) {
            $slug = $this->raw->value('pages', 'slug', ['uid' => $uid]);
            return $slug === null ? null : $base . $slug;
        }
        $segment = $this->raw->value('tx_news_domain_model_news', 'path_segment', ['uid' => $uid]);
        $detailPid = $this->raw->value('tt_content', 'pid', ['CType' => 'news_newsdetail']);
        if ($segment === null || $detailPid === null) {
            return null;
        }
        $detailSlug = $this->raw->value('pages', 'slug', ['uid' => (int)$detailPid]);
        return $base . rtrim((string)$detailSlug, '/') . '/' . $segment;
    }

    private function exampleTitle(string $destination, int $uid): string
    {
        $table = FieldCatalog::DESTINATIONS[$destination]['table'] ?? 'pages';
        return (string)($this->raw->value($table, 'title', ['uid' => $uid]) ?? '[deleted example #' . $uid . ']');
    }

    private function pageTitle(int $uid): string
    {
        return (string)$this->raw->value('pages', 'title', ['uid' => $uid]);
    }

    private function hasConnection(?string $site = null): bool
    {
        foreach ($this->connections->findAll() as $connection) {
            if ($connection->isComplete() && ($site === null || $connection->typo3Site === $site)) {
                return true;
            }
        }
        return false;
    }

    private function view(ServerRequestInterface $request, string $title): ModuleTemplate
    {
        $this->pageRenderer->addCssFile('EXT:nova_publishing/Resources/Public/Css/nova-brand.css');
        $view = $this->moduleTemplateFactory->create($request);
        $view->setTitle('NOVA', $title);
        return $view;
    }

    private function redirect(array $params): ResponseInterface
    {
        return new RedirectResponse((string)$this->uriBuilder->buildUriFromRoute('nova_layouts', $params));
    }

    private function flash(string $message, ContextualFeedbackSeverity $severity): void
    {
        $this->flashMessages->getMessageQueueByIdentifier()->enqueue(new FlashMessage($message, '', $severity, true));
    }
}
