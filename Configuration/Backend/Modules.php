<?php

declare(strict_types=1);

use InSpace\NovaPublishing\Controller\ConnectionController;
use InSpace\NovaPublishing\Controller\LayoutsController;

// Standard §1: two places to go, inside the normal TYPO3 backend navigation.
return [
    'nova' => [
        'labels' => [
            'title' => 'LLL:EXT:nova_publishing/Resources/Private/Language/locallang_mod.xlf:nova.title',
            'description' => 'LLL:EXT:nova_publishing/Resources/Private/Language/locallang_mod.xlf:nova.description',
            'shortDescription' => 'LLL:EXT:nova_publishing/Resources/Private/Language/locallang_mod.xlf:nova.short_description',
        ],
        'iconIdentifier' => 'module-generic',
        'position' => ['after' => 'web'],
    ],
    'nova_layouts' => [
        'parent' => 'nova',
        // Admins, and users an admin grants the module to (Backend user groups → Modules).
        // BackendAccess limits those users to their own sites and pages.
        'access' => 'user',
        'path' => '/module/nova/layouts',
        'labels' => [
            'title' => 'LLL:EXT:nova_publishing/Resources/Private/Language/locallang_mod.xlf:layouts.title',
            'description' => 'LLL:EXT:nova_publishing/Resources/Private/Language/locallang_mod.xlf:layouts.description',
            'shortDescription' => 'LLL:EXT:nova_publishing/Resources/Private/Language/locallang_mod.xlf:layouts.short_description',
        ],
        'iconIdentifier' => 'module-generic',
        'routes' => [
            '_default' => ['target' => LayoutsController::class . '::indexAction'],
        ],
    ],
    'nova_connection' => [
        'parent' => 'nova',
        'access' => 'user',
        'path' => '/module/nova/connection',
        'labels' => [
            'title' => 'LLL:EXT:nova_publishing/Resources/Private/Language/locallang_mod.xlf:connection.title',
            'description' => 'LLL:EXT:nova_publishing/Resources/Private/Language/locallang_mod.xlf:connection.description',
            'shortDescription' => 'LLL:EXT:nova_publishing/Resources/Private/Language/locallang_mod.xlf:connection.short_description',
        ],
        'iconIdentifier' => 'module-generic',
        'routes' => [
            '_default' => ['target' => ConnectionController::class . '::indexAction'],
        ],
    ],
];
