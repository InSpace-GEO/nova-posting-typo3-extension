<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Controller;

use InSpace\NovaPublishing\Connection\ConnectionRepository;
use InSpace\NovaPublishing\Delivery\DeliveryRunner;
use InSpace\NovaPublishing\Diagnostics\SiteEnvironment;
use InSpace\NovaPublishing\Security\BackendAccess;
use InSpace\NovaPublishing\Webhook\ReadyWebhookMiddleware;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\RedirectResponse;
use TYPO3\CMS\Core\Messaging\FlashMessage;
use TYPO3\CMS\Core\Messaging\FlashMessageService;
use TYPO3\CMS\Core\Page\PageRenderer;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;

/**
 * NOVA → NOVA connection (standard §6): per TYPO3 site the service URL, NOVA site ID,
 * masked secrets, ready webhook URL and posting user; plus the
 * local Delivery log and "Check for pending deliveries".
 */
final class ConnectionController
{
    public function __construct(
        private readonly ModuleTemplateFactory $moduleTemplateFactory,
        private readonly ConnectionRepository $connections,
        private readonly ConnectionPool $connectionPool,
        private readonly SiteFinder $siteFinder,
        private readonly PageRenderer $pageRenderer,
        private readonly DeliveryRunner $runner,
        private readonly UriBuilder $uriBuilder,
        private readonly FlashMessageService $flashMessages,
        private readonly SiteEnvironment $environment,
        private readonly BackendAccess $access,
    ) {}

    public function indexAction(ServerRequestInterface $request): ResponseInterface
    {
        $params = array_merge($request->getQueryParams(), (array)$request->getParsedBody());
        try {
            if (($params['action'] ?? '') === 'save' && $request->getMethod() === 'POST') {
                $site = $this->siteFinder->getSiteByIdentifier((string)$params['typo3_site'])->getIdentifier();
                $this->access->assertSite($site);
                // None chosen yet is fine (the connection stays incomplete); a chosen one must be allowed.
                $postingUser = (int)($params['posting_be_user'] ?? 0);
                if ($postingUser !== 0 && !$this->access->isAllowedPostingUser($postingUser)) {
                    throw new \RuntimeException('Choose a posting user that is enabled and not an admin.');
                }
                $this->connections->save($params);
                $this->flash('Connection saved. Stored secrets were kept where the fields were left blank.', ContextualFeedbackSeverity::OK);
                return $this->redirect();
            }
            if (($params['action'] ?? '') === 'run' && $request->getMethod() === 'POST') {
                $connection = $this->connections->findByUid((int)$params['connection']) ?? throw new \RuntimeException('Unknown connection.');
                $this->access->assertSite($connection->typo3Site);
                $log = $this->runner->run($connection, true);
                $this->flash(implode(' ', $log) ?: 'Checked. Nothing new.', ContextualFeedbackSeverity::INFO);
                return $this->redirect();
            }
        } catch (\Throwable $e) {
            $this->flash($e->getMessage(), ContextualFeedbackSeverity::ERROR);
            return $this->redirect();
        }

        $this->pageRenderer->addCssFile('EXT:nova_publishing/Resources/Public/Css/nova-brand.css');
        $sites = [];
        $visibleConnections = [];
        foreach ($this->siteFinder->getAllSites() as $site) {
            if (!$this->access->canUseSite($site->getIdentifier())) {
                continue;
            }
            $connection = $this->connections->findByTypo3Site($site->getIdentifier());
            $sites[] = [
                'identifier' => $site->getIdentifier(),
                'base' => (string)$site->getBase(),
                'webhookUrl' => rtrim((string)$site->getBase(), '/') . ReadyWebhookMiddleware::PATH_SUFFIX,
                'connection' => $connection,
                'complete' => $connection?->isComplete() ?? false,
                'maskedToken' => $connection?->maskedToken() ?? '',
                'hasSecret' => ($connection?->webhookSecret ?? '') !== '',
            ];
            if ($connection !== null) {
                $visibleConnections[] = $connection->uid;
            }
        }

        $view = $this->moduleTemplateFactory->create($request);
        $view->setTitle('NOVA', 'NOVA connection');
        $view->assignMultiple([
            'sites' => $sites,
            'users' => $this->postingUsers(),
            'deliveryLog' => $this->deliveryLog($visibleConnections),
            'siteDetails' => $this->environment->summary(4000),
        ]);
        return $view->renderResponse('Connection/Index');
    }

    /** @return array<int, string> */
    private function postingUsers(): array
    {
        $users = [];
        $rows = $this->connectionPool->getConnectionForTable('be_users')
            ->select(['uid', 'username', 'realName', 'admin'], 'be_users', ['disable' => 0, 'deleted' => 0], [], ['username' => 'ASC'])->fetchAllAssociative();
        $maintainers = BackendAccess::systemMaintainers();
        foreach ($rows as $row) {
            // NOVA writes with the posting user's rights: admins, system maintainers and the signed-in user are never offered.
            if (str_starts_with((string)$row['username'], '_cli_') || $row['admin'] || in_array((int)$row['uid'], $maintainers, true)
                || (int)$row['uid'] === $this->access->currentUserUid()) {
                continue;
            }
            $users[(int)$row['uid']] = $row['username'] . ($row['realName'] ? ' (' . $row['realName'] . ')' : '');
        }
        return $users;
    }

    /**
     * @param list<int> $connectionUids connections of the sites the user may see
     * @return list<array<string, mixed>>
     */
    private function deliveryLog(array $connectionUids): array
    {
        if ($connectionUids === []) {
            return [];
        }
        $qb = $this->connectionPool->getQueryBuilderForTable('tx_novapublishing_job');
        $qb->getRestrictions()->removeAll();
        $jobs = $qb->select('uid', 'delivery_id', 'state', 'native_ref', 'last_error', 'created', 'attempt_id', 'raw_snapshot')
            ->from('tx_novapublishing_job')
            ->where($qb->expr()->in('connection', $qb->createNamedParameter($connectionUids, \TYPO3\CMS\Core\Database\Connection::PARAM_INT_ARRAY)))
            ->orderBy('uid', 'DESC')->setMaxResults(30)
            ->executeQuery()->fetchAllAssociative();
        foreach ($jobs as &$job) {
            $snapshot = json_decode((string)$job['raw_snapshot'], true) ?: [];
            $job['intendedUrl'] = $snapshot['url'] ?? '';
            $job['requested'] = $snapshot['publication_status'] ?? '';
            $job['template'] = isset($snapshot['configuration']['name']) ? $snapshot['configuration']['name'] . ' r' . $snapshot['configuration']['revision'] : ($snapshot ? 'none' : '');
            unset($job['raw_snapshot']);
            $job['events'] = $this->connectionPool->getConnectionForTable('tx_novapublishing_event')
                ->select(['kind', 'status', 'attempts'], 'tx_novapublishing_event', ['job' => $job['uid']], [], ['uid' => 'ASC'])->fetchAllAssociative();
        }
        return $jobs;
    }

    private function redirect(): ResponseInterface
    {
        return new RedirectResponse((string)$this->uriBuilder->buildUriFromRoute('nova_connection'));
    }

    private function flash(string $message, ContextualFeedbackSeverity $severity): void
    {
        $this->flashMessages->getMessageQueueByIdentifier()->enqueue(new FlashMessage($message, '', $severity, true));
    }
}
