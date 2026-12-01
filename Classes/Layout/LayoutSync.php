<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Layout;

use InSpace\NovaPublishing\Api\PostingClient;
use InSpace\NovaPublishing\Connection\Connection;

/**
 * Synchronizes the latest revision of a layout:
 *   1. POST /templates (first time) or PUT /templates/{id} with If-Match: "<revision>"
 *   2. PUT /template-defaults (If-Match) making it the default for the layout's NOVA type
 *   3. Store the confirmed template id + revision on the local revision
 *
 * TODO (standard §5): path-scoped "Sync for /advies/" via routes, conflict explanation
 * before replacing another layout's default, recovery of an interrupted sync.
 */
final class LayoutSync
{
    public function __construct(
        private readonly PostingClient $client,
        private readonly LayoutRepository $layouts,
    ) {}

    /** @return string human-readable result */
    public function sync(Connection $connection, int $layoutUid): string
    {
        $layout = $this->layouts->find($layoutUid) ?? throw new \RuntimeException('Layout not found.');
        $revision = $this->layouts->latestRevision($layoutUid) ?? throw new \RuntimeException('Save the layout before synchronizing.');
        if ((int)$revision['synced_at'] > 0) {
            return sprintf('Revision %d is already synchronized (template revision %d).', $revision['revision'], $revision['remote_revision']);
        }
        $input = json_encode(TemplateProjector::project($layout, $revision), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $previous = $this->layouts->lastSyncedRevision($layoutUid);
        if ($previous !== null) {
            $current = $this->expect($this->client->siteRequest($connection, 'GET', '/templates/' . $previous['remote_template_id']), [200]);
            $template = $this->expect($this->client->siteRequest($connection, 'PUT', '/templates/' . $previous['remote_template_id'], $input,
                ['If-Match' => '"' . (int)$current['revision'] . '"']), [200]);
        } else {
            $template = $this->expect($this->client->siteRequest($connection, 'POST', '/templates', $input), [200, 201]);
        }

        $defaultsResponse = $this->client->siteRequest($connection, 'GET', '/template-defaults');
        $defaults = $this->expect($defaultsResponse, [200]);
        $body = ['defaults' => array_merge((array)($defaults['defaults'] ?? []), [(string)$layout['nova_page_type'] => $template['id']])];
        if (!empty($defaults['routes'])) {
            $body['routes'] = $defaults['routes'];
        }
        $this->expect($this->client->siteRequest($connection, 'PUT', '/template-defaults', json_encode($body, JSON_THROW_ON_ERROR),
            ['If-Match' => '"' . (int)$defaults['revision'] . '"']), [200]);

        $this->layouts->markSynced((int)$revision['uid'], (string)$template['id'], (int)$template['revision']);
        return sprintf('Synchronized revision %d as the default for "%s" (template revision %d).', $revision['revision'], $layout['nova_page_type'], $template['revision']);
    }

    /** @return array<string, mixed> */
    private function expect(\Psr\Http\Message\ResponseInterface $response, array $ok): array
    {
        $body = (string)$response->getBody();
        if (!in_array($response->getStatusCode(), $ok, true)) {
            $decoded = json_decode($body, true);
            $message = $decoded['error']['message'] ?? $body;
            throw new \RuntimeException(sprintf('posting-service answered HTTP %d: %s', $response->getStatusCode(), mb_substr((string)$message, 0, 300)));
        }
        return json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    }
}
