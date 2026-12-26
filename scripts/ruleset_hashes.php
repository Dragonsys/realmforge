<?php

declare(strict_types=1);

/**
 * Prints the config/rulesets.php entry for a ruleset package, to add once its version has been tested:
 *   php scripts/ruleset_hashes.php rulesets/hearthvale
 * (docs/RULESETS.md#tested-versions).
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ . '/../src/autoload.php';

use RealmForge\Core\Modules;

$dir = rtrim((string)($argv[1] ?? ''), '/\\');
$manifest = is_file("$dir/ruleset.json") ? json_decode((string)file_get_contents("$dir/ruleset.json"), true) : null;
if (!is_array($manifest) || !is_string($manifest['key'] ?? null) || !is_string($manifest['version'] ?? null)) {
    fwrite(STDERR, "Usage: php scripts/ruleset_hashes.php rulesets/<key> (the folder needs a ruleset.json)\n");
    exit(1);
}
echo "    '" . $manifest['key'] . "' => [\n        '" . $manifest['version'] . "' => [\n";
foreach (Modules::hashes($dir) as $file => $sum) {
    echo "            '" . addslashes($file) . "' => '$sum',\n";
}
echo "        ],\n    ],\n";
