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
use TYPO3\CMS\Core\Http\Response;

/**
 * POST {site base}/_nova/posting/ready: the "Ready webhook notification URL" shown on
 * the NOVA connection screen.
 *
 * Verify → durably record the wake → 2xx. No publishing here; the worker
 * (nova:deliveries:run) drains wakes. NOVA times out after 10 s and tries 3 times.
 *
 * Every rejection is the same empty 401, so a caller learns nothing about which sites exist
 * or why a notification failed; the reason is only logged.
 */
final class ReadyWebhookMiddleware implements MiddlewareInterface
{
    public const PATH_SUFFIX = '/_nova/posting/ready';
    private const MAX_BODY_BYTES = 16384;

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

        if ((int)$request->getHeaderLine('Content-Length') > self::MAX_BODY_BYTES) {
            return $this->rejected('body_too_large');
        }
        $body = $request->getBody();
        $body->rewind();
        $raw = $body->getContents();
        if (strlen($raw) > self::MAX_BODY_BYTES) {
            return $this->rejected('body_too_large');
        }

        $claimed = ReadyNotificationVerifier::claimedSite($raw);
        $connection = $claimed ? $this->connections->findByNovaSiteId($claimed) : null;
        if ($connection === null || !$connection->isComplete()) {
            return $this->rejected('unknown_site');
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
            return $this->rejected($e->reason, $connection->uid);
        }

        // Record even while paused or while a batch runs: the wake is a hint to poll, never lost.
        $this->connectionPool->getConnectionForTable('tx_novapublishing_wake')->insert('tx_novapublishing_wake', [
            'connection' => $connection->uid,
            'content_id' => substr($notification['content_id'], 0, 64),
            'received_at' => time(),
        ]);

        return new JsonResponse(['status' => 'accepted'], 202);
    }

    private function rejected(string $reason, ?int $connectionUid = null): ResponseInterface
    {
        $this->logger->warning('Rejected NOVA ready notification', ['reason' => $reason, 'connection' => $connectionUid]);
        return (new Response())->withStatus(401);
    }
}
