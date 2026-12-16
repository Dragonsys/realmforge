<?php

declare(strict_types=1);

namespace RealmForge\Controllers;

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
        header('Content-Type: ' . RulesetAssets::type($file));
        // the page links it with a version made from the content, so a long life is safe
        header('Cache-Control: public, max-age=86400');
        header('Content-Length: ' . (string)filesize($path));
        readfile($path);
        return null;
    }
}
