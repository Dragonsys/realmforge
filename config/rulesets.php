<?php

declare(strict_types=1);

/**
 * The tested ruleset versions: ruleset => version => file => SHA-256. The installer and the admin's ruleset switch take a
 * ruleset only when every file in its package matches one of these (unless rulesets.verify is off). Add an entry with
 * scripts/ruleset_hashes.php once a version has been tested (docs/RULESETS.md#tested-versions).
 */
return [
    'demo' => [
        '1.0.1' => [
            'README.md' => 'c7e7e7e281dd381b88a68f68a1aece6a5088ee72cd3abb9c13811caf1fb042f8',
            'config.php' => '402c324deefbd78a6f6e8e4217377259f8979a1e9db39f04df82d520fba92ba7',
            'lang/en.php' => '04b318ddc35afdddb2eaa7bcb9a31b20c92d52f19d9da71beb59847e72e39621',
            'ruleset.json' => '0ec4ec748e6f3d10b01e006b0201ded8e2956528294e809aa7bf44339ff2466f',
        ],
        '1.0.0' => [
            'README.md' => '70ab3121b543f52c40a1f832aa864e190ddce51d7fe0a6c14b8bd214600ad0c6',
            'config.php' => '402c324deefbd78a6f6e8e4217377259f8979a1e9db39f04df82d520fba92ba7',
            'lang/en.php' => '04b318ddc35afdddb2eaa7bcb9a31b20c92d52f19d9da71beb59847e72e39621',
            'ruleset.json' => '1397ab3170a109574f951b4f4868cd2197de5d32f750b9075499d18e3086bc64',
        ],
    ],
];
