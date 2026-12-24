<?php

declare(strict_types=1);

/**
 * The tested module versions: module => version => file => SHA-256. A module is installed and switched on only when
 * every file in its folder matches one of these (unless modules.verify is off). Add an entry with
 * scripts/module_hashes.php once a version has been tested (docs/MODULES.md#tested-versions).
 */
return [
    'chronicle' => [
        '1.2.0' => [
            'Chronicle.php' => 'ae114ac6c6dc223e74dd0fa4521744012c8b602639504580fb38b3f32bca7ef6',
            'README.md' => 'd38d4018d7ecf1999afc9461983b637dcb2adead615c23513c1729d214f0792f',
            'assets/banner.webp' => '91aeeef4a0be57996cdde49727c8378379358c29f25f4986ed46e53248924bde',
            'migrations/0001_battles.sql' => 'a7970521f90ecea93c0a055f90f2069c96a996bd7b939836b560b7aee0518897',
            'module.json' => '4585c6a1f46606eb22320147a68015bea2d70434406e8620eda3dcc8c3fd417a',
            'views/chronicle.php' => '29655e87bf8ba13c540a283c3ba3c2b331f169bc4cd7ee4074bfb3667e12813a',
        ],
        '1.1.1' => [
            'Chronicle.php' => 'ae114ac6c6dc223e74dd0fa4521744012c8b602639504580fb38b3f32bca7ef6',
            'README.md' => '1bfc17b4933796c555b0b5223aac8fae55e9a4b39c76860bdeb10ac69199ca75',
            'assets/banner.png' => 'b31eb2558ad7039d9772e56a6a9a43ef66ba010e1e1a3a0008026076113bbcf6',
            'migrations/0001_battles.sql' => 'a7970521f90ecea93c0a055f90f2069c96a996bd7b939836b560b7aee0518897',
            'module.json' => '52c4e36b4e205eb0873b1d1ae1e06d75f78c2bc8db3a765aa5561317697d5723',
            'views/chronicle.php' => '4e6ff155171eb8f01d583649b448e3f5666e5b7ee50e098f8d04b58673d0072c',
        ],
        '1.1.0' => [
            'Chronicle.php' => 'ae114ac6c6dc223e74dd0fa4521744012c8b602639504580fb38b3f32bca7ef6',
            'README.md' => 'e4e522929ee957f0898539127bd9804704d75c453a348f8eef35c507e6aeddbf',
            'assets/banner.png' => 'b31eb2558ad7039d9772e56a6a9a43ef66ba010e1e1a3a0008026076113bbcf6',
            'migrations/0001_battles.sql' => 'a7970521f90ecea93c0a055f90f2069c96a996bd7b939836b560b7aee0518897',
            'module.json' => '9bb459b7ee111f6efc7a480866b738995c0ca18ac29cec8bdfc01bebfc7b80b5',
            'views/chronicle.php' => '4e6ff155171eb8f01d583649b448e3f5666e5b7ee50e098f8d04b58673d0072c',
        ],
    ],
];
