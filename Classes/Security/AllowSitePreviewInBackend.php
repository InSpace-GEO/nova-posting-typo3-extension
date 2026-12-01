<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Security;

use TYPO3\CMS\Core\Attribute\AsEventListener;
use TYPO3\CMS\Core\Security\ContentSecurityPolicy\Directive;
use TYPO3\CMS\Core\Security\ContentSecurityPolicy\Event\PolicyMutatedEvent;
use TYPO3\CMS\Core\Security\ContentSecurityPolicy\UriValue;
use TYPO3\CMS\Core\Site\SiteFinder;

/**
 * The Layouts preview embeds the site's own frontend in the backend. TYPO3's backend CSP
 * only allows frames from 'self', which breaks as soon as the backend is opened on another
 * address than the site base (127.0.0.1 vs localhost, a separate backend domain, …).
 * Allow exactly the configured site origins as frame sources, in the backend only.
 */
#[AsEventListener(identifier: 'inspace/nova-publishing/allow-site-preview')]
final class AllowSitePreviewInBackend
{
    public function __construct(private readonly SiteFinder $siteFinder) {}

    public function __invoke(PolicyMutatedEvent $event): void
    {
        if (!$event->scope->type->isBackend()) {
            return;
        }
        $origins = [];
        foreach ($this->siteFinder->getAllSites() as $site) {
            $base = $site->getBase();
            if ($base->getHost() === '') {
                continue; // relative base "/": same origin as the backend, already allowed
            }
            $origin = ($base->getScheme() ?: 'https') . '://' . $base->getHost() . ($base->getPort() ? ':' . $base->getPort() : '');
            $origins[$origin] = new UriValue($origin);
        }
        if ($origins !== []) {
            $event->setCurrentPolicy($event->getCurrentPolicy()->extend(Directive::FrameSrc, ...array_values($origins)));
        }
    }
}
