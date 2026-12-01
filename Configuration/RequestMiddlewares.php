<?php

declare(strict_types=1);

use InSpace\NovaPublishing\Webhook\ReadyWebhookMiddleware;

// The ready webhook is answered before site resolution and page rendering:
// verify, record the wake, return 2xx quickly. Publishing happens in the worker.
return [
    'frontend' => [
        'inspace/nova-publishing/ready-webhook' => [
            'target' => ReadyWebhookMiddleware::class,
            'after' => ['typo3/cms-core/normalized-params-attribute'],
            'before' => ['typo3/cms-frontend/site'],
        ],
    ],
];
