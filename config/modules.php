<?php

declare(strict_types=1);

/**
 * The tested module versions: module => version => file => SHA-256. A module is installed and switched on only when
 * every file in its folder matches one of these (unless modules.verify is off). Add an entry with
 * scripts/module_hashes.php once a version has been tested (docs/MODULES.md#tested-versions).
 */
return [
    'chronicle' => [
        '1.0.0' => [
            'Chronicle.php' => 'ae114ac6c6dc223e74dd0fa4521744012c8b602639504580fb38b3f32bca7ef6',
            'README.md' => '3ad58d8d84ea2281f4e701830d57caa162fa35a80aea9641928dab218fd5e5bc',
            'migrations/0001_battles.sql' => 'a7970521f90ecea93c0a055f90f2069c96a996bd7b939836b560b7aee0518897',
            'module.json' => '53ad5478e86cd96e515d5bfb305e73230f2e753b25ab97203a92a128f3bb3166',
            'views/chronicle.php' => '0eb2d19c9e02d6e951e26f119d300641933ffacf063ca073848ab931708b7999',
        ],
    ],
];
