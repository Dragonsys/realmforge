<?php

declare(strict_types=1);

/**
 * Prints the config/modules.php entry for a module folder, to add once its version has been tested:
 *   php scripts/module_hashes.php modules/chronicle
 * (docs/MODULES.md#tested-versions).
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ . '/../src/autoload.php';

use RealmForge\Core\Modules;

$dir = rtrim((string)($argv[1] ?? ''), '/\\');
$manifest = is_file("$dir/module.json") ? json_decode((string)file_get_contents("$dir/module.json"), true) : null;
if (!is_array($manifest) || !is_string($manifest['name'] ?? null) || !is_string($manifest['version'] ?? null)) {
    fwrite(STDERR, "Usage: php scripts/module_hashes.php modules/<name> (the folder needs a module.json)\n");
    exit(1);
}
echo "    '" . $manifest['name'] . "' => [\n        '" . $manifest['version'] . "' => [\n";
foreach (Modules::hashes($dir) as $file => $sum) {
    echo "            '" . addslashes($file) . "' => '$sum',\n";
}
echo "        ],\n    ],\n";
