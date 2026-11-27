<?php

return [
    'schemas' => [],

    'imports' => [
        'base_path' => base_path('resources/rules'),
        'aliases' => [
            '@shared' => base_path('resources/shared'),
            '@computed' => some_package_path('rules'),
        ],
    ],
];
