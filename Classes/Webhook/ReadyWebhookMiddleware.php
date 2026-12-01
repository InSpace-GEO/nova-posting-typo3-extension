<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Webhook;

use InSpace\NovaPublishing\Connection\ConnectionRepository;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\JsonResponse;

/**
 * POST {site base}/_nova/posting/ready: the "Ready webhook notification URL" shown on
 * the NOVA connection screen.
 *
 * Verify → durably record the wake → 2xx. No publishing here; the worker
 * (nova:deliveries:run) drains wakes. NOVA times out after 10 s and tries 3 times.
 */
final class ReadyWebhookMiddleware implements MiddlewareInterface
{
    public const PATH_SUFFIX = '/_nova/posting/ready';

    public function __construct(
        private readonly ConnectionRepository $connections,
        private readonly ConnectionPool $connectionPool,
        private readonly LoggerInterface $logger,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (!str_ends_with(rtrim($request->getUri()->getPath(), '/'), self::PATH_SUFFIX)) {
            return $handler->handle($request);
        }
        if ($request->getMethod() !== 'POST') {
            return new JsonResponse(['error' => 'method_not_allowed'], 405);
        }

        $body = $request->getBody();
        $body->rewind();
        $raw = $body->getContents();

        $claimed = ReadyNotificationVerifier::claimedSite($raw);
        $connection = $claimed ? $this->connections->findByNovaSiteId($claimed) : null;
        if ($connection === null || !$connection->isComplete()) {
            return new JsonResponse(['error' => 'unknown_site'], 404);
        }

        try {
            $notification = ReadyNotificationVerifier::verify(
                $raw,
                $request->getHeaderLine('X-Nova-Timestamp') ?: null,
                $request->getHeaderLine('X-Nova-Signature') ?: null,
                $connection->webhookSecret,
                $connection->novaSiteId,
                time(),
            );
        } catch (InvalidNotification $e) {
            $this->logger->warning('Rejected NOVA ready notification', ['reason' => $e->reason, 'connection' => $connection->uid]);
            return new JsonResponse(['error' => $e->reason], 401);
        }

        // Record even while paused or while a batch runs: the wake is a hint to poll, never lost.
        $this->connectionPool->getConnectionForTable('tx_novapublishing_wake')->insert('tx_novapublishing_wake', [
            'connection' => $connection->uid,
            'content_id' => substr($notification['content_id'], 0, 64),
            'received_at' => time(),
        ]);

        return new JsonResponse(['status' => 'accepted'], 202);
    }
}
