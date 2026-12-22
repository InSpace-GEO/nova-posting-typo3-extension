<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Api;

use InSpace\NovaPublishing\Connection\Connection;
use InSpace\NovaPublishing\Security\OutboundUrlGuard;
use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Core\Http\RequestFactory;

/**
 * Thin client for the posting-service external API.
 *
 * Rules: bearer token server-side only; 60 req/min per token, respect Retry-After on 429;
 * keep raw response bytes for snapshot ETag checks; never follow redirects; https only
 * (the token must never travel unencrypted); the service host must resolve to public addresses
 * and the connection is pinned to the checked one, so the token never goes to an internal host.
 */
final class PostingClient
{
    public const PLUGIN_VERSION = 'typo3-0.1.7';

    public function __construct(
        private readonly RequestFactory $requestFactory,
        private readonly OutboundUrlGuard $guard,
    ) {}

    /** GET /v1/sites/{site}/deliveries */
    public function listDeliveries(Connection $connection, ?string $cursor, int $limit = 100): ResponseInterface
    {
        $query = ['limit' => max(1, min(100, $limit))];
        if ($cursor !== null) {
            $query['cursor'] = $cursor;
        }
        return $this->request($connection, 'GET', '/deliveries?' . http_build_query($query));
    }

    /** GET /v1/sites/{site}/deliveries/{id}. Callers must read the body bytes once and keep them. */
    public function fetchDelivery(Connection $connection, string $deliveryId): ResponseInterface
    {
        return $this->request($connection, 'GET', '/deliveries/' . rawurlencode($deliveryId));
    }

    /** POST /v1/sites/{site}/deliveries/{id}/events with the exact persisted body. */
    public function postEvent(Connection $connection, string $deliveryId, string $persistedBody): ResponseInterface
    {
        return $this->request($connection, 'POST', '/deliveries/' . rawurlencode($deliveryId) . '/events', $persistedBody);
    }

    /**
     * Template + default endpoints for layout synchronization (phase 1).
     * POST /templates, PUT /templates/{id} with If-Match: "<revision>", PUT /template-defaults.
     */
    public function siteRequest(Connection $connection, string $method, string $suffix, ?string $jsonBody = null, array $headers = []): ResponseInterface
    {
        return $this->request($connection, $method, $suffix, $jsonBody, $headers);
    }

    private function request(Connection $connection, string $method, string $suffix, ?string $body = null, array $headers = []): ResponseInterface
    {
        try {
            $target = $this->guard->assertServiceUrl($connection->baseUrl);
        } catch (\InvalidArgumentException $e) {
            // Also a connection saved before this check existed: refuse to send the token.
            throw new \RuntimeException($e->getMessage() . ' Update it on the NOVA connection screen.');
        }
        $url = $connection->baseUrl . '/v1/sites/' . rawurlencode($connection->novaSiteId) . $suffix;
        $options = [
            'headers' => $headers + [
                'Authorization' => 'Bearer ' . $connection->token,
                'Accept' => 'application/json',
                'X-Nova-Plugin-Version' => self::PLUGIN_VERSION,
            ],
            'allow_redirects' => false,
            'http_errors' => false,
            'timeout' => 20,
        ] + OutboundUrlGuard::pinOptions($target);
        if ($body !== null) {
            $options['headers']['Content-Type'] = 'application/json';
            $options['body'] = $body;
        }
        return $this->requestFactory->request($url, $method, $options);
    }
}
