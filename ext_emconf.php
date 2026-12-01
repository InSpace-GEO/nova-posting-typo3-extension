<?php

// Used by classic-mode (non-Composer) installs from the release ZIP.
$EM_CONF[$_EXTKEY] = [
    'title' => 'NOVA Publishing',
    'description' => 'Map NOVA content to TYPO3 layouts and receive posting-service deliveries.',
    'category' => 'be',
    'author' => 'LUNA B.V.',
    'author_company' => 'LUNA B.V.',
    'state' => 'beta',
    'version' => '0.1.2',
    'autoload' => [
        'psr-4' => ['InSpace\\NovaPublishing\\' => 'Classes/'],
    ],
    'constraints' => [
        'depends' => [
            'typo3' => '13.4.0-14.99.99',
            'scheduler' => '13.4.0-14.99.99',
        ],
    ],
];
