<?php

declare(strict_types=1);

namespace RealmForge\Controllers;

use RealmForge\Core\AssetFiles;
use RealmForge\Core\RulesetAssets;

/** Serves a file from the running ruleset's `assets/` folder (RulesetAssets): GET /ruleset/assets/{file}. */
final class RulesetAssetsController
{
    public function __construct(private string $ruleset, private ?string $dir = null)
    {
    }

    /** The file with its type, or a 404 for any name that is not a served file of the package. */
    public function show(string $file): ?string
    {
        $path = RulesetAssets::path($this->ruleset, $file, $this->dir);
        if ($path === null) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            return "Not found.\n";
        }
        // the page links it with a version made from the content, so an image may live a year (AssetFiles::cacheControl())
        AssetFiles::send($path, $file);
        return null;
    }
}
